<?php
declare(strict_types=1);
// PHPStan level 3 (1.3.0), 4 (1.3.0), 5 (2.4.0). Never lower it.
$neon=(string)file_get_contents(dirname(__DIR__).'/phpstan.neon');
$ok=preg_match('/^\s*level:\s*(\d+)\s*$/m',$neon,$m)===1&&(int)$m[1]>=5;
echo ($ok?'PASS':'FAIL')." phpstan.neon level is at least 5\n";
exit($ok?0:1);
