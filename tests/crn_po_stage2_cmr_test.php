<?php
declare(strict_types=1);
// Stage 2: the CMR prints the PO of every reference line that has one (Amazon, other customers and PO-only lines), and a
// long PO is shortened inside its box. Renders the real cmr_pdf() in a child process (it writes the PDF and exits) and reads
// the text operators of the uncompressed content stream. No database: the child defines db() and get_shipment() as stubs.
//
//   php tests/crn_po_stage2_cmr_test.php                 runs the checks
//   php tests/crn_po_stage2_cmr_test.php --render <case> <root>   child mode: writes the PDF to stdout
$root = dirname(__DIR__);
$cases = [
    'amazon' => ['company' => 'Amazon EU', 'is_amazon' => true, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900001', 'crn_display' => 'CRN900001', 'po' => 'PO-A-1', 'crn' => 'CRN900001']]],
    'other_crn_po' => ['company' => 'Acme BV', 'is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900002', 'crn_display' => 'CRN900002', 'po' => 'PO-B-1', 'crn' => 'CRN900002']]],
    'other_crn_only' => ['company' => 'Acme BV', 'is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900003', 'crn_display' => 'CRN900003', 'po' => '', 'crn' => 'CRN900003']]],
    'po_only' => ['company' => 'Acme BV', 'is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900004', 'crn_display' => 'CRN900004', 'po' => '', 'crn' => 'CRN900004'],
        ['ref_type' => 'po', 'ref_value' => 'PO-C-2', 'crn_display' => '', 'po' => 'PO-C-2', 'crn' => null]]],
    'multi_pallet' => ['company' => 'Acme BV', 'is_amazon' => false, 'pallets' => 3, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900005', 'crn_display' => 'CRN900005', 'po' => 'PO-D-1', 'crn' => 'CRN900005'],
        ['ref_type' => 'crn', 'ref_value' => 'CRN900006', 'crn_display' => 'CRN900006', 'po' => 'PO-D-2', 'crn' => 'CRN900006']]],
    'long_po' => ['company' => 'Acme BV', 'is_amazon' => false, 'pallets' => 1, 'refs' => [
        ['ref_type' => 'crn', 'ref_value' => 'CRN900007', 'crn_display' => 'CRN900007', 'po' => 'PO-LONG-' . str_repeat('X', 31), 'crn' => 'CRN900007']]],
];

if (($argv[1] ?? '') === '--render') {
    // ---------------- child: render one case to stdout
    $name = (string)$argv[2]; $root = (string)$argv[3];
    $case = $cases[$name] ?? null;
    if ($case === null) { fwrite(STDERR, "unknown case\n"); exit(2); }
    $GLOBALS['T'] = require $root . '/lang/en.php';
    $GLOBALS['_settings_cache'] = [
        'cmr_position_file' => 'app/data/cmr_field_positions_mm.csv', 'cmr_scale_x' => '1.00', 'cmr_scale_y' => '1.000',
        'cmr_offset_x_mm' => '0', 'cmr_offset_y_mm' => '0', 'reprint_search_days' => '90', 'cmr_copies' => '1',
        'sender_name' => 'Example Sender B.V.', 'sender_street' => 'Example Street 1', 'sender_postcode_city' => 'Eindhoven',
        'sender_country' => 'The Netherlands', 'place_city' => 'Eindhoven', 'sh_prefix' => 'NL',
    ];
    function db(): PDO { static $p = null; return $p ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
    require $root . '/app/core/helpers.php';
    require $root . '/app/core/references.php';
    require $root . '/app/core/pdf.php';
    require $root . '/app/core/documents.php';
    function get_shipment(string $sh): array|false {
        global $case;
        $refs = [];
        foreach ($case['refs'] as $i => $r) $refs[] = $r + ['position' => $i + 1, 'active' => 1, 'crn_display' => $r['crn_display']];
        return ['sh' => $sh, 'printed_at' => gmdate('Y-m-d H:i:s'), 'cmr_date' => '2026-11-22', 'pallets' => $case['pallets'],
            'ctn' => 10, 'gross_kg' => '100.00', 'net_kg_manual' => '', 'goods' => 'Computer Parts', 'instructions' => '',
            'planned_carrier' => '', 'is_amazon' => $case['is_amazon'], 'company' => $case['company'], 'street' => 'Test Street 1',
            'postcode_city' => '5652 AC Eindhoven', 'country' => 'The Netherlands', 'refs' => $refs];
    }
    cmr_pdf('NL2212370001');
}

// ---------------- parent: run each case and read what the CMR draws
$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
function render(string $name, string $root): array {
    $cmd = [PHP_BINARY, __FILE__, '--render', $name, $root];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) throw new RuntimeException('cannot start the renderer');
    $pdf = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
    if ($code !== 0 || !str_starts_with($pdf, '%PDF')) throw new RuntimeException("render $name failed (exit $code): " . trim($err));
    // every text operator: "1 0 0 1 <x> <y> Tm (<text>) Tj" (strings are not compressed by MiniPDF)
    preg_match_all('/BT \/F\d ([\d.]+) Tf 1 0 0 1 ([\d.\-]+) ([\d.\-]+) Tm \((.*?)\) Tj/', $pdf, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $t) $out[] = ['size' => (float)$t[1], 'x' => (float)$t[2], 'y' => (float)$t[3], 'text' => $t[4]];
    return $out;
}
function texts(array $ops): array { return array_column($ops, 'text'); }
function at(array $ops, string $text): ?array { foreach ($ops as $o) if ($o['text'] === $text) return $o; return null; }

try {
    $amazon = render('amazon', $root);
    check('Amazon: the PO is printed next to its CRN', in_array('PO-A-1', texts($amazon), true) && in_array('CRN900001', texts($amazon), true));

    $other = render('other_crn_po', $root);
    check('non-Amazon CRN with PO: the PO is printed now (stage 2 decision)', in_array('PO-B-1', texts($other), true) && in_array('CRN900002', texts($other), true));
    $po = at($other, 'PO-B-1'); $crn = at($other, 'CRN900002');
    check('non-Amazon: the PO sits in its own column box, to the right of the CRN and left of the next column', $po !== null && $crn !== null && $po['x'] > $crn['x'] && $po['x'] < 99.4 * 72 / 25.4);

    check('non-Amazon: the PO is drawn at 10 pt (stage 2 decision, maximum)', $po !== null && $po['size'] === 10.0);
    check('non-Amazon: the CRN keeps its 9 pt bold size (unchanged)', $crn !== null && $crn['size'] === 9.0);

    $crnOnly = render('other_crn_only', $root);
    check('non-Amazon CRN without PO: no PO text is drawn', !array_filter(texts($crnOnly), static fn(string $t): bool => str_starts_with($t, 'PO-')));
    check('non-Amazon CRN without PO: the CRN itself is still printed', in_array('CRN900003', texts($crnOnly), true));

    $poOnly = render('po_only', $root);
    check('PO-only line: the PO is printed and the CRN column of that line is empty', in_array('PO-C-2', texts($poOnly), true) && in_array('CRN900004', texts($poOnly), true));

    $multi = render('multi_pallet', $root);
    check('multiple pallets: every PO of the shipment is printed once on the single CMR', count(array_filter(texts($multi), static fn(string $t): bool => $t === 'PO-D-1')) === 1 && count(array_filter(texts($multi), static fn(string $t): bool => $t === 'PO-D-2')) === 1);
    check('multiple pallets: the CMR still prints the pallet count (3 Pallets) as before', in_array('3', texts($multi), true) && in_array('Pallets', texts($multi), true));

    $long = render('long_po', $root);
    $longText = '';
    foreach (texts($long) as $t) if (str_starts_with($t, 'PO-LONG-')) $longText = $t;
    check('long PO (40 characters): shortened with "..." and not run into the next column', $longText !== '' && str_ends_with($longText, '...') && strlen($longText) < 40);
    $longPo = at($long, $longText);
    check('long PO: never drawn below the 7 pt floor (DL-021 decision d)', $longPo !== null && $longPo['size'] === 7.0);
    check('long PO: the shortened text stays inside its box (starts inside the PO column)', $longPo !== null && $longPo['x'] >= 72.3 * 72 / 25.4 - 1 && $longPo['x'] < 99.4 * 72 / 25.4);
} catch (Throwable $e) {
    $fail++; echo "FAIL unexpected: " . $e->getMessage() . "\n";
}

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILING\n";
exit($fail === 0 ? 0 : 1);
