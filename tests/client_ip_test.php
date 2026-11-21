<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require dirname(__DIR__) . '/app/core/helpers.php';

$trusted = ['127.0.0.1', '::1', '10.97.0.1'];
$tests = [
    'untrusted remote ignores forged CF header' => [
        ['REMOTE_ADDR'=>'203.0.113.9','HTTP_CF_CONNECTING_IP'=>'198.51.100.7'], '203.0.113.9'],
    'trusted tunnel proxy accepts valid CF header' => [
        ['REMOTE_ADDR'=>'10.97.0.1','HTTP_CF_CONNECTING_IP'=>'198.51.100.7'], '198.51.100.7'],
    'trusted proxy ignores invalid CF header' => [
        ['REMOTE_ADDR'=>'10.97.0.1','HTTP_CF_CONNECTING_IP'=>'198.51.100.7, 192.0.2.8'], '10.97.0.1'],
    'private but untrusted proxy does not grant trust' => [
        ['REMOTE_ADDR'=>'192.168.1.20','HTTP_CF_CONNECTING_IP'=>'198.51.100.7'], '192.168.1.20'],
    'trusted IPv6 loopback accepts valid IPv6 client' => [
        ['REMOTE_ADDR'=>'::1','HTTP_CF_CONNECTING_IP'=>'2001:db8::1234'], '2001:db8::1234'],
    'invalid remote address is rejected' => [
        ['REMOTE_ADDR'=>'not-an-ip','HTTP_CF_CONNECTING_IP'=>'198.51.100.7'], null],
    'missing remote address is rejected' => [
        ['HTTP_CF_CONNECTING_IP'=>'198.51.100.7'], null],
];
$failed = 0;
foreach ($tests as $name => [$server, $expected]) {
    $actual = client_ip($server, $trusted);
    $ok = $actual === $expected;
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $name);
    if (!$ok) { printf("  expected: %s; actual: %s\n", var_export($expected,true), var_export($actual,true)); $failed++; }
}
$proxyList = trusted_proxy_list('127.0.0.1, ::1, 10.97.0.1, invalid, 10.97.0.1');
$expectedList = ['127.0.0.1','::1','10.97.0.1'];
$ok = $proxyList === $expectedList;
printf("%s trusted proxy list validates and deduplicates\n", $ok ? 'PASS' : 'FAIL');
if (!$ok) $failed++;
printf("\n%d tests, %d failures\n", count($tests)+1, $failed);
exit($failed ? 1 : 0);
