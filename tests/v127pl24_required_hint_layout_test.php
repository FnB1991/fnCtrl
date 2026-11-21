<?php
declare(strict_types=1);
// v1.2.7-pl24: the "* required" hint must never become an item of a grid/flex form (New CMR layout broke in pl23).
$js=(string)file_get_contents(dirname(__DIR__).'/public/assets/app.js');$fail=0;
$c=function(string $n,bool $ok)use(&$fail){echo ($ok?'PASS':'FAIL')." $n\n";if(!$ok)$fail++;};
$c('hint is placed through hintHost()',str_contains($js,'const host=hintHost(form);if(host){'));
$c('hintHost skips grid and flex containers',str_contains($js,'function hintHost(form)')&&str_contains($js,'if(!/(grid|flex)/.test(d))return c;'));
$c('old insertion as direct child of the form is gone',!str_contains($js,"form.insertBefore(hint,anchor||null)"));
$c('hint goes after a leading heading',str_contains($js,"/^H[1-3]$/.test(kids[0].tagName)?kids[1]:kids[0]"));
exit($fail===0?0:1);
