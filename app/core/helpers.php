<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/settings_values.php';
require_once __DIR__ . '/timezone.php';
require_once __DIR__ . '/product.php';
require_once __DIR__ . '/license.php'; // v1.4.0-pl6
require_once __DIR__ . '/cache.php'; // 2.12.1

function h(mixed $v): string
{
    return htmlspecialchars(to_str($v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
/**
 * UI-02: h() plus a <wbr> break opportunity after each '.', '@', '_' and '-' of an identifier (login, e-mail,
 * event id), so a narrow table column wraps it at its separators instead of painting over the next column or
 * splitting it at an arbitrary letter. Plain words are left whole.
 */
function h_wbr(mixed $v): string
{
    return (string)preg_replace('/([.@_-])(?=.)/u', '$1<wbr>', h($v));
}



/** 2.12.1 (PERF-04): identity of the configured MariaDB database for remembered schema facts; null = do not remember. */
function db_column_cache_scope(): ?string
{
    try {
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }
    $c = to_arr(to_arr($GLOBALS['CONFIG'] ?? [])['db'] ?? []);
    $name = to_str($c['name'] ?? '');
    return $name === '' ? null : hash('sha256', to_str($c['host'] ?? '') . '|' . to_str($c['port'] ?? '') . '|' . $name);
}
/** Check an optional schema column without assuming a migration has completed. */
function db_column_exists(string $table, string $column): bool
{
    /** @var array<string,bool> $cache */
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
        return false;
    }
    $key = $table.'.'.$column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    // 2.12.1 (PERF-04): a column that exists is remembered across requests (storage/cache), so an up-to-date database
    // no longer asks information_schema on every request. Only "exists" is kept: a migration adds columns and never
    // removes one, and running migrations or a database restore clears the file (fn_cache_forget()).
    // The entry names the database it describes (host, port, name of config.php): pointed at another database, the
    // installation starts with an empty list. Only MariaDB/MySQL connections use it.
    $scope = db_column_cache_scope();
    $stored = $scope === null ? null : fn_cache_get('db_columns', FN_DB_COLUMNS_CACHE_SECONDS);
    $known = is_array($stored) && ($stored['scope'] ?? null) === $scope && is_array($stored['columns'] ?? null) ? $stored['columns'] : [];
    if (($known[$key] ?? false) === true) {
        return $cache[$key] = true;
    }
    try {
        $q = db()->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        $q->execute([$table, $column]);
        $exists = (bool)$q->fetchColumn();
        if ($exists && $scope !== null) {
            $known[$key] = true;
            fn_cache_put('db_columns', ['scope' => $scope, 'columns' => $known]);
        }
        return $cache[$key] = $exists;
    } catch (Throwable $e) {
        error_log('[fnControl][db_column_exists] information_schema lookup failed: '.$e->getMessage());
        return $cache[$key] = false;
    }
}

/**
 * Active users available to someone allowed to assign shipment responsibility.
 * @return array<mixed>
 */
function active_responsibility_users(): array
{
    return fetch_rows(pdo_query(db(), "SELECT login,display_name FROM users WHERE active=1 AND deleted_at IS NULL ORDER BY display_name,login"));
}

/**
 * may this actor choose another user as the responsible person? $perm is
 * 'shipments.assign_responsible' (new CMR) or 'loading.assign_responsible' ("Loaded by"). Admin always may;
 * any other role only with the permission (role matrix or per-user override, see can()).
 * @param array<mixed> $actor
 */
function actor_may_assign_responsible(array $actor, string $perm): bool
{
    if (($actor['role'] ?? '') === 'admin') {
        return true;
    }
    return function_exists('can') && can($perm);
}

/**
 * Resolve the responsible login; the requested user is deliberately ignored without the $perm permission.
 * @param array<mixed> $data
 * @param array<mixed> $actor
 */
function resolve_shipment_responsible(array $data, array $actor, string $perm = 'shipments.assign_responsible'): string
{
    $login = to_str($actor['login'] ?? '');
    if (actor_may_assign_responsible($actor, $perm)) {
        $requested = trim(to_str($data['responsible'] ?? $login));
        if ($requested === '') {
            $requested = $login;
        }
        $q = db()->prepare('SELECT login FROM users WHERE login=? AND active=1 AND deleted_at IS NULL LIMIT 1 FOR UPDATE');
        $q->execute([$requested]);
        $active = $q->fetchColumn();
        if (!$active) {
            throw new RuntimeException(t('err_responsible_invalid'));
        }
        return (string)$active;
    }
    return $login;
}



/** Render absolute paths inside the application as paths relative to its root. */
function app_relative_path_text(string $value): string
{
    $lexicalRoot = dirname(__DIR__, 2);
    $realRoot = realpath($lexicalRoot) ?: $lexicalRoot;
    $roots = array_unique([$lexicalRoot, $realRoot]);
    $variants = [];
    foreach ($roots as $root) {
        $variants[] = $root;
        $variants[] = str_replace('\\', '/', $root);
        $variants[] = str_replace('/', '\\', $root);
    }
    $variants = array_unique($variants);
    foreach ($variants as $prefix) {
        $value = str_replace($prefix, '.', $value);
    }
    return $value;
}

/** Version a local public asset by its own modification time for reliable browser cache invalidation. */
function asset_url(string $path): string
{
    $path = ltrim(str_replace('\\', '/', trim($path)), '/');
    if ($path === '' || str_contains($path, '..') || preg_match('~^(?:https?:)?//~i', $path)) {
        return $path;
    }
    $publicRoot = dirname(__DIR__, 2) . '/public/';
    $file = $publicRoot . $path;
    $version = is_file($file) ? (string)filemtime($file) : '1';
    return $path . (str_contains($path, '?') ? '&' : '?') . 'v=' . rawurlencode($version);
}
function clean_spaces(string $value): string
{
    return trim((string)preg_replace('/\\s+/u', ' ', trim($value)));
}
function qty_label(int $n, ?string $lang = null): string
{
    $lang = $lang ?? current_lang();
    $n = max(0, $n);
    $key = $n === 1 ? 'qty_one' : 'qty_other';
    if ($lang === current_lang()) {
        $template = t($key, ['n' => '{n}']);
    } else {
        /** @var array<string,array<mixed>> $catalogs */
        static $catalogs = [];
        if (!isset($catalogs[$lang])) {
            $catalogs[$lang] = in_array($lang, ['en','pt','nl'], true)
                ? to_arr(require dirname(__DIR__, 2) . '/lang/' . $lang . '.php') : [];
        }
        $template = to_str(($catalogs[$lang][$key] ?? ($n === 1 ? '1 carton' : '{n} cartons')));
    }
    return str_replace('{n}', (string)$n, $template);
}
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}
function uuidv4(): string
{
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    } return to_str($_SESSION['_csrf']);
}
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="'.h(csrf_token()).'">';
}
/** A request made by the app's own JavaScript (fetch/XHR), which expects JSON rather than a page or a redirect. */
function request_wants_json(): bool
{
    return str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
}
/**
 * D-2: a POST that reaches the front controller without a signed-in user. A browser form goes to the sign-in page (and
 * back to this page afterwards), the app's own fetch/XHR calls get a machine-readable 401, as for an expired session.
 * Runs before the CSRF check, so a lost session is reported as such instead of as an expired form.
 */
function reject_post_without_session(): never
{
    if (request_wants_json()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'expired' => true, 'login' => true, 'error' => t('session_expired_login')]);
        exit;
    }
    $next = function_exists('login_return_param') ? login_return_param() : '';
    redirect('login.php' . ($next !== '' ? '?' . ltrim($next, '&') : ''));
}
function csrf_check(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $t = to_str($_POST['_csrf'] ?? '');
        if (!hash_equals(csrf_token(), $t)) {
            http_response_code(419);
            $message = function_exists('t') && isset($GLOBALS['T']) ? t('err_csrf_invalid') : 'Invalid CSRF token. Reload and try again.';
            if (request_wants_json()) {
                header('Content-Type: application/json; charset=utf-8');
                exit((string)json_encode(['ok' => false, 'csrf' => true, 'error' => $message]));
            }
            header('Content-Type: text/plain; charset=utf-8');
            exit($message);
        }
    }
}
function flash(string $type, string $message): void
{
    $list = to_arr($_SESSION['_flash'] ?? []);
    $list[] = [$type, $message];
    $_SESSION['_flash'] = $list;
}
/** @return list<array{0:string,1:string}> type and text of each message queued by flash() */
function flashes(): array
{
    $x = to_arr($_SESSION['_flash'] ?? []);
    unset($_SESSION['_flash']);
    $messages = [];
    foreach ($x as $m) {
        $m = to_arr($m);
        $messages[] = [to_str($m[0] ?? ''), to_str($m[1] ?? '')];
    }
    return $messages;
}
function setting(string $key, string $default = ''): string
{
    // the cache is kept only once the whole table was read: a failed read is not remembered as "no settings"
    if (!isset($GLOBALS['_settings_cache'])) {
        $all = [];
        foreach (pdo_query(db(), 'SELECT setting_key, setting_value FROM settings') as $r) {
            $r = to_arr($r);
            $all[to_str($r['setting_key'])] = $r['setting_value'];
        } $GLOBALS['_settings_cache'] = $all;
    }
    return to_str(to_arr($GLOBALS['_settings_cache'])[$key] ?? $default);
}
/** Puts one value into the per-request settings cache (after a write that did not go through save_setting()). */
function settings_cache_put(string $key, string $value): void
{
    $cache = to_arr($GLOBALS['_settings_cache'] ?? []);
    $cache[$key] = $value;
    $GLOBALS['_settings_cache'] = $cache;
}
function save_setting(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key, $value]);
    settings_cache_put($key, $value);
}

/**
 * Logins protected from changes by other users. Managed only by the CLI tool.
 * @return list<string>
 */
function protected_user_logins(): array
{
    $raw = setting('protected_user_logins', '[]');
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    $logins = [];
    foreach ($decoded as $login) {
        if (!is_string($login)) {
            continue;
        }
        $login = mb_strtolower(trim($login));
        if ($login !== '' && preg_match('/^[a-z0-9._-]{2,64}$/', $login)) {
            $logins[$login] = $login;
        }
    }
    return array_values($logins);
}
function is_protected_user_login(string $login): bool
{
    return in_array(mb_strtolower(trim($login)), protected_user_logins(), true);
}
/** @param array<mixed> $protectedLogins */
function assert_protected_user_target_access(string $actorLogin, string $targetLogin, ?array $protectedLogins = null): void
{
    $protectedLogins = $protectedLogins ?? protected_user_logins();
    $protected = array_map(static fn ($v) => mb_strtolower(trim(to_str($v))), $protectedLogins);
    if (in_array(mb_strtolower(trim($targetLogin)), $protected, true) && mb_strtolower(trim($actorLogin)) !== mb_strtolower(trim($targetLogin))) {
        throw new RuntimeException(t('protected_user_locked'));
    }
}
/** @param array<mixed> $logins */
function save_protected_user_logins(array $logins): void
{
    $clean = [];
    foreach ($logins as $login) {
        if (!is_string($login)) {
            continue;
        }
        $login = mb_strtolower(trim($login));
        if ($login !== '' && preg_match('/^[a-z0-9._-]{2,64}$/', $login)) {
            $clean[$login] = $login;
        }
    }
    $clean = array_values($clean);
    sort($clean, SORT_STRING);
    save_setting('protected_user_logins', json_text($clean, JSON_UNESCAPED_SLASHES));
}
function replace_protected_user_login(string $oldLogin, string $newLogin): void
{
    if (!is_protected_user_login($oldLogin)) {
        return;
    }
    $logins = array_values(array_filter(protected_user_logins(), static fn ($login) => $login !== mb_strtolower(trim($oldLogin))));
    $logins[] = $newLogin;
    save_protected_user_logins($logins);
}
function current_lang(): string
{
    $allowed = ['en','pt','nl'];
    $expiredLogin = isset($_GET['expired']) && to_str($_GET['expired']) === '1';
    if (!$expiredLogin && !empty($_GET['lang']) && in_array($_GET['lang'], $allowed, true)) {
        // 2.10.1 (R12): a GET changes the session only. When a signed-in user's stored language differs, the page asks
        // the browser to save it with a POST (CSRF-checked, endpoint language-save), so no GET writes to the database.
        $user = current_user();
        if ($user && to_str($user['language'] ?? '') !== $_GET['lang']) {
            $_SESSION['lang_save'] = $_GET['lang'];
        } else {
            unset($_SESSION['lang_save']);
        }
        $_SESSION['lang'] = $_GET['lang'];
    }
    if (!empty($_SESSION['lang']) && in_array($_SESSION['lang'], $allowed, true)) {
        return $_SESSION['lang'];
    }
    return 'en';
}
/**
 * the text shown to the user for a caught exception. Domain errors (RuntimeException and
 * InvalidArgumentException, whose messages come from t()) are shown as they are. Anything else -- above all a
 * PDOException, which extends RuntimeException and carries table, column and constraint names -- is written to the
 * server log with a reference, and the user sees a generic message with that reference.
 */
require_once __DIR__ . '/errors.php'; // FnInternalError
function user_error_message(Throwable $e, string $context = 'app'): string
{
    // only domain errors are shown, and those carry translated text (t()). Internal errors (FnInternalError,
    // InvalidArgumentException from programming checks, PDOException) are logged with a reference instead.
    if (!($e instanceof PDOException) && !($e instanceof FnInternalError) && $e instanceof RuntimeException) {
        return $e->getMessage();
    }
    $ref = bin2hex(random_bytes(6));
    error_log('[fnControl][' . $context . '][' . $ref . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    // OBS-01: an internal error shown as "unexpected error (reference …)" is counted for the fnAdmin error notice too
    if (function_exists('error_report_record')) {
        try {
            error_report_record($e, $context);
        } catch (Throwable $ignored) {
        }
    }
    return t('err_unexpected', ['ref' => $ref]);
}
/**
 * stores a new upload path in a setting and deletes the file it replaces, so a replaced logo or
 * CMR background is no longer reachable through public/image.php (which serves storage/uploads without a session).
 */
function upload_setting_replace(string $key, string $newRelative): void
{
    $old = setting($key, '');
    save_setting($key, $newRelative);
    if ($old === '' || $old === $newRelative || !str_starts_with($old, 'storage/uploads/') || basename($old) !== substr($old, 16)) {
        return;
    }
    $path = dirname(__DIR__, 2) . '/' . $old;
    if (is_file($path) && !is_link($path)) {
        @unlink($path);
    }
}
/** a count of exactly 1 uses the singular "<key>_one" when the catalogue has one
 * @param array<mixed> $vars
 */
function t(string $key, array $vars = []): string
{
    $T = to_arr($GLOBALS['T'] ?? null);
    $n = $vars['count'] ?? $vars['n'] ?? null;
    if ($n !== null && to_str($n) === '1' && isset($T[$key.'_one'])) {
        $key .= '_one';
    } $value = to_str(($T[$key] ?? $key));
    foreach ($vars as $k => $v) {
        $value = str_replace('{'.$k.'}', to_str($v), $value);
    } return $value;
}
/**
 * Text in a given language (e-mails to another user than the one signed in): en, pt or nl, English when missing.
 * @param array<string,mixed> $vars
 */
function t_lang(string $lang, string $key, array $vars = []): string
{
    /** @var array<string,array<mixed>> $catalogs */
    static $catalogs = [];
    $lang = in_array($lang, ['en', 'pt', 'nl'], true) ? $lang : 'en';
    foreach (array_unique([$lang, 'en']) as $l) {
        if (!isset($catalogs[$l])) {
            $catalogs[$l] = to_arr(require dirname(__DIR__, 2) . '/lang/' . $l . '.php');
        }
    }
    $value = to_str($catalogs[$lang][$key] ?? $catalogs['en'][$key] ?? $key);
    foreach ($vars as $k => $v) {
        $value = str_replace('{' . $k . '}', to_str($v), $value);
    }
    return $value;
}
/** @param array<mixed> $params */
function app_url(string $page = 'dashboard', array $params = []): string
{
    return 'index.php?' . http_build_query(['p' => $page] + $params);
}
function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit(isset($GLOBALS['T']) ? t('err_method_not_allowed') : 'Method not allowed');
    }
}
/**
 * the country table (app/data/countries.php): ISO 3166-1 alpha-2 => [printed English name, accepted spellings].
 * @return array<string,array{0:string,1:list<string>}>
 */
function country_table(): array
{
    /** @var array<string, array{string, list<string>}>|null $table */
    static $table = null;
    if ($table === null) {
        /** @var array<string, array{string, list<string>}> $loaded app/data/countries.php returns the table */
        $loaded = require dirname(__DIR__) . '/data/countries.php';
        $table = $loaded;
    }
    return $table;
}
/**
 * the matching key of a typed country: lower case, accents removed, punctuation folded to single spaces and a leading
 * article dropped ("The Netherlands", "the netherlands", "Netherlands." and "o Brasil" all match one key).
 */
function country_key(string $country): string
{
    $s = trim(str_replace(["\u{2019}", '`'], "'", $country));
    if ($s === '') {
        return '';
    }
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_KD);
        $s = is_string($n) ? (string)preg_replace('/\p{Mn}+/u', '', $n) : $s;
    } else {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        $s = is_string($t) ? $t : $s;
    }
    $s = mb_strtolower($s, 'UTF-8');
    $s = trim((string)preg_replace('/[^a-z0-9]+/', ' ', $s));
    return (string)preg_replace('/^(the|de|het|o|a|os|as) /', '', $s);
}
/**
 * every accepted spelling (key) => ISO code: codes, English/Dutch/Portuguese names and common abbreviations.
 * @return array<string,string>
 */
function country_iso_map(): array
{
    /** @var array<string,string>|null $map */
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (country_table() as $iso => [$name, $aliases]) {
            foreach (array_merge([$iso, $name], $aliases) as $spelling) {
                $key = country_key($spelling);
                if ($key !== '' && !isset($map[$key])) {
                    $map[$key] = $iso;
                }
            }
        }
    }
    return $map;
}
/**
 * the ISO 3166-1 alpha-2 code of a country as typed ("NL", "Holanda", "Duitsland", "D", "UK" ...), or '' when the
 * country is not known. Never guesses a code from the first letters.
 */
function country_iso(string $country): string
{
    return country_iso_map()[country_key($country)] ?? '';
}
/**
 * the ISO code of a party's country: the typed text decides. The stored code is used only when no country text is
 * stored: before 2.7.2 an unknown name got the code of its first two letters ("Kingdom of Spain" -> KI, Kiribati), so a
 * code next to an unknown name is not trusted.
 */
function country_resolve(string $country, string $iso = ''): string
{
    if (trim($country) !== '') {
        return country_iso($country);
    }
    $iso = strtoupper(trim($iso));
    return isset(country_table()[$iso]) ? $iso : '';
}
/**
 * the country of a party as it is saved: [full English name, ISO code] for a known country or abbreviation, else the
 * text as typed with the given code (upper case).
 * @return array{0:string,1:string}
 */
function country_canonical(string $country, string $iso = ''): array
{
    $code = country_resolve($country, $iso);
    if ($code !== '') {
        return [country_name_from_iso($code), $code];
    }
    return [trim($country), strtoupper(trim($iso))];
}
function country_name_from_iso(string $iso): string
{
    return country_table()[strtoupper(trim($iso))][0] ?? '';
}
/**
 * the country as stored and printed: the full English name for every known country or abbreviation
 * ("NL" -> "The Netherlands", "D" -> "Germany"); unknown text is kept as typed (trimmed).
 */
function country_print_name(string $country, string $iso = ''): string
{
    $code = country_resolve($country, $iso);
    return $code !== '' ? country_name_from_iso($code) : trim($country);
}
/**
 * a country as typed or stored ("Netherlands", "Nederland", "NL") shown in the user's language on screen
 * ("Países Baixos" in Portuguese, "The Netherlands" in English). Only countries the table knows are translated; anything
 * else is shown as stored. Printed documents (CMR, labels) always use country_print_name() (English). Without the intl
 * extension the English name is shown.
 */
function country_display_name(string $country, string $iso = ''): string
{
    $country = trim($country);
    $iso = country_resolve($country, $iso);
    if ($iso === '') {
        return $country;
    }
    $lang = function_exists('current_lang') ? current_lang() : 'en';
    // English screens show the same name as the printed documents ("The Netherlands")
    if ($lang === 'en' || !class_exists('Locale')) {
        return country_name_from_iso($iso);
    }
    $locale = ['pt' => 'pt_BR', 'nl' => 'nl'][$lang] ?? 'en';
    $name = (string)Locale::getDisplayRegion('und_' . $iso, $locale);
    return ($name === '' || $name === $iso || $name === 'Unknown Region') ? country_name_from_iso($iso) : $name;
}
function normalize_address_commas(string $value): string
{
    $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    if ($characters === false) {
        return $value;
    }
    $result = '';
    $count = count($characters);
    for ($i = 0; $i < $count; $i++) {
        $character = $characters[$i];
        if ($character === ',' && isset($characters[$i + 1]) && !preg_match('/\\s/u', $characters[$i + 1])) {
            $previous = $i > 0 ? $characters[$i - 1] : '';
            $next = $characters[$i + 1];
            if (!($previous !== '' && ctype_digit($previous) && ctype_digit($next))) {
                $result .= ', ';
                continue;
            }
        }
        $result .= $character;
    }
    return $result;
}

function normalize_crn(string $crn): string
{
    return strtoupper((string)preg_replace('/[\s\-_\.\/]+/u', '', trim($crn)));
}
/**
 * the product name is fixed by the author. It is not a setting: no admin, no settings page and no database
 * value can change it (a stored "app_name" is ignored). Changing it means changing this code.
 */
/** Installed version (VERSION file), e.g. "1.4.0-pl5". */
function is_amazon_name(string $name): bool
{
    return (bool)preg_match('/amazon|amzn|amz/i', $name);
}
function fmt_local(?string $utc): string
{
    if (!$utc) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(app_timezone())->format('d-m-Y H:i');
    } catch (Throwable) {
        return $utc;
    }
}
/*
 * 2.11.0 (R8, owner decision O1): a trusted proxy is an exact address or an IPv4/IPv6 range in CIDR notation
 * ("10.0.0.0/8", "2001:db8::/32"). Ranges wider than /8 (IPv4) or /16 (IPv6) are refused: they would trust most of
 * the internet, and a forwarded header from an untrusted client must never be believed. No provider is assumed: the
 * owner lists the proxies that really sit in front of the installation.
 */
const FN_TRUSTED_PROXY_MIN_PREFIX = [4 => 8, 16 => 16];
/** one trusted-proxy entry in its normal form ("203.0.113.0/24", "2001:db8::/32", "10.97.0.1"), or null when invalid */
function trusted_proxy_entry(string $item): ?string
{
    $item = strtolower(trim($item));
    if ($item === '') {
        return null;
    }
    $parts = explode('/', $item);
    if (count($parts) > 2) {
        return null;
    }
    $bin = @inet_pton($parts[0]);
    if ($bin === false || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
        return null;
    }
    $max = strlen($bin) * 8;
    if (count($parts) === 1) {
        return (string)inet_ntop($bin);
    }
    if (!ctype_digit($parts[1]) || (int)$parts[1] > $max || (int)$parts[1] < FN_TRUSTED_PROXY_MIN_PREFIX[strlen($bin)]) {
        return null;
    }
    $bits = (int)$parts[1];
    if ($bits === $max) {
        return (string)inet_ntop($bin);
    }
    // the network address of the range (host bits cleared), so "10.1.2.3/8" is stored as "10.0.0.0/8"
    for ($i = 0; $i < strlen($bin); $i++) {
        $keep = max(0, min(8, $bits - $i * 8));
        $bin[$i] = chr(ord($bin[$i]) & ((0xFF << (8 - $keep)) & 0xFF));
    }
    return inet_ntop($bin) . '/' . $bits;
}
/**
 * the entries of a trusted-proxy text that are not valid (shown to the administrator when saving).
 * @return list<string>
 */
function trusted_proxy_invalid(string $configured): array
{
    $bad = [];
    foreach (preg_split('/[,\s]+/', trim($configured)) ?: [] as $item) {
        if (trim($item) !== '' && trusted_proxy_entry($item) === null) {
            $bad[] = trim($item);
        }
    }
    return $bad;
}
/** @return list<string> */
function trusted_proxy_list(?string $configured = null): array
{
    $configured = $configured ?? setting('trusted_proxies', '127.0.0.1,::1,10.97.0.1');
    $items = preg_split('/[,\s]+/', trim($configured)) ?: [];
    $valid = [];
    foreach ($items as $item) {
        $entry = trusted_proxy_entry($item);
        if ($entry !== null) {
            $valid[] = $entry;
        }
    }
    return array_values(array_unique($valid));
}
/** 2.11.0: whether $ip is inside $cidr ("a.b.c.d/n", "x::/n") or equal to it (a plain address); never across IPv4/IPv6 */
function ip_in_cidr(string $ip, string $cidr): bool
{
    $ipBin = @inet_pton(trim($ip));
    $parts = explode('/', strtolower(trim($cidr)), 2);
    $netBin = @inet_pton($parts[0]);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
        return false;
    }
    $bits = isset($parts[1]) ? (ctype_digit($parts[1]) ? (int)$parts[1] : -1) : strlen($netBin) * 8;
    if ($bits < 0 || $bits > strlen($netBin) * 8) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    if (strncmp($ipBin, $netBin, $bytes) !== 0) {
        return false;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}
/**
 * 2.11.0 (R8): whether the direct connection comes from a trusted proxy (exact address or CIDR range).
 * @param list<string> $trustedProxies
 */
function ip_is_trusted_proxy(string $remote, array $trustedProxies): bool
{
    if ($remote === '' || filter_var($remote, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    foreach ($trustedProxies as $entry) {
        if (ip_in_cidr($remote, $entry)) {
            return true;
        }
    }
    return false;
}
/**
 * the forwarded client address (Cloudflare's CF-Connecting-IP) is used only when the installation
 * says it sits behind Cloudflare (setting client_ip_header = 'cf-connecting-ip') AND the request comes from a trusted
 * proxy. New installations default to the direct connection address; migration 029 keeps the previous behaviour for
 * existing installations, so nobody's lockouts or audit addresses change on upgrade.
 */
function client_ip_header_mode(): string
{
    $m = function_exists('setting') ? setting('client_ip_header', '') : '';
    return $m === 'cf-connecting-ip' ? $m : '';
}
/**
 * @param array<mixed> $server
 * @param list<string> $trustedProxies
 */
function client_ip_from_server(array $server, array $trustedProxies, ?string $headerMode = null): ?string
{
    $remote = trim(to_str($server['REMOTE_ADDR'] ?? ''));
    if ($remote === '' || filter_var($remote, FILTER_VALIDATE_IP) === false) {
        return null;
    }
    if (($headerMode ?? client_ip_header_mode()) === 'cf-connecting-ip' && ip_is_trusted_proxy($remote, $trustedProxies)) {
        $forwarded = trim(to_str($server['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
            return $forwarded;
        }
    }
    return $remote;
}
/**
 * @param array<mixed> $server
 * @return array<mixed>
 */
function client_ip_info(?array $server = null): array
{
    $server ??= $_SERVER;
    $remote = trim(to_str($server['REMOTE_ADDR'] ?? ''));
    $trusted = trusted_proxy_list();
    $isTrusted = ip_is_trusted_proxy($remote, $trusted);
    return ['remote_addr' => $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '—',
        'trusted_proxy' => $isTrusted, 'client_ip' => client_ip_from_server($server, $trusted) ?? '—'];
}
/**
 * @param array<mixed> $server
 * @param list<string>|null $trustedProxies
 */
function client_ip(?array $server = null, ?array $trustedProxies = null, ?string $headerMode = null): ?string
{
    $server ??= $_SERVER;
    $trustedProxies ??= trusted_proxy_list();
    return client_ip_from_server($server, $trustedProxies, $headerMode);
}

/**
 * 2.11.0 (R9): runs $job after the answer has been sent to the browser when the server can do that (PHP-FPM:
 * fastcgi_finish_request(), LiteSpeed: litespeed_finish_request()); otherwise at once, as before. The session is
 * written first, so the browser can go on while the job runs. Tests collect the jobs in $GLOBALS['FN_TEST_AFTER_RESPONSE']
 * (an array, only under the test bootstrap) and run them themselves.
 */
function fn_after_response(callable $job): void
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && is_array($GLOBALS['FN_TEST_AFTER_RESPONSE'] ?? null)) {
        $GLOBALS['FN_TEST_AFTER_RESPONSE'][] = $job;
        return;
    }
    $finish = PHP_SAPI === 'cli' ? null : (function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request' : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : null));
    if ($finish === null) {
        $job();
        return;
    }
    register_shutdown_function(static function () use ($job, $finish): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $finish();
        try {
            $job();
        } catch (Throwable $e) {
            error_log('[fnControl] after-response job: ' . $e->getMessage());
        }
    });
}
/**
 * GDPR data minimisation (v1.7.0, A-01): the history table is append-only (history_no_update /
 * history_no_delete triggers reject any UPDATE or DELETE), so an IP address once written to it can
 * never be scrubbed later. Earlier versions tried to NULL it out after 90 days with an UPDATE; against
 * a database that actually has the append-only triggers (as production does) that UPDATE always threw
 * and was silently swallowed, so the IP was never really removed. The fix is to never write more than
 * the network portion to begin with: history_ip_for_storage() truncates every IP before it reaches
 * add_history()/login_security_history()/totp_complete_login(), so there is nothing left to clean up
 * after the fact. privacy_housekeeping() keeps the other time-based deletes (login_attempts,
 * trusted_devices), which are ordinary mutable tables, not append-only ones.
 */
function history_ip_for_storage(?string $ip): ?string
{
    if ($ip === null || $ip === '') {
        return null;
    }
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return null;
    }
    if (strlen($bin) === 4) { // IPv4: zero the last octet (keep /24)
        $bin[3] = "\0";
    } else { // IPv6: keep only the first 64 bits (/64), zero the rest
        for ($i = 8; $i < 16; $i++) {
            $bin[$i] = "\0";
        }
    }
    $truncated = @inet_ntop($bin);
    return $truncated === false ? null : $truncated;
}
/** All retention rules in one place: login attempts 30 days, expired trusted devices. History IPs are
 *  truncated at write time (history_ip_for_storage()) and need no later cleanup; see the note above. */
/** days after which a printed, not loaded shipment counts as overdue (Settings, 1-60, default 2). */
function stale_pending_days(): int
{
    $d = (int)setting('stale_pending_days', '2');
    return max(1, min(60, $d ?: 2));
}
function privacy_housekeeping(): void
{
    try {
        db()->exec("DELETE FROM login_attempts WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY");
    } catch (Throwable $e) {
    }
    try {
        db()->exec("DELETE FROM trusted_devices WHERE expires_at < UTC_TIMESTAMP()");
    } catch (Throwable $e) { /* migration 015 may not have run yet */
    }
    // sessions nobody used for 2 days are past every session limit (at most 24 hours) and are removed
    try {
        db()->exec("DELETE FROM user_sessions WHERE last_seen_at < UTC_TIMESTAMP() - INTERVAL 2 DAY");
    } catch (Throwable $e) {
    }
    // DB-02: history is append-only and is never pruned here (see settings_values.php)
    // backups past their retention are removed even when no new backup is made
    try {
        require_once __DIR__ . '/backup_crypto.php';
        backup_prune(dirname(__DIR__, 2) . '/storage/backups', backup_retention_days());
    } catch (Throwable $e) {
    }
}
/** Runs privacy_housekeeping() at most once a day from normal traffic; bin/fncontrol-housekeeping.php covers idle days via cron. */
function privacy_housekeeping_daily(): void
{
    try {
        $last = (int)setting('privacy_housekeeping_at', '0');
        if ($last > time() - 86400) {
            return;
        }
        save_setting('privacy_housekeeping_at', (string)time());
        privacy_housekeeping();
    } catch (Throwable $e) { /* housekeeping never blocks a page */
    }
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    $u = current_user();
    $eventId = $eventId ?? uuidv4();
    db()->prepare('INSERT INTO history(event_id,ts,user_login,sh,event_type,previous_value,new_value,revision,source,details,ip_address) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$eventId, gmdate('Y-m-d H:i:s'), $u['login'] ?? 'system', $sh, $type,
            is_scalar($before) ? (string)$before : ($before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE)),
            is_scalar($after) ? (string)$after : ($after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE)),
            $rev, $source, $details, history_ip_for_storage(client_ip())]);
    return $eventId;
}

/**
 * Record a complete, reversible customer/carrier audit event.
 * @param array<mixed> $before
 * @param array<mixed> $after
 */
function audit_party_change(string $kind, int $id, ?array $before, ?array $after, string $event, ?string $sh = null, string $context = '', string $source = 'web'): void
{
    $fields = $kind === 'customer'
        ? ['company','street','postcode_city','country','country_iso','vat_number','active']
        : ['name','contact','phone','email','notes','active'];
    $pick = static function (?array $row) use ($fields): ?array {
        if ($row === null) {
            return null;
        }
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = array_key_exists($field, $row) ? $row[$field] : null;
        }
        if ($out['active'] !== null) {
            $out['active'] = to_int($out['active']);
        }
        return $out;
    };
    $b = $pick($before);
    $a = $pick($after);
    $changed = [];
    foreach ($fields as $field) {
        if (($b[$field] ?? null) !== ($a[$field] ?? null)) {
            $changed[] = $field;
        }
    }
    $details = $kind.' #'.$id.($context !== '' ? '; '.$context : '').'; changed: '.($changed ? implode(', ', $changed) : 'none');
    add_history($sh, $event, $b, $a, null, $details, $source);
}

/* F-09: a short blocklist of the most common weak passwords that would otherwise still pass the length/letters-
 * and-numbers rule above (e.g. "password123" is 11 characters with both letters and digits). This is a floor,
 * not a full breached-password check (that would need an external list/API this installer cannot depend on) --
 * it only catches the handful of passwords an attacker tries first against every account. Compared
 * case-insensitively, with common separators/leet substitutions stripped first. */
const FN_WEAK_PASSWORDS = [
    'password','password1','password123','letmein','letmein123','qwerty','qwerty123','admin','admin123',
    'welcome','welcome123','changeme','iloveyou','123456789','12345678','111111','000000','abc123','abcd1234',
];
/** Lowercases, strips common separators, and folds a handful of leet substitutions, so "P@ssw0rd_123" and
 * "password123" compare equal against FN_WEAK_PASSWORDS. Applied to both sides of the comparison. */
function password_fold_for_weak_check(string $pw): string
{
    $folded = strtolower(str_replace(['_','-','.',' '], '', $pw));
    return strtr($folded, ['0' => 'o','1' => 'i','3' => 'e','4' => 'a','5' => 's','7' => 't','@' => 'a','$' => 's']);
}
require_once __DIR__ . '/passwords.php'; // fn_password_hash() and friends
function password_problem(string $pw): ?string
{
    if (strlen($pw) < 10) {
        return t('password_too_short');
    }
    if (strlen($pw) > FN_PASSWORD_MAX_LENGTH) {
        return t('password_too_long', ['max' => FN_PASSWORD_MAX_LENGTH]);
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
        return t('password_letters_numbers');
    }
    $folded = password_fold_for_weak_check($pw);
    foreach (FN_WEAK_PASSWORDS as $weak) {
        if ($folded === password_fold_for_weak_check($weak)) {
            return t('password_too_common');
        }
    }
    return null;
}
/** @return array<mixed> */
function parse_csv_rows(string $file): array
{
    $rows = [];
    $fh = fopen($file, 'rb');
    if (!$fh) {
        return $rows;
    }
    $headers = fgetcsv($fh);
    if (!$headers) {
        fclose($fh);
        return $rows;
    }
    $headers = array_map(fn ($x) => trim(preg_text('/^\xEF\xBB\xBF/', '', (string)$x)), $headers);
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) === count($headers)) {
            $rows[] = array_combine($headers, $r);
        }
    }
    fclose($fh);
    return $rows;
}

function pallet_token(string $code): string
{
    $cfg = config_value('app', 'app_secret') ?? '';
    if (!is_string($cfg) || strlen($cfg) < 32) {
        throw new RuntimeException(t('err_secret_missing'));
    }
    $raw = hash_hmac('sha256', $code, $cfg, true);
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($raw) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) === 5) {
            $out .= alphabet_char($alphabet, bits_to_int($chunk));
            if (strlen($out) === 6) {
                break;
            }
        }
    }
    return $out;
}
/**
 * Next manual SH number. runs INSIDE the caller's shipment transaction (after GET_LOCK), so the counter
 * row lock and the shipment insert commit or roll back together and a failed save no longer burns a number.
 */
function sh_manual_next(PDO $pdo): string
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('sh_manual_next() must run inside the shipment transaction');
    }
    $period = (new DateTimeImmutable('now', app_timezone()))->format('ym');
    $prefix = setting('sh_prefix', 'NL');
    $pdo->prepare('INSERT IGNORE INTO sh_counters(period,last_no) VALUES(?,0)')->execute([$period]);
    $q = $pdo->prepare('SELECT last_no FROM sh_counters WHERE period=? FOR UPDATE');
    $q->execute([$period]);
    $n = (int)$q->fetchColumn() + 1;
    $pdo->prepare('UPDATE sh_counters SET last_no=? WHERE period=?')->execute([$n,$period]);
    return $prefix.$period.'M'.str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

function add_print_history_once(string $sh, string $eventType): void
{
    $u = current_user();
    $q = db()->prepare('SELECT id FROM history WHERE sh=? AND event_type=? AND user_login=? AND ts>=UTC_TIMESTAMP()-INTERVAL 10 MINUTE LIMIT 1');
    $q->execute([$sh,$eventType,$u['login'] ?? '']);
    if (!$q->fetchColumn()) {
        add_history($sh, $eventType);
    }
}

function ini_bytes(string $key): int
{
    $value = trim((string)ini_get($key));
    if ($value === '') {
        return PHP_INT_MAX;
    } $unit = strtolower(substr($value, -1));
    $number = (float)$value;
    return (int)match($unit) {
        'g' => (int)($number * 1024 * 1024 * 1024),'m' => (int)($number * 1024 * 1024),'k' => (int)($number * 1024),default => (int)$number
    };
}


/** weight for a KPI card: thousands separator, decimals only when there are any ("3,645 kg", "1,250.5 kg"; PT/NL "3.645 kg"). */
function format_weight_compact(mixed $value): string
{
    $en = current_lang() === 'en';
    $v = round(to_float($value), 2);
    $decimals = abs($v - round($v)) < 0.005 ? 0 : (abs($v * 10 - round($v * 10)) < 0.05 ? 1 : 2);
    return number_format($v, $decimals, $en ? '.' : ',', $en ? ',' : '.').' kg';
}
function format_weight(mixed $value, bool $unit = true): string
{
    $decimal = current_lang() === 'en' ? '.' : ',';
    $formatted = number_format(to_float($value), 2, $decimal, '');
    return $unit ? $formatted.' kg' : $formatted;
}

/** @return array<mixed> */
function display_user_identity(string $login): array
{
    /** @var array<string,array{name:string,login:string}> $cache */
    static $cache = [];
    if (isset($cache[$login])) {
        return $cache[$login];
    }
    try {
        $q = db()->prepare('SELECT display_name,login FROM users WHERE login=? LIMIT 1');
        $q->execute([$login]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if ($r) {
            return $cache[$login] = ['name' => to_str($r['display_name']),'login' => to_str($r['login'])];
        }
    } catch (Throwable) {
    }
    return $cache[$login] = ['name' => $login,'login' => $login];
}

/**
 * carriers CSV import (insert new names, update existing ones by name).
 * Only the address columns present in the CSV header are written; an address column missing from the
 * file keeps the stored value. $onRow(int $id, ?array $before, ?array $after) is called per row (audit).
 *
 * @param list<string> $head
 * @param iterable<array<int,string|null>> $rows
 */
/**
 * SEC-04: a LIKE pattern that matches $text literally anywhere, for use with ESCAPE '!'. The escape character is '!'
 * rather than a backslash, so the SQL means the same whatever the server's sql_mode (NO_BACKSLASH_ESCAPES) is.
 */
function sql_like_contains(string $text): string
{
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
}

/** DUP-05: the CSV formula-injection guard of every export: a cell starting with = + @ - (after spaces) gets a leading apostrophe. */
function csv_safe_cell(mixed $value): string
{
    $value = to_str($value);
    return preg_match('/^[\x00-\x20]*[=+@\-]/u', $value) ? "'".$value : $value;
}
/** 2.9.0: the separator of the shipment and analytics CSV exports (General settings): ',' or ';' (Excel in most European locales) */
function csv_separator(): string
{
    return setting('csv_separator', ',') === ';' ? ';' : ',';
}
/**
 * 2.9.0: starts a CSV export that Excel opens correctly: a UTF-8 byte order mark first, so accented names are not
 * garbled. Customer and carrier exports stay plain (they are read back by the import).
 * @param resource $out
 */
function csv_export_begin($out): void
{
    fwrite($out, "\xEF\xBB\xBF");
}
/**
 * 2.9.0: one row of a shipment or analytics export, with the formula guard and the configured separator.
 * @param resource $out
 * @param array<mixed> $cells
 */
function csv_export_row($out, array $cells): void
{
    fputcsv($out, array_map('csv_safe_cell', $cells), csv_separator());
}
/** undo the export's formula guard (a leading apostrophe before = + @ -) on import. */
function csv_unescape_cell(?string $value): string
{
    $value = (string)$value;
    return preg_replace("/^(\\s*)'(?=\\s*[=+@-])/u", '$1', $value, 1) ?? $value;
}
/**
 * @param array<mixed> $head
 * @param iterable<mixed> $rows
 * @param list<int>|null $skippedLines receives the file line numbers of skipped rows
 * @param-out list<int> $skippedLines
 */
function carrier_csv_import(PDO $pdo, array $head, iterable $rows, bool $hasAddrColumns, ?callable $onRow = null, ?array &$skippedLines = null): int
{
    // BUG-03: a row with the wrong number of columns is skipped and reported (file line number), like the customers
    // import; before, the import stopped silently at the first such row.
    $skippedLines = [];
    $line = 1;
    $head = array_map(fn ($x) => trim(to_str(preg_replace('/^\xEF\xBB\xBF/', '', to_str($x)))), $head);
    $addrLen = ['street' => 150,'postcode_city' => 150,'country' => 80];
    $addrCols = $hasAddrColumns ? array_values(array_filter(array_keys($addrLen), fn (string $c) => in_array($c, $head, true))) : [];
    $cols = array_merge(['name','contact','phone','email','notes'], $addrCols);
    $update = array_map(fn (string $c) => $c.'=VALUES('.$c.')', array_slice($cols, 1));
    $st = $pdo->prepare('INSERT INTO carriers('.implode(',', $cols).') VALUES('.implode(',', array_fill(0, count($cols), '?')).') ON DUPLICATE KEY UPDATE '.implode(',', $update));
    $find = $pdo->prepare('SELECT * FROM carriers WHERE name=? LIMIT 1');
    $byId = $pdo->prepare('SELECT * FROM carriers WHERE id=?');
    $n = 0;
    foreach ($rows as $r) {
        $r = to_arr($r);
        $line++;
        if (count($r) !== count($head)) {
            $skippedLines[] = $line;
            continue;
        }
        $x = array_combine($head, $r);
        $v = [trim(to_str($x['name'] ?? '')),trim(to_str($x['contact'] ?? '')),trim(to_str($x['phone'] ?? '')),trim(to_str($x['email'] ?? '')),trim(to_str($x['notes'] ?? ''))];
        foreach ($addrCols as $c) {
            $v[] = mb_substr(trim(to_str($x[$c] ?? '')), 0, $addrLen[$c]);
        }
        $find->execute([$v[0]]);
        $before = $find->fetch(PDO::FETCH_ASSOC) ?: null;
        $find->closeCursor();
        $st->execute($v);
        $id = $before ? to_int($before['id']) : to_int($pdo->lastInsertId());
        $byId->execute([$id]);
        $after = $byId->fetch(PDO::FETCH_ASSOC) ?: null;
        $byId->closeCursor();
        if ($onRow) {
            $onRow($id, $before, $after);
        }
        $n++;
    }
    return $n;
}
