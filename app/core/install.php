<?php
declare(strict_types=1);

require_once __DIR__ . '/sql_statements.php';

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
// zip: ZipArchive (system updates, backups). curl: licence activation and customer verification. iconv: PDF text.
// fileinfo: finfo for uploads (validation by real content, never by extension). A missing one used to pass the
// preflight and fail only later, in use.
const FN_INSTALL_EXTENSIONS = ['pdo_mysql', 'sodium', 'mbstring', 'gd', 'zlib', 'json', 'posix', 'zip', 'curl', 'iconv', 'fileinfo'];
const FN_INSTALL_STORAGE = ['backups', 'migrations', 'secrets', 'updates', 'uploads', 'verification'];
/** Data parts of 001..009 that schema.sql and data/cmr_field_positions_mm.csv do not contain (all idempotent). */
const FN_INSTALL_DATA_MIGRATIONS = ['009_cmr_carton_unit.sql'];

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
    foreach ($checks as $c) if (!$c['ok']) return false;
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
    if (!preg_match('/^[A-Za-z0-9._-]{1,253}$/', (string)($in['db_host'] ?? ''))) $e[] = 'install_err_db_host';
    $port = filter_var($in['db_port'] ?? 3306, FILTER_VALIDATE_INT);
    if ($port === false || $port < 1 || $port > 65535) $e[] = 'install_err_db_port';
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)($in['db_name'] ?? ''))) $e[] = 'install_err_db_name';
    if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', (string)($in['db_user'] ?? ''))) $e[] = 'install_err_db_user';
    $url = (string)($in['base_url'] ?? '');
    // HTTPS for every host. Plain HTTP only for the loopback addresses, so a test installation on the same machine
    // works without a certificate; a public address without HTTPS is refused.
    if (!preg_match('#^(https://[a-z0-9.-]+|http://(127\.0\.0\.1|localhost))(:\d{2,5})?(/[A-Za-z0-9._~/-]*)?$#i', $url)) $e[] = 'install_err_base_url';
    if (!in_array((string)($in['timezone'] ?? ''), timezone_identifiers_list(), true)) $e[] = 'install_err_timezone';
    if (!in_array((string)($in['lang'] ?? ''), ['en', 'pt', 'nl'], true)) $e[] = 'install_err_lang';
    if (!preg_match('/^[a-z0-9._-]{2,64}$/', (string)($in['admin_login'] ?? ''))) $e[] = 'install_err_admin_login';
    $name = trim((string)($in['admin_name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) $e[] = 'install_err_admin_name';
    $mail = trim((string)($in['admin_email'] ?? ''));
    if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) === false) $e[] = 'install_err_admin_email';
    return $e;
}

/** A temporary password: 16 characters, no look-alikes (0/O, 1/l/I), always letters and digits. */
function install_temporary_password(int $length = 16): string
{
    $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
    $digits = '23456789';
    $all = $letters . $digits;
    do {
        $p = '';
        for ($i = 0; $i < $length; $i++) $p .= $all[random_int(0, strlen($all) - 1)];
    } while (!preg_match('/[a-z]/', $p) || !preg_match('/[A-Z]/', $p) || !preg_match('/\d/', $p));
    return $p;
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
            'host' => (string)$in['db_host'],
            'port' => (int)($in['db_port'] ?? 3306),
            'name' => (string)$in['db_name'],
            'user' => (string)$in['db_user'],
            'pass' => $dbPass,
            'charset' => 'utf8mb4',
        ],
        'app' => [
            'timezone' => (string)$in['timezone'],
            'base_url' => rtrim((string)$in['base_url'], '/'),
            'installed' => true,
            'app_secret' => $appSecret,
        ],
    ];
    return "<?php\ndeclare(strict_types=1);\n// Written by bin/fncontrol-install.php (fnControl v" . install_app_version() . ') on ' . gmdate('Y-m-d H:i') . " UTC.\nreturn " . var_export($config, true) . ";\n";
}

function install_app_version(): string
{
    $v = @file_get_contents(dirname(__DIR__, 2) . '/VERSION');
    return trim($v === false ? '' : $v);
}

/**
 * v1.6.1 (1C.3b review): reads an installer SQL source. It must be a regular, readable file that is not a symbolic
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
 * Statements of an SQL file for the installer. v1.6.1 (1C.3b): a compatibility wrapper around the shared splitter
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
    return array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Minimum MariaDB server the schema needs: ADD COLUMN IF NOT EXISTS, ADD UNIQUE KEY IF NOT EXISTS and generated
 * columns are all available from 10.2. 10.6 is the oldest LTS line; 11.8 is the version the application is tested on.
 * MySQL and other vendors are refused, because nothing in this project has been run against them.
 * @return ?string translation key of the refusal, or null when the server is accepted
 */
function install_mariadb_error(string $serverVersion): ?string
{
    if (stripos($serverVersion, 'mariadb') === false) return 'install_err_db_vendor';
    if (!preg_match('/^(\d+)\.(\d+)/', $serverVersion, $m)) return 'install_err_db_version';
    if ((int)$m[1] * 100 + (int)$m[2] < 1006) return 'install_err_db_version';
    return null;
}

/**
 * Tables exist but config.php does not: a previous install stopped before config.php was written, or the database
 * belongs to another system. The installer never drops tables, so the caller refuses and explains.
 */
function install_is_partial(array $tables, bool $configExists): bool
{
    return $tables !== [] && !$configExists;
}

/** Creates storage folders with the same permissions the application expects. @return list<string> created paths */
function install_prepare_storage(string $root): array
{
    $created = [];
    $base = $root . '/storage';
    if (is_link($base)) throw new RuntimeException('storage/ is a symbolic link');
    if (!is_dir($base) && !mkdir($base, 0750, true) && !is_dir($base)) throw new RuntimeException('cannot create storage/');
    foreach (FN_INSTALL_STORAGE as $d) {
        $p = $base . '/' . $d;
        if (is_link($p)) throw new RuntimeException('storage/' . $d . ' is a symbolic link');
        if (!is_dir($p)) {
            if (!mkdir($p, $d === 'secrets' ? 0700 : 0750, true) && !is_dir($p)) throw new RuntimeException('cannot create storage/' . $d);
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
 * @return array{admin_password:string,admin_id:int,migrations:list<string>,demo:bool}
 */
function install_run(string $root, array $in, callable $log, bool $demo = false): array
{
    $pdo = db();
    if (install_existing_tables($pdo) !== []) throw new RuntimeException(t('install_err_db_not_empty'));

    $log('install_step_storage');
    install_prepare_storage($root);

    // v1.6.1 (1C.3b): every installer SQL file is split with the session sql_mode before anything is executed.
    // A missing or unreadable source fails closed (install_read_sql); all files are read and split first.
    $sqlMode = sql_session_mode($pdo);
    $schemaStatements = install_sql_statements(install_read_sql($root, 'sql/schema.sql'), $sqlMode);
    $dataStatements = [];
    foreach (FN_INSTALL_DATA_MIGRATIONS as $name) {
        $dataStatements[$name] = install_sql_statements(install_read_sql($root, 'sql/migrations/' . $name), $sqlMode);
    }

    $log('install_step_tables');
    foreach ($schemaStatements as $st) $pdo->exec($st);

    $log('install_step_cmr');
    import_cmr_fields();
    // ... plus the data of 001..009 that is not in schema.sql or the CSV (009: the "Carton(s)" unit g_u2 and the g_v2
    // position), so a new installation has exactly the CMR fields of an updated one
    foreach ($dataStatements as $statements) {
        foreach ($statements as $st) $pdo->exec($st);
    }

    // schema.sql consolidates migrations 001..009 (same as the original web installer did): record them as applied
    migration_table_ready();
    $mark = $pdo->prepare('INSERT IGNORE INTO schema_migrations(version,checksum) VALUES(?,?)');
    foreach (glob($root . '/sql/migrations/00[1-9]_*.sql') ?: [] as $f) $mark->execute([basename($f), (string)hash_file('sha256', $f)]);

    $log('install_step_migrations');
    $applied = run_pending_migrations();

    $log('install_step_settings');
    unset($GLOBALS['_settings_cache']); // migrations inserted default settings: read them fresh
    save_setting('setup_wizard_pending', '1');
    save_setting('installed_at', gmdate('Y-m-d H:i:s'));
    save_setting('installed_version', install_app_version());
    save_setting('admin_2fa_required', '1');
    // v1.4.0-pl4: a new installation starts with free references and sequential shipment numbers until the
    // first-access wizard learns the company's own format (older installations learn it from their shipments)
    save_setting('ref_config', '{"mode":"sequential","segments":[],"extra":true,"examples":[]}');

    $log('install_step_admin');
    $password = install_temporary_password();
    $ins = $pdo->prepare('INSERT INTO users(login,display_name,password_hash,role,active,must_change_pw,language) VALUES(?,?,?,"admin",1,1,?)');
    $ins->execute([(string)$in['admin_login'], trim((string)$in['admin_name']), password_hash($password, PASSWORD_DEFAULT), (string)$in['lang']]);
    $adminId = (int)$pdo->lastInsertId();
    // the owner account cannot be changed by other admins (same protection as bin/fncontrol-protect-user.php)
    save_setting('protected_user_logins', (string)json_encode([(string)$in['admin_login']]));

    $log('install_step_2fa_key');
    totp_encryption_key();

    // demo first: current_user() caches its answer, and demo shipments must be recorded by the admin
    if ($demo) {
        $log('install_step_demo');
        install_demo_data($adminId);
    }
    add_history(null, 'Installed', null, ['version' => install_app_version(), 'admin' => (string)$in['admin_login'], 'demo' => $demo], null, 'fnControl installed by bin/fncontrol-install.php', 'system');

    return ['admin_password' => $password, 'admin_id' => $adminId, 'migrations' => $applied, 'demo' => $demo];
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
    if (file_exists($path) || is_link($path)) throw new RuntimeException(t('install_err_config_exists'));
    $tmp = $root . '/.config.php.' . bin2hex(random_bytes(6)) . '.tmp';
    $old = umask(0027);
    try {
        $fp = fopen($tmp, 'xb');
        if ($fp === false) throw new RuntimeException('cannot write config.php');
        $written = fwrite($fp, $content);
        fflush($fp);
        if (function_exists('fsync')) fsync($fp);
        fclose($fp);
        if ($written !== strlen($content)) throw new RuntimeException('cannot write config.php');
        @chmod($tmp, 0640);
        if (@link($tmp, $path)) return;
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) throw new RuntimeException(t('install_err_config_exists'));
        // no hard links on this filesystem: refuse instead of publishing a config.php that is visible before it is complete
        throw new RuntimeException(t('install_err_config_link'));
    } finally {
        umask($old);
        if (is_file($tmp) || is_link($tmp)) @unlink($tmp);
    }
}

/**
 * Self-check after installation. @return list<array{key:string,ok:bool,detail:string}>
 */
function install_verify(string $root, int $adminId): array
{
    $pdo = db();
    $out = [];
    $files = array_map('basename', migration_files());
    $done = array_map('strval', $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    $missing = array_values(array_diff($files, $done));
    $out[] = ['key' => 'verify_migrations', 'ok' => $missing === [], 'detail' => count($done) . '/' . count($files)];
    $st = $pdo->prepare('SELECT role,must_change_pw FROM users WHERE id=?');
    $st->execute([$adminId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    $out[] = ['key' => 'verify_admin', 'ok' => is_array($a) && $a['role'] === 'admin' && (int)$a['must_change_pw'] === 1, 'detail' => ''];
    $out[] = ['key' => 'verify_cmr', 'ok' => (int)$pdo->query('SELECT COUNT(*) FROM cmr_fields')->fetchColumn() > 0, 'detail' => ''];
    $out[] = ['key' => 'verify_roles', 'ok' => (int)$pdo->query("SELECT COUNT(*) FROM roles WHERE `key` IN ('admin','operator','viewer')")->fetchColumn() === 3, 'detail' => ''];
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
    ] as $k => $v) save_setting($k, $v);

    $carriers = [
        ['Demo Freight B.V.', 'Transportweg 10', '3045 AB Rotterdam', 'The Netherlands'],
        ['Example Transport GmbH', 'Logistikstraße 5', '47051 Duisburg', 'Germany'],
        ['Sample Cargo SRL', 'Strada Exemplu 3', '010011 Bucureşti', 'Romania'],
    ];
    $c = $pdo->prepare('INSERT INTO carriers(name,street,postcode_city,country) VALUES(?,?,?,?)');
    foreach ($carriers as $r) $c->execute($r);

    $customers = [
        ['Example Retail B.V.', 'Marktplein 12', '1012 AB - Amsterdam', 'Netherlands', 'NL'],
        ['Muster Elektronik GmbH', 'Beispielweg 7', '10115 - Berlin', 'Germany', 'DE'],
        ['Exemple Distribution SAS', '4 Rue de l\'Exemple', '69001 - Lyon', 'France', 'FR'],
        ['Esempio Logistica S.r.l.', 'Via Esempio 21', '20121 - Milano', 'Italy', 'IT'],
        ['Ejemplo Comercial S.L.', 'Calle Ejemplo 8', '28001 - Madrid', 'Spain', 'ES'],
        ['Voorbeeld Groothandel B.V.', 'Industrieweg 40', '5611 AA - Eindhoven', 'Netherlands', 'NL'],
    ];
    $cu = $pdo->prepare('INSERT INTO customers(company,street,postcode_city,country,country_iso) VALUES(?,?,?,?,?)');
    foreach ($customers as $r) $cu->execute($r);

    // Reference format of the demo: "DEMO" + number, learned like the wizard does; shipments numbered sequentially
    if (function_exists('ref_infer')) {
        $demoRefs = ['DEMO-1001', 'DEMO-1002', 'DEMO-1003'];
        $inf = ref_infer($demoRefs);
        if ($inf['ok']) save_setting('ref_config', (string)json_encode(['mode' => 'sequential', 'segments' => $inf['segments'], 'extra' => true, 'examples' => $demoRefs]));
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
        ]);
    }
    unset($_SESSION['uid']);
}
