<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2.4.0 (installer panel): the installer's answers file (--answers) and the options only it can give:
// chosen admin password, must-change flag, 2FA policy, preset installation code, company details, licence, JSON output.
// Uses the same recording fake database as v140pl1_installer_test.php (no MariaDB here).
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
$T = require $root . '/lang/en.php';
function t(string $k, array $v = []): string
{
    global $T;
    $s = (string)($T[$k] ?? $k);
    foreach ($v as $a => $b) {
        $s = str_replace('{' . $a . '}', (string)$b, $s);
    } return $s;
}

$GLOBALS['LOG'] = [];
$GLOBALS['SETTINGS'] = [];
function rec(string $s): void
{
    $GLOBALS['LOG'][] = $s;
}
function migration_table_ready(): void
{
}
function import_cmr_fields(): void
{
}
function run_pending_migrations(): array
{
    return [];
}
function migration_files(): array
{
    return [];
}
function save_setting(string $k, string $v): void
{
    rec("setting:$k=$v");
    $GLOBALS['SETTINGS'][$k] = $v;
}
function add_history(?string $sh, string $type, mixed $b = null, mixed $a = null, ?int $r = null, string $d = '', string $src = 'web'): string
{
    return 'x';
}
function totp_encryption_key(): string
{
    return str_repeat('k', 32);
}
require_once $root . '/app/core/passwords.php';
// password_problem() lives in helpers.php, which needs the whole application; the rule is copied from it here and
// the test below checks that the copy still matches the real one.
const FN_WEAK_PASSWORDS_T = ['password123', 'admin123'];
function password_problem(string $pw): ?string
{
    if (strlen($pw) < 10) {
        return 'short';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
        return 'letters';
    }
    if (in_array(strtolower($pw), FN_WEAK_PASSWORDS_T, true)) {
        return 'common';
    }
    return null;
}
final class FakeStmt extends PDOStatement
{
    public function __construct(private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->sql, 'INSERT INTO users')) {
            $GLOBALS['ADMIN'] = $params;
        } return true;
    }
}
final class FakePdo extends PDO
{
    public function __construct()
    {
    }
    public function exec(string $statement): int|false
    {
        return 0;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakeStmt($query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query === 'SHOW TABLES') {
            return new class () extends PDOStatement {
                public function __construct()
                {
                } public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                {
                    return [];
                }
            };
        }
        if ($query === 'SELECT @@SESSION.sql_mode') {
            return new class () extends PDOStatement {
                public function __construct()
                {
                } public function fetchColumn(int $column = 0): mixed
                {
                    return 'STRICT_TRANS_TABLES';
                }
            };
        }
        throw new RuntimeException('unexpected query ' . $query);
    }
    public function lastInsertId(?string $name = null): string|false
    {
        return '1';
    }
}
$GLOBALS['FAKE'] = new FakePdo();
function db(): PDO
{
    return $GLOBALS['FAKE'];
}
$_SESSION = [];
require $root . '/app/core/install.php';

$helpers = (string)file_get_contents($root . '/app/core/helpers.php');
check('the copied password rule matches helpers.php (10 characters, letters and digits)', src_has($helpers, 'if (strlen($pw) < 10) return t(\'password_too_short\');') && src_has($helpers, "if (!preg_match('/[A-Za-z]/',\$pw) || !preg_match('/[0-9]/',\$pw)) return t('password_letters_numbers');"));

$tmp = sys_get_temp_dir() . '/fnans_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$base = ['format' => 'fnctrl-install-answers', 'v' => 1, 'lang' => 'pt', 'base_url' => 'https://cmr.example.com', 'timezone' => 'Europe/Lisbon',
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'fnc_example', 'user' => 'fnc_example', 'pass' => 'db-secret-1'],
    'admin' => ['login' => 'Admin', 'name' => 'Ana Silva', 'password' => 'Chosen-Pass-77', 'must_change_password' => false, 'email' => 'ana@example.com'],
    'admin_2fa_required' => false, 'install_id' => 'fnc-7k2p-9xqm-4tda-h3wn',
    'company' => ['sender_name' => 'Example Lda', 'sender_street' => 'Rua 1', 'sender_postcode_city' => '1000-001 Lisboa', 'sender_country' => 'Portugal', 'sh_prefix' => 'pt', 'place_city' => 'Lisboa'],
    'license_text' => ' {"format":"fncontrol-license"} ', 'demo' => false];
$write = static function (array|string $data, int $mode = 0600) use ($tmp): string {
    $f = $tmp . '/answers-' . bin2hex(random_bytes(3)) . '.json';
    file_put_contents($f, is_string($data) ? $data : json_encode($data));
    chmod($f, $mode);
    return $f;
};

// ---- reading the file ----
$f = $write($base);
$a = install_read_answers($f);
check('answers file deleted right after it is read', !file_exists($f));
check('database password kept apart from the answers', $a['db_pass'] === 'db-secret-1' && !isset($a['in']['db_pass']));
check('login lower-cased, installation code and prefix upper-cased', $a['in']['admin_login'] === 'admin' && $a['in']['install_id'] === 'FNC-7K2P-9XQM-4TDA-H3WN' && $a['in']['sh_prefix'] === 'PT');
check('flags read: must change = no, 2FA = no, demo = no', $a['in']['admin_must_change'] === false && $a['in']['admin_2fa_required'] === false && $a['demo'] === false);
check('licence text trimmed', $a['license_text'] === '{"format":"fncontrol-license"}');
check('a valid answers file passes validation', install_validate($a['in']) === []);

$f = $write($base, 0644);
$err = '';
try {
    install_read_answers($f);
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses a file other users can read, and deletes it anyway', $err === t('install_err_answers_mode') && !file_exists($f));
$f = $write($base, 0640);
$err = '';
try {
    install_read_answers($f);
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses a group-readable file', $err === t('install_err_answers_mode'));
$target = $write($base);
$link = $tmp . '/link.json';
symlink($target, $link);
$err = '';
try {
    install_read_answers($link);
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses a symbolic link (and leaves its target alone)', $err === t('install_err_answers_file') && file_exists($target));
$err = '';
try {
    install_read_answers($write('{"format":"other","v":1}'));
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses another format', $err === t('install_err_answers_format'));
$err = '';
try {
    install_read_answers($write(['v' => 2] + $base));
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses another version', $err === t('install_err_answers_format'));
$err = '';
try {
    install_read_answers($write(str_repeat(' ', 70000)));
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses a file over 64 KB', $err === t('install_err_answers_file'));
$err = '';
try {
    install_read_answers($tmp . '/missing.json');
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('refuses a missing file', $err === t('install_err_answers_file'));
check('the owner check exists (a file of another user is refused)', src_has((string)file_get_contents($root . '/app/core/install.php'), "\$st['uid'] !== posix_geteuid()"));

// ---- validation of the new answers ----
$in = $a['in'];
check('weak admin password refused', install_validate(['admin_password' => 'short1'] + $in) === ['install_err_admin_password']);
check('common admin password refused', install_validate(['admin_password' => 'password123'] + $in) === ['install_err_admin_password']);
check('bad installation code refused', install_validate(['install_id' => 'FNC-IIII-0000-0000-0000'] + $in) === ['install_err_install_id']);
check('prefix of 5 letters refused', install_validate(['sh_prefix' => 'ABCDE'] + $in) === ['install_err_sh_prefix']);
check('prefix with digits refused', install_validate(['sh_prefix' => 'N1'] + $in) === ['install_err_sh_prefix']);
check('company name over 190 characters refused', install_validate(['sender_name' => str_repeat('x', 191)] + $in) === ['install_err_company']);
check('control characters in company details refused', install_validate(['sender_street' => "Rua\n1"] + $in) === ['install_err_company']);
$noName = $in;
unset($noName['sender_name']);
check('place of issue without a company name refused', install_validate($noName) === ['install_err_company']);
$plain = ['db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => 'x', 'db_user' => 'x', 'base_url' => 'https://a.example.com', 'timezone' => 'UTC', 'lang' => 'en', 'admin_login' => 'admin', 'admin_name' => 'A', 'admin_email' => 'a@example.com'];
check('answers without the new keys still validate (command line unchanged)', install_validate($plain) === []);

// ---- install_run with the panel answers ----
mkdir($tmp . '/sql/migrations', 0700, true);
copy($root . '/sql/schema.sql', $tmp . '/sql/schema.sql');
foreach (FN_INSTALL_DATA_MIGRATIONS as $m) {
    copy($root . '/sql/migrations/' . $m, $tmp . '/sql/migrations/' . $m);
}
$r = install_run($tmp, $in, static fn ($k) => null, false);
$S = $GLOBALS['SETTINGS'];
$admin = $GLOBALS['ADMIN'] ?? [];
check('chosen password stored as a hash and never handed back', isset($admin[2]) && password_verify('Chosen-Pass-77', $admin[2]) && $r['admin_password'] === '');
check('must-change honoured for a chosen password', ($admin[3] ?? null) === 0 && $r['must_change'] === false);
check('2FA policy honoured', ($S['admin_2fa_required'] ?? '') === '0');
check('installation code preset', ($S['install_id'] ?? '') === 'FNC-7K2P-9XQM-4TDA-H3WN');
check('company details and prefix saved', ($S['sender_name'] ?? '') === 'Example Lda' && ($S['sender_postcode_city'] ?? '') === '1000-001 Lisboa' && ($S['place_city'] ?? '') === 'Lisboa' && ($S['sh_prefix'] ?? '') === 'PT');
check('first-access wizard skipped when sender and place of issue are known', ($S['setup_wizard_pending'] ?? '') === '0');
$pos = static function (string $p): int {
    foreach ($GLOBALS['LOG'] as $i => $l) {
        if (str_starts_with($l, $p)) {
            return $i;
        }
    } return -1;
};
check('installation code saved before the admin and the licence code can be created', $pos('setting:install_id=') >= 0 && $pos('setting:install_id=') < $pos('setting:installed_at='));

$GLOBALS['SETTINGS'] = [];
$GLOBALS['LOG'] = [];
$partial = $in;
unset($partial['place_city']);
$r2 = install_run($tmp, $partial, static fn ($k) => null, false);
check('wizard still shown when the place of issue is missing', ($GLOBALS['SETTINGS']['setup_wizard_pending'] ?? '') === '1');

$GLOBALS['SETTINGS'] = [];
$gen = $plain;
$r3 = install_run($tmp, $gen, static fn ($k) => null, false);
$admin = $GLOBALS['ADMIN'] ?? [];
check('without a chosen password: temporary password shown once and must be changed', strlen($r3['admin_password']) === 16 && ($admin[3] ?? null) === 1 && $r3['must_change'] === true);
check('without answers: 2FA required and wizard pending (unchanged behaviour)', ($GLOBALS['SETTINGS']['admin_2fa_required'] ?? '') === '1' && ($GLOBALS['SETTINGS']['setup_wizard_pending'] ?? '') === '1' && !isset($GLOBALS['SETTINGS']['install_id']));
$genMustOff = $plain + ['admin_must_change' => false];
install_run($tmp, $genMustOff, static fn ($k) => null, false);
check('a generated password must always be changed, even if the answers say otherwise', (($GLOBALS['ADMIN'] ?? [])[3] ?? null) === 1);

// ---- 2.12.1: network answers (Behind Cloudflare + trusted proxies) ----
$helpersSrc = (string)file_get_contents($root . '/app/core/helpers.php');
$proxyCode = "const FN_TRUSTED_PROXY_MIN_PREFIX = [4 => 8, 16 => 16];\n";
foreach (['trusted_proxy_entry', 'trusted_proxy_invalid', 'trusted_proxy_list'] as $fn) {
    $proxyCode .= (string)src_function($helpersSrc, $fn) . "\n";
}
check('helpers.php still has the proxy rules the installer uses', src_has($helpersSrc, 'const FN_TRUSTED_PROXY_MIN_PREFIX = [4 => 8, 16 => 16];'));
if (!function_exists('setting')) {
    function setting(string $k, string $d = ''): string
    {
        return $GLOBALS['SETTINGS'][$k] ?? $d;
    }
}
eval($proxyCode);
$f = $write($base + ['network' => ['behind_cloudflare' => true, 'trusted_proxies' => '127.0.0.1, ::1, 173.245.48.0/20']]);
$a = install_read_answers($f);
check('network answers read', ($a['in']['behind_cloudflare'] ?? null) === true && ($a['in']['trusted_proxies'] ?? '') === '127.0.0.1, ::1, 173.245.48.0/20');
check('network answers validate', install_validate($a['in'] + $plain) === []);
$f = $write($base);
$a = install_read_answers($f);
check('without "network" nothing is set (unchanged behaviour)', !array_key_exists('behind_cloudflare', $a['in']) && !array_key_exists('trusted_proxies', $a['in']));
check('behind_cloudflare must be a boolean', install_validate(['behind_cloudflare' => 'yes'] + $plain) === ['install_err_network']);
check('an invalid proxy entry is refused', install_validate(['trusted_proxies' => '127.0.0.1, not-an-ip'] + $plain) === ['install_err_network']);
check('a range wider than /8 is refused', install_validate(['trusted_proxies' => '0.0.0.0/0'] + $plain) === ['install_err_network']);
check('an empty proxy list is refused', install_validate(['trusted_proxies' => ' '] + $plain) === ['install_err_network']);
$GLOBALS['SETTINGS'] = [];
install_run($tmp, $plain + ['behind_cloudflare' => true, 'trusted_proxies' => '10.1.2.3/8 ::1'], static fn ($k) => null, false);
check('install saves Behind Cloudflare and the normalised proxy list', ($GLOBALS['SETTINGS']['client_ip_header'] ?? '') === 'cf-connecting-ip' && ($GLOBALS['SETTINGS']['trusted_proxies'] ?? '') === '10.0.0.0/8, ::1');
$GLOBALS['SETTINGS'] = [];
install_run($tmp, $plain + ['behind_cloudflare' => false], static fn ($k) => null, false);
check('behind_cloudflare false leaves the direct address (no setting written)', !isset($GLOBALS['SETTINGS']['client_ip_header']) && !isset($GLOBALS['SETTINGS']['trusted_proxies']));

// ---- command ----
$cli = (string)file_get_contents($root . '/bin/fncontrol-install.php');
check('command accepts --answers and --json', src_has($cli, "'answers:', 'json'"));
check('answers file read before any question or database access', src_pos($cli, 'install_read_answers(') < src_pos($cli, '$in = $answers !== null'));
check('answers file deleted even when the command refuses to run as root', src_has($cli, "if (isset(\$opts['answers']) && is_file(\$option('answers')) && !is_link(\$option('answers'))) @unlink(\$option('answers'));"));
check('JSON result never carries a chosen password (only the generated one, empty otherwise)', src_has($cli, "'admin_password' => \$result['admin_password']") && src_has((string)file_get_contents($root . '/app/core/install.php'), "'admin_password' => \$chosen ? '' : \$password"));
check('licence failure is reported, never fatal', src_has($cli, "\$licenseResult['ok'] = \$licErr === '';") && !preg_match('/licErr[^;]*\$fail/', $cli));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require $root . '/lang/' . $l . '.php';
    $missing = array_filter(['install_err_admin_password', 'install_err_install_id', 'install_err_sh_prefix', 'install_err_company', 'install_err_network', 'install_err_answers_file', 'install_err_answers_mode', 'install_err_answers_owner', 'install_err_answers_format', 'install_step_config', 'install_step_license', 'install_license_ok', 'install_license_failed', 'install_verify_admin_ready'], static fn ($k) => !isset($L[$k]) || $L[$k] === '');
    check("new installer texts present in $l", $missing === []);
}

// 2.14.0: encrypted backups from the start
$a = install_read_answers($write($base + ['backup' => ['public_key' => base64_encode(str_repeat('k', 32)), 'retention_days' => 30]]));
check('backup key and retention read from the answers', $a['in']['backup_public_key'] === base64_encode(str_repeat('k', 32)) && $a['in']['backup_retention_days'] === 30);
$a = install_read_answers($write($base + ['backup' => ['public_key' => base64_encode(str_repeat('k', 32)), 'retention_days' => 9999]]));
check('retention outside 1-365 days falls back to 14', $a['in']['backup_retention_days'] === 14);
$err = '';
try {
    install_read_answers($write($base + ['backup' => ['public_key' => 'not-a-key']]));
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('an invalid backup key is refused', $err === t('install_err_backup'));
check('no backup answers: nothing set', !isset(install_read_answers($write($base))['in']['backup_public_key']));
$inst = (string)file_get_contents($root . '/app/core/install.php');
check('install stores the backup key and retention', src_has($inst, "save_setting('backup_public_key', \$in['backup_public_key']);"));
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail > 0 ? 1 : 0);
