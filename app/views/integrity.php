<?php

declare(strict_types=1);
require_perm('admin.integrity');
update_dirs();
$root = update_root();
$version = trim((string)file_get_contents($root.'/VERSION'));
$baseline = update_storage('CHECKSUMS.sha256');
if (!is_file($baseline) && is_file($root.'/CHECKSUMS.sha256')) {
    $baseline = $root.'/CHECKSUMS.sha256';
}
$ignored = [];
$expected = [];
if (is_file($baseline)) {
    foreach (file($baseline, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (!preg_match('/^([a-f0-9]{64})  (.+)$/', $line, $m) || !preg_match('#^(app|public|lang|bin)/#', $m[2])) {
            continue;
        }
        if (integrity_ignored($m[2])) {
            continue;
        } // also cleans legacy baselines written before this fix
        $expected[$m[2]] = $m[1];
    }
}
$actual = [];
foreach (['app','public','lang','bin'] as $dir) {
    $base = $root.'/'.$dir;
    if (!is_dir($base)) {
        continue;
    }$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $f */
    foreach ($it as $f) {
        if ($f->isFile() && !$f->isLink()) {
            $rel = $dir.'/'.str_replace('\\', '/', $it->getSubPathName());
            if (integrity_ignored($rel)) {
                $ignored[] = $rel;
                continue;
            }$fileHash = hash_file('sha256', $f->getPathname());
            $actual[$rel] = $fileHash === false ? '' : $fileHash;/* unreadable = never matches the baseline, so it shows as modified */
        }
    }
}
$ignored = array_values(array_unique($ignored));
sort($ignored, SORT_STRING);
$rows = [];
foreach ($expected as $path => $hash) {
    $rows[$path] = !isset($actual[$path]) ? 'missing' : (hash_equals($hash, $actual[$path]) ? 'OK' : 'modified');
}foreach ($actual as $path => $hash) {
    if (!isset($rows[$path])) {
        $rows[$path] = 'extra';
    }
}$counts = ['OK' => 0,'modified' => 0,'missing' => 0,'extra' => 0];
foreach ($rows as $v) {
    $counts[$v]++;
}
$labels = ['OK' => 'integrity_ok','modified' => 'integrity_modified','missing' => 'integrity_missing','extra' => 'integrity_extra'];
$ipInfo = client_ip_info();
$phpUser = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'unknown') : get_current_user();
$op = ini_get('opcache.enable');
$validate = ini_get('opcache.validate_timestamps');
$paths = ['storage','storage/updates','storage/updates/incoming','storage/updates/backup','storage/updates/staging','storage/backups','app','public','lang'];
page_header(t('admin_integrity'));
admin_fnctrl_tabs('integrity');
$hasProblems = ($counts['modified'] + $counts['missing'] + $counts['extra']) > 0;
$summary = is_file($baseline) ? (!$hasProblems ? t('integrity_all_match', ['count' => (string)$counts['OK'],'version' => $version]) : ((int)$counts['OK'].' '.t('integrity_summary').' '.$version)) : '<span class="alert warn">'.h(t('integrity_no_baseline')).'</span>';
echo '<section class="card"><h2>'.h(t('integrity_version')).' '.h($version).'</h2><p>'.($hasProblems || !is_file($baseline) ? $summary : h($summary)).'</p><div class="kpi-grid">';
foreach ($counts as $k => $v) {
    echo '<div class="kpi"><small>'.h(t($labels[$k])).'</small><strong>'.(int)$v.'</strong></div>';
}echo '</div></section>';
echo '<section class="card"><h2>'.h(t('integrity_runtime')).'</h2><p>'.h(t('integrity_php')).': '.h(PHP_VERSION).' (≥ 8.3)</p><p>'.h(t('integrity_opcache')).': '.($op ? 'enabled' : 'disabled').'</p><p>'.h(t('integrity_validate_timestamps')).': '.h((string)$validate).'</p><p>'.h(t('integrity_php_user')).': '.h((string)$phpUser).'</p><p>'.h(t('integrity_remote_addr')).': '.h($ipInfo['remote_addr']).'</p><p>'.h(t('integrity_proxy_trusted')).': '.h($ipInfo['trusted_proxy'] ? t('yes') : t('no')).'</p><p>'.h(t('integrity_detected_ip')).': '.h($ipInfo['client_ip']).'</p><h3>'.h(t('integrity_permissions')).'</h3><ul>';
foreach ($paths as $d) {
    $path = $root.'/'.$d;
    $state = !file_exists($path) ? t('integrity_not_exists') : (is_writable($path) ? t('integrity_writable') : t('integrity_no_permission'));
    echo '<li>'.h($d).': '.h($state).'</li>';
}
echo '</ul></section><section class="card"><h2>'.h(t('integrity_files')).'</h2><table><thead><tr><th>'.h(t('file')).'</th><th>'.h(t('status')).'</th></tr></thead><tbody>';
foreach ($rows as $path => $status) {
    echo '<tr><td>'.h($path).'</td><td>'.h(t($labels[$status])).'</td></tr>';
}
echo '</tbody></table><details class="integrity-ignored"><summary>'.h(t('integrity_ignored_summary', ['count' => (string)count($ignored)])).'</summary>';
if ($ignored) {
    echo '<ul>';
    foreach ($ignored as $path) {
        echo '<li>'.h($path).'</li>';
    }echo '</ul>';
}echo '</details></section>';
page_footer();
