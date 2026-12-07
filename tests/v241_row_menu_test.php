<?php
declare(strict_types=1);
/*
 * 2.4.1: the Customers/Carriers "⋯" row menu sits inside .tablewrap (overflow-x: auto), which clipped the dropdown on
 * the last rows. app.js now places the open menu in the viewport. The real rendering was checked in Chromium on a
 * local install (single search result: Verify and Deactivate fully visible); this test guards the wiring.
 * Also 2.4.1: Activate/Deactivate posts the wanted state (a second submit no longer flips it back) and says what happened.
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
$js = (string)file_get_contents($root . '/public/assets/app.js');
check('open row menu is positioned in the viewport', str_contains($js, "dd.style.position='fixed'"));
check('it opens upwards when there is no room below', str_contains($js, "dd.style.bottom=(window.innerHeight-r.top+6)+'px'"));
check('it reacts to the details toggle event of .row-menu', str_contains($js, "m.classList.contains('row-menu')") && str_contains($js, "addEventListener('toggle'"));
check('it closes on scroll, resize, Escape and outside click', str_contains($js, "addEventListener('scroll'") && str_contains($js, "addEventListener('resize'") && str_contains($js, "e.key==='Escape'") && str_contains($js, "closest?.('details.row-menu')"));
foreach (['customers', 'carriers'] as $v) check("$v view still uses the row menu markup", str_contains((string)file_get_contents($root . "/app/views/$v.php"), 'class="row-menu"') && str_contains((string)file_get_contents($root . "/app/views/$v.php"), 'row-menu-dropdown'));
// activate/deactivate posts the wanted state, so a double click or an old tab cannot flip it back
foreach (['customers', 'carriers'] as $v) {
    $src = (string)file_get_contents($root . "/app/views/$v.php");
    check("$v: the toggle form posts the wanted state", str_contains($src, '<input type="hidden" name="active" value="<?=(int)$r[\'active\']===1?\'0\':\'1\'?>">'));
    check("$v: the server sets that state instead of flipping it", str_contains($src, "SET active=? WHERE id=?"));
}
foreach (['en', 'pt', 'nl'] as $l) { $lang = require $root . "/lang/$l.php"; check("$l has the activated/deactivated messages", isset($lang['customer_activated'], $lang['customer_deactivated'], $lang['carrier_activated'], $lang['carrier_deactivated'])); }

echo $fail === 0 ? "OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
