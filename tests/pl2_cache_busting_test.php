<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
require dirname(__DIR__).'/app/core/helpers.php';
$root = dirname(__DIR__);
$assets = ['assets/app.css','assets/app.js','assets/admin-users.js','assets/fonts/Inter-Variable.woff2','assets/img/favicon.svg','assets/img/brand/fnctrl-mark.svg'];
foreach ($assets as $asset) {
    $expected = is_file($root.'/public/'.$asset) ? (string)filemtime($root.'/public/'.$asset) : '1';
    if (asset_url($asset) !== $asset.'?v='.$expected) {
        throw new RuntimeException('asset_url version mismatch for '.$asset);
    }
}
foreach (['app','public'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || !preg_match('/\.(php|js|css)$/', $f->getFilename())) {
            continue;
        }$src = file_get_contents($f->getPathname());
        if (preg_match('/\?v=1"/', $src) || preg_match('/\?v=[0-9]{1,3}"/', $src)) {
            throw new RuntimeException('Fixed asset version found in '.$f->getPathname());
        }
    }
}
foreach (['app/core/render.php','app/views/users.php','public/login.php','app/core/helpers.php'] as $file) {
    $src = file_get_contents($root.'/'.$file);
    if (!src_has($src, 'asset_url(')) {
        throw new RuntimeException('asset_url not used in '.$file);
    }
}
echo "PASS: filemtime cache busting, no fixed numeric versions, and all required entry points use asset_url().\n";
