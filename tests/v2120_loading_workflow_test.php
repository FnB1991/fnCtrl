<?php

declare(strict_types=1);
// 2.12.0 (UX-01 / UX-01B): Outbound loading workflow. Runs the state machine and the combined scan page in Node
// (tests/js/loading_workflow_runtime.js), checks EN/PT/NL parity of the new texts, and pins the markup, CSS and
// server pieces the workflow depends on. The business rules themselves (all-or-nothing group confirmation, group
// size limit, permissions) stay covered by v170_*, v2113_* and front_controller_behaviour_test.php.
require_once __DIR__.'/_source_match.php';
$root = dirname(__DIR__);
$fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $label".($ok || $detail === '' ? '' : "  [$detail]")."\n";
    if (!$ok) {
        $fail++;
    }
}
$loading = (string)file_get_contents("$root/app/views/loading.php");
$scanView = (string)file_get_contents("$root/app/views/loading-scan.php");
$appjs = (string)file_get_contents("$root/public/assets/app.js");
$scanjs = (string)file_get_contents("$root/public/assets/loading-scan.js");
$css = (string)file_get_contents("$root/public/assets/app.css");
$scanning = (string)file_get_contents("$root/app/core/scanning.php");
$endpoints = (string)file_get_contents("$root/app/core/endpoints.php");
$light = substr($css, 0, (int)strpos($css, '/* 1.7.0 DM-2 dark theme: BEGIN'));

// --- 1. state machine + combined scan page, executed ---
$node = trim((string)shell_exec('command -v node'));
if ($node === '') {
    echo "SKIP node not installed (runtime checks)\n";
} else {
    $out = trim((string)shell_exec(escapeshellarg($node).' '.escapeshellarg(__DIR__.'/js/loading_workflow_runtime.js').' 2>&1'));
    $r = json_decode($out, true);
    if (!is_array($r) || isset($r['error'])) {
        check('loading_workflow_runtime.js runs', false, $out);
    } else {
        $row = (array)$r['row'];
        $b = (array)$r['batch'];
        check('row state: no pallets / not started / in progress / ready', $row === ['none' => 'none','fresh' => 'new','progress' => 'progress','ready' => 'ready','over' => 'ready']);
        check('bar: empty selection has no action', $b['empty'] === 'empty');
        check('bar state A: 3 shipments, 11 pallets, nothing scanned -> Start', $b['start'] === ['count' => 3,'total' => 11,'done' => 0,'mode' => 'start']);
        check('bar state B: 5 of 11 scanned -> Continue', $b['cont'] === ['count' => 3,'total' => 11,'done' => 5,'mode' => 'continue']);
        check('bar state C: every pallet scanned (incl. a shipment without pallets) -> Confirm', $b['confirm'] === 'confirm' && $b['noPallets'] === 'confirm');
        check('bar: one complete + one unscanned shipment is NOT confirmable (no partial group)', $b['partialOne'] === 'continue');
        check('bar: 30 shipments allowed, 31 refused before any request', $b['max'] === 'start' && $b['tooMany'] === 'too_many');
        check('bar: pallet totals never count more scanned than exist', $b['overCount'] === ['count' => 2,'total' => 4,'done' => 2,'mode' => 'continue']);
        check('scan message names the pallet\'s shipment', $r['okMsg'] === 'NL-2 · Pallet 1 scanned successfully · 1 of 3', (string)$r['okMsg']);
        check('duplicate message names the shipment', $r['dupMsg'] === 'NL-2 · Pallet 1 was already scanned.');
        check('wrong-shipment message names the shipment the pallet belongs to', $r['wrongMsg'] === 'STOP: This pallet belongs to NL-9, which is not part of this loading.');
        check('overall line and remaining list follow the server response', $r['overall'] === '1 of 3 pallets scanned · 1 of 2 shipments complete' && $r['remaining'] === 'Remaining: NL-1 (2)');
        check('incomplete group: locked panel shown, confirm disabled', $r['lockedHidden'] === false && $r['submitDisabledIncomplete'] === true);
        check('complete group: locked panel hidden, confirm enabled', $r['lockedHiddenComplete'] === true && $r['submitEnabledComplete'] === true);
        check('double submit: one request, button disabled and says Saving…', $r['saveRequests'] === 1 && $r['savingLabel'] === 'Saving…' && $r['savingDisabled'] === true);
        check('refused confirmation restores the button', $r['labelRestored'] === 'Confirm selected loading (2)' && $r['enabledAfterRefusal'] === true);
        check('shipment no longer pending: named, page blocked, nothing more sent', $r['blockedShown'] === true && $r['blockedText'] === 'NL-1 is no longer waiting for loading.' && $r['submitDisabledBlocked'] === true && $r['noSendAfterBlock'] === true);
    }
}

// --- 2. EN/PT/NL parity of the new and changed texts (same placeholders in every language) ---
$keys = ['loading_page_title','loading_intro_single','loading_intro_group','loading_col_together','loading_select_all','loading_col_loading','loading_state_not_started','loading_state_in_progress','loading_state_ready','loading_state_no_pallets','loading_start','loading_action_continue','loading_bar_region','loading_bar_selected_one','loading_bar_selected','loading_bar_pallets_one','loading_bar_pallets','loading_bar_scanned','loading_bar_next_scan','loading_bar_next_confirm','loading_bar_start','loading_bar_continue','loading_bar_confirm','loading_bar_clear','loading_saving','loading_title_single','loading_title_group','loading_title_group_one','loading_steps_label','loading_step_scan','loading_step_confirm','loading_step_current','loading_step_done','scan_group_overall','scan_group_ship_pallets','scan_group_ship_missing','scan_group_ship_complete','scan_ok','scan_duplicate','scan_wrong_shipment','scan_not_pending','scan_not_pending_group','scan_back_to_list','scan_locked_title','scan_locked_remaining','scan_locked_item','scan_cancel','scan_cancel_title','scan_cancel_text','scan_cancel_text_group','scan_cancel_confirm','shipment_marked_loaded','shipments_marked_loaded','shipments_marked_loaded_one'];
$L = [];
foreach (['en','pt','nl'] as $l) {
    $L[$l] = require "$root/lang/$l.php";
}
$placeholders = static function (string $s): array {
    preg_match_all('/\{(\w+)\}/', $s, $m);
    $p = array_unique($m[1]);
    sort($p);
    return $p;
};
$parity = [];
foreach ($keys as $k) {
    foreach (['en','pt','nl'] as $l) {
        if (!is_string($L[$l][$k] ?? null) || trim($L[$l][$k]) === '') {
            $parity[] = "$l:$k missing";
        } elseif ($placeholders($L[$l][$k]) !== $placeholders((string)($L['en'][$k] ?? ''))) {
            $parity[] = "$l:$k placeholders";
        }
    }
}
check('EN/PT/NL: every loading workflow text exists with the same placeholders', $parity === [], implode(', ', $parity));
check('wording: Start loading / Stop and reset scans / Back to Outbound / Confirm selected loading (n)', $L['en']['loading_start'] === 'Start loading' && $L['en']['scan_cancel'] === 'Stop and reset scans' && $L['en']['scan_back_to_list'] === 'Back to Outbound' && $L['en']['loading_bar_confirm'] === 'Confirm selected loading ({n})');

// --- 3. Outbound list markup ---
check('list: page heading names the loading and the instruction line is shown above the list', src_has($loading, "page_header(t('loading_page_title'));") && src_has($loading, 'id="loading-intro"'));
check('list: select-all header checkbox and selection column only with loading.confirm (no selection for Viewer)', src_has($loading, '<?phpif(can(\'loading.confirm\')):?><thclass="loading-batch-col"scope="col"><labelclass="loading-batch-all"><inputtype="checkbox"id="loading-batch-all"') && src_count($loading, 'class="loading-batch-check"') === 1 && src_has($loading, '<?phpif(can(\'loading.confirm\')):?><tddata-label="<?=h(t(\'loading_col_together\'))?>">'));
check('list: Loading column shows the derived state and the action named for it, outside the Carrier column', src_has($loading, '<spanclass="loading-stateloading-state-<?=h($state)?>">') && src_has($loading, '<aclass="btnsmallprimaryloading-start"') && !preg_match('/loading-carrier-actions[^\n]*loading-start/', $loading));
check('list: the same state rule runs server-side and in the auto refresh', src_has($loading, "return\$scanned>=\$total?'ready':(\$scanned>0?'progress':'new');") && src_has($appjs, "returnscanned>=total?'ready':scanned>0?'progress':'new';"));
check('bar: region with count, pallets, next step, one primary and Clear selection; limit from the server constant', src_has($loading, 'role="region"') && src_has($loading, 'data-max="<?=LOADING_GROUP_MAX_SHIPMENTS?>"') && src_has($loading, 'id="loading-batch-clear"') && src_has($loading, 'data-batch-next'));
// the bar's button labels must not use data-confirm: app.js turns every [data-confirm] element into a confirm dialog
check('bar: button labels are data-label-* (never data-confirm, which opens the generic confirm dialog)', src_has($loading, 'data-label-confirm=') && !preg_match('/id="loading-batch-bar"[^>]*\\sdata-confirm=/s', $loading) && src_has($appjs, 'fill(b.labelConfirm,'));
check('bar: exactly one primary visible: scan button hidden in confirm mode, confirm button hidden otherwise', src_has($appjs, 'scanBtn.hidden=confirmMode;') && src_has($appjs, 'openBtn.hidden=!confirmMode;'));
check('bar: select-all is synchronised (checked / indeterminate) and kept after the auto refresh', src_has($appjs, 'all.indeterminate=') && src_has($appjs, 'prevChecked.has('));
check('batch dialog: singular title, SH · customer list, carrier preselected only when all selected rows share it', src_has($loading, "data-title-one=\"<?=h(t('loading_batch_dialog_title_one'))?>\"") && src_has($appjs, "carriers.length===1&&carriers[0]!==''&&[...carrierSelect.options].some((o)=>o.value===carriers[0])"));
check('batch dialog: double submit blocked with Saving…', src_has($appjs, 'if(confirmButton.disabled)return;') && src_has($loading, 'data-saving-label="<?=h(t(\'loading_saving\'))?>"'));

// --- 4. scan page markup ---
check('scan page: titles Loading · SH / Combined loading · n shipments', src_has($scanView, "t('loading_title_single',['sh'=>\$sh])") && src_has($scanView, "t('loading_title_group',['n'=>(string)count(\$shList)])"));
check('scan page: 2-step indicator with aria-current on the current step', src_has($scanView, '<navclass="loading-steps"') && src_count($scanView, 'aria-current="step"') === 2);
check('scan page: per-shipment progress list and overall line above the scanner', src_has($scanView, 'id="scan-group-list"') && strpos($scanView, 'id="scan-group-list"') < strpos($scanView, 'class="scan-camera"'));
check('scan page: locked confirmation panel with remaining list (combined only), confirm button disabled server-side', src_has($scanView, 'id="scan-locked"') && src_has($scanView, "t('scan_locked_title')") && src_has($scanView, '($group&&!$scanComplete)?\'disabled'));
check('scan page: carrier preselected only when every shipment has the same planned carrier', src_has($scanView, '$carrierPrefill=count($plannedCarriers)===1?$plannedCarriers[0]:\'\';'));
check('scan page: Stop and reset scans sits in the scan card, the dialog lists the shipments and warns about earlier scans', strpos($scanView, 'id="scan-cancel"') < strpos($scanView, 'id="scan-confirm"') && src_has($scanView, "t('scan_cancel_text_group',['sh'=>\$shListText])"));
check('scan page: blocked notice offers Back to Outbound', src_has($scanView, 'id="scan-blocked"') && src_has($scanView, "t('scan_back_to_list')"));
check('scan page: offline queue unchanged (sessionStorage per shipment scope and user)', src_has($scanjs, "constqKey='fnc-scan-queue-'+encodeURIComponent(JSON.stringify([d.sh,d.user]));"));

// --- 5. server pieces ---
check('scan API: a refused combined scan names the shipments no longer pending (additive key, refusal unchanged)', src_has($scanning, "'not_pending_sh'=>\$notPending,") && src_has($scanning, "if(\$anyNotPending){\$result='not_pending';"));
check('success flash names the shipments and how to revert', src_has($endpoints, "t('shipment_marked_loaded',['sh'=>\$loadSh])") && src_has($endpoints, "'sh'=>implode(',',to_str_list(\$result['loaded']??[]))"));

// --- 6. CSS ---
check('CSS: generic disabled style (button:disabled and aria-disabled) before the DM-2 block', src_has($light, ':is(button,.btn):disabled,:is(button,.btn)[aria-disabled="true"]{'));
check('CSS: state pills use existing theme tokens', src_has($light, '.loading-state-progress{background:var(--warn-bg-fef3c7);color:var(--warn-text-7a5200)}') && src_has($light, '.loading-state-ready{background:var(--ok-bg-dcfce7);color:var(--ok-text-166534)}'));
check('CSS: bar above the bottom nav on phones (safe area) with a full-width primary', src_has($css, 'bottom:calc(76px+env(safe-area-inset-bottom))') && src_has($light, '.loading-batch-actions.loading-batch-primary{order:-1;width:100%;'));
check('CSS (B-10): dialog labels stack their field below the label instead of side-by-side columns', src_has($light, '.loading-fields>label{flex-direction:row;flex-wrap:wrap;align-items:baseline}'));
check('CSS: select-all stays reachable in the card layouts', src_has($light, '#loading-table.loading-has-selectthead{display:block;width:100%}'));

exit($fail === 0 ? 0 : 1);
