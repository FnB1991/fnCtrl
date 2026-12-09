<?php

declare(strict_types=1);
/*
 * 2.10.1 (R19): production documents do not name an older release as the one they describe. The title line of every
 * release/production/*.md and docs/SPEC.md, and every "(<version> at the time of writing)" note, names either no
 * version or one of the current MINOR line (INSTALL.md and SECURITY.md said "2.2.0" in their titles until 2.10.0).
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
$current = trim((string)file_get_contents($root . '/VERSION'));
[$maj, $min] = array_map('intval', explode('.', $current));
$sameMinor = static function (string $v) use ($maj, $min): bool {
    $p = array_map('intval', explode('.', $v));
    return $p[0] === $maj && ($p[1] ?? -1) === $min;
};
$files = array_merge(glob($root . '/release/production/*.md') ?: [], [$root . '/docs/SPEC.md']);
check('documents found', count($files) >= 5);
foreach ($files as $f) {
    $name = substr($f, strlen($root) + 1);
    $text = (string)file_get_contents($f);
    $title = strtok($text, "\n") ?: '';
    preg_match_all('/\b(\d+\.\d+\.\d+)\b/', $title, $m);
    $old = array_values(array_filter($m[1], static fn (string $v): bool => !$sameMinor($v)));
    check("{$name}: the title names no older release", $old === [], $title);
    preg_match_all('/\b(\d+\.\d+\.\d+) at the time of writing\b/', $text, $m2);
    $oldNote = array_values(array_filter($m2[1], static fn (string $v): bool => !$sameMinor($v)));
    check("{$name}: \"at the time of writing\" names the current release line", $oldNote === [], implode(',', $oldNote));
}
$readme = (string)file_get_contents($root . '/README.md');
check('README: CI layout and Semgrep checks are described as blocking', !str_contains($readme, 'without failing') && str_contains($readme, 'fails on PSR-12'));

fn_harness_finish('v2101_doc_versions');
