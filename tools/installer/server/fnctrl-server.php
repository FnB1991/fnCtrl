<?php
declare(strict_types=1);
/*
 * fnCtrl installer panel: server side. Runs as root on a CloudPanel server, started by the installer panel over SSH:
 *
 *   sudo -n php fnctrl-server.php <command> --workdir=<dir> [options]
 *
 * Commands (each prints one JSON object per line: "step" events while it works, then one "result"):
 *   preflight                         checks the server (CloudPanel CLI, PHP, MariaDB, disk) and lists fnCtrl sites
 *   create  --domain=<d>              creates the CloudPanel site, database, SSL certificate, files, fnCtrl installation
 *           [--site-user=<u>] [--php=8.3] [--vhost-template=<name>] [--backup-cron=1]
 *                                     and cron jobs. Needs <workdir>/package.zip and <workdir>/answers.json.
 *                                     If a step fails, everything this run created is removed again.
 *   check   --domain=<d>              checks one installation (files against <workdir>/package.zip when present,
 *                                     migrations, permissions, cron jobs, SSL, licence, health, backups, disk)
 *   repair  --domain=<d> --actions=files,migrations,permissions,cron,ssl
 *                                     backs up, then repairs. It never deletes shipments, customers or users and
 *                                     never changes config.php.
 *
 * Nothing is installed on the server: the panel copies this file, the site probe, the package and the answers into a
 * private temporary folder (<workdir>, mode 0700) and removes it afterwards. Passwords are never printed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const FNS_DOMAIN_RE = '/^(?=.{4,190}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';
const FNS_USER_RE = '/^[a-z][a-z0-9-]{2,31}$/';
const FNS_PHP_RE = '/^8\.[3-9]$/';
const FNS_EXTENSIONS = ['pdo_mysql', 'sodium', 'mbstring', 'gd', 'zlib', 'json', 'posix', 'zip', 'fileinfo'];
/** Never copied from a package into an installation (panel tools and git data are not part of a release). */
const FNS_PACKAGE_SKIP = ['.git/', 'tools/'];
/** Never compared or replaced by check/repair: runtime data and files the server writes itself. */
const FNS_TREE_SKIP = ['.git/', 'tools/', 'storage/', 'config.php', 'app/Lib/QR/cache/'];
const FNS_CRON_MARK = '# fnCtrl (installer panel)';
const FNS_REPAIR_ACTIONS = ['files', 'migrations', 'permissions', 'cron', 'ssl'];

// ---------------------------------------------------------------- output and helpers
function fns_emit(array $event): void { echo json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n"; @ob_flush(); flush(); }
function fns_step(string $key, string $status, string $text, array $extra = []): void { fns_emit(['event' => 'step', 'key' => $key, 'status' => $status, 'text' => $text] + $extra); }
function fns_finish(bool $ok, array $data = []): never { fns_emit(['event' => 'result', 'ok' => $ok] + $data); exit($ok ? 0 : 1); }
function fns_fail(string $message, array $data = []): never { fns_finish(false, ['error' => $message] + $data); }

/**
 * Runs a command WITHOUT a shell (arguments are passed as a list, so nothing in them is interpreted).
 * @param list<string> $cmd
 * @return array{0:int,1:string,2:string}
 */
function fns_run(array $cmd, ?string $stdin = null, ?string $cwd = null, ?callable $onLine = null): array
{
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($p)) return [127, '', 'cannot start ' . $cmd[0]];
    if ($stdin !== null) fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = ''; $err = ''; $buf = '';
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    while (true) {
        $r = [$pipes[1], $pipes[2]]; $w = null; $e = null;
        if (@stream_select($r, $w, $e, 1) === false) break;
        foreach ($r as $s) {
            $chunk = (string)fread($s, 65536);
            if ($s === $pipes[1]) {
                $out .= $chunk;
                if ($onLine !== null) { $buf .= $chunk; while (($i = strpos($buf, "\n")) !== false) { $onLine(substr($buf, 0, $i)); $buf = substr($buf, $i + 1); } }
            } else { $err .= $chunk; }
        }
        if (feof($pipes[1]) && feof($pipes[2])) break;
    }
    if ($onLine !== null && $buf !== '') $onLine($buf);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}
function fns_which(string $bin): ?string
{
    foreach (explode(':', (string)getenv('PATH') . ':/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin') as $d) if ($d !== '' && is_file("$d/$bin") && is_executable("$d/$bin")) return "$d/$bin";
    return null;
}
function fns_php_bin(string $version): string { return fns_which('php' . $version) ?? (fns_which('php') ?? 'php'); }
function fns_random_password(int $len = 32): string
{
    $a = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = ''; for ($i = 0; $i < $len; $i++) $p .= $a[random_int(0, strlen($a) - 1)];
    return $p;
}
/** Site user from the domain: "cmr.client-company.com" -> "cmr-client-company". At most 32 characters. */
function fns_site_user_for(string $domain): string
{
    $parts = explode('.', $domain);
    if (count($parts) > 2) array_pop($parts); // drop the top-level domain, keep the rest readable
    else $parts = [$parts[0]];
    $u = trim((string)preg_replace('/[^a-z0-9]+/', '-', implode('-', $parts)), '-');
    if ($u === '' || !preg_match('/^[a-z]/', $u)) $u = 'fnc-' . $u;
    return rtrim(substr($u, 0, 32), '-');
}
function fns_db_name_for(string $siteUser): string { return substr('fnc_' . str_replace('-', '_', $siteUser), 0, 48); }
function fns_skipped(string $rel, array $skip): bool
{
    foreach ($skip as $prefix) if ($rel === rtrim($prefix, '/') || str_starts_with($rel, $prefix)) return true;
    return str_starts_with(basename($rel), '.DS_Store');
}
/** @return array<string,string> relative path => sha256 of a folder (same rules as bin/fncontrol-build-update.php) */
function fns_tree(string $root): array
{
    $out = [];
    if (!is_dir($root)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if (fns_skipped($rel, FNS_TREE_SKIP)) continue;
        $out[$rel] = (string)hash_file('sha256', $f->getPathname());
    }
    ksort($out);
    return $out;
}

/**
 * Opens a release package (a ZIP of the fnCtrl source, with or without one top folder such as "fnCtrl-main/") and
 * extracts it into $dest. Refuses absolute paths, "..", links and anything outside the top folder.
 * @return string the version in the package
 */
function fns_extract_package(string $zipFile, string $dest): string
{
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('PHP zip extension missing on the server');
    $z = new ZipArchive();
    if ($z->open($zipFile) !== true) throw new RuntimeException('the package is not a valid ZIP file');
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) $names[] = (string)$z->getNameIndex($i);
    $prefix = '';
    if (!in_array('VERSION', $names, true)) {
        foreach ($names as $n) if (preg_match('#^([^/]+/)VERSION$#', $n, $m)) { $prefix = $m[1]; break; }
    }
    if (!in_array($prefix . 'VERSION', $names, true) || !in_array($prefix . 'bin/fncontrol-install.php', $names, true)) throw new RuntimeException('the package is not an fnCtrl release (VERSION or bin/fncontrol-install.php missing)');
    if (!is_dir($dest) && !mkdir($dest, 0700, true)) throw new RuntimeException('cannot create ' . $dest);
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = (string)$z->getNameIndex($i);
        if ($prefix !== '' && !str_starts_with($name, $prefix)) continue;
        $rel = substr($name, strlen($prefix));
        if ($rel === '' || str_ends_with($rel, '/')) continue;
        if (str_starts_with($rel, '/') || str_contains($rel, '\\') || in_array('..', explode('/', $rel), true)) throw new RuntimeException('unsafe path in package: ' . $rel);
        if (fns_skipped($rel, FNS_PACKAGE_SKIP)) continue;
        $stat = $z->statIndex($i, ZipArchive::FL_UNCHANGED);
        $attr = 0; $opsys = 0;
        if ($z->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) throw new RuntimeException('symbolic link in package: ' . $rel);
        $data = $z->getFromIndex($i);
        if (!is_string($data) || ($stat !== false && strlen($data) !== (int)$stat['size'])) throw new RuntimeException('cannot read ' . $rel . ' from the package');
        $target = $dest . '/' . $rel;
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0750, true)) throw new RuntimeException('cannot create folder for ' . $rel);
        if (file_put_contents($target, $data) !== strlen($data)) throw new RuntimeException('cannot write ' . $rel);
    }
    $z->close();
    $v = trim((string)@file_get_contents($dest . '/VERSION'));
    if (!preg_match('/^\d+\.\d+\.\d+(-[A-Za-z0-9.-]+)?$/', $v)) throw new RuntimeException('invalid VERSION in the package');
    return $v;
}

/** Ownership and modes for an installation: private by default, public/ readable by the web server. */
function fns_apply_permissions(string $site, string $user): void
{
    fns_run(['chown', '-R', '--no-dereference', $user . ':' . $user, $site]);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        if ($f->isLink()) continue;
        $rel = substr($f->getPathname(), strlen($site) + 1);
        $public = $rel === 'public' || str_starts_with($rel, 'public/');
        @chmod($f->getPathname(), $f->isDir() ? ($public ? 0755 : 0750) : ($public ? 0644 : 0640));
    }
    @chmod($site, 0751); // the web server may enter the site folder (to reach public/) but not list it
    foreach (['storage/secrets' => 0700, 'storage/secrets/totp.key' => 0600, 'config.php' => 0640] as $rel => $mode) if (file_exists("$site/$rel") && !is_link("$site/$rel")) @chmod("$site/$rel", $mode);
    foreach (glob("$site/storage/secrets/*") ?: [] as $f) if (is_file($f) && !is_link($f)) @chmod($f, 0600);
    foreach (glob("$site/bin/*.php") ?: [] as $f) @chmod($f, 0750);
}
/** @return list<string> problems found in ownership and modes */
function fns_permission_problems(string $site, string $user): array
{
    $p = [];
    $owner = static function (string $path) use ($user): bool { $o = posix_getpwuid((int)@fileowner($path)); return is_array($o) && $o['name'] === $user; };
    $mode = static fn(string $path): int => (int)@fileperms($path) & 0777;
    if (is_file("$site/config.php") && ($mode("$site/config.php") & 0007) !== 0) $p[] = sprintf('config.php is %04o (should be 0640)', $mode("$site/config.php"));
    if (is_dir("$site/storage/secrets") && $mode("$site/storage/secrets") !== 0700) $p[] = sprintf('storage/secrets is %04o (should be 0700)', $mode("$site/storage/secrets"));
    if (is_file("$site/storage/secrets/totp.key") && $mode("$site/storage/secrets/totp.key") !== 0600) $p[] = sprintf('storage/secrets/totp.key is %04o (should be 0600)', $mode("$site/storage/secrets/totp.key"));
    foreach (['config.php', 'storage', 'app', 'public'] as $rel) if (file_exists("$site/$rel") && !$owner("$site/$rel")) $p[] = "$rel does not belong to $user";
    if (is_dir("$site/storage") && ($mode("$site/storage") & 0007) !== 0) $p[] = sprintf('storage is %04o (other users can enter it)', $mode("$site/storage"));
    return $p;
}

/** @return list<array{domain:string,path:string,user:string,version:string,installed:bool}> */
function fns_find_sites(): array
{
    $sites = [];
    foreach (glob('/home/*/htdocs/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (is_link($dir) || !is_file("$dir/VERSION") || !is_file("$dir/app/core/install.php")) continue;
        $o = posix_getpwuid((int)fileowner($dir));
        $sites[] = ['domain' => basename($dir), 'path' => $dir, 'user' => is_array($o) ? (string)$o['name'] : '', 'version' => trim((string)file_get_contents("$dir/VERSION")), 'installed' => is_file("$dir/config.php")];
    }
    usort($sites, static fn($a, $b) => strcmp($a['domain'], $b['domain']));
    return $sites;
}
function fns_site(string $domain): array
{
    foreach (fns_find_sites() as $s) if ($s['domain'] === $domain) return $s;
    fns_fail('No fnCtrl installation found for ' . $domain . ' on this server.');
}
function fns_probe(array $site, string $action, string $php, string $workdir): array
{
    $probe = (string)@file_get_contents($workdir . '/site-probe.php');
    if ($probe === '') return ['ok' => false, 'error' => 'site probe missing from the panel upload'];
    [$rc, $out, $err] = fns_run(['sudo', '-n', '-u', $site['user'], '-H', fns_php_bin($php), '--', $site['path'], $action], $probe, $site['path']);
    $j = json_decode(trim((string)strrchr("\n" . trim($out), "\n")), true);
    return is_array($j) ? $j : ['ok' => false, 'error' => trim($err) !== '' ? trim($err) : 'no answer from the site probe (exit ' . $rc . ')'];
}
function fns_crontab(string $user): string { [$rc, $out] = fns_run(['crontab', '-l', '-u', $user]); return $rc === 0 ? $out : ''; }
/** Installs (or puts back) the fnCtrl cron jobs of one site, keeping every other line of the user's crontab. */
function fns_install_cron(array $site, string $php, bool $backup): bool
{
    $bin = fns_php_bin($php);
    $lines = array_values(array_filter(explode("\n", fns_crontab($site['user'])), static fn($l) => $l !== '' && !str_contains($l, FNS_CRON_MARK)
        && !str_contains($l, $site['path'] . '/bin/fncontrol-license-check.php') && !str_contains($l, $site['path'] . '/bin/fncontrol-housekeeping.php')
        && (!$backup || !str_contains($l, $site['path'] . '/bin/fncontrol-backup.php'))));
    $lines[] = '* * * * * ' . $bin . ' ' . $site['path'] . '/bin/fncontrol-license-check.php >/dev/null 2>&1 ' . FNS_CRON_MARK;
    $lines[] = '17 3 * * * ' . $bin . ' ' . $site['path'] . '/bin/fncontrol-housekeeping.php >/dev/null 2>&1 ' . FNS_CRON_MARK;
    if ($backup) $lines[] = '40 2 * * * ' . $bin . ' ' . $site['path'] . '/bin/fncontrol-backup.php >/dev/null 2>&1 ' . FNS_CRON_MARK;
    [$rc] = fns_run(['crontab', '-u', $site['user'], '-'], implode("\n", $lines) . "\n");
    return $rc === 0;
}
/** @return array{license:bool,housekeeping:bool,backup:bool} */
function fns_cron_state(array $site): array
{
    $c = fns_crontab($site['user']);
    $has = static fn(string $script): bool => (bool)preg_match('#^\s*[^\#\s][^\n]*' . preg_quote($site['path'] . '/bin/' . $script, '#') . '#m', $c);
    return ['license' => $has('fncontrol-license-check.php'), 'housekeeping' => $has('fncontrol-housekeeping.php'), 'backup' => $has('fncontrol-backup.php')];
}
/** Days until the certificate served for $domain on this server expires, or null when none could be read. */
function fns_ssl_days(string $domain): ?int
{
    $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $domain, 'SNI_enabled' => true]]);
    $s = @stream_socket_client('ssl://127.0.0.1:443', $no, $str, 5, STREAM_CLIENT_CONNECT, $ctx);
    if ($s === false) return null;
    $cert = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
    fclose($s);
    $info = $cert ? openssl_x509_parse($cert) : false;
    if (!is_array($info)) return null;
    $self = ($info['issuer']['CN'] ?? '') === ($info['subject']['CN'] ?? '') && ($info['issuer']['O'] ?? '') === ($info['subject']['O'] ?? '');
    return $self ? -1 : (int)floor(((int)$info['validTo_time_t'] - time()) / 86400);
}
/** health.php through the local web server, with the site's own name. */
function fns_health(string $domain): bool
{
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true, 'header' => "Host: $domain\r\n"], 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $domain]]);
    $body = @file_get_contents('https://127.0.0.1/health.php', false, $ctx);
    return is_string($body) && str_contains($body, '"status":"ok"');
}

// ---------------------------------------------------------------- arguments
$argvList = array_slice($argv ?? [], 1);
$command = (string)array_shift($argvList);
$opt = [];
foreach ($argvList as $a) if (preg_match('/^--([a-z-]+)=(.*)$/s', $a, $m)) $opt[$m[1]] = $m[2]; elseif (preg_match('/^--([a-z-]+)$/', $a, $m)) $opt[$m[1]] = '1';
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) fns_fail('Run as root (the panel uses sudo -n).');
$workdir = rtrim((string)($opt['workdir'] ?? ''), '/');
if ($workdir === '' || !is_dir($workdir) || is_link($workdir) || !str_starts_with(realpath($workdir) ?: '', '/tmp/') || (fileperms($workdir) & 0077) !== 0) fns_fail('Invalid work folder (must be a private folder under /tmp).');
$php = (string)($opt['php'] ?? '8.3');
if (!preg_match(FNS_PHP_RE, $php)) fns_fail('Unsupported PHP version ' . $php . ' (8.3 or newer).');

// ---------------------------------------------------------------- preflight
if ($command === 'preflight') {
    $clp = fns_which('clpctl');
    fns_step('ssh', 'ok', 'SSH connection and sudo');
    fns_step('cloudpanel', $clp ? 'ok' : 'error', $clp ? 'CloudPanel command line (clpctl) available' : 'CloudPanel command line (clpctl) not found');
    $bin = fns_which('php' . $php);
    $missing = [];
    if ($bin) { [, $mods] = fns_run([$bin, '-m']); $loaded = array_map('strtolower', array_map('trim', explode("\n", $mods))); foreach (FNS_EXTENSIONS as $e) if (!in_array($e, $loaded, true)) $missing[] = $e; }
    fns_step('php', $bin && !$missing ? 'ok' : 'error', $bin ? ('PHP ' . $php . ($missing ? ' — missing extensions: ' . implode(', ', $missing) : ' and required extensions')) : 'PHP ' . $php . ' not installed');
    [$rc, $v] = fns_run([fns_which('mariadb') ?? (fns_which('mysql') ?? 'mysql'), '--version']);
    $isMaria = $rc === 0 && stripos($v, 'mariadb') !== false;
    fns_step('mariadb', $isMaria ? 'ok' : 'warn', $isMaria ? 'MariaDB ' . (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $v, $m) ? $m[1] : trim($v)) : 'MariaDB not detected (fnCtrl needs MariaDB)');
    $free = (int)(@disk_free_space('/home') ?: 0);
    fns_step('disk', $free > 2 * 1024 ** 3 ? 'ok' : 'warn', round($free / 1024 ** 3, 1) . ' GB free');
    $templates = [];
    if ($clp) { [, $tl] = fns_run([$clp, 'vhost-templates:list']); if (preg_match_all('/\b(Laravel\s+\d+)\b/', $tl, $mm)) $templates = array_values(array_unique($mm[1])); }
    fns_finish($clp !== null && $bin !== null && !$missing, ['php' => $php, 'templates' => $templates, 'sites' => fns_find_sites()]);
}

// ---------------------------------------------------------------- create
if ($command === 'create') {
    $domain = strtolower((string)($opt['domain'] ?? ''));
    if (!preg_match(FNS_DOMAIN_RE, $domain)) fns_fail('Invalid domain.');
    $user = (string)($opt['site-user'] ?? fns_site_user_for($domain));
    if (!preg_match(FNS_USER_RE, $user)) fns_fail('Invalid site user name (3–32 characters: lowercase letters, digits, hyphens).');
    $clp = fns_which('clpctl');
    if ($clp === null) fns_fail('CloudPanel command line (clpctl) not found on this server.');
    $phpBin = fns_which('php' . $php);
    if ($phpBin === null) fns_fail('PHP ' . $php . ' is not installed on this server.');

    // 1) everything that can be checked is checked before anything is created
    fns_step('checks', 'running', 'Checking the server and the package');
    foreach (glob('/home/*/htdocs/' . $domain) ?: [] as $d) fns_fail('A site for ' . $domain . ' already exists (' . $d . '). Nothing was changed.');
    if (file_exists('/etc/nginx/sites-enabled/' . $domain . '.conf')) fns_fail('A web server configuration for ' . $domain . ' already exists. Nothing was changed.');
    if (posix_getpwnam($user) !== false) fns_fail('The system user ' . $user . ' already exists. Choose another site user. Nothing was changed.');
    $dbName = fns_db_name_for($user);
    $mysql = fns_which('mariadb') ?? fns_which('mysql');
    if ($mysql !== null) { [$rc, $o] = fns_run([$mysql, '-N', '-e', 'SHOW DATABASES']); if ($rc === 0 && in_array($dbName, array_map('trim', explode("\n", $o)), true)) fns_fail('The database ' . $dbName . ' already exists. Nothing was changed.'); }
    $answersIn = json_decode((string)@file_get_contents($workdir . '/answers.json'), true);
    if (!is_array($answersIn) || ($answersIn['format'] ?? '') !== 'fnctrl-install-answers') fns_fail('The answers sent by the panel are missing or invalid.');
    $stage = $workdir . '/package';
    try { $version = fns_extract_package($workdir . '/package.zip', $stage); } catch (Throwable $e) { fns_fail($e->getMessage() . '. Nothing was changed.'); }
    $template = (string)($opt['vhost-template'] ?? '');
    if ($template === '') {
        [, $tl] = fns_run([$clp, 'vhost-templates:list']);
        $best = 0;
        if (preg_match_all('/\bLaravel\s+(\d+)\b/', $tl, $mm)) foreach ($mm[1] as $n) if ((int)$n > $best) { $best = (int)$n; $template = 'Laravel ' . $n; }
        if ($template === '') fns_fail('No vhost template with the document root "public" was found (expected one named "Laravel <n>"). Run "clpctl vhost-templates:import" on the server, or give --vhost-template. Nothing was changed.');
    }
    $ips = @gethostbynamel($domain) ?: [];
    fns_step('checks', 'ok', 'Server and package checked (fnCtrl ' . $version . ', template ' . $template . ')', ['dns' => $ips]);

    $created = ['site' => false];
    $rollback = static function (string $why) use (&$created, $clp, $domain, $dbName): never {
        if ($created['site']) {
            fns_step('rollback', 'running', 'Removing what this run created');
            [$rc] = fns_run([$clp, 'site:delete', '--domainName=' . $domain, '--force']);
            fns_step('rollback', $rc === 0 ? 'ok' : 'error', $rc === 0 ? 'Site removed. If the database ' . $dbName . ' is still listed in CloudPanel, delete it there.' : 'Could not remove the site. Delete ' . $domain . ' in CloudPanel.');
        }
        fns_fail($why);
    };

    // 2) CloudPanel site (site user, PHP-FPM pool, web server configuration)
    fns_step('site', 'running', 'Creating site user and PHP ' . $php . ' site');
    [$rc, , $err] = fns_run([$clp, 'site:add:php', '--domainName=' . $domain, '--phpVersion=' . $php, '--vhostTemplate=' . $template, '--siteUser=' . $user, '--siteUserPassword=' . fns_random_password(24)]);
    if ($rc !== 0) fns_fail('CloudPanel could not create the site: ' . trim((string)preg_replace('/--siteUserPassword=\S+/', '--siteUserPassword=********', $err)) . '. Nothing else was changed.');
    $created['site'] = true;
    $sitePath = '/home/' . $user . '/htdocs/' . $domain;
    if (!is_dir($sitePath)) $rollback('CloudPanel created the site, but its folder ' . $sitePath . ' is missing.');
    fns_step('site', 'ok', 'Site created (' . $user . ')');

    // 3) database (password made here, never shown)
    fns_step('database', 'running', 'Creating database and database user');
    $dbPass = fns_random_password(32);
    [$rc, , $err] = fns_run([$clp, 'db:add', '--domainName=' . $domain, '--databaseName=' . $dbName, '--databaseUserName=' . $dbName, '--databaseUserPassword=' . $dbPass]);
    // the password must never reach the panel, even inside an error message
    if ($rc !== 0) $rollback('CloudPanel could not create the database: ' . trim(str_replace($dbPass, '********', $err)));
    fns_step('database', 'ok', 'Database ' . $dbName . ' created');

    // 4) files
    fns_step('files', 'running', 'Copying fnCtrl ' . $version . ' files');
    foreach (scandir($sitePath) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        if (in_array($f, ['index.html', 'index.php', 'public'], true) && (is_file("$sitePath/$f") || (is_dir("$sitePath/$f") && count(scandir("$sitePath/$f") ?: []) <= 3))) { fns_run(['rm', '-rf', '--', "$sitePath/$f"]); continue; }
        $rollback('The new site folder is not empty (' . $f . ').');
    }
    [$rc, , $err] = fns_run(['cp', '-a', '--', $stage . '/.', $sitePath . '/']);
    if ($rc !== 0) $rollback('Could not copy the files: ' . trim($err));
    fns_apply_permissions($sitePath, $user);
    fns_step('files', 'ok', 'Files copied');

    // 5) fnCtrl installer, as the site user, with the answers completed here (database, address)
    fns_step('install', 'running', 'Creating tables and running migrations');
    $answers = $answersIn;
    $answers['db'] = ['host' => '127.0.0.1', 'port' => 3306, 'name' => $dbName, 'user' => $dbName, 'pass' => $dbPass];
    $answers['base_url'] = 'https://' . $domain;
    $privDir = '/home/' . $user . '/.fnctrl-install-' . bin2hex(random_bytes(6));
    if (!mkdir($privDir, 0700)) $rollback('Cannot create the private answers folder.');
    $answersFile = $privDir . '/answers.json';
    $old = umask(0077);
    file_put_contents($answersFile, json_encode($answers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    umask($old);
    unset($answers, $dbPass);
    fns_run(['chown', '-R', $user . ':' . $user, $privDir]);
    @chmod($answersFile, 0600);
    $result = null; $errors = [];
    [$rc, , $err] = fns_run(['sudo', '-n', '-u', $user, '-H', $phpBin, 'bin/fncontrol-install.php', '--answers=' . $answersFile, '--json'], null, $sitePath,
        static function (string $line) use (&$result, &$errors): void {
            $e = json_decode($line, true);
            if (!is_array($e)) return;
            if (($e['event'] ?? '') === 'step') fns_step('install', 'running', (string)($e['text'] ?? ''));
            elseif (($e['event'] ?? '') === 'error') $errors[] = (string)($e['message'] ?? '');
            elseif (($e['event'] ?? '') === 'result') $result = $e;
        });
    fns_run(['rm', '-rf', '--', $privDir]); // the installer already deleted the answers file; the folder goes too
    if (!is_array($result) || $rc === 1) $rollback('The fnCtrl installer stopped: ' . ($errors ? implode(' ', $errors) : trim($err)));
    fns_step('install', ($result['ok'] ?? false) ? 'ok' : 'warn', 'fnCtrl installed (' . (int)($result['migrations'] ?? 0) . ' migrations)');
    fns_apply_permissions($sitePath, $user);
    $warnings = [];
    if (!($result['ok'] ?? false)) $warnings[] = 'A self-check of the installer failed. Run Check & repair.';

    // 6) licence (installed by the installer from the answers; only reported here)
    $lic = is_array($result['license'] ?? null) ? $result['license'] : ['given' => false];
    if ($lic['given'] ?? false) {
        fns_step('license', ($lic['ok'] ?? false) ? 'ok' : 'warn', ($lic['ok'] ?? false) ? 'Licence installed' : 'Licence not installed: ' . ($lic['error'] ?? ''));
        if (!($lic['ok'] ?? false)) $warnings[] = 'The licence was not installed. The installation runs in the 3-day trial until a licence is pasted on its Licence page.';
    }

    // 7) cron jobs
    fns_step('cron', 'running', 'Setting up cron jobs');
    $site = ['domain' => $domain, 'path' => $sitePath, 'user' => $user];
    $cronOk = fns_install_cron($site, $php, ($opt['backup-cron'] ?? '0') === '1');
    fns_step('cron', $cronOk ? 'ok' : 'warn', $cronOk ? 'Cron jobs set up (licence check, housekeeping' . (($opt['backup-cron'] ?? '0') === '1' ? ', backup' : '') . ')' : 'Cron jobs could not be set up');
    if (!$cronOk) $warnings[] = 'Cron jobs are missing. Use Check & repair.';

    // 8) SSL certificate (a failure is not fatal: CloudPanel's self-signed certificate stays until it is issued)
    fns_step('ssl', 'running', 'Issuing SSL certificate');
    [$rc, $o, $err] = fns_run([$clp, 'lets-encrypt:install:certificate', '--domainName=' . $domain]);
    fns_step('ssl', $rc === 0 ? 'ok' : 'warn', $rc === 0 ? 'SSL certificate issued' : 'SSL certificate not issued: ' . trim($err !== '' ? $err : $o));
    if ($rc !== 0) $warnings[] = 'No SSL certificate yet. Check that the domain points to this server (with Cloudflare: "DNS only" while issuing), then use Check & repair.';

    // 9) health
    fns_step('health', 'running', 'Final health check');
    $healthy = fns_health($domain);
    fns_step('health', $healthy ? 'ok' : 'warn', $healthy ? 'health.php answers ok' : 'health.php did not answer ok through the web server');
    if (!$healthy) $warnings[] = 'The site did not answer. In CloudPanel, check that the site\'s root directory is "public".';

    fns_finish(true, ['domain' => $domain, 'site_user' => $user, 'database' => $dbName, 'path' => $sitePath, 'version' => $version,
        'login_url' => (string)($result['login_url'] ?? ''), 'admin_login' => (string)($result['admin_login'] ?? ''), 'admin_password' => (string)($result['admin_password'] ?? ''),
        'must_change_password' => (bool)($result['must_change_password'] ?? true), 'install_code' => (string)($result['install_code'] ?? ''), 'license' => $lic,
        'setup_wizard' => (bool)($result['setup_wizard'] ?? true), 'warnings' => $warnings]);
}

// ---------------------------------------------------------------- check
if ($command === 'check' || $command === 'repair') {
    $domain = strtolower((string)($opt['domain'] ?? ''));
    if (!preg_match(FNS_DOMAIN_RE, $domain)) fns_fail('Invalid domain.');
    $site = fns_site($domain);
    if ($site['user'] === '' || $site['user'] === 'root') fns_fail('The site folder belongs to root or an unknown user; repair it by hand.');
    $pkgVersion = null; $pkgTree = null; $stage = $workdir . '/package';
    if (is_file($workdir . '/package.zip')) {
        try { $pkgVersion = fns_extract_package($workdir . '/package.zip', $stage); $pkgTree = fns_tree($stage); } catch (Throwable $e) { fns_fail('Package: ' . $e->getMessage()); }
    }
    $fileDiff = static function () use ($site, &$pkgTree): array {
        $have = fns_tree($site['path']);
        $changed = []; $missing = [];
        foreach ($pkgTree as $rel => $hash) { if (!isset($have[$rel])) $missing[] = $rel; elseif (!hash_equals($hash, $have[$rel])) $changed[] = $rel; }
        return [$changed, $missing];
    };
}

if ($command === 'check') {
    $checks = [];
    $add = static function (string $id, string $level, string $title, string $detail, string $repair = '') use (&$checks): void { $checks[] = compact('id', 'level', 'title', 'detail', 'repair'); fns_step($id, $level, $title . ': ' . $detail); };
    if ($pkgTree === null) $add('files', 'warn', 'Program files', 'No official package for ' . $site['version'] . ' in the panel, so the files were not compared.');
    elseif ($pkgVersion !== $site['version']) $add('files', 'warn', 'Program files', 'The package is ' . $pkgVersion . ' but the site runs ' . $site['version'] . '. Add the ' . $site['version'] . ' package to the panel.');
    else {
        [$changed, $missing] = $fileDiff();
        $n = count($changed) + count($missing);
        $list = implode(', ', array_slice(array_merge($changed, $missing), 0, 4)) . ($n > 4 ? ', …' : '');
        $add('files', $n === 0 ? 'ok' : 'error', 'Program files', $n === 0 ? 'All ' . count($pkgTree) . ' files match the official ' . $pkgVersion . ' package' : count($changed) . ' changed, ' . count($missing) . ' missing (' . $list . ')', $n ? 'files' : '');
    }
    $probe = fns_probe($site, 'check', $php, $workdir);
    if (!($probe['ok'] ?? false)) $add('app', 'error', 'Application', (string)($probe['error'] ?? 'no answer'));
    else {
        $m = $probe['migrations'];
        $add('migrations', $m['pending'] === [] ? 'ok' : 'error', 'Database migrations', $m['applied'] . ' of ' . $m['total'] . ' applied' . ($m['pending'] ? ' · pending: ' . implode(', ', $m['pending']) : ''), $m['pending'] ? 'migrations' : '');
        $l = $probe['license'];
        $licLevel = $l['licensed'] && $l['status'] === 'active' ? 'ok' : ($l['status'] === 'readonly' ? 'error' : 'warn');
        $add('license', $licLevel, 'Licence', ucfirst($l['status']) . ($l['until'] !== '' ? ' until ' . $l['until'] : '') . ($l['max_users'] ? ' · ' . (int)$l['active_users'] . ' of ' . $l['max_users'] . ' users' : '') . ($l['install_code'] !== '' ? ' · code ' . $l['install_code'] : ''));
        $k = $probe['totp_key'];
        if (!$k['exists']) $add('totp', 'warn', 'Two-step verification key', 'storage/secrets/totp.key not found (restore it from your backup if 2FA was in use)');
        $age = $probe['newest_backup_at'] > 0 ? (int)floor((time() - $probe['newest_backup_at']) / 3600) : null;
        $add('backups', $age !== null && $age <= 48 ? 'ok' : 'warn', 'Backups', $age === null ? 'No fnCtrl backup in storage/backups (CloudPanel backups may still exist)' : 'Newest fnCtrl backup ' . ($age < 1 ? 'less than 1 hour' : $age . ' hours') . ' ago');
    }
    $perm = fns_permission_problems($site['path'], $site['user']);
    $add('permissions', $perm ? 'warn' : 'ok', 'File permissions', $perm ? implode('; ', $perm) : 'config.php, storage and secrets protected', $perm ? 'permissions' : '');
    $cron = fns_cron_state($site);
    $add('cron', $cron['license'] && $cron['housekeeping'] ? 'ok' : 'error', 'Cron jobs', $cron['license'] && $cron['housekeeping'] ? 'Licence check and housekeeping set up' . ($cron['backup'] ? ', backup too' : '') : 'Missing: ' . implode(', ', array_keys(array_filter(['licence check' => !$cron['license'], 'housekeeping' => !$cron['housekeeping']]))), $cron['license'] && $cron['housekeeping'] ? '' : 'cron');
    $days = fns_ssl_days($domain);
    $add('ssl', $days === null || $days < 0 ? 'error' : ($days < 15 ? 'warn' : 'ok'), 'SSL certificate', $days === null ? 'No certificate could be read' : ($days < 0 ? 'Self-signed certificate (not issued yet)' : 'Valid for ' . $days . ' more days'), $days === null || $days < 15 ? 'ssl' : '');
    $bin = fns_which('php' . $php);
    $missingExt = [];
    if ($bin) { [, $mods] = fns_run([$bin, '-m']); $loaded = array_map('strtolower', array_map('trim', explode("\n", $mods))); foreach (FNS_EXTENSIONS as $e) if (!in_array($e, $loaded, true)) $missingExt[] = $e; }
    $add('php', $bin && !$missingExt ? 'ok' : 'error', 'PHP and extensions', $bin ? 'PHP ' . $php . ($missingExt ? ' · missing: ' . implode(', ', $missingExt) : ' · all ' . count(FNS_EXTENSIONS) . ' required extensions loaded') : 'PHP ' . $php . ' not installed');
    $add('health', fns_health($domain) ? 'ok' : 'error', 'System health page', fns_health($domain) ? 'health.php answers ok' : 'health.php does not answer ok');
    $free = (int)(@disk_free_space($site['path']) ?: 0);
    $add('disk', $free > 2 * 1024 ** 3 ? 'ok' : 'warn', 'Disk space', round($free / 1024 ** 3, 1) . ' GB free');
    $levels = array_count_values(array_column($checks, 'level'));
    fns_finish(true, ['domain' => $domain, 'version' => $site['version'], 'checks' => $checks, 'summary' => ['ok' => $levels['ok'] ?? 0, 'warn' => $levels['warn'] ?? 0, 'error' => $levels['error'] ?? 0]]);
}

// ---------------------------------------------------------------- repair
if ($command === 'repair') {
    $actions = array_values(array_intersect(FNS_REPAIR_ACTIONS, array_map('trim', explode(',', (string)($opt['actions'] ?? '')))));
    if ($actions === []) fns_fail('No repair action given.');
    $done = []; $failed = [];
    // a database backup first, with the application's own backup (encrypted when a backup key is set)
    if (array_intersect($actions, ['files', 'migrations']) !== []) {
        fns_step('backup', 'running', 'Backing up the database');
        [$rc, $o, $err] = fns_run(['sudo', '-n', '-u', $site['user'], '-H', fns_php_bin($php), 'bin/fncontrol-backup.php'], null, $site['path']);
        if ($rc !== 0) fns_fail('The database backup failed, so nothing was repaired: ' . trim($err));
        fns_step('backup', 'ok', 'Database backed up (' . basename(trim($o)) . ')');
    }
    foreach ($actions as $a) {
        if ($a === 'files') {
            if ($pkgTree === null || $pkgVersion !== $site['version']) { $failed[] = $a; fns_step('files', 'error', 'The official ' . $site['version'] . ' package is needed to restore files'); continue; }
            [$changed, $missing] = $fileDiff();
            $list = array_merge($changed, $missing);
            if ($list === []) { $done[] = $a; fns_step('files', 'ok', 'All files already match'); continue; }
            fns_step('files', 'running', 'Saving the ' . count($changed) . ' changed files, then restoring ' . count($list) . ' files');
            $bakDir = '/root/fnctrl-repair-backups';
            if (!is_dir($bakDir)) mkdir($bakDir, 0700, true);
            $bak = $bakDir . '/' . $domain . '-' . date('Ymd-His') . '.tar.gz';
            if ($changed) { [$rc] = fns_run(array_merge(['tar', '-czf', $bak, '-C', $site['path'], '--'], $changed)); if ($rc !== 0) { $failed[] = $a; fns_step('files', 'error', 'Could not save the changed files; nothing was restored'); continue; } @chmod($bak, 0600); }
            $ok = true;
            foreach ($list as $rel) {
                $dst = $site['path'] . '/' . $rel;
                if (is_link($dst)) @unlink($dst);
                if (!is_dir(dirname($dst))) mkdir(dirname($dst), 0750, true);
                if (!copy($stage . '/' . $rel, $dst)) { $ok = false; break; }
            }
            fns_apply_permissions($site['path'], $site['user']);
            $ok ? $done[] = $a : $failed[] = $a;
            fns_step('files', $ok ? 'ok' : 'error', $ok ? count($list) . ' files restored' . ($changed ? ' (old copies in ' . $bak . ')' : '') : 'Restoring files stopped');
        } elseif ($a === 'migrations') {
            fns_step('migrations', 'running', 'Applying pending migrations');
            $r = fns_probe($site, 'migrate', $php, $workdir);
            ($r['ok'] ?? false) ? $done[] = $a : $failed[] = $a;
            fns_step('migrations', ($r['ok'] ?? false) ? 'ok' : 'error', ($r['ok'] ?? false) ? (($r['applied'] ?? []) ? 'Applied: ' . implode(', ', $r['applied']) : 'No pending migrations') : 'Migrations failed: ' . ($r['error'] ?? ''));
        } elseif ($a === 'permissions') {
            fns_apply_permissions($site['path'], $site['user']);
            $left = fns_permission_problems($site['path'], $site['user']);
            $left ? $failed[] = $a : $done[] = $a;
            fns_step('permissions', $left ? 'error' : 'ok', $left ? 'Still wrong: ' . implode('; ', $left) : 'Permissions fixed');
        } elseif ($a === 'cron') {
            $ok = fns_install_cron($site, $php, fns_cron_state($site)['backup']);
            $ok ? $done[] = $a : $failed[] = $a;
            fns_step('cron', $ok ? 'ok' : 'error', $ok ? 'Cron jobs set up' : 'Cron jobs could not be set up');
        } elseif ($a === 'ssl') {
            $clp = fns_which('clpctl');
            [$rc, $o, $err] = $clp ? fns_run([$clp, 'lets-encrypt:install:certificate', '--domainName=' . $domain]) : [1, '', 'clpctl not found'];
            $rc === 0 ? $done[] = $a : $failed[] = $a;
            fns_step('ssl', $rc === 0 ? 'ok' : 'error', $rc === 0 ? 'SSL certificate issued' : 'SSL certificate not issued: ' . trim($err !== '' ? $err : $o));
        }
    }
    fns_finish($failed === [], ['domain' => $domain, 'done' => $done, 'failed' => $failed]);
}

fns_fail('Unknown command. Use preflight, create, check or repair.');
