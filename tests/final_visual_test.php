<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$css = file_get_contents($root.'/public/assets/app.css');
$render = file_get_contents($root.'/app/core/render.php');
$ship = file_get_contents($root.'/app/views/shipments.php');
$dashboard = file_get_contents($root.'/app/views/dashboard.php');
$new = file_get_contents($root.'/app/views/new.php');
$formJs = file_get_contents($root.'/public/assets/shipment-form.js');
$customers = file_get_contents($root.'/app/views/customers.php');
$carriers = file_get_contents($root.'/app/views/carriers.php');
$login = file_get_contents($root.'/public/login.php');
$js = file_get_contents($root.'/public/assets/app.js');
$checks = [];
$check = static function (string $name, bool $ok) use (&$checks): void {
    $checks[$name] = $ok;
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
};

$check('self-hosted Inter variable WOFF2 is declared locally', src_has($css, 'url(fonts/Inter-Variable.woff2)') && !str_contains($css, 'fonts.googleapis.com') && !str_contains($css, 'fonts.gstatic.com'));
$check('Inter variable font file and OFL license are packaged', is_file($root.'/public/assets/fonts/Inter-Variable.woff2') && is_file($root.'/public/assets/fonts/OFL.txt'));
$check('Space Grotesk and JetBrains Mono removed from app CSS', !str_contains($css, 'Space Grotesk') && !str_contains($css, 'JetBrains Mono'));
$check('design tokens and tabular number styling exist', src_has($css, '--control-h:44px') && src_has($css, '--control-h-sm:36px') && src_has($css, '--fs-2xl:24px') && src_has($css, 'font-variant-numeric:tabular-nums'));
$check('three button styles exist', src_has($css, '.btn-primary') && src_has($css, '.btn-secondary') && src_has($css, '.btn-danger') && src_has($css, '.btn-danger-solid'));
$check('global links use the accent color', preg_match('/(?:^|\n)a\{color:var\(--accent\);text-decoration:none\}/', $css) === 1);
$check('shipment filters expose all four labels and specified placeholder', src_has($ship, 'id="shipments-filterbar"') && src_has($ship, "t('search')") && src_has($ship, "t('status')") && src_has($ship, "t('date_from')") && src_has($ship, "t('date_to')") && src_has($ship, "t('shipment_search_placeholder')"));
$check('shipment table has seven compact columns and one-line actions', src_has($ship, 'class="grid shipments-table"') && preg_match_all('/<th\\b/', $ship) >= 7 && src_has($ship, 'shipment-more-menu') && src_has($ship, "t('pallets_qty_short')") && src_has($css, '.shipment-more:not([open])>.shipment-more-menu,.mobile-more:not([open])>.mobile-more-sheet{display:none!important}') && !str_contains($ship, "t('planned_carrier'))?>"));
$check('dashboard plural pallet labels and 7-day mobile chart exist', src_has($dashboard, "pallet_unit_one") && src_has($dashboard, "pallet_unit_many") && src_has($dashboard, 'array_slice($chart,-7,null,true)') && src_has($dashboard, 'dashboard-chart-mobile'));
$check('single ranking card fills the row', src_has($css, '.dashboard-rankings>.card:only-child{grid-column:1/-1}'));
$check('label preview SH no longer repeats SH and technical note is removed', src_has($formJs, "sh.textContent=shValue||(waitingForRef?") && src_has($formJs, "cfg.shManualRequired||window.fnI18n('js_sh_manual_required')")/* 2.4.0 (review L7) */ && src_has($formJs, 'const typedSh=') && !str_contains($new, 'CMR positions loaded from cmr_fields') && src_has($new, 'preview-panel-wrap'));
$check('customer and carrier edit/toggle actions use shared button classes', src_has($customers, 'btn-secondary btn-sm') && src_has($customers, 'btn-danger') && src_has($carriers, 'btn-secondary btn-sm') && src_has($carriers, 'btn-danger'));
$check('Ctrl K badge removed from shared topbar and all keycap-only CSS rules removed', !str_contains($render, '<kbd') && !str_contains($css, 'kbd'));
$check('mobile nav has four primary destinations plus More, SVG and no main-bar logout', src_has($render, 'nav_icon($icon)') && src_has($render, 'nav_icon(\'more\')') && src_has($render, 'mobile-more-sheet') && !str_contains($render, 'implode(\'\',$mobile).$moreHtml.\'<form method="post" action="logout.php"'));
$check('mobile More sheet includes language, password and final logout', src_has($render, "t('language')") && src_has($render, "t('change_password')") && src_has($render, "class=\"mobile-logout\""));
$check('mobile touch targets and equal five-column grid exist', src_has($css, 'grid-template-columns:repeat(5,minmax(0,1fr))') && src_has($css, 'a.btn,button,summary,.table-link{min-height:44px}'));
$check('login centered with full-width primary and password visibility control', src_has($login, 'body class="login"') && src_has($login, 'toggle-password') && src_has($js, 'password.type=visible?\'text\':\'password\'') && src_has($css, 'body.login .loginbox form>button{width:100%'));
$check('login language links use a vertical separator and 44px targets', src_has($css, "body.login .login-langs a+a:before{content:'|'") && src_has($css, 'body.login .login-langs a{display:inline-flex'));
$check('no new database migrations or business endpoints',!is_dir($root.'/sql/migrations/013_visual_finish') && !str_contains($ship,'ALTER TABLE') && !str_contains($dashboard,'UPDATE shipments'));
$failed = array_keys($checks,false);
echo "\n".count($checks)." visual static checks, ".count($failed)." failures.\n";
exit($failed ? 1 : 0);
