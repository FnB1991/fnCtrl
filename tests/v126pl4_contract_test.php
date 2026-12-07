<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = [];
$assert = static function (bool $ok, string $message) use (&$fail): void {
    if (!$ok) {
        $fail[] = $message;
    }
};
$css = file_get_contents($root.'/public/assets/app.css');
$js = file_get_contents($root.'/public/assets/shipments.js');
$render = file_get_contents($root.'/app/core/render.php');
$customers = file_get_contents($root.'/app/views/customers.php');
$new = file_get_contents($root.'/app/views/new.php');
$ship = file_get_contents($root.'/app/core/shipments.php');
$helpers = file_get_contents($root.'/app/core/helpers.php');
$verify = file_get_contents($root.'/app/core/customer_verification.php');
$assert(src_has($css, '.shipment-more-menu{visibility:hidden}') && src_has($css, '.shipment-more-menu.is-positioned{visibility:visible}'), 'portal menu visibility gate missing');
$assert(src_has($js, "panel.classList.remove('is-positioned')") && src_has($js, "panel.classList.add('is-positioned')"), 'portal menu is not hidden until positioned');
$assert(src_has($js, "event.preventDefault();if(details.open)closeShipmentMenu(details);else openShipmentMenu(details)"), 'summary click does not position before opening');
$assert(src_has($customers, 'id="customer-<?= (int)$r[\'id\'] ?>"'), 'customer row anchor missing');
$assert(src_has($ship, "array_key_exists('customer_vat_number',\$d)"), 'correction overwrites VAT when field is absent');
$assert(src_has($new, "t('customer_vat_optional')") && src_pos($new, "t('customer_vat_optional')") < src_pos($new, "t('section_references')"), 'VAT field is not in recipient section');
$assert(src_has($new, "t('responsible_user')") && !str_contains($new, '<section class="card responsible-section">'), 'responsible section still nested in a card or wrong label');
$assert(src_has($render, 'mobile-language-segment') && (src_has($render, 'aria-current=') || src_has($render, 'lang_link_attrs($code,$lang)')) && src_has($render, 'mobile-more-icon'), 'mobile More language segment/icons missing');
$assert(src_has($css, 'grid-template-columns:repeat(3,44px)') && src_has($css, 'height:36px') && src_has($css, 'min-height:48px'), 'mobile More geometry missing');
$assert(src_has($helpers, '$expiredLogin') && src_has($helpers, '!$expiredLogin'), 'expired login URL can override persisted language');
$assert(!str_contains($verify, "customer_verify_no_result'); customer_verification_log_failure('OSM')"), 'valid no-result OSM response is logged as technical failure');
foreach (['en','pt','nl'] as $lang) {
    $s = file_get_contents($root.'/lang/'.$lang.'.php');
    $assert(src_has($s, "'customer_vat_optional'"), 'VAT translation missing '.$lang);
    $assert(src_has($s, "'responsible_user'"), 'responsible user translation missing '.$lang);
}
if ($fail) {
    fwrite(STDERR,"FAIL\n - ".implode("\n - ",$fail)."\n");
    exit(1);
}echo "PASS fnControl 1.2.6-pl4 contract\n";
