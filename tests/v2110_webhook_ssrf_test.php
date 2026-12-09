<?php

declare(strict_types=1);
/*
 * 2.11.0 (R7): webhook SSRF protection.
 * - every private, local, reserved, documentation, multicast and special-use range is refused (IPv4 and IPv6, also
 *   IPv4-mapped and IPv4-compatible IPv6 and NAT64), public addresses are accepted;
 * - the host name is resolved once (A and AAAA); one private answer refuses the delivery;
 * - DNS rebinding: the connection goes to the address that was checked, never to a second lookup;
 * - a local HTTPS receiver with its own certificate authority: the request reaches it through the pinned address with
 *   cURL and without cURL, the host name is used for SNI and the certificate check (a wrong name and an unknown
 *   authority are refused), the Host header carries the name.
 */
define('FNCONTROL_TEST_BOOTSTRAP', true);
require __DIR__ . '/_harness.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
require_once dirname(__DIR__) . '/app/core/helpers.php';
require_once dirname(__DIR__) . '/app/core/api.php';

$refused = ['0.0.0.0', '0.1.2.3', '10.0.0.1', '10.255.255.255', '100.64.0.1', '100.127.255.254', '127.0.0.1', '127.1.2.3', '169.254.169.254', '172.16.0.1', '172.31.255.255',
    '192.0.0.8', '192.0.2.10', '192.88.99.1', '192.168.1.1', '198.18.0.1', '198.19.255.255', '198.51.100.7', '203.0.113.9', '224.0.0.1', '239.255.255.250', '240.0.0.1', '255.255.255.255',
    '::', '::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:8.8.8.8', '::127.0.0.1', '::8.8.8.8', '64:ff9b::7f00:1', '64:ff9b::808:808', '64:ff9b:1::1', '100::1',
    'fc00::1', 'fd12:3456::1', 'fe80::1', 'febf::1', 'fec0::1', 'ff02::1', 'ff0e::1', '2001::1', '2001:0:4136:e378::1', '2001:10::1', '2001:1ff::1', '2001:db8::1', '2002:7f00:1::1', '2002:c0a8:101::1', '3fff::1', '4000::1', 'not-an-ip', ''];
$public = ['1.1.1.1', '8.8.8.8', '100.63.255.255', '100.128.0.1', '172.15.255.255', '172.32.0.1', '192.0.1.1', '192.169.0.1', '198.17.255.255', '198.20.0.1', '223.255.255.255', '2001:200::1', '2001:4860:4860::8888', '2606:4700:4700::1111', '2a00:1450:4001::1'];
$bad = array_values(array_filter($refused, static fn (string $ip): bool => webhook_ip_is_public($ip)));
check('R7 ranges: ' . count($refused) . ' private, local, reserved and special-use addresses are refused', $bad === [], implode(', ', $bad));
$bad = array_values(array_filter($public, static fn (string $ip): bool => !webhook_ip_is_public($ip)));
check('R7 ranges: ' . count($public) . ' public addresses (also next to the refused ranges) are accepted', $bad === [], implode(', ', $bad));

$err = static function (string $url): string {
    try {
        webhook_target($url);
    } catch (WebhookDeliveryError $e) {
        return $e->getMessage();
    }
    return '';
};
$dns = [];
$GLOBALS['FN_TEST_WEBHOOK_RESOLVE'] = static function (string $host) use (&$dns): array {
    $dns[] = $host;
    return match ($host) {
        'public.example.test' => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
        'mixed.example.test' => ['93.184.215.14', '10.0.0.5'],
        'aaaa-private.example.test' => ['93.184.215.14', 'fd00::5'],
        'mapped.example.test' => ['::ffff:169.254.169.254'],
        'cgnat.example.test' => ['100.64.1.1'],
        default => [],
    };
};
check('R7 url: http:// is refused', str_contains($err('http://public.example.test/hook'), 'https://'));
check('R7 url: user information in the address is refused', str_contains($err('https://user:pw@public.example.test/hook'), 'https://'));
foreach (['https://127.0.0.1/hook', 'https://[::1]/hook', 'https://[::ffff:127.0.0.1]/hook', 'https://[::ffff:7f00:1]/hook', 'https://169.254.169.254/latest', 'https://100.64.0.1/x', 'https://0.0.0.0/x', 'https://[fe80::1]/x'] as $u) {
    check('R7 url: literal address ' . $u . ' is refused without a DNS lookup', str_contains($err($u), 'private or reserved') && $dns === [], $err($u));
}
check('R7 dns: one private A record among public ones refuses the delivery', str_contains($err('https://mixed.example.test/x'), 'private or reserved'));
check('R7 dns: a private AAAA record refuses the delivery', str_contains($err('https://aaaa-private.example.test/x'), 'private or reserved'));
check('R7 dns: an IPv4-mapped AAAA answer is refused', str_contains($err('https://mapped.example.test/x'), 'private or reserved'));
check('R7 dns: a carrier-grade NAT answer is refused', str_contains($err('https://cgnat.example.test/x'), 'private or reserved'));
check('R7 dns: a name without addresses is refused', str_contains($err('https://none.example.test/x'), 'does not resolve'));
$dns = [];
$t = webhook_target('https://Public.Example.Test:8443/in/hook?x=1');
check('R7 target: host in lower case, port, path with query, first checked address', $t === ['host' => 'public.example.test', 'port' => 8443, 'ip' => '93.184.215.14', 'path' => '/in/hook?x=1'], (string)json_encode($t));
check('R7 target: the host name is looked up exactly once', $dns === ['public.example.test']);

// DNS rebinding: the first answer is public, every later one points inside
$lookups = 0;
$GLOBALS['FN_TEST_WEBHOOK_RESOLVE'] = static function (string $host) use (&$lookups): array {
    return ++$lookups === 1 ? ['93.184.215.14'] : ['127.0.0.1'];
};
$t = webhook_target('https://rebind.example.test/hook');
check('R7 rebinding: the delivery is fixed to the address checked in the one lookup', $t['ip'] === '93.184.215.14' && $lookups === 1);
unset($GLOBALS['FN_TEST_WEBHOOK_RESOLVE']);

// ------------------------------------------------------------------ a real local HTTPS receiver
$dir = sys_get_temp_dir() . '/fnwh-' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(static function () use ($dir): void {
    exec('rm -rf ' . escapeshellarg($dir));
});
$ossl = static function (string $args) use ($dir): bool {
    exec('cd ' . escapeshellarg($dir) . ' && openssl ' . $args . ' 2>/dev/null', $o, $rc);
    return $rc === 0;
};
$ok = $ossl('req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.pem -days 2 -subj "/CN=fnCtrl test CA"')
    && $ossl('req -newkey rsa:2048 -nodes -keyout srv.key -out srv.csr -subj "/CN=hook.example.test"')
    && file_put_contents($dir . '/ext.cnf', "subjectAltName=DNS:hook.example.test\n") !== false
    && $ossl('x509 -req -in srv.csr -CA ca.pem -CAkey ca.key -CAcreateserial -out srv.pem -days 2 -extfile ext.cnf');
if (!$ok) {
    echo "SKIP R7 local HTTPS receiver (openssl not available)\n";
    fn_harness_finish('v2110_webhook_ssrf');
}
$port = 0;
$log = $dir . '/requests.log';
$server = $dir . '/server.php';
file_put_contents($server, '<?php
$ctx = stream_context_create(["ssl" => ["local_cert" => $argv[1] . "/srv.pem", "local_pk" => $argv[1] . "/srv.key"]]);
$s = stream_socket_server("tls://127.0.0.1:0", $no, $str, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
echo stream_socket_get_name($s, false), "\n";
$until = time() + 30;
while (time() < $until) {
    $c = @stream_socket_accept($s, 2);
    if ($c === false) { continue; }
    $head = "";
    while (($l = fgets($c)) !== false && trim($l) !== "") { $head .= $l; }
    file_put_contents($argv[2], str_replace(["\r", "\n"], ["", "|"], $head) . "\n", FILE_APPEND);
    fwrite($c, "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");
    fclose($c);
}
');
$proc = proc_open([PHP_BINARY, $server, $dir, $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$name = trim((string)fgets($pipes[1]));
$port = (int)substr($name, strrpos($name, ':') + 1);
register_shutdown_function(static function () use ($proc): void {
    proc_terminate($proc);
});
$headers = ['Content-Type: application/json', 'X-fnCtrl-Event: ping'];
$target = ['host' => 'hook.example.test', 'port' => $port, 'ip' => '127.0.0.1', 'path' => '/in/hook?k=1'];
$url = 'https://hook.example.test:' . $port . '/in/hook?k=1';
check('R7 receiver: hook.example.test has no DNS here, so only the pinned address can reach it', gethostbynamel('hook.example.test') === false);
foreach (['cURL' => false, 'no cURL' => true] as $label => $noCurl) {
    if (!$noCurl && !function_exists('curl_init')) {
        continue;
    }
    @unlink($log);
    $code = 0;
    $msg = '';
    try {
        $code = webhook_send_pinned($target, $url, $headers, '{"ping":1}', $dir . '/ca.pem', $noCurl);
    } catch (WebhookDeliveryError $e) {
        $msg = $e->getMessage();
    }
    $seen = (string)@file_get_contents($log);
    check("R7 receiver ($label): delivered through the pinned address, certificate checked for the host name", $code === 204, $msg);
    check("R7 receiver ($label): request line and Host header carry the name and path", str_starts_with($seen, 'POST /in/hook?k=1 HTTP/1.1|') && stripos($seen, '|Host: hook.example.test:' . $port . '|') !== false, $seen);
    $fail = static function (array $t, string $ca) use ($url, $headers, $noCurl): string {
        try {
            webhook_send_pinned($t, $url, $headers, '{}', $ca, $noCurl);
        } catch (WebhookDeliveryError $e) {
            return $e->getMessage();
        }
        return '';
    };
    check("R7 receiver ($label): a certificate for another name is refused (verification kept)", str_contains($fail(['host' => 'other.example.test'] + $target, $dir . '/ca.pem'), 'No connection'));
    check("R7 receiver ($label): an unknown certificate authority is refused", str_contains($fail($target, ''), 'No connection'));
}
fn_harness_finish('v2110_webhook_ssrf');
