<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$failed = 0;
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$failed, &$checks): void {
    $checks++;
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) {
        $failed++;
    }
};
$documents = (string)file_get_contents($root.'/app/core/documents.php');
$pdf = (string)file_get_contents($root.'/app/core/pdf.php');
$migrations = (string)file_get_contents($root.'/app/core/migrations.php');
$view = (string)file_get_contents($root.'/app/views/new.php');
$formJs = (string)file_get_contents($root.'/public/assets/shipment-form.js');
$csv = (string)file_get_contents($root.'/app/data/cmr_field_positions_mm.csv');
$migration = (string)file_get_contents($root.'/sql/migrations/009_cmr_carton_unit.sql');
$assert(src_has($documents, "'TOTAL QUANTITY'") && !str_contains($documents, "'QUANTITY - TOTAL SHIPMENT'"), 'Label title renamed to TOTAL QUANTITY');
$assert(src_has($documents, 'strtoupper(qty_label((int)($s[\'ctn\'] ?? 0),\'en\'))'), 'Label quantity value remains unchanged (e.g. 13 CARTONS)');
$assert(src_count($documents, "'L', 37)") >= 2, 'Label title cells capped at 37 mm where required');
$assert(src_count($pdf, '/Encoding /WinAnsiEncoding') === 2, 'Both MiniPDF Helvetica fonts declare WinAnsiEncoding');
$assert(src_has($documents, '\'g_v2\'=>(string)(int)($s[\'ctn\'] ?? 0)') && src_has($documents, '\'g_u2\'=>((int)($s[\'ctn\'] ?? 0)===1?\'Carton\':\'Cartons\')'), 'CMR PDF separates numeric carton count and unit');
$assert((bool)preg_match('/^g_u2,72\.3,126\.6,20\.1,4\.0,/m', $csv), 'CSV positions include g_u2 at x=72.3, y=126.6');
$assert(src_has($migration, 'INSERT IGNORE INTO cmr_fields') && src_has($migration, "'g_u2', 72.30, 126.60, 20.10, 4.00") && src_has($migration, "align = 'center'") && src_has($migration, "w_mm = 14.10"), 'Database migration inserts g_u2 idempotently at required coordinates');
$assert(src_has($migrations, '$a[\'width_mm\']') && src_has($migrations, '$a[\'height_mm\']'), 'CSV importer reads width_mm and height_mm headers');
$assert(src_has($view, "'g_u2'=>") && (bool)preg_match('/'.src_code_regex('g_u2:()=>').'\s*\(?\s*'.src_code_regex('parseInt(form.elements.ctn.value||\'0\',10)===1?\'Carton\':\'Cartons\'').'/', $formJs), 'CMR preview includes live singular/plural unit');
$assert(src_has($formJs, "g_v2:()=>String(Math.max(0,parseInt(form.elements.ctn.value||'0',10)))"), 'CMR preview keeps g_v2 numeric only');
$assert(src_has($view, '<small>TOTAL QUANTITY</small>'), 'HTML label preview matches printed label title');
$assert(src_has($view, '<small>WEIGHT / PALLET (AVG)</small>'), 'Label preview title matches PDF WEIGHT / PALLET (AVG)');
echo "{$checks} checks, {$failed} failures\n";
exit($failed === 0 ? 0 : 1);
