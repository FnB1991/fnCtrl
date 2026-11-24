<?php
declare(strict_types=1);
// 2026-11-24 (issue #3, "Camada 2"): structural checks that the combined multi-shipment scan session is wired end to
// end -- the two routes' dispatch, the view markup (single vs. group mode), the JS, loading.php's new scan button,
// and the three language files -- complementing v170_scan_group_test.php's behavioural coverage of the group
// functions themselves.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}

$idx=file_get_contents("$root/public/index.php");
$view=file_get_contents("$root/app/views/loading-scan.php");
$loading=file_get_contents("$root/app/views/loading.php");
$js=file_get_contents("$root/public/assets/loading-scan.js");
$appjs=file_get_contents("$root/public/assets/app.js");
$scanning=file_get_contents("$root/app/core/scanning.php");

// --- routes: dispatch to the group functions only for 2+ shipments, single-SH path untouched ---
check('scanning.php: the four group functions exist',str_contains($scanning,'function pallet_scan_state_group(')&&str_contains($scanning,'function pallet_scan_record_group(')&&str_contains($scanning,'function pallet_scan_group_response(')&&str_contains($scanning,'function pallet_scan_reset_group('));
check('route loading-scan-api: splits sh on commas and only calls the group function for 2+ shipments',str_contains($idx,'$scanShList=array_values(array_filter(array_map(\'trim\',explode(\',\',trim((string)($_POST[\'sh\']??\'\')))),static fn($v)=>$v!==\'\'));')&&str_contains($idx,'count($scanShList)>1')&&str_contains($idx,'?pallet_scan_record_group(db(),$scanShList,'));
check('route loading-scan-api: a single SH still calls the original, untouched pallet_scan_record()',str_contains($idx,':pallet_scan_record(db(),trim((string)($_POST[\'sh\']??\'\')),'));
check('route loading-scan-reset: same single-vs-group dispatch as loading-scan-api',str_contains($idx,'$resetShList=array_values(array_filter(array_map(\'trim\',explode(\',\',trim((string)($_POST[\'sh\']??\'\')))),static fn($v)=>$v!==\'\'));')&&str_contains($idx,'count($resetShList)>1?pallet_scan_reset_group(db(),$resetShList,')&&str_contains($idx,':pallet_scan_reset(db(),trim((string)($_POST[\'sh\']??\'\')),'));

// --- view: single-SH mode is byte-for-byte the pre-existing behaviour, group mode is additive ---
check('view: sh is parsed as a comma-separated list; a session is "group" only with 2+ valid shipments',str_contains($view,'$shList=array_values(array_unique(array_filter(array_map(\'trim\',explode(\',\',$shParam)),static fn($v)=>$v!==\'\')));')&&str_contains($view,'$group=count($shList)>1;'));
check('view: group mode drops any member that is no longer pending/cancelled, and warns about it rather than failing the whole session',str_contains($view,'$dropped=array_diff($shList,$valid);')&&str_contains($view,"flash('warn',t('scan_group_some_dropped'"));
check('view: group mode renders one pallet list per shipment (scan-pallets-groups), single mode keeps the original flat list',str_contains($view,'<div class="scan-pallets-groups" id="scan-pallets">')&&str_contains($view,'<ol class="scan-pallets" id="scan-pallets">'));
check('view: every pallet <li> carries a composite data-scan-key (sh|no) so same pallet numbers across shipments never collide',substr_count($view,'data-scan-key=')===2);
check('view: group confirm posts every selected sh[] and reuses the batch-confirm endpoint from Camada 1',str_contains($view,'name="sh[]" value="<?=h($groupSh)?>"')&&str_contains($view,"app_url(\$group?'loading-save-batch':'loading-save')"));
check('view: the "load anyway" override only exists for a single shipment -- Felipe: "só se estiverem escaneadas"',str_contains($view,'<?php if(!$group):?>')&&str_contains($view,'id="scan-incomplete"'));
check('view: group confirm button stays disabled server-side until the whole group is fully scanned',str_contains($view,'($group&&$state[\'scanned\']<$state[\'total\'])?\'disabled\':\'\''));

// --- JS: composite key matching + dynamic confirm-button gating for group mode ---
check('loading-scan.js: render() matches pallet list items by the composite sh|no key, falling back to the page sh for the untouched single-SH response shape',str_contains($js,"const key=(p.sh||d.sh)+'|'+p.no;")&&str_contains($js,"list.querySelector('[data-scan-key=\"'+CSS.escape(key)+'\"]')"));
check('loading-scan.js: the confirm submit button is dynamically re-enabled/disabled only in group mode as scans come in',str_contains($js,"confirmBox.dataset.group==='1'")&&str_contains($js,'submitBtn.disabled=!(r.total>0&&r.scanned>=r.total);'));

// --- loading.php + app.js: the new "scan selected together" entry point from the Loading list ---
check('loading.php: batch bar has both a scan-together button and the original confirm button',str_contains($loading,'id="loading-batch-scan-open"')&&str_contains($loading,'id="loading-batch-open"'));
check('loading.php: every row checkbox is now always selectable, carrying its scannability as data instead of being disabled',!preg_match('/loading-batch-check[^>]*\bdisabled\b/',$loading)&&str_contains($loading,'data-batch-scannable="<?=$scannable?\'1\':\'0\'?>"'));
check('app.js: the scan button is enabled on any selection; the confirm button still requires every selected row to be scannable',str_contains($appjs,"if(scanBtn)scanBtn.disabled=checked.length===0;")&&str_contains($appjs,"!checked.every(c=>c.dataset.batchScannable==='1')"));
check('app.js: clicking "scan selected together" navigates to loading-scan with every selected sh joined by commas',str_contains($appjs,"location.href='index.php?p=loading-scan&sh='+encodeURIComponent(shList.join(','));"));
check('app.js: the live-refreshed rows build the same always-enabled, scannability-tagged checkbox as the server-rendered ones',str_contains($appjs,'cb.dataset.batchScannable=scannable?\'1\':\'0\';')&&str_contains($appjs,'function loadingBatchScannable(x){'));

// --- lang: the new strings exist in all three languages ---
foreach(['en','pt','nl'] as $l){
    $L=require "$root/lang/$l.php";
    $miss=array_filter(['scan_title_group','scan_group_some_dropped','loading_batch_scan_button'],fn($k)=>empty($L[$k]));
    check("$l has the combined-scan-session texts",!$miss);
}

exit($fail===0?0:1);
