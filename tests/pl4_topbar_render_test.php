<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function asset_url(string $path): string
{
    $file = dirname(__DIR__).'/public/'.$path;
    return $path.'?v='.(is_file($file) ? (string)filemtime($file) : '1');
}
function current_user(): array
{
    return ['id' => 1,'login' => 'admin','display_name' => 'PL4 Test Admin','role' => 'admin'];
}
function current_lang(): string
{
    return 'en';
}
function flashes(): array
{
    return [];
}
function setting(string $key, string $default = ''): string
{
    return $default;
}
function can(string $permission): bool
{
    return true;
}
function csrf_token(): string
{
    return 'pl4-test-token';
}
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="pl4-test-token">';
}
function app_url(string $page = 'dashboard', array $params = []): string
{
    return 'index.php?'.http_build_query(['p' => $page] + $params);
}
function t(string $key, array $vars = []): string
{
    return $key;
}
function role_label(string $role): string
{
    return $role;
}
function csp_nonce(): string
{
    return 'pl4-topbar-test-nonce';
}
require dirname(__DIR__).'/app/core/render.php';
$_GET = ['p' => 'dashboard'];
ob_start();
page_header('PL4 Topbar Test');
echo '<section class="card"><h2>Rendered view fixture</h2><p>Topbar layout regression fixture.</p></section>';
page_footer();
$html = ob_get_clean();
if (src_has($html, '<kbd') || preg_match('/<kbd\b/i', $html)) {
    throw new RuntimeException('Rendered topbar must not contain a kbd element.');
}
if (!src_has($html, 'id="global-search-input"')) {
    throw new RuntimeException('Global search input missing.');
}
if (!src_has($html, 'class="topbar"')) {
    throw new RuntimeException('Topbar missing.');
}
$out = sys_get_temp_dir().'/fncontrol-pl4-topbar.html';
file_put_contents($out, $html);
echo "PASS: page_header/page_footer executed; topbar kbd absent; global search present; HTML saved to {$out}\n";
