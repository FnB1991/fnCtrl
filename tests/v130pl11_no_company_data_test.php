<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl11: the code ships without any data of the warehouse where it is used: no customer/carrier lists,
// no real documents, no built-in sender. The forbidden names are rot13-encoded so this test does not carry them.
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
$forbidden = array_map('str_rot13', ['pbbyre znfgre','pbbyreznfgre','ybqrjvwxfgenng','yqyp','nznmba rh fney','rejva crrgref']);
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    fn (SplFileInfo $f) => !($f->isDir() && in_array($f->getFilename(), ['storage','vendor','.git','node_modules'], true))
));
foreach ($it as $f) {
    if (!$f->isFile() || $f->getSize() > 5000000) {
        continue;
    }
    if (!in_array(strtolower($f->getExtension()), ['php','md','csv','json','js','css','sql','txt','neon','html','py','sh'], true)) {
        continue;
    }
    $s = strtolower((string)file_get_contents($f->getPathname()));
    foreach ($forbidden as $w) {
        if (src_has($s, $w)) {
            $hits[] = substr($f->getPathname(), strlen($root) + 1);
        }
    }
}
check('no company names, addresses or contact persons in the code', $hits === []);
if ($hits) {
    echo '  found in: '.implode(', ', array_unique($hits))."\n";
}
foreach (['app/data/customers.csv','data/customers.csv','app/data/carriers.csv','data/carriers.csv','docs/reference/Label_amazon.pdf','docs/reference/Label_normal.pdf','docs/reference/cmr_printed_aligned.jpg'] as $p) {
    check("not shipped: $p", !file_exists("$root/$p"));
}
$code = '';
foreach (['app/core/documents.php','app/views/new.php','app/views/settings.php'] as $p) {
    $code .= (string)file_get_contents("$root/$p");
}
$code .= (string)file_get_contents("$root/app/views/page-setup.php");
check('no built-in sender or place-of-issue defaults', !preg_match("~setting\('(sender_(name|street|postcode_city|country)|place_city)','[^']+'\)~", $code));
foreach (['app/data/cmr_field_positions_mm.csv','data/cmr_field_positions_mm.csv'] as $p) {
    check("$p: box 21 comment carries no city", src_has((string)file_get_contents("$root/$p"), 'Box 21 established in (place_city)'));
}
check('New CMR warns while the place of issue is empty', src_has((string)file_get_contents("$root/app/views/new.php"), "trim(setting('place_city',''))===''") && src_has((string)file_get_contents("$root/app/views/new.php"), "t('place_city_missing_hint')"));
check('SPEC tree lists only the shipped data file', src_has((string)file_get_contents("$root/docs/SPEC.md"), '├─ data/ (cmr_field_positions_mm.csv)'));
check('New CMR warns while the sender is empty', src_has((string)file_get_contents("$root/app/views/new.php"), "trim(setting('sender_name',''))===''") && src_has((string)file_get_contents("$root/app/views/new.php"), "t('sender_missing_hint')"));
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    check("$l: sender_missing_hint and place_city_missing_hint", ($L['sender_missing_hint'] ?? '') !== '' && ($L['place_city_missing_hint'] ?? '') !== '');
}
check('CMR positions file still shipped (used by migrations)', is_file("$root/data/cmr_field_positions_mm.csv") && is_file("$root/app/data/cmr_field_positions_mm.csv"));
exit($fail ? 1 : 0);
