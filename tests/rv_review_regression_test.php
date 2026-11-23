<?php
declare(strict_types=1);
// Regression checks for the technical review of FNCTRL_PLANO_TECNICO_REFERENCIAS.md (RV-11 and RV-14).
// RV-11: every shipment function that takes the write lock commits before it releases it.
// RV-14: text that iconv cannot convert never reaches the PDF as raw UTF-8 bytes.
// Pure source and function checks; no database.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

// ---- RV-11: commit before RELEASE_LOCK ----
$source = (string)file_get_contents($root . '/app/core/shipments.php');
$chunks = preg_split('/^(?=function )/m', $source) ?: [];
$lockedFunctions = 0;
foreach ($chunks as $chunk) {
    if (!str_contains($chunk, 'RELEASE_LOCK')) continue;
    $lockedFunctions++;
    preg_match('/^function ([a-z_0-9]+)/m', $chunk, $m);
    $name = $m[1] ?? '?';
    $commit = strpos($chunk, '->commit()');
    $release = strpos($chunk, 'RELEASE_LOCK');
    check("RV-11 $name commits before the first RELEASE_LOCK", $commit !== false && $release !== false && $commit < $release);
}
check('RV-11 at least four shipment functions take the write lock', $lockedFunctions >= 4);

// ---- RV-14: PDF text encoding ----
require_once $root . '/app/core/pdf.php';
$fallback = MiniPDF::latin1_fallback("Łódź é\r\n\xFF");
check('RV-14 fallback keeps only printable ASCII and line breaks', (bool)preg_match('/^[\x20-\x7E\r\n]*$/', $fallback));
check('RV-14 fallback replaces unconvertible characters with "?"', str_starts_with($fallback, '?'));

if (extension_loaded('iconv')) {
    $pdf = new MiniPDF();
    $esc = new ReflectionMethod(MiniPDF::class, 'esc');
    $encode = static fn(string $text): string => (string)$esc->invoke($pdf, $text);
    check('RV-14 convertible text becomes Windows-1252 (o acute = 0xF3)', $encode('ó') === "\xF3");
    check('RV-14 convertible text carries no UTF-8 lead byte', !str_contains($encode('Çãó'), "\xC3"));
    check('RV-14 parentheses and backslashes stay escaped for the PDF stream', $encode('a(b)\\c') === 'a\\(b\\)\\\\c');
    check('RV-14 approximate sign keeps its Windows-1252 code point', $encode('≈') === chr(0x88));
} else {
    echo "SKIP RV-14 iconv extension not loaded; conversion checks not executed\n";
}

echo $fail === 0 ? "ALL OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
