<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$loading = file_get_contents($root.'/app/views/loading.php');
$index = file_get_contents($root.'/public/index.php');
$users = file_get_contents($root.'/app/views/users.php');
$userDialog = file_get_contents($root.'/app/views/user-dialog.php');
$adminUsersJs = file_get_contents($root.'/public/assets/admin-users.js');
$dashboard = file_get_contents($root.'/app/views/dashboard.php');
$css = file_get_contents($root.'/public/assets/app.css');
$js = file_get_contents($root.'/public/assets/app.js');
$render = file_get_contents($root.'/app/core/render.php');
$checks = [
 'loading table has six requested headers' => src_has($loading, "<th>SH</th>") && src_has($loading, "t('th_customer')") && src_has($loading, "<th>CRN</th>") && src_has($loading, "t('th_pallets')") && src_has($loading, "t('qty')") && src_has($loading, "t('loading_carrier')"),
 'loading list has no row forms' => !str_contains(substr($loading, src_pos($loading, 'foreach($rows as $r)'), src_pos($loading, '<?php endforeach;?>') - src_pos($loading, 'foreach($rows as $r)')), '<form'),
 // 2026-11-24 (issue #3): a second native <dialog> (#loading-batch-dialog) was added for the batch-confirm feature,
 // alongside the original single-shipment #loading-dialog -- both still each appear exactly once.
 'loading dialogs: the single-shipment one and the new batch-confirm one, each exactly once' => src_count($loading, '<dialog') === 2 && src_count($loading, 'id="loading-dialog"') === 1 && src_count($loading, 'id="loading-batch-dialog"') === 1,
 'active carrier list and Other option' => src_has($loading, "SELECT name FROM carriers WHERE active=1") && src_has($loading, 'value="__other__"'),
 'free text carrier and remaining mark-loaded fields' => src_has($loading, 'name="other_carrier"') && src_has($loading, 'name="truck_plate"') && src_has($loading, 'name="load_notes"'),
 // TST-01: loading-save POST/permission/CSRF is checked by request in tests/front_controller_behaviour_test.php
 // TST-01: active carrier or Other text is checked by request in tests/front_controller_behaviour_test.php
 'success uses client reload' => src_has($js, 'close();location.reload();'), // the flash message itself: tests/front_controller_behaviour_test.php
 'validation remains visible in dialog' => src_has($js, 'showError(err.message') && src_has($js, 'loading-error'),
 'refresh pauses while dialog open before and after fetch' => src_count($js, "getElementById('loading-dialog')?.open") >= 2,
 'role defaults moved into the edit modal' => src_has($userDialog, 'data-restore-defaults') && src_has($userDialog, 'restore_user_permissions') && !str_contains($users, '<details>'),
 'role defaults handled by delegated modal form submission' => src_has($adminUsersJs, "document.addEventListener('submit'") && src_has($adminUsersJs, 'e.submitter.value'),
 'dashboard integer Y ticks' => src_has($dashboard, '$step=(int)ceil(max(1,$max)/4);$top=$step*4') && src_has($dashboard, '$v<=$top;$v+=$step'),
 'mobile form font size is 16px' => src_has($css, '@media(max-width:899px){input,select,textarea{font-size:16px}}') && src_has($css, '.global-search input,.searchbar .search-field input{font-size:16px}'),
 'live refresh labels use translated Qty and Carrier' => src_has($render, "t('qty')") && src_has($render, "t('loading_carrier')"),
 'dashboard carrier ranking uses actual loaded carrier' => src_has(file_get_contents($root.'/app/views/dashboard.php'), "WHEN loading_status='Loaded' THEN NULLIF(TRIM(loaded_carrier),'') ELSE NULLIF(TRIM(planned_carrier),'')"),
];
$failed = [];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $failed[] = $name;
    }
}
foreach (['en','pt','nl'] as $lang) {
    $T = require $root.'/lang/'.$lang.'.php';
    foreach (['select_carrier','other','other_carrier','confirm_loading_summary','review','confirm','close','qty','loading_carrier','err_carrier_too_long','load_shipment'] as $key) {
        $ok = isset($T[$key]);
        echo ($ok ? 'PASS' : 'FAIL')." $lang translation $key\n";
        if (!$ok) {
            $failed[] = "$lang:$key";
        }
    }
}
if ($failed) {
    exit(1);
}echo 'PASS '.(count($checks) + 30).' alpha4 static checks'.PHP_EOL;
