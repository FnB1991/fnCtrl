<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
// v2.0.0: changelog items may carry an optional 'audience'=>'admin' tag (default 'user' when absent).
// Non-admins see only user-facing items; admins see everything, including admin-only items and versions.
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

$data = require "$root/app/data/changelog.php";

// --- data-level checks -------------------------------------------------
$allItems = array_merge(...array_column($data, 'items'));
check(
    'every audience value, when present, is exactly "admin"',
    !array_filter($allItems, fn ($i) => array_key_exists('audience', $i) && $i['audience'] !== 'admin')
);
$adminItems = array_filter($allItems, fn ($i) => ($i['audience'] ?? 'user') === 'admin');
check('at least one admin-only item exists (1.4.0/1.5.0/1.6.0 licensing work)', count($adminItems) >= 3);
$byVersion = [];
foreach ($data as $v) {
    $byVersion[$v['version']] = $v['items'];
}
check('1.6.0 exists and every item in it is admin-only', isset($byVersion['1.6.0']) && !array_filter($byVersion['1.6.0'], fn ($i) => ($i['audience'] ?? 'user') === 'user'));
check('1.5.0 exists and has both a user item and an admin item', isset($byVersion['1.5.0'])
    && array_filter($byVersion['1.5.0'], fn ($i) => ($i['audience'] ?? 'user') === 'user')
    && array_filter($byVersion['1.5.0'], fn ($i) => ($i['audience'] ?? 'user') === 'admin'));
check('1.4.0 exists and has both user items and an admin item', isset($byVersion['1.4.0'])
    && count(array_filter($byVersion['1.4.0'], fn ($i) => ($i['audience'] ?? 'user') === 'user')) >= 2
    && array_filter($byVersion['1.4.0'], fn ($i) => ($i['audience'] ?? 'user') === 'admin'));

// --- view-level checks ---------------------------------------------------
function require_login(): array
{
    return ['id' => 1, 'role' => $GLOBALS['__audience_test_role']];
}
function current_lang(): string
{
    return 'en';
}
function t(string $k, array $v = []): string
{
    return $k;
}
function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES);
}
function page_header(string $t): void
{
}
function page_footer(): void
{
}
function render(string $role): string
{
    global $root;
    $GLOBALS['__audience_test_role'] = $role;
    ob_start();
    require "$root/app/views/changelog.php";
    return (string) ob_get_clean();
}

$userHtml = render('operator');
$adminHtml = render('admin');

check('non-admin never sees the word "Licence" admin wording from 1.6.0', !str_contains($userHtml, 'two-column cards'));
check('admin sees the 1.6.0 licence-page redesign text', src_has($adminHtml, 'two-column cards'));
check('non-admin does not see the online licence-check admin item', !str_contains($userHtml, 'automatic online licence check'));
check('admin sees the online licence-check admin item', src_has($adminHtml, 'automatic online licence check'));
check('both audiences see the read-only mode user item from 1.5.0', src_has($userHtml, 'read-only (view-only) mode') && src_has($adminHtml, 'read-only (view-only) mode'));
check('non-admin has strictly fewer rendered items than admin', src_count($userHtml, '<li>') < src_count($adminHtml, '<li>'));
check('admin html contains no version with zero items (every version in $data has a card)', src_count($adminHtml, '<section class="card changelog-version">') === count($data));

exit($fail ? 1 : 0);
