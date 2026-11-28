<?php
declare(strict_types=1);
// v1.2.7-pl23: accessibility (WCAG 2.2 AA / EAA) items 2.1–2.11 of the UI audit.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$read=fn(string $p)=>(string)file_get_contents("$root/$p");
$css=$read('public/assets/app.css');$js=$read('public/assets/app.js');$render=$read('app/core/render.php');

// texts
$keys=['main_navigation','required_fields_hint','field_error_prefix','loading_refresh_pause','loading_refresh_resume','loading_refresh_paused','chart_show_data'];
foreach(['en','pt','nl'] as $l){$L=require "$root/lang/$l.php";$missing=array_filter($keys,fn($k)=>trim((string)($L[$k]??''))==='');check("$l has all pl23 texts",!$missing);}

// 2.1 focus colour on dashboard cards
check('dashboard card focus uses #087F8C (contrast ≥ 3:1)',str_contains($css,'.dashboard-kpis>.stat:focus-visible{outline:3px solid #087F8C')&&!str_contains($css,'.dashboard-kpis>.stat:focus-visible{outline:3px solid #35B8AD'));

// 2.2 / 2.3 required markers and field errors
check('required marker and hint are added by JS (text from the page language)',str_contains($js,"mark.className='req-mark'")&&str_contains($js,"mark.setAttribute('aria-hidden','true')")&&str_contains($render,'data-required-hint="'));
check('invalid fields get aria-invalid and an error linked with aria-describedby',str_contains($js,"setAttribute('aria-invalid','true')")&&str_contains($js,"setAttribute('aria-describedby'")&&str_contains($js,"document.addEventListener('invalid'"));
check('error message stays inside the field label (never a separate .formgrid cell)',str_contains($js,"const wrap=el.closest('label');if(wrap)wrap.append(err);else el.after(err);")&&!str_contains($js,'(labelFor(el)||el).after(err)'));
// 2026-11-24 (issue #3): two local consts for the batch-select feature (which rows can be checked, which already
// are) were added right after this guard -- still after the "return", so a paused/focused response is still
// discarded before anything else runs; only the previously-adjacent body.replaceChildren() moved a few statements down.
check('a response arriving after pause or after focus moved into the table is discarded',str_contains($js,"if(st?.dataset.paused==='1'||document.getElementById('loading-table')?.contains(document.activeElement))return;const canConfirm=document.body.dataset.loadingCanConfirm==='1';const prevChecked=new Set([...document.querySelectorAll('.loading-batch-check:checked')].map(c=>c.dataset.batchSh));body.replaceChildren();"));
check('error is removed once the field is valid',str_contains($js,"removeAttribute('aria-invalid')"));
check('error styling present',str_contains($css,'[aria-invalid="true"]')&&str_contains($css,'.field-error'));

// 2.4 flash messages
check('error flash uses role=alert, others role=status',str_contains($render,"role=\"'.(\$type==='error'?'alert':'status').'\""));

// 2.5 loading auto refresh pause
$loading=$read('app/views/loading.php');
check('loading page has a pause button with aria-pressed',str_contains($loading,'data-loading-pause aria-pressed="false"'));
check('auto refresh skips when paused or when focus is inside the table',str_contains($js,"el.dataset.paused!=='1'")&&str_contains($js,"getElementById('loading-table')?.contains(document.activeElement)"));

// 2.6 language links
require_once "$root/app/core/lang_links.php";if(!function_exists('h')){function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES);}}
$a=lang_link_attrs('pt','pt');$b=lang_link_attrs('nl','pt');
check('language link has lang, hreflang, full name and aria-current on the active one',str_contains($a,'lang="pt"')&&str_contains($a,'hreflang="pt"')&&str_contains($a,'aria-label="Português"')&&str_contains($a,'aria-current="true"')&&!str_contains($b,'aria-current'));
check('header, mobile sheet, login and privacy page use lang_link_attrs',substr_count($render,'lang_link_attrs($code,$lang)')===2&&substr_count($read('public/login.php'),'lang_link_attrs(')===3&&str_contains($read('public/privacy.php'),'lang_link_attrs($code,$lang)'));
// v2.0.0: the header language switcher became a dropdown (reusing .profile-menu/.profile-dropdown for the
// collapsed-by-default behaviour) -- the links themselves still sit in a labelled <nav class="langs ...">,
// now with the profile-dropdown positioning class alongside it, so the landmark/label requirement still holds.
check('header language links are a labelled nav',str_contains($render,'<nav class="langs profile-dropdown" aria-label="'));

// 2.7 icons
check('nav icons hidden from screen readers',str_contains($render,'<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24"'));

// 2.8 chart alternative
$dash=$read('app/views/dashboard.php');
check('dashboard chart has a data table alternative',str_contains($dash,'<details class="chart-data">')&&str_contains($dash,'<th scope="row">'));

// 2.9 captions and nav labels
foreach(['shipments','loading','carriers','users','customers'] as $v)check("$v table has a caption",str_contains($read("app/views/$v.php"),'<caption class="sr-only">'));
check('main navigation labelled and translated',str_contains($render,'<nav class="sidenav" aria-label="')&&!str_contains($render,'aria-label="Mobile navigation"'));

// 2.10 target size, 2.11 reduced motion
check('targets at least 24 px, 44 px on touch screens',str_contains($css,'min-height:24px')&&str_contains($css,'@media (pointer:coarse)'));
check('prefers-reduced-motion respected',str_contains($css,'@media (prefers-reduced-motion:reduce)'));

// JS parses
$node=trim((string)shell_exec('command -v node'));
if($node!==''){exec(escapeshellarg($node).' -e '.escapeshellarg("new Function(require('fs').readFileSync(process.argv[1],'utf8'))").' '.escapeshellarg("$root/public/assets/app.js").' 2>&1',$o,$rc);check('app.js parses',$rc===0);}
exit($fail===0?0:1);
