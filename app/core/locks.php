<?php
declare(strict_types=1);

/*
 * DB-01: named locks (GET_LOCK) are server-wide in MariaDB/MySQL, so two installations sharing one database server
 * used to wait on each other's "cmr_shipment_write" lock. Every lock name now carries the schema it protects.
 *
 * - The full name stays within the 64-character limit: "<schema>.<name>" when it fits, otherwise a 16-character hash
 *   of the schema stands in for it ("<hash>.<name>"). Lock names given here are at most 47 characters.
 * - db_named_lock() returns false when the lock is not obtained (timeout, error); callers refuse the operation.
 * - db_named_unlock() releases only the locks the matching db_named_lock() call actually obtained.
 *
 * Rolling update: processes still running the previous code take the old, unscoped names. For a grace period after
 * this code first runs on a database (FN_LOCK_LEGACY_GRACE seconds, recorded in the setting named_lock_scope_since),
 * the legacy name is taken first as well, so an old and a new process can never hold "the" lock at the same time.
 * After the grace period no process of the previous version can still be running, and only the scoped name is used.
 */
const FN_LOCK_LEGACY_GRACE = 86400;
const FN_LOCK_NAME_MAX = 47;

/** The schema (database) a connection works in: the configured name for db(), DATABASE() for any other connection. */
function db_schema_name(PDO $pdo): string
{
    static $map = null;
    $map ??= new WeakMap();
    if (isset($map[$pdo])) return $map[$pdo];
    $name = '';
    if (function_exists('db') && isset($GLOBALS['CONFIG']['db']['name'])) {
        try { if (db() === $pdo) $name = (string)$GLOBALS['CONFIG']['db']['name']; } catch (Throwable $e) { /* no configured connection */ }
    }
    if ($name === '') {
        try { $name = (string)$pdo->query('SELECT DATABASE()')->fetchColumn(); } catch (Throwable $e) { $name = ''; }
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

/** True while processes of the previous version (unscoped lock names) may still be running against this database. */
function db_lock_legacy_window(): bool
{
    try {
        $since = (int)setting('named_lock_scope_since', '0');
        if ($since <= 0) { save_setting('named_lock_scope_since', (string)time()); return true; }
        return time() - $since < FN_LOCK_LEGACY_GRACE;
    } catch (Throwable $e) {
        return true; // cannot tell: keep excluding the previous version too
    }
}

/** @return WeakMap<PDO, array<string, list<list<string>>>> the locks each connection holds, per logical name (a stack per nested call) */
function db_named_lock_registry(): WeakMap
{
    static $held = null;
    return $held ??= new WeakMap();
}

/**
 * Take the named lock $name (schema-scoped). $legacyName is the unscoped name the previous version used, taken first
 * during the rolling-update grace period. Returns false (holding nothing) when any part cannot be obtained.
 */
function db_named_lock(PDO $pdo, string $name, int $timeoutSeconds, ?string $legacyName = null): bool
{
    // names go into the SQL text (no placeholders, so the statement also works through the test doubles): only
    // [A-Za-z0-9_$.:-] is ever accepted, checked here and in db_lock_name()
    if ($legacyName !== null && !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $legacyName)) throw new InvalidArgumentException('Invalid lock name: ' . $legacyName);
    $names = [];
    if ($legacyName !== null && db_lock_legacy_window()) $names[] = $legacyName;
    $names[] = db_lock_name($pdo, $name);
    $got = [];
    foreach ($names as $lockName) {
        $ok = false;
        try { $ok = (int)$pdo->query("SELECT GET_LOCK('" . $lockName . "'," . max(0, $timeoutSeconds) . ')')->fetchColumn() === 1; }
        catch (Throwable $e) { $ok = false; }
        if (!$ok) {
            foreach (array_reverse($got) as $taken) { try { $pdo->query("SELECT RELEASE_LOCK('" . $taken . "')"); } catch (Throwable $e) {} }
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
    if (empty($entry[$name])) return;
    $got = array_pop($entry[$name]);
    if (!$entry[$name]) unset($entry[$name]);
    $registry[$pdo] = $entry;
    foreach (array_reverse($got) as $lockName) {
        try { $pdo->query("SELECT RELEASE_LOCK('" . $lockName . "')"); } catch (Throwable $e) { /* connection gone: the lock ended with it */ }
    }
}
