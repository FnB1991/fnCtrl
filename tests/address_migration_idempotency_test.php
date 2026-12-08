<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class AddressMigrationFakeStatement extends PDOStatement
{
    public function __construct(private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $params ??= [];
        $db = $GLOBALS['address_migration_db'];
        if (str_starts_with($this->sql, 'UPDATE customers SET')) {
            foreach ($db->customers as &$row) {
                if ((int)$row['id'] === (int)$params[2]) {
                    $row['street'] = $params[0];
                    $row['postcode_city'] = $params[1];
                }
            }
            unset($row);
        } elseif (str_starts_with($this->sql, 'INSERT INTO history(')) {
            $db->history[] = $params;
        }
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if (src_has($this->sql, 'FROM customers')) {
            return $GLOBALS['address_migration_db']->customers;
        }
        return [];
    }
}
class AddressMigrationFakePDO extends PDO
{
    public array $customers = [['id' => 7,'company' => 'Example BV','street' => 'Rd.,jhongshan','postcode_city' => '10,5']];
    public array $history = [];
    private bool $transaction = false;
    public function __construct()
    {
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return new AddressMigrationFakeStatement($query);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new AddressMigrationFakeStatement($query);
    }
    public function beginTransaction(): bool
    {
        $this->transaction = true;
        return true;
    }
    public function commit(): bool
    {
        $this->transaction = false;
        return true;
    }
    public function rollBack(): bool
    {
        $this->transaction = false;
        return true;
    }
    public function inTransaction(): bool
    {
        return $this->transaction;
    }
}
$GLOBALS['address_migration_db'] = new AddressMigrationFakePDO();
$GLOBALS['_settings_cache'] = [];
function db(): PDO
{
    return $GLOBALS['address_migration_db'];
}
function current_user(): ?array
{
    return null;
}
require_once dirname(__DIR__).'/app/core/helpers.php';
require_once dirname(__DIR__).'/app/core/migrations.php';
normalize_existing_customer_addresses();
$db = $GLOBALS['address_migration_db'];
$ok = $db->customers[0]['street'] === 'Rd., jhongshan' && $db->customers[0]['postcode_city'] === '10,5' && count($db->history) === 1;
echo ($ok ? 'PASS ' : 'FAIL ')."migration normalizes only customers and writes one before/after history event\n";
if (!$ok) {
    exit(1);
}
normalize_existing_customer_addresses();
$ok = count($db->history) === 1 && $db->customers[0]['street'] === 'Rd., jhongshan';
echo ($ok ? 'PASS ' : 'FAIL ')."second migration routine execution changes zero rows and writes no additional history\n";
exit($ok ? 0 : 1);
