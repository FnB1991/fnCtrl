<?php
declare(strict_types=1);$root=dirname(__DIR__);$fail=[];$assert=function($ok,$m)use(&$fail){if(!$ok)$fail[]=$m;};
$ship=file_get_contents($root.'/app/core/shipments.php');$new=file_get_contents($root.'/app/views/new.php');$verify=file_get_contents($root.'/app/core/customer_verification.php');$render=file_get_contents($root.'/app/core/render.php');$login=file_get_contents($root.'/public/login.php');$css=file_get_contents($root.'/public/assets/app.css');$js=file_get_contents($root.'/public/assets/shipments.js');
$assert(str_contains($ship,'customer_insert_from_shipment')&&str_contains($ship,"created automatically by SH "),'automatic customer creation/provenance missing');
$assert(str_contains($ship,'Customer updated (correction of SH '),'correction provenance update missing');
$assert(str_contains($ship,"SELECT COUNT(*) FROM shipments WHERE customer_id=? AND sh<>?"),'shared customer protection missing');
$assert(!preg_match('/name=["\']save_customer["\']/', $new),'save_customer checkbox/field remains');
$assert(str_contains($new,'name="customer_verify_check"')&&str_contains($new,'id="customer-match"'),'pre-CMR verification flow missing'); // 2.5.0: the check runs beside the fields, before saving
$assert(str_contains($verify,"'source'=>\$verificationSource")&&str_contains($verify,"'osm-street'"),'street-level verification source missing');
$assert(str_contains($verify,'customer_split_street_number')&&str_contains($verify,'customer_compose_street'),'house number parser missing');
$assert(str_contains($render,'class="skip-link"')&&str_contains($render,'id="main"')&&str_contains($login,'class="skip-link"'),'skip link missing');
foreach(['#D5DEE7','#AFC0CF','#9FB0C1','#087F8C','#8A97A5','#B7DCD8','.shipment-more[open]{z-index:1000}'] as $needle)$assert(str_contains($css,$needle),'accessibility CSS missing '.$needle);
foreach(['pointerleave','400','ArrowDown','ArrowUp','requestAnimationFrame(()=>first.focus())'] as $needle)$assert(str_contains($js,$needle),'shipment menu interaction missing '.$needle);
foreach(['en','pt','nl'] as $lang){$s=file_get_contents($root.'/lang/'.$lang.'.php');$assert(str_contains($s,'skip_to_content'),'skip link translation missing '.$lang);$assert(str_contains($s,'customer_auto_saved'),'automatic customer confirmation missing '.$lang);}
$manifest=json_decode(file_get_contents($root.'/public/site.webmanifest'),true);$assert(($manifest['name']??'')==='fnCtrl','PWA name changed'); // 2.2.0: brand renamed from fnControl to fnCtrl
if($fail){fwrite(STDERR,"FAIL\n - ".implode("\n - ",$fail)."\n");exit(1);}echo "PASS fnControl 1.2.6-pl3 contract\n";
