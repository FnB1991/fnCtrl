<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/timezone.php';

require_once __DIR__ . '/sql_statements.php';
require_once __DIR__ . '/passwords.php'; // 2.3.0 (F-08)

/*
 * fnControl installation recipe (v1.4.0-pl1). One recipe, used by bin/fncontrol-install.php (and later by the
 * web installer with an installation code). It never installs over an existing system:
 *   - refuses when config.php exists;
 *   - refuses when the database already has tables.
 * Order: checks -> storage -> tables (schema.sql) -> 001..009 recorded -> CMR positions -> migrations 010+ ->
 *        settings -> first admin (temporary password, must change it, 2FA forced for admins) -> 2FA key ->
 *        optional demo data -> config.php written LAST (so a failed run never leaves a "configured" system).
 */

const FN_INSTALL_MIN_PHP = '8.3.0';
const FN_INSTALL_EXTENSIONS = ['pdo_mysql', 'sodium', 'mbstring', 'gd', 'zlib', 'json', 'posix', 'zip', 'fileinfo'];
const FN_INSTALL_STORAGE = ['backups', 'migrations', 'secrets', 'updates', 'uploads', 'verification'];
/** Data parts of 001..009 that schema.sql and data/cmr_field_positions_mm.csv do not contain (all idempotent). */
const FN_INSTALL_DATA_MIGRATIONS = ['009_cmr_carton_unit.sql'];
/** installation code format (same as license_install_code()). */
const FN_INSTALL_ID_RE = '/^FNC(-[0-9A-HJKMNP-TV-Z]{4}){4}$/';
/** company settings an answers file may preset (setting key => max length), as in the first-access wizard. */
const FN_INSTALL_COMPANY_FIELDS = ['sender_name' => 190, 'sender_street' => 190, 'sender_postcode_city' => 190, 'sender_country' => 100, 'place_city' => 80];

/**
 * Checks that need no database. Each item: ['key'=>string,'ok'=>bool,'detail'=>string].
 *
 * @param array<string,bool>|null $loadedExtensions override for tests
 * @return list<array{key:string,ok:bool,detail:string}>
 */
function install_preflight(string $root, ?string $phpVersion = null, ?array $loadedExtensions = null): array
{
    $phpVersion = $phpVersion ?? PHP_VERSION;
    $out = [];
    $out[] = ['key' => 'php', 'ok' => version_compare($phpVersion, FN_INSTALL_MIN_PHP, '>='), 'detail' => $phpVersion . ' (>= ' . FN_INSTALL_MIN_PHP . ')'];
    foreach (FN_INSTALL_EXTENSIONS as $ext) {
        $ok = $loadedExtensions !== null ? !empty($loadedExtensions[$ext]) : extension_loaded($ext);
        $out[] = ['key' => 'ext_' . $ext, 'ok' => $ok, 'detail' => $ext];
    }
    // is_link(): a dangling symlink makes file_exists() false, but it still marks an existing setup
    $out[] = ['key' => 'no_config', 'ok' => !file_exists($root . '/config.php') && !is_link($root . '/config.php'), 'detail' => 'config.php'];
    $storage = $root . '/storage';
    $writable = is_dir($storage) ? is_writable($storage) : is_writable($root);
    $out[] = ['key' => 'storage', 'ok' => $writable && !is_link($storage), 'detail' => $storage];
    $out[] = ['key' => 'schema', 'ok' => is_file($root . '/sql/schema.sql'), 'detail' => 'sql/schema.sql'];
    return $out;
}

/** @param list<array{key:string,ok:bool,detail:string}> $checks */
function install_preflight_ok(array $checks): bool
{
    foreach ($checks as $c) {
        if (!$c['ok']) {
            return false;
        }
    }
    return true;
}

/**
 * Validates the answers. Returns a list of error keys (empty = valid). Passwords are not part of $in.
 *
 * @param array<string,mixed> $in
 * @return list<string>
 */
function install_validate(array $in): array
{
    $e = [];
    if (!preg_match('/^[A-Za-z0-9._-]{1,253}$/', to_str($in['db_host'] ?? ''))) {
        $e[] = 'install_err_db_host';
    }
    $port = filter_var($in['db_port'] ?? 3306, FILTER_VALIDATE_INT);
    if ($port === false || $port < 1 || $port > 65535) {
        $e[] = 'install_err_db_port';
    }
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', to_str($in['db_name'] ?? ''))) {
        $e[] = 'install_err_db_name';
    }
    if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', to_str($in['db_user'] ?? ''))) {
        $e[] = 'install_err_db_user';
    }
    $url = to_str($in['base_url'] ?? '');
    if (!preg_match('#^https://[a-z0-9.-]+(:\d{2,5})?(/[A-Za-z0-9._~/-]*)?$#i', $url)) {
        $e[] = 'install_err_base_url';
    }
    if (!in_array(to_str($in['timezone'] ?? ''), timezone_identifiers_list(), true)) {
        $e[] = 'install_err_timezone';
    }
    if (!in_array(to_str($in['lang'] ?? ''), ['en', 'pt', 'nl'], true)) {
        $e[] = 'install_err_lang';
    }
    if (!preg_match('/^[a-z0-9._-]{2,64}$/', to_str($in['admin_login'] ?? ''))) {
        $e[] = 'install_err_admin_login';
    }
    $name = trim(to_str($in['admin_name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) {
        $e[] = 'install_err_admin_name';
    }
    $mail = trim(to_str($in['admin_email'] ?? ''));
    // 2.13.0: required -- the installation registers with the supplier, who needs a contact for it
    if ($mail === '' || filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
        $e[] = 'install_err_admin_email';
    }
    // optional answers that only an answers file (--answers) can give
    if (isset($in['admin_password']) && (!is_string($in['admin_password']) || password_problem($in['admin_password']) !== null)) {
        $e[] = 'install_err_admin_password';
    }
    if (isset($in['install_id']) && (!is_string($in['install_id']) || !preg_match(FN_INSTALL_ID_RE, $in['install_id']))) {
        $e[] = 'install_err_install_id';
    }
    if (isset($in['sh_prefix']) && (!is_string($in['sh_prefix']) || !preg_match('/^[A-Z]{1,4}$/', $in['sh_prefix']))) {
        $e[] = 'install_err_sh_prefix';
    }
    foreach (FN_INSTALL_COMPANY_FIELDS as $k => $max) {
        if (!isset($in[$k])) {
            continue;
        }
        if (!is_string($in[$k]) || mb_strlen(trim($in[$k])) > $max || preg_match('/[\x00-\x1F\x7F]/', $in[$k])) {
            $e[] = 'install_err_company';
        }
    }
    if (isset($in['place_city']) && trim(to_str($in['place_city'])) !== '' && !isset($in['sender_name'])) {
        $e[] = 'install_err_company';
    }
    // 2.12.1: network answers (answers file only)
    if (isset($in['behind_cloudflare']) && !is_bool($in['behind_cloudflare'])) {
        $e[] = 'install_err_network';
    }
    if (isset($in['trusted_proxies'])) {
        $tp = $in['trusted_proxies'];
        if (!is_string($tp) || strlen($tp) > 4000 || trim($tp) === '' || trusted_proxy_invalid($tp) !== [] || trusted_proxy_list($tp) === []) {
            $e[] = 'install_err_network';
        }
    }
    return array_values(array_unique($e));
}

/**
 * reads an answers file written for one installation. The file holds the database and admin
 * passwords, so it must be a regular file (not a link) owned by the user running the installer and readable by that
 * user only (0600 or 0400). It is deleted as soon as it has been read, whether it is valid or not.
 *
 * Format (JSON): {"format":"fnctrl-install-answers","v":1,"lang":"en","base_url":"https://…","timezone":"…",
 *   "db":{"host","port","name","user","pass"},"admin":{"login","name","email","password","must_change_password"},
 *   "admin_2fa_required":true,"install_id":"FNC-…","company":{"sender_name","sender_street","sender_postcode_city",
 *   "sender_country","sh_prefix","place_city"},"license_text":"…","demo":false,
 *   "network":{"behind_cloudflare":true,"trusted_proxies":"127.0.0.1, ::1, 10.97.0.1"},
 *   "platform":{"hosted":true,"mail":{"host","port","encryption","username","password","from","from_name","reply_to"},
 *   "verification_shared_dir":"/var/lib/fnctrl-shared"},"backup":{"public_key":"<base64 X25519>","retention_days":14}}
 * 2.14.0: "backup" is optional: every backup is encrypted to that public key from the first night on.
 * 2.14.0: "platform" is optional and only for installations a hosting operator runs for a customer (see hosted_mode()).
 * "admin":{"send_invite":true} e-mails the administrator a link to choose a password (72 hours) instead of printing
 * a temporary password; it needs a mail server (normally the platform's).
 * 2.12.1: "network" is optional. behind_cloudflare = use Cloudflare's CF-Connecting-IP when the request comes from a
 * trusted proxy (General Settings › Behind Cloudflare); trusted_proxies = addresses / CIDR ranges of those proxies.
 * Without it a new installation uses the direct connection address and the default proxy list.
 *
 * @return array{in:array<string,mixed>,db_pass:string,license_text:string,demo:bool}
 */
function install_read_answers(string $path): array
{
    clearstatcache(true, $path);
    if (is_link($path) || !is_file($path)) {
        throw new RuntimeException(t('install_err_answers_file'));
    }
    try {
        $st = @stat($path);
        if ($st === false) {
            throw new RuntimeException(t('install_err_answers_file'));
        }
        if (($st['mode'] & 0077) !== 0) {
            throw new RuntimeException(t('install_err_answers_mode'));
        }
        if (function_exists('posix_geteuid') && $st['uid'] !== posix_geteuid()) {
            throw new RuntimeException(t('install_err_answers_owner'));
        }
        if ($st['size'] > 65536) {
            throw new RuntimeException(t('install_err_answers_file'));
        }
        $raw = @file_get_contents($path);
    } finally {
        @unlink($path);
    }
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || ($j['format'] ?? '') !== 'fnctrl-install-answers' || ($j['v'] ?? null) !== 1) {
        throw new RuntimeException(t('install_err_answers_format'));
    }
    $db = is_array($j['db'] ?? null) ? $j['db'] : [];
    $admin = is_array($j['admin'] ?? null) ? $j['admin'] : [];
    $company = is_array($j['company'] ?? null) ? $j['company'] : [];
    $str = static fn ($v): string => is_scalar($v) ? (string)$v : '';
    $in = [
        'db_host' => $str($db['host'] ?? '127.0.0.1'), 'db_port' => $str($db['port'] ?? '3306'),
        'db_name' => $str($db['name'] ?? ''), 'db_user' => $str($db['user'] ?? ''),
        'base_url' => $str($j['base_url'] ?? ''), 'timezone' => $str($j['timezone'] ?? 'Europe/Amsterdam'),
        'lang' => $str($j['lang'] ?? 'en'),
        'admin_login' => strtolower($str($admin['login'] ?? '')), 'admin_name' => $str($admin['name'] ?? ''), 'admin_email' => $str($admin['email'] ?? ''),
        'admin_must_change' => ($admin['must_change_password'] ?? true) !== false,
        'admin_2fa_required' => ($j['admin_2fa_required'] ?? true) !== false,
    ];
    if (isset($admin['password']) && $admin['password'] !== '') {
        $in['admin_password'] = $admin['password'];
    }
    if (isset($j['install_id']) && $j['install_id'] !== '') {
        $in['install_id'] = is_string($j['install_id']) ? strtoupper(trim($j['install_id'])) : $j['install_id'];
    }
    if (isset($company['sh_prefix']) && $company['sh_prefix'] !== '') {
        $in['sh_prefix'] = is_string($company['sh_prefix']) ? strtoupper(trim($company['sh_prefix'])) : $company['sh_prefix'];
    }
    foreach (array_keys(FN_INSTALL_COMPANY_FIELDS) as $k) {
        if (isset($company[$k]) && $company[$k] !== '') {
            $in[$k] = $company[$k];
        }
    }
    $network = is_array($j['network'] ?? null) ? $j['network'] : [];
    if (array_key_exists('behind_cloudflare', $network)) {
        $in['behind_cloudflare'] = $network['behind_cloudflare'];
    }
    if (array_key_exists('trusted_proxies', $network)) {
        $in['trusted_proxies'] = $network['trusted_proxies'];
    }
    // 2.14.0: hosted installations (written into config.php, see install_platform_config())
    $platform = is_array($j['platform'] ?? null) ? $j['platform'] : [];
    if ($platform !== []) {
        $in['platform'] = install_platform_config($platform);
    }
    $in['admin_send_invite'] = ($admin['send_invite'] ?? false) === true;
    // 2.14.0: encrypted backups from the start (hosting operator's public key; the secret key stays with the operator)
    $bk = is_array($j['backup'] ?? null) ? $j['backup'] : [];
    if ($bk !== []) {
        $pk = is_string($bk['public_key'] ?? null) ? trim($bk['public_key']) : '';
        $raw = base64_decode($pk, true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException(t('install_err_backup'));
        }
        $in['backup_public_key'] = $pk;
        $days = $bk['retention_days'] ?? 14;
        $in['backup_retention_days'] = is_int($days) && $days >= 1 && $days <= 365 ? $days : 14;
    }
    $lic = $j['license_text'] ?? '';
    return ['in' => $in, 'db_pass' => $str($db['pass'] ?? ''), 'license_text' => is_string($lic) ? trim($lic) : '', 'demo' => ($j['demo'] ?? false) === true];
}

/** A temporary password: 16 characters, no look-alikes (0/O, 1/l/I), always letters and digits. */
function install_temporary_password(int $length = 16): string
{
    $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
    $digits = '23456789';
    $all = $letters . $digits;
    do {
        $p = '';
        for ($i = 0; $i < $length; $i++) {
            $p .= $all[random_int(0, strlen($all) - 1)];
        }
    } while (!preg_match('/[a-z]/', $p) || !preg_match('/[A-Z]/', $p) || !preg_match('/\d/', $p));
    return $p;
}

/**
 * 2.14.0: the config.php sections of a hosted installation, from the answers' "platform" object. Unknown keys are
 * dropped; a mail server without a valid host or sender is left out (the installation then has no platform e-mail).
 * @param array<mixed> $p
 * @return array<string,mixed>
 */
function install_platform_config(array $p): array
{
    $out = [];
    if (($p['hosted'] ?? false) === true) {
        $out['hosted'] = ['enabled' => true];
    }
    $m = is_array($p['mail'] ?? null) ? $p['mail'] : [];
    $str = static fn (string $k) => is_scalar($m[$k] ?? null) ? trim((string)$m[$k]) : '';
    $host = strtolower($str('host'));
    $enc = $str('encryption') === '' ? 'starttls' : $str('encryption');
    if ($host !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host) && filter_var($str('from'), FILTER_VALIDATE_EMAIL) !== false
        && in_array($enc, ['starttls', 'ssl', 'none'], true)) {
        $port = ctype_digit($str('port')) ? (int)$str('port') : 587;
        $out['mail'] = ['host' => $host, 'port' => $port, 'encryption' => $enc, 'username' => $str('username'),
            'password' => is_string($m['password'] ?? null) ? $m['password'] : '', 'from' => $str('from'),
            'from_name' => mb_substr(str_replace(["\r", "\n"], ' ', $str('from_name')), 0, 120), 'reply_to' => filter_var($str('reply_to'), FILTER_VALIDATE_EMAIL) !== false ? $str('reply_to') : ''];
    }
    $dir = is_string($p['verification_shared_dir'] ?? null) ? trim($p['verification_shared_dir']) : '';
    if ($dir !== '' && str_starts_with($dir, '/') && !str_contains($dir, '..')) {
        $out['verification'] = ['shared_dir' => rtrim($dir, '/')];
    }
    return $out;
}
/**
 * The config.php content. Database password and app secret go in here only.
 *
 * @param array<string,mixed> $in
 */
function install_config_php(array $in, string $dbPass, string $appSecret): string
{
    $config = [
        'csp_enforce' => true,
        'db' => [
            'host' => to_str($in['db_host']),
            'port' => to_int($in['db_port'] ?? 3306),
            'name' => to_str($in['db_name']),
            'user' => to_str($in['db_user']),
            'pass' => $dbPass,
            'charset' => 'utf8mb4',
        ],
        'app' => [
            'timezone' => to_str($in['timezone']),
            'base_url' => rtrim(to_str($in['base_url']), '/'),
            'installed' => true,
            'app_secret' => $appSecret,
        ],
    ];
    if (is_array($in['platform'] ?? null)) {
        $config += $in['platform'];
    }
    return "<?php\ndeclare(strict_types=1);\n// Written by bin/fncontrol-install.php (fnControl v" . install_app_version() . ') on ' . gmdate('Y-m-d H:i') . " UTC.\nreturn " . var_export($config, true) . ";\n";
}

function install_app_version(): string
{
    $v = @file_get_contents(dirname(__DIR__, 2) . '/VERSION');
    return trim($v === false ? '' : $v);
}

/**
 * reads an installer SQL source. It must be a regular, readable file that is not a symbolic
 * link (a link could redirect the read outside the installation): a missing, linked, non-regular or unreadable source
 * is never treated as an empty (valid) SQL file.
 */
function install_read_sql(string $root, string $relative): string
{
    $path = $root . '/' . $relative;
    if (is_link($path) || !is_file($path)) {
        throw new RuntimeException(t('install_err_sql_source', ['file' => $relative]));
    }
    $sql = @file_get_contents($path);
    if (!is_string($sql)) {
        throw new RuntimeException(t('install_err_sql_source', ['file' => $relative]));
    }
    return $sql;
}

/**
 * Statements of an SQL file for the installer. a compatibility wrapper around the shared splitter
 * sql_split_statements() (same rules as the migration runner; ordinary leading comments dropped).
 * @return list<string>
 */
function install_sql_statements(string $sql, string $sqlMode = ''): array
{
    return array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $sqlMode, 'installer SQL'));
}

/** @return list<string> */
function install_existing_tables(PDO $pdo): array
{
    return array_values(to_str_list(pdo_query($pdo, 'SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)));
}

/**
 * Creates storage folders with the same permissions the application expects.
 * @return list<string> created paths
 */
function install_prepare_storage(string $root): array
{
    $created = [];
    $base = $root . '/storage';
    if (is_link($base)) {
        throw new RuntimeException('storage/ is a symbolic link');
    }
    if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) {
        throw new RuntimeException('cannot create storage/');
    }
    foreach (FN_INSTALL_STORAGE as $d) {
        $p = $base . '/' . $d;
        if (is_link($p)) {
            throw new RuntimeException('storage/' . $d . ' is a symbolic link');
        }
        if (!is_dir($p)) {
            if (!mkdir($p, $d === 'secrets' ? 0700 : 0750, true) && !is_dir($p)) {
                throw new RuntimeException('cannot create storage/' . $d);
            }
            $created[] = 'storage/' . $d;
        }
        @chmod($p, $d === 'secrets' ? 0700 : 0750);
    }
    return $created;
}

/**
 * Runs the whole installation against an EMPTY database reached through db() (CONFIG must already be set in
 * $GLOBALS by the caller, without writing config.php yet). Returns the first admin's temporary password.
 *
 * @param array<string,mixed> $in validated answers
 * @param callable(string):void $log progress messages (translation keys)
 * @return array{admin_password:string,admin_id:int,migrations:list<string>,demo:bool,must_change:bool}
 */
function install_run(string $root, array $in, callable $log, bool $demo = false): array
{
    // dates written by the installer use the timezone chosen for this installation
    if (in_array(to_str($in['timezone'] ?? ''), timezone_identifiers_list(), true)) {
        date_default_timezone_set(to_str($in['timezone']));
    }
    $pdo = db();
    if (install_existing_tables($pdo) !== []) {
        throw new RuntimeException(t('install_err_db_not_empty'));
    }

    $log('install_step_storage');
    install_prepare_storage($root);

    // every installer SQL file is split with the session sql_mode before anything is executed.
    // A missing or unreadable source fails closed (install_read_sql); all files are read and split first.
    $sqlMode = sql_session_mode($pdo);
    $schemaStatements = install_sql_statements(install_read_sql($root, 'sql/schema.sql'), $sqlMode);
    $dataStatements = [];
    foreach (FN_INSTALL_DATA_MIGRATIONS as $name) {
        $dataStatements[$name] = install_sql_statements(install_read_sql($root, 'sql/migrations/' . $name), $sqlMode);
    }

    $log('install_step_tables');
    foreach ($schemaStatements as $st) {
        $pdo->exec($st);
    }

    $log('install_step_cmr');
    import_cmr_fields();
    // ... plus the data of 001..009 that is not in schema.sql or the CSV (009: the "Carton(s)" unit g_u2 and the g_v2
    // position), so a new installation has exactly the CMR fields of an updated one
    foreach ($dataStatements as $statements) {
        foreach ($statements as $st) {
            $pdo->exec($st);
        }
    }

    // schema.sql consolidates migrations 001..009 (same as the original web installer did): record them as applied
    migration_table_ready();
    $mark = $pdo->prepare('INSERT IGNORE INTO schema_migrations(version,checksum) VALUES(?,?)');
    foreach (glob($root . '/sql/migrations/00[1-9]_*.sql') ?: [] as $f) {
        $mark->execute([basename($f), (string)hash_file('sha256', $f)]);
    }

    $log('install_step_migrations');
    $applied = run_pending_migrations();

    $log('install_step_settings');
    unset($GLOBALS['_settings_cache']); // migrations inserted default settings: read them fresh
    // an installation code given by the installer panel is stored first, so a licence issued for it beforehand fits
    if (isset($in['install_id'])) {
        save_setting('install_id', to_str($in['install_id']));
    }
    // company details from an answers file; with sender and place of issue known, the first-access wizard is not needed
    $companyDone = false;
    foreach (array_keys(FN_INSTALL_COMPANY_FIELDS) as $k) {
        if (isset($in[$k])) {
            save_setting($k, $k === 'sender_country' && function_exists('country_print_name') ? country_print_name(to_str($in[$k])) : trim(to_str($in[$k])));
        }
    }
    if (isset($in['sh_prefix'])) {
        save_setting('sh_prefix', to_str($in['sh_prefix']));
    }
    // 2.7.2: a new installation prints the full SH number (no prefix pre-printed on the form); existing ones keep "NL"
    save_setting('cmr_sh_preprinted_prefix', '');
    // 2.9.0: a new installation prints the whole CMR form on plain A4 paper; existing ones keep pre-printed forms
    save_setting('cmr_print_mode', 'plain');
    if (trim(to_str($in['sender_name'] ?? '')) !== '' && trim(to_str($in['place_city'] ?? '')) !== '') {
        $companyDone = true;
    }
    save_setting('setup_wizard_pending', $companyDone ? '0' : '1');
    save_setting('installed_at', gmdate('Y-m-d H:i:s'));
    save_setting('installed_version', install_app_version());
    save_setting('admin_2fa_required', ($in['admin_2fa_required'] ?? true) === false ? '0' : '1');
    // 2.12.1: network answers (same storage as General Settings › Behind Cloudflare / Trusted proxies)
    if (isset($in['trusted_proxies']) && is_string($in['trusted_proxies'])) {
        save_setting('trusted_proxies', implode(', ', trusted_proxy_list($in['trusted_proxies'])));
    }
    if (($in['behind_cloudflare'] ?? null) === true) {
        save_setting('client_ip_header', 'cf-connecting-ip');
    }
    if (isset($in['backup_public_key']) && is_string($in['backup_public_key'])) {
        save_setting('backup_public_key', $in['backup_public_key']);
        save_setting('backup_retention_days', (string)to_int($in['backup_retention_days'] ?? 14));
    }
    // a new installation starts with free references and sequential shipment numbers until the
    // first-access wizard learns the company's own format (older installations learn it from their shipments)
    save_setting('ref_config', '{"mode":"sequential","segments":[],"extra":true,"examples":[]}');

    $log('install_step_admin');
    // the installer panel may give the admin password chosen by the operator; otherwise a temporary one is made.
    // A generated password always has to be changed at first sign-in; a chosen one only when asked (default: yes).
    $chosen = isset($in['admin_password']) && is_string($in['admin_password']) && $in['admin_password'] !== '';
    $password = $chosen ? (string)$in['admin_password'] : install_temporary_password();
    $mustChange = $chosen ? (($in['admin_must_change'] ?? true) === false ? 0 : 1) : 1;
    // 2.13.0: the e-mail address asked by the installer is stored (it was asked but never saved before)
    $ins = $pdo->prepare('INSERT INTO users(login,display_name,password_hash,role,active,must_change_pw,language,email) VALUES(?,?,?,"admin",1,?,?,?)');
    $ins->execute([to_str($in['admin_login']), trim(to_str($in['admin_name'])), fn_password_hash($password), $mustChange, to_str($in['lang']), mb_strtolower(trim(to_str($in['admin_email'] ?? '')))]);
    $adminId = (int)$pdo->lastInsertId();
    // the owner account cannot be changed by other admins (same protection as bin/fncontrol-protect-user.php)
    save_setting('protected_user_logins', to_str(json_encode([to_str($in['admin_login'])])));

    $log('install_step_2fa_key');
    totp_encryption_key();

    // demo first: current_user() caches its answer, and demo shipments must be recorded by the admin
    if ($demo) {
        $log('install_step_demo');
        install_demo_data($adminId);
    }
    add_history(null, 'Installed', null, ['version' => install_app_version(), 'admin' => to_str($in['admin_login']), 'demo' => $demo], null, 'fnControl installed by bin/fncontrol-install.php', 'system');

    // a chosen password is never handed back (nothing prints it); only a generated one is shown once
    return ['admin_password' => $chosen ? '' : $password, 'admin_id' => $adminId, 'migrations' => $applied, 'demo' => $demo, 'must_change' => $mustChange === 1];
}

/**
 * Writes config.php with mode 0640, atomically and WITHOUT ever replacing an existing file or link:
 * the full content goes to a temporary file first, then link() creates config.php in one step and fails with EEXIST
 * if anything (file, directory or symlink, even a dangling one) appeared at that path in the meantime. rename() is not
 * used because on Linux it silently replaces an existing destination. There is no fallback on purpose: if the filesystem
 * refuses hard links, the installer stops (a file created in place would be visible before its content is complete).
 */
function install_write_config(string $root, string $content): void
{
    $path = $root . '/config.php';
    if (file_exists($path) || is_link($path)) {
        throw new RuntimeException(t('install_err_config_exists'));
    }
    $tmp = $root . '/.config.php.' . bin2hex(random_bytes(6)) . '.tmp';
    $old = umask(0027);
    try {
        $fp = fopen($tmp, 'xb');
        if ($fp === false) {
            throw new RuntimeException('cannot write config.php');
        }
        $written = fwrite($fp, $content);
        fflush($fp);
        if (function_exists('fsync')) {
            fsync($fp);
        }
        fclose($fp);
        if ($written !== strlen($content)) {
            throw new RuntimeException('cannot write config.php');
        }
        @chmod($tmp, 0640);
        if (@link($tmp, $path)) {
            return;
        }
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException(t('install_err_config_exists'));
        }
        // no hard links on this filesystem: refuse instead of publishing a config.php that is visible before it is complete
        throw new RuntimeException(t('install_err_config_link'));
    } finally {
        umask($old);
        if (is_file($tmp) || is_link($tmp)) {
            @unlink($tmp);
        }
    }
}

/**
 * Self-check after installation.
 * @return list<array{key:string,ok:bool,detail:string}>
 */
function install_verify(string $root, int $adminId, bool $expectMustChange = true): array
{
    $pdo = db();
    $out = [];
    $files = array_map('basename', migration_files());
    $done = to_str_list(pdo_query($pdo, 'SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    $missing = array_values(array_diff($files, $done));
    $out[] = ['key' => 'verify_migrations', 'ok' => $missing === [], 'detail' => count($done) . '/' . count($files)];
    $st = $pdo->prepare('SELECT role,must_change_pw FROM users WHERE id=?');
    $st->execute([$adminId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    $out[] = ['key' => $expectMustChange ? 'verify_admin' : 'verify_admin_ready', 'ok' => is_array($a) && $a['role'] === 'admin' && to_int($a['must_change_pw']) === ($expectMustChange ? 1 : 0), 'detail' => ''];
    $out[] = ['key' => 'verify_cmr', 'ok' => (int)pdo_query($pdo, 'SELECT COUNT(*) FROM cmr_fields')->fetchColumn() > 0, 'detail' => ''];
    $out[] = ['key' => 'verify_roles', 'ok' => (int)pdo_query($pdo, "SELECT COUNT(*) FROM roles WHERE `key` IN ('admin','operator','viewer')")->fetchColumn() === 3, 'detail' => ''];
    $key = $root . '/storage/secrets/totp.key';
    $out[] = ['key' => 'verify_2fa_key', 'ok' => is_file($key) && !is_link($key) && (fileperms($key) & 0777) === 0600, 'detail' => ''];
    $cfg = $root . '/config.php';
    $out[] = ['key' => 'verify_config', 'ok' => is_file($cfg) && (fileperms($cfg) & 0007) === 0, 'detail' => ''];
    return $out;
}

/**
 * Fictional data for a demonstration installation. No real company, person or address.
 */
function install_demo_data(int $adminId): void
{
    $pdo = db();
    foreach ([
        'sender_name' => 'Demo Warehouse B.V.',
        'sender_street' => 'Havenweg 1',
        'sender_postcode_city' => '3011 AA Rotterdam',
        'sender_country' => 'The Netherlands',
        'place_city' => 'Rotterdam',
        'setup_wizard_pending' => '0',
        'demo_mode' => '1',
    ] as $k => $v) {
        save_setting($k, $v);
    }

    $carriers = [
        ['Demo Freight B.V.', 'Transportweg 10', '3045 AB Rotterdam', 'The Netherlands'],
        ['Example Transport GmbH', 'Logistikstraße 5', '47051 Duisburg', 'Germany'],
        ['Sample Cargo SRL', 'Strada Exemplu 3', '010011 Bucureşti', 'Romania'],
    ];
    $c = $pdo->prepare('INSERT INTO carriers(name,street,postcode_city,country) VALUES(?,?,?,?)');
    foreach ($carriers as $r) {
        $c->execute($r);
    }

    $customers = [
        ['Example Retail B.V.', 'Marktplein 12', '1012 AB - Amsterdam', 'The Netherlands', 'NL'],
        ['Muster Elektronik GmbH', 'Beispielweg 7', '10115 - Berlin', 'Germany', 'DE'],
        ['Exemple Distribution SAS', '4 Rue de l\'Exemple', '69001 - Lyon', 'France', 'FR'],
        ['Esempio Logistica S.r.l.', 'Via Esempio 21', '20121 - Milano', 'Italy', 'IT'],
        ['Ejemplo Comercial S.L.', 'Calle Ejemplo 8', '28001 - Madrid', 'Spain', 'ES'],
        ['Voorbeeld Groothandel B.V.', 'Industrieweg 40', '5611 AA - Eindhoven', 'The Netherlands', 'NL'],
    ];
    $cu = $pdo->prepare('INSERT INTO customers(company,street,postcode_city,country,country_iso) VALUES(?,?,?,?,?)');
    foreach ($customers as $r) {
        $cu->execute($r);
    }

    // Reference format of the demo: "DEMO" + number, learned like the wizard does; shipments numbered sequentially
    if (function_exists('ref_infer')) {
        $demoRefs = ['DEMO-1001', 'DEMO-1002', 'DEMO-1003'];
        $inf = ref_infer($demoRefs);
        if ($inf['ok']) {
            save_setting('ref_config', (string)json_encode(['mode' => 'sequential', 'segments' => $inf['segments'], 'extra' => true, 'examples' => $demoRefs]));
        }
    }
    // A few shipments through the real code path
    $_SESSION['uid'] = $adminId;
    $goods = ['Computer parts', 'Electronics', 'Spare parts', 'Accessories'];
    foreach (array_slice($customers, 0, 4) as $i => $r) {
        save_shipment([
            'company' => $r[0], 'street' => $r[1], 'postcode_city' => $r[2], 'country' => $r[3], 'country_iso' => $r[4],
            'pallets' => (string)(2 + $i), 'ctn' => (string)(40 * ($i + 1)), 'gross_kg' => (string)(350 + 120 * $i), 'net_kg_manual' => '',
            'instructions' => '', 'goods' => $goods[$i], 'planned_carrier' => $carriers[$i % 3][0], 'truck_plate' => '',
            'crn' => [1 => 'DEMO-' . (1001 + $i)], 'po' => [1 => ''],
            'sh_mode' => 'auto',
            // the shipment save required cmr_date (shipments.cmr_date is NOT NULL); without it --demo stopped
            // with SQLSTATE 22007. Since 2.2.0 the shipment save sets the CMR date itself and ignores this value.
            'cmr_date' => (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d'),
            // two of the demo shipments carry the optional planned transport details (not printed on the CMR)
        ] + ($i < 2 ? [
            'planned_pickup_date' => date('Y-m-d', strtotime('+' . ($i + 1) . ' day')),
            'planned_driver_name' => ['J. de Vries', 'M. Dubois'][$i], 'planned_truck_plate' => ['12-ABC-3', '1-ABC-234'][$i], 'planned_trailer_plate' => ['OR-45-XY', 'Q-AJB-11'][$i],
        ] : []));
    }
    unset($_SESSION['uid']);
}
