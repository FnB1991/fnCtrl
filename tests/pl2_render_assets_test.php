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
    $v = is_file($file) ? (string)filemtime($file) : '1';
    return $path.'?v='.$v;
}
function current_user(): ?array
{
    return ['id' => 1,'display_name' => 'Test Admin','role' => 'admin'];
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
function can(string $perm): bool
{
    return false;
}
function csrf_token(): string
{
    return 'test-token';
}
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="test-token">';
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
    return 'render-asset-test-nonce';
}
require dirname(__DIR__).'/app/core/render.php';
ob_start();
page_header('Render asset test');
page_footer();
$html = ob_get_clean();
foreach (['href="favicon.svg"','assets/img/brand/apple-touch-icon.png','assets/app.css?v=','assets/app.js?v=','assets/img/brand/fnctrl-mark-light.svg?v='] as $needle) {
    if (!src_has($html, $needle)) {
        throw new RuntimeException('render.php did not version '.$needle);
    }
}
if (src_has($html, 'csp-nonce')) {
    throw new RuntimeException('page_header must not expose a CSP nonce meta tag');
}
if (!src_has($html, 'href="assets/fonts/Inter-Variable.woff2" as="font"') || src_has($html, 'Inter-Variable.woff2?v=')) {
    throw new RuntimeException('Font preload must match the unversioned CSS font URL');
}
echo "PASS: page_header/page_footer executed; font preload URL matches CSS without a query string.\n";
