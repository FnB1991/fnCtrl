<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// A-09 (owner decision: block the licence immediately when it cannot be checked). license_state()'s
// try/catch used to treat ANY Throwable the same way: full, unlimited, unlicensed access ("do not get
// in the way"), with a comment that this was for the installer/update-database screens running before
// migrations exist. That is too broad: a genuine DB outage mid-operation hit the same catch and handed
// out unrestricted access with no licence at all. Now only the one case the comment actually describes
// (the settings table itself missing: SQLSTATE 42S02 / driver code 1146) keeps that permissive
// fallback; anything else fails closed.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}

class LicenseFailPDOStatement extends PDOStatement
{
    public function __construct(private LicenseFailFakePDO $db, private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->db->maybeThrow($this->sql);
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        $this->db->maybeThrow($this->sql);
        return false;
    }
}
class LicenseFailFakePDO extends PDO
{
    public ?array $throwOn = null;
    public function __construct()
    {
    }
    public function prepare(string $q, array $o = []): PDOStatement|false
    {
        $this->maybeThrow($q);
        return new LicenseFailPDOStatement($this, $q);
    }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false
    {
        $this->maybeThrow($q);
        return new LicenseFailPDOStatement($this, $q);
    }
    public function maybeThrow(string $sql): void
    {
        if ($this->throwOn === null) {
            return;
        }
        $ex = new PDOException($this->throwOn['message']);
        $ex->errorInfo = [$this->throwOn['sqlstate'], $this->throwOn['driver_code'], $this->throwOn['message']];
        throw $ex;
    }
}
$GLOBALS['license_fail_pdo'] = new LicenseFailFakePDO();
function db(): PDO
{
    return $GLOBALS['license_fail_pdo'];
}
// Minimal mirror of app/core/helpers.php::setting()/save_setting(): real enough to route through the
// fake PDO above (so a simulated DB failure surfaces exactly where it would in production, on the
// lazy cache-fill query), without requiring the whole of helpers.php.
function setting(string $key, string $default = ''): string
{
    if (!isset($GLOBALS['_settings_cache'])) {
        $GLOBALS['_settings_cache'] = [];
        db()->query('SELECT setting_key, setting_value FROM settings'); /* no rows in this fake: maybeThrow() is the only effect that matters here */
    }
    return (string)($GLOBALS['_settings_cache'][$key] ?? $default);
}
require "$root/app/core/license.php";

$GLOBALS['license_fail_pdo']->throwOn = ['sqlstate' => '42S02', 'driver_code' => 1146, 'message' => "Table 'cmrweb.settings' doesn't exist"];
unset($GLOBALS['_license_state'], $GLOBALS['_settings_cache']);
$s = license_state();
check('settings table missing (installer not yet migrated) stays permissive, as before', $s['writable'] === true && $s['features']['cmr'] === true && $s['max_users'] === PHP_INT_MAX);

$GLOBALS['license_fail_pdo']->throwOn = ['sqlstate' => 'HY000', 'driver_code' => 2006, 'message' => 'MySQL server has gone away'];
unset($GLOBALS['_license_state'], $GLOBALS['_settings_cache']);
$s = license_state();
check('a real DB outage during the licence check blocks immediately (A-09), not "unlimited access"', $s['writable'] === false);
check('every feature is denied, not just "writable"', $s['features']['cmr'] === false && $s['features']['labels'] === false && $s['features']['dock'] === false && $s['features']['verification'] === false);
check('max_users drops to 0 rather than staying unlimited', $s['max_users'] === 0);
check('the licence error key is set so the admin screen explains why', $s['error'] === 'license_err_check_failed');
check('the translated message exists in all three languages', src_has(file_get_contents("$root/lang/en.php"), "'license_err_check_failed'") && src_has(file_get_contents("$root/lang/pt.php"), "'license_err_check_failed'") && src_has(file_get_contents("$root/lang/nl.php"), "'license_err_check_failed'"));

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
