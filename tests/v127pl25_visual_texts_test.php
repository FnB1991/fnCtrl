<?php
declare(strict_types=1);
// v1.2.7-pl25: no hard-coded English on user screens touched by the audit, review link/icon, spacing tokens.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$read=fn(string $p)=>(string)file_get_contents("$root/$p");
$new=$read('app/views/new.php');$index=$read('public/index.php');$form=$read('public/assets/shipment-form.js');$css=$read('public/assets/app.css');$render=$read('app/core/render.php');
foreach(['>Label preview<','>Live preview<','>Waiting for SH<',"'Customer name'",'Generated on save','data-preview-tab="label">Label<',"'Correct shipment '"] as $s)check("new.php no longer hard-codes $s",!str_contains($new,$s));
foreach(["page_header('CMR print preview')","page_header('Pallet label print preview')","page_header('Documents ready')",'Open CMR PDF</a>','Print at 100% / Actual size. Select the Zebra'] as $s)check("index.php no longer hard-codes $s",!str_contains($index,$s));
check('shipment-form.js takes the texts from the page',str_contains($form,'cfg.shManualRequired')&&str_contains($form,'cfg.customerPlaceholder')&&str_contains($new,'data-sh-manual-required=')&&str_contains($new,'data-customer-placeholder='));
check('New CMR page title is "New CMR" in every language',str_contains($new,"t('new_cmr')"));
$keys=['label_preview','live_preview','preview_tab_label','preview_waiting_sh','preview_customer_placeholder','preview_qr_on_save','cmr_print_preview','label_print_preview','label_print_instructions','documents_ready','documents_ready_text','open_cmr_pdf','open_labels_pdf','customer_review_status_auto_closed','correct_shipment_title','sh_manual_required'];
foreach(['en','pt','nl'] as $l){$L=require "$root/lang/$l.php";$miss=array_filter($keys,fn($k)=>trim((string)($L[$k]??''))==='');check("$l has all pl24 texts",!$miss);if($miss)echo '  '.implode(',',$miss)."\n";}
$pt=require "$root/lang/pt.php";check('PT texts are not the old upper-case or duplicated forms',$pt['label_preview']==='Prévia da etiqueta'&&$pt['sh_manual_required']==='SH manual necessário');
// v1.3.0-pl7: the review has no menu entry any more (lives inside Customers, admins only)
check('customer review has no own menu entry',!str_contains($render,"customers-review"));
check('Customers page links to the review with the open count',str_contains($read('app/views/customers.php'),"app_url('customers-review')")&&str_contains($read('app/views/customers.php'),"t('customer_review_open_count'"));
check('spacing tokens and button heights 36/44',str_contains($css,'--space-4:16px')&&str_contains($css,'--btn-h:36px')&&str_contains($css,'--btn-h-touch:44px'));
check('tablet shows 2 columns on the dashboard',str_contains($css,'@media(min-width:600px) and (max-width:899px){.dashboard-rankings{grid-template-columns:repeat(2,minmax(0,1fr))}'));
exit($fail===0?0:1);
