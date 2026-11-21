<?php
declare(strict_types=1);
// v1.3.0-pl8: PHPStan level 3 (pl8), raised to 4 in pl9. Never lower it.
$neon=(string)file_get_contents(dirname(__DIR__).'/phpstan.neon');
$ok=preg_match('/^\s*level:\s*(\d+)\s*$/m',$neon,$m)===1&&(int)$m[1]>=4;
echo ($ok?'PASS':'FAIL')." phpstan.neon level is at least 4\n";
exit($ok?0:1);
