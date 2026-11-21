<?php
declare(strict_types=1);
$src=(string)file_get_contents(dirname(__DIR__).'/app/core/shipments.php');
$expected="return (\$id===false||\$id===null||\$id==='')?null:(int)\$id;";
$ok=str_contains($src,'function find_matching_customer') && str_contains($src,$expected);
echo ($ok?'PASS':'FAIL')." unmatched customer lookup returns NULL, never empty string\n";
exit($ok?0:1);
