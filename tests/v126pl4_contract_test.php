<?php
declare(strict_types=1);
$root=dirname(__DIR__);$fail=[];$assert=static function(bool $ok,string $message)use(&$fail):void{if(!$ok)$fail[]=$message;};
$css=file_get_contents($root.'/public/assets/app.css');$js=file_get_contents($root.'/public/assets/shipments.js');$render=file_get_contents($root.'/app/core/render.php');$customers=file_get_contents($root.'/app/views/customers.php');$new=file_get_contents($root.'/app/views/new.php');$ship=file_get_contents($root.'/app/core/shipments.php');$helpers=file_get_contents($root.'/app/core/helpers.php');$verify=file_get_contents($root.'/app/core/customer_verification.php');
$assert(str_contains($css,'.shipment-more-menu{visibility:hidden}')&&str_contains($css,'.shipment-more-menu.is-positioned{visibility:visible}'),'portal menu visibility gate missing');
$assert(str_contains($js,"panel.classList.remove('is-positioned')")&&str_contains($js,"panel.classList.add('is-positioned')"),'portal menu is not hidden until positioned');
$assert(str_contains($js,"event.preventDefault();if(details.open)closeShipmentMenu(details);else openShipmentMenu(details)"),'summary click does not position before opening');
$assert(str_contains($customers,'id="customer-<?= (int)$r[\'id\'] ?>"'),'customer row anchor missing');
$assert(str_contains($ship,"array_key_exists('customer_vat_number',\$d)"),'correction overwrites VAT when field is absent');
$assert(str_contains($new,"t('customer_vat_optional')")&&strpos($new,"t('customer_vat_optional')")<strpos($new,"t('section_references')"),'VAT field is not in recipient section');
$assert(str_contains($new,"t('responsible_user')")&&!str_contains($new,'<section class="card responsible-section">'),'responsible section still nested in a card or wrong label');
$assert(str_contains($render,'mobile-language-segment')&&(str_contains($render,'aria-current=')||str_contains($render,'lang_link_attrs($code,$lang)'))&&str_contains($render,'mobile-more-icon'),'mobile More language segment/icons missing');
$assert(str_contains($css,'grid-template-columns:repeat(3,44px)')&&str_contains($css,'height:36px')&&str_contains($css,'min-height:48px'),'mobile More geometry missing');
$assert(str_contains($helpers,'$expiredLogin')&&str_contains($helpers,'!$expiredLogin'),'expired login URL can override persisted language');
$assert(!str_contains($verify,"customer_verify_no_result'); customer_verification_log_failure('OSM')"),'valid no-result OSM response is logged as technical failure');
foreach(['en','pt','nl'] as $lang){$s=file_get_contents($root.'/lang/'.$lang.'.php');$assert(str_contains($s,"'customer_vat_optional'"),'VAT translation missing '.$lang);$assert(str_contains($s,"'responsible_user'"),'responsible user translation missing '.$lang);}
if($fail){fwrite(STDERR,"FAIL\n - ".implode("\n - ",$fail)."\n");exit(1);}echo "PASS fnControl 1.2.6-pl4 contract\n";
