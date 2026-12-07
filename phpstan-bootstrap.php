<?php

declare(strict_types=1);
// Globals that views and core files expect at runtime (set by app/core/bootstrap.php). Only for PHPStan.
$GLOBALS['CONFIG'] = $GLOBALS['CONFIG'] ?? [];
$T = [];
// The QR library declares its constants with define(): PHPStan only sees them when they are loaded here.
require_once __DIR__ . '/app/Lib/QR/qrconst.php';
