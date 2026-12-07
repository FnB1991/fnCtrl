<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$path = dirname(__DIR__).'/public/install/index.php';
if (is_file($path)) {
    throw new RuntimeException('Public installer endpoint must be removed');
}
$bootstrap = file_get_contents(dirname(__DIR__).'/app/core/bootstrap.php');
if (!src_has($bootstrap, 'http_response_code(503)') || src_has($bootstrap, "header('Location: install/')")) {
    throw new RuntimeException('Missing config must fail closed without exposing installer');
}
echo "PASS public installer removed and missing-config bootstrap fails closed\n";
