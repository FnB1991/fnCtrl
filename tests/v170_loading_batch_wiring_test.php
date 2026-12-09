<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2026-11-24 (issue #3): structural checks that the batch-confirm feature is actually wired end to end -- the route,
// the view markup, the JS, and the three language files -- complementing v170_loading_batch_test.php's behavioural
// coverage of mark_loaded_batch() itself.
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

$idx = src_file("$root/public/index.php");
$view = src_file("$root/app/views/loading.php");
$js = src_file("$root/public/assets/app.js");
$shipments = src_file("$root/app/core/shipments.php");
$render = src_file("$root/app/core/render.php");

// TST-01: checked by request in tests/front_controller_behaviour_test.php (loading-save-batch POST/permission/CSRF)
// TST-01: checked by request in tests/front_controller_behaviour_test.php (loading-save-batch answered)
// TST-01: checked by request in tests/front_controller_behaviour_test.php (BatchLoadException reported as 422)

check('shipments.php: mark_loaded() accepts an optional shared event id', src_has($shipments, 'function mark_loaded(string $sh,array $d,?string $eventId=null,?callable $inTransaction=null): void'));
check('shipments.php: mark_loaded_batch() refuses an incomplete member before touching anything', src_has($shipments, 'if($incomplete) throw new RuntimeException(t(\'err_batch_incomplete\'') && src_has($shipments, 'if($notPending) throw new RuntimeException(t(\'err_batch_not_pending\''));
check('shipments.php: every shipment in a batch shares one loading_event_id', src_has($shipments, '$eventId=uuidv4();$loaded=[];') && src_has($shipments, 'mark_loaded($sh,$d,$eventId,$inTransaction);'));

check('view: batch-select column only rendered for users who can confirm loading', src_count($view, "can('loading.confirm')") >= 3);
// 2026-11-24 (issue #3, "Camada 2"): the checkbox is no longer disabled when a shipment isn't fully scanned -- it now
// also drives the new "Escanear selecionadas" button, which doesn't need the shipment scanned yet. Scannability is
// still computed and carried as data-batch-scannable, which gates only the CONFIRM button (see v170_scan_group_wiring_test.php).
check('view: a row\'s checkbox is always selectable; scannability is carried as data-batch-scannable, not a disabled attribute', src_has($view, '$palletTotal=to_int($r[\'pallet_total\']);$scannable=$palletTotal===0||to_int($r[\'pallet_scanned\'])>=$palletTotal;') && !preg_match('/loading-batch-check[^>]*\bdisabled\b/', $view));
check('view: the batch dialog posts every selected SH and reuses the real confirm fields', src_has($view, 'id="loading-batch-sh-list"') && src_has($view, 'name="carrier_choice"') && src_has($view, 'name="loaded_at_local"'));

// 2.2.0: the Outbound query moved to loading_pending_rows() (app/core/planned_transport.php), shared by the page and loading-data
$shipCore = (string)src_file("$root/app/core/planned_transport.php");
check('loading_pending_rows() counts total and scanned pallets for the batch checkbox', src_has($shipCore, "pallet_total,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active' AND p.scanned_at IS NOT NULL) pallet_scanned")); // JSON integers: tests/front_controller_behaviour_test.php

check('JS: refreshLoadingTable() rebuilds the batch checkbox column on every poll, not just on first load', src_has($js, 'loadingBatchScannable(x)') && src_has($js, "cb.className='loading-batch-check'"));
// 2026-11-24 (issue #3, "Camada 2"): a refresh now restores a checked row regardless of scannability -- the checkbox
// also drives the scan-together button, which a not-yet-scanned shipment can still use. The CONFIRM button is what
// stays gated by scannability (see app.js's updateLoadingBatchBar(), covered in v170_scan_group_wiring_test.php).
check('JS: a checked row survives a refresh (selection now also drives the scan-together button, not just confirm)', src_has($js, 'if(prevChecked.has(x.sh))cb.checked=true;'));
check('JS: live polling pauses while the batch dialog is open, same as the single-shipment one', src_count($js, "document.getElementById('loading-batch-dialog')?.open") >= 2);
check('JS: the batch dialog posts to loading-save-batch and reloads only once it is marked ok', src_has($js, "fetch('index.php?p=loading-save-batch'"));

foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['loading_batch_select','loading_batch_scanned_of','loading_batch_no_pallets','loading_batch_bar_count','loading_batch_confirm_button','loading_batch_dialog_title','shipments_marked_loaded','err_batch_empty','err_batch_not_pending','err_batch_incomplete','err_batch_partial'], fn ($k) => empty($L[$k]));
    check("$l has the batch-confirm texts", !$miss);
}
check('render.php exposes the batch strings as body data-* for the JS (same pattern as the existing loading-* ones)', src_has($render, 'data-loading-batch-select=') && src_has($render, 'data-loading-batch-scanned-of=') && src_has($render, 'data-loading-batch-bar-count=') && src_has($render, 'data-loading-batch-dialog-title='));

exit($fail === 0 ? 0 : 1);
