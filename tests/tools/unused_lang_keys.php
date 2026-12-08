<?php

declare(strict_types=1);

/*
 * DC-07 helper (development only, report only): lists lang/en.php keys that no code refers to.
 *   php tests/tools/unused_lang_keys.php
 * A key counts as used when its exact text appears as a quoted string or a word in app/, public/, bin/ or sql/, or
 * when a literal in the code is a prefix of it followed by "_" (keys built at run time, such as 'ref_seg_num'.'_exact'
 * or 'status_'.$x), or when it is a plural form ("_one", chosen by t()). Review every reported key with grep before
 * removing it from en.php, pt.php and nl.php together.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 2);
$en = require $root . '/lang/en.php';
$corpus = '';
foreach (['app', 'public', 'bin', 'sql'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (preg_match('/\.(php|js|html|json|csv|sql)$/', $f->getPathname())) {
            $corpus .= file_get_contents($f->getPathname()) . "\n";
        }
    }
}
preg_match_all("/['\"]([a-z][a-z0-9_]{1,})['\"]/", $corpus, $m);
// literals ending in "_" are prefixes of run-time keys themselves ('hv_kind_'.$value)
$literals = array_unique($m[1]);
$unused = [];
foreach (array_keys($en) as $k) {
    if (str_ends_with($k, '_one')) {
        continue;
    }
    if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($k, '/') . '(?![A-Za-z0-9_])/', $corpus)) {
        continue;
    }
    foreach ($literals as $l) {
        if ($l !== $k && (str_starts_with($k, $l . '_') || (str_ends_with($l, '_') && str_starts_with($k, $l)))) {
            continue 2;
        }
    }
    $unused[] = $k;
}
echo count($unused) . " possibly unused key(s)\n" . implode("\n", $unused) . ($unused ? "\n" : '');
