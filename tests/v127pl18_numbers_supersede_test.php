<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl18: findings from the production queue after pl17 — duplicated house numbers and stale items of older runs.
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
        return preg_replace("/SELECT 1 FROM information_schema\.TABLES WHERE TABLE_SCHEMA=DATABASE\(\) AND TABLE_NAME=\? LIMIT 1/", "SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1", $sql);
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
}
function country_iso(string $c): string
{
    return strtoupper($c);
}
function country_name_from_iso(string $iso): string
{
    return ['NL' => 'Netherlands','GB' => 'United Kingdom','FR' => 'France'][strtoupper($iso)] ?? '';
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
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl18-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl18-pause-'.bin2hex(random_bytes(4));
$GLOBALS['OSM'] = [];
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url) {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    $a = $GLOBALS['OSM'][$q['street'] ?? ''] ?? null;
    return ['ok' => true,'status' => 200,'body' => json_encode($a ? [['address' => $a]] : [])];
};
$v = function (string $street, string $pc, string $iso, array $osm) {
    $GLOBALS['OSM'][$street] = $osm;
    return customer_verify_online(['company' => 'X','street' => $street,'postcode_city' => $pc,'country' => country_name_from_iso($iso),'country_iso' => $iso]);
};

// 1. house numbers
$r = $v('Stafford Park 6', 'TF3 3AT - Telford', 'GB', ['road' => 'Stafford Park 6','house_number' => '6','postcode' => 'TF3 3AT','city' => 'Telford','country_code' => 'gb']);
check('Stafford Park 6: number in the road name is not duplicated', ($r['suggestion']['street'] ?? '') === 'Stafford Park 6' && !isset($r['differences']['street']));
$r = $v('117 Quai de Valmy', '75010 - Paris', 'FR', ['road' => 'Quai de Valmy','house_number' => '117;119','postcode' => '75010','city' => 'Paris','country_code' => 'fr']);
check('117 Quai de Valmy with OSM "117;119": typed number used, no list in the street', ($r['suggestion']['street'] ?? '') === '117 Quai de Valmy' && !isset($r['differences']['street']));
$r = $v('Quai de Valmy 119', '75010 - Paris', 'FR', ['road' => 'Quai de Valmy','house_number' => '117;119','postcode' => '75010','city' => 'Paris','country_code' => 'fr']);
check('OSM list containing the typed number (119) keeps 119', ($r['suggestion']['street'] ?? '') === 'Quai de Valmy 119');
$r = $v('Kerkstr. 6', '2645 BR - Delfgauw', 'NL', ['road' => 'Kerkstraat','house_number' => '6','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl']);
check('normal correction still works (Kerkstr. 6 -> Kerkstraat 6)', ($r['differences']['street']['found'] ?? '') === 'Kerkstraat 6');
$r = $v('Route 66 nr 6', '2645 BR - Delfgauw', 'NL', ['road' => 'Route 66 nr','house_number' => '6','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl']);
check('a number typed twice may appear twice', src_count((string)$r['suggestion']['street'], '6') >= 2);

// 2. stale items of an older run are superseded; same result reopens; rejected stays rejected
$pdo->exec("INSERT INTO customers(id,company,street,postcode_city,country,country_iso) VALUES(1,'Old','Kerkstr. 1','2645 BR - Delfgauw','Netherlands','NL'),(2,'Clean','Markt 2','2645 BR - Delfgauw','Netherlands','NL'),(3,'Rej','Dorpstr. 3','2645 BR - Delfgauw','Netherlands','NL')");
$ins = $pdo->prepare("INSERT INTO customer_review_items(customer_id,item_type,current_value,suggested_value,suggestion_hash,status) VALUES(?,?,'{}',?,?,?)");
$ins->execute([1,'address_suggestion',json_encode(['postcode_city' => '2645 BR - Greater Delfgauw']),'old-logic','open']);
$ins->execute([2,'address_not_found','[]','old-nf','open']);
$ins->execute([1,'duplicate_suspect','{}','dup','open']);
$GLOBALS['OSM']['Kerkstr. 1'] = ['road' => 'Kerkstraat','house_number' => '1','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
$GLOBALS['OSM']['Markt 2'] = ['road' => 'Markt','house_number' => '2','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
$GLOBALS['OSM']['Dorpstr. 3'] = ['road' => 'Dorpstraat','house_number' => '3','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
customer_bulk_verify_batch(50, null, false);
$st = fn (string $hash) => $pdo->query("SELECT status FROM customer_review_items WHERE suggestion_hash='$hash'")->fetchColumn();
$open = fn (int $id) => $pdo->query("SELECT item_type FROM customer_review_items WHERE customer_id=$id AND status='open' ORDER BY item_type")->fetchAll(PDO::FETCH_COLUMN);
check('old-logic suggestion superseded (auto_closed)', $st('old-logic') === 'auto_closed');
check('customer 1: one open address_suggestion from the new run + duplicate untouched', $open(1) === ['address_suggestion','duplicate_suspect']);
check('verified clean customer: old address_not_found superseded', $st('old-nf') === 'auto_closed' && $open(2) === []);
// reject customer 3's new suggestion, re-run: stays rejected and nothing new appears
$id3 = (int)$pdo->query("SELECT id FROM customer_review_items WHERE customer_id=3 AND status='open'")->fetchColumn();
customer_review_resolve($id3, 'rejected');
$pdo->exec("UPDATE customers SET verified_at=NULL");
customer_bulk_verify_batch(50, null, false);
check('rejected suggestion stays rejected and is not re-opened', $pdo->query("SELECT status FROM customer_review_items WHERE id=$id3")->fetchColumn() === 'rejected' && $open(3) === []);
// same result as an auto_closed item is reopened (A -> B -> A)
$hashA = $pdo->query("SELECT suggestion_hash FROM customer_review_items WHERE customer_id=1 AND item_type='address_suggestion' AND status='open'")->fetchColumn();
$GLOBALS['OSM']['Kerkstr. 1'] = ['road' => 'Kerkweg','house_number' => '1','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
customer_bulk_verify_batch(50, null, false);
check('run B supersedes A', $st($hashA) === 'auto_closed');
$GLOBALS['OSM']['Kerkstr. 1'] = ['road' => 'Kerkstraat','house_number' => '1','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
customer_bulk_verify_batch(50, null, false);
check('run A again reopens A (not blocked by the unique key) and closes B', $st($hashA) === 'open' && count(array_filter($open(1), fn ($t) => $t === 'address_suggestion')) === 1);
// pl19: reopened item shows the customer's current data, not the data of the closed run
$pdo->exec("UPDATE customer_review_items SET created_at='2020-01-01 00:00:00' WHERE suggestion_hash='$hashA'");
$GLOBALS['OSM']['Kerkstr. 1'] = ['road' => 'Kerkweg','house_number' => '1','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
customer_bulk_verify_batch(50, null, false); // A auto_closed again
check('setup: A closed again', $st($hashA) === 'auto_closed');
$pdo->exec("UPDATE customers SET street='Kerk str. 1' WHERE id=1"); // address changed by another process; the suggestion stays the same
$GLOBALS['OSM']['Kerk str. 1'] = ['road' => 'Kerkstraat','house_number' => '1','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'];
customer_bulk_verify_batch(50, null, false); // A reopened
$rowA = $pdo->query("SELECT * FROM customer_review_items WHERE suggestion_hash='$hashA'")->fetch(PDO::FETCH_ASSOC);
$curA = json_decode((string)$rowA['current_value'], true);
$sugA = json_decode((string)$rowA['suggested_value'], true);
check('same suggestion after the address changed: item A reopened (not a new item)', $rowA['status'] === 'open' && (int)$pdo->query("SELECT COUNT(*) FROM customer_review_items WHERE customer_id=1 AND item_type='address_suggestion' AND status='open'")->fetchColumn() === 1);
check('reopened item: current_value shows the current address', ($curA['street'] ?? '') === 'Kerk str. 1');
check('reopened item: suggested_value refreshed and created_at renewed', ($sugA['street'] ?? '') === 'Kerkstraat 1' && !empty($sugA['_verified_at']) && $rowA['created_at'] !== '2020-01-01 00:00:00' && $rowA['resolved_at'] === null);
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
