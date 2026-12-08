<?php

declare(strict_types=1);
$versions = ['1.0.17','1.1.0-alpha1','1.1.0-alpha2','1.1.0-alpha3','1.1.0-alpha4','1.1.0-alpha5','1.1.0-alpha6','1.1.0','1.1.0-pl1','1.1.0-pl2','1.1.0-pl3','1.1.1','1.1.1-pl1','1.1.1-pl2','1.1.1-pl3','1.1.1-pl4','1.1.1-pl5','1.1.1-pl6','1.1.1-pl7','1.1.2','1.1.2-pl1','1.1.2-pl2','1.2.0','1.2.0-pl1','1.2.0-pl2','1.2.1','1.2.2','1.2.3','1.2.4','1.2.4-pl1','1.2.4-pl2','1.2.5'];
$failed = 0;
for ($i = 1;$i < count($versions);$i++) {
    $ok = version_compare($versions[$i], $versions[$i - 1], '>');
    echo ($ok ? 'OK ' : 'FAIL ').$versions[$i].' > '.$versions[$i - 1]."\n";
    if (!$ok) {
        $failed++;
    }
}
exit($failed === 0 ? 0 : 1);
