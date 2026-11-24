<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$loading=file_get_contents($root.'/app/views/loading.php');
$index=file_get_contents($root.'/public/index.php');
$users=file_get_contents($root.'/app/views/users.php');
$userDialog=file_get_contents($root.'/app/views/user-dialog.php');
$adminUsersJs=file_get_contents($root.'/public/assets/admin-users.js');
$dashboard=file_get_contents($root.'/app/views/dashboard.php');
$css=file_get_contents($root.'/public/assets/app.css');
$js=file_get_contents($root.'/public/assets/app.js');
$render=file_get_contents($root.'/app/core/render.php');
$checks=[
 'loading table has six requested headers'=>str_contains($loading,"<th>SH</th>")&&str_contains($loading,"t('th_customer')")&&str_contains($loading,"<th>CRN</th>")&&str_contains($loading,"t('th_pallets')")&&str_contains($loading,"t('qty')")&&str_contains($loading,"t('loading_carrier')"),
 'loading list has no row forms'=>!str_contains(substr($loading,strpos($loading,'foreach($rows as $r)'),strpos($loading,'<?php endforeach;?>')-strpos($loading,'foreach($rows as $r)')),'<form'),
 // 2026-11-24 (issue #3): a second native <dialog> (#loading-batch-dialog) was added for the batch-confirm feature,
 // alongside the original single-shipment #loading-dialog -- both still each appear exactly once.
 'loading dialogs: the single-shipment one and the new batch-confirm one, each exactly once'=>substr_count($loading,'<dialog')===2&&substr_count($loading,'id="loading-dialog"')===1&&substr_count($loading,'id="loading-batch-dialog"')===1,
 'active carrier list and Other option'=>str_contains($loading,"SELECT name FROM carriers WHERE active=1")&&str_contains($loading,'value="__other__"'),
 'free text carrier and remaining mark-loaded fields'=>str_contains($loading,'name="other_carrier"')&&str_contains($loading,'name="truck_plate"')&&str_contains($loading,'name="load_notes"'),
 'loading save endpoint is POST, permission and CSRF protected'=>str_contains($index,"\$p==='loading-save'")&&str_contains($index,"require_post(); require_perm('loading.confirm'); csrf_check();"),
 'server validates active carrier or Other text'=>str_contains($index,"SELECT name FROM carriers WHERE active=1 AND name=?")&&str_contains($index,"\$choice==='__other__'"),
 'success uses flash and client reload'=>str_contains($index,"flash('ok',t('shipment_marked_loaded'))")&&str_contains($js,'close();location.reload();'),
 'validation remains visible in dialog'=>str_contains($js,'showError(err.message')&&str_contains($js,'loading-error'),
 'refresh pauses while dialog open before and after fetch'=>substr_count($js,"getElementById('loading-dialog')?.open")>=2,
 'role defaults moved into the edit modal'=>str_contains($userDialog,'data-restore-defaults')&&str_contains($userDialog,'restore_user_permissions')&&!str_contains($users,'<details>'),
 'role defaults handled by delegated modal form submission'=>str_contains($adminUsersJs,"document.addEventListener('submit'")&&str_contains($adminUsersJs,'e.submitter.value'),
 'dashboard integer Y ticks'=>str_contains($dashboard,'$step=(int)ceil(max(1,$max)/4);$top=$step*4')&&str_contains($dashboard,'$v<=$top;$v+=$step'),
 'mobile form font size is 16px'=>str_contains($css,'@media(max-width:899px){input,select,textarea{font-size:16px}}')&&str_contains($css,'.global-search input,.searchbar .search-field input{font-size:16px}'),
 'live refresh labels use translated Qty and Carrier'=>str_contains($render,"t('qty')")&&str_contains($render,"t('loading_carrier')"),
 'dashboard carrier ranking uses actual loaded carrier'=>str_contains(file_get_contents($root.'/app/views/dashboard.php'),"WHEN loading_status='Loaded' THEN NULLIF(TRIM(loaded_carrier),'') ELSE NULLIF(TRIM(planned_carrier),'')"),
];
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed[]=$name;}
foreach(['en','pt','nl'] as $lang){$T=require $root.'/lang/'.$lang.'.php';foreach(['select_carrier','other','other_carrier','confirm_loading_summary','review','confirm','close','qty','loading_carrier','err_carrier_too_long','load_shipment'] as $key){$ok=isset($T[$key]);echo ($ok?'PASS':'FAIL')." $lang translation $key\n";if(!$ok)$failed[]="$lang:$key";}}
if($failed)exit(1);echo 'PASS '.(count($checks)+30).' alpha4 static checks'.PHP_EOL;
