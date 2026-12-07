<?php

declare(strict_types=1);
/*
 * Shared test helpers (TST-03). A test file requires this once:
 *   require __DIR__ . '/_harness.php';
 *   check('what is expected', $condition);   // prints PASS/FAIL, counts failures
 *   fn_harness_finish('name');               // exit code 1 when any check failed
 *
 * fn_probe(): one HTTP request to the REAL front controller (public/index.php) through PHP's built-in web server and
 * tests/support/probe_router.php, with the user, permissions and licence state of the scenario. Returns the status,
 * headers, body and the ordered list of sign-in/permission/domain calls the request made.
 */
if (!function_exists('check')) {
    function check(string $label, bool $ok, string $detail = ''): void
    {
        $GLOBALS['fn_harness_failed'] = ($GLOBALS['fn_harness_failed'] ?? 0) + ($ok ? 0 : 1);
        echo ($ok ? 'PASS ' : 'FAIL ') . $label . (!$ok && $detail !== '' ? '  [' . $detail . ']' : '') . "\n";
    }
}
function fn_harness_finish(string $name): never
{
    $failed = (int)($GLOBALS['fn_harness_failed'] ?? 0);
    echo $failed ? "{$name}: {$failed} check(s) FAILED\n" : "ok {$name}\n";
    exit($failed ? 1 : 0);
}

/** @return array{0:string,1:int} base URL and server pid */
function fn_probe_server(): array
{
    static $server = null;
    if ($server !== null) {
        return $server;
    }
    $root = dirname(__DIR__);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $port = random_int(20000, 60000);
        $cmd = escapeshellarg(PHP_BINARY) . ' -d variables_order=EGPCS -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root . '/public') . ' ' . escapeshellarg($root . '/tests/support/probe_router.php');
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', sys_get_temp_dir() . '/fn-probe-server.log', 'a']], $pipes);
        if (!is_resource($proc)) {
            continue;
        }
        for ($i = 0; $i < 50; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($fp) {
                fclose($fp);
                $GLOBALS['fn_probe_proc'] = $proc;
                register_shutdown_function(static function () use ($proc): void {
                    proc_terminate($proc);
                });
                return $server = ['http://127.0.0.1:' . $port, (int)proc_get_status($proc)['pid']];
            }
            usleep(50000);
        }
        proc_terminate($proc);
    }
    throw new RuntimeException('could not start the probe server');
}

/**
 * @param array<string,mixed> $scenario method, get, post, user, perms, session, features, writable, returns, db, headers
 * @return array{status:int,headers:array<string,string>,body:string,calls:list<array{0:string,1:array<mixed>}>,session:array<mixed>,error_report:array<mixed>|null}
 */
function fn_probe(array $scenario): array
{
    [$base] = fn_probe_server();
    $trace = tempnam(sys_get_temp_dir(), 'fnprobe');
    $scenario['trace_file'] = $trace;
    $method = strtoupper((string)($scenario['method'] ?? 'GET'));
    $url = $base . '/index.php' . (isset($scenario['get']) ? '?' . http_build_query((array)$scenario['get']) : '');
    $headers = ['X-Fn-Probe: ' . base64_encode((string)json_encode($scenario))];
    foreach ((array)($scenario['headers'] ?? []) as $k => $v) {
        $headers[] = $k . ': ' . $v;
    }
    $body = '';
    if ($method === 'POST') {
        $body = http_build_query((array)($scenario['post'] ?? []));
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]]);
    $resp = @file_get_contents($url, false, $ctx);
    $status = 0;
    $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int)$m[1];
            continue;
        }
        $p = strpos($line, ':');
        if ($p !== false) {
            $hdrs[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
        }
    }
    $t = json_decode((string)@file_get_contents($trace), true) ?: ['calls' => [], 'session' => []];
    $errors = json_decode((string)@file_get_contents($trace . '.err'), true);
    @unlink($trace);
    @unlink($trace . '.err');
    return ['status' => $status, 'headers' => $hdrs, 'body' => (string)$resp, 'calls' => $t['calls'], 'session' => (array)$t['session'], 'error_report' => is_array($errors) ? $errors : null];
}

/** Names of the calls a probe made, in order. @param array{calls:list<array{0:string,1:array<mixed>}>} $r @return list<string> */
function fn_probe_call_names(array $r): array
{
    return array_map(static fn (array $c): string => $c[0] . ($c[1] && is_string($c[1][0] ?? null) && in_array($c[0], ['require_perm', 'can', 'license_module_denied'], true) ? ':' . $c[1][0] : ''), $r['calls']);
}

/** The arguments of the first call named $name, or null. @param array{calls:list<array{0:string,1:array<mixed>}>} $r @return array<mixed>|null */
function fn_probe_args(array $r, string $name): ?array
{
    foreach ($r['calls'] as $c) {
        if ($c[0] === $name) {
            return $c[1];
        }
    } return null;
}

/** A signed-in user with a CSRF token in the session; merge into a scenario. @param list<string> $perms @return array<string,mixed> */
function fn_probe_user(array $perms, string $role = 'operator', string $login = 'op1'): array
{
    return ['user' => ['id' => 7, 'login' => $login, 'display_name' => 'Op One', 'role' => $role], 'perms' => $perms, 'session' => ['uid' => 7, '_csrf' => 'tok']];
}
