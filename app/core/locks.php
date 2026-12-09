<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * DB-01: named locks (GET_LOCK) are server-wide in MariaDB/MySQL, so two installations sharing one database server
 * used to wait on each other's "cmr_shipment_write" lock. Every lock name now carries the schema it protects.
 *
 * - The full name stays within the 64-character limit: "<schema>.<name>" when it fits, otherwise a 16-character hash
 *   of the schema stands in for it ("<hash>.<name>"). Lock names given here are at most 47 characters.
 * - db_named_lock() returns false when the lock is not obtained (timeout, error); callers refuse the operation.
 * - db_named_unlock() releases only the locks the matching db_named_lock() call actually obtained.
 *
 * Rolling update and rollback (D-1): a process of the previous version takes the old, unscoped names. Such a process
 * can only exist shortly after the application files changed: an update, a rollback, a manual copy, or an update that
 * stopped half way. The legacy name is therefore taken as well while the newest status-change time (ctime) of VERSION
 * and app/core/*.php is less than FN_LOCK_LEGACY_GRACE seconds old. ctime is set by the filesystem on every write,
 * rename, copy or restore and cannot be set back by tools that preserve modification times (unzip, cp -a, rsync -a),
 * so a rollback followed by a re-upgrade, however much later, opens the window again. No database state is involved,
 * so nothing has to be reset on rollback. It is checked on every lock call (no cache), so a request still running
 * when files are swapped sees the change too. Outside the window only "<schema>.<name>" is used.
 */
const FN_LOCK_LEGACY_GRACE = 86400;
const FN_LOCK_NAME_MAX = 47;

/** The schema (database) a connection works in: the configured name for db(), DATABASE() for any other connection. */
function db_schema_name(PDO $pdo): string
{
    /** @var WeakMap<PDO,string>|null $map */
    static $map = null;
    if ($map === null) {
        /** @var WeakMap<PDO,string> $fresh */
        $fresh = new WeakMap();
        $map = $fresh;
    }
    if (isset($map[$pdo])) {
        return $map[$pdo];
    }
    $name = '';
    if (function_exists('db') && config_value('db', 'name') !== null) {
        try {
            if (db() === $pdo) {
                $name = to_str(config_value('db', 'name'));
            }
        } catch (Throwable $e) { /* no configured connection */
        }
    }
    if ($name === '') {
        try {
            $name = (string)pdo_query($pdo, 'SELECT DATABASE()')->fetchColumn();
        } catch (Throwable $e) {
            $name = '';
        }
    }
    return $map[$pdo] = $name;
}

/** The server-wide lock name for $name in this connection's schema (at most 64 characters). */
function db_lock_name(PDO $pdo, string $name): string
{
    if ($name === '' || strlen($name) > FN_LOCK_NAME_MAX || !preg_match('/^[A-Za-z0-9_.:-]+$/', $name)) {
        throw new InvalidArgumentException('Invalid lock name: ' . $name);
    }
    $schema = db_schema_name($pdo);
    $full = $schema . '.' . $name;
    return strlen($full) <= 64 && preg_match('/^[A-Za-z0-9_$.:-]+$/', $schema) ? $full : substr(hash('sha256', $schema), 0, 16) . '.' . $name;
}

/** Newest ctime of the files that decide which lock names a process uses (VERSION and app/core/*.php). */
function fn_code_changed_at(): int
{
    // tests set this in-process to simulate "files changed N seconds ago"; nothing outside PHP code can set it
    if (isset($GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'])) {
        return to_int($GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE']);
    }
    $root = dirname(__DIR__, 2);
    $files = array_merge([$root . '/VERSION'], glob(__DIR__ . '/*.php') ?: []);
    clearstatcache();
    $newest = 0;
    foreach ($files as $f) {
        $c = @filectime($f);
        if ($c !== false && $c > $newest) {
            $newest = $c;
        }
    }
    return $newest;
}

/**
 * True while processes of the previous version (unscoped lock names) may still be running: the application files
 * changed less than FN_LOCK_LEGACY_GRACE seconds ago. Unknown change time (0) counts as "may be running".
 */
function db_lock_legacy_window(?int $now = null, ?int $changedAt = null): bool
{
    $changedAt ??= fn_code_changed_at();
    if ($changedAt <= 0) {
        return true;
    }
    return ($now ?? time()) - $changedAt < FN_LOCK_LEGACY_GRACE;
}

/** @return WeakMap<PDO, array<string, list<list<string>>>> the locks each connection holds, per logical name (a stack per nested call) */
function db_named_lock_registry(): WeakMap
{
    /** @var WeakMap<PDO, array<string, list<list<string>>>>|null $held */
    static $held = null;
    if ($held === null) {
        /** @var WeakMap<PDO, array<string, list<list<string>>>> $fresh */
        $fresh = new WeakMap();
        $held = $fresh;
    }
    return $held;
}

/**
 * Take the named lock $name (schema-scoped). $legacyName is the unscoped name the previous version used, taken first
 * during the rolling-update grace period. Returns false (holding nothing) when any part cannot be obtained.
 */
function db_named_lock(PDO $pdo, string $name, int $timeoutSeconds, ?string $legacyName = null): bool
{
    // names go into the SQL text (no placeholders, so the statement also works through the test doubles): only
    // [A-Za-z0-9_$.:-] is ever accepted, checked here and in db_lock_name()
    if ($legacyName !== null && !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $legacyName)) {
        throw new InvalidArgumentException('Invalid lock name: ' . $legacyName);
    }
    $names = [];
    if ($legacyName !== null && db_lock_legacy_window()) {
        $names[] = $legacyName;
    }
    $names[] = db_lock_name($pdo, $name);
    $got = [];
    foreach ($names as $lockName) {
        $ok = false;
        try {
            $ok = (int)pdo_query($pdo, "SELECT GET_LOCK('" . $lockName . "'," . max(0, $timeoutSeconds) . ')')->fetchColumn() === 1;
        } catch (Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            foreach (array_reverse($got) as $taken) {
                try {
                    $pdo->query("SELECT RELEASE_LOCK('" . $taken . "')");
                } catch (Throwable $e) {
                }
            }
            return false;
        }
        $got[] = $lockName;
    }
    $registry = db_named_lock_registry();
    $entry = $registry[$pdo] ?? [];
    $entry[$name][] = $got;
    $registry[$pdo] = $entry;
    return true;
}

/** Release what the last successful db_named_lock($pdo, $name, ...) obtained; nothing when that call did not obtain the lock. */
function db_named_unlock(PDO $pdo, string $name): void
{
    $registry = db_named_lock_registry();
    $entry = $registry[$pdo] ?? [];
    if (empty($entry[$name])) {
        return;
    }
    $got = array_pop($entry[$name]);
    if (!$entry[$name]) {
        unset($entry[$name]);
    }
    $registry[$pdo] = $entry;
    foreach (array_reverse($got) as $lockName) {
        try {
            $pdo->query("SELECT RELEASE_LOCK('" . $lockName . "')");
        } catch (Throwable $e) { /* connection gone: the lock ended with it */
        }
    }
}
