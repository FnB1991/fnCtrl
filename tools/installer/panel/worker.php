<?php
declare(strict_types=1);
/*
 * fnCtrl installer panel: background worker for one job (started by the panel, never by a browser).
 *   php worker.php <job-id>
 * Copies the server script, the site probe, the package and (for an installation) the answers file into a private
 * temporary folder on the server, runs the server script with sudo, records its events for the browser, and removes
 * the temporary folder again. The local answers file is deleted as soon as it has been uploaded.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
set_time_limit(0);
$id = (string)($argv[1] ?? '');
$dir = fnp_job_dir($id);
$job = fnp_read_json($dir . '/job.json');
$emit = static fn(array $e) => fnp_job_emit($dir, $e);
$answersLocal = $dir . '/answers.json';
$finish = static function (array $result) use ($dir, $emit, $answersLocal, $job): never {
    if (is_file($answersLocal)) @unlink($answersLocal);
    $emit(['event' => 'result'] + $result);
    if (($job['type'] ?? '') === 'create') {
        $h = fnp_read_json(fnp_data('history.json'));
        $h[] = ['at' => time(), 'server' => $job['server'] ?? '', 'domain' => $job['domain'] ?? '', 'version' => $job['package'] ?? '', 'ok' => (bool)($result['ok'] ?? false),
            'install_code' => (string)($result['install_code'] ?? ($job['summary']['install_id'] ?? '')), 'admin_login' => (string)($result['admin_login'] ?? ''), 'warnings' => $result['warnings'] ?? []];
        fnp_write_json(fnp_data('history.json'), array_slice($h, -200));
    }
    touch($dir . '/done');
    exit(0);
};

$server = fnp_server((string)($job['server'] ?? ''));
if (!$server) $finish(['ok' => false, 'error' => 'The server is no longer saved in the panel.']);
$target = $server['user'] . '@' . $server['host'];
$type = (string)($job['type'] ?? '');
if (!in_array($type, ['preflight', 'create', 'check', 'repair'], true)) $finish(['ok' => false, 'error' => 'Unknown job.']);

// 1) private temporary folder on the server
$emit(['event' => 'step', 'key' => 'connect', 'status' => 'running', 'text' => 'Connecting to ' . $server['name']]);
[$rc, $out, $err] = fnp_run(array_merge(fnp_ssh_base($server, 'ssh'), [$target, 'umask 077 && mktemp -d /tmp/fnctrl-panel-XXXXXXXX']), null, 60);
$workdir = trim($out);
if ($rc !== 0 || !preg_match(FNP_WORKDIR_RE, $workdir)) $finish(['ok' => false, 'error' => fnp_ssh_error($err)]);
$emit(['event' => 'step', 'key' => 'connect', 'status' => 'ok', 'text' => 'Connected to ' . $server['name']]);

// 2) upload
$files = [fnp_root() . '/server/fnctrl-server.php', fnp_root() . '/server/site-probe.php'];
$pkgVersion = (string)($job['package'] ?? '');
$packages = fnp_packages();
if ($pkgVersion !== '' && isset($packages[$pkgVersion])) {
    $pkgLocal = fnp_data('packages') . '/' . $packages[$pkgVersion]['file'];
    $files[] = $pkgLocal;
}
$cleanup = static function () use ($server, $target, $workdir): void {
    fnp_run(array_merge(fnp_ssh_base($server, 'ssh'), [$target, 'sudo -n rm -rf -- ' . fnp_rq($workdir) . ' 2>/dev/null || rm -rf -- ' . fnp_rq($workdir)]), null, 60);
};
if ($type === 'create') {
    if (!is_file($answersLocal)) { $cleanup(); $finish(['ok' => false, 'error' => 'The installation answers are missing. Start again from the review step.']); }
    $files[] = $answersLocal;
}
if (count($files) > 2) $emit(['event' => 'step', 'key' => 'upload', 'status' => 'running', 'text' => $pkgVersion !== '' ? 'Uploading fnCtrl ' . $pkgVersion . ' package' : 'Uploading']);
[$rc, , $err] = fnp_run(array_merge(fnp_ssh_base($server, 'scp'), $files, [$target . ':' . $workdir . '/']), null, 900);
if (is_file($answersLocal)) @unlink($answersLocal); // uploaded (or failed): it never stays on this computer
if ($rc !== 0) { $cleanup(); $finish(['ok' => false, 'error' => 'Upload failed: ' . fnp_ssh_error($err)]); }
if (isset($pkgLocal)) {
    // the server script expects the fixed name package.zip
    fnp_run(array_merge(fnp_ssh_base($server, 'ssh'), [$target, 'mv -- ' . fnp_rq($workdir . '/' . basename($pkgLocal)) . ' ' . fnp_rq($workdir . '/package.zip')]), null, 60);
}
if (count($files) > 2) $emit(['event' => 'step', 'key' => 'upload', 'status' => 'ok', 'text' => 'Uploaded']);

// 3) run the server script as root
$args = [$type, '--workdir=' . $workdir, '--php=' . (string)($job['php'] ?? '8.3')];
if ($type !== 'preflight') $args[] = '--domain=' . (string)$job['domain'];
if ($type === 'create') {
    $args[] = '--site-user=' . (string)$job['site_user'];
    if (($job['vhost_template'] ?? '') !== '') $args[] = '--vhost-template=' . (string)$job['vhost_template'];
    if (!empty($job['backup_cron'])) $args[] = '--backup-cron=1';
}
if ($type === 'repair') $args[] = '--actions=' . implode(',', array_intersect(FNP_REPAIR_ACTIONS, (array)($job['actions'] ?? [])));
$remote = 'sudo -n php ' . fnp_rq($workdir . '/fnctrl-server.php') . ' ' . implode(' ', array_map('fnp_rq', $args));
$result = null;
[$rc, , $err] = fnp_run(array_merge(fnp_ssh_base($server, 'ssh'), [$target, $remote]), static function (string $line) use ($emit, &$result): void {
    $e = json_decode($line, true);
    if (!is_array($e)) return;
    if (($e['event'] ?? '') === 'result') { $result = $e; return; }
    $emit($e);
}, 3600);
$cleanup();
if (!is_array($result)) $finish(['ok' => false, 'error' => fnp_ssh_error($err)]);
unset($result['event']);
$finish($result);
