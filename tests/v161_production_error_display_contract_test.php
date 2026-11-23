<?php
declare(strict_types=1);
// v1.6.1: production mode by default. The bootstrap must switch display_errors off before anything else runs, and
// only an explicit app.debug opt-in may turn it back on. Source contract (bootstrap runs with a live config and session).
$src = (string)file_get_contents(dirname(__DIR__) . '/app/core/bootstrap.php');
$off = strpos($src, "ini_set('display_errors', '0');");
$cfg = strpos($src, '$GLOBALS[\'CONFIG\'] = require $configFile;');
$on  = strpos($src, "if (!empty(\$GLOBALS['CONFIG']['app']['debug'])) { ini_set('display_errors', '1'); }");
if ($off === false) { throw new RuntimeException('FAIL: display_errors is not forced off in bootstrap'); }
if ($cfg === false || $on === false) { throw new RuntimeException('FAIL: debug opt-in missing'); }
if ($off > $cfg) { throw new RuntimeException('FAIL: display_errors must be set before config is loaded'); }
if ($on < $cfg) { throw new RuntimeException('FAIL: debug opt-in must come after config is loaded'); }
echo "ok v161_production_error_display_contract\n";
