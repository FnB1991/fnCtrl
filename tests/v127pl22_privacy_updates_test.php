<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl22: privacy page, 2FA "remember" opt-in, real 404 for unknown paths, PNG/JPEG-only logo and optional
// signed update packages (real update_manifest() against real zips).
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$read = fn (string $p) => (string)src_file("$root/$p");

// --- privacy page + translations ---
$keys = ['privacy','privacy_title','privacy_intro','privacy_data_h','privacy_data_account','privacy_data_history','privacy_data_logins','privacy_data_business','privacy_purpose_h','privacy_purpose','privacy_cookies_h','privacy_cookies','privacy_services_h','privacy_services','privacy_rights_h','privacy_rights','privacy_back','totp_remember_hint','admin_2fa_required_label','admin_2fa_required_message','admin_2fa_cannot_disable','err_update_unsigned','err_update_signature_invalid','err_update_signature_key','err_update_signature_unavailable','update_signing_on','update_signing_off','admin_2fa_unavailable','totp_key_unavailable_login'];
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $missing = array_filter($keys, fn ($k) => trim((string)($L[$k] ?? '')) === '');
    check("$l has all pl22 texts", !$missing);
    if ($missing) {
        echo '  missing: '.implode(',', $missing)."\n";
    }
}
$privacy = $read('public/privacy.php');
foreach ($keys as $k) {
    if (str_starts_with($k, 'privacy_') && !str_ends_with($k, '_h') && $k !== 'privacy_back' && $k !== 'privacy_title' && !src_has($privacy, "t('$k')") && !src_has($privacy, "t('$k',")) {
        check("privacy page shows $k", false);
    }
}
check('privacy page is public (no require_login) and has lang/hreflang links', !str_contains($privacy, 'require_login') && (src_has($privacy, 'hreflang=') || src_has($privacy, 'lang_link_attrs(')));
// 2.3.0 (S1): the IP is shortened before it is stored (the old 90-day removal text was wrong)
check('privacy page says the IP is shortened before storage, no 90-day claim', (function () use ($root) {
    foreach (['en','pt','nl'] as $l) {
        $L = require "$root/lang/$l.php";
        if (src_has($L['privacy_data_history'], '90')) {
            return false;
        }
    }return true;
})());
check('VIES: only country code and VAT number are sent (all languages)', (function () use ($root) {
    foreach (['en','pt','nl'] as $l) {
        $L = require "$root/lang/$l.php";
        if (!src_has($L['privacy_services'], 'VIES') || !preg_match('/(VAT|IVA|btw)/', $L['privacy_services'])) {
            return false;
        }
    }return true;
})() && src_has($read('app/core/customer_verification.php'), '/vat/\'.rawurlencode($number)'));
check('login footer links to privacy', src_has($read('public/login.php'), 'href="privacy.php"'));
check('app footer links to privacy', src_has($read('app/core/render.php'), 'href="privacy.php"'));
$login = $read('public/login.php');
check('"remember this computer" is opt-in (not checked)', preg_match('/name="remember_device"[^>]*>/', $login, $m) === 1 && !str_contains($m[0], 'checked'));
check('remember hint is linked with aria-describedby', src_has($login, 'aria-describedby="totp-remember-hint"') && src_has($login, 'id="totp-remember-hint"'));

// --- real 404 for unknown paths ---
$T = [];
require_once "$root/app/core/helpers.php";
require_once "$root/app/core/render.php";
$cases = [
 ['/','/index.php',true],['/index.php','/index.php',true],['/?p=shipments','/index.php',true],['/index.php?p=loading&sh=1','/index.php',true],
 ['/wp-login.php','/index.php',false],['/.env','/index.php',false],['/admin/','/index.php',false],['/index.php/foo','/index.php',false],['/shipments','/index.php',false],
 ['/app/','/app/index.php',true],['/app/index.php?p=x','/app/index.php',true],['/app/other','/app/index.php',false],
];
foreach ($cases as [$uri,$script,$want]) {
    check("front controller $uri => ".($want ? 'app' : '404'), fn_request_path_is_front_controller($uri, $script) === $want);
}
$index = $read('public/index.php');
// TST-01: checked by request in tests/front_controller_behaviour_test.php (unknown paths answer 404 before routing)

// --- logo upload ---
$settings = $read('app/views/settings.php');
check('logo upload no longer accepts SVG', !str_contains($settings, "'image/svg+xml'=>'svg'") && src_has($settings, 'accept="image/png,image/jpeg">'));
check('logo upload checks the image really decodes', src_has($settings, 'getimagesize(to_str($f[\'tmp_name\']))'));

// --- signed updates: moved to tests/v140pl6_update_signing_test.php (needs its own process: product.php keys) ---
check('config.sample.php documents the optional update key', src_has($read('config.sample.php'), "'updates'"));
exit($fail === 0 ? 0 : 1);
