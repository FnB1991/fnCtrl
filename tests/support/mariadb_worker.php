<?php

declare(strict_types=1);

/*
 * TST-02: one independent process (and so one independent MariaDB connection) used by tests/mariadb_integration_test.php.
 * Test support only; never part of a request.
 *
 *   php tests/support/mariadb_worker.php <app-root> <base64 json db config> <action> <base64 json args>
 *
 * Prints one JSON line: {"ok":true,"result":...} or {"ok":false,"class":...,"error":...}. The "hold" actions print
 * "HELD" first (so the parent knows the lock is taken), then keep the lock for args.seconds.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
[, $root, $cfgB64, $action, $argsB64] = $argv + [null, '', '', '', 'e30='];
$cfg = json_decode((string)base64_decode((string)$cfgB64), true);
$args = json_decode((string)base64_decode((string)$argsB64), true) ?: [];
if (!is_array($cfg) || !is_dir((string)$root . '/app/core')) {
    fwrite(STDOUT, '{"ok":false,"error":"bad arguments"}' . PHP_EOL);
    exit(2);
}

$GLOBALS['CONFIG'] = ['db' => $cfg, 'app' => ['timezone' => 'Europe/Amsterdam', 'base_url' => 'http://localhost', 'installed' => true, 'app_secret' => str_repeat('a', 64)]];
date_default_timezone_set('Europe/Amsterdam');
// D-1: simulate "application files changed N seconds ago" (null = use the real ctime of the copied files)
if (isset($args['changed_at'])) {
    $GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'] = (int)$args['changed_at'];
} // what bootstrap.php does with app.timezone
$_SESSION = isset($args['uid']) ? ['uid' => (int)$args['uid']] : [];
$T = require $root . '/lang/en.php';
$GLOBALS['T'] = $T;
foreach (['db', 'helpers', 'references', 'customer_verification', 'customer_quality', 'auth', 'totp', 'pdf', 'shipments', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install'] as $f) {
    require_once $root . '/app/core/' . $f . '.php';
}

/** Names this connection holds right now (IS_USED_LOCK = own connection id). @param list<string> $names @return list<string> */
function worker_held(PDO $pdo, array $names): array
{
    $own = (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $held = [];
    foreach ($names as $n) {
        $st = $pdo->prepare('SELECT IS_USED_LOCK(?)');
        $st->execute([$n]);
        if ((int)$st->fetchColumn() === $own) {
            $held[] = $n;
        }
    }
    return $held;
}

$out = static function (array $r): void {
    fwrite(STDOUT, json_encode($r, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    fflush(STDOUT);
};
try {
    $pdo = db();
    switch ($action) {
        case 'create':
            $out(['ok' => true, 'result' => shipment_save((array)$args['d'], null, isset($args['token']) ? (string)$args['token'] : null)]);
            break;
        case 'correct':
            $out(['ok' => true, 'result' => shipment_save((array)$args['d'], (string)$args['sh'])]);
            break;
        case 'load':
            mark_loaded((string)$args['sh'], (array)$args['d']);
            $out(['ok' => true, 'result' => null]);
            break;
        case 'batch':
            $out(['ok' => true, 'result' => mark_loaded_batch((array)$args['list'], (array)$args['d'])]);
            break;
        case 'revert':
            revert_loaded((string)$args['sh'], (string)$args['reason']);
            $out(['ok' => true, 'result' => null]);
            break;
        case 'cancel':
            cancel_shipment((string)$args['sh'], (string)$args['reason']);
            $out(['ok' => true, 'result' => null]);
            break;
        case 'scan':
            $out(['ok' => true, 'result' => pallet_scan_record($pdo, (string)$args['sh'], (string)$args['raw'], 'manual', (string)$args['event'], (string)$args['user'])]);
            break;
        case 'fail_inside': // a write inside shipment_write_locked() followed by a failure: everything must roll back
            try {
                shipment_write_locked(static function (PDO $p) use ($args): void {
                    $p->prepare('UPDATE shipments SET goods=? WHERE sh=?')->execute(['ROLLBACK-PROBE', (string)$args['sh']]);
                    throw new RuntimeException('probe failure');
                });
                $out(['ok' => true, 'result' => 'no failure']);
            } catch (RuntimeException $e) {
                $out(['ok' => true, 'result' => ['error' => $e->getMessage(), 'held_after' => worker_held($pdo, (array)($args['check'] ?? []))]]);
            }
            break;
        case 'housekeeping':
            privacy_housekeeping();
            $out(['ok' => true, 'result' => (int)$pdo->query('SELECT COUNT(*) FROM history')->fetchColumn()]);
            break;
        case 'migrate':
            $out(['ok' => true, 'result' => run_pending_migrations()]);
            break;
        case 'lockname':
            $out(['ok' => true, 'result' => db_lock_name($pdo, (string)$args['name'])]);
            break;
        case 'hold':      // new code: db_named_lock(), keeps it for args.seconds
        case 'hold_raw':  // previous version: plain GET_LOCK on the unscoped name
            $ok = $action === 'hold'
                ? db_named_lock($pdo, (string)$args['name'], 5, isset($args['legacy']) ? (string)$args['legacy'] : null)
                : (int)$pdo->query("SELECT GET_LOCK('" . preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)$args['name']) . "',5)")->fetchColumn() === 1;
            fwrite(STDOUT, ($ok ? 'HELD' : 'NOTHELD') . PHP_EOL);
            fflush(STDOUT);
            usleep((int)(((float)($args['seconds'] ?? 1)) * 1e6));
            if ($action === 'hold') {
                db_named_unlock($pdo, (string)$args['name']);
            }
            $out(['ok' => $ok, 'result' => null]);
            break;
        case 'try':       // takes the lock with a timeout, reports what this connection holds before and after unlocking
            $t = microtime(true);
            $got = db_named_lock($pdo, (string)$args['name'], (int)$args['timeout'], isset($args['legacy']) ? (string)$args['legacy'] : null);
            $waited = microtime(true) - $t;
            $names = (array)($args['check'] ?? []);
            $heldWhileLocked = worker_held($pdo, $names);
            if ($got) {
                db_named_unlock($pdo, (string)$args['name']);
            }
            $out(['ok' => true, 'result' => ['got' => $got, 'waited' => $waited, 'held' => $heldWhileLocked, 'held_after' => worker_held($pdo, $names)]]);
            break;
        default:
            $out(['ok' => false, 'error' => 'unknown action']);
    }
} catch (Throwable $e) {
    $out(['ok' => false, 'class' => get_class($e), 'error' => $e->getMessage()]);
}
