<?php
declare(strict_types=1);
// one page that says whether the background jobs run and the installation is in shape.
// Each line is green (fine), amber (needs a look) or red (broken) and says what to do. Nothing is changed here.
require_perm('admin.integrity');
require_once dirname(__DIR__).'/core/backup_crypto.php';
require_once dirname(__DIR__).'/core/backup_health.php';
require_once dirname(__DIR__).'/core/backup.php';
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
// backups (2.10.1: computed in app/core/backup_health.php: scheduled job age, files archive, 2FA key)
$dir = $root.'/storage/backups';
$keySet = backup_public_key() !== null;
$totpUsers = db_column_exists('users', 'totp_enabled_at') ? (int)pdo_query(db(), 'SELECT COUNT(*) FROM users WHERE totp_enabled_at IS NOT NULL AND deleted_at IS NULL')->fetchColumn() : 0;
foreach (backup_health_checks($dir, $now, (int)setting('backup_scheduled_at', '0'), backup_files_enabled(), $keySet, $totpUsers, $ago) as $bc) {
    $add($bc['label'], $bc['state'], $bc['value'], $bc['hint']);
}
$dirBytes = 0;
foreach (glob($dir.'/cmr-*') ?: [] as $f) {
    if (is_file($f)) {
        $dirBytes += (int)filesize($f);
    }
}
$add(t('health_backup_size'), 'ok', number_format($dirBytes / 1048576, 1).' MB', '');
$triggerCount = (int)pdo_query(db(), "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('history_no_update','history_no_delete')")->fetchColumn();
$add(t('health_history_triggers'), $triggerCount === 2 ? 'ok' : 'error', $triggerCount === 2 ? t('yes') : t('no'), $triggerCount === 2 ? '' : t('health_history_triggers_hint'));
if (shipment_files_ready()) {
    $missingFiles = count(shipment_files_missing());
    $add(t('health_shipment_files_missing'), $missingFiles === 0 ? 'ok' : 'warn', (string)$missingFiles, $missingFiles === 0 ? '' : t('health_shipment_files_missing_hint'));
}
// 2.11.0 (R11): e-mail sign-in without encryption (saved before 2.11.0) is refused when sending
if (mail_configured() && mail_insecure_auth()) {
    $add(t('health_mail_auth'), 'error', t('health_mail_auth_plain'), t('health_mail_auth_hint'));
}
// 2.11.2 (MON-02..04): licence state, webhook deliveries and the integrity baseline, which an administrator otherwise
// only sees on their own pages
$lic = license_state();
$licStatus = to_str($lic['status'] ?? 'unknown');
$licState = in_array($licStatus, ['licensed', 'trial'], true) ? 'ok' : (in_array($licStatus, ['expiring', 'grace'], true) ? 'warn' : 'error');
$licOnline = to_arr($lic['online'] ?? []);
if ($licState === 'ok' && !empty($licOnline['warn'])) {
    $licState = 'warn';
}
$licValue = t('license_status_'.(in_array($licStatus, ['trial', 'licensed', 'expiring', 'grace', 'readonly', 'blocked'], true) ? $licStatus : 'unknown'));
if (in_array($licStatus, ['licensed', 'expiring', 'grace'], true) && to_str($lic['until'] ?? '') !== '') {
    $licUntil = strtotime(to_str($lic['until']).' 00:00:00 UTC');
    $licValue .= ' · '.t('health_license_until', ['date' => $licUntil ? gmdate('d/m/Y', $licUntil) : to_str($lic['until'])]);
}
$add(t('health_license'), $licState, $licValue, $licState === 'ok' ? '' : t('health_license_hint'));
if (api_ready() && setting('webhook_url', '') !== '') {
    try {
        $whFailed = (int)pdo_query(db(), "SELECT COUNT(*) FROM webhook_deliveries WHERE status='failed' AND created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY")->fetchColumn();
        $whWaiting = (int)pdo_query(db(), "SELECT COUNT(*) FROM webhook_deliveries WHERE status='pending' AND attempts > 0")->fetchColumn();
        $add(t('health_webhooks'), $whFailed > 0 ? 'error' : ($whWaiting > 0 ? 'warn' : 'ok'), t('health_webhooks_value', ['failed' => (string)$whFailed, 'waiting' => (string)$whWaiting]), $whFailed + $whWaiting > 0 ? t('health_webhooks_hint') : '');
    } catch (Throwable $e) {
        $add(t('health_webhooks'), 'warn', t('status_unavailable'));
    }
}
$baselineOk = is_file(update_storage('CHECKSUMS.sha256')) || is_file($root.'/CHECKSUMS.sha256');
$add(t('health_integrity_baseline'), $baselineOk ? 'ok' : 'warn', $baselineOk ? t('yes') : t('no'), $baselineOk ? '' : t('health_integrity_baseline_hint'));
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
