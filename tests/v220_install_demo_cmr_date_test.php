<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2.2.0: install_demo_data() must pass cmr_date to save_shipment() (shipments.cmr_date is NOT NULL); without it
// "bin/fncontrol-install.php --demo" stopped with SQLSTATE 22007. Static check: the demo save_shipment() call has the key.
$root = dirname(__DIR__);
$src = (string)file_get_contents("$root/app/core/install.php");
$start = src_pos($src, 'function install_demo_data(');
$body = $start === false ? '' : substr($src, $start);
$call = src_pos($body, 'save_shipment([');
$args = $call === false ? '' : substr($body, $call, (int)src_pos(substr($body, $call), ']);'));
$ok = $start !== false && $call !== false && src_has($args, "'cmr_date' =>");
echo ($ok ? 'PASS' : 'FAIL')." install_demo_data passes cmr_date to save_shipment\n";
exit($ok ? 0 : 1);
