<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl2: every bundled third-party component is listed in LICENSES.md and its license file is shipped.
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
$lic = (string)file_get_contents("$root/LICENSES.md");
preg_match_all('/\|\s*`([^`]+)`\s*\|\s*$/m', $lic, $m);
check('LICENSES.md lists license files', count($m[1]) >= 4);
foreach ($m[1] as $f) {
    check("license file shipped: $f", is_file("$root/$f") && filesize("$root/$f") > 100);
}
$a = (string)@file_get_contents("$root/public/assets/vendor/jsQR.LICENSE");
check('jsQR.LICENSE is the full Apache License 2.0 text', strlen($a) === 11358 && src_has($a, 'Version 2.0, January 2004') && src_has($a, 'END OF TERMS AND CONDITIONS') && src_has($a, 'limitations under the License.'));
foreach (['app/Lib/FPDF/fpdf.php' => 'FPDF', 'app/Lib/QR/qrlib.php' => 'PHP QR Code', 'public/assets/vendor/jsQR.js' => 'jsQR', 'public/assets/fonts/Inter-Variable.woff2' => 'Inter'] as $file => $name) {
    check("$name: bundled and listed", is_file("$root/$file") && src_has($lic, $name));
}
check('no pending license note left', !preg_match('/\badd `public\/assets\/vendor\/jsQR\.LICENSE`/', $lic));
exit($fail ? 1 : 0);
