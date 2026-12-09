<?php

declare(strict_types=1);
/*
 * 2.10.1 (R13): the User-Agent sent to the address services is "fnCtrl/<VERSION> (<host of app.base_url>)".
 */
require __DIR__ . '/_harness.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
require_once dirname(__DIR__) . '/app/core/helpers.php';
require_once dirname(__DIR__) . '/app/core/customer_verification.php';
$version = trim((string)file_get_contents(dirname(__DIR__) . '/VERSION'));

$GLOBALS['CONFIG'] = ['app' => ['base_url' => 'https://cmr.example.com/fnctrl']];
check('version and host of app.base_url', customer_http_user_agent() === 'fnCtrl/' . $version . ' (cmr.example.com)', customer_http_user_agent());
$GLOBALS['CONFIG'] = ['app' => ['base_url' => 'https://WMS.Example.NL:8443']];
check('host in lower case, no port', customer_http_user_agent() === 'fnCtrl/' . $version . ' (wms.example.nl)', customer_http_user_agent());
$GLOBALS['CONFIG'] = ['app' => ['base_url' => '']];
check('no base_url: version only', customer_http_user_agent() === 'fnCtrl/' . $version);
$GLOBALS['CONFIG'] = ['app' => ['base_url' => "https://evil.example\r\nX-Injected: 1"]];
check('a base_url that would break the header is left out', !str_contains(customer_http_user_agent(), "\n") && !str_contains(customer_http_user_agent(), 'X-Injected'), customer_http_user_agent());
$calls = [];
$GLOBALS['CONFIG'] = ['app' => ['base_url' => 'https://cmr.example.com']];
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = $headers;
    return ['ok' => true, 'status' => 200, 'body' => '[]'];
};
customer_http_get('https://nominatim.example/search');
check('customer_http_get() sends it, and no longer the old fixed value', in_array('User-Agent: fnCtrl/' . $version . ' (cmr.example.com)', $calls[0] ?? [], true) && !str_contains(implode("\n", $calls[0] ?? []), '1.2.6-pl4'));

fn_harness_finish('v2101_user_agent');
