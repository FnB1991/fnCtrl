<?php

declare(strict_types=1);
class SettingsFakeStatement extends PDOStatement implements IteratorAggregate
{
    private array $rows = [];
    public function __construct(private SettingsFakePDO $db, private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->rows = $this->db->run($this->sql, $params ?? []);
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->rows);
    }
}
class SettingsFakePDO extends PDO
{
    public array $values = ['timezone' => 'Europe/Amsterdam'];
    public function __construct()
    {
    }
    public function prepare(string $q, array $opts = []): PDOStatement|false
    {
        return new SettingsFakeStatement($this, $q);
    }
    public function query(string $q, ?int $mode = null, mixed ...$args): PDOStatement|false
    {
        $s = new SettingsFakeStatement($this, $q);
        $s->execute();
        return $s;
    }
    public function run(string $q, array $p): array
    {
        if (str_starts_with($q, 'SELECT setting_key, setting_value FROM settings')) {
            $out = [];
            foreach ($this->values as $k => $v) {
                $out[] = ['setting_key' => $k,'setting_value' => $v];
            }return $out;
        }if (str_starts_with($q, 'INSERT INTO settings')) {
            $this->values[(string)$p[0]] = (string)$p[1];
            return [];
        }return [];
    }
}
$GLOBALS['settings_test_db'] = new SettingsFakePDO();
function db(): PDO
{
    return $GLOBALS['settings_test_db'];
}
require dirname(__DIR__).'/app/core/helpers.php';
$before = setting('timezone');
save_setting('timezone', 'UTC');
$after = setting('timezone');
if ($before !== 'Europe/Amsterdam' || $after !== 'UTC') {
    throw new RuntimeException('save_setting must invalidate/update the in-request settings cache');
}echo "PASS settings cache updates immediately after save_setting\n";
