<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl3: the bundled Inter-Variable.woff2 is broken above 400 (some glyphs don't vary, ":" after letters becomes a
// dot), so it is limited to 400 and the static files serve heavier weights. Settings: status pill under its checkbox,
// one checkbox per line, help texts under their fields, up-to-date texts.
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
$css = (string)file_get_contents("$root/public/assets/app.css");
preg_match_all('/@font-face\{font-family:Inter;src:url\(fonts\/([A-Za-z-]+)\.woff2\)[^}]*font-weight:([0-9 ]+);/', $css, $m, PREG_SET_ORDER);
$faces = [];
foreach ($m as $f) {
    $faces[$f[1]] = trim($f[2]);
}
check('variable font limited to weights up to 400', ($faces['Inter-Variable'] ?? '') === '100 400');
check('static Medium serves 500-700, Black 800-900', ($faces['Inter-Medium'] ?? '') === '500 700' && ($faces['Inter-Black'] ?? '') === '800 900');
check('no Inter face covers 100-900 any more', !str_contains($css, "Inter-Variable.woff2) format('woff2');font-style:normal;font-weight:100 900"));
foreach (array_keys($faces) as $f) {
    check("font file shipped: $f", is_file("$root/public/assets/fonts/$f.woff2"));
}
check('status pill under its checkbox, aligned with the label text (18px box + 9px gap)', src_has($css, '.settings-section .dialog-check+.verification-status{display:flex;width:max-content;max-width:100%;margin:6px 0 14px 27px}'));
check('settings checkboxes one per line', src_has($css, '.settings-section>.dialog-check{display:flex;'));
$view = (string)file_get_contents("$root/app/views/settings.php");
check('proxy help under the proxies field', src_has($view, "setting('trusted_proxies','127.0.0.1,::1,10.97.0.1'))?>\"><small class=\"field-help\"><?=h(t('trusted_proxies_help'))?></small></label>"));
check('session help under the session field', src_has($view, "setting('session_max_hours','12'))?>\"><small class=\"field-help\"><?=h(t('session_max_hours_fixed'))?></small></label>"));
check('no misplaced proxy/session note at the end of the quality section', !str_contains($view, "<?=h(t('trusted_proxies_help'))?> · <?=h(t('session_max_hours_fixed'))?>"));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require "$root/lang/$l.php";
    check("$l: quality note no longer promises a future release", !preg_match('/next release|próxima versão|volgende release/i', (string)$L['customer_quality_settings_note']));
    check("$l: session note states the 1-24 hour range", src_has((string)$L['session_max_hours_fixed'], '24'));
}
exit($fail ? 1 : 0);
