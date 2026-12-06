<?php
declare(strict_types=1);
/*
 * fnCtrl installer panel: shared helpers (local storage, validation, SSH jobs).
 * The panel runs on the operator's own computer only (php -S 127.0.0.1:8090). It stores no passwords: servers are
 * reached with the operator's SSH key, and the admin password and licence travel once, in an answers file that is
 * deleted locally right after the upload and on the server by the installer as soon as it is read.
 */

const FNP_VERSION = '1.0.0';
const FNP_DOMAIN_RE = '/^(?=.{4,190}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';
const FNP_HOST_RE = '/^[A-Za-z0-9.:-]{1,253}$/';
const FNP_SSH_USER_RE = '/^[a-z_][a-z0-9_.-]{0,31}$/';
const FNP_SITE_USER_RE = '/^[a-z][a-z0-9-]{2,31}$/';
const FNP_TEMPLATE_RE = '/^[A-Za-z0-9 ._-]{1,60}$/';
const FNP_INSTALL_ID_RE = '/^FNC(-[0-9A-HJKMNP-TV-Z]{4}){4}$/';
const FNP_WORKDIR_RE = '#^/tmp/fnctrl-panel-[A-Za-z0-9]{6,12}$#';
const FNP_REPAIR_ACTIONS = ['files', 'migrations', 'permissions', 'cron', 'ssl'];

function fnp_root(): string { return dirname(__DIR__); }
function fnp_data(string $rel = ''): string
{
    $base = getenv('FNCTRL_PANEL_DATA') ?: fnp_root() . '/data';
    foreach (['', '/packages', '/jobs'] as $d) if (!is_dir($base . $d)) @mkdir($base . $d, 0700, true);
    return $base . ($rel !== '' ? '/' . $rel : '');
}
function fnp_read_json(string $file, array $default = []): array { $j = is_file($file) ? json_decode((string)file_get_contents($file), true) : null; return is_array($j) ? $j : $default; }
function fnp_write_json(string $file, array $data): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $old = umask(0077);
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    umask($old);
    rename($tmp, $file);
}
function fnp_is_windows(): bool { return DIRECTORY_SEPARATOR === '\\'; }

// ------------------------------------------------------------------ servers (no passwords, ever)
/** @return list<array{id:string,name:string,host:string,port:int,user:string,key:string}> */
function fnp_servers(): array { return array_values(fnp_read_json(fnp_data('servers.json'))); }
function fnp_server(string $id): ?array { foreach (fnp_servers() as $s) if ($s['id'] === $id) return $s; return null; }
function fnp_expand_home(string $p): string
{
    if (str_starts_with($p, '~/') || str_starts_with($p, '~\\')) $p = (getenv('HOME') ?: (getenv('USERPROFILE') ?: '')) . substr($p, 1);
    return $p;
}
/** @return array{0:?array,1:string} the cleaned server, or null and an error */
function fnp_validate_server(array $in): array
{
    $s = ['id' => (string)($in['id'] ?? ''), 'name' => trim((string)($in['name'] ?? '')), 'host' => trim((string)($in['host'] ?? '')),
        'port' => (int)($in['port'] ?? 22), 'user' => trim((string)($in['user'] ?? '')), 'key' => trim((string)($in['key'] ?? ''))];
    if ($s['id'] === '' || !preg_match('/^[a-f0-9]{12}$/', $s['id'])) $s['id'] = bin2hex(random_bytes(6));
    if ($s['name'] === '') $s['name'] = $s['host'];
    if (mb_strlen($s['name']) > 60) return [null, 'The server name is too long (60 characters at most).'];
    if (!preg_match(FNP_HOST_RE, $s['host']) || str_starts_with($s['host'], '-')) return [null, 'Enter a valid host name or IP address.'];
    if ($s['port'] < 1 || $s['port'] > 65535) return [null, 'Enter a valid SSH port.'];
    if (!preg_match(FNP_SSH_USER_RE, $s['user'])) return [null, 'Enter a valid SSH user name.'];
    if ($s['key'] !== '') {
        $k = fnp_expand_home($s['key']);
        if (!is_file($k)) return [null, 'The SSH key file was not found on this computer: ' . $s['key']];
        if (str_ends_with($k, '.pub')) return [null, 'Choose the private key file, not the .pub file.'];
    }
    return [$s, ''];
}
function fnp_save_server(array $s): void
{
    $all = fnp_servers();
    $found = false;
    foreach ($all as $i => $x) if ($x['id'] === $s['id']) { $all[$i] = $s; $found = true; }
    if (!$found) $all[] = $s;
    fnp_write_json(fnp_data('servers.json'), $all);
}
function fnp_delete_server(string $id): void { fnp_write_json(fnp_data('servers.json'), array_values(array_filter(fnp_servers(), static fn($s) => $s['id'] !== $id))); }

// ------------------------------------------------------------------ packages
/** @return array<string,array{version:string,file:string,size:int,added:int}> version => package */
function fnp_packages(): array
{
    $out = [];
    foreach (glob(fnp_data('packages') . '/fnctrl-*.zip') ?: [] as $f) {
        if (preg_match('/fnctrl-(\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?)\.zip$/', $f, $m)) $out[$m[1]] = ['version' => $m[1], 'file' => basename($f), 'size' => (int)filesize($f), 'added' => (int)filemtime($f)];
    }
    uksort($out, static fn($a, $b) => version_compare($b, $a));
    return $out;
}
/** Checks an uploaded ZIP and stores it as packages/fnctrl-<version>.zip. @return array{0:?string,1:string} version or error */
function fnp_store_package(string $tmpFile): array
{
    if (!class_exists(ZipArchive::class)) return [null, 'The PHP zip extension is needed on this computer to read packages.'];
    $z = new ZipArchive();
    if ($z->open($tmpFile) !== true) return [null, 'This is not a ZIP file.'];
    $prefix = null;
    for ($i = 0; $i < $z->numFiles; $i++) { $n = (string)$z->getNameIndex($i); if ($n === 'VERSION') { $prefix = ''; break; } if (preg_match('#^([^/]+/)VERSION$#', $n, $m)) $prefix = $m[1]; }
    if ($prefix === null || $z->locateName($prefix . 'bin/fncontrol-install.php') === false || $z->locateName($prefix . 'app/core/install.php') === false) { $z->close(); return [null, 'This ZIP is not an fnCtrl release (VERSION or the installer is missing).']; }
    $v = trim((string)$z->getFromName($prefix . 'VERSION'));
    $hasAnswers = str_contains((string)$z->getFromName($prefix . 'app/core/install.php'), 'function install_read_answers');
    $z->close();
    if (!preg_match('/^\d+\.\d+\.\d+(-[A-Za-z0-9.-]+)?$/', $v)) return [null, 'The VERSION file in the package is invalid.'];
    $dest = fnp_data('packages') . '/fnctrl-' . $v . '.zip';
    if (!@copy($tmpFile, $dest)) return [null, 'The package could not be saved.'];
    @chmod($dest, 0600);
    $meta = fnp_read_json(fnp_data('packages.json'));
    $meta[$v] = ['installer' => $hasAnswers];
    fnp_write_json(fnp_data('packages.json'), $meta);
    return [$v, ''];
}
function fnp_package_can_install(string $version): bool { return (bool)(fnp_read_json(fnp_data('packages.json'))[$version]['installer'] ?? false); }

/** Same format and alphabet as license_install_code() in fnCtrl (Crockford base32, no I, L, O, U). */
function fnp_new_install_code(): string
{
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $bits = ''; foreach (str_split(random_bytes(10)) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $chars = ''; foreach (str_split($bits, 5) as $chunk) $chars .= $alphabet[bindec($chunk)];
    return 'FNC-' . implode('-', str_split($chars, 4));
}
/** Site user CloudPanel will get, from the domain (same rule as the server script). */
function fnp_site_user_for(string $domain): string
{
    $parts = explode('.', $domain);
    if (count($parts) > 2) array_pop($parts); else $parts = [$parts[0]];
    $u = trim((string)preg_replace('/[^a-z0-9]+/', '-', implode('-', $parts)), '-');
    if ($u === '' || !preg_match('/^[a-z]/', $u)) $u = 'fnc-' . $u;
    return rtrim(substr($u, 0, 32), '-');
}

/** Same rule as password_problem() in fnCtrl. */
function fnp_password_problem(string $pw): ?string
{
    if (strlen($pw) < 10) return 'The password must have at least 10 characters.';
    if (strlen($pw) > 128) return 'The password is too long (128 characters at most).';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) return 'The password must contain letters and numbers.';
    $fold = static fn(string $p): string => strtr(strtolower(str_replace(['_', '-', '.', ' '], '', $p)), ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's']);
    foreach (['password', 'password1', 'password123', 'letmein', 'letmein123', 'qwerty', 'qwerty123', 'admin', 'admin123', 'welcome', 'welcome123', 'changeme', 'iloveyou', '123456789', '12345678', '111111', '000000', 'abc123', 'abcd1234'] as $w) if ($fold($pw) === $fold($w)) return 'This password is too common.';
    return null;
}

/**
 * Validates a new installation request from the wizard. @return array{0:?array,1:string} the job spec (with the
 * answers that go to the server) or an error.
 */
function fnp_validate_install(array $in): array
{
    $server = fnp_server((string)($in['server'] ?? ''));
    if (!$server) return [null, 'Choose a server.'];
    $domain = strtolower(trim((string)($in['domain'] ?? '')));
    if (!preg_match(FNP_DOMAIN_RE, $domain)) return [null, 'Enter a valid domain, for example cmr.client-company.com.'];
    $siteUser = trim((string)($in['site_user'] ?? '')) ?: fnp_site_user_for($domain);
    if (!preg_match(FNP_SITE_USER_RE, $siteUser)) return [null, 'The site user must have 3 to 32 characters: lowercase letters, digits and hyphens, starting with a letter.'];
    $version = (string)($in['package'] ?? '');
    if (!isset(fnp_packages()[$version])) return [null, 'Choose an fnCtrl package.'];
    if (!fnp_package_can_install($version)) return [null, 'The package ' . $version . ' is older than the installer panel (it cannot read an answers file). Use fnCtrl 2.4.0 or newer.'];
    $company = trim((string)($in['company'] ?? ''));
    if ($company === '' || mb_strlen($company) > 190) return [null, 'Enter the company name (190 characters at most).'];
    $prefix = strtoupper(trim((string)($in['sh_prefix'] ?? '')));
    if (!preg_match('/^[A-Z]{1,4}$/', $prefix)) return [null, 'The shipment number prefix must be 1 to 4 capital letters.'];
    $fields = ['street' => 190, 'postcode_city' => 190, 'country' => 100, 'place_city' => 80];
    foreach ($fields as $k => $max) { $v = trim((string)($in[$k] ?? '')); if (mb_strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/', $v)) return [null, 'A company detail is too long or contains invalid characters.']; }
    if (trim((string)($in['place_city'] ?? '')) === '') return [null, 'Enter the place of issue (CMR box 21).'];
    $tz = (string)($in['timezone'] ?? 'Europe/Amsterdam');
    if (!in_array($tz, timezone_identifiers_list(), true)) return [null, 'Choose a valid time zone.'];
    $lang = (string)($in['lang'] ?? 'en');
    if (!in_array($lang, ['en', 'pt', 'nl'], true)) return [null, 'Choose a language.'];
    $code = strtoupper(trim((string)($in['install_id'] ?? '')));
    if (!preg_match(FNP_INSTALL_ID_RE, $code)) return [null, 'The installation code is invalid. Generate a new one.'];
    $license = trim((string)($in['license_text'] ?? ''));
    if ($license !== '') {
        $j = json_decode($license, true);
        if (!is_array($j) || ($j['format'] ?? '') !== 'fncontrol-license' || strlen($license) > 20000) return [null, 'The licence is not a valid fnCtrl licence file. Paste the whole file, or leave it empty for the trial.'];
    }
    $login = strtolower(trim((string)($in['admin_login'] ?? '')));
    if (!preg_match('/^[a-z0-9._-]{2,64}$/', $login)) return [null, 'The admin login must have 2 to 64 lowercase letters, digits, dots, hyphens or underscores.'];
    $name = trim((string)($in['admin_name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) return [null, 'Enter the admin\'s full name.'];
    $pw = (string)($in['admin_password'] ?? '');
    if (($p = fnp_password_problem($pw)) !== null) return [null, $p];
    if ($pw !== (string)($in['admin_password_confirm'] ?? '')) return [null, 'The two passwords are not the same.'];
    $template = trim((string)($in['vhost_template'] ?? ''));
    if ($template !== '' && !preg_match(FNP_TEMPLATE_RE, $template)) return [null, 'Invalid vhost template name.'];
    $answers = ['format' => 'fnctrl-install-answers', 'v' => 1, 'lang' => $lang, 'timezone' => $tz,
        'admin' => ['login' => $login, 'name' => $name, 'password' => $pw, 'must_change_password' => !empty($in['must_change'])],
        'admin_2fa_required' => !empty($in['require_2fa']), 'install_id' => $code,
        'company' => ['sender_name' => $company, 'sender_street' => trim((string)($in['street'] ?? '')), 'sender_postcode_city' => trim((string)($in['postcode_city'] ?? '')),
            'sender_country' => trim((string)($in['country'] ?? '')), 'sh_prefix' => $prefix, 'place_city' => trim((string)($in['place_city'] ?? ''))],
        'license_text' => $license, 'demo' => !empty($in['demo'])];
    $spec = ['type' => 'create', 'server' => $server['id'], 'domain' => $domain, 'site_user' => $siteUser, 'package' => $version,
        'php' => '8.3', 'vhost_template' => $template, 'backup_cron' => !empty($in['backup_cron']),
        'summary' => ['company' => $company, 'admin_login' => $login, 'install_id' => $code, 'license' => $license !== '', 'prefix' => $prefix]];
    return [['spec' => $spec, 'answers' => $answers], ''];
}

// ------------------------------------------------------------------ jobs
function fnp_job_dir(string $id): string { if (!preg_match('/^[a-f0-9]{16}$/', $id)) throw new InvalidArgumentException('bad job id'); return fnp_data('jobs') . '/' . $id; }
/** Starts a job in the background. Secrets ($answers) go to a 0600 file the worker deletes as soon as it is uploaded. */
function fnp_start_job(array $spec, ?array $answers = null): string
{
    $id = bin2hex(random_bytes(8));
    $dir = fnp_job_dir($id);
    mkdir($dir, 0700, true);
    $spec['id'] = $id; $spec['started'] = time();
    fnp_write_json($dir . '/job.json', $spec);
    if ($answers !== null) {
        $old = umask(0077);
        file_put_contents($dir . '/answers.json', json_encode($answers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        umask($old);
        @chmod($dir . '/answers.json', 0600);
    }
    touch($dir . '/events.jsonl');
    $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $worker = __DIR__ . '/worker.php';
    if (fnp_is_windows()) pclose(popen('start "" /B ' . escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . $id . ' > NUL 2>&1', 'r'));
    else exec(escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . $id . ' > /dev/null 2>&1 &');
    return $id;
}
/** @return array{events:list<array>,done:bool,next:int} */
function fnp_job_events(string $id, int $since): array
{
    $dir = fnp_job_dir($id);
    $lines = is_file($dir . '/events.jsonl') ? file($dir . '/events.jsonl', FILE_IGNORE_NEW_LINES) : [];
    $events = [];
    foreach (array_slice($lines ?: [], $since) as $l) { $e = json_decode($l, true); if (is_array($e)) $events[] = $e; }
    return ['events' => $events, 'done' => is_file($dir . '/done'), 'next' => $since + count($events)];
}
function fnp_job_emit(string $dir, array $event): void { file_put_contents($dir . '/events.jsonl', json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX); }

/** ssh/scp options shared by every call: key only, no password prompts, host key remembered on first use. */
function fnp_ssh_base(array $server, string $tool): array
{
    $cmd = [$tool, '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=15', '-o', 'ServerAliveInterval=20'];
    $cmd = array_merge($cmd, $tool === 'scp' ? ['-q', '-P', (string)$server['port']] : ['-p', (string)$server['port']]);
    if ($server['key'] !== '') $cmd = array_merge($cmd, ['-i', fnp_expand_home($server['key']), '-o', 'IdentitiesOnly=yes']);
    return $cmd;
}
/** Quotes one argument for the remote POSIX shell. */
function fnp_rq(string $s): string { return "'" . str_replace("'", "'\\''", $s) . "'"; }
/**
 * Runs a local command (ssh/scp) without a shell. Lines of standard output go to $onLine as they arrive.
 * @param list<string> $cmd
 * @return array{0:int,1:string,2:string}
 */
function fnp_run(array $cmd, ?callable $onLine = null, int $timeout = 1800): array
{
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return [127, '', 'Cannot start ' . $cmd[0] . '. Is OpenSSH installed on this computer?'];
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $out = ''; $err = ''; $buf = ''; $start = time();
    while (true) {
        $r = [$pipes[1], $pipes[2]]; $w = null; $e = null;
        if (@stream_select($r, $w, $e, 1) === false) break;
        foreach ($r as $s) {
            $chunk = (string)fread($s, 65536);
            if ($s === $pipes[1]) { $out .= $chunk; if ($onLine) { $buf .= $chunk; while (($i = strpos($buf, "\n")) !== false) { $onLine(rtrim(substr($buf, 0, $i), "\r")); $buf = substr($buf, $i + 1); } } }
            else $err .= $chunk;
        }
        if (feof($pipes[1]) && feof($pipes[2])) break;
        if (time() - $start > $timeout) { proc_terminate($p); $err .= "\nTimed out."; break; }
    }
    if ($onLine && $buf !== '') $onLine(rtrim($buf, "\r"));
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}
/** Friendlier text for the usual SSH failures. */
function fnp_ssh_error(string $err): string
{
    $e = trim($err);
    if (stripos($e, 'Permission denied') !== false) return 'The server refused the SSH key (Permission denied). Check the user and the key file.';
    if (stripos($e, 'Host key verification failed') !== false || stripos($e, 'REMOTE HOST IDENTIFICATION HAS CHANGED') !== false) return 'The server\'s SSH host key changed. If you reinstalled the server, remove its old entry from known_hosts; otherwise do not continue.';
    if (stripos($e, 'Could not resolve') !== false) return 'The host name could not be found.';
    if (stripos($e, 'timed out') !== false || stripos($e, 'Connection refused') !== false) return 'The server did not answer on the SSH port.';
    if (stripos($e, 'a password is required') !== false || stripos($e, 'a terminal is required') !== false) return 'sudo asks for a password for this SSH user. The panel needs passwordless sudo (NOPASSWD) for it.';
    return $e !== '' ? $e : 'The SSH command failed.';
}
