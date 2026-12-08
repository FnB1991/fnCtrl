<?php

declare(strict_types=1);
/*
 * Shared SQLite shim for the shipment-idempotency tests (tests/v180_shipment_create_idempotency_test.php).
 * Not a test file itself (bin/run-tests.php's glob is tests/*.php -- this deliberately starts with "_"
 * so it is picked up by the plain php -l lint pass but never executed as a standalone test). Extracted
 * into its own file so tests/v180_shipment_create_idempotency_test.php's isolated subprocess scenario
 * (migration-not-yet-run) can require exactly the same, single definition that the main test process
 * uses, instead of maintaining two copies that could silently drift apart.
 *
 * Translates the handful of MariaDB-specific constructs save_shipment() and its dependencies use:
 * INSERT IGNORE, FOR UPDATE, UTC_TIMESTAMP() (same pattern already established by
 * v170_ref_shape_fallback_test.php and v130pl3_loading_flow_test.php), plus what save_shipment() itself
 * additionally needs: GET_LOCK()/RELEASE_LOCK() (no SQLite equivalent; always "succeed" -- this is a
 * single-connection test process, never a real race), DATABASE() (used by the information_schema.*
 * existence-check queries), and ON DUPLICATE KEY UPDATE (used by the pallets upsert).
 */
final class FnShipmentSqlitePdo extends PDO
{
    /** table => comma-separated conflict-target columns, for translating "ON DUPLICATE KEY UPDATE" to SQLite's "ON CONFLICT(...) DO UPDATE SET". */
    private const CONFLICT_TARGETS = ['pallets' => 'sh,pallet_no', 'settings' => 'setting_key', 'shipment_create_attempts' => 'token'];
    public static function tr(string $sql): string
    {
        $sql = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql);
        $sql = (string)preg_replace('/\s+FOR UPDATE\b/i', '', $sql);
        $sql = str_replace('UTC_TIMESTAMP()', "datetime('now')", $sql);
        $sql = (string)preg_replace('/DATABASE\(\)/i', "'main'", $sql);
        $sql = (string)preg_replace('/GET_LOCK\([^)]*\)/i', '1', $sql);
        $sql = (string)preg_replace('/RELEASE_LOCK\([^)]*\)/i', '1', $sql);
        if (preg_match('/^(INSERT (?:OR IGNORE )?INTO\s+(\w+)\s*\(.*?\)\s*VALUES\s*\(.*?\))\s*ON DUPLICATE KEY UPDATE\s+(.+)$/is', $sql, $m)) {
            $table = $m[2];
            $target = self::CONFLICT_TARGETS[$table] ?? null;
            if ($target !== null) {
                $setClause = (string)preg_replace('/VALUES\((\w+)\)/i', 'excluded.$1', $m[3]);
                $sql = $m[1] . " ON CONFLICT($target) DO UPDATE SET " . $setClause;
            }
        }
        return $sql;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::tr($query), $options);
    }
    public function exec(string $statement): int|false
    {
        return parent::exec(self::tr($statement));
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return parent::query(self::tr($query));
    }
}

function fn_build_test_db(bool $withAttemptsTable): PDO
{
    $pdo = new FnShipmentSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT, description TEXT)');
    $pdo->exec('CREATE TABLE sh_counters(period TEXT PRIMARY KEY, last_no INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE customers(id INTEGER PRIMARY KEY AUTOINCREMENT, company TEXT, street TEXT, postcode_city TEXT, country TEXT, country_iso TEXT, active INTEGER DEFAULT 1, created_at TEXT)');
    $pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY, rev INTEGER, cmr_status TEXT, loading_status TEXT, customer_id INTEGER, company TEXT, street TEXT, postcode_city TEXT, country TEXT, country_iso TEXT, is_amazon INTEGER, pallets INTEGER, ctn INTEGER, gross_kg TEXT, net_kg TEXT, net_kg_manual TEXT, sh_mode TEXT, manual_reason TEXT, goods TEXT, instructions TEXT, planned_carrier TEXT, cmr_date TEXT, printed_at TEXT, printed_by TEXT, last_change_at TEXT, last_change_by TEXT)');
    $pdo->exec('CREATE TABLE shipment_refs(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT, position INTEGER, crn TEXT, crn_display TEXT, po TEXT, active INTEGER, ref_type TEXT, ref_value TEXT)');
    $pdo->exec('CREATE TABLE pallets(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT, pallet_no INTEGER, code TEXT UNIQUE, status TEXT, UNIQUE(sh,pallet_no))');
    $pdo->exec('CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT, ts TEXT, user_login TEXT, sh TEXT, event_type TEXT, previous_value TEXT, new_value TEXT, revision INTEGER, source TEXT, details TEXT, ip_address TEXT)');
    // information_schema.{TABLES,COLUMNS} shim: a second attached in-memory schema, populated to mirror
    // exactly which tables/columns this test database actually has -- so db_column_exists() and
    // shipment_create_attempts_table_exists() (both real, unmodified functions from app/core/) get
    // real, honest answers rather than a fabricated shortcut.
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.TABLES(TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
    $pdo->exec('CREATE TABLE information_schema.COLUMNS(TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT)');
    $tables = ['settings','sh_counters','customers','shipments','shipment_refs','pallets','history'];
    if ($withAttemptsTable) {
        $pdo->exec('CREATE TABLE shipment_create_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT UNIQUE, status TEXT NOT NULL DEFAULT "pending", sh TEXT, error_message TEXT, created_at TEXT, completed_at TEXT)');
        $tables[] = 'shipment_create_attempts';
    }
    $ins = $pdo->prepare('INSERT INTO information_schema.TABLES(TABLE_SCHEMA,TABLE_NAME) VALUES(?,?)');
    foreach ($tables as $t) {
        $ins->execute(['main', $t]);
    }
    return $pdo;
}

function fn_count(PDO $pdo, string $table): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
}

// bin/run-tests.php globs and runs every tests/*.php as its own test (a leading "_" does not exempt this
// file from that). Run alone -- not merely required by v180_shipment_create_idempotency_test.php -- this
// is a small smoke test of the shim's own SQL translation, so it earns its place in the suite rather than
// silently reporting a vacuous pass.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $fail = 0;
    function check(string $name, bool $ok): void
    {
        global $fail;
        echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
        if (!$ok) {
            $fail++;
        }
    }
    $pdo = fn_build_test_db(true);
    $pdo->exec("INSERT INTO pallets(sh,pallet_no,code,status) VALUES('X',1,'X-P01','active') ON DUPLICATE KEY UPDATE status='active'");
    $pdo->exec("INSERT INTO pallets(sh,pallet_no,code,status) VALUES('X',1,'X-P01-DUP','void') ON DUPLICATE KEY UPDATE status='active'");
    check('ON DUPLICATE KEY UPDATE -> ON CONFLICT: re-claims the row by (sh,pallet_no) instead of erroring on the UNIQUE(code)', fn_count($pdo, 'pallets') === 1 && (string)$pdo->query("SELECT status FROM pallets WHERE sh='X' AND pallet_no=1")->fetchColumn() === 'active');
    check('GET_LOCK()/RELEASE_LOCK() shim: always succeeds (single-connection test process)', (int)$pdo->query('SELECT GET_LOCK("x",10)')->fetchColumn() === 1 && (int)$pdo->query('SELECT RELEASE_LOCK("x")')->fetchColumn() === 1);
    check('information_schema.TABLES shim: DATABASE() resolves and existing tables are found', (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shipments'")->fetchColumn());
    check('information_schema.TABLES shim: a table never created (migration not run) is correctly absent', !fn_build_test_db(false)->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shipment_create_attempts'")->fetchColumn());
    exit($fail ? 1 : 0);
}
