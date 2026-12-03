<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$ship=file_get_contents($root.'/app/views/shipments.php');
$new=file_get_contents($root.'/app/views/new.php');
$history=file_get_contents($root.'/app/views/history.php');
$shipJs=file_get_contents($root.'/public/assets/shipments.js');
$formJs=file_get_contents($root.'/public/assets/shipment-form.js');
$core=file_get_contents($root.'/app/core/shipments.php');
$index=file_get_contents($root.'/public/index.php');
$settings=file_get_contents($root.'/app/views/settings.php');
$pageSetup=file_get_contents($root.'/app/views/page-setup.php');
$updates=file_get_contents($root.'/app/views/system-update.php');
$langs=[];foreach(['en','pt','nl'] as $lang)$langs[$lang]=require $root.'/lang/'.$lang.'.php';
$rowLoop=strpos($ship,'foreach($rows as $r)');$rowEnd=$rowLoop===false?false:strpos($ship,'<?php endforeach;?>',$rowLoop);$firstDialog=strpos($ship,'<dialog ');
$checks=[
 'one shared native dialog per shipment action type'=>substr_count($ship,'<dialog ')===4,
 'shipments list retains search and data table'=>str_contains($ship,'class="searchbar"')&&str_contains($ship,'class="grid shipments-table"')&&str_contains($ship,'foreach($rows as $r)'),
 'shared dialogs are outside the shipment row loop'=>$rowEnd!==false&&$firstDialog!==false&&$firstDialog>$rowEnd,
 'no iframe in shipment actions'=>!str_contains(strtolower($ship),'<iframe'),
 'no modal iframe URLs'=>!str_contains($ship,'modal=1')&&!str_contains($new,'modal=1')&&!str_contains($history,'modal=1'),
 'history loaded on demand by fetch'=>str_contains($shipJs,"loadPartial(button.dataset.url,document.getElementById('shipment-history-content'))")&&str_contains($history, "\$_GET['partial']"),
 'correction form loaded on demand by fetch'=>str_contains($shipJs,"loadPartial(button.dataset.url,document.getElementById('shipment-correct-content'))")&&str_contains($new, "\$_GET['partial']"),
 'partial history retains server permission'=>str_contains($history,"require_perm('history.view')"),
 'partial correction retains server permission'=>str_contains($new,"require_perm(\$edit!==''?'shipments.correct':'shipments.create')"),
 'partial correction retains CSRF'=>str_contains($new,'csrf_field()')&&str_contains($new,'csrf_check()'),
 'partial mode skips page chrome'=>str_contains($new,'if(!$partial)page_header')&&str_contains($new,'if($partial):?></div><?php else:')&&str_contains($history,'if(!$partial)page_header'),
 'correction refused when nothing changed (2.2.2: no reason field any more)'=>str_contains($core,"t('err_correction_no_changes')")&&!str_contains($core,'correction_reason'),
 'reprint reason server validation 3..500'=>str_contains($ship,'mb_strlen($reason)<3||mb_strlen($reason)>500'),
 'cancel action uses cancel_shipment'=>str_contains($ship,'cancel_shipment($sh,$reason)'),
 'successful actions reload list after closing dialog'=>str_contains($shipJs,'close(dialog);')&&str_contains($shipJs,'window.location.reload()'),
 'validation errors stay in open action dialog'=>str_contains($shipJs,'error.textContent=err.message;')&&str_contains($shipJs,'error.hidden=false;'),
 'correction success reloads list'=>str_contains($formJs,'window.location.reload()'),
 'inline loading form removed from shipments'=>!str_contains($ship,'name="loaded_carrier"'),
 'goods label translated'=>str_contains($new,"t('goods')"),
 'CMR background section translated in Page setup'=>str_contains($pageSetup,"t('cmr_preview_background')"),
 'CMR default uses nonuniform form geometry'=>str_contains($new,'rect x="5" y="10" width="104" height="29"'),
 'CMR instructions not duplicated'=>str_contains($formJs,'keepdry:()=>form.elements.instructions.value.split')&&str_contains($formJs,'i13_1:()=>form.elements.instructions.value.split'),
 'updates table scroll wrapper'=>str_contains($updates,'update-history-wrap'),
];
foreach($langs as $lang=>$T){$checks["$lang translations include ajax feedback"]=isset($T['request_failed'],$T['select_shipment']);}
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name
";if(!$ok)$failed[]=$name;}
if($failed)exit(1);echo 'PASS '.count($checks).' alpha3 static checks'.PHP_EOL;
