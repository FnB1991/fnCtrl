<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl25: two-point CMR calibration. Simulates printers with known feed errors (offset and scale per axis),
// "measures" the calibration marks through the real transform, solves, and checks that every CMR position then
// lands on its nominal spot.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$GLOBALS['_settings'] = [];
function setting(string $k, string $d = ''): string
{
    return $GLOBALS['_settings'][$k] ?? $d;
}
function t(string $k, array $v = []): string
{
    return $k;
}
require "$root/app/core/documents.php";

check('defaults are the ones the print has always used (scale Y 1.02 when unset)', cmr_print_transform() === ['sx' => 1.0,'sy' => 1.02,'ox' => 0.0,'oy' => 0.0]);
$printer = fn (array $p, array $q) => [$q[0] * $p['kx'] + $p['dx'],$q[1] * $p['ky'] + $p['dy']]; // physical printer error
$cases = [
 'perfect printer, neutral settings' => [['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0],['kx' => 1,'ky' => 1,'dx' => 0,'dy' => 0]],
 'printer 2 mm right, 1.5 mm low' => [['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0],['kx' => 1,'ky' => 1,'dx' => 2,'dy' => 1.5]],
 'printer shrinks 1% and shifts' => [['sx' => 1,'sy' => 1.02,'ox' => 0,'oy' => 0],['kx' => 0.99,'ky' => 0.985,'dx' => -1.2,'dy' => 3.1]],
 'already-calibrated settings, small drift' => [['sx' => 1.003,'sy' => 1.018,'ox' => 0.8,'oy' => -1.1],['kx' => 1.004,'ky' => 0.998,'dx' => 0.6,'dy' => -0.4]],
];
$marks = cmr_calibration_marks();
foreach ($cases as $name => [$cur,$p]) {
    $A = $printer($p, cmr_apply_transform($cur, ...$marks['A']));
    $B = $printer($p, cmr_apply_transform($cur, ...$marks['B']));
    $new = cmr_calibration_solve($cur, $A[0], $A[1], $B[0], $B[1]);
    $worst = 0.0;
    foreach ([[18,20],[105,148],[200,290],[60,250],[150,40]] as $pt) {
        [$x,$y] = $printer($p, cmr_apply_transform($new, $pt[0], $pt[1]));
        $worst = max($worst, abs($x - $pt[0]), abs($y - $pt[1]));
    }
    check("$name: every field within 0.05 mm after calibration (worst ".number_format($worst, 3).")", $worst < 0.05);
}
$neutral = cmr_calibration_solve(['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0], 20, 30, 180, 270);
check('perfect measurements keep neutral values', $neutral === ['sx' => 1.0,'sy' => 1.0,'ox' => 0.0,'oy' => 0.0]);
$err = function (callable $f): string {
    try {
        $f();
        return 'none';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
check('measurements 25% off (wrong edge or wrong scale) are rejected', $err(fn () => cmr_calibration_solve(['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0], 20, 30, 140, 230)) === 'calibration_out_of_range');
check('swapped/garbage measurements rejected', $err(fn () => cmr_calibration_solve(['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0], 180, 270, 20, 30)) === 'calibration_out_of_range');
check('X beyond the A4 width (215 mm) rejected', $err(fn () => cmr_calibration_solve(['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0], 40, 30, 215, 270)) === 'calibration_enter_all');
$page = file_get_contents("$root/app/views/page-setup.php");
check('page setup validates X up to 210 and Y up to 297', src_has($page, "\$num('cal_ax',210),\$num('cal_ay',297),\$num('cal_bx',210),\$num('cal_by',297)"));
check('scale warning uses 3% on both axes', src_has($page, "abs(\$new['sx']-1)>0.03||abs(\$new['sy']-1)>0.03"));
check('on-screen preview intentionally shows nominal (paper) positions', src_has(file_get_contents("$root/app/views/new.php"), 'The on-screen preview shows where the data lands on the PAPER'));
check('huge offset rejected', $err(fn () => cmr_calibration_solve(['sx' => 1,'sy' => 1,'ox' => 0,'oy' => 0], 50, 60, 210, 300 - 10)) === 'calibration_out_of_range');

$doc = file_get_contents("$root/app/core/documents.php");
$page = file_get_contents("$root/app/views/page-setup.php");
check('CMR PDF uses the shared transform', src_has($doc, '$cal=cmr_print_transform();') && src_has($doc, '[$x,$y]=cmr_apply_transform($cal,'));
check('calibration sheet prints the marks through the current transform', src_has((string)src_function($doc, 'calibration_pdf'), 'cmr_apply_transform($cal,$nx,$ny)'));
check('page setup has the two-point form and saves all four values with history', src_has($page, "name=\"tab\" value=\"cmr_calibrate\"") && src_has($page, "cmr_calibration_solve(") && src_has($page, "'CMR calibration applied'"));
check('scale Y field shows the effective default 1.02', src_has($page, "setting('cmr_scale_y','1.02')"));
check('large but plausible scale change shows a "print at 100%" warning', src_has($page, "t('calibration_scale_warning')"));
check('decimal comma accepted', src_has($page, "str_replace(',','.'"));
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['calibration_two_point','calibration_step_print','calibration_step_measure','calibration_step_enter','calibration_point','calibration_expected','calibration_from_left','calibration_from_top','calibration_note','calibration_apply','calibration_applied','calibration_enter_all','calibration_out_of_range','calibration_invalid_current','calibration_scale_warning'], fn ($k) => empty($L[$k]));
    check("$l has the calibration texts",!$miss);
}
exit($fail === 0 ? 0 : 1);
