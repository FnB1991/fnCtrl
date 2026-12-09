<?php
declare(strict_types=1);
// one page that says whether the background jobs run and the installation is in shape.
// Each line is green (fine), amber (needs a look) or red (broken) and says what to do. Nothing is changed here.
require_perm('admin.integrity');
require_once dirname(__DIR__).'/core/backup_crypto.php';
$root = dirname(__DIR__, 2);
$now = time();
$checks = [];
$ago = static function (int $ts) use ($now): string {
    if ($ts <= 0) {
        return t('health_never');
    }$m = intdiv(max(0, $now - $ts), 60);
    return $m < 1 ? t('health_just_now') : ($m < 60 ? t('health_minutes_ago', ['n' => (string)$m]) : ($m < 2880 ? t('health_hours_ago', ['n' => (string)intdiv($m, 60)]) : t('health_days_ago', ['n' => (string)intdiv($m, 1440)])));
};
$add = static function (string $label, string $state, string $value, string $hint = '') use (&$checks): void {
    $checks[] = compact('label', 'state', 'value', 'hint');
};
// PHP and database
$add(t('health_php'), version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'error', PHP_VERSION, version_compare(PHP_VERSION, '8.2.0', '>=') ? '' : t('health_php_hint'));
try {
    $applied = pdo_query(db(), 'SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $pendingMig = array_values(array_filter(array_map('basename', migration_files()), static fn ($f) => !in_array($f, $applied, true)));
    $add(t('health_database'), $pendingMig ? 'warn' : 'ok', $pendingMig ? t('health_migrations_pending', ['n' => (string)count($pendingMig)]) : t('health_migrations_none'), $pendingMig ? t('health_migrations_hint') : '');
} catch (Throwable $e) {
    $add(t('health_database'), 'error', t('status_unavailable'));
}
// background jobs (cron)
$cron = (int)setting('license_online_cron_at', '0');
$add(t('health_cron_license'), $cron > $now - 900 ? 'ok' : 'warn', $ago($cron), $cron > $now - 900 ? '' : t('health_cron_license_hint'));
$hk = (int)setting('privacy_housekeeping_at', '0');
$add(t('health_housekeeping'), $hk > $now - 2 * 86400 ? 'ok' : 'warn', $ago($hk), $hk > $now - 2 * 86400 ? '' : t('health_housekeeping_hint'));
// backups
$dir = $root.'/storage/backups';
$newest = 0;
$count = 0;
$encryptedNewest = false;
foreach (glob($dir.'/cmr-*') ?: [] as $f) {
    if (!is_file($f) || !preg_match(FN_BACKUP_NAME_RE, basename($f))) {
        continue;
    }$count++;
    $m = (int)filemtime($f);
    if ($m > $newest) {
        $newest = $m;
        $encryptedNewest = str_ends_with($f, '.fncb');
    }
}
$add(t('health_backup_latest'), $newest > $now - 8 * 86400 ? 'ok' : 'warn', $newest ? $ago($newest).' · '.t('health_backup_count', ['n' => (string)$count]) : t('health_never'), $newest > $now - 8 * 86400 ? '' : t('health_backup_hint'));
$keySet = backup_public_key() !== null;
$add(t('health_backup_encryption'), $keySet && backup_crypto_available() ? 'ok' : 'warn', $keySet ? t('status_available') : t('health_backup_key_missing'), $keySet ? '' : t('health_backup_key_hint'));
if ($newest && $keySet && !$encryptedNewest) {
    $add(t('health_backup_latest_plain'), 'warn', t('health_backup_latest_plain_value'), t('health_backup_latest_plain_hint'));
}
// 2.10.0: data integrity and recovery checks
$newestDump = '';
$dirBytes = 0;
foreach (glob($dir.'/cmr-*') ?: [] as $f) {
    if (is_file($f)) {
        $dirBytes += (int)filesize($f);
        if (preg_match(FN_BACKUP_NAME_RE, basename($f)) && (int)filemtime($f) === $newest) {
            $newestDump = basename($f);
        }
    }
}
if ($newestDump !== '') {
    $mf = $dir.'/'.preg_replace('/\.sql\.gz(\.fncb)?$/', '', $newestDump).'.manifest.json';
    $manifestOk = is_file($mf) && is_array(json_decode((string)file_get_contents($mf), true));
    $add(t('health_backup_complete'), $manifestOk ? 'ok' : 'warn', $manifestOk ? t('yes') : t('no'), $manifestOk ? '' : t('health_backup_complete_hint'));
}
$add(t('health_backup_size'), 'ok', number_format($dirBytes / 1048576, 1).' MB', '');
$triggerCount = (int)pdo_query(db(), "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('history_no_update','history_no_delete')")->fetchColumn();
$add(t('health_history_triggers'), $triggerCount === 2 ? 'ok' : 'error', $triggerCount === 2 ? t('yes') : t('no'), $triggerCount === 2 ? '' : t('health_history_triggers_hint'));
if (shipment_files_ready()) {
    $missingFiles = count(shipment_files_missing());
    $add(t('health_shipment_files_missing'), $missingFiles === 0 ? 'ok' : 'warn', (string)$missingFiles, $missingFiles === 0 ? '' : t('health_shipment_files_missing_hint'));
}
$totpUsers = db_column_exists('users', 'totp_enabled_at') ? (int)pdo_query(db(), 'SELECT COUNT(*) FROM users WHERE totp_enabled_at IS NOT NULL AND deleted_at IS NULL')->fetchColumn() : 0;
if ($totpUsers > 0 && !$keySet) {
    $add(t('health_totp_key_backup'), 'warn', t('no'), t('health_totp_key_backup_hint'));
}
// storage
$free = @disk_free_space($root.'/storage');
$add(t('health_disk'), $free === false ? 'warn' : ($free < 512 * 1048576 ? 'error' : ($free < 2 * 1073741824 ? 'warn' : 'ok')), $free === false ? '—' : number_format((float)$free / 1073741824, 1).' GB', '');
$writable = is_dir($root.'/storage') && is_writable($root.'/storage');
$add(t('health_storage_writable'), $writable ? 'ok' : 'error', $writable ? t('yes') : t('no'), $writable ? '' : t('health_storage_hint'));
$add(t('health_sodium'), backup_crypto_available() ? 'ok' : 'error', backup_crypto_available() ? t('status_available') : t('status_unavailable'));
// unexpected errors (counted by error_report.php, also sent to fnAdmin with the licence check)
$err = error_report_summary();
$errRecent = $err['last_at'] > $now - 86400;
$add(t('health_errors'), $errRecent ? 'warn' : 'ok', $err['total'] > 0 ? t('health_errors_value', ['n' => (string)$err['total'],'ago' => $ago($err['last_at'])]) : t('health_errors_none'), $errRecent ? t('health_errors_hint') : '');
page_header(t('admin_system_health'));
admin_fnctrl_tabs('system-health');
$worst = in_array('error', array_column($checks, 'state'), true) ? 'error' : (in_array('warn', array_column($checks, 'state'), true) ? 'warn' : 'success');
?>
<section class="card"><p class="database-status-line"><span class="db-status-dot <?=h($worst)?>"></span><strong><?=h(t('health_summary_'.$worst))?></strong></p>
<div class="tablewrap"><table class="grid health-table"><thead><tr><th scope="col"><?=h(t('health_check'))?></th><th scope="col"><?=h(t('status'))?></th><th scope="col"><?=h(t('health_what_to_do'))?></th></tr></thead><tbody>
<?php foreach ($checks as $c):$dot = $c['state'] === 'ok' ? 'success' : $c['state'];?><tr><th scope="row"><?=h($c['label'])?></th><td><span class="db-status-dot <?=h($dot)?>"></span><?=h($c['value'])?></td><td class="muted"><?=$c['hint'] !== '' ? h($c['hint']) : ''?></td></tr><?php endforeach;?>
</tbody></table></div><p class="field-help"><?=h(t('health_endpoint_note'))?></p></section>
<?php page_footer();
