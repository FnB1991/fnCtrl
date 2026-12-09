<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
/*
 * encrypted, pruned database backups.
 *
 * A backup holds every table: password hashes, the QR signing secret, the licence and the audit history. When the
 * setting backup_public_key holds an X25519 public key, each new backup is encrypted to it, so a copy taken from the
 * server is useless without the private key, which is kept OFF the server (bin/fncontrol-backup-key.php creates the
 * pair; bin/fncontrol-backup-decrypt.php restores a .sql.gz on the machine that holds the private key).
 *
 * File format (".sql.gz.fncb"): "FNCB1" | sealed box of the 32-byte stream key (80 bytes) | secretstream header (24 bytes)
 * | chunks, each a 4-byte big-endian length followed by that many bytes of XChaCha20-Poly1305 secretstream output; the last
 * chunk carries the FINAL tag, so a truncated file is detected.
 *
 * Retention: backups older than backup_retention_days (default 30) are removed when a new one is made, but the newest
 * three are always kept. 2.10.1: shipment files archives are kept 14 days (the newest one always); no retention runs
 * during maintenance.
 */
const FN_BACKUP_MAGIC = 'FNCB1';
const FN_BACKUP_CHUNK = 65536;
const FN_BACKUP_KEEP_NEWEST = 3;
// "cmr-scheduled-" backups come from bin/fncontrol-backup.php (cron)
const FN_BACKUP_NAME_RE = '/^cmr-(before-migrations|scheduled)-[0-9A-Za-z-]+\.sql\.gz(\.fncb)?$/';
/** 2.10.1: a completed shipment files archive of a backup set */
const FN_BACKUP_FILES_ARCHIVE_RE = '/^cmr-(before-migrations|scheduled)-[0-9A-Za-z-]+\.files\.tar\.gz(\.fncb)?$/';
/** 2.10.1: shipment files archives are kept 14 days (the newest one always); database dumps keep their own retention */
const FN_BACKUP_FILES_RETENTION_DAYS = 14;
/** 2.10.0: every file of a backup set (dump, manifest, files archive) — what the download accepts */
const FN_BACKUP_SET_FILE_RE = '/^cmr-(before-migrations|scheduled)-[0-9A-Za-z-]+\.(sql\.gz|files\.tar\.gz)(\.fncb)?$|^cmr-(before-migrations|scheduled)-[0-9A-Za-z-]+\.manifest\.json$/';

function backup_crypto_available(): bool
{
    return function_exists('sodium_crypto_box_seal') && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push');
}

/** The configured public key (32 raw bytes), or null when backups are not encrypted. */
function backup_public_key(?string $configured = null): ?string
{
    $b64 = trim($configured ?? (function_exists('setting') ? setting('backup_public_key', '') : ''));
    if ($b64 === '') {
        return null;
    }
    $raw = base64_decode($b64, true);
    return ($raw !== false && strlen($raw) === 32) ? $raw : null;
}

function backup_public_key_valid(string $b64): bool
{
    return trim($b64) === '' || backup_public_key($b64) !== null;
}

/** Encrypts $src into $dst for the holder of the secret key that matches $publicKey. */
function backup_encrypt_file(string $src, string $dst, string $publicKey): void
{
    if (!backup_crypto_available()) {
        throw new FnInternalError('sodium is not available for backup encryption');
    }
    $in = fopen($src, 'rb');
    $out = fopen($dst, 'xb');
    if (!$in || !$out) {
        throw new FnInternalError('backup encryption: cannot open files');
    }
    try {
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $init = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $state = to_str($init[0]);
        $header = to_str($init[1]);
        fwrite($out, FN_BACKUP_MAGIC . sodium_crypto_box_seal($key, $publicKey) . $header);
        sodium_memzero($key);
        $chunk = fread($in, FN_BACKUP_CHUNK);
        while (true) {
            $next = feof($in) ? '' : (string)fread($in, FN_BACKUP_CHUNK);
            $last = $next === '' && feof($in);
            $c = sodium_crypto_secretstream_xchacha20poly1305_push($state, (string)$chunk, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            fwrite($out, pack('N', strlen($c)) . $c);
            if ($last) {
                break;
            }
            $chunk = $next;
        }
    } finally {
        fclose($in);
        fclose($out);
    }
}

/** Decrypts a .fncb file with the 64-byte X25519 key pair (secret key + public key). */
function backup_decrypt_file(string $src, string $dst, string $keyPair): void
{
    if (!backup_crypto_available()) {
        throw new FnInternalError('sodium is not available for backup decryption');
    }
    $in = fopen($src, 'rb');
    if (!$in) {
        throw new FnInternalError('backup decryption: cannot open ' . $src);
    }
    $out = null;
    try {
        if (fread($in, 5) !== FN_BACKUP_MAGIC) {
            throw new FnInternalError('not an fnCtrl encrypted backup');
        }
        $key = sodium_crypto_box_seal_open((string)fread($in, 32 + SODIUM_CRYPTO_BOX_SEALBYTES), $keyPair);
        if ($key === false) {
            throw new FnInternalError('this key does not open the backup');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull((string)fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
        $out = fopen($dst, 'xb');
        if (!$out) {
            throw new FnInternalError('backup decryption: cannot create ' . $dst);
        }
        $final = false;
        while (!$final) {
            $len = fread($in, 4);
            if ($len === false || strlen($len) !== 4) {
                throw new FnInternalError('backup is truncated');
            }
            $header = unpack('N', $len);
            if ($header === false) {
                throw new FnInternalError('backup is damaged');
            }
            $n = to_int($header[1]);
            if ($n < 17 || $n > FN_BACKUP_CHUNK + 17) {
                throw new FnInternalError('backup is damaged');
            }
            $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, (string)fread($in, $n));
            if ($res === false) {
                throw new FnInternalError('backup is damaged or was changed');
            }
            [$plain, $tag] = $res;
            fwrite($out, to_str($plain));
            $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }
        if (fread($in, 1) !== '') {
            throw new FnInternalError('backup has data after its end');
        }
    } catch (Throwable $e) {
        if ($out) {
            fclose($out);
            $out = null;
            @unlink($dst);
        }
        throw $e;
    } finally {
        fclose($in);
        if ($out) {
            fclose($out);
        }
    }
}

/**
 * Removes backups older than $days, always keeping the newest FN_BACKUP_KEEP_NEWEST. Returns how many were removed.
 * 2.10.0: a removed dump takes the other files of its set (manifest, files archive) with it, and unfinished
 * ".partial" files older than a day (a crash during a backup) are removed too; they never count as a backup.
 */
function backup_prune(string $dir, int $days, ?int $now = null): int
{
    // 2.10.1: nothing is removed during maintenance (an update is running and may need any older set)
    if (function_exists('maintenance_active') && maintenance_active()) {
        return 0;
    }
    $now ??= time();
    $dir = rtrim($dir, '/');
    $files = [];
    foreach (glob($dir . '/cmr-*') ?: [] as $f) {
        if (is_file($f) && preg_match(FN_BACKUP_NAME_RE, basename($f))) {
            $files[$f] = (int)filemtime($f);
        } elseif (is_file($f) && str_ends_with($f, '.partial') && (int)filemtime($f) < $now - 86400) {
            @unlink($f);
        }
    }
    arsort($files);
    $removed = 0;
    $i = 0;
    foreach ($files as $f => $mtime) {
        if ($i++ < FN_BACKUP_KEEP_NEWEST) {
            continue;
        }
        if ($mtime < $now - max(1, $days) * 86400 && @unlink($f)) {
            $removed++;
            $base = (string)preg_replace('/\.sql\.gz(\.fncb)?$/', '', basename($f));
            foreach (['.manifest.json', '.files.tar.gz', '.files.tar.gz.fncb'] as $suffix) {
                if (is_file($dir . '/' . $base . $suffix)) {
                    @unlink($dir . '/' . $base . $suffix);
                }
            }
        }
    }
    backup_prune_files_archives($dir, $now);
    return $removed;
}

/**
 * 2.10.1: shipment files archives are kept FN_BACKUP_FILES_RETENTION_DAYS (14) days; the database dumps and manifests
 * keep the normal retention. The newest files archive is always kept, however old, so the only copy of the files is
 * never removed. Only completed archives exist under these names (a failed archive is removed as .partial).
 * Returns how many archives were removed.
 */
function backup_prune_files_archives(string $dir, ?int $now = null): int
{
    if (function_exists('maintenance_active') && maintenance_active()) {
        return 0;
    }
    $now ??= time();
    $dir = rtrim($dir, '/');
    $archives = [];
    foreach (glob($dir . '/cmr-*.files.tar.gz*') ?: [] as $f) {
        if (is_file($f) && !is_link($f) && preg_match(FN_BACKUP_FILES_ARCHIVE_RE, basename($f))) {
            $archives[$f] = (int)filemtime($f);
        }
    }
    arsort($archives);
    $removed = 0;
    $first = true;
    foreach ($archives as $f => $mtime) {
        if ($first) {
            $first = false;
            continue;
        }
        if ($mtime <= $now - FN_BACKUP_FILES_RETENTION_DAYS * 86400 && @unlink($f)) {
            $removed++;
        }
    }
    return $removed;
}

function backup_retention_days(): int
{
    $d = function_exists('setting') ? (int)setting('backup_retention_days', '30') : 30;
    return max(1, min(3650, $d ?: 30));
}
