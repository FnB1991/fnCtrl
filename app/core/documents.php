<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/authz.php';
require_once __DIR__ . '/settings_values.php';

/** 2.9.0: the copies of a plain-paper CMR: number => [mark, colour]. Colours follow the usual CMR copy colours. */
const CMR_COPY_MARKS = [
    1 => ['1  Copy for sender', [0.80, 0.10, 0.10]],
    2 => ['2  Copy for consignee', [0.10, 0.30, 0.80]],
    3 => ['3  Copy for carrier', [0.10, 0.55, 0.20]],
    4 => ['4  File copy', [0.0, 0.0, 0.0]],
];
/** 2.9.0: the most CMRs in one combined PDF */
const CMR_MULTI_MAX = 50;
/**
 * 2.9.0: how the CMR is printed. 'preprinted' = text only, on pre-printed CMR forms (with printer calibration);
 * 'plain' = the whole form on plain A4 paper, one colour-marked page per copy. Existing installations keep
 * 'preprinted' (the default); new installations start with 'plain' (app/core/install.php).
 */
function cmr_print_mode(): string
{
    return setting('cmr_print_mode', 'preprinted') === 'plain' ? 'plain' : 'preprinted';
}
function cmr_pdf(string $sh, int $onlyCopy = 0): never
{
    $s = get_shipment($sh);
    if (!$s) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('err_shipment_not_found'));
    }if (strtotime(to_str($s['printed_at']).' UTC') < time() - (int)setting('reprint_search_days', '90') * 86400) {
        throw new RuntimeException(t('err_reprint_window'));
    }
    cmr_pdf_print($s, null, $onlyCopy)->output('CMR-'.$sh.($onlyCopy > 0 ? '-copy'.$onlyCopy : '').'.pdf');
}
/**
 * 2.9.0: one PDF with the CMRs of several shipments (at most CMR_MULTI_MAX), in the given order, each with all its
 * copies. Unknown, cancelled or out-of-window shipments are skipped. Null when none is left.
 * @param list<string> $shs
 * @return array{pdf:MiniPDF,printed:list<string>}|null
 */
function cmr_pdf_multi(array $shs): ?array
{
    $pdf = null;
    $printed = [];
    $window = time() - (int)setting('reprint_search_days', '90') * 86400;
    foreach (array_slice(array_values(array_unique($shs)), 0, CMR_MULTI_MAX) as $sh) {
        $s = get_shipment($sh);
        if (!$s || to_str($s['cmr_status']) !== 'Printed' || strtotime(to_str($s['printed_at']).' UTC') < $window) {
            continue;
        }
        $pdf = cmr_pdf_print($s, $pdf);
        $printed[] = to_str($s['sh']);
    }
    return $pdf ? ['pdf' => $pdf,'printed' => $printed] : null;
}
/**
 * 2.9.0: the printable CMR of a shipment in the configured print mode, added to $pdf (or a new document). With
 * $onlyCopy (1-4) only that copy is printed, for a reprint of one lost copy.
 * @param array<mixed> $s get_shipment() row with refs
 */
function cmr_pdf_print(array $s, ?MiniPDF $pdf = null, int $onlyCopy = 0): MiniPDF
{
    $pdf ??= new MiniPDF(210, 297);
    $copies = max(1, min(4, (int)setting('cmr_copies', '1')));
    $list = ($onlyCopy >= 1 && $onlyCopy <= 4) ? [$onlyCopy] : range(1, $copies);
    if (cmr_print_mode() === 'preprinted') {
        $pdf->addPage();
        cmr_pdf_layer($pdf, $s, false);
        $pdf->repeatCurrentPage(count($list));
        return $pdf;
    }
    foreach ($list as $copy) {
        $pdf->addPage();
        cmr_draw_form($pdf);
        cmr_pdf_layer($pdf, $s, true);
        cmr_draw_copy_mark($pdf, $copy);
    }
    return $pdf;
}
/** 2.9.0: the colour mark of a plain-paper CMR copy: a coloured bar on the left edge and the copy title on top */
function cmr_draw_copy_mark(MiniPDF $pdf, int $copy): void
{
    [$label, $rgb] = CMR_COPY_MARKS[$copy] ?? CMR_COPY_MARKS[4];
    $pdf->fillRect(12, 10, 3, 275, $rgb);
    $pdf->colorText(200, 7, $label, $rgb, 9, true, 'right');
}
/**
 * 2.8.0: the CMR of a shipment as PDF bytes. With $withForm the consignment-note form itself (frame, box numbers and
 * titles) is drawn under the text, for e-mail and the API: the recipient has no pre-printed paper. One copy, no
 * printer calibration. Null when the shipment does not exist.
 */
function cmr_pdf_bytes(string $sh, bool $withForm = true): ?string
{
    $s = get_shipment($sh);
    if (!$s) {
        return null;
    }
    return cmr_pdf_document($s, $withForm)->bytes();
}
/**
 * the CMR text layer (and, with $withForm, the drawn form) of a loaded shipment.
 * @param array<mixed> $s get_shipment() row with refs
 */
function cmr_pdf_document(array $s, bool $withForm): MiniPDF
{
    $pdf = new MiniPDF(210, 297);
    if ($withForm) {
        cmr_draw_form($pdf);
    }
    cmr_pdf_layer($pdf, $s, $withForm);
    $copies = $withForm ? 1 : max(1, min(4, (int)setting('cmr_copies', '1')));
    if ($copies > 1) {
        $pdf->repeatCurrentPage($copies);
    }
    return $pdf;
}
/**
 * the CMR text of a shipment on the current page. $withForm: the form is drawn (plain paper), so the SH is printed
 * in full and no printer calibration applies.
 * @param array<mixed> $s get_shipment() row with refs
 */
function cmr_pdf_layer(MiniPDF $pdf, array $s, bool $withForm): void
{
    $cfg = setting('cmr_position_file', 'app/data/cmr_field_positions_mm.csv');
    $path = dirname(__DIR__, 2).'/'.$cfg;
    $rows = parse_csv_rows($path);
    $pos = [];
    foreach ($rows as $r) {
        $pos[to_str(to_arr($r)['field'])] = $r;
    }
    // 2.7.2: every country on the CMR is the full English name ("NL" -> "The Netherlands"); box 4 is the sender's country
    $senderCountry = country_print_name(setting('sender_country', ''));
    $sender = ['s_name' => setting('sender_name', ''),'s_str' => setting('sender_street'),'s_city' => setting('sender_postcode_city', ''),'s_cty' => $senderCountry,
      'x_name' => setting('sender_name', ''),'x_str' => setting('sender_street'),'x_city' => setting('sender_postcode_city', ''),'x_cty' => $senderCountry];
    $consigneeCountry = country_print_name(to_str($s['country']), to_str($s['country_iso'] ?? ''));
    [$shText, $shShift] = $withForm ? [to_str($s['sh']), CMR_SH_FULL_SHIFT_MM] : cmr_sh_print(to_str($s['sh']));
    $data = $sender + [
      'sh' => $shText,
      'c_name' => $s['company'],'c_str' => $s['street'],'c_city' => $s['postcode_city'],'c_cty' => $consigneeCountry,
      'd_city' => $s['postcode_city'],'d_cty' => $consigneeCountry,
      't_city' => setting('sender_postcode_city', ''),'t_cty' => $senderCountry,'t_date' => date_text('d-m-Y', to_str($s['cmr_date'])),
      'docs' => 'See details in attached Packing List','carrier' => trim(to_str($s['planned_carrier'] ?? '')),
      // box 16 also carries the carrier's address (looked up by the planned carrier's name)
      ...cmr_carrier_address_fields(trim(to_str($s['planned_carrier'] ?? ''))),
      'g_l1' => 'This Order Contains:','g_v1' => to_str($s['pallets']),'g_u1' => (to_int($s['pallets']) === 1 ? 'Pallet' : 'Pallets'),
      'g_l2' => 'Quantity:','g_v2' => (string)to_int($s['ctn'] ?? 0),'g_u2' => (to_int($s['ctn'] ?? 0) === 1 ? 'Carton' : 'Cartons'),
      'g_l3' => 'Goods:',

      'r_lbl' => 'Reference :','box11' => number_format(to_float($s['gross_kg']), 2, '.', '').' kg',
      'g_desc' => $s['goods'],'keepdry' => '',
      'i13_1' => '','i13_2' => '','i13_3' => '',
      'e_city' => setting('place_city', ''),'e_date' => date_text('d-m-Y', to_str($s['cmr_date'])),
      'y_name' => 'Name:','y_truck' => 'TruckNr.:','y_date' => 'Date:'
    ];
    if (!empty($s['net_kg_manual'])) {
        $data['g_l4'] = 'Net Weight';
        $data['g_v4'] = number_format(to_float($s['net_kg_manual']), 2, '.', '');
        $data['g_u4'] = 'Kgs';
    }
    $ins = array_values(array_filter(array_map('trim', explode("\n", to_str($s['instructions']))), static fn ($v) => $v !== ''));
    $data['keepdry'] = $ins[0] ?? '';
    for ($i = 1;$i <= 3;$i++) {
        $data['i13_'.$i] = $ins[$i] ?? '';
    }
    foreach (to_arr($s['refs']) as $i => $r) {
        $n = $i;
        $data['ref'.$n] = to_arr($r)['crn_display'] ?: (to_arr($r)['ref_value'] ?? to_arr($r)['crn']);
        $data['po'.$n] = $s['is_amazon'] ? to_arr($r)['po'] : '';
    }
    // a drawn form needs no printer calibration
    $cal = $withForm ? ['sx' => 1.0,'sy' => 1.02,'ox' => 0.0,'oy' => 0.0] : cmr_print_transform();
    foreach ($pos as $key => $r) {
        if (!array_key_exists($key, $data) || $data[$key] === '') {
            continue;
        }
        [$x,$y] = cmr_apply_transform($cal, to_float(to_arr($r)['x_mm']) + ($key === 'sh' ? $shShift : 0.0), to_float(to_arr($r)['y_mm']));
        $height = to_float(to_arr($r)['height_mm']);
        $width = to_float(to_arr($r)['width_mm']);
        $font = to_str(to_arr($r)['font']);
        preg_match('/(\d+(?:\.\d+)?)pt/i', $font, $m);
        $size = isset($m[1]) ? (float)$m[1] : 9;
        $bold = str_contains(strtolower($font), 'bold');
        $align = str_contains(strtolower($font), 'right aligned') ? 'right' : (str_contains(strtolower($font), 'centred') ? 'center' : 'left');
        $pdf->text($x, $y + $height * 0.73, to_str($data[$key]), $size, $bold, $align, $width);
    }
    // 2.9.0: the seal number in box 18 (carrier's reservations and observations), when switched on in Page setup
    $seal = trim(to_str($s['seal_number'] ?? ''));
    if ($seal !== '' && setting('cmr_print_seal', '0') === '1') {
        [$sx, $sy] = cmr_apply_transform($cal, 112.0, 95.0);
        $pdf->text($sx, $sy, 'Seal no.: '.$seal, 9, true, 'left', 86);
    }
    // 2.9.0: the QR code of the proof-of-delivery page in box 19, when proof of delivery is switched on
    if (function_exists('pod_active') && pod_active() && to_str($s['cmr_status'] ?? 'Printed') !== 'Cancelled') {
        pod_draw_qr($pdf, pod_link(to_str($s['sh'])), $cal);
    }
}
/**
 * 2.8.0: the frame of an international consignment note (CMR) with its box numbers and English titles, for a CMR sent
 * by e-mail or downloaded through the API. Positions match app/data/cmr_field_positions_mm.csv. The SH number is printed
 * in full on a drawn form (there is no pre-printed prefix).
 */
function cmr_draw_form(MiniPDF $pdf): void
{
    $boxes = [
        [18, 10, 92, 24, '1  Sender (name, address, country)'], [110, 10, 90, 24, 'CMR  International consignment note'],
        [18, 36, 92, 26, '2  Consignee (name, address, country)'], [110, 36, 90, 26, '16  Carrier (name, address, country)'],
        [18, 63, 92, 16, '3  Place of delivery of the goods'], [110, 63, 90, 16, '17  Successive carriers'],
        [18, 80, 92, 16, '4  Place and date of taking over the goods'], [110, 80, 90, 30, "18  Carrier's reservations and observations"],
        [18, 97, 92, 13, '5  Documents attached'], [18, 113, 182, 72, '6-12  Marks and numbers, packages, nature of the goods, gross weight, volume'],
        [18, 186, 182, 5, ''], [18, 192, 92, 24, "13  Sender's instructions"], [110, 192, 90, 24, '19  Special agreements'],
        [18, 217, 92, 22, '14  Cash on delivery / 15  Payment instructions'], [110, 217, 90, 22, '20  To be paid by'],
        [18, 240, 92, 14, '21  Established in / on'], [110, 240, 90, 14, ''],
        [18, 257, 62, 28, '22  Signature and stamp of the sender'], [81, 257, 60, 28, '23  Signature and stamp of the carrier'],
        [142, 257, 58, 28, '24  Goods received'],
    ];
    foreach ($boxes as [$x, $y, $w, $h, $label]) {
        $pdf->rect($x, $y, $w, $h, 0.3);
        if ($label !== '') {
            $pdf->text($x + 1, $y + 2.6, $label, 5.5);
        }
    }
}
function label_pdf_text(FPDF $pdf, float $x, float $y, string $text, float $size = 7, bool $bold = false, string $align = 'L', float $width = 0): void
{
    $text = iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text) ?: $text;
    if ($width > 0) {
        while ($size > 4.5) {
            $pdf->SetFont('Arial', $bold ? 'B' : '', $size);
            if ($pdf->GetStringWidth($text) <= $width - 1) {
                break;
            } $size -= 0.5;
        }
        $pdf->SetFont('Arial', $bold ? 'B' : '', $size);
        $pdf->SetXY($x, $y - $size * 0.32);
        $pdf->Cell($width, max(3.5, $size * 0.48), $text, 0, 0, $align);
    } else {
        $pdf->SetFont('Arial', $bold ? 'B' : '', $size);
        $pdf->Text($x, $y, $text);
    }
}
/**
 * @param array<mixed> $s
 * @param array<mixed> $palletCodes
 */
function render_labels_pdf(array $s, array $palletCodes, bool $isSample = false): never
{
    $root = dirname(__DIR__, 2);
    require_once $root . '/app/Lib/FPDF/fpdf.php';
    require_once $root . '/app/Lib/QR/qrlib.php';
    if (!function_exists('imagepng')) {
        throw new RuntimeException(t('err_gd_required'));
    }

    $pdf = new FPDF('L', 'mm', [152, 102]);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    $refs = to_arr($s['refs'] ?? []);
    $amazon = (bool)($s['is_amazon'] ?? false);
    $n = max(1, to_int($s['pallets'] ?? count($palletCodes)));
    $tempFiles = [];
    try {
        $pageNumbers = $isSample ? [1, $n] : range(1, $n);
        foreach ($pageNumbers as $p) {
            $pdf->AddPage();
            $logoSetting = setting('label_logo_path', '');
            $sourceLogo = $logoSetting !== '' ? $root . '/' . $logoSetting : '';
            if ($sourceLogo !== '' && is_file($sourceLogo) && strtolower(pathinfo($sourceLogo, PATHINFO_EXTENSION)) !== 'svg') {
                $logoInfo = @getimagesize($sourceLogo);
                if ($logoInfo && $logoInfo[0] > 0 && $logoInfo[1] > 0) {
                    $scale = min(30 / $logoInfo[0], 12 / $logoInfo[1]);
                    $logoW = $logoInfo[0] * $scale;
                    $logoH = $logoInfo[1] * $scale;
                    $pdf->Image($sourceLogo, 4, 2, $logoW, $logoH);
                    $companyX = 4 + $logoW + 3;
                } else {
                    $companyX = 5;
                }
            } else {
                $companyX = 5;
            }
            label_pdf_text($pdf, $companyX, 7, setting('label_company', setting('sender_name', '')), 11, true);
            label_pdf_text($pdf, $companyX, 12, setting('label_address', setting('sender_street', '').' · '.setting('sender_postcode_city', '').' · '.country_print_name(setting('sender_country', ''))), 8);
            label_pdf_text($pdf, 112, 7, 'SH', 8, true);
            label_pdf_text($pdf, 112, 13, to_str($s['sh']), 14, true, 'L', 36);
            $pdf->Line(4, 17, 148, 17);

            label_pdf_text($pdf, 5, 22, 'SHIP TO', 8, true);
            $customer = to_str($s['company'] ?? '');
            $customerSize = 24;
            $customerEncoded = iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $customer) ?: $customer;
            while ($customerSize > 12) {
                $pdf->SetFont('Arial', 'B', $customerSize);
                if ($pdf->GetStringWidth($customerEncoded) <= 116) {
                    break;
                }
                $customerSize -= 0.5;
            }
            label_pdf_text($pdf, 5, 32, $customer, $customerSize, true, 'L', 116);
            // 2.7.2: full English country name on the address line; the big box shows the ISO code resolved from the
            // country (a code stored from the first letters of a name, like "RE" for "Reino Unido", is not trusted)
            $labelCountry = country_print_name(to_str($s['country'] ?? ''), to_str($s['country_iso'] ?? ''));
            label_pdf_text($pdf, 5, 38, trim(to_str($s['postcode_city'] ?? '') . ', ' . $labelCountry), 10, false, 'L', 116);
            $pdf->Rect(124, 20, 24, 18);
            $iso = country_resolve(to_str($s['country'] ?? ''), to_str($s['country_iso'] ?? '')) ?: strtoupper(to_str($s['country_iso'] ?? ''));
            $isoSize = 46;
            $pdf->SetFont('Arial', 'B', $isoSize);
            while ($pdf->GetStringWidth($iso) > 21 && $isoSize > 20) {
                $isoSize -= 1;
                $pdf->SetFont('Arial', 'B', $isoSize);
            }$w = to_float($pdf->GetStringWidth($iso));
            $pdf->Text(136 - $w / 2, 29 + $isoSize * 0.3528 * 0.35, $iso);
            $pdf->Line(4, 40, 148, 40);

            label_pdf_text($pdf, 5, 45, 'PALLET', 9, true);
            // Keep the complete pallet fraction to the left of the reserved QR area (x=54..76).
            $whole = (string)$p;
            $suffix = ' / ' . $n;
            $wholeSize = 70.0;
            $suffixSize = 38.0;
            $wholeEncoded = $whole;
            $suffixEncoded = $suffix;
            do {
                $pdf->SetFont('Arial', 'B', $wholeSize);
                $wholeWidth = to_float($pdf->GetStringWidth($wholeEncoded));
                $pdf->SetFont('Arial', 'B', $suffixSize);
                $suffixWidth = to_float($pdf->GetStringWidth($suffixEncoded));
                if ($wholeWidth + $suffixWidth <= 47) {
                    break;
                }
                if ($suffixSize > 22) {
                    $suffixSize -= 1;
                } else {
                    $wholeSize -= 1;
                }
            } while ($wholeSize > 30);
            label_pdf_text($pdf, 5, 70, $whole, $wholeSize, true);
            label_pdf_text($pdf, 5 + $wholeWidth, 70, $suffix, $suffixSize, true);

            $refTitle = $amazon ? 'PURCHASE ORDER (' . count($refs) . ')' : 'CUSTOMER REFERENCE (CRN) (' . count($refs) . ')';
            label_pdf_text($pdf, 82, 45, $refTitle, 8, true);
            $limit = count($refs);
            $colCount = $limit > 5 ? 2 : 1;
            foreach ($refs as $i => $r) {
                $r = to_arr($r);
                $col = $colCount === 2 ? ($i < 5 ? 0 : 1) : 0;
                $row = $colCount === 2 ? $i % 5 : $i;
                $x = 82 + $col * 32;
                $y = 52 + $row * 4.2;
                $txt = $amazon ? to_str($r['po'] ?? '') : to_str(($r['crn_display'] ?? '') !== '' ? $r['crn_display'] : (($r['ref_value'] ?? '') !== '' ? $r['ref_value'] : ($r['crn'] ?? '')));
                label_pdf_text($pdf, $x, $y, $txt, 11, true, 'L', 31);
            }

            $pcode = to_str($palletCodes[$p - 1] ?? (to_str($s['sh']) . '-P' . str_pad(to_str($p), $n > 99 ? 3 : 2, '0', STR_PAD_LEFT)));
            $payload = $pcode . '.' . pallet_token($pcode);
            $qrBase = tempnam(sys_get_temp_dir(), 'cmrqr_');
            if ($qrBase === false) {
                throw new RuntimeException(t('err_qr_temp'));
            }
            @unlink($qrBase);
            $qrFile = $qrBase . '.png';
            $tempFiles[] = $qrFile;
            QRcode::png($payload, $qrFile, QR_ECLEVEL_M, 8, 4);
            $pdf->Image($qrFile, 54, 43, 22, 22, 'PNG');
            label_pdf_text($pdf, 52, 67, $payload, 5.5, true, 'C', 26);

            $pdf->Line(4, 76, 148, 76);
            // Titles are deliberately small and sit directly above their corresponding values.
            label_pdf_text($pdf, 5, 80, 'CARRIER', 8, true, 'L', 33);
            label_pdf_text($pdf, 43, 80, 'TOTAL QUANTITY', 8, true, 'L', 37);
            label_pdf_text($pdf, 82, 80, 'WEIGHT / PALLET (AVG)', 8, true, 'L', 37);
            label_pdf_text($pdf, 126, 80, 'DATE', 8, true, 'L', 21);
            $carrierText = trim(to_str($s['planned_carrier'] ?? ''));
            if ($carrierText !== '') {
                label_pdf_text($pdf, 5, 88, $carrierText, 15, true, 'L', 34);
            }
            label_pdf_text($pdf, 43, 88, strtoupper(qty_label(to_int($s['ctn'] ?? 0), 'en')), 15, true, 'L', 36);
            $avg = to_float($s['gross_kg'] ?? 0) / $n;
            label_pdf_text($pdf, 82, 88, '~ ' . number_format($avg, 0, '.', '') . ' kg', 15, true, 'L', 39);
            label_pdf_text($pdf, 126, 88, date_text('d-m-Y', to_str($s['cmr_date'] ?? 'now')), 12, true, 'L', 22);
            $pdf->Line(4, 93, 148, 93);
            $footer = $amazon ? 'AMAZON ORDER · apply the Amazon pallet label as well' : (to_str($s['goods'] ?? '') . ' · Keep dry!');
            label_pdf_text($pdf, 5, 100, $footer, 10, true, 'C', 142);
        }
        $pdf->Output('I', ($isSample ? 'Label-test' : 'Labels-' . to_str($s['sh'])) . '.pdf');
    } finally {
        foreach ($tempFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }
    exit;
}
function labels_pdf(string $sh): never
{
    $s = get_shipment($sh);
    if (!$s) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('err_shipment_not_found'));
    }
    if (strtotime(to_str($s['printed_at']) . ' UTC') < time() - (int)setting('reprint_search_days', '90') * 86400) {
        throw new RuntimeException(t('err_reprint_window'));
    }
    $q = db()->prepare("SELECT code FROM pallets WHERE sh=? AND status='active' ORDER BY pallet_no");
    $q->execute([$sh]);
    $codes = $q->fetchAll(PDO::FETCH_COLUMN);
    if (count($codes) !== to_int($s['pallets'])) {
        throw new RuntimeException(t('err_pallet_mismatch', ['expected' => to_int($s['pallets']),'found' => count($codes)]));
    }
    render_labels_pdf($s, $codes);
}
function label_test_pdf(): never
{
    domain_require('admin.page_setup');
    $sample = [
        'sh' => 'NL2611M0001', 'pallets' => 12, 'refs' => [
            ['crn' => 'ORD-10010', 'crn_display' => 'ORD-10010', 'ref_value' => 'ORD-10010', 'po' => 'PO-TEST-001', 'type' => 'crn'],
            ['crn' => 'ORD-10011', 'crn_display' => 'ORD-10011', 'ref_value' => 'ORD-10011', 'po' => 'PO-TEST-002', 'type' => 'crn'],
            ['crn' => 'ORD-10012', 'crn_display' => 'ORD-10012', 'ref_value' => 'ORD-10012', 'po' => 'PO-TEST-003', 'type' => 'crn'],
            ['crn' => 'ORD-10013', 'crn_display' => 'ORD-10013', 'ref_value' => 'ORD-10013', 'po' => 'PO-TEST-004', 'type' => 'crn'],
            ['crn' => 'ORD-10014', 'crn_display' => 'ORD-10014', 'ref_value' => 'ORD-10014', 'po' => 'PO-TEST-005', 'type' => 'crn'],
            ['crn' => 'ORD-10015', 'crn_display' => 'ORD-10015', 'ref_value' => 'ORD-10015', 'po' => 'PO-TEST-006', 'type' => 'crn'],
            ['crn' => 'ORD-10016', 'crn_display' => 'ORD-10016', 'ref_value' => 'ORD-10016', 'po' => 'PO-TEST-007', 'type' => 'crn'],
            ['crn' => 'ORD-10017', 'crn_display' => 'ORD-10017', 'ref_value' => 'ORD-10017', 'po' => 'PO-TEST-008', 'type' => 'crn'],
            ['crn' => 'ORD-10018', 'crn_display' => 'ORD-10018', 'ref_value' => 'EXT-REFERENCE-009', 'po' => 'PO-TEST-009', 'type' => 'crn'],
            ['crn' => 'OTHER-a83f91', 'crn_display' => 'SUPPLIER-REF-OTHER-010', 'ref_value' => 'SUPPLIER-REF-OTHER-010', 'po' => 'PO-TEST-010', 'type' => 'other'],
        ],
        'is_amazon' => false,
        'company' => 'Example Distribution Europe B.V.',
        'postcode_city' => '1234 AB Example City', 'country' => 'The Netherlands', 'country_iso' => 'NL',
        'planned_carrier' => (to_str($_GET['carrier'] ?? 'DSV') === 'none' ? '' : to_str($_GET['carrier'] ?? 'DSV')), 'ctn' => 360, 'gross_kg' => 2064.00,
        'cmr_date' => date('Y-m-d'), 'goods' => shipment_default_goods()
    ];
    // The test PDF intentionally contains two pages, representing pallets 1 and 12 of a 12-pallet shipment.
    render_labels_pdf($sample, ['NL2611M0001-P01', 'NL2611M0001-P12'], true);
}
/**
 * one source for the CMR print transform (same defaults everywhere; scale Y historically 1.02).
 * x' = x*sx + ox ; y' = 5 + (y-5)*sy + oy  (all mm from the paper's top-left corner)
 */
/**
 * carrier address lines for CMR box 16 (empty when the carrier is not registered or has no address).
 * @return array<mixed>
 */
function cmr_carrier_address_fields(string $carrierName): array
{
    $out = ['carrier_str' => '','carrier_city' => '','carrier_cty' => ''];
    if ($carrierName === '' || !function_exists('db_column_exists') || !db_column_exists('carriers', 'street')) {
        return $out;
    }
    $q = db()->prepare('SELECT street,postcode_city,country FROM carriers WHERE name=? LIMIT 1');
    $q->execute([$carrierName]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return $out;
    }
    return ['carrier_str' => trim(to_str($r['street'])),'carrier_city' => trim(to_str($r['postcode_city'])),'carrier_cty' => function_exists('country_print_name') ? country_print_name(to_str($r['country'])) : trim(to_str($r['country']))];
}
/** left shift (mm) of the SH number when it is printed in full, over the place of a pre-printed prefix */
const CMR_SH_FULL_SHIFT_MM = -10.5;
/**
 * the SH number as printed on the CMR, and the x shift in mm. When the form has the SH prefix pre-printed (Page setup,
 * "SH prefix pre-printed on the form"; installations from before 2.7.2 keep "NL") and the number starts with exactly that
 * prefix, only the rest is printed beside it. Otherwise the full number is printed, starting where the prefix would be.
 * @return array{0:string,1:float}
 */
function cmr_sh_print(string $sh): array
{
    $prefix = strtoupper(trim(setting('cmr_sh_preprinted_prefix', 'NL')));
    if ($prefix !== '' && str_starts_with($sh, $prefix) && strlen($sh) > strlen($prefix)) {
        return [substr($sh, strlen($prefix)), 0.0];
    }
    return [$sh, CMR_SH_FULL_SHIFT_MM];
}
/** @return array<mixed> */
/**
 * SEC-03: the CMR print settings posted on Page setup, validated: copies 1-4, offsets -50..50 mm, scale 0.5..2,
 * place of issue (box 21) at most 80 characters. A decimal comma is accepted. Throws with a translated message.
 * @param array<mixed> $post
 * @return array<string,string> setting key => value to save
 */
function page_setup_cmr_values(array $post): array
{
    $out = [];
    $copies = trim(to_str($post['cmr_copies'] ?? ''));
    if (!ctype_digit($copies) || (int)$copies < 1 || (int)$copies > 4) {
        throw new RuntimeException(t('err_page_setup_invalid'));
    }
    $out['cmr_copies'] = (string)(int)$copies;
    // 2.9.0: print the seal number (entered at loading) in box 18 of a CMR printed after loading
    if (array_key_exists('cmr_print_seal', $post)) {
        $out['cmr_print_seal'] = to_str($post['cmr_print_seal']) === '1' ? '1' : '0';
    }
    // 2.9.0: pre-printed forms (text only) or the whole form on plain A4 paper
    if (array_key_exists('cmr_print_mode', $post)) {
        $mode = to_str($post['cmr_print_mode']);
        if (!in_array($mode, ['preprinted', 'plain'], true)) {
            throw new RuntimeException(t('err_page_setup_invalid'));
        }
        $out['cmr_print_mode'] = $mode;
    }
    foreach (['cmr_offset_x_mm' => [-50.0,50.0],'cmr_offset_y_mm' => [-50.0,50.0],'cmr_scale_x' => [0.5,2.0],'cmr_scale_y' => [0.5,2.0]] as $k => [$min,$max]) {
        $v = str_replace(',', '.', trim(to_str($post[$k] ?? '')));
        if ($v === '' || !is_numeric($v) || (float)$v < $min || (float)$v > $max) {
            throw new RuntimeException(t('err_page_setup_invalid'));
        }
        $out[$k] = $v;
    }
    // 2.7.2: the SH prefix pre-printed on the CMR form (0-4 capital letters; empty = the full number is printed)
    if (array_key_exists('cmr_sh_preprinted_prefix', $post)) {
        $pre = strtoupper(trim(to_str($post['cmr_sh_preprinted_prefix'])));
        if (!preg_match('/^[A-Z]{0,4}$/', $pre)) {
            throw new RuntimeException(t('err_page_setup_invalid'));
        }
        $out['cmr_sh_preprinted_prefix'] = $pre;
    }
    // CQ-05: the goods text used when the New CMR form leaves it empty (empty here = the built-in default)
    if (array_key_exists('cmr_default_goods', $post)) {
        $goods = trim(to_str($post['cmr_default_goods']));
        if (mb_strlen($goods) > 200) {
            throw new RuntimeException(t('err_page_setup_invalid'));
        }$out['cmr_default_goods'] = $goods;
    }
    $city = trim(to_str(($post['place_city'] ?? '')));
    if (mb_strlen($city) > 80) {
        throw new RuntimeException(t('err_page_setup_invalid'));
    }
    $out['place_city'] = $city;
    return $out;
}
/** @return array{sx:float,sy:float,ox:float,oy:float} */
function cmr_print_transform(): array
{
    return ['sx' => (float)setting('cmr_scale_x', '1.00'),'sy' => (float)setting('cmr_scale_y', '1.02'),'ox' => (float)setting('cmr_offset_x_mm', '0'),'oy' => (float)setting('cmr_offset_y_mm', '0')];
}
/**
 * @param array{sx:float,sy:float,ox:float,oy:float} $c
 * @return array{0:float,1:float}
 */
function cmr_apply_transform(array $c, float $x, float $y): array
{
    return [$x * $c['sx'] + $c['ox'],5 + ($y - 5) * $c['sy'] + $c['oy']];
}
/**
 * Calibration marks A (top-left) and B (bottom-right), nominal positions in mm.
 * @return array{A:array{0:float,1:float},B:array{0:float,1:float}}
 */
function cmr_calibration_marks(): array
{
    return ['A' => [20.0,30.0],'B' => [180.0,270.0]];
}
/**
 * Two-point calibration. The calibration sheet is printed WITH the current transform. The user measures where marks
 * A and B landed (mm from the left and top paper edges). The printer is modelled per axis as q -> q*k + d; the new
 * transform cancels it so that the marks (and every CMR field) land on their nominal positions.
 * @param array{sx:float,sy:float,ox:float,oy:float} $cur
 * @return array{sx:float,sy:float,ox:float,oy:float}
 */
function cmr_calibration_solve(array $cur, float $ax, float $ay, float $bx, float $by): array
{
    $m = cmr_calibration_marks();
    [$nax,$nay] = $m['A'];
    [$nbx,$nby] = $m['B'];
    [$tax,$tay] = cmr_apply_transform($cur, $nax, $nay);
    [$tbx,$tby] = cmr_apply_transform($cur, $nbx, $nby);
    if (abs($tbx - $tax) < 1 || abs($tby - $tay) < 1) {
        throw new RuntimeException(t('calibration_invalid_current'));
    }
    if ($ax < 0 || $bx < 0 || $ax > 210 || $bx > 210 || $ay < 0 || $by < 0 || $ay > 297 || $by > 297) {
        throw new RuntimeException(t('calibration_enter_all'));
    }
    $kx = ($bx - $ax) / ($tbx - $tax);
    $ky = ($by - $ay) / ($tby - $tay);
    if ($kx < 0.9 || $kx > 1.1 || $ky < 0.9 || $ky > 1.1) {
        throw new RuntimeException(t('calibration_out_of_range'));
    }
    $dx = $ax - $kx * $tax;
    $dy = $ay - $ky * $tay;
    $new = ['sx' => 1 / $kx,'sy' => 1 / $ky,'ox' => -$dx / $kx,'oy' => -$dy / $ky - 5 + 5 / $ky];
    if (abs($new['ox']) > 20 || abs($new['oy']) > 20) {
        throw new RuntimeException(t('calibration_out_of_range'));
    }
    return ['sx' => round($new['sx'], 4),'sy' => round($new['sy'], 4),'ox' => round($new['ox'], 2),'oy' => round($new['oy'], 2)];
}
function calibration_pdf(): never
{
    $pdf = new MiniPDF(210, 297);
    $cal = cmr_print_transform();
    $pdf->text(10, 10, 'CMR PRINT CALIBRATION · A4 · ACTUAL SIZE (100%)', 12, true);
    $pdf->text(10, 16, 'Print at 100% / Actual size. Never "Fit to page". Plain A4 or a blank CMR form.', 8);
    $pdf->text(10, 21, sprintf('Current settings: scale X %.4f · scale Y %.4f · offset X %.2f mm · offset Y %.2f mm', $cal['sx'], $cal['sy'], $cal['ox'], $cal['oy']), 8);
    foreach (cmr_calibration_marks() as $name => [$nx,$ny]) {
        [$x,$y] = cmr_apply_transform($cal, $nx, $ny);
        $pdf->line($x - 6, $y, $x + 6, $y, 0.25);
        $pdf->line($x, $y - 6, $x, $y + 6, 0.25);
        $pdf->rect($x - 1.5, $y - 1.5, 3, 3, 0.25);
        $left = $nx > 105; // B sits near the right edge: write its label on the left side of the cross
        $pdf->text($left ? $x - 7 : $x + 3, $y - 3, $name, 11, true);
        $pdf->text($left ? $x - 62 : $x + 3, $y + (($left) ? -8 : 6), sprintf('should be %.0f mm from left, %.0f mm from top', $nx, $ny), 7);
    }
    $pdf->text(10, 140, 'Measure with a ruler, to the centre of each cross:', 9, true);
    $pdf->text(10, 146, 'A: distance from the LEFT paper edge, then from the TOP paper edge.', 9);
    $pdf->text(10, 152, 'B: the same. Enter the four numbers in Page setup > Two-point calibration.', 9);
    // control rulers (also transformed) to check the result after saving
    [$rx1,$ry] = cmr_apply_transform($cal, 30, 200);
    [$rx2] = cmr_apply_transform($cal, 130, 200);
    $pdf->line($rx1, $ry, $rx2, $ry, 0.4);
    $pdf->line($rx1, $ry - 3, $rx1, $ry + 3, 0.4);
    $pdf->line($rx2, $ry - 3, $rx2, $ry + 3, 0.4);
    $pdf->text(($rx1 + $rx2) / 2, $ry - 2, 'should measure 100 mm', 8, true, 'center');
    $pdf->output('CMR-calibration.pdf');
}
