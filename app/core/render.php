<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/settings_values.php';
require_once __DIR__ . '/routes.php';
require_once __DIR__ . '/license.php'; // v1.4.0-pl6
require_once __DIR__.'/lang_links.php';
/**
 * Tag for a small, synchronous, same-origin script printed before the stylesheet link so the dark/light theme is
 * applied to the html element before first paint (no flash of the wrong theme). It must be an external file, not
 * an inline script block: the CSP here is script-src 'self' with no 'unsafe-inline' and no nonce (see
 * pl6_static_test.php and SECURITY.md), so the logic lives in assets/theme-init.js and this just tags it in, no
 * "defer"/"async" (it has to run before the stylesheet, not after). The script reads the per-browser choice from
 * ('fnctrl-theme': 'light'|'dark'|'auto', default 'auto'); 'auto' follows prefers-color-scheme. This is a
 * per-browser preference, not a per-account one (nothing is sent to or read from the server here), matching
 * how most installs are used (shared warehouse terminals, personal laptops) without a database change.
 */
function theme_init_script(): string
{
    return '<script src="'.h(asset_url('assets/theme-init.js')).'"></script>';
}
function page_header(string $title): void
{
    $u = current_user();
    $lang = current_lang();
    $messages = flashes();
    require_once __DIR__ . '/product.php';
    $appName = product_name();
    /* fixed by the author, never a setting */$systemLogo = setting('system_logo_path', '');
    $brandSrc = $systemLogo !== '' ? 'image.php?name='.rawurlencode(basename($systemLogo)) : asset_url('assets/img/brand/fnctrl-mark-light.svg');
    // nav order is Dashboard, Analytics, New CMR, Shipments, Outbound, Customers, Carriers -- Analytics
    // (route 'reports') moves here from the ADMIN section. 'loading' keeps its original route/permission
    // (loading.view); only its nav/page label changes to "Outbound" (lang key nav_outbound).
    $main = ['dashboard' => 'dashboard','reports' => 'admin_reports','new' => 'new_cmr','shipments' => 'shipments','loading' => 'nav_outbound','customers' => 'customers','carriers' => 'carriers'];
    $homeRoute = can('dashboard.view') ? 'dashboard' : (can('shipments.view') ? 'shipments' : (can('loading.view') ? 'loading' : 'dashboard'));
    // ADMIN is now just 4 links. Licence/Updates/Database/Integrity (and the Company/Reference
    // Format/System sections already inside settings.php) are reached as tabs from General Settings
    // (route 'settings') instead of each having their own sidebar entry -- see admin_fnctrl_tabs().
    $admin = ['settings' => 'admin_general_settings','users' => 'admin_users','page-setup' => 'admin_page_setup','history' => 'admin_history'];
    $icons = ['dashboard' => 'grid-2x2','new' => 'plus-square','shipments' => 'package','loading' => 'dispatch','customers' => 'building-2','carriers' => 'truck','users' => 'users','settings' => 'settings','update-database' => 'database','page-setup' => 'ruler','history' => 'history','reports' => 'bar-chart','system-update' => 'refresh','integrity' => 'shield-check','license' => 'key'];
    [$idleSeconds,$maxSeconds] = session_limits();
    $lastActivity = to_int($_SESSION['last_activity'] ?? time());
    $loginAt = to_int($_SESSION['login_at'] ?? time());
    $csrf = csrf_token();
    echo '<!doctype html><html lang="'.h($lang).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).' · fnCtrl'.'</title><link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="alternate icon" href="favicon.ico"><link rel="apple-touch-icon" href="'.h(asset_url('assets/img/brand/apple-touch-icon.png')).'"><link rel="manifest" href="site.webmanifest"><meta name="theme-color" content="#14263D">'.theme_init_script().'<link rel="preload" href="'.h('assets/fonts/Inter-Variable.woff2').'" as="font" type="font/woff2" crossorigin><link rel="stylesheet" href="'.h(asset_url('assets/app.css')).'"></head><body data-pwa="'.(setting('pwa_enabled', '0') === '1' ? '1' : '0').'"'.(is_string($_SESSION['lang_save'] ?? null) ? ' data-lang-save="'.h($_SESSION['lang_save']).'"' : '').' data-search-key="'.h(substr(hash_hmac('sha256', 'recent-searches|'.to_int(current_user()['id'] ?? 0), to_str(config_value('app', 'app_secret') ?? '')), 0, 16)).'" data-loading-scan-label="'.h(t('scan_pallets')).'" data-loading-start-label="'.h(t('loading_start')).'" data-required-hint="'.h(t('required_fields_hint')).'" data-field-error-prefix="'.h(t('field_error_prefix')).'" data-session-idle="'.$idleSeconds.'" data-session-max="'.$maxSeconds.'" data-session-last="'.$lastActivity.'" data-session-login="'.$loginAt.'" data-session-csrf="'.h($csrf).'" data-loading-empty="'.h(t('no_pending_shipments')).'" data-loading-customer="'.h(t('th_customer')).'" data-loading-pallets="'.h(t('th_pallets')).'" data-loading-qty="'.h(t('qty')).'" data-loading-actual-carrier="'.h(t('loading_carrier')).'" data-loading-planned-pickup="'.h(t('loading_planned_pickup')).'" data-loading-to-define="'.h(t('to_define')).'" data-loading-carrier-required="'.h(t('err_actual_carrier')).'" data-loading-button="'.h(t('load_shipment')).'" data-loading-title="'.h(t('load_dialog_title', ['sh' => '{sh}','customer' => '{customer}'])).'" data-loading-confirm="'.h(t('confirm_loading')).'" data-loading-can-confirm="'.(can('loading.confirm') ? '1' : '0').'" data-loading-batch-select="'.h(t('loading_batch_select')).'" data-loading-batch-no-pallets="'.h(t('loading_batch_no_pallets')).'" data-loading-batch-scanned-of="'.h(t('loading_batch_scanned_of', ['done' => '{done}','total' => '{total}'])).'" data-loading-batch-bar-count="'.h(t('loading_batch_bar_count', ['n' => '{n}'])).'" data-loading-batch-dialog-title="'.h(t('loading_batch_dialog_title', ['n' => '{n}'])).'">';
    // the texts scripts need, in the page language (read by window.fnI18n in the scripts; a JSON data block is not executed, so the CSP allows it)
    $jsTexts = [];
    foreach (['js_actual_carrier_required','js_sh_enter_reference','js_select_shipment','js_cancel','js_carrier','js_complete','js_confirm','js_confirm_loading_n','js_correct','js_customer','js_customer_name','js_failed','js_generating','js_history','js_load_title','js_loading','js_mark_loaded_failed','js_mark_loaded_failed_n','js_no_pallets','js_no_pending','js_pallets','js_pause','js_paused','js_planned_pickup','js_processed','js_quantity','js_reference','js_reference_n','js_remove_reference','js_request_failed','js_resume','js_review','js_save_correction_failed','js_save_loading_failed','js_select','js_sh_manual_required','js_start','js_to_define','js_unexpected_response','js_validate_correction_failed','js_verification_failed','js_verified'] as $jsKey) {
        $jsTexts[$jsKey] = t($jsKey);
    }
    echo '<script type="application/json" id="fn-i18n">'.json_encode($jsTexts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).'</script>';
    echo '<a class="skip-link" href="#main">'.h(t('skip_to_content')).'</a>';
    if ($u) {
        echo '<aside class="sidebar"><a class="sidebrand" href="'.h(app_url($homeRoute)).'"><img src="'.h($brandSrc).'" alt="fnCtrl"><span class="brand-lockup" aria-hidden="true"><b><span>fn</span><em>Ctrl</em></b><small>Precision in Every Operation.</small></span></a><nav class="sidenav" aria-label="'.h(t('main_navigation')).'">';
        foreach ($main as $p => $key) {
            $perm = fn_route_permission($p);
            if ($perm !== null && can($perm)) {
                echo '<a class="'.((($_GET['p'] ?? 'dashboard') === $p) ? 'active' : '').'" href="'.h(app_url($p)).'" title="'.h(t($key)).'" aria-label="'.h(t($key)).'"><span class="ico" aria-hidden="true">'.nav_icon($icons[$p]).'</span><span>'.h(t($key)).'</span></a>';
            }
        }
        // Check customers lives inside the Customers page (admins only), no own menu entry

        // 'settings' is now the single "General Settings" entry point for the whole fnCtrl tab group
        // (Company/Reference Format/System live inside settings.php itself; Licence/Updates/Database/Integrity
        // are their own routes reached as tabs -- see admin_fnctrl_tabs()). It shows if the user can reach ANY
        // of those routes, and stays highlighted "active" on all of them, not just on ?p=settings itself.
        $fnctrlRoutes = ['settings','license','email-settings','api-settings','update-database','system-update','integrity','system-health'];
        $admPerms = ['users' => 'admin.users','settings' => can('admin.settings') || can('admin.database') || can('admin.updates') || can('admin.integrity'),'page-setup' => 'admin.page_setup','history' => 'history.view'];
        foreach ($admin as $p => $key) {
            $permOrBool = $admPerms[$p];
            $allowed = is_bool($permOrBool) ? $permOrBool : can($permOrBool);
            if ($allowed) {
                if (!isset($adminStarted)) {
                    echo '<div class="navsection">'.h(t('admin_section')).'</div>';
                    $adminStarted = true;
                }$isActive = $p === 'settings' ? in_array(($_GET['p'] ?? ''), $fnctrlRoutes, true) : (($_GET['p'] ?? '') === $p);
                echo '<a class="'.($isActive ? 'active' : '').'" href="'.h(app_url($p === 'settings' ? admin_settings_entry_route() : $p)).'" title="'.h(t($key)).'" aria-label="'.h(t($key)).'"><span class="ico" aria-hidden="true">'.nav_icon($icons[$p]).'</span><span>'.h(t($key)).'</span></a>';
            }
        }
        // this is now the ONE place for user identity + account actions (change password, logout) --
        // the topbar no longer has its own separate "name ▾" dropdown duplicating it (see top-actions below).
        echo '</nav><div class="sideuser"><span class="avatar">'.h(avatar_initial(to_str($u['display_name']))).'</span><span><b>'.h($u['display_name']).'</b><small>'.h(role_label(to_str($u['role']))).'</small></span><a class="sideuser-pw" href="'.h(app_url('password')).'" title="'.h(t('change_password')).'" aria-label="'.h(t('change_password')).'">'.nav_icon('key').'</a><form method="post" action="logout.php">'.csrf_field().'<button class="logout-button" title="'.h(t('logout')).'" aria-label="'.h(t('logout')).'">'.nav_icon('logout').'</button></form></div></aside>';
        echo '<div class="app-shell"><header class="topbar"><a class="mobile-brand" href="'.h(app_url($homeRoute)).'">'.($systemLogo !== '' ? '<img src="'.h($brandSrc).'" alt="">' : render_mobile_brand_mark()).'<b>fnCtrl</b></a>'.((can('shipments.view') || can('customers.view') || can('carriers.view')) ? '<form class="global-search" method="get" action="index.php" autocomplete="off"><input type="hidden" name="p" value="search"><span aria-hidden="true">⌕</span><input id="global-search-input" name="q" placeholder="'.h(t('global_search')).'" data-placeholder-short="'.h(t('global_search_short')).'" aria-label="'.h(t('global_search')).'"><div class="global-search-recent" id="global-search-recent" role="group" aria-label="'.h(t('search_recent')).'" hidden></div></form>' : '').'<div class="top-actions"><div class="theme-switch topbar-theme" id="theme-switch" role="group" aria-label="'.h(t('theme_label')).'" title="'.h(t('theme_help')).'"><button type="button" class="theme-option" data-theme-choice="light" aria-pressed="false" aria-label="'.h(t('theme_light')).'" title="'.h(t('theme_light')).'">'.nav_icon('sun').'</button><button type="button" class="theme-option" data-theme-choice="dark" aria-pressed="false" aria-label="'.h(t('theme_dark')).'" title="'.h(t('theme_dark')).'">'.nav_icon('moon').'</button><button type="button" class="theme-option" data-theme-choice="auto" aria-pressed="false" aria-label="'.h(t('theme_auto')).'" title="'.h(t('theme_auto')).'">'.nav_icon('monitor').'</button></div><details class="profile-menu"><summary class="profile-link"><span class="sr-only">'.h(t('language')).': </span>'.h(strtoupper($lang)).'<span aria-hidden="true"> ▾</span></summary><nav class="langs profile-dropdown" aria-label="'.h(t('language')).'">'.implode('', array_map(static fn ($code) => '<a class="'.($lang === $code ? 'active' : '').'"'.lang_link_attrs($code, $lang).' href="?p='.h($_GET['p'] ?? 'dashboard').'&lang='.$code.'">'.strtoupper($code).'</a>', ['en','pt','nl'])).'</nav></details></div></header><main id="main"><div class="page-heading"><h1>'.h($title).'</h1>'.((($_GET['p'] ?? 'dashboard') === 'shipments') && can('shipments.create') ? '<div class="page-heading-actions">'.incoming_orders_link().'<a class="btn primary" href="'.h(app_url('new')).'">＋ '.h(t('new_cmr')).'</a></div>' : '').'</div>';
    } else {
        echo '<main id="main" class="standalone"><h1>'.h($title).'</h1>';
    }
    echo license_banner_html($u); // v1.4.0-pl6
    foreach ($messages as [$type,$msg]) {
        echo '<div class="alert '.h($type).'" role="'.($type === 'error' ? 'alert' : 'status').'">'.h($msg).'</div>';
    }
}
/** 2.8.0: the "Incoming orders" button on the Shipments page, when the API is on or orders are waiting */
function incoming_orders_link(): string
{
    try {
        $n = api_inbound_count_open();
        if ($n === 0 && !api_enabled()) {
            return '';
        }
    } catch (Throwable $e) {
        return '';
    }
    return '<a class="btn btn-secondary" href="'.h(app_url('incoming-orders')).'">'.h(t('incoming_orders')).($n > 0 ? ' <span class="badge-count">'.$n.'</span>' : '').'</a>';
}
function nav_icon(string $name): string
{
    $paths = ['bar-chart' => '<path d="M3 3v18h18"/><rect x="7" y="13" width="3" height="5" rx="1"/><rect x="13" y="9" width="3" height="9" rx="1"/><rect x="18" y="5" width="3" height="13" rx="1"/>','clipboard-check' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>','ruler' => '<path d="M4 20 20 4l-3-3L1 17l3 3ZM7 17l-2-2m6-1-2-2m6-1-2-2m6-1-2-2"/>','grid-2x2' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>','plus-square' => '<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M12 8v8M8 12h8"/>','package' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="M3 8v9l9 5 9-5V8M12 13v9"/>','truck' => '<path d="M3 6h12v12H3zM15 10h4l3 4v4h-7z"/><circle cx="7.5" cy="19" r="1.5"/><circle cx="18.5" cy="19" r="1.5"/>','building-2' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 7h2m4 0h2M8 11h2m4 0h2M8 15h2m4 0h2M10 21v-3h4v3"/>','users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M10 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM20 8a3 3 0 0 1-2 5.65M20 21v-2a4 4 0 0 0-3-3.87"/>','settings' => '<circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.6a8 8 0 0 1-1.5.9l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.5-.9l-1.7.6-1.4-2.4 1.4-1.1a8 8 0 0 1 0-1.8l-1.4-1.1 1.4-2.4 1.7.6a8 8 0 0 1 1.5-.9l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.5.9l1.7-.6 1.4 2.4-1.4 1.1a8 8 0 0 1 0 1.8Z"/>','database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>','refresh' => '<path d="M20 7v5h-5M4 17v-5h5M5.5 9A7 7 0 0 1 18 6l2 1M4 17l2-1a7 7 0 0 0 12.5-3"/>','shield-check' => '<path d="M12 3 20 6v5c0 5-3.4 8.5-8 10-4.6-1.5-8-5-8-10V6l8-3Z"/><path d="m8.5 12 2.2 2.2 4.8-5"/>','tag' => '<path d="M20 13 13 20 3 10V4h6l11 9Z"/><circle cx="7.5" cy="7.5" r="1"/>','history' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/>','more' => '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>','key' => '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.2-8.2 2 2-2 2 1.5 1.5-2 2-1.5-1.5-4.2 4.2"/>','logout' => '<path d="M10 17l5-5-5-5M15 12H3M21 3v18"/>','sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>','moon' => '<path d="M20 14.5A8.5 8.5 0 1 1 9.5 4a7 7 0 0 0 10.5 10.5Z"/>','monitor' => '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/>','dispatch' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M12 16V8M8 12l4-4 4 4"/>'];
    return '<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">'.$paths[$name].'</svg>';
}
/**
 * shared tab bar + breadcrumb for the "General Settings" admin group. Company/Reference
 * Format/System are sections inside settings.php itself (anchored); Licence/Updates/Database/Integrity
 * are their own existing routes/permissions, unchanged -- this just gives them a consistent, findable
 * place in the UI instead of 4 separate ADMIN sidebar links. $active is one of: company, reference,
 * system, license, system-update, update-database, integrity.
 */
/**
 * the route that "General Settings" (sidebar entry and breadcrumb) opens for the current user: the settings page
 * itself with admin.settings, otherwise the first fnCtrl tab the user may open (System updates, Database, Integrity).
 * A custom role holding only admin.updates / admin.database / admin.integrity used to see the entry and get "Forbidden".
 */
function admin_settings_entry_route(): string
{
    foreach (['settings' => 'admin.settings','system-update' => 'admin.updates','update-database' => 'admin.database','integrity' => 'admin.integrity'] as $route => $perm) {
        if (can($perm)) {
            return $route;
        }
    }
    return 'settings';
}
function admin_fnctrl_tabs(string $active): void
{
    $tabs = [
        'company' => ['label' => 'settings_tab_company','href' => app_url('settings').'#company','perm' => 'admin.settings'],
        'reference' => ['label' => 'settings_tab_reference','href' => app_url('settings').'#references','perm' => 'admin.settings'],
        'system' => ['label' => 'settings_tab_system','href' => app_url('settings').'#system','perm' => 'admin.settings'],
        'license' => ['label' => 'admin_license','href' => app_url('license'),'perm' => 'admin.settings'],
        'email-settings' => ['label' => 'settings_tab_email','href' => app_url('email-settings'),'perm' => 'admin.settings'],
        'api-settings' => ['label' => 'settings_tab_api','href' => app_url('api-settings'),'perm' => 'admin.settings'],
        'system-update' => ['label' => 'admin_updates','href' => app_url('system-update'),'perm' => 'admin.updates'],
        'update-database' => ['label' => 'admin_database','href' => app_url('update-database'),'perm' => 'admin.database'],
        'integrity' => ['label' => 'admin_integrity','href' => app_url('integrity'),'perm' => 'admin.integrity'],
        'system-health' => ['label' => 'admin_system_health','href' => app_url('system-health'),'perm' => 'admin.integrity'],
    ];
    $activeLabel = $tabs[$active]['label'] ?? 'admin_fnctrl_tab';
    echo '<nav class="admin-breadcrumb" aria-label="'.h(t('breadcrumb')).'"><a href="'.h(app_url(admin_settings_entry_route())).'">'.h(t('admin_general_settings')).'</a><span aria-hidden="true"> / </span><span>'.h(t('admin_fnctrl_tab')).'</span><span aria-hidden="true"> / </span><span aria-current="page">'.h(t($activeLabel)).'</span></nav>';
    echo '<nav class="admin-fnctrl-tabs" aria-label="'.h(t('admin_fnctrl_tab')).'">';
    foreach ($tabs as $key => $tab) {
        if (!can($tab['perm'])) {
            continue;
        }echo '<a class="'.($key === $active ? 'active' : '').'" href="'.h($tab['href']).'">'.h(t($tab['label'])).'</a>';
    }
    echo '</nav>';
}
function page_footer(): void
{
    $mobile = [];
    foreach ([['dashboard','dashboard','dashboard.view','grid-2x2'],['new','new_cmr','shipments.create','plus-square'],['shipments','shipments','shipments.view','package'],['loading','nav_outbound','loading.view','dispatch']] as [$route,$label,$perm,$icon]) {
        if (can($perm)) {
            $mobile[] = '<a href="'.h(app_url($route)).'"><span class="mobile-nav-icon" aria-hidden="true">'.nav_icon($icon).'</span><small>'.h(t($label)).'</small></a>';
        }
    }
    while (count($mobile) < 4) {
        $mobile[] = '<span class="mobile-nav-spacer" aria-hidden="true"></span>';
    }
    $more = [];
    foreach ([['customers','customers','customers.view','building-2'],['carriers','carriers','carriers.view','truck'],['users','admin_users','admin.users','users'],['settings','admin_general_settings','admin.settings','settings'],['update-database','admin_database','admin.database','database'],['page-setup','admin_page_setup','admin.page_setup','ruler'],['history','admin_history','history.view','history'],['reports','admin_reports','reports.view','bar-chart'],['system-update','admin_updates','admin.updates','refresh'],['integrity','admin_integrity','admin.integrity','shield-check']] as [$route,$label,$perm,$icon]) {
        if (can($perm)) {
            $more[] = '<a href="'.h(app_url($route)).'"><span class="mobile-more-icon" aria-hidden="true">'.nav_icon($icon).'</span><span>'.h(t($label)).'</span></a>';
        }
    }
    $lang = current_lang();
    $languageLinks = '<div class="mobile-sheet-language" role="group" aria-label="'.h(t('language')).'"><span>'.h(t('language')).'</span><div class="mobile-language-segment">'.implode('', array_map(static fn ($code) => '<a class="'.($lang === $code ? 'active' : '').'"'.lang_link_attrs($code, $lang).' href="?p='.h($_GET['p'] ?? 'dashboard').'&lang='.$code.'">'.strtoupper($code).'</a>', ['en','pt','nl'])).'</div></div>';
    // on phones the theme switch lives in this sheet, so the search keeps the full top bar
    $themeLinks = '<div class="mobile-sheet-language mobile-sheet-theme"><span>'.h(t('theme_label')).'</span><div class="theme-switch" role="group" aria-label="'.h(t('theme_label')).'">'.implode('', array_map(static fn ($c) => '<button type="button" class="theme-option" data-theme-choice="'.$c[0].'" aria-pressed="false" aria-label="'.h(t('theme_'.$c[0])).'" title="'.h(t('theme_'.$c[0])).'">'.nav_icon($c[1]).'</button>', [['light','sun'],['dark','moon'],['auto','monitor']])).'</div></div>';
    $moreHtml = '<details class="mobile-more"><summary><span class="mobile-nav-icon" aria-hidden="true">'.nav_icon('more').'</span><small>'.h(t('more')).'</small></summary><div class="mobile-more-sheet"><div class="mobile-more-links">'.implode('', $more).'</div>'.$languageLinks.$themeLinks.'<a class="mobile-more-account" href="'.h(app_url('password')).'"><span class="mobile-more-icon" aria-hidden="true">'.nav_icon('key').'</span><span>'.h(t('change_password')).'</span></a><form method="post" action="logout.php">'.csrf_field().'<button class="mobile-logout"><span class="mobile-more-icon" aria-hidden="true">'.nav_icon('logout').'</span><span>'.h(t('logout')).'</span></button></form></div></details>';
    echo '</main><footer class="app-footer">fnCtrl v'.h(trim((string)@file_get_contents(dirname(__DIR__, 2).'/VERSION'))).' · <a href="'.h(app_url('changelog')).'">'.h(t('whats_new')).'</a> · <a href="privacy.php">'.h(t('privacy')).'</a> · '.h(t('developed_by_fnb')).' · <span class="nowrap">© '.date('Y').' FNB</span></footer></div><nav class="mobile-nav" aria-label="'.h(t('main_navigation')).'">'.implode('', $mobile).$moreHtml.'</nav><div id="session-warning" class="session-warning" hidden><span>'.h(t('session_warning')).'</span><button type="button" id="keep-session">'.h(t('keep_connected')).'</button></div><script src="'.h(asset_url('assets/app.js')).'"></script><script src="'.h(asset_url('assets/return-highlight.js')).'"></script></body></html>';
}
/** @param array<mixed> $attrs */
function field(string $label, string $name, string $value = '', string $type = 'text', array $attrs = []): void
{
    $a = '';
    foreach ($attrs as $k => $v) {
        $a .= ' '.h($k).'="'.h(to_str($v)).'"';
    }echo '<label>'.h($label).'<input type="'.h($type).'" name="'.h($name).'" value="'.h($value).'"'.$a.'></label>';
}

/** BUG-01: the first letter of a name for the avatar, multibyte-safe ("érica" -> "É", never a broken byte). */
function avatar_initial(string $name): string
{
    return mb_strtoupper(mb_substr(trim($name), 0, 1, 'UTF-8'), 'UTF-8');
}
/** true only for the front controller itself ("/" or "/index.php" under the app's base path). */
function fn_request_path_is_front_controller(string $requestUri, string $scriptName): bool
{
    $path = (string)(parse_url($requestUri, PHP_URL_PATH) ?? '/');
    if ($path === '') {
        $path = '/';
    }
    $base = rtrim(str_replace('\\', '/', dirname($scriptName !== '' ? $scriptName : '/index.php')), '/');
    return in_array($path, ['/','/index.php',$base.'/',$base.'/index.php',$base === '' ? '/' : $base], true);
}
/** Minimal 404 page for unknown paths: no login, no navigation, no data. */
function fn_send_plain_not_found(string $scriptName = '/index.php'): never
{
    $base = rtrim(str_replace('\\', '/', dirname($scriptName !== '' ? $scriptName : '/index.php')), '/');
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $lang = current_lang();
    echo '<!doctype html><html lang="'.h($lang).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>404 · '.h(t('page_not_found')).'</title><link rel="icon" href="'.h($base).'/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="'.h($base).'/'.h(asset_url('assets/app.css')).'"></head><body class="login"><main id="main" class="loginbox"><div class="card"><h1>404</h1><h2>'.h(t('page_not_found')).'</h2><p>'.h(t('page_not_found_message')).'</p><a class="btn primary" href="'.h($base).'/">'.h(t('dashboard')).'</a></div></main></body></html>';
    exit;
}

/**
 * The fnCtrl mark for the phone and tablet top bar, inline so it can follow the bar (2.11.x UI-09). The "F" takes the
 * bar's text colour: white on the navy phone bar, navy on the white tablet bar of the light theme, light on the dark
 * theme's bar. The other parts keep the approved mint, and the N and last block use the approved teal on the white
 * bar, as in fnctrl-mark.svg. Same paths as assets/img/brand/fnctrl-mark*.svg.
 */
function render_mobile_brand_mark(): string
{
    return '<svg class="mobile-brand-mark" viewBox="0 0 310 250" aria-hidden="true" focusable="false">'
        .'<path class="mobile-brand-f" d="M40 10H201L164 57H59V85H127V127H59V178H8V46Q8 36 14 28L28 14Q32 10 40 10Z"/>'
        .'<path class="mobile-brand-n" d="M150 86H202L253 141V62L299 12Q302 9 302 14V214Q302 236 280 236H272L188 142V241H145V91Q145 86 150 86Z"/>'
        .'<rect class="mobile-brand-mint" x="76" y="143" width="51" height="38" rx="2"/>'
        .'<rect class="mobile-brand-mint" x="8" y="196" width="51" height="45" rx="2"/>'
        .'<rect class="mobile-brand-n" x="76" y="196" width="51" height="45" rx="2"/></svg>';
}
