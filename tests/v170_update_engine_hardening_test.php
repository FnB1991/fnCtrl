<?php

declare(strict_types=1);

/*
 * UE-2026-11 — Update Engine hardening (development only; not approved for release).
 *
 * Every scenario builds a disposable installation in the system temporary directory, copies the REAL
 * app/core/system_updates.php into it byte for byte (SHA-256 checked) and runs it in a child process
 * (tests/fixtures/update_engine_scenario.php) with a disposable SQLite database. Only functions of other files are
 * stubbed. Interruptions are REAL: the child is killed with SIGKILL while it is blocked inside a phase (a named pipe
 * where the swap writes its temporary copy blocks copy() during the deploy phase; the dump/migration stubs block
 * during the backup/migration phases).
 *
 * Covered: invalid packages through the real update_manifest() (checksum, missing/undeclared files, unsafe paths,
 * public/install, structure, duplicates, undeclared migration, not a zip), run state lifecycle, verified database dump (corrupt/empty/no tables), maintenance flag write failure,
 * history-start failure, refusal while an earlier run is unresolved, fix-forward after a migration failure, manual
 * maintenance flag preserved, interrupted update in the backup / deploy / migration phases and its recovery,
 * maintenance-exit guard (unresolved states, pending migrations, tampered deployed file, wrong password),
 * Revert acknowledgement for updates that ran migrations, audit log never truncated, update_safe_path for
 * public/install, deleted paths verified absent, backup permissions, lock held during recovery.
 *
 * Round 2 (authorized 2026-11-22): run-state write failures are produced for real (a folder where the state's
 * temporary file goes): at "prepare", at "deploy", when "migration_failed" and when "rollback_incomplete" cannot be
 * recorded; recovery from a phase-"rollback" state with a real inventory; and a SIGKILL after "deploy" is recorded
 * but before the first file is swapped. Not covered by a dedicated test: a failure of the "backup" phase write alone
 * (same code path as "prepare"/"deploy", no hook between them) and a failure to remove run-state.json in
 * update_finalize() (cannot be produced as root without changing system_updates.php).
 *
 * Limitations: the SQLite database stands in for MariaDB here (only schema_migrations/users are used); real SQL
 * migrations and the real dump are exercised by tests/v170_update_engine_mariadb_test.php when a MariaDB server binary
 * is available.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
$source = $repo . '/app/core/system_updates.php';
$fixture = __DIR__ . '/fixtures/update_engine_scenario.php';
$tmp = realpath(sys_get_temp_dir());
$GLOBALS['ue_failures'] = 0;
$GLOBALS['ue_checks'] = 0;
$GLOBALS['ue_skips'] = 0;
$created = [];

if ($tmp === false || str_starts_with($tmp . '/', $repo . '/')) {
    echo "FAIL temporary directory is missing or inside the project\n";
    exit(1);
}

function ue_check(string $scenario, string $label, bool $ok, string $detail = ''): void
{
    $GLOBALS['ue_checks']++;
    if ($ok) {
        echo "PASS [{$scenario}] {$label}\n";
        return;
    }
    $GLOBALS['ue_failures']++;
    echo "FAIL [{$scenario}] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function ue_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function ue_read(string $path): ?string
{
    clearstatcache(true, $path);
    return is_file($path) ? (string)file_get_contents($path) : null;
}

/** @return list<string> statuses in chronological order */
function ue_hist(string $root): array
{
    $h = json_decode((string)ue_read($root . '/storage/updates/history/updates.json'), true);
    return is_array($h) ? array_reverse(array_map(static fn (array $e): string => (string)$e['status'], $h)) : [];
}

/** @return list<array<string,mixed>> */
function ue_audit(string $root): array
{
    $lines = array_filter(explode("\n", (string)ue_read($root . '/storage/updates/history/audit.log')));
    return array_values(array_map(static fn (string $l): array => (array)json_decode($l, true), $lines));
}

function ue_state(string $root): ?array
{
    $raw = ue_read($root . '/storage/updates/run-state.json');
    return $raw === null ? null : (array)json_decode($raw, true);
}

/** @return array<string,string|null> */
function ue_snapshot(string $root): array
{
    $out = [];
    foreach (['VERSION', 'app/a.php', 'app/new/b.php', 'public/index.php', 'old.txt', 'app/keep.php'] as $rel) {
        $out[$rel] = ue_read($root . '/' . $rel);
    }
    return $out;
}

$initial = ['VERSION' => "1.6.0\n", 'app/a.php' => 'old a', 'app/keep.php' => 'keep', 'public/index.php' => 'old index', 'old.txt' => 'old'];
$package = ['app/a.php' => 'new a', 'app/new/b.php' => 'new b', 'public/index.php' => 'new index', 'VERSION' => "1.6.1\n"];
$deployedSnapshot = ['VERSION' => "1.6.1\n", 'app/a.php' => 'new a', 'app/new/b.php' => 'new b', 'public/index.php' => 'new index', 'old.txt' => null, 'app/keep.php' => 'keep'];

/** Builds a disposable installation; returns [base, root]. */
function ue_setup(string $tmp, string $source, string $fixture, array $initial, array $package, array $opt, array &$created): array
{
    $base = $tmp . '/fnctrl-ue-' . bin2hex(random_bytes(6));
    $created[] = $base;
    $root = $base . '/root';
    foreach ($initial as $rel => $content) {
        @mkdir(dirname($root . '/' . $rel), 0755, true);
        file_put_contents($root . '/' . $rel, $content);
    }
    mkdir($root . '/app/core', 0755, true);
    mkdir($root . '/sql/migrations', 0755, true);
    foreach (['backup', 'staging', 'history', 'incoming'] as $d) {
        mkdir($root . '/storage/updates/' . $d, 0750, true);
    }
    mkdir($root . '/storage/backups', 0750, true);
    copy($source, $root . '/app/core/system_updates.php');
    copy($fixture, $base . '/update_engine_scenario.php');
    $zip = new ZipArchive();
    $zip->open($base . '/package.zip', ZipArchive::CREATE);
    $files = [];
    foreach ($package as $rel => $content) {
        $zip->addFromString($rel, $content);
        $files[] = ['path' => $rel, 'sha256' => hash('sha256', $content)];
    }
    $zip->close();
    file_put_contents($base . '/manifest.json', json_encode(['app' => 'fnControl', 'version' => '1.6.1', 'requires' => '1.6.0', 'files' => $files, 'delete' => ['old.txt'], 'migrations' => []]));
    $pdo = new PDO('sqlite:' . $base . '/test.sqlite');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, password_hash TEXT)');
    $pdo->prepare('INSERT INTO users(id,password_hash) VALUES(1,?)')->execute([password_hash('Admin12345', PASSWORD_DEFAULT)]);
    $pdo->exec('CREATE TABLE schema_migrations (version VARCHAR(120) PRIMARY KEY, applied_at TEXT, checksum CHAR(64))');
    ue_opt($base, $opt);
    return [$base, $root];
}

function ue_opt(string $base, array $opt): void
{
    file_put_contents($base . '/scenario.json', json_encode($opt + ['migration_files' => [], 'migrations_result' => []]));
}

/** Runs one operation in the child; returns its JSON result. */
function ue_run(string $base, string $op): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($base . '/update_engine_scenario.php') . ' ' . escapeshellarg($base . '/root') . ' ' . escapeshellarg($op);
    $out = [];
    exec('timeout 60 ' . $cmd . ' 2>&1', $out, $rc);
    $last = (string)end($out);
    $r = json_decode($last, true);
    return is_array($r) ? $r : ['exception' => ['class' => 'ChildError', 'message' => implode("\n", $out)], 'value' => null];
}

/**
 * Starts "apply" in a child and kills it with SIGKILL once $ready() returns true (or after 20 s).
 * @return bool true when the child was killed while blocked (not finished on its own)
 */
function ue_apply_and_kill(string $base, callable $ready): bool
{
    $cmd = [PHP_BINARY, $base . '/update_engine_scenario.php', $base . '/root', 'apply'];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $base . '/child.out', 'w'], 2 => ['file', $base . '/child.err', 'w']], $pipes);
    if (!is_resource($p)) {
        return false;
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 20;
    $killed = false;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            break;
        }
        clearstatcache();
        if ($ready()) {
            usleep(100000); // let the child reach the blocking call
            proc_terminate($p, 9);
            $killed = true;
            break;
        }
        usleep(5000);
    }
    if (!$killed) {
        proc_terminate($p, 9);
    }
    proc_close($p);
    return $killed;
}

$expectNoChange = static function (string $s, string $root) use ($initial): void {
    $snap = ue_snapshot($root);
    ue_check($s, 'no application file changed (VERSION, a.php, index.php, old.txt as before; b.php absent)',
        $snap['VERSION'] === $initial['VERSION'] && $snap['app/a.php'] === $initial['app/a.php'] && $snap['public/index.php'] === $initial['public/index.php']
        && $snap['old.txt'] === $initial['old.txt'] && $snap['app/new/b.php'] === null, json_encode($snap));
};

try {
    // ---------------------------------------------------------------- 1. success: state, audit, migrations.json, perms
    $s = 'success';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['migrations_result' => ['024_new.sql']], $created);
    ue_check($s, 'copied system_updates.php is byte-identical', hash_file('sha256', $source) === hash_file('sha256', $root . '/app/core/system_updates.php'));
    $r = ue_run($base, 'apply');
    ue_check($s, 'no exception', $r['exception'] === null, json_encode($r['exception']));
    ue_check($s, 'all package files deployed, old.txt deleted', ue_snapshot($root) === $deployedSnapshot, json_encode(ue_snapshot($root)));
    ue_check($s, 'history = started, applied', ue_hist($root) === ['started', 'applied'], implode(',', ue_hist($root)));
    ue_check($s, 'run state removed after success', ue_state($root) === null);
    ue_check($s, 'maintenance flag removed', !file_exists($root . '/storage/updates/maintenance.flag'));
    $audit = array_column(ue_audit($root), 'event');
    ue_check($s, 'audit log has started + applied with the same update_id', $audit === ['started', 'applied'] && count(array_unique(array_column(ue_audit($root), 'update_id'))) === 1, json_encode($audit));
    $bk = (glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
    $mig = json_decode((string)ue_read($bk . '/migrations.json'), true);
    ue_check($s, 'migrations.json records the migrations this update ran', ($mig['migrations'] ?? null) === ['024_new.sql']);
    $perm = static fn (string $p): string => is_file($p) ? substr(sprintf('%o', fileperms($p)), -4) : 'missing';
    ue_check($s, 'backup copy, inventory, notes and dump are 0640', $perm($bk . '/app/a.php') === '0640' && $perm($bk . '/inventory.json') === '0640'
        && $perm($bk . '/DATABASE_BACKUP.txt') === '0640' && $perm($root . '/storage/backups/cmr-before-migrations-UE.sql.gz') === '0640',
        $perm($bk . '/app/a.php') . ' ' . $perm($bk . '/inventory.json') . ' ' . $perm($bk . '/DATABASE_BACKUP.txt'));
    ue_check($s, 'DATABASE_BACKUP.txt records the dump hash', str_contains((string)ue_read($bk . '/DATABASE_BACKUP.txt'), 'sha256 ' . hash_file('sha256', $root . '/storage/backups/cmr-before-migrations-UE.sql.gz')));

    // Revert of an update that ran migrations: refused without acknowledgement, verified with it
    $s = 'revert_schema_ack';
    $r = ue_run($base, 'revert');
    ue_check($s, 'Revert without acknowledgement refused with err_revert_schema_ack', ($r['exception']['message'] ?? '') === 'err_revert_schema_ack', json_encode($r['exception']));
    ue_check($s, 'refusal changed nothing', ue_snapshot($root) === $deployedSnapshot && ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'));
    ue_check($s, 'refusal is in the audit log', in_array('refused', array_column(ue_audit($root), 'event'), true));
    $r = ue_run($base, 'revert_ack');
    ue_check($s, 'Revert with acknowledgement succeeds', $r['exception'] === null, json_encode($r['exception']));
    $snap = ue_snapshot($root);
    ue_check($s, 'files restored (VERSION 1.6.0, a.php/index.php old, old.txt back, b.php removed)', $snap['VERSION'] === "1.6.0\n" && $snap['app/a.php'] === 'old a' && $snap['old.txt'] === 'old' && $snap['app/new/b.php'] === null);
    ue_check($s, 'history ends with rolled back; run state and maintenance flag gone', array_slice(ue_hist($root), -1) === ['rolled back'] && ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'));
    ue_check($s, 'history detail says the administrator acknowledged the schema', str_contains((string)(json_decode((string)ue_read($root . '/storage/updates/history/updates.json'), true)[0]['detail'] ?? ''), 'acknowledged by the administrator'));

    // wrong password: denied and audited
    $s = 'revert_wrong_password';
    ue_opt($base, ['password' => 'wrong']);
    $r = ue_run($base, 'revert_ack');
    ue_check($s, 'wrong password refused with err_admin_password', ($r['exception']['message'] ?? '') === 'err_admin_password');
    $last = ue_audit($root);
    $last = end($last);
    ue_check($s, 'denied attempt in the audit log, without the password', ($last['event'] ?? '') === 'denied' && ($last['operation'] ?? '') === 'revert' && !str_contains((string)ue_read($root . '/storage/updates/history/audit.log'), 'wrong"'));

    // ---------------------------------------------------------------- 2. update without migrations: Revert needs no ack
    $s = 'revert_no_migrations';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['migrations_result' => []], $created);
    $r = ue_run($base, 'apply');
    ue_check($s, 'applied', $r['exception'] === null, json_encode($r['exception']));
    $r = ue_run($base, 'revert');
    ue_check($s, 'Revert without acknowledgement allowed (migrations.json says none ran)', $r['exception'] === null, json_encode($r['exception']));
    ue_check($s, 'files restored', ue_snapshot($root)['VERSION'] === "1.6.0\n" && ue_snapshot($root)['app/new/b.php'] === null);
    $bk = (glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];

    // missing migrations.json (legacy / write failure) = unknown = ack required
    $s = 'revert_unknown_migrations';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['migrations_result' => []], $created);
    ue_run($base, 'apply');
    $bk = (glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
    unlink($bk . '/migrations.json');
    $r = ue_run($base, 'revert');
    ue_check($s, 'without migrations.json the Revert needs the acknowledgement', ($r['exception']['message'] ?? '') === 'err_revert_schema_ack', json_encode($r['exception']));

    // ---------------------------------------------------------------- 3. database dump verification
    foreach (['corrupt', 'empty', 'no_tables', 'garbage'] as $mode) {
        $s = 'dump_' . $mode;
        [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['dump' => $mode], $created);
        $r = ue_run($base, 'apply');
        ue_check($s, 'update refused with err_db_backup_invalid', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_db_backup_invalid'), json_encode($r['exception']));
        $expectNoChange($s, $root);
        ue_check($s, 'migrations never called', ($r['calls']['run_pending_migrations'] ?? -1) === 0);
        ue_check($s, 'history = started, failed, rolled back; run state cleared; maintenance off', ue_hist($root) === ['started', 'failed', 'rolled back'] && ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'), implode(',', ue_hist($root)));
    }
    $s = 'dump_unit_valid';
    $r = ue_run($base, 'unit_verify_dump');
    ue_check($s, 'garbage dump refused by the unit check (last base used mode garbage)', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_db_backup_invalid'));
    ue_opt($base, ['dump' => 'valid']);
    $r = ue_run($base, 'unit_verify_dump');
    ue_check($s, 'a valid dump passes verification with tables counted', $r['exception'] === null && ($r['value']['tables'] ?? 0) === 40, json_encode($r));

    // ---------------------------------------------------------------- 4. maintenance flag cannot be written
    $s = 'maintenance_flag_fail';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    mkdir($root . '/storage/updates/maintenance.flag'); // a folder where the flag file must go
    $r = ue_run($base, 'apply');
    ue_check($s, 'update stopped with maintenance_flag_write_failed', ($r['exception']['message'] ?? '') === 'maintenance_flag_write_failed', json_encode($r['exception']));
    $expectNoChange($s, $root);
    ue_check($s, 'database dump never taken, run state cleared', ($r['calls']['migration_backup'] ?? -1) === 0 && ue_state($root) === null);

    // ---------------------------------------------------------------- 5. "started" cannot be recorded
    $s = 'history_start_fail';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    mkdir($root . '/storage/updates/history/updates.json');
    $r = ue_run($base, 'apply');
    ue_check($s, 'refused with err_update_history_start', ($r['exception']['message'] ?? '') === 'err_update_history_start', json_encode($r['exception']));
    $expectNoChange($s, $root);
    ue_check($s, 'nothing created: no backup folder, no run state, no maintenance flag', glob($root . '/storage/updates/backup/*') === [] && ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'));

    // ---------------------------------------------------------------- 6. refused while an earlier run is unresolved
    foreach (['rollback_incomplete', 'deploy', 'corrupt'] as $phase) {
        $s = 'unresolved_' . $phase;
        [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
        $state = $phase === 'corrupt' ? '{not json' : json_encode(['format' => 1, 'kind' => 'apply', 'update_id' => '20261121-100000-aaaaaaaa', 'from' => '1.5.9', 'to' => '1.6.0', 'phase' => $phase, 'backup' => '']);
        file_put_contents($root . '/storage/updates/run-state.json', $state);
        file_put_contents($root . '/storage/updates/maintenance.flag', '{"rollback_incomplete":"20261121-100000-aaaaaaaa"}');
        $r = ue_run($base, 'apply');
        ue_check($s, 'refused with err_update_state_unresolved', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_state_unresolved'), json_encode($r['exception']));
        $expectNoChange($s, $root);
        ue_check($s, 'earlier state and its maintenance flag untouched, no history entry', ue_read($root . '/storage/updates/run-state.json') === $state && ue_read($root . '/storage/updates/maintenance.flag') === '{"rollback_incomplete":"20261121-100000-aaaaaaaa"}' && ue_hist($root) === []);
        ue_check($s, 'refusal recorded in the audit log', (ue_audit($root)[0]['event'] ?? '') === 'refused');
        $r = ue_run($base, 'revert_ack');
        ue_check($s, 'Revert refused too', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_state_unresolved') || ($phase === 'rollback_incomplete' && $r['exception'] !== null), json_encode($r['exception']));
        $r = ue_run($base, 'exit');
        ue_check($s, 'maintenance cannot be switched off', $r['exception'] !== null && is_file($root . '/storage/updates/maintenance.flag'), json_encode($r['exception']));
    }

    // ---------------------------------------------------------------- 7. fix-forward after a migration failure
    $s = 'migration_failed_then_fix_forward';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['migration_fail' => true, 'migration_files' => ['024_new.sql']], $created);
    $r = ue_run($base, 'apply');
    ue_check($s, 'first update: UpdateMigrationFailure', ($r['exception']['class'] ?? '') === 'UpdateMigrationFailure', json_encode($r['exception']));
    ue_check($s, 'run state migration_failed, maintenance on, files stay deployed', (ue_state($root)['phase'] ?? '') === 'migration_failed' && is_file($root . '/storage/updates/maintenance.flag') && ue_snapshot($root) === $deployedSnapshot);
    $r = ue_run($base, 'blockers');
    ue_check($s, 'exit blocked: 1 migration pending', ($r['value'][0][0] ?? '') === 'err_maint_migrations_pending' && ($r['value'][0][1]['count'] ?? '') === '1', json_encode($r['value']));
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit refused while the migration is pending', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_maint_migrations_pending') && is_file($root . '/storage/updates/maintenance.flag'));
    $r = ue_run($base, 'revert_ack');
    ue_check($s, 'Revert refused after a migration failure', $r['exception'] !== null && ue_snapshot($root) === $deployedSnapshot, json_encode($r['exception']));
    // simulate the operator completing the migration on the Database page, then tamper a deployed file
    (new PDO('sqlite:' . $base . '/test.sqlite'))->exec("INSERT INTO schema_migrations(version,checksum) VALUES('024_new.sql','c')");
    file_put_contents($root . '/app/a.php', 'tampered');
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit refused: deployed file does not match the package', ($r['exception']['message'] ?? '') === 'err_maint_files_mismatch{"path":"app\/a.php"}', json_encode($r['exception']));
    file_put_contents($root . '/app/a.php', 'new a');
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit allowed once no migration is pending and files verify', $r['exception'] === null, json_encode($r['exception']));
    ue_check($s, 'run state cleared, maintenance off, history resolved + maintenance_disabled', ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag') && array_slice(ue_hist($root), -2) === ['resolved', 'maintenance_disabled'], implode(',', ue_hist($root)));

    $s = 'fix_forward_success';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    $prevState = ['format' => 1, 'kind' => 'apply', 'update_id' => '20261121-100000-bbbbbbbb', 'from' => '1.5.9', 'to' => '1.6.0', 'phase' => 'migration_failed', 'backup' => ''];
    file_put_contents($root . '/storage/updates/run-state.json', json_encode($prevState));
    file_put_contents($root . '/storage/updates/maintenance.flag', '{"from":"1.5.9","to":"1.6.0"}');
    $r = ue_run($base, 'apply');
    ue_check($s, 'fix-forward update allowed and applied', $r['exception'] === null && ue_snapshot($root) === $deployedSnapshot, json_encode($r['exception']));
    ue_check($s, 'earlier migration_failed resolved: state and flag removed', ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'));

    $s = 'fix_forward_early_failure';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['dump' => 'corrupt'], $created);
    file_put_contents($root . '/storage/updates/run-state.json', json_encode($prevState));
    file_put_contents($root . '/storage/updates/maintenance.flag', '{"from":"1.5.9","to":"1.6.0"}');
    $r = ue_run($base, 'apply');
    ue_check($s, 'fix-forward stopped by the dump check', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_db_backup_invalid'));
    $st = ue_state($root);
    ue_check($s, 'earlier migration_failed state restored after the verified rollback', ($st['phase'] ?? '') === 'migration_failed' && ($st['update_id'] ?? '') === '20261121-100000-bbbbbbbb', json_encode($st));
    ue_check($s, 'earlier maintenance flag restored byte for byte', ue_read($root . '/storage/updates/maintenance.flag') === '{"from":"1.5.9","to":"1.6.0"}');

    // ---------------------------------------------------------------- 8. manual maintenance flag survives an update
    $s = 'manual_flag_preserved';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    file_put_contents($root . '/storage/updates/maintenance.flag', 'manual maintenance 2026-11-22T00:00:00+00:00');
    $r = ue_run($base, 'apply');
    ue_check($s, 'applied', $r['exception'] === null, json_encode($r['exception']));
    ue_check($s, 'manual maintenance flag put back after the update', ue_read($root . '/storage/updates/maintenance.flag') === 'manual maintenance 2026-11-22T00:00:00+00:00');
    $r = ue_run($base, 'unit_flag_manual');
    ue_check($s, 'update_flag_is_manual(): plain text = manual, JSON = updater', $r['value'] === [true, true, false, false], json_encode($r['value']));

    // ---------------------------------------------------------------- 9. interrupted during the backup phase (SIGKILL)
    $s = 'killed_in_backup';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['block_in' => 'backup'], $created);
    $killed = ue_apply_and_kill($base, static fn (): bool => is_file($base . '/blocked'));
    ue_check($s, 'child killed with SIGKILL while blocked in the backup phase', $killed);
    ue_check($s, 'after the kill: run state phase backup, maintenance on, files unchanged', (ue_state($root)['phase'] ?? '') === 'backup' && is_file($root . '/storage/updates/maintenance.flag'));
    $expectNoChange($s, $root);
    $r = ue_run($base, 'interrupted');
    ue_check($s, 'detected as interrupted (lock free, running phase recorded)', ($r['value']['phase'] ?? '') === 'backup');
    $r = ue_run($base, 'exit');
    ue_check($s, 'maintenance cannot be switched off before recovery', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_interrupted_recover'), json_encode($r['exception']));
    ue_opt($base, []);
    $r = ue_run($base, 'recover');
    ue_check($s, 'recovery outcome = recovered', $r['value'] === 'recovered' && $r['exception'] === null, json_encode($r));
    $expectNoChange($s, $root);
    ue_check($s, 'run state and maintenance flag removed, history started, interrupted, recovered', ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag') && ue_hist($root) === ['started', 'interrupted', 'recovered'], implode(',', ue_hist($root)));
    $r = ue_run($base, 'apply');
    ue_check($s, 'a new update can run afterwards', $r['exception'] === null && ue_snapshot($root) === $deployedSnapshot, json_encode($r['exception']));

    // ---------------------------------------------------------------- 10. interrupted during the deploy phase (SIGKILL)
    $s = 'killed_in_deploy';
    if (!function_exists('posix_mkfifo')) {
        $GLOBALS['ue_skips']++;
        echo "SKIP [{$s}] posix_mkfifo() unavailable: cannot block the swap\n";
    } else {
        [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
        posix_mkfifo($root . '/public/index.php.fnupdate.tmp', 0644); // the swap of the 3rd file blocks here
        $killed = ue_apply_and_kill($base, static fn (): bool => (ue_state($root)['phase'] ?? '') === 'deploy' && ue_read($root . '/app/new/b.php') === 'new b');
        ue_check($s, 'child killed with SIGKILL in the middle of the swap', $killed);
        $snap = ue_snapshot($root);
        ue_check($s, 'partial installation after the kill (a.php and b.php new, index.php old, VERSION old)', $snap['app/a.php'] === 'new a' && $snap['app/new/b.php'] === 'new b' && $snap['public/index.php'] === 'old index' && $snap['VERSION'] === "1.6.0\n", json_encode($snap));
        ue_check($s, 'maintenance stays on after the kill', is_file($root . '/storage/updates/maintenance.flag'));
        $r = ue_run($base, 'exit');
        ue_check($s, 'maintenance cannot be switched off on the partial installation', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_interrupted_recover') && is_file($root . '/storage/updates/maintenance.flag'));
        $r = ue_run($base, 'apply');
        ue_check($s, 'a new update is refused until recovery', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_state_unresolved'));
        // the lock held by another process blocks the recovery
        $holder = fopen($root . '/storage/updates/update.lock', 'c');
        flock($holder, LOCK_EX);
        $r = ue_run($base, 'recover');
        ue_check($s, 'recovery refused while another process holds the lock', ($r['exception']['message'] ?? '') === 'err_update_running');
        flock($holder, LOCK_UN);
        fclose($holder);
        $r = ue_run($base, 'recover');
        ue_check($s, 'recovery outcome = rolled_back', $r['value'] === 'rolled_back' && $r['exception'] === null, json_encode($r));
        $expectNoChange($s, $root);
        ue_check($s, 'temporary pipe/copy of the interrupted swap removed', !file_exists($root . '/public/index.php.fnupdate.tmp'));
        ue_check($s, 'history started, interrupted, rolled back; state and flag removed', ue_hist($root) === ['started', 'interrupted', 'rolled back'] && ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'), implode(',', ue_hist($root)));
        $bk = (glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
        $reports = glob($bk . '/rollback-report-*.json') ?: [];
        $rep = $reports === [] ? [] : (array)json_decode((string)file_get_contents(end($reports)), true);
        ue_check($s, 'verified rollback report of kind recovery', ($rep['kind'] ?? '') === 'recovery' && ($rep['result'] ?? '') === 'verified');
        $r = ue_run($base, 'apply');
        ue_check($s, 'the same package can be applied after recovery', $r['exception'] === null && ue_snapshot($root) === $deployedSnapshot, json_encode($r['exception']));
    }

    // ---------------------------------------------------------------- 11. interrupted during the migrations (SIGKILL)
    $s = 'killed_in_migrations';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['block_in' => 'migrations', 'migration_files' => ['024_first.sql', '025_second.sql']], $created);
    $killed = ue_apply_and_kill($base, static fn (): bool => is_file($base . '/blocked'));
    ue_check($s, 'child killed with SIGKILL during the migrations', $killed);
    ue_check($s, 'run state phase migrations, maintenance on', (ue_state($root)['phase'] ?? '') === 'migrations' && is_file($root . '/storage/updates/maintenance.flag'));
    ue_opt($base, ['migration_files' => ['024_first.sql', '025_second.sql']]);
    $r = ue_run($base, 'recover');
    ue_check($s, 'recovery outcome = migration_failed (nothing restored)', $r['value'] === 'migration_failed', json_encode($r));
    ue_check($s, 'files stay deployed, maintenance stays on, state migration_failed', ue_snapshot($root) === $deployedSnapshot && is_file($root . '/storage/updates/maintenance.flag') && (ue_state($root)['phase'] ?? '') === 'migration_failed');
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit refused: 1 migration still pending (025_second.sql)', ($r['exception']['message'] ?? '') === 'err_maint_migrations_pending{"count":"1"}', json_encode($r['exception']));
    (new PDO('sqlite:' . $base . '/test.sqlite'))->exec("INSERT INTO schema_migrations(version,checksum) VALUES('025_second.sql','c')");
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit allowed once migrations are complete and files verify', $r['exception'] === null && !file_exists($root . '/storage/updates/maintenance.flag'), json_encode($r['exception']));

    // ---------------------------------------------------------------- 12. rollback_incomplete blocks the exit
    $s = 'exit_rollback_incomplete';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    file_put_contents($root . '/storage/updates/run-state.json', json_encode(['format' => 1, 'update_id' => '20261121-100000-cccccccc', 'from' => '1.6.0', 'to' => '1.6.1', 'phase' => 'rollback_incomplete', 'backup' => '']));
    file_put_contents($root . '/storage/updates/maintenance.flag', '{"rollback_incomplete":"20261121-100000-cccccccc"}');
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit refused with err_maint_rollback_incomplete', ($r['exception']['message'] ?? '') === 'err_maint_rollback_incomplete' && is_file($root . '/storage/updates/maintenance.flag'));
    ue_check($s, 'refusal audited', (array_slice(ue_audit($root), -1)[0]['operation'] ?? '') === 'maintenance_off');
    $r = ue_run($base, 'recover');
    ue_check($s, 'nothing to recover (not an interrupted run)', ($r['exception']['message'] ?? '') === 'err_update_nothing_to_recover');

    // ---------------------------------------------------------------- 13. audit log is never truncated
    $s = 'audit_not_truncated';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    $r = ue_run($base, 'history_many');
    $hist = json_decode((string)ue_read($root . '/storage/updates/history/updates.json'), true);
    ue_check($s, 'updates.json keeps the latest 100, audit.log keeps all 150', is_array($hist) && count($hist) === 100 && count(ue_audit($root)) === 150);
    ue_check($s, 'audit.log is 0640', substr(sprintf('%o', fileperms($root . '/storage/updates/history/audit.log')), -4) === '0640');

    // ---------------------------------------------------------------- 14. unit checks
    $s = 'unit';
    $r = ue_run($base, 'unit_safe_path');
    ue_check($s, 'update_safe_path refuses public/install (and keeps the other rules)', $r['value'] === ['public/install/index.php' => false, 'public/install' => false, 'public/installer.php' => true, 'app/install/x.php' => true, 'storage/x' => false, 'app/core/x.php' => true], json_encode($r['value']));
    $r = ue_run($base, 'unit_verify_deleted');
    ue_check($s, 'update_verify_deployed fails when a deleted path still exists', ($r['exception']['message'] ?? '') === 'err_post_integrity{"path":"still-here.txt"}', json_encode($r['exception']));

    // ---------------------------------------------------------------- 16. round 2: the run state itself cannot be written
    $s = 'state_write_fail_prepare';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    mkdir($root . '/storage/updates/run-state.json.tmp'); // every run-state write fails from the start
    $r = ue_run($base, 'apply');
    ue_check($s, 'update stopped with err_update_state_write', ($r['exception']['message'] ?? '') === 'err_update_state_write', json_encode($r['exception']));
    $expectNoChange($s, $root);
    ue_check($s, 'no maintenance flag, no dump taken, no run state', !file_exists($root . '/storage/updates/maintenance.flag') && ($r['calls']['migration_backup'] ?? -1) === 0 && ue_state($root) === null);
    ue_check($s, 'history started, failed, rolled back', ue_hist($root) === ['started', 'failed', 'rolled back'], implode(',', ue_hist($root)));

    $s = 'state_write_fail_deploy';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['block_state_in' => 'backup'], $created);
    $r = ue_run($base, 'apply');
    ue_check($s, 'the "deploy" phase cannot be recorded: update stopped with err_update_state_write', ($r['exception']['message'] ?? '') === 'err_update_state_write', json_encode($r['exception']));
    $expectNoChange($s, $root);
    ue_check($s, 'migrations never called; maintenance off; run state removed', ($r['calls']['run_pending_migrations'] ?? -1) === 0 && !file_exists($root . '/storage/updates/maintenance.flag') && ue_state($root) === null);
    ue_check($s, 'history started, failed, rolled back', ue_hist($root) === ['started', 'failed', 'rolled back'], implode(',', ue_hist($root)));

    $s = 'state_write_fail_migration_failed';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, ['migration_fail' => true, 'block_state_in' => 'migrations', 'migration_files' => ['024_new.sql']], $created);
    $r = ue_run($base, 'apply');
    ue_check($s, 'UpdateMigrationFailure still reported', ($r['exception']['class'] ?? '') === 'UpdateMigrationFailure', json_encode($r['exception']));
    ue_check($s, '"migration_failed" not recorded: the state keeps phase migrations; maintenance on; files stay deployed', (ue_state($root)['phase'] ?? '') === 'migrations' && is_file($root . '/storage/updates/maintenance.flag') && ue_snapshot($root) === $deployedSnapshot, json_encode(ue_state($root)));
    ue_check($s, 'history still says migration_failed', array_slice(ue_hist($root), -1) === ['migration_failed']);
    rmdir($root . '/storage/updates/run-state.json.tmp');
    $r = ue_run($base, 'exit');
    ue_check($s, 'maintenance exit refused (treated as an interrupted run)', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_interrupted_recover'), json_encode($r['exception']));
    ue_opt($base, ['migration_files' => ['024_new.sql']]);
    $r = ue_run($base, 'recover');
    ue_check($s, 'recovery converts it to migration_failed without restoring files', $r['value'] === 'migration_failed' && (ue_state($root)['phase'] ?? '') === 'migration_failed' && ue_snapshot($root) === $deployedSnapshot && is_file($root . '/storage/updates/maintenance.flag'), json_encode($r));
    $r = ue_run($base, 'exit');
    ue_check($s, 'exit still refused while the migration is pending', ($r['exception']['message'] ?? '') === 'err_maint_migrations_pending{"count":"1"}', json_encode($r['exception']));

    $s = 'state_write_fail_rollback_incomplete';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    $rbState = ['format' => 1, 'kind' => 'apply', 'update_id' => '20261122-050000-dddddddd', 'from' => '1.6.0', 'to' => '1.6.1', 'phase' => 'rollback', 'backup' => '', 'stage' => ''];
    file_put_contents($root . '/storage/updates/run-state.json', json_encode($rbState));
    file_put_contents($root . '/storage/updates/maintenance.flag', '{"from":"1.6.0","to":"1.6.1"}');
    mkdir($root . '/storage/updates/run-state.json.tmp');
    $r = ue_run($base, 'unit_conclude_incomplete');
    ue_check($s, 'update_rollback_conclude() reports the rollback as not verified', $r['value'] === false && $r['exception'] === null, json_encode($r));
    ue_check($s, '"rollback_incomplete" not recorded: the state keeps phase rollback; maintenance flag kept', (ue_state($root)['phase'] ?? '') === 'rollback' && is_file($root . '/storage/updates/maintenance.flag'));
    ue_check($s, 'history says rollback_incomplete', array_slice(ue_hist($root), -1) === ['rollback_incomplete'], implode(',', ue_hist($root)));
    rmdir($root . '/storage/updates/run-state.json.tmp');
    $r = ue_run($base, 'interrupted');
    ue_check($s, 'the kept phase rollback is detected as an interrupted run (recovery will retry it)', ($r['value']['phase'] ?? '') === 'rollback');
    $r = ue_run($base, 'exit');
    ue_check($s, 'maintenance exit refused', str_starts_with((string)($r['exception']['message'] ?? ''), 'err_update_interrupted_recover'));

    // recovery of a phase-"rollback" state with a REAL inventory: a run killed in the swap, whose state is then set to
    // "rollback" (the state a rollback in progress records) to exercise the retry path of the recovery.
    $s = 'recover_phase_rollback';
    if (!function_exists('posix_mkfifo')) {
        $GLOBALS['ue_skips']++;
        echo "SKIP [{$s}] posix_mkfifo() unavailable\n";
    } else {
        [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
        posix_mkfifo($root . '/public/index.php.fnupdate.tmp', 0644);
        $killed = ue_apply_and_kill($base, static fn (): bool => (ue_state($root)['phase'] ?? '') === 'deploy' && ue_read($root . '/app/new/b.php') === 'new b');
        ue_check($s, 'child killed in the swap (real partial installation)', $killed && ue_read($root . '/app/a.php') === 'new a');
        $st = ue_state($root);
        $st['phase'] = 'rollback';
        file_put_contents($root . '/storage/updates/run-state.json', json_encode($st));
        $r = ue_run($base, 'recover');
        ue_check($s, 'recovery from phase rollback = rolled_back', $r['value'] === 'rolled_back', json_encode($r));
        $expectNoChange($s, $root);
        ue_check($s, 'state and flag removed after the verified retry', ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'));
    }

    // interruption AFTER "deploy" is recorded and BEFORE the first file is swapped
    $s = 'killed_before_first_swap';
    if (!function_exists('posix_mkfifo')) {
        $GLOBALS['ue_skips']++;
        echo "SKIP [{$s}] posix_mkfifo() unavailable\n";
    } else {
        [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
        posix_mkfifo($root . '/app/a.php.fnupdate.tmp', 0644); // the very first swap blocks
        $killed = ue_apply_and_kill($base, static fn (): bool => (ue_state($root)['phase'] ?? '') === 'deploy');
        ue_check($s, 'child killed with phase deploy recorded', $killed);
        $expectNoChange($s, $root);
        $r = ue_run($base, 'recover');
        ue_check($s, 'recovery = rolled_back (inventory present)', $r['value'] === 'rolled_back', json_encode($r));
        $bk = (glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
        $reports = glob($bk . '/rollback-report-*.json') ?: [];
        $rep = $reports === [] ? [] : (array)json_decode((string)file_get_contents(end($reports)), true);
        $ops = array_unique(array_column((array)($rep['operations'] ?? []), 'op'));
        sort($ops);
        ue_check($s, 'verified report with nothing written: only intact/absent operations', ($rep['result'] ?? '') === 'verified' && $ops === ['absent', 'intact'], json_encode($ops));
        $expectNoChange($s, $root);
        ue_check($s, 'pipe removed; state and flag removed', !file_exists($root . '/app/a.php.fnupdate.tmp') && ue_state($root) === null && !file_exists($root . '/storage/updates/maintenance.flag'));
    }

    // ---------------------------------------------------------------- 14b. invalid packages (real update_manifest())
    $s = 'invalid_packages';
    [$base, $root] = ue_setup($tmp, $source, $fixture, $initial, $package, [], $created);
    mkdir($base . '/zips');
    $mk = static function (string $name, array $entries, ?array $manifest) use ($base): void {
        $z = new ZipArchive();
        $z->open($base . '/zips/' . $name . '.zip', ZipArchive::CREATE);
        foreach ($entries as $rel => $content) {
            $z->addFromString($rel, $content);
        }
        if ($manifest !== null) {
            $z->addFromString('manifest.json', json_encode($manifest));
        }
        $z->close();
    };
    $ok = ['app' => 'fnControl', 'version' => '1.6.1', 'requires' => '1.6.0', 'files' => [['path' => 'app/a.php', 'sha256' => hash('sha256', 'new a')]]];
    $mk('valid', ['app/a.php' => 'new a'], $ok);
    $mk('no_manifest', ['app/a.php' => 'new a'], null);
    $mk('bad_checksum', ['app/a.php' => 'tampered'], $ok);
    $mk('missing_file', [], $ok);
    $mk('undeclared_entry', ['app/a.php' => 'new a', 'app/extra.php' => 'x'], $ok);
    $mk('unsafe_path', ['app/a.php' => 'new a', '../evil.php' => 'x'], ['files' => [['path' => 'app/a.php', 'sha256' => hash('sha256', 'new a')], ['path' => '../evil.php', 'sha256' => hash('sha256', 'x')]]] + $ok);
    $mk('installer_path', ['public/install/index.php' => 'x'], ['files' => [['path' => 'public/install/index.php', 'sha256' => hash('sha256', 'x')]]] + $ok);
    $mk('storage_path', ['storage/x.php' => 'x'], ['files' => [['path' => 'storage/x.php', 'sha256' => hash('sha256', 'x')]]] + $ok);
    $mk('wrong_app', ['app/a.php' => 'new a'], ['app' => 'other'] + $ok);
    $mk('bad_version', ['app/a.php' => 'new a'], ['version' => '1.6'] + $ok);
    $mk('duplicate_path', ['app/a.php' => 'new a'], ['files' => [$ok['files'][0], $ok['files'][0]]] + $ok);
    $mk('migration_not_shipped', ['app/a.php' => 'new a'], ['migrations' => ['024_x.sql']] + $ok);
    file_put_contents($base . '/zips/not_a_zip.zip', 'this is not a zip');
    $r = ue_run($base, 'validate_set');
    $v = (array)$r['value'];
    ue_check($s, 'control: a well-formed package is accepted', ($v['valid'] ?? '') === 'ok', json_encode($v));
    $expect = ['no_manifest' => 'err_manifest_missing', 'bad_checksum' => 'err_manifest_hash', 'missing_file' => 'err_manifest_missing_file', 'undeclared_entry' => 'err_zip_undeclared',
        'unsafe_path' => 'err_zip_path', 'installer_path' => 'err_zip_path', 'storage_path' => 'err_zip_path', 'wrong_app' => 'err_manifest_structure', 'bad_version' => 'err_manifest_structure',
        'duplicate_path' => 'err_manifest_duplicate', 'migration_not_shipped' => 'err_manifest_migration', 'not_a_zip' => 'err_zip_corrupt'];
    foreach ($expect as $name => $prefix) {
        ue_check($s, "{$name} refused with {$prefix}", str_starts_with((string)($v[$name] ?? ''), $prefix), (string)($v[$name] ?? 'missing'));
    }

    // ---------------------------------------------------------------- 15. static checks of the page and the database page
    $s = 'static';
    $view = (string)file_get_contents($repo . '/app/views/system-update.php');
    $dbView = (string)file_get_contents($repo . '/app/views/update-database.php');
    ue_check($s, 'apply verifies the validated zip (incoming path, SHA-256, version)', str_contains($view, "'zip_sha256'=>(string)hash_file('sha256',\$dest)") && str_contains($view, "hash_equals((string)(\$plan['zip_sha256']??'')") && str_contains($view, "err_update_plan_changed"));
    ue_check($s, 'apply no longer writes its own "started" entry (the run records it with its update_id)', !str_contains($view, "update_history_add('started'"));
    ue_check($s, 'manual maintenance off removes only a manual flag', str_contains($view, "update_flag_is_manual((string)@file_get_contents(\$flag))"));
    ue_check($s, 'Revert passes the schema acknowledgement; recover action present', str_contains($view, "!empty(\$_POST['understand_schema'])") && str_contains($view, "\$action==='recover'"));
    ue_check($s, 'database page runs migrations only under the update lock and not on an unresolved run', str_contains($dbView, '$updateLock=update_lock_acquire();') && str_contains($dbView, "update_lock_release(\$updateLock)") && str_contains($dbView, "err_update_state_unresolved"));
    foreach (['en', 'pt', 'nl'] as $lang) {
        $T = require $repo . '/lang/' . $lang . '.php';
        $missing = array_filter(['err_update_state_write', 'err_maint_migrations_pending', 'err_revert_schema_ack', 'update_recover_button', 'update_status_interrupted', 'update_phase_deploy', 'update_recover_result_rolled_back'], static fn (string $k): bool => !isset($T[$k]) || $T[$k] === '');
        ue_check($s, "new texts exist in {$lang}", $missing === [], implode(',', $missing));
    }
} catch (Throwable $e) {
    ue_check('internal', 'test ran without an internal error', false, $e->getMessage() . ' @' . $e->getLine());
} finally {
    foreach ($created as $dir) {
        ue_rmtree($dir);
    }
}

echo "update engine hardening: {$GLOBALS['ue_checks']} checks, {$GLOBALS['ue_skips']} skipped, {$GLOBALS['ue_failures']} failed\n";
exit($GLOBALS['ue_failures'] === 0 ? 0 : 1);
