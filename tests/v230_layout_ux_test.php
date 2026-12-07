<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.3.0 layout and UX (2.2.2 audit D3-D5, D7-D11, bug 8; 2.2.3 analysis U1-U3, U5, U6).
 * Static checks on views/CSS/JS plus the behaviour of login_return_target() (U3: never redirects off-site).
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
$read = static fn (string $p): string => (string)file_get_contents($root . '/' . $p);
$css = $read('public/assets/app.css');
$light = substr($css, 0, (int)src_pos($css, '/* 1.7.0 DM-2 dark theme: BEGIN.'));
$js = $read('public/assets/app.js');
$render = $read('app/core/render.php');

check('D3/U1 compact shipment cards from 600px to the table', src_has($light, '@media(min-width:600px) and (max-width:1100px)') && src_has($light, "grid-template-areas:'sh customer customer status'"));
check('D3 Outbound/Customers/Carriers grid from 600px', src_has($light, '@media(min-width:600px) and (max-width:899px)') && src_has($light, '.customers-table tbody,.carriers-table tbody{display:grid'));
check('D4 theme switch moves into the More sheet on phones', src_has($render, 'mobile-sheet-theme') && src_has($light, '.topbar .topbar-theme{display:none}') && src_has($js, "document.querySelectorAll('.theme-switch')"));
check('D5 Rev beside the SH', src_has($read('app/views/shipments.php'), '<span class="sh-cell">') && !str_contains($read('app/views/shipments.php'), '</a><br><span class="muted shipment-revision">'));
$detail = $read('app/views/detail.php');
check('D7 detail cancel uses a dialog', src_has($detail, 'data-open-dialog="detail-cancel-dialog"') && src_has($detail, '<dialog class="shipment-dialog" id="detail-cancel-dialog"') && src_has($js, '[data-open-dialog]'));
check('D8 pallet status Scanned / Not scanned with display names', src_has($detail, "t('pallet_scanned')") && src_has($detail, "t('pallet_not_scanned')") && src_has($detail, "display_user_identity((string)\$pr['scanned_by'])"));
$users = $read('app/views/users.php');
check('D9 user list before rules and failed sign-ins', src_pos($users, 'users-table-wrap') < src_pos($users, 'card user-rules'));
$T = require $root . '/lang/en.php';
check('D9 heading says failed sign-in attempts', $T['login_unblock_title'] === 'Recent failed sign-in attempts');
check('D10 top actions stay right-aligned', src_has($light, '.top-actions{margin-left:auto}'));
check('D11 sidebar ghost buttons and labelled 2FA key', src_has($light, '.sideuser .logout-button,.sideuser-pw{background:transparent!important') && src_has($render, 'class="sideuser-pw" href="\'.h(app_url(\'password\')).\'" title="\'.h(t(\'change_password\')).\'" aria-label='));
check('bug 8 required text for admins, server terminal', src_has($read('app/views/password.php'), "'totp_required_description':'totp_optional_description'") && !preg_grep('/VM.?terminal|terminal da VM/i', [$read('lang/en.php') . $read('lang/pt.php') . $read('lang/nl.php')]));
$pt = $read('app/core/planned_transport.php');
check('U2 Outbound capped with search and count', src_has($pt, 'const FN_OUTBOUND_LIMIT = 300;') && src_has($pt, 'LIMIT ".$limit') && src_has($read('app/views/loading.php'), "t('loading_cap_note'") && src_has($js, "&q='+encodeURIComponent(lq)"));
check('U5 History filters collapsible', src_has($read('app/views/history.php'), 'class="filter-disclosure"') && src_has($js, 'data-collapse-mobile'));
check('U6 Outbound checkboxes and filter name labelled', src_has($read('app/views/loading.php'), "aria-label=\"<?=h(t('js_select_shipment')") && src_has($js, "cb.setAttribute('aria-label'") && src_has($read('app/views/reports.php'), 'name="filter_name" maxlength="80" placeholder="<?=h(t(\'report_filter_name_placeholder\'))?>" aria-label='));

// U3: return to the page after signing in; the target is always a relative index.php link
function setting(string $k, string $d = ''): string
{
    return $d;
}
require $root . '/app/core/auth.php';
check('U3 keeps a normal page', login_return_target('index.php?p=detail&sh=NL2612-0001') === 'index.php?p=detail&sh=NL2612-0001');
foreach (['https://evil.example/', '//evil.example', 'index.php/../x', "index.php?p=x\r\nLocation: x", 'login.php', 'index.php?p=session-status', 'index.php?p=loading-data&auto=1', 'javascript:alert(1)'] as $bad) {
    check('U3 refuses ' . json_encode($bad), login_return_target($bad) === 'index.php');
}
$login = $read('public/login.php');
check('U3 login stores next and returns after password and 2FA', src_count($login, '$afterLogin()') === 2 && src_has($login, "\$_SESSION['login_next']=\$nextTarget"));
exit($fail ? 1 : 0);
