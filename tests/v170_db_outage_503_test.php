<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// A-04: a database outage (or any other uncaught error) anywhere in the app must end in a plain
// "temporarily unavailable" response — never a PHP stack trace, a file path, or a blank fatal-error
// page. Most routes call db() directly with no try/catch of their own, by design: the safety net is
// fn_unavailable_response() in app/core/error_handling.php (loaded by bootstrap.php, independently of
// the database, and by auth.php for the A-05 fail-closed check). Loading only error_handling.php here
// (not the whole bootstrap.php) is the point: this must work with no database at all.
$case = $argv[1] ?? 'all';
$root = dirname(__DIR__);

if ($case !== 'all') {
    // In the CLI SAPI, headers_sent() flips true the instant anything is actually flushed to stdout —
    // unlike a real web SAPI, where output_buffering holds the first flush open until the script ends
    // or an explicit flush happens, leaving header()/http_response_code() free to run up to that point.
    // ob_start() here reproduces that same "nothing flushed yet" condition, so fn_unavailable_response()
    // sees headers_sent()===false exactly as it would under php-fpm, and still sets the status code.
    ob_start();
    require "$root/app/core/error_handling.php";
    $GLOBALS['CONFIG'] = ['app' => ['debug' => $case === 'debug_mode_shows_detail']];
    if ($case === 'xhr_json_503') {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
    }
    // fn_unavailable_response() clears this buffer itself before writing its response (so a partial,
    // half-rendered page is never mixed into the error page it sends) — so nothing echoed before the
    // call survives; only the "BODY-END"/"STATUS=" markers printed after it reach real stdout, right
    // behind whatever the function wrote. That is enough to split the two apart below.
    fn_unavailable_response(new PDOException('SQLSTATE[HY000] [2002] Connection refused'), 'test');
    echo "\nBODY-END\n";
    echo "STATUS=" . http_response_code() . "\n";
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    exit(0);
}

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
/** @return array{status:string, body:string} stdout only — error_log() goes to stderr and is discarded, exactly like production (log_errors on, never into the response). */
function run(string $case): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case) . ' 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null');
    exec($cmd, $lines, $code);
    $out = implode("\n", $lines);
    $lines = [];
    preg_match('/^(.*)\nBODY-END/s', $out, $m);
    preg_match('/STATUS=(\d+)/', $out, $s);
    return ['status' => $s[1] ?? '', 'body' => $m[1] ?? ''];
}

$r = run('browser_plain_503');
check('a DB outage returns HTTP 503, not a blank fatal-error page', $r['status'] === '503');
check('the plain-browser response is the generic message, never the PDO exception text', src_has($r['body'], 'temporarily unavailable') && !str_contains($r['body'], 'SQLSTATE') && !str_contains($r['body'], 'Connection refused'));

$r = run('xhr_json_503');
check('an XHR/fetch request gets a JSON 503, not HTML', $r['status'] === '503' && src_has($r['body'], '"ok":false'));
check('the JSON body never leaks the real exception message either', !str_contains($r['body'], 'SQLSTATE') && !str_contains($r['body'], 'Connection refused'));

$r = run('debug_mode_shows_detail');
check('app.debug=true is the one case allowed to show the real error, for diagnosis only', src_has($r['body'], 'PDOException') && src_has($r['body'], 'Connection refused'));

// The three subprocess runs above already prove this: error_handling.php was loaded standalone, with
// no db() function defined anywhere in that process, and fn_unavailable_response() still worked.
check('bootstrap.php installs the handler before db.php is required', (function () use ($root) {
    $src = file_get_contents("$root/app/core/bootstrap.php");
    $handlerPos = src_pos($src, "fn_install_global_error_handlers();");
    $dbPos = src_pos($src, "require_once __DIR__.'/db.php'");
    return $handlerPos !== false && $dbPos !== false && $handlerPos < $dbPos;
})());
check('enforce_session_registration() (A-05) uses the same handler for a real DB failure', src_has(file_get_contents("$root/app/core/auth.php"), 'fn_unavailable_response($e'));

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
