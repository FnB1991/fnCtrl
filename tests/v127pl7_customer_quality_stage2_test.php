<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$read = static fn ($p) => (string)src_file($root.'/'.$p);
$quality = $read('app/core/customer_quality.php');
$review = $read('app/views/customers-review.php');
$customers = $read('app/views/customers.php');
$index = $read('public/index.php');
$history = $read('app/views/history.php');
$css = $read('public/assets/app.css');
$cli = $read('bin/fncontrol-verify-customers.php');
$js = $read('public/assets/customer-review.js');
$checks = [
 ['bulk OSM helper and reverification window',src_has($quality, 'function customer_bulk_verify_batch') && src_has($quality, 'verified_at IS NULL OR verified_at < DATE_SUB')],
 ['bulk OSM queues suggestions without auto-applying them',src_has($quality, 'customer_review_enqueue(to_int($row') && src_has($quality, 'address_suggestion')],
 ['CLI is explicit and locked',src_has($cli, "PHP_SAPI!=='cli'") && src_has($cli, 'bulk.lock')],
 ['review queue page and batch endpoint exist',is_file(dirname(__DIR__).'/app/views/customers-review.php') && src_has((string)src_file(dirname(__DIR__).'/app/core/endpoints.php'), "'customers-verify-batch' =>")], // routing itself: tests/front_controller_behaviour_test.php
 ['review queue supports individual and batch decisions',src_has($review, 'bulk_resolve') && src_has($review, 'decision') && src_has($quality, 'function customer_review_apply_item')],
 ['duplicate suspects must be merged, not overwritten',src_has($quality, "t('err_review_use_merge')")],
 ['merge relinks shipment customer_id only',src_has($quality, 'UPDATE shipments SET customer_id=? WHERE customer_id=?') && src_has($quality, 'Historical shipment snapshots are intentionally untouched')],
 ['safe undo checks automatic source and current after state',src_has($quality, "source']??'')!=='auto") && src_has($quality, "t('err_undo_customer_changed')")],
 ['CSV export includes ID and verification fields',src_has($customers, "'ID','Company Name'") && src_has($customers, "'Verified At','Verified Source'")],
 ['CSV import requires ID and preview/commit',src_has($customers, 'in_array') && src_has($customers, 'import_preview') && src_has($customers, 'import_commit')],
 ['history exposes undo for automatic customer events',src_has($history, "'Customer address normalized'") && src_has($history, 'undo_auto')],
 ['review table desktop widths total 100% (2.6.0: id column fits its heading)',src_has($css, '.customer-review-table colgroup col:nth-child(1){width:4%}') && src_has($css, '.customer-review-table colgroup col:nth-child(2){width:10%}') && src_has($css, '.customer-review-table colgroup col:nth-child(7){width:26%}')],
 ['new review/import/merge/history tables have desktop fixed layouts',src_has($css, '.customer-review-table{table-layout:fixed;width:100%}') && src_has($css, '.customer-import-table{table-layout:fixed;width:100%}') && src_has($css, '.customer-merge-table{table-layout:fixed;width:100%}') && src_has($css, '.history-table{table-layout:fixed;width:100%}')],
 ['new action columns are right aligned while data remains left',src_has($css, '.customer-review-table th.actions-heading,.customer-review-table td:last-child{text-align:right}') && src_has($css, '.history-table th.actions-heading,.history-table td.history-row-actions{text-align:right}')],
 ['bulk verification uses external JS without inline handlers',src_has($review, 'customer-review.js') && src_has($js, 'addEventListener') && !preg_match('/\son[a-z]+\s*=/i', $review)],
 ['CSRF uses _csrf',src_has($js, '_csrf:button.dataset.csrf')],
];
$failed = 0;
foreach ($checks as [$name,$ok]) {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if (!$ok) {
        $failed++;
    }
}
exit($failed ? 1 : 0);
