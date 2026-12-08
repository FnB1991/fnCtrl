<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$src = (string)file_get_contents(dirname(__DIR__).'/app/core/shipments.php');
$expected = "return (\$id===false||\$id===null||\$id==='')?null:(int)\$id;";
$ok = src_has($src, 'function find_matching_customer') && src_has($src, $expected);
echo ($ok ? 'PASS' : 'FAIL')." unmatched customer lookup returns NULL, never empty string\n";
exit($ok ? 0 : 1);
