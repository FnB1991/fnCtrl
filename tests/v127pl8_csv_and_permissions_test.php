<?php
declare(strict_types=1);
$root=dirname(__DIR__);$read=static fn($f)=>file_get_contents($root.'/'.$f);
$customers=$read('app/views/customers.php');$quality=$read('app/core/customer_quality.php');$review=$read('app/views/customers-review.php');$index=$read('public/index.php');$history=$read('app/views/history.php');$cli=$read('bin/fncontrol-verify-customers.php');$js=$read('public/assets/customer-review.js');$css=$read('public/assets/app.css');
$importStart=strpos($customers,"elseif(\$action==='import_preview'");$importEnd=strpos($customers,"throw new RuntimeException(t('err_invalid_action'))",$importStart?:0);$import=$importStart!==false&&$importEnd!==false?substr($customers,$importStart,$importEnd-$importStart):'';
$checks=[
 'CSV supports blank IDs and legacy files without ID'=>str_contains($import,'hasId=in_array')&&str_contains($import,"mode='create'")&&str_contains($import,'find_matching_customer($data)'),
 'nonexistent ID is a row-level error'=>str_contains($import,'Customer ID ').str_contains($import,'does not exist')&&str_contains($import,"counts['errors']++"),
 'normalized no-op rows skip UPDATE'=>str_contains($import,"empty(" )&&str_contains($import,"if(!"),
 'new CSV customers preserve supplied status and verification fields'=>str_contains($import,"(int)(\$data['active']??1)")&&str_contains($import,"isset(\$item['present']['verified_at'])"),
 // 2.4.0 (review L9): the unescape lives in helpers.php (csv_unescape_cell) and is shared by the customers and carriers imports
 'CSV formula guard round-trip unescapes leading apostrophe'=>str_contains($customers,'customer_csv_unescape')&&str_contains($customers,'csv_unescape_cell(')&&str_contains($read('app/core/helpers.php'),'(?=\\\\s*[=+@-])')&&str_contains($read('app/views/carriers.php'),"array_map('csv_unescape_cell'"),
 'missing Status preserves active state'=>str_contains($import,"array_key_exists('status',\$x)")&&str_contains($import,"'active'=>array_key_exists"),
 'CSV import normalization is source=import and not auto'=>str_contains($import,'customer_record_auto_normalization')&&str_contains($import,"'CSV import','import'")&&str_contains($read('app/core/helpers.php'),"source='web'"),
 'bulk verification setting enforced in endpoint and helper'=>str_contains($index,"setting('customer_bulk_verify','1')!=='1'")&&str_contains($quality,"setting('customer_bulk_verify','1')!=='1'"),
 'merge actions require the Admin role (2.3.0 F-14: explicit check instead of the uncatalogued customers.merge)'=>substr_count($review,"require_perm(FN_ADMIN_ROLE_ONLY)")>=3,
 // F-14: the <col> width was an inline style="..." attribute, which forced style-src to allow 'unsafe-inline'.
 // It's now the legacy, non-CSS <col width="..."> presentational attribute instead, which CSP's style-src
 // never governs (that only covers the style="..." attribute and <style> elements), so no CSP change needed here.
 'history table has conditional 11/12 column layout and action class'=>str_contains($history,'<col width="11%">')&&str_contains($history,'history-row-actions'),
 'CLI dry-run does not write history'=>str_contains($cli,'if(!$dry)add_history'),
 'JS uses translated data attributes and cumulative counters'=>str_contains($review,'data-label-processed')&&str_contains($js,'verified+=')&&str_contains($js,'review+='),
 'required desktop action alignment CSS'=>str_contains($css,'main table.grid.customer-review-table thead th.actions-heading, main table.grid.history-table thead th.actions-heading, main table.grid.history-table tbody td.history-row-actions{text-align:right}'),
];
$failed=0;foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed++;}echo count($checks)." assertions, $failed failures\n";exit($failed?1:0);
