<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class TotpViewStatement extends PDOStatement
{
    private array $row = [];
    private array $rows = [];
    public function __construct(private string $sql, private string $mode)
    {
    }
    public function execute(?array $params = null): bool
    {
        if (src_has($this->sql, 'SELECT totp_enabled_at,totp_secret_enc')) {
            $this->row = $this->mode === 'enabled' ? ['totp_enabled_at' => '2026-11-18 00:00:00','totp_secret_enc' => 'encrypted'] : ['totp_enabled_at' => null,'totp_secret_enc' => null];
        }
        if (src_has($this->sql, 'FROM trusted_devices')) {
            $this->rows = $this->mode === 'enabled' ? [['id' => 1,'created_at' => '2026-11-17 10:00:00','expires_at' => '2026-12-17 10:00:00','last_used_at' => '2026-11-18 00:00:00','ip_address' => '192.0.2.10','user_agent' => 'Mozilla/5.0 Chrome/130.0 Windows']] : [];
        }
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->row ?: false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}
class TotpViewPDO extends PDO
{
    public function __construct(private string $mode)
    {
    }public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new TotpViewStatement($query, $this->mode);
    }
}
$GLOBALS['totp_view_mode'] = $argv[1] ?? 'all';
$GLOBALS['totp_view_db'] = new TotpViewPDO($GLOBALS['totp_view_mode']);
function db(): PDO
{
    return $GLOBALS['totp_view_db'];
}
function t(string $key, array $vars = []): string
{
    $catalog = $GLOBALS['totp_view_catalog'] ??= require dirname(__DIR__).'/lang/en.php';
    $v = (string)($catalog[$key] ?? $key);
    foreach ($vars as $k => $x) {
        $v = str_replace('{'.$k.'}', (string)$x, $v);
    }return $v;
}
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="fixture">';
}
function asset_url(string $p): string
{
    return $p.'?v=fixture';
}
if (!function_exists('admin_2fa_policy_active')) {
    function admin_2fa_policy_active(): bool
    {
        return false;
    }
} // v2.3.0 (bug 8) stub
function fmt_local(?string $v): string
{
    return $v ?? '—';
}
function app_url(string $p = 'dashboard', array $params = []): string
{
    return 'index.php?p='.$p;
}
function page_header(string $title): void
{
    echo '<!doctype html><html><head><title>'.h($title).'</title></head><body><h1>'.h($title).'</h1>';
}
function theme_init_script(): string
{
    return '';
}
function page_footer(): void
{
    echo '</body></html>';
}
function current_user(): ?array
{
    return null;
}
function current_lang(): string
{
    return 'en';
}
function setting(string $key, string $default = ''): string
{
    return $default;
}
function maintenance_active(): bool
{
    return false;
}
function maintenance_message(): string
{
    return '';
}
function require_login(): array
{
    return ['id' => 7,'login' => 'fixture-user','display_name' => 'Fixture User','role' => 'admin','language' => 'en'];
}
function attempt_login(string $l, string $p, bool $m = false): ?string
{
    return null;
}
function redirect(string $url): never
{
    throw new RuntimeException('Unexpected redirect: '.$url);
}
function client_ip(): ?string
{
    return '192.0.2.10';
}
function csrf_check(): void
{
}
function flash(string $type, string $message): void
{
}
function login_attempt_record(string $ip, string $login, bool $success): void
{
}
function login_record_threshold_events(string $ip, string $login): void
{
}
function session_global_version(): int
{
    return 1;
}
require dirname(__DIR__).'/app/core/totp.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$mode = $GLOBALS['totp_view_mode'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
if ($mode === 'all') {
    foreach (['login_form','login','disabled','setup','enabled'] as $view) {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($view);
        exec($cmd.' 2>&1', $lines, $code);
        $html = implode("\n", $lines);
        $lines = [];
        $ok = $code === 0 && src_has($html, '<!doctype html>');
        if ($view === 'login_form') {
            $ok = $ok && src_has($html, 'autocomplete="username"') && src_has($html, 'autocomplete="current-password"');
        }if ($view === 'login') {
            $ok = $ok && src_has($html, 'autocomplete="one-time-code"') && src_has($html, 'name="remember_device"');
        }if ($view === 'disabled') {
            $ok = $ok && src_has($html, 'name="action" value="totp_start"') && src_has($html, 'Activate');
        }if ($view === 'setup') {
            $ok = $ok && src_has($html, 'data:image/png;base64,') && src_has($html, 'totp-manual-key');
        }if ($view === 'enabled') {
            $ok = $ok && src_has($html, 'Trusted computers') && src_has($html, 'totp_disable');
        }echo ($ok ? 'PASS ' : 'FAIL ').'TOTP '.$view.' view rendered\n';
        if (!$ok) {
            exit(1);
        }
    }exit(0);
}
if ($mode === 'login_form') {
    define('FNCONTROL_TEST_BOOTSTRAP', true);
    $_GET = [];
    require dirname(__DIR__).'/public/login.php';
} elseif ($mode === 'login') {
    define('FNCONTROL_TEST_BOOTSTRAP', true);
    $_GET = ['step' => '2fa'];
    $_SESSION['pending_2fa'] = ['user_id' => 7,'started_at' => time(),'attempts' => 0,'login' => 'fixture-user'];
    require dirname(__DIR__).'/public/login.php';
} elseif ($mode === 'disabled') {
    $_SESSION['uid'] = 7;
    require dirname(__DIR__).'/app/views/password.php';
} elseif ($mode === 'setup') {
    $_SESSION['uid'] = 7;
    $_SESSION['totp_setup'] = ['secret' => totp_generate_secret(),'started_at' => time()];
    require dirname(__DIR__).'/app/views/password.php';
} elseif ($mode === 'enabled') {
    $_SESSION['uid'] = 7;
    require dirname(__DIR__).'/app/views/password.php';
} else {
    throw new RuntimeException('Unknown view mode.');
}
