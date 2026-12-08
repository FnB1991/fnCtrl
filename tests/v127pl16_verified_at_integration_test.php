<?php

declare(strict_types=1);
// v1.2.7-pl16: verified_at lifecycle, run INTEGRATED against a real database (SQLite in memory) through the real
// customer_bulk_verify_batch() and customer_review_apply_item(). Only MariaDB-specific syntax is translated.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
final class FnSqlitePdo extends PDO
{
    public static function tr(string $sql): string
    {
        $sql = str_replace(['INSERT IGNORE','UTC_TIMESTAMP()'], ['INSERT OR IGNORE',"datetime('now')"], $sql);
        $sql = preg_replace('/\s+FOR UPDATE/i', '', $sql);
        $sql = preg_replace('/DATE_SUB\(datetime\(\'now\'\), INTERVAL (\d+) DAY\)/', "datetime('now','-$1 days')", $sql);
        $sql = preg_replace("/SELECT 1 FROM information_schema\.TABLES WHERE TABLE_SCHEMA=DATABASE\(\) AND TABLE_NAME=\? LIMIT 1/", "SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1", $sql);
        return $sql;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::tr($query), $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        return parent::query(self::tr($query));
    }
}
$pdo = new FnSqlitePdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE customers(id INTEGER PRIMARY KEY,company TEXT,street TEXT,postcode_city TEXT,country TEXT,country_iso TEXT,vat_number TEXT,active INTEGER DEFAULT 1,verified_at TEXT,verified_source TEXT,identity_key TEXT)");
$pdo->exec("CREATE TABLE customer_review_items(id INTEGER PRIMARY KEY AUTOINCREMENT,customer_id INTEGER,other_customer_id INTEGER,item_type TEXT,current_value TEXT,suggested_value TEXT,suggestion_hash TEXT,status TEXT DEFAULT 'open',created_at TEXT,resolved_at TEXT,resolved_by INTEGER,UNIQUE(customer_id,item_type,suggestion_hash))");
$pdo->exec("CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT,event_type TEXT,details TEXT,source TEXT)");
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function db_column_exists(string $t, string $c): bool
{
    return true;
}
function setting(string $key, string $default = ''): string
{
    return $key === 'verify_customers_online' ? '1' : $default;
}
function t(string $key, array $vars = []): string
{
    return $key;
}
function current_user(): array
{
    return ['id' => 1];
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    db()->prepare('INSERT INTO history(event_type,details,source) VALUES(?,?,?)')->execute([$type,$details,$source]);
    return 'x';
}
function audit_party_change(string $kind, int $id, array $before, array $after, string $type, ?string $sh = null, string $context = ''): void
{
    add_history(null, $type, $before, $after, null, $context, 'web');
}
function country_iso(string $c): string
{
    return strtoupper($c);
}
function country_name_from_iso(string $iso): string
{
    return ['NL' => 'Netherlands','DE' => 'Germany'][strtoupper($iso)] ?? '';
}
// A-09: license_feature() is now guarded with function_exists() in license.php specifically so a
// DB-less test harness like this one can pre-declare it and skip the real (DB-backed) license check
// entirely -- this test is about customer-verification logic, not licensing.
if (!function_exists('license_feature')) {
    function license_feature(string $feature): bool
    {
        return true;
    }
}
if (!function_exists('license_writable')) {
    function license_writable(): bool
    {
        return true;
    }
}
require "$root/app/core/customer_verification.php";
require "$root/app/core/customer_quality.php";
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl16-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl16-pause-'.bin2hex(random_bytes(4));
// OSM answers by street (the test controls what the "map" says for each customer)
$GLOBALS['OSM'] = [];
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url) {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    $a = $GLOBALS['OSM'][$q['street'] ?? ''] ?? null;
    return ['ok' => true,'status' => 200,'body' => json_encode($a ? [['address' => $a]] : [])];
};
$old = '2024-01-01 10:00:00';
$cust = [
 1 => ['Main Street 10','5611 AA - Veldhoven',null, ['road' => 'Main Street','house_number' => '10','postcode' => '5611 AA','city' => 'Eindhoven','country_code' => 'nl']], // city_found only
 2 => ['Kerkstraat 5','2645 BR - Delfgauw',null,  ['road' => 'Kerkstraat','house_number' => '5','postcode' => '2645 LT','city' => 'Delfgauw','country_code' => 'nl']],  // postcode_found only
 3 => ['Hoofdstr. 7','5611 AA - Veldhoven',null,   ['road' => 'Hoofdstraat','house_number' => '7','postcode' => '5611 AA','city' => 'Eindhoven','country_code' => 'nl']], // city_found + street
 4 => ['Molenweg. 3','2645 BR - Delfgauw',null,    ['road' => 'Molenweg','house_number' => '3','postcode' => '2645 LT','city' => 'Delfgauw','country_code' => 'nl']],  // postcode_found + street
 5 => ['Dorpsstraat 1','5611 AA - Veldhoven',null, ['road' => 'Dorpsstraat','house_number' => '1','postcode' => '5612 BB','city' => 'Eindhoven','country_code' => 'nl']],// postcode + city? (pc differs -> postcode flag)
 6 => ['Stationsplein 2','5611 AB - Eindhoven',null,['road' => 'Stationsplein','house_number' => '2','postcode' => '5611 AB','city' => 'Eindhoven','country_code' => 'nl']],// clean
 7 => ['Markt 9','5611 AA - Veldhoven',$old,        ['road' => 'Markt','house_number' => '9','postcode' => '5611 AA','city' => 'Eindhoven','country_code' => 'nl']], // previously verified, new city divergence
];
$ins = $pdo->prepare("INSERT INTO customers(id,company,street,postcode_city,country,country_iso,verified_at,verified_source) VALUES(?,?,?,?,?,?,?,?)");
foreach ($cust as $id => [$st,$pc,$va,$osm]) {
    $ins->execute([$id,"Klant $id",$st,$pc,'Netherlands','NL',$va,$va ? 'osm' : null]);
    $GLOBALS['OSM'][$st] = $osm;
}
$stats = customer_bulk_verify_batch(50, null, false);
$c = fn (int $id) => $pdo->query("SELECT * FROM customers WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
$items = [];
foreach ($pdo->query("SELECT * FROM customer_review_items")->fetchAll(PDO::FETCH_ASSOC) as $it) {
    $items[(int)$it['customer_id']][] = $it;
}
$sug = fn (int $id) => json_decode((string)($items[$id][0]['suggested_value'] ?? '{}'), true);
check('batch processed all 7', $stats['processed'] === 7);
check('1 city_found only: city_mismatch item, verified_at null', ($items[1][0]['item_type'] ?? '') === 'city_mismatch' && $c(1)['verified_at'] === null);
check('2 postcode_found only: postcode_mismatch item, verified_at null', ($items[2][0]['item_type'] ?? '') === 'postcode_mismatch' && $c(2)['verified_at'] === null);
check('3 city_found + street: address_suggestion carries city_found, no artificial _verified_at', ($items[3][0]['item_type'] ?? '') === 'address_suggestion' && ($sug(3)['city_found'] ?? '') === 'Eindhoven' && array_key_exists('_verified_at', $sug(3)) && $sug(3)['_verified_at'] === null && $c(3)['verified_at'] === null);
check('4 postcode_found + street: address_suggestion carries postcode_found, _verified_at null', ($items[4][0]['item_type'] ?? '') === 'address_suggestion' && ($sug(4)['postcode_found'] ?? '') === '2645 LT' && $sug(4)['_verified_at'] === null && $c(4)['verified_at'] === null);
check('5 different postcode and city: postcode kept, flagged, verified_at null', ($sug(5)['postcode_found'] ?? '') === '5612 BB' && $c(5)['verified_at'] === null && $c(5)['postcode_city'] === '5611 AA - Veldhoven');
check('6 clean: verified_at set, no review item', !empty($c(6)['verified_at']) && empty($items[6]));
check('7 previously verified + new divergence: old timestamp removed and logged', $c(7)['verified_at'] === null && ($items[7][0]['item_type'] ?? '') === 'city_mismatch' && (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='Customer verification cleared' AND details LIKE 'customer #7 %'")->fetchColumn() === 1);
check('7 verified_source preserved', $c(7)['verified_source'] === 'osm');
// apply address_suggestion with city_found
customer_review_apply_item((int)$items[3][0]['id']);
check('apply 3 (city_found): street updated, city preserved, verified_at null', $c(3)['street'] === 'Hoofdstraat 7' && $c(3)['postcode_city'] === '5611 AA - Veldhoven' && $c(3)['verified_at'] === null);
customer_review_apply_item((int)$items[4][0]['id']);
check('apply 4 (postcode_found): street updated, postcode preserved, verified_at null', $c(4)['street'] === 'Molenweg 3' && $c(4)['postcode_city'] === '2645 BR - Delfgauw' && $c(4)['verified_at'] === null);
// apply on a customer that still has an old timestamp: must become null, not stay
$pdo->exec("UPDATE customers SET verified_at='$old' WHERE id=4");
$pdo->exec("UPDATE customer_review_items SET status='open' WHERE customer_id=4");
customer_review_apply_item((int)$items[4][0]['id']);
check('apply with unresolved flag clears an old timestamp (null written, not ignored)', $c(4)['verified_at'] === null);
// pl17: flagged suggestion WITHOUT _verified_at on a customer that still has a timestamp
$pdo->exec("UPDATE customers SET verified_at='$old' WHERE id=3");
$noTs = ['company' => 'Klant 3','street' => 'Hoofdstraat 7','postcode_city' => '5611 AA - Eindhoven','country' => 'Netherlands','country_iso' => 'NL','city_found' => 'Eindhoven','city_source' => 'osm'];
$pdo->prepare("INSERT INTO customer_review_items(customer_id,item_type,current_value,suggested_value,suggestion_hash) VALUES(3,'address_suggestion','{}',?,'pl17')")->execute([json_encode($noTs)]);
customer_review_apply_item((int)$pdo->lastInsertId());
check('pl17: city_found without _verified_at still clears an old timestamp and keeps the city', $c(3)['verified_at'] === null && $c(3)['postcode_city'] === '5611 AA - Veldhoven');
// non-applicable types are refused by the backend
$refused = 0;
foreach ([1,2] as $id) {
    try {
        customer_review_apply_item((int)$items[$id][0]['id']);
    } catch (RuntimeException $e) {
        $refused++;
    }
}
check('city_mismatch / postcode_mismatch refused by backend', $refused === 2 && $c(1)['postcode_city'] === '5611 AA - Veldhoven');
// clean suggestion (no flags) still gets a verification timestamp on apply
$pdo->exec("INSERT INTO customers(id,company,street,postcode_city,country,country_iso) VALUES(8,'Klant 8','Kerkstr. 8','5611 AB - Eindhoven','Netherlands','NL')");
$GLOBALS['OSM']['Kerkstr. 8'] = ['road' => 'Kerkstraat','house_number' => '8','postcode' => '5611 AB','city' => 'Eindhoven','country_code' => 'nl'];
customer_bulk_verify_batch(50, 7, false);
$it8 = $pdo->query("SELECT * FROM customer_review_items WHERE customer_id=8")->fetch(PDO::FETCH_ASSOC);
check('8 clean street suggestion keeps a real _verified_at', !empty(json_decode($it8['suggested_value'], true)['_verified_at']));
customer_review_apply_item((int)$it8['id']);
check('apply 8 (no flags): street updated and verified_at set', $c(8)['street'] === 'Kerkstraat 8' && !empty($c(8)['verified_at']) && $c(8)['verified_source'] === 'osm');
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
