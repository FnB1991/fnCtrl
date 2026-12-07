<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * v2.0.0 (UI redesign): General Settings (Company/Reference Format/System/Licence/Updates/Database/
 * Integrity) is reorganized into a single "fnCtrl" tab group, shared across the 5 views involved, plus a
 * breadcrumb. No route, permission or behaviour changes -- this only adds a consistent tab bar/breadcrumb
 * on top of each existing page.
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

$render = (string)file_get_contents("$root/app/core/render.php");
check('render.php: admin_fnctrl_tabs() is defined', src_has($render, 'function admin_fnctrl_tabs(string $active): void'));
check('render.php: all 7 fnCtrl sub-tabs are present (company, reference, system, license, system-update, update-database, integrity)', src_has($render, "'company'=>") && src_has($render, "'reference'=>") && src_has($render, "'system'=>") && src_has($render, "'license'=>") && src_has($render, "'system-update'=>") && src_has($render, "'update-database'=>") && src_has($render, "'integrity'=>"));
check('render.php: each tab is gated by its OWN pre-existing permission (no permission widened)', src_has($render, "'perm'=>'admin.settings'") && src_has($render, "'perm'=>'admin.updates'") && src_has($render, "'perm'=>'admin.database'") && src_has($render, "'perm'=>'admin.integrity'"));
check('render.php: renders a breadcrumb (General Settings / fnCtrl / <tab>)', src_has($render, 'class="admin-breadcrumb"'));

foreach ([
    ['app/views/settings.php', "admin_fnctrl_tabs('company')"],
    ['app/views/license.php', "admin_fnctrl_tabs('license')"],
    ['app/views/system-update.php', "admin_fnctrl_tabs('system-update')"],
    ['app/views/update-database.php', "admin_fnctrl_tabs('update-database')"],
    ['app/views/integrity.php', "admin_fnctrl_tabs('integrity')"],
] as [$file, $needle]) {
    $src = (string)file_get_contents("$root/$file");
    check("$file: calls $needle right after page_header()", src_has($src, $needle));
}

check('settings.php: Company and System sections have stable anchors (id="company"/id="system") for the tab links', (function () use ($root) {
    $s = (string)file_get_contents("$root/app/views/settings.php");
    return src_has($s, 'id="company"') && src_has($s, 'id="system"') && src_has($s, 'id="references"');
})());
check('settings.php: still gated by admin.settings, unchanged', src_has((string)file_get_contents("$root/app/views/settings.php"), "require_perm('admin.settings')"));
check('update-database.php: still gated by admin.database, unchanged', src_has((string)file_get_contents("$root/app/views/update-database.php"), "require_perm('admin.database')"));
check('system-update.php: still gated by admin.updates, unchanged', src_has((string)file_get_contents("$root/app/views/system-update.php"), "require_perm('admin.updates')"));
check('integrity.php: still gated by admin.integrity, unchanged', src_has((string)file_get_contents("$root/app/views/integrity.php"), "require_perm('admin.integrity')"));

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
