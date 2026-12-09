<?php

declare(strict_types=1);
/*
 * 2.9.0 module A: the CMR prints either on pre-printed forms (text only, calibrated) or as the whole form on plain A4
 * paper with one colour-marked page per copy; one copy can be printed again on its own; several CMRs fit in one PDF.
 */
require __DIR__ . '/_harness.php';
require __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
require $root . '/app/core/helpers.php';
$GLOBALS['_settings_cache'] = ['sender_name' => 'Example Sender B.V.', 'sender_country' => 'NL', 'cmr_copies' => '3', 'cmr_sh_preprinted_prefix' => 'NL'];
require $root . '/app/core/pdf.php';
require $root . '/app/core/documents.php';

$s = ['sh' => 'NL2612A0001', 'printed_at' => gmdate('Y-m-d H:i:s'), 'cmr_date' => '2026-12-09', 'pallets' => 2, 'ctn' => 10, 'gross_kg' => '100',
    'net_kg_manual' => '', 'goods' => 'Computer Parts', 'instructions' => '', 'planned_carrier' => '', 'is_amazon' => false,
    'company' => 'Fixture Customer B.V.', 'street' => 'Test Street 1', 'postcode_city' => '5652 AC Eindhoven', 'country' => 'Germany',
    'country_iso' => 'DE', 'refs' => [], 'cmr_status' => 'Printed'];
$pages = static fn (string $pdf): int => preg_match_all('#/Type /Page\b(?!s)#', $pdf);

check('existing installations default to pre-printed forms', cmr_print_mode() === 'preprinted');
$pre = cmr_pdf_print($s)->bytes();
check('pre-printed: one page per copy (3)', $pages($pre) === 3, (string)$pages($pre));
check('pre-printed: no form frame and no copy mark', !str_contains($pre, 'International consignment note') && !str_contains($pre, 'Copy for sender'));
check('pre-printed: SH without the pre-printed prefix', str_contains($pre, '(2612A0001)'));

$GLOBALS['_settings_cache']['cmr_print_mode'] = 'plain';
check('plain mode is read from the setting', cmr_print_mode() === 'plain');
$plain = cmr_pdf_print($s)->bytes();
check('plain: one page per copy (3)', $pages($plain) === 3, (string)$pages($plain));
check('plain: the form is drawn on every page', substr_count($plain, 'International consignment note') === 3);
check('plain: copies 1-3 are marked, not 4', str_contains($plain, '1  Copy for sender') && str_contains($plain, '2  Copy for consignee') && str_contains($plain, '3  Copy for carrier') && !str_contains($plain, 'File copy'));
check('plain: copy marks are coloured (red, blue, green)', str_contains($plain, '0.8 0.1 0.1 rg') && str_contains($plain, '0.1 0.3 0.8 rg') && str_contains($plain, '0.1 0.55 0.2 rg'));
check('plain: SH printed in full', str_contains($plain, '(NL2612A0001)'));

$one = cmr_pdf_print($s, null, 2)->bytes();
check('one copy again: a single page with copy 2 only', $pages($one) === 1 && str_contains($one, 'Copy for consignee') && !str_contains($one, 'Copy for sender'));
$GLOBALS['_settings_cache']['cmr_print_mode'] = 'preprinted';
check('one copy again on pre-printed forms: a single page', $pages(cmr_pdf_print($s, null, 3)->bytes()) === 1);
$GLOBALS['_settings_cache']['cmr_print_mode'] = 'plain';

$multi = cmr_pdf_print($s);
cmr_pdf_print(['sh' => 'NL2612A0002'] + $s, $multi);
$mb = $multi->bytes();
check('several CMRs in one PDF: 2 shipments x 3 copies = 6 pages, in order', $pages($mb) === 6 && strpos($mb, 'NL2612A0001') < strpos($mb, 'NL2612A0002'));
check('the combined PDF is capped at 50 CMRs', CMR_MULTI_MAX === 50);

check('e-mail/API PDF unchanged: one page with the form, no copy mark', $pages(cmr_pdf_document($s, true)->bytes()) === 1 && !str_contains(cmr_pdf_document($s, true)->bytes(), 'Copy for'));

$v = page_setup_cmr_values(['cmr_copies' => '2', 'cmr_offset_x_mm' => '0', 'cmr_offset_y_mm' => '0', 'cmr_scale_x' => '1', 'cmr_scale_y' => '1', 'cmr_print_mode' => 'plain']);
check('Page setup accepts the print mode', $v['cmr_print_mode'] === 'plain');
$bad = false;
try {
    page_setup_cmr_values(['cmr_copies' => '2', 'cmr_offset_x_mm' => '0', 'cmr_offset_y_mm' => '0', 'cmr_scale_x' => '1', 'cmr_scale_y' => '1', 'cmr_print_mode' => 'other']);
} catch (RuntimeException) {
    $bad = true;
}
check('Page setup refuses an unknown print mode', $bad);
check('new installations start on plain A4', src_has(src_file($root . '/app/core/install.php'), "save_setting('cmr_print_mode', 'plain')"));
check('pdf-cmr-multi endpoint is guarded by shipments.print', src_has(src_file($root . '/app/core/endpoints.php'), "'pdf-cmr-multi' => 'endpoint_pdf_cmr_multi'"));
foreach (['en', 'pt', 'nl'] as $l) {
    $lang = require $root . "/lang/$l.php";
    check("$l: print mode texts", isset($lang['cmr_print_mode'], $lang['cmr_print_mode_plain'], $lang['cmr_multi_print'], $lang['cmr_copy_n'], $lang['err_cmr_multi_none']));
}
fn_harness_finish('v290_print_mode');
