<?php
declare(strict_types=1);
// Stage 2 of the CRN/PO model, over real HTTP against a local TEST server (WSL). Sends real POST requests through the
// web stack (login, CSRF, route guards, require_perm, the reference-change rules) and compares the database before and
// after each request. It never touches production: it runs only when every variable below is set, the base URL is a
// loopback address, and the database that config.php points to is a fnctrl_test_* database.
//
//   FN_TEST_HTTP_BASE          e.g. http://127.0.0.1:8080/        (loopback only)
//   FN_TEST_HTTP_DB            the fnctrl_test_* database name config.php must point to
//   FN_TEST_HTTP_DSN           e.g. mysql:host=127.0.0.1;port=3306;charset=utf8mb4 (no dbname)
//   FN_TEST_HTTP_DBUSER / FN_TEST_HTTP_DBPASS   read/write user on fnctrl_test_* only
//   FN_TEST_HTTP_CONFIG        path to the test server's config.php (read only; never printed)
//   FN_TEST_HTTP_SH            an existing, NOT loaded shipment in the test database with at least one CRN reference
//   FN_TEST_HTTP_ADMIN_LOGIN / FN_TEST_HTTP_ADMIN_PASS
//   FN_TEST_HTTP_OPERATOR_LOGIN / FN_TEST_HTTP_OPERATOR_PASS   operator with shipments.correct
//   FN_TEST_HTTP_VIEWER_LOGIN / FN_TEST_HTTP_VIEWER_PASS       viewer without shipments.correct
//   FN_TEST_HTTP_ADMIN_TOTP / FN_TEST_HTTP_OPERATOR_TOTP / FN_TEST_HTTP_VIEWER_TOTP
//       base32 2FA key of an account that has 2FA (optional; needed only for accounts that ask for a code)
//
// Run on the WSL test server only:  php tests/crn_po_stage2_http_test.php
// Accounts whose login requires a second factor cannot complete this test; it reports that and stops.

$env = static function (string $k): string { return (string)getenv($k); };
$required = ['FN_TEST_HTTP_BASE', 'FN_TEST_HTTP_DB', 'FN_TEST_HTTP_DSN', 'FN_TEST_HTTP_DBUSER', 'FN_TEST_HTTP_CONFIG',
    'FN_TEST_HTTP_SH', 'FN_TEST_HTTP_ADMIN_LOGIN', 'FN_TEST_HTTP_ADMIN_PASS', 'FN_TEST_HTTP_OPERATOR_LOGIN',
    'FN_TEST_HTTP_OPERATOR_PASS', 'FN_TEST_HTTP_VIEWER_LOGIN', 'FN_TEST_HTTP_VIEWER_PASS'];
$missing = array_filter($required, static fn(string $k): bool => $env($k) === '');
if ($missing !== []) {
    echo "SKIP crn_po stage 2 HTTP test (not configured: " . implode(', ', $missing) . "; run it on the WSL test server only)\n";
    exit(0);
}

$failures = 0; $passes = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures, &$passes): void {
    if ($ok) { $passes++; echo "  ok   $name\n"; return; }
    $failures++; echo "  FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
};

// ---------------------------------------------------------------- safety gates (before any request or write)
$base = rtrim($env('FN_TEST_HTTP_BASE'), '/') . '/';
$host = (string)parse_url($base, PHP_URL_HOST);
if (!in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true)) {
    fwrite(STDERR, "REFUSED: FN_TEST_HTTP_BASE must be a loopback address (got '$host').\n"); exit(2);
}
$dbName = $env('FN_TEST_HTTP_DB');
if (!preg_match('/^fnctrl_test_[A-Za-z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "REFUSED: FN_TEST_HTTP_DB must match fnctrl_test_*.\n"); exit(2);
}
$cfgPath = $env('FN_TEST_HTTP_CONFIG');
if (!is_file($cfgPath) || !is_readable($cfgPath)) {
    fwrite(STDERR, "REFUSED: FN_TEST_HTTP_CONFIG is not a readable file.\n"); exit(2);
}
// Read-only check: every string value under a key that names a database must be the test database. Values are not printed.
$cfg = require $cfgPath;
$dbNames = [];
$walk = static function (mixed $node, string $key) use (&$walk, &$dbNames): void {
    if (is_array($node)) { foreach ($node as $k => $v) { $walk($v, (string)$k); } return; }
    if (is_string($node) && preg_match('/(^|_)(db|database|dbname)$|^name$/i', $key) && str_starts_with($node, 'fnctrl')) {
        $dbNames[] = $node;
    }
};
$walk(is_array($cfg) ? $cfg : [], '');
if ($dbNames === [] || array_diff($dbNames, [$dbName]) !== []) {
    fwrite(STDERR, "REFUSED: config.php does not point only to $dbName.\n"); exit(2);
}

// ---------------------------------------------------------------- helpers
$pdo = new PDO($env('FN_TEST_HTTP_DSN'), $env('FN_TEST_HTTP_DBUSER'), $env('FN_TEST_HTTP_DBPASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec('USE `' . str_replace('`', '', $dbName) . '`');
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "REFUSED: connected database is not $dbName.\n"); exit(2);
}
$sh = $env('FN_TEST_HTTP_SH');

// Everything the test may change for one shipment, as one comparable string (rows ordered by primary key).
$snapshot = static function (PDO $pdo, string $sh): string {
    $out = [];
    foreach (['shipments' => 'sh', 'shipment_refs' => 'sh', 'shipment_refs_archive' => 'sh', 'history' => 'sh'] as $t => $col) {
        $st = $pdo->prepare("SELECT * FROM $t WHERE $col = ? ORDER BY 1");
        $st->execute([$sh]);
        $out[$t] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    return json_encode($out, JSON_THROW_ON_ERROR);
};

// One cookie jar per login. The application redirects a signed-in user away from login.php, so a second login in the
// same jar would silently keep the first account. Each role therefore gets its own jar and every request uses the
// jar of the role that last logged in.
$jarFiles = [];
$newJar = static function () use (&$jarFiles): string {
    $f = tempnam(sys_get_temp_dir(), 'fnc-http-');
    chmod($f, 0600);
    $jarFiles[] = $f;
    return $f;
};
$currentJar = $newJar();
register_shutdown_function(static function () use (&$jarFiles): void { foreach ($jarFiles as $f) { @unlink($f); } });

$http = static function (string $method, string $path, array $form = [], ?string $cookies = null) use ($base, &$currentJar): array {
    $ch = curl_init($base . ltrim($path, '/'));
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIEFILE => $currentJar, CURLOPT_COOKIEJAR => $currentJar, CURLOPT_HEADER => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ];
    if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($form); }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) { throw new RuntimeException('HTTP failed: ' . curl_error($ch)); }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['status' => $status, 'headers' => substr((string)$raw, 0, $size), 'body' => substr((string)$raw, $size)];
};

// Fills a form from its HTML: every named input, select and textarea keeps its current value; $override replaces values.
$formFields = static function (string $html, array $override = []): array {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    $fields = [];
    foreach ($doc->getElementsByTagName('input') as $el) {
        $name = $el->getAttribute('name');
        if ($name === '' || in_array($el->getAttribute('type'), ['submit', 'button', 'checkbox', 'radio'], true)) { continue; }
        $fields[$name] = $el->getAttribute('value');
    }
    foreach ($doc->getElementsByTagName('textarea') as $el) { $fields[$el->getAttribute('name')] = $el->textContent; }
    foreach ($doc->getElementsByTagName('select') as $el) {
        foreach ($el->getElementsByTagName('option') as $opt) {
            if ($opt->hasAttribute('selected')) { $fields[$el->getAttribute('name')] = $opt->getAttribute('value'); break; }
        }
    }
    return array_merge($fields, $override);
};

$errorTexts = static function (string $body): string {
    if (!preg_match_all('/<div class="alert error"[^>]*>(.*?)<\/div>/s', $body, $m)) { return ''; }
    return trim(html_entity_decode(strip_tags(implode(' ', $m[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
};

// Error keys are compared against the message in any of the three languages (the session language is not chosen here).
$langs = [];
foreach (['en', 'pt', 'nl'] as $l) { $langs[$l] = require __DIR__ . '/../lang/' . $l . '.php'; }
// A refused save may answer 200 (message on the page) or with a redirect that carries the message in the session. For a
// redirect, the page it leads to is read on the same session, so the message is found in both cases.
$resultBody = static function (array $res) use ($http, $sh): string {
    if (in_array($res['status'], [301, 302, 303], true)) {
        return $http('GET', 'index.php?p=new&edit=' . rawurlencode($sh))['body'];
    }
    return $res['body'];
};
$errorIs = static function (string $body, string $key) use ($langs, $errorTexts): bool {
    $shown = $errorTexts($body);
    foreach ($langs as $T) { if (isset($T[$key]) && $shown !== '' && str_contains($shown, (string)$T[$key])) { return true; } }
    return false;
};

// ---------------------------------------------------------------- login
// TOTP, as the application computes it (RFC 6238: SHA-1, 30 seconds, 6 digits). The secret is the base32 key shown at
// enrolment, read from an environment variable and never printed. The application refuses a code it has already accepted
// for the same user (totp_last_step), so each login with 2FA waits for a new 30-second step.
$b32Decode = static function (string $v): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(str_replace([' ', '-'], '', rtrim($v, '=')))) as $ch) {
        $n = strpos($alphabet, $ch);
        if ($n === false) { throw new InvalidArgumentException('Invalid base32 TOTP key.'); }
        $bits .= str_pad(decbin($n), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) { $out .= chr((int)bindec(substr($bits, $i, 8))); }
    return $out;
};
$totpCode = static function (string $b32, int $step) use ($b32Decode): string {
    $counter = pack('N2', ($step >> 32) & 0xffffffff, $step & 0xffffffff);
    $hash = hash_hmac('sha1', $counter, $b32Decode($b32), true);
    $offset = ord($hash[19]) & 0x0f;
    $bin = ((ord($hash[$offset]) & 0x7f) << 24) | ((ord($hash[$offset + 1]) & 0xff) << 16)
         | ((ord($hash[$offset + 2]) & 0xff) << 8) | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string)($bin % 1000000), 6, '0', STR_PAD_LEFT);
};
$lastTotpStep = null;

$login = static function (string $user, string $pass, string $totpEnv) use ($http, $formFields, $env, $totpCode, $newJar, &$currentJar, &$lastTotpStep): array {
    $currentJar = $newJar();
    $page = $http('GET', 'login.php');
    $form = $formFields($page['body'], ['login' => $user, 'password' => $pass]);
    $res = $http('POST', 'login.php', $form);
    $loc = preg_match('/^Location:\s*(\S+)/mi', $res['headers'], $m) ? $m[1] : '';
    if (str_contains($loc, 'step=2fa')) {
        $key = $env($totpEnv);
        if ($key === '') { return ['status' => $res['status'], 'location' => $loc, 'needs_totp' => true]; }
        do {
            $step = intdiv(time(), 30);
            if ($lastTotpStep !== null && $step <= $lastTotpStep) { sleep(1); }
        } while ($lastTotpStep !== null && $step <= $lastTotpStep);
        $lastTotpStep = $step;
        $page2 = $http('GET', 'login.php?step=2fa');
        $form2 = $formFields($page2['body'], ['action' => 'verify_2fa', 'code' => $totpCode($key, $step)]);
        $res = $http('POST', 'login.php?step=2fa', $form2);
        $loc = preg_match('/^Location:\s*(\S+)/mi', $res['headers'], $m2) ? $m2[1] : '';
    }
    return ['status' => $res['status'], 'location' => $loc, 'needs_totp' => false];
};

echo "crn_po stage 2 HTTP test against $base (database $dbName)\n";

$admin = $login($env('FN_TEST_HTTP_ADMIN_LOGIN'), $env('FN_TEST_HTTP_ADMIN_PASS'), 'FN_TEST_HTTP_ADMIN_TOTP');
if ($admin['needs_totp']) {
    echo "STOP: the admin account needs a second factor. Set FN_TEST_HTTP_ADMIN_TOTP to its base32 key (never paste it in chat).\n";
    exit(3);
}
$check('admin login reaches the application', $admin['status'] === 302 && !str_contains($admin['location'], 'login.php'), $admin['location']);
$adminPage = $http('GET', 'index.php?p=new&edit=' . rawurlencode($sh));
$check('admin can open the edit page of the test shipment', $adminPage['status'] === 200, 'HTTP ' . $adminPage['status']);
$editBase = $formFields($adminPage['body']);
$firstCrn = null;
foreach ($editBase as $k => $v) { if (preg_match('/^crn\[(\d+)\]$/', (string)$k) && $v !== '') { $firstCrn = $k; break; } }
$check('the test shipment has a CRN to exercise', $firstCrn !== null);
if ($firstCrn === null) { echo "STOP: FN_TEST_HTTP_SH needs a CRN reference.\n"; exit(3); }
$i = (int)preg_replace('/\D/', '', $firstCrn);
$origCrn = (string)$editBase["crn[$i]"];
// A CRN in the application's format: year and month (YYMM) + "NNR" + 6 to 8 digits.
$newCrn = '2611NNR' . random_int(100000, 999999);

// A POST that replaces CRN $i with $newCrn; the caller picks the session through the cookie jar.
$replaceCrn = static function (array $pageFields, string $reason, bool $withToken = true) use ($newCrn, $i, $http, $sh): array {
    $form = $pageFields;
    $form["crn[$i]"] = $newCrn;
    $form['correction_reason'] = $reason;
    $form['submit_action'] = 'both';
    $form['sh'] = $sh;
    $form['edit'] = $sh;
    if (!$withToken) { unset($form['_csrf']); }
    return $http('POST', 'index.php?p=new&edit=' . rawurlencode($sh), $form);
};

// ---------------------------------------------------------------- scenario 1: viewer is refused (no change)
// One cookie jar is used for the whole run: each login replaces the session, so the roles run in sequence.
$viewerLogin = $login($env('FN_TEST_HTTP_VIEWER_LOGIN'), $env('FN_TEST_HTTP_VIEWER_PASS'), 'FN_TEST_HTTP_VIEWER_TOTP');
$check('viewer login reaches the application', $viewerLogin['status'] === 302 && !str_contains($viewerLogin['location'], 'login.php'), 'HTTP ' . $viewerLogin['status'] . ', location "' . $viewerLogin['location'] . '"');
$before = $snapshot($pdo, $sh);
$vGet = $http('GET', 'index.php?p=new&edit=' . rawurlencode($sh));
$check('viewer GET of the correction page is refused (403)', $vGet['status'] === 403, 'HTTP ' . $vGet['status']);
// The token must come from the viewer's own session: a token from another session is refused with 419, not 403.
$vToken = (static function (string $html): string {
    return preg_match('/name="_csrf" value="([^"]+)"/', $html, $t) ? html_entity_decode($t[1], ENT_QUOTES) : '';
})($http('GET', 'index.php')['body']);
$vPost = $replaceCrn(['_csrf' => $vToken], 'HTTP viewer attempt, must be refused');
$check('viewer POST replacing an issued CRN is refused (403)', $vPost['status'] === 403, 'HTTP ' . $vPost['status']);
$check('viewer attempt leaves the database unchanged', $snapshot($pdo, $sh) === $before);

// ---------------------------------------------------------------- scenario 2: operator with shipments.correct
// The operator is the same browser session pattern: a fresh login with its own cookie jar is done by a separate run
// of this test; here the operator is logged in through the operator credentials after the viewer, in its own jar.
$operatorLogin = $login($env('FN_TEST_HTTP_OPERATOR_LOGIN'), $env('FN_TEST_HTTP_OPERATOR_PASS'), 'FN_TEST_HTTP_OPERATOR_TOTP');
$check('operator login reaches the application', $operatorLogin['status'] === 302 && !str_contains($operatorLogin['location'], 'login.php'), 'HTTP ' . $operatorLogin['status'] . ', location "' . $operatorLogin['location'] . '"');
$opPage = $http('GET', 'index.php?p=new&edit=' . rawurlencode($sh));
$opFields = $formFields($opPage['body']);
$before = $snapshot($pdo, $sh);
$opPost = $replaceCrn($opFields, 'operator tries to replace an issued reference now');
$opLocation = preg_match('/^Location:\s*(\S+)/mi', $opPost['headers'], $olm) ? $olm[1] : '';
$check('operator replacing an issued CRN is refused with err_ref_change_admin', $errorIs($resultBody($opPost), 'err_ref_change_admin'), 'HTTP ' . $opPost['status'] . ', location "' . $opLocation . '", shown: "' . $errorTexts($resultBody($opPost)) . '"');
$check('operator attempt leaves the database unchanged', $snapshot($pdo, $sh) === $before);

// ---------------------------------------------------------------- scenario 3: admin, justification too short
$adminAgain = $login($env('FN_TEST_HTTP_ADMIN_LOGIN'), $env('FN_TEST_HTTP_ADMIN_PASS'), 'FN_TEST_HTTP_ADMIN_TOTP');
$adminFields = $formFields($http('GET', 'index.php?p=new&edit=' . rawurlencode($sh))['body']);
$before = $snapshot($pdo, $sh);
$shortPost = $replaceCrn($adminFields, 'short');
$check('admin with a 5-character justification is refused with err_ref_change_reason', $errorIs($resultBody($shortPost), 'err_ref_change_reason'), 'HTTP ' . $shortPost['status'] . ', shown: "' . $errorTexts($resultBody($shortPost)) . '"');
$check('short justification leaves the database unchanged', $snapshot($pdo, $sh) === $before);

// ---------------------------------------------------------------- scenario 4: POST without CSRF token
$noTokenPost = $replaceCrn($adminFields, 'missing token must not change anything', false);
$check('POST without _csrf is refused with 419', $noTokenPost['status'] === 419, 'HTTP ' . $noTokenPost['status']);
$check('POST without _csrf leaves the database unchanged', $snapshot($pdo, $sh) === $before);

// ---------------------------------------------------------------- scenario 5: create POST carrying edit= for an existing shipment
$createPost = $http('POST', 'index.php?p=new', $adminFields + ['edit' => $sh, 'sh_mode' => 'new', 'submit_action' => 'both']);
$check('create POST with edit= pointing at an existing shipment does not alter it', $snapshot($pdo, $sh) === $before,
    'HTTP ' . $createPost['status']);

// ---------------------------------------------------------------- scenario 6: admin, valid justification (accepted)
$archBefore = (int)$pdo->query('SELECT COUNT(*) FROM shipment_refs_archive WHERE sh=' . $pdo->quote($sh))->fetchColumn();
$okPost = $replaceCrn($adminFields, 'HTTP test: admin replaces an issued CRN with a valid justification');
$check('admin with a valid justification is accepted (redirect)', in_array($okPost['status'], [301, 302, 303], true), 'HTTP ' . $okPost['status'] . ', shown: "' . $errorTexts($resultBody($okPost)) . '"');
$archAfter = (int)$pdo->query('SELECT COUNT(*) FROM shipment_refs_archive WHERE sh=' . $pdo->quote($sh))->fetchColumn();
$check('the replaced reference is archived (one more archive row)', $archAfter === $archBefore + 1, "before $archBefore after $archAfter");
$crnNow = $pdo->prepare("SELECT COUNT(*) FROM shipment_refs WHERE sh=? AND ref_type='crn' AND crn_unique=?");
$crnNow->execute([$sh, $newCrn]);
$check('the new CRN is the one stored for the shipment', (int)$crnNow->fetchColumn() === 1);

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
