<?php
declare(strict_types=1);
/** v1.2.7-pl23: language link attributes for screen readers (lang, hreflang, full name, current). */
if (!function_exists('lang_link_attrs')) {
function lang_link_attrs(string $code,string $current): string {
    $names=['en'=>'English','pt'=>'Português','nl'=>'Nederlands'];
    return ' lang="'.h($code).'" hreflang="'.h($code).'" aria-label="'.h($names[$code]??strtoupper($code)).'"'.($code===$current?' aria-current="true"':'');
}
}
if (!function_exists('lang_switch_url')) {
/**
 * Link that switches the language and stays on the same page with the same parameters (shipment, correction, filters).
 * Only scalar query values are kept; "auto" is dropped so a print page does not start printing again.
 */
function lang_switch_url(string $code): string
{
    $query = [];
    foreach ($_GET as $key => $value) {
        if (is_string($key) && is_scalar($value) && $key !== 'lang' && $key !== 'auto') $query[$key] = (string)$value;
    }
    if (!isset($query['p']) || $query['p'] === '') $query = ['p' => 'dashboard'] + $query;
    $query['lang'] = $code;
    return '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}
}
