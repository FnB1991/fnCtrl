<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2026-11-24 (issue #3, "Camada 2"): structural checks that the combined multi-shipment scan session is wired end to
// end -- the two routes' dispatch, the view markup (single vs. group mode), the JS, loading.php's new scan button,
// and the three language files -- complementing v170_scan_group_test.php's behavioural coverage of the group
// functions themselves.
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
$view = src_file("$root/app/views/loading-scan.php");
$loading = src_file("$root/app/views/loading.php");
$js = src_file("$root/public/assets/loading-scan.js");
$appjs = src_file("$root/public/assets/app.js");
$scanning = src_file("$root/app/core/scanning.php");

// --- routes: dispatch to the group functions only for 2+ shipments, single-SH path untouched ---
check('scanning.php: the four group functions exist', src_has($scanning, 'function pallet_scan_state_group(') && src_has($scanning, 'function pallet_scan_record_group(') && src_has($scanning, 'function pallet_scan_group_response(') && src_has($scanning, 'function pallet_scan_reset_group('));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (2+ SH call the group function)
// TST-01: checked by request in tests/front_controller_behaviour_test.php (one SH calls pallet_scan_record())
// TST-01: checked by request in tests/front_controller_behaviour_test.php (scan reset single vs group)

// --- view: single-SH mode is byte-for-byte the pre-existing behaviour, group mode is additive ---
check('view: sh is parsed as a comma-separated list; a session is "group" only with 2+ valid shipments', src_has($view, '$shList=array_values(array_unique(array_filter(array_map(\'trim\',explode(\',\',$shParam)),static fn($v)=>$v!==\'\')));') && src_has($view, '$group=count($shList)>1;'));
check('view: group mode drops any member that is no longer pending/cancelled, and warns about it rather than failing the whole session', src_has($view, '$dropped=array_diff($shList,$valid);') && src_has($view, "flash('warn',t('scan_group_some_dropped'"));
check('view: group mode renders one pallet list per shipment (scan-pallets-groups), single mode keeps the original flat list', src_has($view, '<div class="scan-pallets-groups" id="scan-pallets">') && src_has($view, '<ol class="scan-pallets" id="scan-pallets">'));
check('view: every pallet <li> carries a composite data-scan-key (sh|no) so same pallet numbers across shipments never collide', src_count($view, 'data-scan-key=') === 2);
check('view: group confirm posts every selected sh[] and reuses the batch-confirm endpoint from Camada 1', src_has($view, 'name="sh[]" value="<?=h($groupSh)?>"') && src_has($view, "app_url(\$group?'loading-save-batch':'loading-save')"));
check('view: the "load anyway" override only exists for a single shipment -- Felipe: "só se estiverem escaneadas"', src_has($view, '<?php if(!$group):?>') && src_has($view, 'id="scan-incomplete"'));
check('view: group confirm button stays disabled server-side until the whole group is fully scanned', src_has($view, '$scanComplete=$state[\'scanned\']>=$state[\'total\'];') && src_has($view, '($group&&!$scanComplete)?\'disabled aria-describedby="scan-locked"\':\'\''));

// --- JS: composite key matching + dynamic confirm-button gating for group mode ---
check('loading-scan.js: render() matches pallet list items by the composite sh|no key, falling back to the page sh for the untouched single-SH response shape', src_has($js, "const key=(p.sh||d.sh)+'|'+p.no;") && src_has($js, "list.querySelector('[data-scan-key=\"'+CSS.escape(key)+'\"]')"));
check('loading-scan.js: the confirm submit button is dynamically re-enabled/disabled only in group mode as scans come in', src_has($js, "confirmBox.dataset.group==='1'") && src_has($js, 'constallDone=r.total>0&&r.scanned>=r.total;') && src_has($js, 'submitBtn.disabled=!allDone||blocked;'));

// --- loading.php + app.js: the new "scan selected together" entry point from the Loading list ---
check('loading.php: batch bar has both a scan-together button and the original confirm button', src_has($loading, 'id="loading-batch-scan-open"') && src_has($loading, 'id="loading-batch-open"'));
check('loading.php: every row checkbox is now always selectable, carrying its scannability as data instead of being disabled', !preg_match('/loading-batch-check[^>]*\bdisabled\b/', $loading) && src_has($loading, 'data-batch-scannable="<?=$scannable?\'1\':\'0\'?>"'));
// 2.12.0 (UX-01B): one state-aware primary; the scan button is enabled on any selection up to the group limit
check('app.js: the scan button is enabled on any selection; the confirm button still requires every selected row to be scannable', src_has($appjs, "scanBtn.disabled=st.mode==='empty'||st.mode==='too_many';") && src_has($appjs, "!checked.every((c)=>c.dataset.batchScannable==='1')"));
check('app.js: clicking "scan selected together" navigates to loading-scan with every selected sh joined by commas', src_has($appjs, "location.href='index.php?p=loading-scan&sh='+encodeURIComponent(shList.join(','));"));
check('app.js: the live-refreshed rows build the same always-enabled, scannability-tagged checkbox as the server-rendered ones', src_has($appjs, 'cb.dataset.batchScannable=scannable?\'1\':\'0\';') && src_has($appjs, 'function loadingBatchScannable(x){'));

// --- lang: the new strings exist in all three languages ---
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['scan_title_group','scan_group_some_dropped','loading_batch_scan_button'], fn ($k) => empty($L[$k]));
    check("$l has the combined-scan-session texts", !$miss);
}

exit($fail === 0 ? 0 : 1);
