<?php

declare(strict_types=1);
/*
 * 2.10.1 (R12): requests through the REAL front controller (tests/support/probe_router.php): a GET never writes to
 * the database.
 * - ?lang= on a GET changes the session only; the signed-in user's language is saved by the CSRF-checked POST
 *   language-save, which the page sends (data-lang-save);
 * - the multi-CMR PDF writes the print history only on the CSRF-checked POST of the Shipments page.
 */
require __DIR__ . '/_harness.php';

$userDb = ['ALTER TABLE users ADD COLUMN language TEXT', "INSERT INTO users(id,password_hash,language) VALUES(7,'x','en')"];
$user = fn_probe_user(['shipments.print', 'shipments.view', 'dashboard.view']);
$user['user']['language'] = 'en';

// ?lang= on GET: current_lang() itself (the probe router loads a fixed language), with a recording database
require_once dirname(__DIR__) . '/app/core/typed.php';
require_once dirname(__DIR__) . '/app/core/helpers.php';
$GLOBALS['lang_pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$GLOBALS['lang_pdo']->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, language TEXT)");
$GLOBALS['lang_pdo']->exec("INSERT INTO users VALUES(7,'en')");
$GLOBALS['lang_user'] = ['id' => 7, 'login' => 'op1', 'language' => 'en'];
function db(): PDO
{
    return $GLOBALS['lang_pdo'];
}
function current_user(): ?array
{
    return $GLOBALS['lang_user'];
}
$stored = static fn (): string => (string)$GLOBALS['lang_pdo']->query('SELECT language FROM users WHERE id=7')->fetchColumn();
$_SESSION = [];
$_GET = ['lang' => 'pt'];
$lang = current_lang();
check('lang GET: the session language changes', $lang === 'pt' && ($_SESSION['lang'] ?? '') === 'pt');
check('lang GET: the users table is not written', $stored() === 'en');
check('lang GET: the save is left to a POST (lang_save in the session)', ($_SESSION['lang_save'] ?? '') === 'pt');
$_GET = ['lang' => 'en'];
current_lang();
check('lang GET: choosing the stored language needs no save', !isset($_SESSION['lang_save']) && ($_SESSION['lang'] ?? '') === 'en' && $stored() === 'en');
$GLOBALS['lang_user'] = null;
$_GET = ['lang' => 'nl'];
check('lang GET signed out (login page): session only, no save requested', current_lang() === 'nl' && !isset($_SESSION['lang_save']) && $stored() === 'en');
$_GET = [];
$_SESSION = [];

// the POST that saves it
$s = $user;
$s['session'] += ['lang' => 'pt', 'lang_save' => 'pt'];
$r = fn_probe($s + ['method' => 'POST', 'get' => ['p' => 'language-save'], 'post' => ['_csrf' => 'tok', 'lang' => 'pt'], 'headers' => ['Accept' => 'application/json'], 'db' => $userDb, 'dump' => 'SELECT language FROM users WHERE id=7']);
check('language-save POST: 200 ok, stored, lang_save cleared', $r['status'] === 200 && str_contains($r['body'], '"ok":true') && ($r['session']['probe_dump'] ?? '') === 'pt' && !isset($r['session']['lang_save']), $r['status'] . ' ' . $r['body'] . ' ' . json_encode($r['session']));
$r = fn_probe($s + ['method' => 'POST', 'get' => ['p' => 'language-save'], 'post' => ['_csrf' => 'wrong', 'lang' => 'pt'], 'headers' => ['Accept' => 'application/json'], 'db' => $userDb, 'dump' => 'SELECT language FROM users WHERE id=7']);
check('language-save POST without a valid CSRF token: refused (419), nothing stored', $r['status'] === 419 && ($r['session']['probe_dump'] ?? 'en') === 'en', (string)$r['status']);
$r = fn_probe($s + ['method' => 'POST', 'get' => ['p' => 'language-save'], 'post' => ['_csrf' => 'tok', 'lang' => 'nl'], 'headers' => ['Accept' => 'application/json'], 'db' => $userDb, 'dump' => 'SELECT language FROM users WHERE id=7']);
check('language-save POST: only the language chosen in this session can be stored', $r['status'] === 422 && ($r['session']['probe_dump'] ?? 'en') === 'en');
$r = fn_probe(['get' => ['p' => 'language-save'], 'db' => $userDb] + $user);
check('language-save GET: refused', $r['status'] === 405 || $r['status'] === 400, (string)$r['status']);

// multi-CMR PDF
$hist = 'SELECT COUNT(*) FROM history';
$r = fn_probe($user + ['get' => ['p' => 'pdf-cmr-multi', 'sh' => 'NL1,NL2'], 'dump' => $hist]);
check('multi-CMR GET: the PDF is sent', $r['status'] === 200 && $r['body'] === 'pdf' && in_array('cmr_pdf_multi', fn_probe_call_names($r), true));
check('multi-CMR GET: no print history written', ($r['session']['probe_dump'] ?? '') === '0', json_encode($r['session']['probe_dump'] ?? null));
$r = fn_probe($user + ['method' => 'POST', 'get' => ['p' => 'pdf-cmr-multi'], 'post' => ['_csrf' => 'tok', 'sh' => 'NL1,NL2'], 'dump' => $hist]);
check('multi-CMR POST: PDF sent and one history row per printed shipment', $r['status'] === 200 && $r['body'] === 'pdf' && ($r['session']['probe_dump'] ?? '') === '2', $r['status'] . ' ' . json_encode($r['session']['probe_dump'] ?? null));
$r = fn_probe($user + ['method' => 'POST', 'get' => ['p' => 'pdf-cmr-multi'], 'post' => ['_csrf' => 'bad', 'sh' => 'NL1'], 'dump' => $hist]);
check('multi-CMR POST without a valid CSRF token: refused, nothing written', $r['status'] === 419 && ($r['session']['probe_dump'] ?? '0') === '0', (string)$r['status']);
$r = fn_probe(fn_probe_user(['shipments.view']) + ['method' => 'POST', 'get' => ['p' => 'pdf-cmr-multi'], 'post' => ['_csrf' => 'tok', 'sh' => 'NL1'], 'dump' => $hist]);
check('multi-CMR POST without shipments.print: refused, nothing written', $r['status'] === 403 && ($r['session']['probe_dump'] ?? '0') === '0', (string)$r['status']);

// the Shipments view posts the form (source of the view)
$view = (string)file_get_contents(dirname(__DIR__) . '/app/views/shipments.php');
check('Shipments view: the multi-CMR button is a POST form with a CSRF field', str_contains($view, '<form class="inline-form" method="post" action="<?=h(app_url(\'pdf-cmr-multi\'))?>" target="_blank"><?=csrf_field()?>'));
$js = (string)file_get_contents(dirname(__DIR__) . '/public/assets/app.js');
check('app.js: saves the language with a POST to language-save', str_contains($js, "fetch('index.php?p=language-save'") && str_contains($js, "method: 'POST'"));

fn_harness_finish('v2101_get_no_write');
