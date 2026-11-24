<?php
declare(strict_types=1);
// 2026-11-24 (issue #3): structural checks that the batch-confirm feature is actually wired end to end -- the route,
// the view markup, the JS, and the three language files -- complementing v170_loading_batch_test.php's behavioural
// coverage of mark_loaded_batch() itself.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}

$idx=file_get_contents("$root/public/index.php");
$view=file_get_contents("$root/app/views/loading.php");
$js=file_get_contents("$root/public/assets/app.js");
$shipments=file_get_contents("$root/app/core/shipments.php");
$render=file_get_contents("$root/app/core/render.php");

check('route: loading-save-batch needs POST, loading.confirm and CSRF',str_contains($idx,"if (\$p==='loading-save-batch') {")&&preg_match("/p==='loading-save-batch'\) \{[^}]*require_post\(\); require_perm\('loading\.confirm'\); csrf_check\(\);/s",$idx)===1);
check('route: loading-save-batch is in the route whitelist',str_contains($idx,"'loading-save','loading-save-batch','session-status'"));
check('route: a per-shipment failure mid-batch (BatchLoadException) is reported, not swallowed as a generic 500',str_contains($idx,'catch(BatchLoadException $e)'));

check('shipments.php: mark_loaded() accepts an optional shared event id',str_contains($shipments,'function mark_loaded(string $sh,array $d,?string $eventId=null): void'));
check('shipments.php: mark_loaded_batch() refuses an incomplete member before touching anything',str_contains($shipments,'if($incomplete) throw new RuntimeException(t(\'err_batch_incomplete\'')&&str_contains($shipments,'if($notPending) throw new RuntimeException(t(\'err_batch_not_pending\''));
check('shipments.php: every shipment in a batch shares one loading_event_id',str_contains($shipments,'$eventId=uuidv4();$loaded=[];')&&str_contains($shipments,'mark_loaded($sh,$d,$eventId);'));

check('view: batch-select column only rendered for users who can confirm loading',substr_count($view,"can('loading.confirm')")>=3);
check('view: a row\'s checkbox is disabled unless the shipment is fully scanned (or has no pallets)',str_contains($view,'$scannable=(int)$r[\'pallet_total\']===0||(int)$r[\'pallet_scanned\']>=(int)$r[\'pallet_total\'];')&&str_contains($view,"<?=\$scannable?'':'disabled'?>"));
check('view: the batch dialog posts every selected SH and reuses the real confirm fields',str_contains($view,'id="loading-batch-sh-list"')&&str_contains($view,'name="carrier_choice"')&&str_contains($view,'name="loaded_at_local"'));

check('loading-data JSON now exposes pallet_total/pallet_scanned for the batch checkbox',str_contains($idx,"pallet_total,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active' AND p.scanned_at IS NOT NULL) pallet_scanned"));

check('JS: refreshLoadingTable() rebuilds the batch checkbox column on every poll, not just on first load',str_contains($js,'loadingBatchScannable(x)')&&str_contains($js,"cb.className='loading-batch-check'"));
check('JS: a checked-but-now-incomplete row is never silently re-checked after a refresh',str_contains($js,'if(prevChecked.has(x.sh)&&scannable)cb.checked=true;'));
check('JS: live polling pauses while the batch dialog is open, same as the single-shipment one',substr_count($js,"document.getElementById('loading-batch-dialog')?.open")>=2);
check('JS: the batch dialog posts to loading-save-batch and reloads only once it is marked ok',str_contains($js,"fetch('index.php?p=loading-save-batch'"));

foreach(['en','pt','nl'] as $l){
    $L=require "$root/lang/$l.php";
    $miss=array_filter(['loading_batch_select','loading_batch_scanned_of','loading_batch_no_pallets','loading_batch_bar_count','loading_batch_confirm_button','loading_batch_dialog_title','shipments_marked_loaded','err_batch_empty','err_batch_not_pending','err_batch_incomplete','err_batch_partial'],fn($k)=>empty($L[$k]));
    check("$l has the batch-confirm texts",!$miss);
}
check('render.php exposes the batch strings as body data-* for the JS (same pattern as the existing loading-* ones)',str_contains($render,'data-loading-batch-select=')&&str_contains($render,'data-loading-batch-scanned-of=')&&str_contains($render,'data-loading-batch-bar-count=')&&str_contains($render,'data-loading-batch-dialog-title='));

exit($fail===0?0:1);
