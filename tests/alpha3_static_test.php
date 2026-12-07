<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$ship = file_get_contents($root.'/app/views/shipments.php');
$new = file_get_contents($root.'/app/views/new.php');
$history = file_get_contents($root.'/app/views/history.php');
$shipJs = file_get_contents($root.'/public/assets/shipments.js');
$formJs = file_get_contents($root.'/public/assets/shipment-form.js');
$core = file_get_contents($root.'/app/core/shipments.php');
$index = file_get_contents($root.'/public/index.php');
$settings = file_get_contents($root.'/app/views/settings.php');
$pageSetup = file_get_contents($root.'/app/views/page-setup.php');
$updates = file_get_contents($root.'/app/views/system-update.php');
$langs = [];
foreach (['en','pt','nl'] as $lang) {
    $langs[$lang] = require $root.'/lang/'.$lang.'.php';
}
$rowLoop = src_pos($ship, 'foreach($rows as $r)');
$rowEnd = $rowLoop === false ? false : src_pos($ship, '<?php endforeach;?>', $rowLoop);
$firstDialog = src_pos($ship, '<dialog ');
$checks = [
 'one shared native dialog per shipment action type' => src_count($ship, '<dialog ') === 4,
 'shipments list retains search and data table' => src_has($ship, 'class="searchbar"') && src_has($ship, 'class="grid shipments-table"') && src_has($ship, 'foreach($rows as $r)'),
 'shared dialogs are outside the shipment row loop' => $rowEnd !== false && $firstDialog !== false && $firstDialog > $rowEnd,
 'no iframe in shipment actions' => !str_contains(strtolower($ship), '<iframe'),
 'no modal iframe URLs' => !str_contains($ship, 'modal=1') && !str_contains($new, 'modal=1') && !str_contains($history, 'modal=1'),
 'history loaded on demand by fetch' => src_has($shipJs, "loadPartial(button.dataset.url,document.getElementById('shipment-history-content'))") && src_has($history, "\$_GET['partial']"),
 'correction form loaded on demand by fetch' => src_has($shipJs, "loadPartial(button.dataset.url,document.getElementById('shipment-correct-content'))") && src_has($new, "\$_GET['partial']"),
 'partial history retains server permission' => src_has($history, "require_perm('history.view')"),
 'partial correction retains server permission' => src_has($new, "require_perm(\$edit!==''?'shipments.correct':'shipments.create')"),
 'partial correction retains CSRF' => src_has($new, 'csrf_field()') && src_has($new, 'csrf_check()'),
 'partial mode skips page chrome' => src_has($new, 'if(!$partial)page_header') && src_has($new, 'if($partial):?></div><?php else:') && src_has($history, 'if(!$partial)page_header'),
 'correction refused when nothing changed (2.2.2: no reason field any more)' => src_has($core, "t('err_correction_no_changes')") && !str_contains($core, 'correction_reason'),
 'reprint reason server validation 3..500' => src_has($ship, 'mb_strlen($reason)<3||mb_strlen($reason)>500'),
 'cancel action uses cancel_shipment' => src_has($ship, 'cancel_shipment($sh,$reason)'),
 'successful actions reload list after closing dialog' => src_has($shipJs, 'close(dialog);') && src_has($shipJs, 'window.location.reload()'),
 'validation errors stay in open action dialog' => src_has($shipJs, 'error.textContent=err.message;') && src_has($shipJs, 'error.hidden=false;'),
 'correction success reloads list' => src_has($formJs, 'window.location.reload()'),
 'inline loading form removed from shipments' => !str_contains($ship, 'name="loaded_carrier"'),
 'goods label translated' => src_has($new, "t('goods')"),
 'CMR background section translated in Page setup' => src_has($pageSetup, "t('cmr_preview_background')"),
 'CMR default uses nonuniform form geometry' => src_has($new, 'rect x="5" y="10" width="104" height="29"'),
 'CMR instructions not duplicated' => src_has($formJs, 'keepdry:()=>form.elements.instructions.value.split') && src_has($formJs, 'i13_1:()=>form.elements.instructions.value.split'),
 'updates table scroll wrapper' => src_has($updates, 'update-history-wrap'),
];
foreach ($langs as $lang => $T) {
    $checks["$lang translations include ajax feedback"] = isset($T['request_failed'],$T['select_shipment']);
}
$failed = [];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL')." $name
";
    if (!$ok) {
        $failed[] = $name;
    }
}
if ($failed) {
    exit(1);
}echo 'PASS '.count($checks).' alpha3 static checks'.PHP_EOL;
