<?php

declare(strict_types=1);

// ARC-02: POST handling lives in app/actions/<route>.php, shared setup in app/pages/<route>.php, rendering in
// app/views/<route>.php; public/index.php runs them through fn_page_files().
require __DIR__ . '/_harness.php';
require_once dirname(__DIR__) . '/app/core/routes.php';
$root = dirname(__DIR__);

/** top-level return statements (outside functions/closures) in a PHP file */
function arc02_toplevel_returns(string $file): array
{
    $t = token_get_all((string)file_get_contents($file));
    $depth = 0;
    $fn = [];
    $pending = false;
    $lines = [];
    foreach ($t as $tk) {
        if (is_array($tk) && $tk[0] === T_FUNCTION) {
            $pending = true;
        }
        if ($tk === '{' || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            if ($pending) {
                $fn[] = $depth;
                $pending = false;
            }
        }
        if ($tk === '}') {
            if ($fn && end($fn) === $depth) {
                array_pop($fn);
            } $depth--;
        }
        if ($tk === ';') {
            $pending = false;
        }
        if (is_array($tk) && $tk[0] === T_RETURN && !$fn) {
            $lines[] = $tk[2];
        }
    }
    return $lines;
}

$views = glob($root . '/app/views/*.php') ?: [];
$withPost = array_values(array_filter($views, static fn (string $f): bool => str_contains((string)file_get_contents($f), "REQUEST_METHOD']")));
check('no view handles POST any more (no REQUEST_METHOD check in app/views)', $withPost === [], implode(', ', array_map('basename', $withPost)));

$actions = glob($root . '/app/actions/*.php') ?: [];
check('20 page actions exist (2.9.0: shipment-templates)', count($actions) === 20, (string)count($actions));
foreach ($actions as $a) {
    $route = basename($a, '.php');
    check("action $route has a view", is_file("$root/app/views/$route.php"));
    check("action $route ends the request with exit, never a top-level return", arc02_toplevel_returns($a) === []);
}
foreach (glob($root . '/app/pages/*.php') ?: [] as $pg) {
    $route = basename($pg, '.php');
    check("setup $route never returns at top level (that would let the action/view run)", arc02_toplevel_returns($pg) === []);
    check("view $route loads its setup with require_once", str_contains((string)file_get_contents("$root/app/views/$route.php"), "require_once dirname(__DIR__) . '/pages/$route.php';"));
}

$rel = static fn (array $files): array => array_map(static fn (string $f): string => substr($f, strlen($root) + 1), $files);
check('GET runs only the view', $rel(fn_page_files('carriers', 'GET')) === ['app/views/carriers.php']);
check('POST runs setup, action, then view', $rel(fn_page_files('carriers', 'POST')) === ['app/pages/carriers.php', 'app/actions/carriers.php', 'app/views/carriers.php']);
check('POST on a page without an action renders the view only', $rel(fn_page_files('dashboard', 'POST')) === ['app/views/dashboard.php']);
check('unknown route renders not-found', $rel(fn_page_files('no-such-page', 'GET')) === ['app/views/not-found.php']);
check('a route with path characters never reaches the file system', $rel(fn_page_files('../core/db', 'POST')) === ['app/views/not-found.php']);

fn_harness_finish('arc02_page_split_test');
