<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl10 (updated v1.3.0-pl7): Check customers moved into the Customers page (admins only),
// so neither the sidebar nor the mobile "More" menu may link to customers-review any more.
$render = file_get_contents(dirname(__DIR__).'/app/core/render.php');
$i = src_pos($render, '$more=[];');
$block = substr($render, $i, 1500);
$ok = $i !== false && !str_contains($render, "customers-review");
echo ($ok ? 'PASS' : 'FAIL')." no customers-review entry in sidebar or mobile more menu (lives in Customers)\n";
exit($ok ? 0 : 1);
