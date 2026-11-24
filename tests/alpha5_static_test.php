<?php
declare(strict_types=1);
$root=dirname(__DIR__);$fail=0;$pass=0;
function check5(string $name,bool $ok):void{global $fail,$pass;if($ok){echo "PASS $name\n";$pass++;}else{echo "FAIL $name\n";$fail++;}}
$read5=static fn($p)=>file_get_contents($root.'/'.$p);
$css=$read5('public/assets/app.css');$loading=$read5('app/views/loading.php');$js=$read5('public/assets/app.js');$ship=$read5('app/views/shipments.php');$hist=$read5('app/views/history.php');$new=$read5('app/views/new.php');$detail=$read5('app/views/detail.php');$docs=$read5('app/core/documents.php');$settings=$read5('app/views/settings.php');$install='';$customers=$read5('app/views/customers.php');$index=$read5('public/index.php');$dashboard=$read5('app/views/dashboard.php');
check5('[hidden] is globally hidden and first CSS rule',str_starts_with($css,'[hidden]{display:none!important}'));
// 2026-11-24 (issue #3): same count update as alpha4_static_test.php -- the batch-confirm dialog is a second,
// separate <dialog>, not a repurposing of the single-shipment one.
check5('loading dialogs: the single-shipment one and the new batch-confirm one, each exactly once',substr_count($loading,'<dialog')===2&&substr_count($loading,'id="loading-dialog"')===1&&substr_count($loading,'id="loading-batch-dialog"')===1);
check5('loading fields are in one full-width column',str_contains($css,'.loading-fields{display:grid;grid-template-columns:minmax(0,1fr)'));
check5('loading dialog title includes SH and customer',str_contains($read5('app/core/render.php'),'data-loading-title')&&str_contains($js,'dataset.loadingTitle'));
check5('loading Review and Confirm have correct visibility and styles',str_contains($loading,'id="loading-review-button"')&&str_contains($loading,'class="primary" id="loading-review-button"')&&str_contains($loading,'id="loading-confirm-button" hidden'));
check5('loading auto refresh uses formatted qty text',str_contains($index,"qty_text']=qty_label")&&str_contains($js,'x.qty_text')&&!str_contains($js,'x.ctn'));
// 2026-11-24 (issue #3): refresh is now paused while EITHER the single-shipment dialog or the new batch-confirm
// dialog is open -- the same guard, extended with an OR rather than replaced.
check5('refresh is paused while a dialog (single-shipment or batch-confirm) is open',str_contains($js,'if(dialog?.open)return')&&str_contains($js,"document.getElementById('loading-dialog')?.open||document.getElementById('loading-batch-dialog')?.open)return"));
check5('cancel summary uses customer placeholder',str_contains($ship,"t('confirm_cancel_details',['sh'=>'{sh}','customer'=>'{customer}'"));
check5('reprint has its own confirmation key',str_contains($ship,"t('confirm_reprint_details'"));
check5('history partial uses timeline rather than default technical table',str_contains($hist,'history-timeline')&&str_contains($hist,'history-event'));
check5('technical details are collapsed behind disclosure',str_contains($hist,'<details class="history-technical"'));
check5('timeline does not expose UUID/IP/source in default view',!str_contains(explode('<details class="history-technical"',$hist)[0],"<th><?=h(t('event_id'))?></th>")&&!str_contains(explode('<details class="history-technical"',$hist)[0],"<?=h(t('ip'))?>"));
check5('quantity helper replaces old ctn_label',str_contains($read5('app/core/helpers.php'),'function qty_label(int $n, ?string $lang = null)')&&!str_contains($read5('app/core/helpers.php'),'ctn_label'));
$legacyDisplay=false;foreach(['app','public','lang'] as $folder){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder));foreach($it as $f){if($f->isFile()&&str_contains((string)file_get_contents($f->getPathname()),'CTN')){$legacyDisplay=true;break 2;}}}
check5('no uppercase CTN display text remains in app/public/lang',!$legacyDisplay);
check5('new shipment label uses Quantity',str_contains($new,"t('qty')")&&str_contains($new,'TOTAL QUANTITY'));
check5('shipment list uses compact Pal. · Qty label',str_contains($ship,"t('pallets_qty_short')"));
check5('Dashboard recent shipments display localized quantity',str_contains($dashboard,'qty_label((int)$r[\'ctn\'])'));
check5('shipment CSV export includes localized Quantity column and values',str_contains($ship,"t('qty')")&&str_contains($ship,'qty_label((int)$r[\'ctn\'])')&&str_contains($ship,"'export'=>1"));
check5('label PDF uses English quantity header and plural',str_contains($docs,"'TOTAL QUANTITY'")&&str_contains($docs,"strtoupper(qty_label"));
check5('CMR PDF uses English carton wording',str_contains($docs,'\'g_u2\'=>((int)($s[\'ctn\'] ?? 0)===1?\'Carton\':\'Cartons\')'));
check5('settings no longer expose qty_unit and installer endpoint is removed',!str_contains($settings,'qty_unit')&&!is_file($root.'/public/install/index.php'));
check5('customer form has six fields in required order',preg_match('/company_label.*street_label.*postcode_city_label.*country_label.*iso_code.*status/s',$customers)===1);
check5('customer CSV includes optional VAT field and status',str_contains($customers,"['ID','Company Name','Street','Postcode - City','Country','ISO','VAT','Status','Verified At','Verified Source']"));
check5('customer status is editable and persisted',str_contains($customers,'name="active"')&&str_contains($customers,"'active'=>array_key_exists('status',\$x)"));
check5('customer fields normalize duplicate spaces',str_contains($customers,'clean_spaces('));
check5('country ISO auto-fill endpoint is permission protected',str_contains($index,'country-iso')&&str_contains($index,"require_perm('customers.view')"));
foreach(['en','pt','nl'] as $lang){$L=require $root.'/lang/'.$lang.'.php';check5("$lang quantity singular/plural",isset($L['qty_one'],$L['qty_other'],$L['qty'],$L['th_qty']));check5("$lang reprint summary translation",isset($L['confirm_reprint_details']));check5("$lang loading title and confirm translation",isset($L['load_dialog_title'],$L['confirm_loading']));}
echo "\n$pass passed, $fail failed\n";exit($fail?1:0);
