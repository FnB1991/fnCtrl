<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl23: accessibility (WCAG 2.2 AA / EAA) items 2.1–2.11 of the UI audit.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$read = fn (string $p) => (string)file_get_contents("$root/$p");
$css = $read('public/assets/app.css');
$js = $read('public/assets/app.js');
$render = $read('app/core/render.php');

// texts
$keys = ['main_navigation','required_fields_hint','field_error_prefix','loading_refresh_pause','loading_refresh_resume','loading_refresh_paused','chart_show_data'];
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $missing = array_filter($keys, fn ($k) => trim((string)($L[$k] ?? '')) === '');
    check("$l has all pl23 texts", !$missing);
}

// 2.1 focus colour on dashboard cards
check('dashboard card focus uses #087F8C (contrast ≥ 3:1)', src_has($css, '.dashboard-kpis>.stat:focus-visible{outline:3px solid #087F8C') && !str_contains($css, '.dashboard-kpis>.stat:focus-visible{outline:3px solid #35B8AD'));

// 2.2 / 2.3 required markers and field errors
check('required marker and hint are added by JS (text from the page language)', src_has($js, "mark.className='req-mark'") && src_has($js, "mark.setAttribute('aria-hidden','true')") && src_has($render, 'data-required-hint="'));
check('invalid fields get aria-invalid and an error linked with aria-describedby', src_has($js, "setAttribute('aria-invalid','true')") && src_has($js, "setAttribute('aria-describedby'") && src_has($js, "document.addEventListener('invalid'"));
check('error message stays inside the field label (never a separate .formgrid cell)', src_has($js, "const wrap=el.closest('label');if(wrap)wrap.append(err);else el.after(err);") && !str_contains($js, '(labelFor(el)||el).after(err)'));
// 2026-11-24 (issue #3): two local consts for the batch-select feature (which rows can be checked, which already
// are) were added right after this guard -- still after the "return", so a paused/focused response is still
// discarded before anything else runs; only the previously-adjacent body.replaceChildren() moved a few statements down.
check('a response arriving after pause or after focus moved into the table is discarded', src_has($js, "if(st?.dataset.paused==='1'||document.getElementById('loading-table')?.contains(document.activeElement))return;const canConfirm=document.body.dataset.loadingCanConfirm==='1';const prevChecked=new Set([...document.querySelectorAll('.loading-batch-check:checked')].map(c=>c.dataset.batchSh));body.replaceChildren();"));
check('error is removed once the field is valid', src_has($js, "removeAttribute('aria-invalid')"));
check('error styling present', src_has($css, '[aria-invalid="true"]') && src_has($css, '.field-error'));

// 2.4 flash messages
check('error flash uses role=alert, others role=status', src_has($render, "role=\"'.(\$type==='error'?'alert':'status').'\""));

// 2.5 loading auto refresh pause
$loading = $read('app/views/loading.php');
check('loading page has a pause button with aria-pressed', src_has($loading, 'data-loading-pause aria-pressed="false"'));
check('auto refresh skips when paused or when focus is inside the table', src_has($js, "el.dataset.paused!=='1'") && src_has($js, "getElementById('loading-table')?.contains(document.activeElement)"));

// 2.6 language links
require_once "$root/app/core/lang_links.php";
if (!function_exists('h')) {
    function h(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES);
    }
}
$a = lang_link_attrs('pt', 'pt');
$b = lang_link_attrs('nl', 'pt');
check('language link has lang, hreflang, full name and aria-current on the active one', src_has($a, 'lang="pt"') && src_has($a, 'hreflang="pt"') && src_has($a, 'aria-label="Português"') && src_has($a, 'aria-current="true"') && !str_contains($b, 'aria-current'));
check('header, mobile sheet, login and privacy page use lang_link_attrs', src_count($render, 'lang_link_attrs($code,$lang)') === 2 && src_count($read('public/login.php'), 'lang_link_attrs(') === 3 && src_has($read('public/privacy.php'), 'lang_link_attrs($code,$lang)'));
// v2.0.0: the header language switcher became a dropdown (reusing .profile-menu/.profile-dropdown for the
// collapsed-by-default behaviour) -- the links themselves still sit in a labelled <nav class="langs ...">,
// now with the profile-dropdown positioning class alongside it, so the landmark/label requirement still holds.
check('header language links are a labelled nav', src_has($render, '<nav class="langs profile-dropdown" aria-label="'));

// 2.7 icons
check('nav icons hidden from screen readers', src_has($render, '<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24"'));

// 2.8 chart alternative
$dash = $read('app/views/dashboard.php');
check('dashboard chart has a data table alternative', src_has($dash, '<details class="chart-data">') && src_has($dash, '<th scope="row">'));

// 2.9 captions and nav labels
foreach (['shipments','loading','carriers','users','customers'] as $v) {
    check("$v table has a caption", src_has($read("app/views/$v.php"), '<caption class="sr-only">'));
}
check('main navigation labelled and translated', src_has($render, '<nav class="sidenav" aria-label="') && !str_contains($render, 'aria-label="Mobile navigation"'));

// 2.10 target size, 2.11 reduced motion
check('targets at least 24 px, 44 px on touch screens', src_has($css, 'min-height:24px') && src_has($css, '@media (pointer:coarse)'));
check('prefers-reduced-motion respected', src_has($css, '@media (prefers-reduced-motion:reduce)'));

// JS parses
$node = trim((string)shell_exec('command -v node'));
if ($node !== '') {
    exec(escapeshellarg($node).' -e '.escapeshellarg("new Function(require('fs').readFileSync(process.argv[1],'utf8'))").' '.escapeshellarg("$root/public/assets/app.js").' 2>&1',$o,$rc);
    check('app.js parses',$rc === 0);
}
exit($fail === 0 ? 0 : 1);
