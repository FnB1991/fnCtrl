<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$targets = [];
foreach (glob($root.'/app/views/*.php') ?: [] as $f) {
    $targets[] = $f;
}
foreach (glob($root.'/public/*.php') ?: [] as $f) {
    $targets[] = $f;
}
$targets[] = $root.'/app/core/render.php';
$bad = [];
$allowlist = [];
foreach ($targets as $f) {
    if (isset($allowlist[$f])) {
        continue;
    }$s = (string)src_file($f);
    if (preg_match('/(?:^|\s)on[a-z]+\s*=|javascript\s*:/i', $s)) {
        $bad[] = str_replace($root.'/', '', $f);
    }
}
echo $bad ? "FAIL inline event handlers or javascript: in ".implode(', ', $bad)."\n" : "PASS no inline event attributes or javascript: in required PHP sources\n";
exit($bad ? 1 : 0);
