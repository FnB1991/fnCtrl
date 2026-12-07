<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl5: the product name is fixed by the author. No setting, no settings field, no stored value changes it.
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
$T = [];
$GLOBALS['_settings_cache'] = ['app_name' => 'Someone Else CMR']; // a value stored by an older version or by hand
require $root . '/app/core/helpers.php';
check('product_name() is fixed and ignores a stored app_name', product_name() === 'fnCtrl'); // 2.2.0: visible brand is fnCtrl (was fnControl)
check('product_version() reads the VERSION file', product_version() === trim((string)file_get_contents("$root/VERSION")));
$hits = [];
foreach (['app', 'public', 'bin'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php' && src_has((string)file_get_contents($f->getPathname()), "setting('app_name'")) {
            $hits[] = substr($f->getPathname(), strlen($root) + 1);
        }
    }
}
check('no screen reads the product name from the settings', $hits === []);
foreach (['app/core/render.php', 'public/login.php', 'public/privacy.php'] as $p) {
    check("$p uses product_name()", src_has((string)file_get_contents("$root/$p"), '$appName=product_name();') && src_has((string)file_get_contents("$root/$p"), "product.php"));
}
$view = (string)file_get_contents("$root/app/views/settings.php");
check('settings no longer save app_name', !preg_match("/\\\$keys=\\[[^\\]]*'app_name'/", $view));
check('settings show name and version read-only (disabled field, not submitted)', src_has($view, "<input value=\"<?=h(product_name().' · v'.product_version())?>\" readonly disabled aria-readonly=\"true\">") && !str_contains($view, 'name="app_name"'));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require "$root/lang/$l.php";
    check("$l: explanation that only the creator changes it", ($L['product_name_fixed'] ?? '') !== '');
}
exit($fail ? 1 : 0);
