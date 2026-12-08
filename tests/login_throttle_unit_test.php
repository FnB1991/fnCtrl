<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
require_once dirname(__DIR__).'/app/core/auth.php';
$cases = [
    [29,1], [30,1], [31,2], [32,3], [33,4], [34,5], [35,5], [100,5],
];
$failed = 0;
foreach ($cases as [$failures,$expected]) {
    $actual = login_account_delay_seconds($failures);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL failures=$failures expected=$expected got=$actual\n");
        $failed++;
    } else {
        echo "OK failures=$failures delay={$actual}s\n";
    }
}
$source = file_get_contents(dirname(__DIR__).'/app/core/auth.php');
if (src_has($source, 'usleep(')) {
    fwrite(STDERR, "FAIL usleep() still present\n");
    $failed++;
} else {
    echo "OK no usleep() in login flow\n";
}
if (!src_has($source, 'if($pair===5)') || !src_has($source, 'if($ipCount===20)')) {
    fwrite(STDERR, "FAIL threshold-crossing history guards missing\n");
    $failed++;
} else {
    echo "OK login-block history is recorded at threshold crossing\n";
}
if (!src_has($source, 'MAX(UNIX_TIMESTAMP(created_at))')) {
    fwrite(STDERR, "FAIL 15-minute block does not start at threshold-crossing attempt\n");
    $failed++;
} else {
    echo "OK 15-minute block starts at threshold-crossing attempt\n";
}
exit($failed === 0 ? 0 : 1);
