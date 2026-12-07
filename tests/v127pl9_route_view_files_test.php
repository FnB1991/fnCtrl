<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl9: every route linked from the menu must resolve to an existing view file
// (index.php maps ?p=<route> to app/views/<route>.php).
$root = dirname(__DIR__);
$render = file_get_contents($root.'/app/core/render.php');
$index = file_get_contents($root.'/public/index.php');
preg_match_all("/app_url\\('([a-z0-9-]+)'\\)/", $render, $m);
$routes = array_unique(array_merge($m[1], ['customers-review','customers','history','settings']));
$fail = 0;
foreach ($routes as $r) {
    if (!src_has($index, "'".$r."'")) {
        continue;
    }
    $ok = is_file($root.'/app/views/'.$r.'.php');
    echo ($ok ? 'PASS' : 'FAIL')." view file for route {$r}\n";
    if (!$ok) {
        $fail++;
    }
}
$stale = is_file($root.'/app/views/customer-review.php');
echo ($stale ? 'FAIL' : 'PASS')." old customer-review.php removed\n";
if ($stale) {
    $fail++;
}
exit($fail ? 1 : 0);
