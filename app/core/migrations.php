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
/**
 * Full database backup into storage/backups. $kind 'scheduled' is used by bin/fncontrol-backup.php (2.3.0, M4).
 * 2.10.0: written by backup_create() (app/core/backup.php): consistent snapshot, triggers, utf8mb4 header, atomic file,
 * manifest. Returns the dump file name.
 */
function migration_backup(string $kind = 'before-migrations', string $source = 'web'): string
{
    require_once __DIR__ . '/backup.php';
    return backup_create($kind, $source);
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
        if (function_exists('fn_cache_forget')) {
            fn_cache_forget(); // 2.12.1: the schema may have changed
        }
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
    $rows = fetch_rows(pdo_query($pdo, 'SELECT id,company,street,postcode_city FROM customers ORDER BY id'));
    $update = $pdo->prepare('UPDATE customers SET street=?,postcode_city=? WHERE id=?');
    foreach ($rows as $row) {
        $before = ['street' => to_str($row['street']), 'postcode_city' => to_str($row['postcode_city'])];
        $after = [
            'street' => normalize_address_commas(to_str($row['street'])),
            'postcode_city' => normalize_address_commas(to_str($row['postcode_city'])),
        ];
        if ($before === $after) {
            continue;
        }
        $pdo->beginTransaction();
        try {
            $update->execute([$after['street'], $after['postcode_city'], to_int($row['id'])]);
            add_history(
                null,
                'Customer address normalized',
                $before,
                $after,
                null,
                'Customer ID '.to_int($row['id']).' · '.to_str($row['company']),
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
    $rows = fetch_rows(pdo_query($pdo, 'SELECT sh,pallets FROM shipments ORDER BY printed_at,sh'));
    $ins = $pdo->prepare("INSERT IGNORE INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active')");
    foreach ($rows as $r) {
        $n = max(0, to_int($r['pallets']));
        $digits = $n > 99 ? 3 : 2;
        for ($i = 1;$i <= $n;$i++) {
            $code = to_str($r['sh']).'-P'.str_pad((string)$i, $digits, '0', STR_PAD_LEFT);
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
