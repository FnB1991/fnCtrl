<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$view = file_get_contents(dirname(__DIR__).'/app/views/loading.php');
$css = file_get_contents(dirname(__DIR__).'/public/assets/app.css');
$checks = [
    'customer has one wrapper containing country ISO' => (bool)preg_match('/<td data-label="<\?=h\(t\(\'th_customer\'\)\)\?>"><div class="loading-customer">.*?<span class="muted">\(/s', $view),
    'carrier name is in a single carrier-actions wrapper' => src_has($view, '<div class="loading-carrier-actions"><span class="loading-carrier-name"'),
    'mobile carrier actions wrap' => src_has($css, '.loading-carrier-actions{flex-wrap:wrap;gap:8px}'),
    'mobile carrier name gets full row' => src_has($css, '.loading-carrier-name{flex:1 1 100%;white-space:normal;overflow:visible}'),
    'mobile load button gets full row' => src_has($css, '.loading-open{flex:1 1 100%}'),
];
$failed = [];
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) {
        $failed[] = $label;
    }
}
exit($failed ? 1 : 0);
