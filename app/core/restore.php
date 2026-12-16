<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/backup.php';

/*
 * 2.10.0: checking and restoring a database backup (bin/fncontrol-restore.php). Command line only.
 *
 * Accepts both formats:
 * - format 2 (2.10.0+): header, triggers and end marker inside the dump, manifest next to it;
 * - format 1 (2.3.0-2.9.3): tables and rows only. Those dumps do not restore as they are (tables in alphabetical
 *   order with foreign keys, a value given for the generated column shipment_refs.crn_unique, no character set),
 *   so the tool sets FOREIGN_KEY_CHECKS=0, a non-strict sql_mode and utf8mb4 itself, and re-creates the history
 *   triggers from sql/schema.sql afterwards.
 * The target database must be empty; nothing is ever dropped or overwritten. Encrypted dumps (.fncb) are decrypted
 * first, on the computer that holds the private key (bin/fncontrol-backup-decrypt.php); never on the server.
 */

final class RestoreException extends RuntimeException
{
}

/**
 * The statements of a dump, one at a time (a statement ends with a line that ends with ";"). Comment lines between
 * statements are skipped. Yields [statement, line number].
 * @return Generator<int, array{0:string,1:int}>
 */
function restore_statements(string $gzPath): Generator
{
    $gz = @gzopen($gzPath, 'rb');
    if ($gz === false) {
        throw new RestoreException('cannot open ' . basename($gzPath) . ' as gzip');
    }
    try {
        $buf = '';
        $start = 0;
        $n = 0;
        while (!gzeof($gz)) {
            $line = gzgets($gz);
            if ($line === false) {
                throw new RestoreException('read error (damaged gzip?) after line ' . $n);
            }
            $n++;
            $trim = rtrim($line, "\r\n");
            if ($buf === '') {
                if (trim($trim) === '' || str_starts_with($trim, '--')) {
                    yield ['', $n];
                    continue;
                }
                $start = $n;
            }
            $buf .= ($buf === '' ? '' : "\n") . $trim;
            if (str_ends_with(rtrim($trim), ';')) {
                yield [$buf, $start];
                $buf = '';
            }
        }
        if (trim($buf) !== '') {
            throw new RestoreException('the dump ends inside a statement (line ' . $start . '): the file is incomplete');
        }
    } finally {
        gzclose($gz);
    }
}

/** the first line of a dump: format 2 header, or format 1 (no header) */
function restore_dump_format(string $gzPath): int
{
    $gz = @gzopen($gzPath, 'rb');
    if ($gz === false) {
        throw new RestoreException('cannot open ' . basename($gzPath) . ' as gzip');
    }
    $first = (string)gzgets($gz);
    gzclose($gz);
    return preg_match('/^-- fnCtrl-backup format=(\d+)/', $first, $m) === 1 ? (int)$m[1] : 1;
}

/**
 * the manifest next to a dump, or null
 * @return array<mixed>|null
 */
function restore_manifest_for(string $dumpPath): ?array
{
    $path = dirname($dumpPath) . '/' . backup_set_base(basename($dumpPath)) . '.manifest.json';
    if (!is_file($path)) {
        return null;
    }
    $m = json_decode((string)file_get_contents($path), true);
    if (!is_array($m)) {
        throw new RestoreException('the manifest ' . basename($path) . ' is not valid JSON');
    }
    return $m;
}

/**
 * Checks a dump without touching any database.
 * @return array{ok:bool, format:int, tables:array<string,int>, triggers:list<string>, end_marker:bool, manifest:bool, errors:list<string>, warnings:list<string>}
 */
function restore_verify(string $dumpPath): array
{
    $r = ['ok' => false, 'format' => 1, 'tables' => [], 'triggers' => [], 'end_marker' => false, 'manifest' => false, 'errors' => [], 'warnings' => []];
    if (str_ends_with($dumpPath, '.fncb')) {
        $r['errors'][] = 'encrypted backup: decrypt it first on the computer that holds the private key (bin/fncontrol-backup-decrypt.php); it is never decrypted on the server';
        return $r;
    }
    if (!is_file($dumpPath)) {
        $r['errors'][] = 'file not found: ' . $dumpPath;
        return $r;
    }
    try {
        $r['format'] = restore_dump_format($dumpPath);
        $manifest = restore_manifest_for($dumpPath);
        $gz = gzopen($dumpPath, 'rb');
        $last = '';
        if ($gz !== false) {
            while (!gzeof($gz)) {
                $l = gzgets($gz);
                if ($l === false) {
                    break;
                }
                if (trim($l) !== '') {
                    $last = rtrim($l, "\r\n");
                }
            }
            gzclose($gz);
        }
        $r['end_marker'] = str_starts_with($last, FN_BACKUP_END_MARKER);
        foreach (restore_statements($dumpPath) as [$sql]) {
            if ($sql === '') {
                continue;
            }
            if (preg_match('/^INSERT INTO `((?:[^`]|``)+)`/', $sql, $m) === 1) {
                $t = str_replace('``', '`', $m[1]);
                $r['tables'][$t] = ($r['tables'][$t] ?? 0) + 1;
            } elseif (preg_match('/^CREATE TABLE `((?:[^`]|``)+)`/', $sql, $m) === 1) {
                $r['tables'][str_replace('``', '`', $m[1])] ??= 0;
            } elseif (preg_match('/^CREATE\s+TRIGGER\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m) === 1) {
                $r['triggers'][] = $m[1];
            }
        }
        if ($r['format'] >= 2 && !$r['end_marker']) {
            $r['errors'][] = 'the end marker is missing: the backup is incomplete';
        }
        if ($r['format'] < 2) {
            $r['warnings'][] = 'format 1 backup (fnCtrl 2.9.3 or older): it will be restored with foreign key checks off, a non-strict sql_mode and utf8mb4, and the history triggers will be re-created from sql/schema.sql';
        }
        if ($manifest !== null) {
            $r['manifest'] = true;
            $db = to_arr($manifest['database'] ?? []);
            if (!in_array(hash_file('sha256', $dumpPath), [to_str($db['sha256'] ?? ''), to_str($db['plain_sha256'] ?? '')], true)) {
                $r['errors'][] = 'SHA-256 of the dump does not match the manifest';
            }
            foreach (to_arr($db['tables'] ?? []) as $t => $count) {
                if (($r['tables'][(string)$t] ?? -1) !== to_int($count)) {
                    $r['errors'][] = 'table ' . $t . ': ' . ($r['tables'][(string)$t] ?? 0) . ' rows in the dump, ' . to_int($count) . ' in the manifest';
                }
            }
            if (array_map('to_str', to_arr($db['triggers'] ?? [])) !== $r['triggers']) {
                $r['errors'][] = 'triggers differ from the manifest';
            }
        } elseif ($r['format'] >= 2) {
            $r['warnings'][] = 'no manifest next to the dump: hashes and counts cannot be compared';
        }
        if ($r['tables'] === []) {
            $r['errors'][] = 'no tables in the dump';
        }
    } catch (Throwable $e) {
        $r['errors'][] = $e->getMessage();
    }
    $r['ok'] = $r['errors'] === [];
    return $r;
}

/**
 * the history trigger statements of sql/schema.sql (used for format 1 dumps)
 * @return list<string>
 */
function restore_schema_triggers(): array
{
    $schema = (string)file_get_contents(dirname(__DIR__, 2) . '/sql/schema.sql');
    preg_match_all('/^CREATE TRIGGER .*;$/m', $schema, $m);
    return $m[0];
}

/**
 * Checks after a restore, on the restored database: foreign keys, row counts, triggers, migrations.
 * @param array<string,int> $expected rows per table from the dump
 * @param array<mixed>|null $manifest
 * @return array{errors:list<string>, warnings:list<string>, pending_migrations:int}
 */
function restore_validate(PDO $pdo, array $expected, ?array $manifest): array
{
    $errors = [];
    $warnings = [];
    foreach ($expected as $table => $rows) {
        $n = to_int(pdo_query($pdo, 'SELECT COUNT(*) FROM ' . backup_ident($table))->fetchColumn());
        if ($n !== $rows) {
            $errors[] = 'table ' . $table . ': ' . $n . ' rows restored, ' . $rows . ' in the dump';
        }
    }
    $fks = pdo_query($pdo, 'SELECT CONSTRAINT_NAME, TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION');
    $groups = [];
    foreach (fetch_rows($fks) as $f) {
        $key = to_str($f['TABLE_NAME']) . '.' . to_str($f['CONSTRAINT_NAME']);
        $groups[$key]['child'] = to_str($f['TABLE_NAME']);
        $groups[$key]['parent'] = to_str($f['REFERENCED_TABLE_NAME']);
        $groups[$key]['cols'][] = [to_str($f['COLUMN_NAME']), to_str($f['REFERENCED_COLUMN_NAME'])];
    }
    foreach ($groups as $key => $g) {
        $on = [];
        $notNull = [];
        foreach ($g['cols'] as [$c, $p]) {
            $on[] = 'p.' . backup_ident($p) . '=c.' . backup_ident($c);
            $notNull[] = 'c.' . backup_ident($c) . ' IS NOT NULL';
        }
        $sql = 'SELECT COUNT(*) FROM ' . backup_ident($g['child']) . ' c LEFT JOIN ' . backup_ident($g['parent']) . ' p ON ' . implode(' AND ', $on)
            . ' WHERE ' . implode(' AND ', $notNull) . ' AND p.' . backup_ident($g['cols'][0][1]) . ' IS NULL';
        $orphans = to_int(pdo_query($pdo, $sql)->fetchColumn());
        if ($orphans > 0) {
            $errors[] = 'foreign key ' . $key . ': ' . $orphans . ' rows point to a missing ' . $g['parent'] . ' row';
        }
    }
    $triggers = array_map('to_str', pdo_query($pdo, 'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_COLUMN));
    foreach (['history_no_update', 'history_no_delete'] as $t) {
        if (isset($expected['history']) && !in_array($t, $triggers, true)) {
            $errors[] = 'trigger ' . $t . ' is missing: history is not protected';
        }
    }
    $pending = 0;
    if (isset($expected['schema_migrations'])) {
        $done = array_map('to_str', pdo_query($pdo, 'SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
        foreach (glob(dirname(__DIR__, 2) . '/sql/migrations/*.sql') ?: [] as $f) {
            if (!in_array(basename($f), $done, true)) {
                $pending++;
            }
        }
        if ($pending > 0) {
            $warnings[] = $pending . ' migration(s) of this fnCtrl version are not in the backup: open Update database (or run the updater) after the restore';
        }
    }
    if ($manifest !== null && ($manifest['app_version'] ?? '') !== '' && is_file(dirname(__DIR__, 2) . '/VERSION')) {
        $here = trim((string)file_get_contents(dirname(__DIR__, 2) . '/VERSION'));
        if (version_compare(to_str($manifest['app_version']), $here, '>')) {
            $errors[] = 'the backup was made by fnCtrl ' . to_str($manifest['app_version']) . ', newer than this installation (' . $here . ')';
        }
    }
    return ['errors' => $errors, 'warnings' => $warnings, 'pending_migrations' => $pending];
}

/** 2.10.1: rows restored per multi-row INSERT (one statement and one commit per batch instead of one per row) */
const FN_RESTORE_BATCH = 1000;

/**
 * Restores a (decrypted) dump into the EMPTY database $pdo is connected to.
 * 2.10.1: single-row INSERTs are sent in batches of FN_RESTORE_BATCH rows as one multi-row INSERT (all rows of a batch
 * or none); every other statement (DDL, SET, triggers) runs alone. created_tables lists the tables this run created,
 * also when it failed (restore_cleanup() drops exactly those).
 * @return array{ok:bool, format:int, statements:int, tables:array<string,int>, triggers_recreated:int, errors:list<string>, warnings:list<string>, pending_migrations:int, created_tables:list<string>}
 */
function restore_database(PDO $pdo, string $dumpPath): array
{
    $check = restore_verify($dumpPath);
    $report = ['ok' => false, 'format' => $check['format'], 'statements' => 0, 'tables' => $check['tables'], 'triggers_recreated' => 0, 'errors' => $check['errors'], 'warnings' => $check['warnings'], 'pending_migrations' => 0, 'created_tables' => []];
    if (!$check['ok']) {
        return $report;
    }
    $existing = to_int(pdo_query($pdo, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn());
    if ($existing > 0) {
        $report['errors'][] = 'the target database is not empty (' . $existing . ' tables); restore only into an empty database';
        return $report;
    }
    // the same session as a format-2 header; for format 1 it is what makes the dump load at all. Non-strict sql_mode:
    // a value given for a generated column (2.9.3 dumps) is then ignored with a warning instead of an error.
    foreach (backup_session_statements() as $s) {
        $pdo->exec(rtrim($s, ';'));
    }
    // 2.10.1: consecutive single-row INSERTs into the same table (same column list) are sent as one multi-row INSERT
    // of up to FN_RESTORE_BATCH rows (and at most a quarter of max_allowed_packet): one statement, one implicit commit,
    // all its rows or none. Any other statement runs alone, after the pending rows were sent.
    $maxBytes = max(65536, min(4194304, intdiv(to_int(pdo_query($pdo, 'SELECT @@max_allowed_packet')->fetchColumn()), 4)));
    $group = restore_group_new();
    try {
        foreach (restore_statements($dumpPath) as [$sql, $line]) {
            if ($sql === '') {
                continue;
            }
            $stmt = rtrim($sql, "; \n");
            if (preg_match('/^SET\s+SQL_MODE\s*=/i', $stmt) === 1) {
                continue; // keep the restore session's non-strict mode
            }
            if (preg_match('/^(INSERT INTO `(?:[^`]|``)+` \((?:`(?:[^`]|``)+`,)*`(?:[^`]|``)+`\) VALUES )(\(.*\))$/s', $stmt, $m) === 1) {
                if ($group['prefix'] !== $m[1] || count($group['rows']) >= FN_RESTORE_BATCH || $group['bytes'] + strlen($m[2]) > $maxBytes) {
                    restore_group_flush($pdo, $group);
                }
                if ($group['rows'] === []) {
                    $group['prefix'] = $m[1];
                    $group['first'] = $line;
                }
                $group['rows'][] = $m[2];
                $group['bytes'] += strlen($m[2]) + 1;
                $group['last'] = $line;
                $report['statements']++;
                continue;
            }
            restore_group_flush($pdo, $group);
            try {
                $pdo->exec($stmt);
            } catch (PDOException $e) {
                throw new RestoreException('line ' . $line . ': ' . $e->getMessage());
            }
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_$]+)`?/i', $stmt, $m) === 1) {
                $report['created_tables'][] = $m[1];
            }
            $report['statements']++;
        }
        restore_group_flush($pdo, $group);
        if ($check['triggers'] === [] && isset($check['tables']['history'])) {
            foreach (restore_schema_triggers() as $t) {
                $pdo->exec(rtrim($t, ';'));
                $report['triggers_recreated']++;
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $pdo->exec('SET UNIQUE_CHECKS=1');
    } catch (Throwable $e) {
        $report['errors'][] = $e->getMessage();
        return $report;
    }
    $v = restore_validate($pdo, $check['tables'], restore_manifest_for($dumpPath));
    $report['errors'] = array_merge($report['errors'], $v['errors']);
    $report['warnings'] = array_merge($report['warnings'], $v['warnings']);
    $report['pending_migrations'] = $v['pending_migrations'];
    $report['ok'] = $report['errors'] === [];
    if (function_exists('fn_cache_forget')) {
        fn_cache_forget(); // 2.12.1: remembered schema facts may not match the restored database
    }
    return $report;
}

/**
 * 2.10.1: an empty group of rows for one multi-row INSERT
 * @return array{prefix: string, rows: list<string>, bytes: int, first: int, last: int}
 */
function restore_group_new(): array
{
    return ['prefix' => '', 'rows' => [], 'bytes' => 0, 'first' => 0, 'last' => 0];
}

/**
 * 2.10.1: sends the pending rows as one multi-row INSERT (all of them or none) and empties the group
 * @param array{prefix: string, rows: list<string>, bytes: int, first: int, last: int} $group
 * @param-out array{prefix: string, rows: list<string>, bytes: int, first: int, last: int} $group
 */
function restore_group_flush(PDO $pdo, array &$group): void
{
    if ($group['rows'] === []) {
        return;
    }
    try {
        $pdo->exec($group['prefix'] . implode(',', $group['rows']));
    } catch (PDOException $e) {
        throw new RestoreException(($group['first'] === $group['last'] ? 'line ' . $group['first'] : 'lines ' . $group['first'] . '-' . $group['last']) . ': ' . $e->getMessage());
    }
    $group = restore_group_new();
}

/**
 * 2.10.1 (--cleanup): drops exactly the tables a failed restore_database() run created (their triggers go with them),
 * nothing else. Returns the tables dropped and the errors.
 * @param list<string> $tables
 * @return array{dropped: list<string>, errors: list<string>}
 */
function restore_cleanup(PDO $pdo, array $tables): array
{
    $out = ['dropped' => [], 'errors' => []];
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    } catch (Throwable $e) {
        $out['errors'][] = $e->getMessage();
        return $out;
    }
    foreach (array_unique($tables) as $t) {
        if (preg_match('/^[A-Za-z0-9_$]{1,64}$/', $t) !== 1) {
            continue;
        }
        try {
            $pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
            $out['dropped'][] = $t;
        } catch (Throwable $e) {
            $out['errors'][] = $t . ': ' . $e->getMessage();
        }
    }
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    } catch (Throwable) {
    }
    return $out;
}

/** reads exactly $n bytes from a gzip stream (or fewer at the end) */
function restore_gz_read(mixed $gz, int $n): string
{
    $buf = '';
    while (strlen($buf) < $n && is_resource($gz) && !gzeof($gz)) {
        $part = gzread($gz, min(1048576, $n - strlen($buf)));
        if ($part === false || $part === '') {
            break;
        }
        $buf .= $part;
    }
    return $buf;
}

/**
 * Restores the files archive of a backup set (.files.tar.gz, decrypted) into $storageRoot (the installation's storage/
 * folder, or an empty scratch folder for a rehearsal): shipment-files/, uploads/ and, only with $restoreSecrets,
 * secrets/totp.key. Nothing is overwritten: an existing file is refused, except a totp.key with the same content.
 * Every entry is checked against the manifest's SHA-256.
 * 2.13.1 (R-01, issue #50): files already present with the same content are counted in skipped_identical, so a
 * report of "restored: 0" says why (a different existing file still stops the restore with an error).
 * @param array<mixed>|null $manifest
 * @return array{ok:bool, restored:int, skipped_identical:int, errors:list<string>, warnings:list<string>}
 */
function restore_files(string $archive, string $storageRoot, bool $restoreSecrets, ?array $manifest): array
{
    $r = ['ok' => false, 'restored' => 0, 'skipped_identical' => 0, 'errors' => [], 'warnings' => []];
    if (str_ends_with($archive, '.fncb')) {
        $r['errors'][] = 'encrypted files archive: decrypt it first on the computer that holds the private key';
        return $r;
    }
    $expected = to_arr(to_arr($manifest['files'] ?? [])['entries'] ?? []);
    if ($manifest !== null && $expected === []) {
        $r['warnings'][] = 'the manifest lists no files for this archive';
    }
    $mf = to_arr($manifest['files'] ?? []);
    if ($manifest !== null && isset($mf['sha256']) && !in_array(hash_file('sha256', $archive), [to_str($mf['sha256']), to_str($mf['plain_sha256'] ?? '')], true)) {
        $r['errors'][] = 'SHA-256 of the files archive does not match the manifest';
        return $r;
    }
    $gz = @gzopen($archive, 'rb');
    if ($gz === false) {
        $r['errors'][] = 'cannot open the files archive';
        return $r;
    }
    $seen = [];
    try {
        while (true) {
            $h = restore_gz_read($gz, 512);
            if (strlen($h) < 512 || trim($h, "\0") === '') {
                break;
            }
            $name = rtrim(substr($h, 0, 100), "\0");
            $prefix = rtrim(substr($h, 345, 155), "\0");
            $full = $prefix !== '' ? $prefix . '/' . $name : $name;
            $size = (int)octdec(trim(substr($h, 124, 12), "\0 "));
            $data = restore_gz_read($gz, $size);
            if (strlen($data) !== $size) {
                throw new RestoreException('the files archive is truncated at ' . $full);
            }
            if ($size % 512 !== 0) {
                restore_gz_read($gz, 512 - $size % 512);
            }
            if (str_contains($full, '..') || str_starts_with($full, '/') || preg_match('#^(shipment-files/[0-9]{4}/[0-9]{2}/[A-Za-z0-9._-]+|uploads/[A-Za-z0-9._-]+|secrets/totp\.key)$#', $full) !== 1) {
                throw new RestoreException('unexpected entry in the files archive: ' . $full);
            }
            $sha = hash('sha256', $data);
            if ($manifest !== null && (!isset($expected[$full]) || $expected[$full] !== $sha)) {
                throw new RestoreException('entry ' . $full . ' does not match the manifest');
            }
            $seen[$full] = true;
            if ($full === 'secrets/totp.key') {
                if (!$restoreSecrets) {
                    $r['warnings'][] = 'the 2FA key is in the backup but was not restored (use --restore-secrets)';
                    continue;
                }
                $dest = $storageRoot . '/secrets/totp.key';
                if (is_file($dest)) {
                    if (hash_file('sha256', $dest) === $sha) {
                        $r['skipped_identical']++;
                        continue;
                    }
                    throw new RestoreException('a different 2FA key already exists at ' . $dest . '; it is not overwritten');
                }
            } else {
                $dest = $storageRoot . '/' . $full;
                if (is_file($dest)) {
                    if (hash_file('sha256', $dest) === $sha) {
                        $r['skipped_identical']++;
                        continue; // the same file is already there (for example the shipped label logo)
                    }
                    throw new RestoreException('a different file already exists, not overwritten: ' . $full);
                }
            }
            $dir = dirname($dest);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RestoreException('cannot create ' . $dir);
            }
            if (file_put_contents($dest, $data) !== $size) {
                throw new RestoreException('cannot write ' . $dest);
            }
            @chmod($dest, $full === 'secrets/totp.key' ? 0600 : 0640);
            $r['restored']++;
        }
    } catch (Throwable $e) {
        $r['errors'][] = $e->getMessage();
    } finally {
        gzclose($gz);
    }
    foreach (array_keys($expected) as $e) {
        if (!isset($seen[(string)$e])) {
            $r['errors'][] = 'missing in the files archive: ' . $e;
        }
    }
    $r['ok'] = $r['errors'] === [];
    return $r;
}
