<?php

declare(strict_types=1);
/*
 * 2.8.3: every entry point (public/*.php, bin/*.php) loads app/core/typed.php before it calls a typed accessor.
 * 2.8.2 called to_str() in public/index.php before bootstrap.php was loaded, so every page answered HTTP 500 in a
 * real installation (the test harnesses load the core first, which hid it). The second check runs the real
 * public/index.php in a separate PHP process without any test bootstrap.
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
$accessor = '/\b(to_str|to_str_or_null|to_int|to_int_or_null|to_float|to_float_or_null|to_arr|to_arr_or_null|to_str_list|to_int_list|config_value|fetch_rows|pdo_query|date_text)\s*\(/';
$loader = '#require(_once)?\s+[^;]*((typed|bootstrap|helpers|install|db)\.php|/app/core/\')#'; // the installer loads the core in a loop
$late = [];
foreach (array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/bin/*.php') ?: []) as $file) {
    $code = (string)file_get_contents($file);
    // comments and strings are not calls
    $plain = '';
    foreach (token_get_all($code) as $tok) {
        $plain .= is_array($tok) ? (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true) ? str_repeat(' ', strlen($tok[1])) : $tok[1]) : $tok;
    }
    if (!preg_match($accessor, $plain, $m, PREG_OFFSET_CAPTURE)) {
        continue;
    }
    $first = (int)$m[0][1];
    $load = preg_match($loader, $code, $l, PREG_OFFSET_CAPTURE) ? (int)$l[0][1] : PHP_INT_MAX;
    if ($load > $first) {
        $late[] = basename($file) . ' (' . trim($m[1][0]) . ')';
    }
}
check('every entry point loads the typed accessors before the first call', $late === [], implode(', ', $late));

// public/index.php in a fresh process, as a web server runs it: whatever fails later (no configuration here), it must not
// be an undefined function in its first lines
$out = (string)shell_exec('cd ' . escapeshellarg(sys_get_temp_dir()) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/public/index.php') . ' 2>&1');
check('public/index.php starts without an undefined function', !str_contains($out, 'Call to undefined function'), substr($out, 0, 300));
fn_harness_finish('v283_entry_points');
