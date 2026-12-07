<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 1.2.7-pl2: customers table widths must cover all 8 columns (with actions) and 7 (without), each summing to 100%.
$css = file_get_contents(__DIR__.'/../public/assets/app.css');
$block = substr($css, strrpos($css, '/* v1.2.7-pl2'));
$ok = 0;
$checks = [];
foreach (['.has-actions' => 8,':not(.has-actions)' => 7] as $sel => $n) {
    $sum = 0;
    $found = 0;
    for ($i = 1;$i <= $n;$i++) {
        if (preg_match('/\.customers-table'.preg_quote($sel, '/').' th:nth-child\('.$i.'\)[^{]*\{width:(\d+)%/', $block, $m)) {
            $found++;
            $sum += (int)$m[1];
        }
    }
    $checks[] = ["$sel: $n columns defined",$found === $n];
    $checks[] = ["$sel: widths sum to 100% ($sum)",$sum === 100];
}
$checks[] = ['inside min-width:900px media query',src_has($block, '@media(min-width:900px)')];
$checks[] = ['appended at the end of app.css',str_ends_with(rtrim($css), '}') && strrpos($css, '/* v1.2.7-pl2') > strrpos($css, '/* v1.2.7 customer data quality')];
foreach ($checks as [$l,$r]) {
    echo ($r ? 'PASS ' : 'FAIL ').$l."\n";
    if ($r) {
        $ok++;
    }
}
echo "$ok/".count($checks)." customer column checks passed\n";
exit($ok === count($checks) ? 0 : 1);
