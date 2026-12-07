<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.4.0: error summary for the fnAdmin panel notice.
 * Unexpected errors (the "temporarily unavailable" response) are counted in storage/logs/error-summary.json and the
 * summary travels with the online licence check. The description sent out must never carry paths, quoted values,
 * e-mail addresses or long numbers.
 */
define('FNCONTROL_TEST_BOOTSTRAP', true);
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
$read = static fn (string $f): string => (string)file_get_contents($root . '/' . $f);

$tmp = sys_get_temp_dir() . '/fn-error-report-' . bin2hex(random_bytes(4));
putenv('FN_TEST_ERROR_REPORT_FILE=' . $tmp . '/logs/error-summary.json');
require_once $root . '/app/core/error_report.php';

check('empty summary before any error', error_report_summary() === ['total' => 0, 'last_at' => 0, 'last' => '']);

$s = error_report_scrub('uncaught', 'PDOException', "SQLSTATE[23000]: Duplicate entry 'ACME BV' for key 'login' in /home/site/htdocs/app/core/db.php");
check('quoted values removed', !str_contains($s, 'ACME') && src_has($s, '<value>'));
check('paths removed', !str_contains($s, '/home/site') && src_has($s, '<path>'));
check('context and class kept', str_starts_with($s, '[uncaught] PDOException: SQLSTATE[23000]'));
$s = error_report_scrub('fatal', 'ErrorException', 'Mail to john.doe@example.com failed for order 1234567890 on C:\\sites\\fn\\x.php');
check('e-mail removed', !str_contains($s, 'john.doe') && src_has($s, '<email>'));
check('long numbers removed', !str_contains($s, '1234567890') && src_has($s, '<n>'));
check('windows paths removed', !str_contains($s, 'sites') && src_has($s, '<path>'));
check('length capped', mb_strlen(error_report_scrub('x', 'RuntimeException', str_repeat('word ', 200))) <= FN_ERROR_REPORT_MAX_TEXT);
check('context cannot inject', !str_contains(error_report_scrub("a]\n<b>", 'X', ''), '<b>'));

$before = time();
error_report_record(new RuntimeException("Table 'shipments' is full"), 'uncaught');
error_report_record(new PDOException('SQLSTATE[HY000] [2002] Connection refused'), 'bootstrap');
$sum = error_report_summary();
check('two errors counted', $sum['total'] === 2);
check('last time recorded', $sum['last_at'] >= $before);
check('last description is the newest, scrubbed', $sum['last'] === '[bootstrap] PDOException: SQLSTATE[HY000] [2002] Connection refused');
check('folder created by the first error', is_dir($tmp . '/logs'));

file_put_contents($tmp . '/logs/error-summary.json', '{broken');
error_report_record(new RuntimeException('x'), 'uncaught');
check('a damaged file restarts the count instead of failing', error_report_summary()['total'] === 1);

putenv('FN_TEST_ERROR_REPORT_FILE=/proc/forbidden/dir/error-summary.json');
$ok = true;
try {
    error_report_record(new RuntimeException('x'), 'uncaught');
} catch (Throwable $e) {
    $ok = false;
}
check('an unwritable location never throws', $ok);

// wiring
$eh = $read('app/core/error_handling.php');
check('unavailable response counts the error', src_has($eh, "require_once __DIR__ . '/error_report.php'") && src_has($eh, 'error_report_record($e, $context)'));
$lo = $read('app/core/license_online.php');
check('licence check sends the summary', src_has($lo, "'errors' => error_report_summary()"));
check('system health shows the summary', src_has($read('app/views/system-health.php'), 'error_report_summary()'));
foreach (['en', 'pt', 'nl'] as $l) {
    $lang = require $root . "/lang/$l.php";
    check("$l has the health texts", isset($lang['health_errors'], $lang['health_errors_none'], $lang['health_errors_value'], $lang['health_errors_hint']));
}
check('summary file is not tracked by git', src_has($read('.gitignore'), '/storage/logs/*'));

@unlink($tmp . '/logs/error-summary.json');
@rmdir($tmp . '/logs');
@rmdir($tmp);
echo $fail === 0 ? "OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
