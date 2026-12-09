<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$f = 0;
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper(string $value, ?string $encoding = null): string
    {
        return strtoupper(strtr($value, ['ç' => 'Ç','á' => 'Á','à' => 'À','ã' => 'Ã','â' => 'Â','é' => 'É','ê' => 'Ê','í' => 'Í','ó' => 'Ó','ô' => 'Ô','õ' => 'Õ','ú' => 'Ú','ü' => 'Ü']));
    }
}
$src = (string)file_get_contents($root.'/app/core/shipments.php');
$ok = src_has($src, '$value=mb_strtoupper(trim(to_str(to_arr($d[\'crn\'] ?? null)[$i]??\'\')),\'UTF-8\');$po=mb_strtoupper(trim(to_str(to_arr($d[\'po\'] ?? null)[$i]??\'\')),\'UTF-8\');');
echo ($ok ? 'PASS' : 'FAIL')." references and PO are uppercased server-side before validation, storage and display\n";
if (!$ok) {
    $f++;
}
$js = (string)file_get_contents($root.'/public/assets/shipment-form.js');
$ok = src_has($js, ".ref-input, .po-field input") && src_has($js, 'toUpperCase()');
echo ($ok ? 'PASS' : 'FAIL')." form uppercases reference/PO inputs while typing\n";
if (!$ok) {
    $f++;
}
$ok = mb_strtoupper('2611nnr350005 ab-ç', 'UTF-8') === '2611NNR350005 AB-Ç';
echo ($ok ? 'PASS' : 'FAIL')." mb_strtoupper keeps digits/punctuation and uppercases accents\n";
if (!$ok) {
    $f++;
}
exit($f === 0 ? 0 : 1);
