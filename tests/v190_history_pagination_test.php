<?php
declare(strict_types=1);
// v1.9.0 Fase 1.1: History no longer silently cuts off at 1000 rows -- the full (non-partial) view now
// paginates like shipments.php (COUNT + LIMIT/OFFSET), while the per-shipment partial dialog keeps its
// simple LIMIT 1000 (a single SH's history will never approach that volume, so pagination UI there would
// be noise). Structural checks only -- no DB connection required.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}

$view=file_get_contents("$root/app/views/history.php");

check('partial mode (per-shipment dialog) keeps the simple LIMIT 1000, no pagination query',
    preg_match('/if\(\$partial\)\{\s*\$sql\.=\'[^\']*LIMIT 1000\'/',$view)===1);

check('non-partial mode runs a COUNT(*) over the filtered query before paginating',
    str_contains($view,"COUNT(*) FROM ('.\$sql.') AS filtered_history"));

check('non-partial mode uses LIMIT/OFFSET with a real per-page size',
    preg_match("/\\\$sql\\.='\s*ORDER BY ts DESC,id DESC LIMIT '\\.\\\$perPage\\.' OFFSET '/",$view)===1
    || str_contains($view,"LIMIT '.\$perPage.' OFFSET '"));

check('ordering is preserved as ts DESC, id DESC in both branches',
    substr_count($view,'ORDER BY ts DESC,id DESC')===2);

check('existing filters (sh/user/type/from/to) are carried into the pagination links',
    str_contains($view,"\$historyPaginationParams=['sh'=>\$sh,'user'=>\$user,'type'=>\$type,'from'=>\$from,'to'=>\$to];"));

check('pagination nav is only rendered outside partial mode and only when there is more than one page',
    str_contains($view,'if(!$partial&&$totalPages>1)'));

check('pagination nav reuses the existing page_number/records translation keys (same as shipments.php)',
    str_contains($view,"t('page_number')")&&str_contains($view,"t('records')"));

check('pagination links point back to the history page via app_url',
    str_contains($view,"app_url('history',array_merge(\$historyPaginationParams,['page'=>"));

// detail.php (shipment detail page) must be untouched by this change -- it is a separate, already-scoped
// per-SH history read and was explicitly out of scope.
$detail=@file_get_contents("$root/app/views/detail.php");
if($detail!==false) check('detail.php was not modified to reference the new pagination variables',
    !str_contains($detail,'historyPaginationParams'));

exit($fail===0?0:1);
