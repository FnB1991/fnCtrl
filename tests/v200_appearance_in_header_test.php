<?php
declare(strict_types=1);
/*
 * v2.0.0 (UI redesign): the Appearance (light/dark/auto) toggle moves from the Settings page -- gated by
 * admin.settings, so only admins could reach it -- to the top header, available to every logged-in role.
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

$render = (string)file_get_contents("$root/app/core/render.php");
$settings = (string)file_get_contents("$root/app/views/settings.php");

check('render.php: top header now renders #theme-switch with the 3 theme-option buttons', str_contains($render, 'id="theme-switch"') && substr_count($render, 'data-theme-choice="light"') >= 1 && str_contains($render, 'data-theme-choice="dark"') && str_contains($render, 'data-theme-choice="auto"'));
check('render.php: the header theme-switch is inside the logged-in top-actions block, not gated by any can() check', (function () use ($render) { $pos = strpos($render, 'top-actions'); $switchPos = strpos($render, 'id="theme-switch"'); return $pos !== false && $switchPos !== false && $switchPos > $pos && !preg_match('/can\(\'admin\.settings\'\)[^;]*theme-switch/', $render); })());
check('settings.php: no longer defines its own #theme-switch (moved out, not duplicated)', !str_contains($settings, 'id="theme-switch"'));
check('settings.php: still requires admin.settings for the rest of the page (Company/System/etc. unaffected)', str_contains($settings, "require_perm('admin.settings')"));

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
