<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = [];
$assert = function ($ok, $m) use (&$fail) {
    if (!$ok) {
        $fail[] = $m;
    }
};
$ship = file_get_contents($root.'/app/core/shipments.php');
$new = file_get_contents($root.'/app/views/new.php');
$verify = file_get_contents($root.'/app/core/customer_verification.php');
$render = file_get_contents($root.'/app/core/render.php');
$login = file_get_contents($root.'/public/login.php');
$css = file_get_contents($root.'/public/assets/app.css');
$js = file_get_contents($root.'/public/assets/shipments.js');
$assert(src_has($ship, 'customer_insert_from_shipment') && src_has($ship, "created automatically by SH "), 'automatic customer creation/provenance missing');
$assert(src_has($ship, 'Customer updated (correction of SH '), 'correction provenance update missing');
$assert(src_has($ship, "SELECT COUNT(*) FROM shipments WHERE customer_id=? AND sh<>?"), 'shared customer protection missing');
$assert(!preg_match('/name=["\']save_customer["\']/', $new), 'save_customer checkbox/field remains');
$assert(src_has($new, 'name="customer_verify_check"') && src_has($new, 'id="customer-match"'), 'pre-CMR verification flow missing'); // 2.5.0: the check runs beside the fields, before saving
$assert(src_has($verify, "'source'=>\$verificationSource") && src_has($verify, "'osm-street'"), 'street-level verification source missing');
$assert(src_has($verify, 'customer_split_street_number') && src_has($verify, 'customer_compose_street'), 'house number parser missing');
$assert(src_has($render, 'class="skip-link"') && src_has($render, 'id="main"') && src_has($login, 'class="skip-link"'), 'skip link missing');
foreach (['#D5DEE7','#AFC0CF','#9FB0C1','#087F8C','#8A97A5','#B7DCD8','.shipment-more[open]{z-index:1000}'] as $needle) {
    $assert(src_has($css, $needle), 'accessibility CSS missing '.$needle);
}
foreach (['pointerleave','400','ArrowDown','ArrowUp','requestAnimationFrame(()=>first.focus())'] as $needle) {
    $assert(src_has($js, $needle), 'shipment menu interaction missing '.$needle);
}
foreach (['en','pt','nl'] as $lang) {
    $s = file_get_contents($root.'/lang/'.$lang.'.php');
    $assert(src_has($s, 'skip_to_content'), 'skip link translation missing '.$lang);
    $assert(src_has($s, 'customer_auto_saved'), 'automatic customer confirmation missing '.$lang);
}
$manifest = json_decode(file_get_contents($root.'/public/site.webmanifest'), true);
$assert(($manifest['name'] ?? '') === 'fnCtrl', 'PWA name changed'); // 2.2.0: brand renamed from fnControl to fnCtrl
if ($fail) {
    fwrite(STDERR,"FAIL\n - ".implode("\n - ",$fail)."\n");
    exit(1);
}echo "PASS fnControl 1.2.6-pl3 contract\n";
