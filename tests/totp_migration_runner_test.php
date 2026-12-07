<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class TotpMigrationStatement extends PDOStatement
{
    public array $rows = [];
    public function __construct(private TotpMigrationPDO $db, private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->db->prepared[] = ['sql' => $this->sql,'params' => $params ?? []];
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $mode === PDO::FETCH_COLUMN ? array_map(static fn ($r) => is_array($r) ? ($r['version'] ?? null) : $r, $this->rows) : $this->rows;
    }
    public mixed $column = false;
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->column;
    }
}
class TotpMigrationPDO extends PDO
{
    public array $execs = [];
    public array $prepared = [];
    public function __construct()
    {
    }
    public function exec(string $statement): int|false
    {
        $this->execs[] = $statement;
        return 0;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new TotpMigrationStatement($this, $query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $s = new TotpMigrationStatement($this, $query);
        if (str_starts_with($query, 'SELECT GET_LOCK(') || str_starts_with($query, 'SELECT RELEASE_LOCK(')) {
            $s->column = 1;
        }/* v1.6.1: named migration lock is free */if ($query === 'SELECT @@SESSION.sql_mode') {
            $s->column = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
        }/* v1.6.1 1C.3b: the runner reads the session sql_mode first */if (str_starts_with($query, 'SELECT version FROM schema_migrations')) {
            $done = [];
            foreach (glob(dirname(__DIR__).'/sql/migrations/*.sql') ?: [] as $f) {
                if (basename($f) !== '015_totp_2fa.sql') {
                    $done[] = basename($f);
                }
            }$s->rows = $done;
        }return $s;
    }
}
$GLOBALS['totp_migration_pdo'] = new TotpMigrationPDO();
function db(): PDO
{
    return $GLOBALS['totp_migration_pdo'];
}
require dirname(__DIR__).'/app/core/migrations.php';
$before014 = hash_file('sha256', dirname(__DIR__).'/sql/migrations/014_user_sessions_maintenance.sql');
$ran = run_pending_migrations();
if ($ran !== ['015_totp_2fa.sql']) {
    throw new RuntimeException('Runner did not select only 015: '.json_encode($ran));
}
$statements = array_slice($GLOBALS['totp_migration_pdo']->execs, 1);
if (count($statements) !== 4 || !src_has($statements[0], 'ADD COLUMN IF NOT EXISTS') || !src_has($statements[3], 'CREATE TABLE IF NOT EXISTS trusted_devices')) {
    throw new RuntimeException('Migration SQL was not executed through the real runner function.');
}
if (hash_file('sha256', dirname(__DIR__).'/sql/migrations/014_user_sessions_maintenance.sql') !== $before014) {
    throw new RuntimeException('Migration 014 was modified.');
}
if (($GLOBALS['totp_migration_pdo']->prepared[0]['params'][0] ?? '') !== '015_totp_2fa.sql') {
    throw new RuntimeException('015 was not recorded by the runner.');
}
echo "PASS migration runner contract: 015 applied, 014 unchanged, idempotent SQL clauses present\n";
