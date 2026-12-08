<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2.2.0: the visible product name is "fnCtrl". The legacy "fnControl" (and "FNCTRL") must not reach the interface.
// Internal identifiers stay as they are on purpose (update manifest "app" id, signed licence/update messages,
// HTTP User-Agent, cookie/storage keys, log tags, file names): changing them would break signed packages and licences.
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
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $bad = [];
    foreach ($L as $k => $v) {
        if (is_string($v) && preg_match('/fnControl|FNCTRL/', $v)) {
            $bad[] = $k;
        }
    }
    check("lang/$l.php has no fnControl/FNCTRL in visible strings".($bad ? ' ('.implode(', ', $bad).')' : ''), $bad === []);
}
foreach (['app/core/render.php','public/login.php','public/privacy.php','app/core/error_handling.php','app/core/bootstrap.php','public/site.webmanifest','app/data/changelog.php'] as $f) {
    $src = (string)file_get_contents("$root/$f");
    // ignore comments and error_log() tags, which are not shown to users
    $visible = preg_replace(['#/\*.*?\*/#s','#^\s*//.*$#m','#error_log\([^;]*;#'], '', $src);
    check("$f shows no fnControl", !str_contains((string)$visible, 'fnControl'));
}
require "$root/app/core/product.php";
check('product_name() is fnCtrl', product_name() === 'fnCtrl');
check('update manifests keep the internal app id fnControl (signed packages)', src_has((string)file_get_contents("$root/app/core/system_updates.php"), "!=='fnControl'"));
echo $fail ? "FAIL ($fail)\n" : "OK\n";
exit($fail ? 1 : 0);
