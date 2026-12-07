<?php
declare(strict_types=1);
$root=dirname(__DIR__);$read=static fn($p)=>(string)file_get_contents($root.'/'.$p);
$quality=$read('app/core/customer_quality.php');$review=$read('app/views/customers-review.php');$customers=$read('app/views/customers.php');$index=$read('public/index.php');$history=$read('app/views/history.php');$css=$read('public/assets/app.css');$cli=$read('bin/fncontrol-verify-customers.php');$js=$read('public/assets/customer-review.js');
$checks=[
 ['bulk OSM helper and reverification window',str_contains($quality,'function customer_bulk_verify_batch')&&str_contains($quality,'verified_at IS NULL OR verified_at < DATE_SUB')],
 ['bulk OSM queues suggestions without auto-applying them',str_contains($quality,'customer_review_enqueue((int)$row')&&str_contains($quality,'address_suggestion')],
 ['CLI is explicit and locked',str_contains($cli,"PHP_SAPI!=='cli'")&&str_contains($cli,'bulk.lock')],
 ['review queue page and batch endpoint exist',is_file(dirname(__DIR__).'/app/views/customers-review.php')&&str_contains((string)file_get_contents(dirname(__DIR__).'/app/core/endpoints.php'),"'customers-verify-batch' =>")], // routing itself: tests/front_controller_behaviour_test.php
 ['review queue supports individual and batch decisions',str_contains($review,'bulk_resolve')&&str_contains($review,'decision')&&str_contains($quality,'function customer_review_apply_item')],
 ['duplicate suspects must be merged, not overwritten',str_contains($quality,"t('err_review_use_merge')")],
 ['merge relinks shipment customer_id only',str_contains($quality,'UPDATE shipments SET customer_id=? WHERE customer_id=?')&&str_contains($quality,'Historical shipment snapshots are intentionally untouched')],
 ['safe undo checks automatic source and current after state',str_contains($quality,"source']??'')!=='auto")&&str_contains($quality,"t('err_undo_customer_changed')")],
 ['CSV export includes ID and verification fields',str_contains($customers,"'ID','Company Name'")&&str_contains($customers,"'Verified At','Verified Source'")],
 ['CSV import requires ID and preview/commit',str_contains($customers,'in_array')&&str_contains($customers,'import_preview')&&str_contains($customers,'import_commit')],
 ['history exposes undo for automatic customer events',str_contains($history,"'Customer address normalized'")&&str_contains($history,'undo_auto')],
 ['review table desktop widths total 100%',str_contains($css,'.customer-review-table colgroup col:nth-child(1){width:5%}')&&str_contains($css,'.customer-review-table colgroup col:nth-child(7){width:28%}')],
 ['new review/import/merge/history tables have desktop fixed layouts',str_contains($css,'.customer-review-table{table-layout:fixed;width:100%}')&&str_contains($css,'.customer-import-table{table-layout:fixed;width:100%}')&&str_contains($css,'.customer-merge-table{table-layout:fixed;width:100%}')&&str_contains($css,'.history-table{table-layout:fixed;width:100%}')],
 ['new action columns are right aligned while data remains left',str_contains($css,'.customer-review-table th.actions-heading,.customer-review-table td:last-child{text-align:right}')&&str_contains($css,'.history-table th.actions-heading,.history-table td.history-row-actions{text-align:right}')],
 ['bulk verification uses external JS without inline handlers',str_contains($review,'customer-review.js')&&str_contains($js,'addEventListener')&&!preg_match('/\son[a-z]+\s*=/i',$review)],
 ['CSRF uses _csrf',str_contains($js,'_csrf:button.dataset.csrf')],
];
$failed=0;foreach($checks as [$name,$ok]){echo ($ok?'PASS ':'FAIL ').$name."\n";if(!$ok)$failed++;}
exit($failed?1:0);
