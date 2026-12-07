<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = 0;
$pass = 0;
function check5(string $name, bool $ok): void
{
    global $fail,$pass;
    if ($ok) {
        echo "PASS $name\n";
        $pass++;
    } else {
        echo "FAIL $name\n";
        $fail++;
    }
}
$read5 = static fn ($p) => file_get_contents($root.'/'.$p);
$css = $read5('public/assets/app.css');
$loading = $read5('app/views/loading.php');
$js = $read5('public/assets/app.js');
$ship = $read5('app/views/shipments.php');
$hist = $read5('app/views/history.php');
$new = $read5('app/views/new.php');
$detail = $read5('app/views/detail.php');
$docs = $read5('app/core/documents.php');
$settings = $read5('app/views/settings.php');
$install = '';
$customers = $read5('app/views/customers.php');
$index = $read5('public/index.php');
$dashboard = $read5('app/views/dashboard.php');
check5('[hidden] is globally hidden and first CSS rule', str_starts_with($css, '[hidden]{display:none!important}'));
// 2026-11-24 (issue #3): same count update as alpha4_static_test.php -- the batch-confirm dialog is a second,
// separate <dialog>, not a repurposing of the single-shipment one.
check5('loading dialogs: the single-shipment one and the new batch-confirm one, each exactly once', src_count($loading, '<dialog') === 2 && src_count($loading, 'id="loading-dialog"') === 1 && src_count($loading, 'id="loading-batch-dialog"') === 1);
check5('loading fields are in one full-width column', src_has($css, '.loading-fields{display:grid;grid-template-columns:minmax(0,1fr)'));
check5('loading dialog title includes SH and customer', src_has($read5('app/core/render.php'), 'data-loading-title') && src_has($js, 'dataset.loadingTitle'));
check5('loading Review and Confirm have correct visibility and styles', src_has($loading, 'id="loading-review-button"') && src_has($loading, 'class="primary" id="loading-review-button"') && src_has($loading, 'id="loading-confirm-button" hidden'));
check5('loading auto refresh uses formatted qty text', src_has($js, 'x.qty_text') && !str_contains($js, 'x.ctn')); // the JSON field itself: tests/front_controller_behaviour_test.php
// 2026-11-24 (issue #3): refresh is now paused while EITHER the single-shipment dialog or the new batch-confirm
// dialog is open -- the same guard, extended with an OR rather than replaced.
check5('refresh is paused while a dialog (single-shipment or batch-confirm) is open', src_has($js, 'if(dialog?.open)return') && src_has($js, "document.getElementById('loading-dialog')?.open||document.getElementById('loading-batch-dialog')?.open)return"));
check5('cancel summary uses customer placeholder', src_has($ship, "t('confirm_cancel_details',['sh'=>'{sh}','customer'=>'{customer}'"));
check5('reprint has its own confirmation key', src_has($ship, "t('confirm_reprint_details'"));
check5('history partial uses timeline rather than default technical table', src_has($hist, 'history-timeline') && src_has($hist, 'history-event'));
check5('technical details are collapsed behind disclosure', src_has($hist, '<details class="history-technical"'));
check5('timeline does not expose UUID/IP/source in default view', !str_contains(explode('<details class="history-technical"', $hist)[0], "<th><?=h(t('event_id'))?></th>") && !str_contains(explode('<details class="history-technical"', $hist)[0], "<?=h(t('ip'))?>"));
check5('quantity helper replaces old ctn_label', src_has($read5('app/core/helpers.php'), 'function qty_label(int $n, ?string $lang = null)') && !str_contains($read5('app/core/helpers.php'), 'ctn_label'));
$legacyDisplay = false;
foreach (['app','public','lang'] as $folder) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder));
    foreach ($it as $f) {
        if ($f->isFile() && src_has((string)file_get_contents($f->getPathname()), 'CTN')) {
            $legacyDisplay = true;
            break 2;
        }
    }
}
check5('no uppercase CTN display text remains in app/public/lang', !$legacyDisplay);
check5('new shipment label uses Quantity', src_has($new, "t('qty')") && src_has($new, 'TOTAL QUANTITY'));
check5('shipment list uses compact Pal. · Qty label', src_has($ship, "t('pallets_qty_short')"));
check5('Dashboard recent shipments display localized quantity', src_has($dashboard, 'qty_label((int)$r[\'ctn\'])'));
check5('shipment CSV export includes localized Quantity column and values', src_has($ship, "t('qty')") && src_has($ship, 'qty_label((int)$r[\'ctn\'])') && src_has($ship, "'export'=>1"));
check5('label PDF uses English quantity header and plural', src_has($docs, "'TOTAL QUANTITY'") && src_has($docs, "strtoupper(qty_label"));
check5('CMR PDF uses English carton wording', src_has($docs, '\'g_u2\'=>((int)($s[\'ctn\'] ?? 0)===1?\'Carton\':\'Cartons\')'));
check5('settings no longer expose qty_unit and installer endpoint is removed', !str_contains($settings, 'qty_unit') && !is_file($root.'/public/install/index.php'));
check5('customer form has six fields in required order', preg_match('/company_label.*street_label.*postcode_city_label.*country_label.*iso_code.*status/s', $customers) === 1);
check5('customer CSV includes optional VAT field and status', src_has($customers, "['ID','Company Name','Street','Postcode - City','Country','ISO','VAT','Status','Verified At','Verified Source']"));
check5('customer status is editable and persisted', src_has($customers, 'name="active"') && src_has($customers, "'active'=>array_key_exists('status',\$x)"));
check5('customer fields normalize duplicate spaces', src_has($customers, 'clean_spaces('));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (country-iso needs customers.view)
foreach (['en','pt','nl'] as $lang) {
    $L = require $root.'/lang/'.$lang.'.php';
    check5("$lang quantity singular/plural", isset($L['qty_one'],$L['qty_other'],$L['qty'],$L['th_qty']));
    check5("$lang reprint summary translation",isset($L['confirm_reprint_details']));
    check5("$lang loading title and confirm translation",isset($L['load_dialog_title'],$L['confirm_loading']));
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
