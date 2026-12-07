<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.4.1: the Customers/Carriers "⋯" row menu sits inside .tablewrap (overflow-x: auto), which clipped the dropdown on
 * the last rows. app.js now places the open menu in the viewport. The real rendering was checked in Chromium on a
 * local install (single search result: Verify and Deactivate fully visible); this test guards the wiring.
 * Also 2.4.1: Activate/Deactivate posts the wanted state (a second submit no longer flips it back) and says what happened.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
$js = (string)file_get_contents($root . '/public/assets/app.js');
check('open row menu is positioned in the viewport', src_has($js, "dd.style.position='fixed'"));
check('it opens upwards when there is no room below', (bool)preg_match("/dd\\.style\\.bottom\\s*=\\s*\\(?\\s*window\\.innerHeight\\s*-\\s*r\\.top\\s*\\+\\s*6\\s*\\)?\\s*\\+\\s*'px'/", $js));
check('it reacts to the details toggle event of .row-menu', src_has($js, "m.classList.contains('row-menu')") && src_has($js, "addEventListener('toggle'"));
check('it closes on scroll, resize, Escape and outside click', src_has($js, "addEventListener('scroll'") && src_has($js, "addEventListener('resize'") && src_has($js, "e.key==='Escape'") && src_has($js, "closest?.('details.row-menu')"));
foreach (['customers', 'carriers'] as $v) {
    check("$v view still uses the row menu markup", src_has((string)file_get_contents($root . "/app/views/$v.php"), 'class="row-menu"') && src_has((string)file_get_contents($root . "/app/views/$v.php"), 'row-menu-dropdown'));
}
// activate/deactivate posts the wanted state, so a double click or an old tab cannot flip it back
foreach (['customers', 'carriers'] as $v) {
    $src = (string)file_get_contents($root . "/app/views/$v.php");
    check("$v: the toggle form posts the wanted state", src_has($src, '<input type="hidden" name="active" value="<?=(int)$r[\'active\']===1?\'0\':\'1\'?>">'));
    check("$v: the server sets that state instead of flipping it", src_has($src, "SET active=? WHERE id=?"));
}
foreach (['en', 'pt', 'nl'] as $l) {
    $lang = require $root . "/lang/$l.php";
    check("$l has the activated/deactivated messages", isset($lang['customer_activated'], $lang['customer_deactivated'], $lang['carrier_activated'], $lang['carrier_deactivated']));
}

echo $fail === 0 ? "OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
