<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl6 (review fix): carriers CSV import run for real against a database (SQLite in memory) through
// the real carrier_csv_import() in helpers.php. A CSV with only some address columns must keep the others.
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
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP carrier CSV import (pdo_sqlite not available)\n";
    exit(0);
}
final class FnSqlitePdo extends PDO
{
    /** @var list<string> */ public array $log = [];
    public static function tr(string $sql): string
    {
        // MariaDB upsert -> SQLite upsert on the UNIQUE name column
        return (string)preg_replace_callback('/ON DUPLICATE KEY UPDATE (.+)$/s', fn ($m) => 'ON CONFLICT(name) DO UPDATE SET '.preg_replace('/(\w+)=VALUES\(\1\)/', '$1=excluded.$1', $m[1]), $sql);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->log[] = $query;
        return parent::prepare(self::tr($query), $options);
    }
}
$pdo = new FnSqlitePdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE carriers(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL UNIQUE,street TEXT NOT NULL DEFAULT '',postcode_city TEXT NOT NULL DEFAULT '',country TEXT NOT NULL DEFAULT '',contact TEXT NOT NULL DEFAULT '',phone TEXT NOT NULL DEFAULT '',email TEXT NOT NULL DEFAULT '',notes TEXT NOT NULL DEFAULT '',active INTEGER NOT NULL DEFAULT 1)");
function db(): PDO
{
    return $GLOBALS['pdo'];
}
require "$root/app/core/helpers.php";
$seed = fn () => $pdo->exec("DELETE FROM carriers; INSERT INTO carriers(name,street,postcode_city,country,contact) VALUES('Acme','Old St 1','1000 AA Amsterdam','NL','Ann')");
$row = fn (string $name) => ($q = $pdo->prepare('SELECT * FROM carriers WHERE name=?')) && $q->execute([$name]) ? $q->fetch(PDO::FETCH_ASSOC) : null;

// 1) CSV with only street: street changes, postcode_city and country stay
$seed();
$audit = [];
$n = carrier_csv_import($pdo, ["\xEF\xBB\xBFname",'street','contact'], [['Acme','New St 9','Bob']], true, function (int $id, ?array $b, ?array $a) use (&$audit) {
    $audit[] = [$id,$b,$a];
});
$r = $row('Acme');
check('partial CSV: 1 row processed', $n === 1);
check('partial CSV: street updated', $r['street'] === 'New St 9' && $r['contact'] === 'Bob');
check('partial CSV: postcode_city and country kept', $r['postcode_city'] === '1000 AA Amsterdam' && $r['country'] === 'NL');
check('partial CSV: SQL lists only street among the address columns', (bool)array_filter($pdo->log, fn ($s) => src_has($s, 'INSERT INTO carriers(name,contact,phone,email,notes,street) VALUES(?,?,?,?,?,?)') && !str_contains($s, 'postcode_city')));
check('partial CSV: audit sees before and after', count($audit) === 1 && $audit[0][1]['street'] === 'Old St 1' && $audit[0][2]['street'] === 'New St 9');

// 2) old CSV without address columns: address untouched
$seed();
$pdo->log = [];
carrier_csv_import($pdo, ['name','contact','phone','email','notes'], [['Acme','Cid','','','']], true);
$r = $row('Acme');
check('old CSV: address kept', $r['street'] === 'Old St 1' && $r['postcode_city'] === '1000 AA Amsterdam' && $r['country'] === 'NL' && $r['contact'] === 'Cid');

// 3) full CSV: all three written, new carrier inserted, lengths capped
$seed();
carrier_csv_import($pdo, ['name','street','postcode_city','country'], [['Acme','S','P','BE'],['Newco',str_repeat('x', 200),'5611 AA Eindhoven','NL']], true);
$r = $row('Acme');
$new = $row('Newco');
check('full CSV: all three updated', $r['street'] === 'S' && $r['postcode_city'] === 'P' && $r['country'] === 'BE');
check('full CSV: new carrier inserted with address, street capped at 150', $new && mb_strlen($new['street']) === 150 && $new['country'] === 'NL');

// 4) database before the migration: address columns in the CSV are ignored
$seed();
carrier_csv_import($pdo, ['name','street'], [['Acme','Ignored']], false);
check('before migration: address columns ignored', $row('Acme')['street'] === 'Old St 1');

// 5) a short row stops the import (same as before)
$seed();
check('malformed row stops the import', carrier_csv_import($pdo, ['name','street'], [['Acme']], true) === 0 && $row('Acme')['street'] === 'Old St 1');
exit($fail ? 1 : 0);
