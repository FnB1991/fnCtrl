<?php

// Usage: php tests/tools/regenerate_theme_reference.php .  (prints the two SHA-256 pins to update in v170_dm1/dm2 tests)
// regenerate tests/fixtures/theme_gallery_reference.css exactly as v170_dm1_theme_tokens_test derives it
$root = $argv[1];
$css = file_get_contents("$root/public/assets/app.css");
$dm2 = strpos($css, '/* 1.7.0 DM-2 dark theme: BEGIN.');
$light = substr($css, 0, $dm2);
$begin = strpos($light, '/* 1.7.0 DM-1 colour tokens: BEGIN.');
$endMarker = "/* 1.7.0 DM-1 colour tokens: END */\n";
$end = strpos($light, $endMarker);
$block = substr($light, $begin, $end + strlen($endMarker) - $begin);
$body = substr($light, 0, $begin) . substr($light, $begin + strlen($block));
preg_match_all('/^ (--[a-z0-9-]+):([^;{}]+);$/m', $block, $m, PREG_SET_ORDER);
$tokens = [];
foreach ($m as $x) {
    $tokens[$x[1]] = $x[2];
}
$expanded = preg_replace_callback('/var\((--[a-z0-9-]+)\)/', static fn ($mm) => $tokens[$mm[1]] ?? $mm[0], $body);
file_put_contents("$root/tests/fixtures/theme_gallery_reference.css", $expanded);
echo "tokens ", count($tokens), "\nDM1_REFERENCE_SHA256 ", hash('sha256', $expanded), "\nDM2_DM1_APP_CSS_SHA256 ", hash('sha256', $light), "\n";
