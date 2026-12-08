<?php

declare(strict_types=1);
// v1.6.1: the installer preflight must require every extension the running product really uses.
// zip = ZipArchive (signed update packages, system_updates.php); fileinfo = finfo (public/image.php).
// Without them the install passed the checks and then failed later, on the first update or logo.
require dirname(__DIR__) . '/app/core/install.php';
foreach (['zip', 'fileinfo', 'sodium', 'pdo_mysql'] as $ext) {
    if (!in_array($ext, FN_INSTALL_EXTENSIONS, true)) {
        throw new RuntimeException('FAIL: installer does not require ' . $ext);
    }
}
echo "ok v161_install_extensions_contract\n";
