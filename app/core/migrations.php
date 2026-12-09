<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/locks.php';

require_once __DIR__ . '/sql_statements.php';

/** @return list<string> */
function migration_files(): array
{
    $files = glob(dirname(__DIR__, 2).'/sql/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);
    return $files;
}
function migration_table_ready(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(120) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, checksum CHAR(64) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
/** Full database dump into storage/backups. $kind 'scheduled' is used by bin/fncontrol-backup.php (2.3.0, M4). */
function migration_backup(string $kind = 'before-migrations', string $source = 'web'): string
{
    $pdo = db();
    $dir = dirname(__DIR__, 2).'/storage/backups';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException(t('err_backup_dir'));
    }
    $name = 'cmr-'.($kind === 'scheduled' ? 'scheduled' : 'before-migrations').'-'.date('Ymd-His').'.sql.gz';
    $path = $dir.'/'.$name;
    $gz = gzopen($path, 'wb9');
    if (!$gz) {
        throw new RuntimeException(t('err_backup_db'));
    }
    try {
        $tables = pdo_query($pdo, 'SHOW FULL TABLES WHERE Table_type="BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $row) {
            $table = (string)$row[0];
            $q = pdo_query($pdo, 'SHOW CREATE TABLE `'.str_replace('`', '``', $table).'`')->fetch(PDO::FETCH_NUM);
            if ($q === false) {
                throw new RuntimeException(t('err_backup_db'));
            }gzwrite($gz, "-- Table ".$table."\n".to_str($q[1]).";\n");
            $rows = pdo_query($pdo, 'SELECT * FROM `'.str_replace('`', '``', $table).'`');
            while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
                $cols = array_map(fn ($c) => '`'.str_replace('`', '``', $c).'`', array_keys($r));
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote(to_str($v)), array_values($r));
                gzwrite($gz, 'INSERT INTO `'.$table.'` ('.implode(',', $cols).') VALUES ('.implode(',', $vals).");\n");
            }
        }
    } finally {
        gzclose($gz);
    }
    chmod($path, 0640);
    require_once __DIR__ . '/backup_crypto.php';
    // encrypted to the configured public key (the plain file is removed), then old backups pruned
    $publicKey = backup_public_key();
    $encrypted = false;
    if ($publicKey !== null) {
        if (!backup_crypto_available()) {
            throw new RuntimeException(t('err_backup_encryption_unavailable'));
        }
        try {
            backup_encrypt_file($path, $path.'.fncb', $publicKey);
        } catch (Throwable $e) {
            @unlink($path.'.fncb');
            @unlink($path);
            throw $e;
        }
        @unlink($path);
        $name .= '.fncb';
        $path .= '.fncb';
        chmod($path, 0640);
        $encrypted = true;
    }
    try {
        backup_prune($dir, backup_retention_days());
    } catch (Throwable $e) {
        error_log('[fnControl][backup] prune failed: '.$e->getMessage());
    }
    if (function_exists('add_history')) {
        try {
            add_history(null, 'Backup created', null, $name, null, $encrypted ? 'Encrypted backup created' : '', $source);
        } catch (Throwable $e) {
        }
    }
    return $name;
}
/**
 * Runs the pending migrations in file-name order. every pending file is read and split with the
 * shared splitter (sql_split_statements) using the sql_mode of the connection that executes them, BEFORE the first
 * statement of any migration runs; an unreadable file or unsupported SQL in any pending file stops everything.
 * Only migration_table_ready() (CREATE TABLE IF NOT EXISTS schema_migrations) runs before that pre-analysis.
 * @return list<string> the versions that were applied
 */
function run_pending_migrations(): array
{
    // two runs at the same time (two admins, or the web and the command line) could both
    // read the same "pending" list and apply the same DDL twice. One named lock, held for the whole run, prevents that.
    // The session sql_mode is still read first (before anything else touches the database); then the lock is taken
    // without waiting, so a second run is refused with a clear message instead of queueing up.
    $pdo = db();
    $sqlMode = sql_session_mode($pdo);
    // DB-01: the lock name is scoped to this schema (two installations on one server no longer block each other);
    // the previous version's unscoped name 'fncontrol_migrations' is taken too during the update grace period.
    if (!db_named_lock($pdo, 'fncontrol_migrations', 0, 'fncontrol_migrations')) {
        throw new RuntimeException(t('err_db_update_running'));
    }
    try {
        return run_pending_migrations_locked($pdo, $sqlMode);
    } finally {
        db_named_unlock($pdo, 'fncontrol_migrations'); // a lost connection ends the lock with it
    }
}

/** @return list<string> applied migration file names */
function run_pending_migrations_locked(PDO $pdo, string $sqlMode): array
{
    migration_table_ready();
    $done = pdo_query($pdo, 'SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $plan = [];
    foreach (migration_files() as $file) {
        $version = basename($file);
        if (in_array($version, $done, true)) {
            continue;
        }
        // is_file(): file_get_contents() on a folder returns "" (not false) and would look like an empty migration.
        $sql = is_file($file) ? @file_get_contents($file) : false;
        if ($sql === false) {
            throw new MigrationSyntaxException($version . ': the migration file could not be read; no SQL was executed');
        }
        $plan[] = ['version' => $version, 'checksum' => hash('sha256', $sql), 'statements' => sql_split_statements($sql, $sqlMode, $version)];
    }
    $results = [];
    foreach ($plan as $migration) {
        foreach ($migration['statements'] as $statement) {
            $pdo->exec($statement->sql);
        }
        $version = $migration['version'];
        if ($version === '005_pallets.sql') {
            backfill_legacy_pallets();
        }
        if ($version === '008_cmr_fields.sql') {
            import_cmr_fields();
        }
        if ($version === '016_customer_comma_spacing.sql') {
            normalize_existing_customer_addresses();
        }
        $st = $pdo->prepare('INSERT INTO schema_migrations(version,checksum) VALUES(?,?)');
        $st->execute([$version, $migration['checksum']]);
        $results[] = $version;
    }
    return $results;
}
function normalize_existing_customer_addresses(): void
{
    $pdo = db();
    $rows = pdo_query($pdo, 'SELECT id,company,street,postcode_city FROM customers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $update = $pdo->prepare('UPDATE customers SET street=?,postcode_city=? WHERE id=?');
    foreach ($rows as $row) {
        $before = ['street' => (string)$row['street'], 'postcode_city' => (string)$row['postcode_city']];
        $after = [
            'street' => normalize_address_commas((string)$row['street']),
            'postcode_city' => normalize_address_commas((string)$row['postcode_city']),
        ];
        if ($before === $after) {
            continue;
        }
        $pdo->beginTransaction();
        try {
            $update->execute([$after['street'], $after['postcode_city'], (int)$row['id']]);
            add_history(
                null,
                'Customer address normalized',
                $before,
                $after,
                null,
                'Customer ID '.(int)$row['id'].' · '.(string)$row['company'],
                'system'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

function backfill_legacy_pallets(): void
{
    $pdo = db();
    $rows = pdo_query($pdo, 'SELECT sh,pallets FROM shipments ORDER BY printed_at,sh')->fetchAll(PDO::FETCH_ASSOC);
    $ins = $pdo->prepare("INSERT IGNORE INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active')");
    foreach ($rows as $r) {
        $n = max(0, (int)$r['pallets']);
        $digits = $n > 99 ? 3 : 2;
        for ($i = 1;$i <= $n;$i++) {
            $code = $r['sh'].'-P'.str_pad((string)$i, $digits, '0', STR_PAD_LEFT);
            $ins->execute([$r['sh'],$i,$code]);
        }
    }
}
function import_cmr_fields(): void
{
    $file = dirname(__DIR__, 2).'/data/cmr_field_positions_mm.csv';
    if (!is_file($file)) {
        return;
    }
    $fh = fopen($file, 'rb');
    if (!$fh) {
        return;
    }$header = fgetcsv($fh);
    if (!$header) {
        fclose($fh);
        return;
    }
    $header = array_map(static fn ($c): string => trim((string)$c), $header);
    $st = db()->prepare('INSERT IGNORE INTO cmr_fields(field_key,x_mm,y_mm,w_mm,h_mm,font,size_pt,align,visible) VALUES(?,?,?,?,?,?,?,?,1)');
    while (($row = fgetcsv($fh)) !== false && count($row) === count($header)) {
        $a = array_combine($header, $row);
        $key = (string)($a['field_key'] ?? $a['field'] ?? '');
        if ($key === '') {
            continue;
        }$st->execute([$key,(float)($a['x_mm'] ?? $a['x'] ?? 0),(float)($a['y_mm'] ?? $a['y'] ?? 0),(float)($a['w_mm'] ?? $a['width_mm'] ?? 0),(float)($a['h_mm'] ?? $a['height_mm'] ?? 0),(string)($a['font'] ?? 'Helvetica'),(float)($a['size_pt'] ?? 9),(string)($a['align'] ?? 'left')]);
    }fclose($fh);
}
