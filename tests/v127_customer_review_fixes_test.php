<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$GLOBALS['test_setting'] = '0';
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $value, ?string $encoding = null): string
    {
        return strtolower($value);
    }
}
function setting(string $key, string $default = ''): string
{
    return $key === 'customer_auto_reuse' ? $GLOBALS['test_setting'] : $default;
}
function db_column_exists(string $table, string $column): bool
{
    return $table === 'customers' && $column === 'identity_key';
}
class V127FakeStatement extends PDOStatement
{
    private array $params = [];
    public function __construct(private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        if (src_has($this->sql, 'identity_key')) {
            return false;
        }
        if (src_has($this->sql, 'company=?')) {
            return 314;
        }
        return false;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return false;
    }
}
class V127FakePDO extends PDO
{
    public array $queries = [];
    public function __construct()
    {
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return new V127FakeStatement($query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return new V127FakeStatement($query);
    }
}
function db(): PDO
{
    return $GLOBALS['v127pdo'];
}
function normalize_address_commas(string $value): string
{
    return $value;
}
require dirname(__DIR__).'/app/core/customer_quality.php';
require dirname(__DIR__).'/app/core/shipments.php';
$GLOBALS['v127pdo'] = new V127FakePDO();
$id = find_matching_customer(['company' => 'Existing BV','street' => 'Main Street 10','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL'], $GLOBALS['v127pdo']);
$legacyCalled = false;
foreach ($GLOBALS['v127pdo']->queries as $sql) {
    if (src_has($sql, 'company=?')) {
        $legacyCalled = true;
    }
}
if ($id !== 314 || !$legacyCalled || count($GLOBALS['v127pdo']->queries) !== 1) {
    fwrite(STDERR, "FAIL legacy exact lookup must remain active with auto reuse disabled\n");
    exit(1);
}
echo "PASS exact legacy customer reuse remains enabled when customer_auto_reuse=0\n";

$cases = [
 ['HK','Wan Chai - Hong Kong','Wan Chai - Hong Kong'],
 ['AE','P.O. Box 17706 - Dubai','P.O. Box 17706 - Dubai'],
];
foreach ($cases as [$iso,$input,$expected]) {
    $r = customer_normalize(['postcode_city' => $input,'country_iso' => $iso]);
    $actual = $r['data']['postcode_city'] ?? '';
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$iso}: {$actual}\n");
        exit(1);
    }
    echo "PASS {$iso} text postal segment preserves capitalization\n";
}
$r = customer_normalize(['postcode_city' => '2712ew - Amsterdam','country_iso' => 'NL']);
if (($r['data']['postcode_city'] ?? '') !== '2712 EW - Amsterdam') {
    fwrite(STDERR, "FAIL NL alphanumeric postal formatting\n");
    exit(1);
}
echo "PASS NL alphanumeric postal formatting remains uppercase\n";
$key1 = customer_identity_key(['company' => 'Müller GmbH','street' => 'Hauptstraße 8','postcode_city' => '12345 - Berlin','country_iso' => 'DE']);
$key2 = customer_identity_key(['company' => 'Muller','street' => 'Hauptstr. 8','postcode_city' => '12345 - Berlin','country_iso' => 'DE']);
if ($key1 !== $key2) {
    fwrite(STDERR, "FAIL deterministic accent/straße folding in identity key\n");
    exit(1);
}
echo "PASS identity key folds accents and street variants deterministically\n";

$migration = file_get_contents(dirname(__DIR__).'/sql/migrations/021_customer_quality.sql');
$ok = src_has($migration, "SELECT role_key,'customers.review',1 FROM role_permissions WHERE perm='admin.settings' AND allowed=1")
 && src_has($migration, "SELECT role_key,'customers.merge',1 FROM role_permissions WHERE perm='admin.settings' AND allowed=1")
 && src_has($migration, "SELECT user_id,'customers.review',1 FROM user_permissions WHERE perm='admin.settings' AND allowed=1")
 && src_has($migration, "SELECT user_id,'customers.merge',1 FROM user_permissions WHERE perm='admin.settings' AND allowed=1")
 && !str_contains($migration, "perm='customers.edit'");
if (!$ok) {
    fwrite(STDERR, "FAIL review/merge permissions must be copied from admin.settings only\n");
    exit(1);
}
echo "PASS migration grants review/merge only from admin.settings for roles and users\n";
