<?php

declare(strict_types=1);
/*
 * 2.10.1: the backup lines of General settings → System health, computed from the backup folder alone (no database),
 * so they can be tested on a folder of fixtures. Each line: label, state ok|warn|error, value and hint (translated).
 * - latest backup of any kind (8 days, as before);
 * - the daily scheduled backup job: warn when its last successful run is older than 26 hours (only once it has run);
 * - the newest set has a manifest;
 * - the newest files archive is complete: no recorded failure, the archive file is there with the recorded size,
 *   and no referenced file was missing (only when "Include shipment files in scheduled backups" is on);
 * - the 2FA key is in the newest files archive (only when users have two-step verification).
 */
require_once __DIR__ . '/backup_crypto.php';

const FN_BACKUP_SCHEDULED_MAX_AGE = 26 * 3600;

/**
 * @param callable(int): string $ago formats a time stamp ("3 hours ago")
 * @return list<array{label: string, state: string, value: string, hint: string}>
 */
function backup_health_checks(string $dir, int $now, int $scheduledAt, bool $filesEnabled, bool $keySet, int $totpUsers, callable $ago): array
{
    $dir = rtrim($dir, '/');
    $checks = [];
    $add = static function (string $label, string $state, string $value, string $hint = '') use (&$checks): void {
        $checks[] = ['label' => $label, 'state' => $state, 'value' => $value, 'hint' => $hint];
    };
    // every dump, newest first (same order as backup_prune())
    $dumps = [];
    foreach (glob($dir . '/cmr-*') ?: [] as $f) {
        if (is_file($f) && preg_match(FN_BACKUP_NAME_RE, basename($f))) {
            $dumps[basename($f)] = (int)filemtime($f);
        }
    }
    arsort($dumps);
    $newestName = (string)array_key_first($dumps);
    $newest = $newestName !== '' ? $dumps[$newestName] : 0;
    $add(t('health_backup_latest'), $newest > $now - 8 * 86400 ? 'ok' : 'warn', $newest ? $ago($newest) . ' · ' . t('health_backup_count', ['n' => (string)count($dumps)]) : t('health_never'), $newest > $now - 8 * 86400 ? '' : t('health_backup_hint'));
    if ($scheduledAt > 0) {
        $fresh = $scheduledAt > $now - FN_BACKUP_SCHEDULED_MAX_AGE;
        $add(t('health_backup_scheduled'), $fresh ? 'ok' : 'warn', $ago($scheduledAt), $fresh ? '' : t('health_backup_scheduled_hint'));
    }
    $add(t('health_backup_encryption'), $keySet && backup_crypto_available() ? 'ok' : 'warn', $keySet ? t('status_available') : t('health_backup_key_missing'), $keySet ? '' : t('health_backup_key_hint'));
    if ($newestName !== '' && $keySet && !str_ends_with($newestName, '.fncb')) {
        $add(t('health_backup_latest_plain'), 'warn', t('health_backup_latest_plain_value'), t('health_backup_latest_plain_hint'));
    }
    if ($newestName !== '') {
        $manifestOk = backup_health_manifest($dir, $newestName) !== null;
        $add(t('health_backup_complete'), $manifestOk ? 'ok' : 'warn', $manifestOk ? t('yes') : t('no'), $manifestOk ? '' : t('health_backup_complete_hint'));
    }
    // the newest set whose manifest says a files archive was attempted
    $filesSet = null;
    foreach ($dumps as $name => $mtime) {
        $m = backup_health_manifest($dir, (string)$name);
        if ($m !== null && is_array($m['files'] ?? null)) {
            $filesSet = ['name' => (string)$name, 'mtime' => $mtime, 'files' => $m['files']];
            break;
        }
    }
    if ($filesEnabled) {
        if ($filesSet === null) {
            $add(t('health_backup_files'), 'warn', t('health_never'), t('health_backup_files_none_hint'));
        } else {
            $files = $filesSet['files'];
            $error = is_string($files['error'] ?? null) ? $files['error'] : '';
            $archive = is_string($files['file'] ?? null) ? $files['file'] : '';
            $missing = is_array($files['missing'] ?? null) ? count($files['missing']) : 0;
            if ($error !== '') {
                $add(t('health_backup_files'), 'error', t('health_backup_files_failed', ['ago' => $ago($filesSet['mtime'])]), t('health_backup_files_failed_hint', ['reason' => mb_substr($error, 0, 200)]));
            } elseif ($archive === '' || basename($archive) !== $archive || !is_file($dir . '/' . $archive) || (int)filesize($dir . '/' . $archive) !== to_int($files['bytes'] ?? -1)) {
                $add(t('health_backup_files'), 'error', t('health_backup_files_damaged'), t('health_backup_files_damaged_hint'));
            } elseif ($missing > 0) {
                $add(t('health_backup_files'), 'warn', t('health_backup_files_missing', ['n' => (string)$missing]), t('health_backup_files_missing_hint'));
            } else {
                $add(t('health_backup_files'), 'ok', $ago($filesSet['mtime']), '');
            }
        }
    }
    if ($totpUsers > 0) {
        $included = $filesSet !== null && ($filesSet['files']['totp_key'] ?? '') === 'included';
        $hint = !$keySet ? t('health_totp_key_backup_hint') : (!$filesEnabled ? t('health_totp_key_backup_files_off_hint') : t('health_totp_key_backup_latest_hint'));
        $add(t('health_totp_key_backup'), $included && $filesEnabled && $keySet ? 'ok' : 'warn', $included && $filesEnabled && $keySet ? t('yes') : t('no'), $included && $filesEnabled && $keySet ? '' : $hint);
    }
    return $checks;
}

/** @return ?array<mixed> the manifest of a dump, null when there is none or it cannot be read */
function backup_health_manifest(string $dir, string $dumpName): ?array
{
    $mf = $dir . '/' . backup_set_base_name($dumpName) . '.manifest.json';
    if (!is_file($mf)) {
        return null;
    }
    $m = json_decode((string)file_get_contents($mf), true);
    return is_array($m) ? $m : null;
}

/** the companion files of a dump name: the base without ".sql.gz[.fncb]" (same as backup_set_base() in backup.php) */
function backup_set_base_name(string $dumpName): string
{
    return (string)preg_replace('/\.sql\.gz(\.fncb)?$/', '', $dumpName);
}
