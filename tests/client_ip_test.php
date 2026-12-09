<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require dirname(__DIR__) . '/app/core/helpers.php';

$trusted = ['127.0.0.1', '::1', '10.97.0.1'];
$tests = [
    'untrusted remote ignores forged CF header' => [
        ['REMOTE_ADDR' => '203.0.113.9','HTTP_CF_CONNECTING_IP' => '198.51.100.7'], '203.0.113.9'],
    'trusted tunnel proxy accepts valid CF header' => [
        ['REMOTE_ADDR' => '10.97.0.1','HTTP_CF_CONNECTING_IP' => '198.51.100.7'], '198.51.100.7'],
    'trusted proxy ignores invalid CF header' => [
        ['REMOTE_ADDR' => '10.97.0.1','HTTP_CF_CONNECTING_IP' => '198.51.100.7, 192.0.2.8'], '10.97.0.1'],
    'private but untrusted proxy does not grant trust' => [
        ['REMOTE_ADDR' => '192.168.1.20','HTTP_CF_CONNECTING_IP' => '198.51.100.7'], '192.168.1.20'],
    'trusted IPv6 loopback accepts valid IPv6 client' => [
        ['REMOTE_ADDR' => '::1','HTTP_CF_CONNECTING_IP' => '2001:db8::1234'], '2001:db8::1234'],
    'invalid remote address is rejected' => [
        ['REMOTE_ADDR' => 'not-an-ip','HTTP_CF_CONNECTING_IP' => '198.51.100.7'], null],
    'missing remote address is rejected' => [
        ['HTTP_CF_CONNECTING_IP' => '198.51.100.7'], null],
];
$failed = 0;
foreach ($tests as $name => [$server, $expected]) {
    $actual = client_ip($server, $trusted, 'cf-connecting-ip'); // 2.3.0 (F-04): the header is used only in Cloudflare mode
    $ok = $actual === $expected;
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $name);
    if (!$ok) {
        printf("  expected: %s; actual: %s\n", var_export($expected, true), var_export($actual, true));
        $failed++;
    }
}
// 2.3.0 (security F-04): without Cloudflare mode (the default for new installations) the header is never used
foreach ([['10.97.0.1','198.51.100.7'],['::1','2001:db8::1234']] as [$remote,$forged]) {
    $actual = client_ip(['REMOTE_ADDR' => $remote,'HTTP_CF_CONNECTING_IP' => $forged], $trusted, '');
    $ok = $actual === $remote;
    printf("%s direct mode ignores CF header from trusted %s\n", $ok ? 'PASS' : 'FAIL', $remote);
    if (!$ok) {
        $failed++;
    }
}
$proxyList = trusted_proxy_list('127.0.0.1, ::1, 10.97.0.1, invalid, 10.97.0.1');
$expectedList = ['127.0.0.1','::1','10.97.0.1'];
$ok = $proxyList === $expectedList;
printf("%s trusted proxy list validates and deduplicates\n", $ok ? 'PASS' : 'FAIL');
if (!$ok) {
    $failed++;
}
// 2.11.0 (R8, O1): IPv4 and IPv6 ranges in CIDR notation
$extra = 0;
$cidr = static function (string $name, bool $ok) use (&$failed, &$extra): void {
    $extra++;
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $name);
    if (!$ok) {
        $failed++;
    }
};
$ranges = trusted_proxy_list('10.0.0.0/8, 172.16.5.9/12, 2001:DB8:abcd::/48, 2a06:98c0::/29, 192.0.2.10/32, 203.0.113.7');
$cidr('CIDR: entries are stored as network/prefix (host bits cleared, IPv6 lower case, /32 as an address)', $ranges === ['10.0.0.0/8', '172.16.0.0/12', '2001:db8:abcd::/48', '2a06:98c0::/29', '192.0.2.10', '203.0.113.7']);
$mode = 'cf-connecting-ip';
foreach ([['10.200.3.4', '198.51.100.7', '198.51.100.7', 'IPv4 proxy inside 10.0.0.0/8 is trusted'], ['172.31.255.254', '198.51.100.7', '198.51.100.7', 'IPv4 proxy at the end of 172.16.0.0/12 is trusted'],
    ['172.32.0.1', '198.51.100.7', '172.32.0.1', 'IPv4 address just outside 172.16.0.0/12 is not trusted (forged header ignored)'], ['11.0.0.1', '198.51.100.7', '11.0.0.1', 'IPv4 address outside 10.0.0.0/8 is not trusted'],
    ['2001:db8:abcd:12::1', '2001:db8::99', '2001:db8::99', 'IPv6 proxy inside 2001:db8:abcd::/48 is trusted'], ['2001:db8:abce::1', '198.51.100.7', '2001:db8:abce::1', 'IPv6 address outside the /48 is not trusted'],
    ['2a06:98c7:ffff::1', '198.51.100.7', '198.51.100.7', 'IPv6 proxy at the end of 2a06:98c0::/29 is trusted'], ['2a06:98c8::1', '198.51.100.7', '2a06:98c8::1', 'IPv6 address just outside /29 is not trusted'],
    ['::ffff:10.1.1.1', '198.51.100.7', '::ffff:10.1.1.1', 'IPv4-mapped IPv6 never matches an IPv4 range'], ['192.0.2.10', '198.51.100.7', '198.51.100.7', 'an exact address still works'],
    ['192.0.2.11', '198.51.100.7', '192.0.2.11', 'the next address after an exact one is not trusted']] as [$remote, $header, $want, $label]) {
    $cidr('CIDR: ' . $label, client_ip(['REMOTE_ADDR' => $remote, 'HTTP_CF_CONNECTING_IP' => $header], $ranges, $mode) === $want);
}
$cidr('CIDR: without Cloudflare mode a trusted range still never uses the header', client_ip(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'], $ranges, '') === '10.1.1.1');
$cidr('CIDR: too wide or broken entries are refused and named', trusted_proxy_invalid('0.0.0.0/0, 10.0.0.0/7, ::/0, 2001::/15, 10.0.0.0/33, 2001:db8::/129, 10.0.0.0/x, 1.2.3, 10.0.0.0/8/1, 10.0.0.0/8, ::1') === ['0.0.0.0/0', '10.0.0.0/7', '::/0', '2001::/15', '10.0.0.0/33', '2001:db8::/129', '10.0.0.0/x', '1.2.3', '10.0.0.0/8/1']);
$cidr('CIDR: refused entries are left out of the list (nothing wider is trusted by accident)', trusted_proxy_list('0.0.0.0/0, ::/0, 10.97.0.1') === ['10.97.0.1']);
$cidr('CIDR: ip_in_cidr boundaries', ip_in_cidr('10.255.255.255', '10.0.0.0/8') && !ip_in_cidr('9.255.255.255', '10.0.0.0/8') && ip_in_cidr('2001:db8::1', '2001:db8::/32') && !ip_in_cidr('10.0.0.1', '::/0') && !ip_in_cidr('bad', '10.0.0.0/8'));
printf("\n%d tests, %d failures\n", count($tests) + 1 + $extra, $failed);
exit($failed ? 1 : 0);
