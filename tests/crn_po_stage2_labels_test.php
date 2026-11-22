<?php
declare(strict_types=1);
// Stage 2 (decision 2): pallet labels print the PO for non-Amazon customers too, whenever a line has a CRN and a PO.
// Amazon labels keep their behaviour (PO only). Renders the real render_labels_pdf() in a child process, decompresses the
// FPDF content streams and reads the text drawn. No database: the child only needs the settings cache.
//
//   php tests/crn_po_stage2_labels_test.php                        runs the checks
//   php tests/crn_po_stage2_labels_test.php --render <case> <root>  child mode: writes the PDF to stdout

$root = dirname(__DIR__);
$dot = "\xB7"; // "·" in the label's Windows-1252 encoding
$cases = [
    'amazon' => ['is_amazon' => true, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900001', 'crn_display' => 'CRN900001', 'po' => 'PO-A-1', 'crn' => 'CRN900001']]],
    'other_crn_po' => ['is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900002', 'crn_display' => 'CRN900002', 'po' => 'PO-B-1', 'crn' => 'CRN900002']]],
    'other_crn_only' => ['is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900003', 'crn_display' => 'CRN900003', 'po' => '', 'crn' => 'CRN900003']]],
    'other_po_only' => ['is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900004', 'crn_display' => 'CRN900004', 'po' => '', 'crn' => 'CRN900004'],
        ['ref_type' => 'po', 'ref_value' => 'PO-C-2', 'crn_display' => '', 'po' => 'PO-C-2', 'crn' => null]]],
];

if (($argv[1] ?? '') === '--render') {
    $name = (string)$argv[2]; $root = (string)$argv[3];
    $case = $cases[$name] ?? null;
    if ($case === null) { fwrite(STDERR, "unknown case\n"); exit(2); }
    $GLOBALS['T'] = require $root . '/lang/en.php';
    $GLOBALS['CONFIG'] = ['app' => ['app_secret' => str_repeat('k', 40)]]; // test-only secret for the pallet QR token
    $GLOBALS['_settings_cache'] = [
        'label_logo_path' => '', 'label_company' => 'Example Sender B.V.', 'label_address' => 'Example Street 1',
        'sender_name' => 'Example Sender B.V.', 'sender_street' => 'Example Street 1', 'sender_postcode_city' => 'Eindhoven',
        'sender_country' => 'The Netherlands', 'place_city' => 'Eindhoven', 'sh_prefix' => 'NL',
    ];
    function db(): PDO { static $p = null; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
    require $root . '/app/core/helpers.php';
    require $root . '/app/core/references.php';
    require $root . '/app/core/pdf.php';
    require $root . '/app/core/documents.php';
    $codes = ['NL2212370001-P01'];
    render_labels_pdf([
        'sh' => 'NL2212370001', 'company' => 'Test BV', 'street' => 'Test Street 1', 'postcode_city' => '5652 AC Eindhoven',
        'country' => 'The Netherlands', 'country_iso' => 'NL', 'is_amazon' => $case['is_amazon'], 'pallets' => $case['pallets'],
        'ctn' => 10, 'gross_kg' => '100.00', 'goods' => 'Computer Parts', 'planned_carrier' => 'DHL', 'cmr_date' => '2026-11-22',
        'refs' => $case['refs'],
    ], $codes);
}

// ---------------- parent
$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

/** Text drawn on the first page of a label PDF (FPDF compresses its content streams with zlib). */
function label_texts(string $root, string $case, string $self): array {
    $cmd = [PHP_BINARY, $self, '--render', $case, $root];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('cannot start the renderer');
    $pdf = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
    if ($code !== 0 || !str_starts_with($pdf, '%PDF')) throw new RuntimeException("render $case failed (exit $code): " . trim($err));
    $text = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
    foreach ($streams[1] as $s) {
        $plain = @gzuncompress($s);
        $text .= ($plain !== false ? $plain : $s) . "\n";
    }
    preg_match_all('/\((.*?)\) Tj/s', $text, $m);
    return $m[1];
}
function has_text(array $texts, string $needle): bool { foreach ($texts as $t) if (str_contains($t, $needle)) return true; return false; }

try {
    $amazon = label_texts($root, 'amazon', __FILE__);
    check('Amazon label: the PO is printed', has_text($amazon, 'PO-A-1'));
    check('Amazon label: no CRN text is printed (behaviour unchanged)', !has_text($amazon, 'CRN900001'));

    $other = label_texts($root, 'other_crn_po', __FILE__);
    check('non-Amazon CRN + PO label: the PO is printed', has_text($other, 'PO-B-1'));
    check('non-Amazon CRN + PO label: the CRN is still printed', has_text($other, 'CRN900002'));
    check('non-Amazon CRN + PO label: CRN and PO share the row ("CRN · PO ...")', has_text($other, 'CRN900002 ' . $dot . ' PO PO-B-1'));
    check('non-Amazon CRN + PO label: the title names CRN / PO', has_text($other, 'CUSTOMER REFERENCE \\(CRN / PO\\) \\(1\\)'));

    $crnOnly = label_texts($root, 'other_crn_only', __FILE__);
    check('non-Amazon CRN without PO: only the CRN is printed (no PO text)', has_text($crnOnly, 'CRN900003') && !has_text($crnOnly, $dot . ' PO'));
    check('non-Amazon CRN without PO: the title stays CRN only', has_text($crnOnly, 'CUSTOMER REFERENCE \\(CRN\\) \\(1\\)'));

    $poOnly = label_texts($root, 'other_po_only', __FILE__);
    check('PO-only line on a non-Amazon label: "PO PO-C-2" is printed', has_text($poOnly, 'PO PO-C-2'));
    check('PO-only line: the CRN line next to it is still printed', has_text($poOnly, 'CRN900004'));
} catch (Throwable $e) {
    $fail++; echo "FAIL unexpected: " . $e->getMessage() . "\n";
}

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILING\n";
exit($fail === 0 ? 0 : 1);
