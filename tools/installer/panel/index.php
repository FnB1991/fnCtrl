<?php
declare(strict_types=1);
/*
 * fnCtrl installer panel: front controller for PHP's built-in web server. Start it with start.sh / start.bat:
 *   php -S 127.0.0.1:8090 tools/installer/panel/index.php
 * It answers only on 127.0.0.1/localhost (a request with any other Host is refused, which also blocks DNS
 * rebinding), and every change needs the per-start token embedded in the page.
 */
require __DIR__ . '/lib.php';

$uri = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if (!preg_match('/^(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/', $host)) { http_response_code(403); header('Content-Type: text/plain'); exit("The installer panel only answers on this computer (http://127.0.0.1).\n"); }
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

// static assets
if (preg_match('#^/assets/(app\.css|app\.js)$#', $uri, $m)) {
    $f = __DIR__ . '/assets/' . $m[1];
    header('Content-Type: ' . (str_ends_with($m[1], '.css') ? 'text/css' : 'application/javascript') . '; charset=utf-8');
    header('Cache-Control: no-cache');
    readfile($f);
    exit;
}

// per-start token (a new one whenever the panel is started again)
$tokenFile = fnp_data('panel-token');
if (!is_file($tokenFile) || filemtime($tokenFile) < (int)(getenv('FNCTRL_PANEL_STARTED') ?: 0)) { $old = umask(0077); file_put_contents($tokenFile, bin2hex(random_bytes(24))); umask($old); }
$token = trim((string)file_get_contents($tokenFile));

$json = static function (array $data, int $code = 200): never { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; };

if (str_starts_with($uri, '/api/')) {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== 'GET') {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && !preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$#', $origin)) $json(['error' => 'Refused (origin).'], 403);
        if (!hash_equals($token, (string)($_SERVER['HTTP_X_PANEL_TOKEN'] ?? ''))) $json(['error' => 'The panel was restarted. Reload the page.'], 403);
    }
    $body = [];
    if ($method === 'POST' && str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) $body = json_decode((string)file_get_contents('php://input'), true) ?: [];

    switch ($method . ' ' . $uri) {
        case 'GET /api/state':
            $history = array_reverse(fnp_read_json(fnp_data('history.json')));
            $json(['version' => FNP_VERSION, 'servers' => fnp_servers(), 'packages' => array_values(array_map(static fn($p) => $p + ['installer' => fnp_package_can_install($p['version'])], fnp_packages())),
                'history' => array_slice($history, 0, 20), 'timezones' => timezone_identifiers_list(), 'zip' => class_exists(ZipArchive::class)]);
        case 'POST /api/servers':
            [$s, $err] = fnp_validate_server($body);
            if (!$s) $json(['error' => $err], 422);
            fnp_save_server($s);
            $json(['ok' => true, 'server' => $s]);
        case 'POST /api/servers/delete':
            fnp_delete_server((string)($body['id'] ?? ''));
            $json(['ok' => true]);
        case 'POST /api/packages':
            $f = $_FILES['package'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) $json(['error' => 'The upload failed. The package must be a ZIP file (check upload_max_filesize if it is large).'], 422);
            [$v, $err] = fnp_store_package((string)$f['tmp_name']);
            if ($v === null) $json(['error' => $err], 422);
            $json(['ok' => true, 'version' => $v]);
        case 'POST /api/install-code':
            $json(['code' => fnp_new_install_code()]);
        case 'POST /api/site-user':
            $d = strtolower(trim((string)($body['domain'] ?? '')));
            $json(['site_user' => preg_match(FNP_DOMAIN_RE, $d) ? fnp_site_user_for($d) : '']);
        case 'POST /api/jobs':
            $type = (string)($body['type'] ?? '');
            if ($type === 'create') {
                [$r, $err] = fnp_validate_install($body);
                if (!$r) $json(['error' => $err], 422);
                $json(['id' => fnp_start_job($r['spec'], $r['answers'])]);
            }
            $server = fnp_server((string)($body['server'] ?? ''));
            if (!$server) $json(['error' => 'Choose a server.'], 422);
            if ($type === 'preflight') $json(['id' => fnp_start_job(['type' => 'preflight', 'server' => $server['id']])]);
            $domain = strtolower(trim((string)($body['domain'] ?? '')));
            if (!preg_match(FNP_DOMAIN_RE, $domain)) $json(['error' => 'Choose an installation.'], 422);
            $version = (string)($body['version'] ?? '');
            $spec = ['type' => $type, 'server' => $server['id'], 'domain' => $domain, 'package' => isset(fnp_packages()[$version]) ? $version : ''];
            if ($type === 'check') $json(['id' => fnp_start_job($spec)]);
            if ($type === 'repair') {
                $actions = array_values(array_intersect(FNP_REPAIR_ACTIONS, (array)($body['actions'] ?? [])));
                if ($actions === []) $json(['error' => 'Nothing to repair.'], 422);
                if (in_array('files', $actions, true) && $spec['package'] === '') $json(['error' => 'Add the official ' . ($version !== '' ? $version : '') . ' package to the panel to restore files.'], 422);
                $json(['id' => fnp_start_job($spec + ['actions' => $actions])]);
            }
            $json(['error' => 'Unknown job.'], 422);
        case 'GET /api/jobs':
            try { $json(fnp_job_events((string)($_GET['id'] ?? ''), max(0, (int)($_GET['since'] ?? 0)))); }
            catch (Throwable $e) { $json(['error' => 'Unknown job.'], 404); }
    }
    $json(['error' => 'Not found.'], 404);
}

if ($uri !== '/' && $uri !== '/index.php') { http_response_code(404); header('Content-Type: text/plain'); exit("Not found\n"); }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$t = htmlspecialchars($token, ENT_QUOTES);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="panel-token" content="<?= $t ?>">
<title>fnCtrl Installer</title>
<link rel="stylesheet" href="/assets/app.css">
<script src="/assets/app.js" defer></script>
</head>
<body>
<div class="page">
<header class="top">
  <div class="brand"><div class="logo">fn</div><div><div class="brand-name">fnCtrl Installer</div><div class="muted small">Local tool · this computer only · panel v<?= FNP_VERSION ?></div></div></div>
  <nav class="tabs" aria-label="Sections">
    <button type="button" class="btn pri" data-tab="install">New installation</button>
    <button type="button" class="btn" data-tab="check">Check &amp; repair</button>
  </nav>
</header>
<div id="toast" class="toast" role="status" aria-live="polite" hidden></div>

<section id="tab-install">
<div class="layout">
<nav class="steps" aria-label="Installation steps"><ol id="stepper"></ol></nav>
<main class="card">

<div class="screen" data-step="1">
  <h1>Server</h1><p class="muted">Choose the CloudPanel server where the new client will be installed.</p>
  <div class="field"><label for="srv-select">Saved servers</label><select id="srv-select"></select></div>
  <fieldset id="srv-form" class="box">
    <legend>Server details</legend>
    <div class="g2">
      <div class="field"><label for="srv-name">Name</label><input id="srv-name" placeholder="VPS EU-01" maxlength="60"></div>
      <div class="field"><label for="srv-host">Host or IP address</label><input id="srv-host" placeholder="203.0.113.10" autocomplete="off"></div>
      <div class="field"><label for="srv-port">SSH port</label><input id="srv-port" inputmode="numeric" value="22"></div>
      <div class="field"><label for="srv-user">SSH user (with passwordless sudo)</label><input id="srv-user" placeholder="ubuntu" autocomplete="off"></div>
    </div>
    <div class="field"><label for="srv-key">SSH private key file (empty = your default key or SSH agent)</label><input id="srv-key" placeholder="~/.ssh/id_ed25519" autocomplete="off"><small>The key stays on this computer. The panel never asks for or saves a server password.</small></div>
    <div class="row-btns"><button type="button" class="btn" id="srv-save">Save server</button><button type="button" class="btn" id="srv-delete">Remove</button><button type="button" class="btn pri" id="srv-test">Test connection</button></div>
  </fieldset>
  <div id="srv-checks" class="list" hidden></div>
</div>

<div class="screen" data-step="2" hidden>
  <h1>Client</h1><p class="muted">Website address and company details. They fill in the sender (box 1), the place of issue (box 21) and the shipment numbers, so the first-access wizard is skipped.</p>
  <div class="g2">
    <div class="field"><label for="c-domain">Domain</label><input id="c-domain" placeholder="cmr.client-company.com" autocomplete="off" spellcheck="false"><small id="c-domain-help">The domain must already point to the server (A record).</small></div>
    <div class="field"><label for="c-siteuser">Site user (CloudPanel)</label><input id="c-siteuser" autocomplete="off" spellcheck="false"><small>Filled in from the domain. 3–32 lowercase letters, digits and hyphens.</small></div>
    <div class="field"><label for="c-company">Company name</label><input id="c-company" maxlength="190"></div>
    <div class="field"><label for="c-prefix">Shipment number prefix</label><input id="c-prefix" maxlength="4" placeholder="NL"><small>1 to 4 capital letters, e.g. NL2612-0001</small></div>
    <div class="field"><label for="c-street">Street and number</label><input id="c-street" maxlength="190"></div>
    <div class="field"><label for="c-postcode">Postcode and city</label><input id="c-postcode" maxlength="190"></div>
    <div class="field"><label for="c-country">Country</label><input id="c-country" maxlength="100"></div>
    <div class="field"><label for="c-place">Place of issue (CMR box 21)</label><input id="c-place" maxlength="80"></div>
    <div class="field"><label for="c-tz">Time zone</label><select id="c-tz"></select></div>
    <div class="field"><label for="c-lang">Default language</label><select id="c-lang"><option value="en">English</option><option value="pt">Português</option><option value="nl">Nederlands</option></select></div>
  </div>
</div>

<div class="screen" data-step="3" hidden>
  <h1>Package and licence</h1><p class="muted">Choose the fnCtrl version to install. The installation code is fixed now, so the licence can be issued in fnAdmin before installing.</p>
  <div class="g2">
    <div class="field"><label for="p-package">fnCtrl package</label><select id="p-package"></select><small id="p-package-help"></small></div>
    <div class="field"><label for="p-upload">Add a package (ZIP of the fnCtrl release)</label><input id="p-upload" type="file" accept=".zip,application/zip"></div>
  </div>
  <div class="g2">
    <div class="field"><label for="l-code">Installation code</label><div class="inline"><input id="l-code" readonly><button type="button" class="btn" id="l-copy">Copy</button><button type="button" class="btn" id="l-new">New code</button></div></div>
    <div class="field"><label for="l-domain">Licence domain</label><input id="l-domain" readonly></div>
  </div>
  <div class="field"><label for="l-text">Licence (optional)</label><textarea id="l-text" rows="5" spellcheck="false" placeholder='Issue the licence in fnAdmin for the installation code and domain above, then paste the whole licence file here. Leave empty to start with the 3-day trial.'></textarea><div class="inline"><input id="l-file" type="file" accept=".json,.lic,.txt,application/json" aria-label="Load a licence file"></div></div>
</div>

<div class="screen" data-step="4" hidden>
  <h1>Administrator</h1><p class="muted">The first account of the client. It is protected: other admins cannot change or remove it.</p>
  <div class="g2">
    <div class="field"><label for="a-login">Login</label><input id="a-login" value="admin" autocomplete="off" spellcheck="false"></div>
    <div class="field"><label for="a-name">Full name</label><input id="a-name" maxlength="120"></div>
    <div class="field"><label for="a-pw">Password</label><input id="a-pw" type="password" autocomplete="new-password"><small>At least 10 characters, with letters and numbers.</small></div>
    <div class="field"><label for="a-pw2">Repeat the password</label><input id="a-pw2" type="password" autocomplete="new-password"></div>
  </div>
  <div class="row-btns"><button type="button" class="btn" id="a-gen">Generate strong password</button><button type="button" class="btn" id="a-show" aria-pressed="false">Show</button></div>
  <label class="check"><input type="checkbox" id="a-must" checked> Ask for a new password at first sign-in</label>
  <label class="check"><input type="checkbox" id="a-2fa" checked> Require two-factor authentication (2FA) for administrators</label>
  <label class="check"><input type="checkbox" id="a-backup"> Daily fnCtrl database backup on the server (cron)</label>
  <label class="check"><input type="checkbox" id="a-demo"> Load demo data (fictional shipments; not for production)</label>
</div>

<div class="screen" data-step="5" hidden>
  <h1>Review</h1><p class="muted">Check everything before installing. Nothing has been changed on the server yet.</p>
  <div id="review" class="list"></div>
  <p class="muted small">The installer refuses to continue if this domain, site user or database already exists. It never touches other sites on the server. If a step fails, everything created in this run is removed.</p>
</div>

<div class="screen" data-step="6" hidden>
  <h1 id="run-title">Installing…</h1><p class="muted" id="run-sub">Keep this window open.</p>
  <div class="bar" aria-hidden="true"><div id="run-bar"></div></div>
  <div id="run-steps" class="list" aria-live="polite"></div>
</div>

<div class="screen" data-step="7" hidden>
  <div id="done"></div>
</div>

<div class="nav" id="wiz-nav"><button type="button" class="btn" id="wiz-back">Back</button><button type="button" class="btn pri" id="wiz-next">Next</button></div>
</main>
</div>
</section>

<section id="tab-check" hidden>
<div class="layout">
<aside class="card side">
  <div class="field"><label for="k-server">Server</label><select id="k-server"></select></div>
  <button type="button" class="btn" id="k-load">Find installations</button>
  <div id="k-sites" class="sites"></div>
</aside>
<main class="card">
  <div id="k-empty"><h1>Check &amp; repair</h1><p class="muted">Choose a server and an installation. The check compares the program files with the official package of the same version (add it under New installation → Package), and looks at migrations, permissions, cron jobs, SSL, licence, PHP, health, backups and disk space. It changes nothing.</p></div>
  <div id="k-main" hidden>
    <div class="head-row"><div><h1 id="k-title"></h1><p class="muted" id="k-sub"></p></div><button type="button" class="btn" id="k-run">Run check</button></div>
    <div class="kpis"><div class="kpi"><b id="k-ok">–</b><span>Passed</span></div><div class="kpi"><b id="k-warn">–</b><span>Warnings</span></div><div class="kpi"><b id="k-err">–</b><span>Problems</span></div></div>
    <div id="k-checks" class="list"></div>
    <div id="k-log" class="list" hidden></div>
    <div class="nav"><p class="muted small">Before a file or database repair, the database is backed up with fnCtrl's own backup and changed files are saved. Repairs never delete shipments, customers or users, and never change config.php.</p><button type="button" class="btn pri" id="k-fixall" disabled>Repair all problems</button></div>
  </div>
</main>
</div>
</section>
</div>
</body>
</html>
