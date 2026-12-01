<?php
declare(strict_types=1);
// 2.2.0: install_demo_data() must pass cmr_date to save_shipment() (shipments.cmr_date is NOT NULL); without it
// "bin/fncontrol-install.php --demo" stopped with SQLSTATE 22007. Static check: the demo save_shipment() call has the key.
$root=dirname(__DIR__);$src=(string)file_get_contents("$root/app/core/install.php");
$start=strpos($src,'function install_demo_data(');$body=$start===false?'':substr($src,$start);
$call=strpos($body,'save_shipment([');$args=$call===false?'':substr($body,$call,(int)strpos(substr($body,$call),']);'));
$ok=$start!==false&&$call!==false&&str_contains($args,"'cmr_date' =>");
echo ($ok?'PASS':'FAIL')." install_demo_data passes cmr_date to save_shipment\n";exit($ok?0:1);
