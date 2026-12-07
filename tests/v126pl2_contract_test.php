<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = [];
$views = glob($root.'/app/views/*.php') ?: [];
foreach ($views as $file) {
    $s = file_get_contents($file);
    preg_match_all('/<form\b[^>]*>/i', $s, $forms, PREG_OFFSET_CAPTURE);
    foreach ($forms[0] as [$tag,$offset]) {
        $method = '';
        if (preg_match('/method\s*=\s*["\']([^"\']+)/i', $tag, $m)) {
            $method = strtolower($m[1]);
        }if ($method === '' || $method === 'get') {
            $chunk = substr($s, $offset, min(900, strlen($s) - $offset));
            if (!preg_match('/name\s*=\s*["\']p["\']/', $chunk)) {
                $fail[] = basename($file).' GET form without p';
            }
        }
    }
}
$assert = function ($ok, $msg) use (&$fail) {
    if (!$ok) {
        $fail[] = $msg;
    }
};
$assert(is_file($root.'/app/views/search.php'), 'global search view missing');
$search = file_get_contents($root.'/app/views/search.php');
foreach (["shipments.view","customers.view","carriers.view","vat_number","LIMIT 10","search_nothing"] as $needle) {
    $assert(src_has($search, $needle), 'search missing '.$needle);
}
$render = file_get_contents($root.'/app/core/render.php');
$assert(src_has($render, 'value="search"'), 'global search form does not route to p=search');
$js = file_get_contents($root.'/public/assets/shipments.js');
foreach (["shipmentMenus.forEach","event.key==='Escape'","summary')?.focus"] as $needle) {
    $assert(src_has($js, $needle), 'shipment menu behavior missing '.$needle);
}
foreach (['en','pt','nl'] as $lang) {
    $s = file_get_contents($root.'/lang/'.$lang.'.php');
    $assert(!str_contains($s, 'NNR-') && !str_contains($s, '-NNR'), 'legacy CRN separator in '.$lang);
}
$update = file_get_contents($root.'/app/views/system-update.php');
$assert(src_has($update, 'apply-update-dialog') && src_has($update, 'rollback-update-dialog'), 'update confirmation dialogs missing');
$assert(is_file($root.'/public/assets/system-update.js'), 'external system-update.js missing');
$css = file_get_contents($root.'/public/assets/app.css');
foreach (['#6d28d9','#6857d9','#a78bfa','#c4b5fd','#f5f3ff'] as $color) {
    $assert(!str_contains(strtolower($css), $color), 'legacy purple remains '.$color);
}
foreach (['fnctrl-mark.svg','fnctrl-mark-light.svg','fnctrl-mono.svg','fnctrl-icon.svg','icon-192.png','icon-512.png','apple-touch-icon.png'] as $file) {
    $assert(is_file($root.'/public/assets/img/brand/'.$file), 'brand asset missing '.$file);
}
$assert(is_file($root.'/public/site.webmanifest'), 'webmanifest missing');
$assert(!is_file($root.'/public/assets/img/fncontrol-icon.svg'), 'old fncontrol icon not removed');
if ($fail) {
    fwrite(STDERR,"FAIL\n - ".implode("\n - ",$fail)."\n");
    exit(1);
}
echo "PASS fnControl 1.2.6-pl3 contract\n";
