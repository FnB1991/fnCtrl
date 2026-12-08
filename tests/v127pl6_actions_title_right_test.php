<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$css = file_get_contents(__DIR__.'/../public/assets/app.css');
$b = substr($css, strrpos($css, '/* v1.2.7-pl6'));
$c = [['Actions title right on the 4 list tables',src_has($b, 'users-table thead th:last-child{text-align:right}') && src_has($b, 'th.actions-heading') && src_has($b, 'th.col-actions')],
    ['buttons stay right (pl5)',src_has($css, '.row-actions{justify-content:flex-end}')],
    ['block is last',strrpos($css, '/* v1.2.7-pl6') > strrpos($css, '/* v1.2.7-pl5')]];
$ok = 0;
foreach ($c as [$l,$r]) {
    echo ($r ? 'PASS ' : 'FAIL ').$l."\n";
    if ($r) {
        $ok++;
    }
}echo "$ok/".count($c)." checks passed\n";
exit($ok === count($c) ? 0 : 1);
