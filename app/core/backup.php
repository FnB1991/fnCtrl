<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/locks.php';
require_once __DIR__ . '/backup_crypto.php';

/*
 * 2.10.0: the database backup (format 2).
 *
 * One backup set = the database dump (cmr-<kind>-<stamp>.sql.gz, or .sql.gz.fncb when a backup public key is set)
 * plus a manifest (cmr-<kind>-<stamp>.manifest.json: version, per-table row counts, trigger names, SHA-256 of every
 * file of the set; no personal data and no secrets).
 *
 * The dump is written so that it restores as it is, with the mysql client or bin/fncontrol-restore.php:
 * - one point-in-time view: its own connection, REPEATABLE READ, START TRANSACTION WITH CONSISTENT SNAPSHOT (every
 *   table is InnoDB), so shipments, history and files written during the backup are either all in or all out;
 * - a session header: SET NAMES utf8mb4 (2.9.3 dumps were double-encoded when the client default was not utf8mb4),
 *   time_zone, FOREIGN_KEY_CHECKS=0 (tables come in alphabetical order, children before parents),
 *   UNIQUE_CHECKS=0, SQL_MODE NO_AUTO_VALUE_ON_ZERO;
 * - generated columns (shipment_refs.crn_unique) are left out of the INSERTs; MariaDB recomputes them;
 * - the triggers (history append-only) after the data, without DEFINER, so another database user can restore them;
 * - exactly one statement per line, and a last line "-- fnCtrl-backup-end ..." that proves the file is complete;
 * - rows are streamed (unbuffered statement), so memory does not grow with the table size;
 * - the file is written as .partial and renamed only when complete; a failed backup leaves no file with a backup name.
 */

const FN_BACKUP_FORMAT = 2;
const FN_BACKUP_END_MARKER = '-- fnCtrl-backup-end';
const FN_BACKUP_LOCK = 'fncontrol_backup';

function backup_dir(): string
{
    return dirname(__DIR__, 2) . '/storage/backups';
}

/**
 * the header written at the top of every format-2 dump; the restore tool sets the same session values
 * @return list<string>
 */
function backup_session_statements(): array
{
    return [
        'SET NAMES utf8mb4;',
        "SET time_zone='+00:00';",
        'SET FOREIGN_KEY_CHECKS=0;',
        'SET UNIQUE_CHECKS=0;',
        "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';",
    ];
}

/** writes to a gzip stream and fails loudly (a full disk must not produce a silently short backup) */
function backup_gz_write(mixed $gz, string $text): void
{
    if ($text === '') {
        return;
    }
    $n = is_resource($gz) ? gzwrite($gz, $text) : false;
    if ($n === false || $n < strlen($text)) {
        throw new RuntimeException(t('err_backup_db'));
    }
}

function backup_ident(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/**
 * the columns of a table that hold data, in table order: generated (virtual/stored) columns are left out
 * @return list<string>
 */
function backup_table_columns(PDO $pdo, string $table): array
{
    $q = $pdo->prepare("SELECT COLUMN_NAME, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
    $q->execute([$table]);
    $cols = [];
    foreach (fetch_rows($q) as $r) {
        $extra = strtoupper(to_str($r['EXTRA'] ?? ''));
        $generated = str_contains($extra, 'GENERATED') || str_contains($extra, 'VIRTUAL') || str_contains($extra, 'PERSISTENT')
            || trim(to_str($r['GENERATION_EXPRESSION'] ?? '')) !== '';
        if (!$generated) {
            $cols[] = to_str($r['COLUMN_NAME']);
        }
    }
    $q->closeCursor();
    return $cols;
}

/**
 * a CREATE TRIGGER statement as one line, without DEFINER. Multi-statement bodies (BEGIN ... END) are refused, so the
 * one-statement-per-line format can never be broken silently by a future trigger.
 */
function backup_trigger_statement(string $create): string
{
    $sql = preg_replace('/\s+DEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|[^\s@]+)@(`[^`]*`|\'[^\']*\'|\S+)/i', '', $create) ?? $create;
    if (preg_match('/\bBEGIN\b/i', $sql) === 1) {
        throw new RuntimeException(t('err_backup_trigger_format'));
    }
    $sql = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $sql) ?? $sql);
    return rtrim($sql, "; \t") . ';';
}

/**
 * Writes the whole database to $gz inside one consistent snapshot of $pdo (a connection of its own).
 * $withFiles: also returns the files the database refers to (shipment_files, POD signatures), read in the same snapshot.
 * @return array{tables: array<string,int>, triggers: list<string>, last_migration: string, consistent: bool, warnings: list<string>, file_refs: array<string,string>}
 */
function backup_write_database(PDO $pdo, mixed $gz, string $kind, bool $withFiles = false): array
{
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $version = is_file(dirname(__DIR__, 2) . '/VERSION') ? trim((string)file_get_contents(dirname(__DIR__, 2) . '/VERSION')) : '';
        backup_gz_write($gz, '-- fnCtrl-backup format=' . FN_BACKUP_FORMAT . ' version=' . preg_replace('/[^0-9A-Za-z.+-]/', '', $version) . ' created=' . gmdate('Y-m-d\TH:i:s\Z') . ' kind=' . preg_replace('/[^a-z-]/', '', $kind) . "\n");
        backup_gz_write($gz, implode("\n", backup_session_statements()) . "\n");
        $warnings = [];
        $consistent = true;
        $tq = pdo_query($pdo, "SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME");
        $tables = [];
        foreach (fetch_rows($tq) as $r) {
            $name = to_str($r['TABLE_NAME']);
            if (to_str($r['TABLE_TYPE']) !== 'BASE TABLE') {
                $warnings[] = 'not backed up (not a base table): ' . $name;
                continue;
            }
            if (strcasecmp(to_str($r['ENGINE'] ?? ''), 'InnoDB') !== 0) {
                $consistent = false;
                $warnings[] = 'not InnoDB, not covered by the snapshot: ' . $name;
            }
            $tables[] = $name;
        }
        $tq->closeCursor();
        $counts = [];
        foreach ($tables as $table) {
            $create = pdo_query($pdo, 'SHOW CREATE TABLE ' . backup_ident($table))->fetchAll(PDO::FETCH_NUM)[0] ?? null;
            if (!is_array($create) || !isset($create[1])) {
                throw new RuntimeException(t('err_backup_db'));
            }
            fn_test_fault('backup_table');
            backup_gz_write($gz, '-- Table ' . $table . "\n" . trim(preg_replace('/\s*[\r\n]+\s*/', ' ', to_str($create[1])) ?? '') . ";\n");
            $cols = backup_table_columns($pdo, $table);
            $counts[$table] = 0;
            if ($cols === []) {
                continue;
            }
            $colList = implode(',', array_map('backup_ident', $cols));
            $prefix = 'INSERT INTO ' . backup_ident($table) . ' (' . $colList . ') VALUES (';
            // unbuffered for this statement only: rows are streamed, memory does not grow with the table
            $rows = $pdo->prepare('SELECT ' . $colList . ' FROM ' . backup_ident($table), [PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
            $rows->execute();
            while (($r = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                $vals = [];
                foreach ((array)$r as $v) {
                    $vals[] = $v === null ? 'NULL' : $pdo->quote(to_str($v));
                }
                backup_gz_write($gz, $prefix . implode(',', $vals) . ");\n");
                $counts[$table]++;
            }
            $rows->closeCursor();
        }
        $triggers = [];
        $trq = pdo_query($pdo, 'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY EVENT_OBJECT_TABLE, ACTION_ORDER, TRIGGER_NAME');
        $names = array_map('to_str', $trq->fetchAll(PDO::FETCH_COLUMN));
        $trq->closeCursor();
        if ($names !== []) {
            backup_gz_write($gz, "-- Triggers\n");
        }
        foreach ($names as $name) {
            $tr = pdo_query($pdo, 'SHOW CREATE TRIGGER ' . backup_ident($name))->fetchAll(PDO::FETCH_NUM)[0] ?? null;
            if (!is_array($tr) || !isset($tr[2])) {
                throw new RuntimeException(t('err_backup_db'));
            }
            backup_gz_write($gz, 'DROP TRIGGER IF EXISTS ' . backup_ident($name) . ";\n" . backup_trigger_statement(to_str($tr[2])) . "\n");
            $triggers[] = $name;
        }
        $last = '';
        if (isset($counts['schema_migrations'])) {
            $last = to_str(pdo_query($pdo, 'SELECT MAX(version) FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN)[0] ?? '');
        }
        $fileRefs = [];
        if ($withFiles) {
            if (isset($counts['shipment_files'])) {
                foreach (fetch_rows(pdo_query($pdo, 'SELECT file_path, sha256 FROM shipment_files ORDER BY id')) as $r) {
                    $fileRefs[to_str($r['file_path'])] = to_str($r['sha256']);
                }
            }
            if (isset($counts['shipment_pod'])) {
                foreach (pdo_query($pdo, "SELECT signature_path FROM shipment_pod WHERE signature_path<>'' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $p) {
                    $fileRefs[to_str($p)] = '';
                }
            }
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
        }
        throw $e;
    }
    backup_gz_write($gz, "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");
    backup_gz_write($gz, FN_BACKUP_END_MARKER . ' tables=' . count($counts) . ' rows=' . array_sum($counts) . ' triggers=' . count($triggers) . "\n");
    return ['tables' => $counts, 'triggers' => $triggers, 'last_migration' => $last, 'consistent' => $consistent, 'warnings' => $warnings, 'file_refs' => $fileRefs];
}

/** one ustar header block (512 bytes) for a regular file */
function backup_tar_header(string $name, int $size, int $mtime): string
{
    $prefix = '';
    if (strlen($name) > 100) {
        $cut = strrpos(substr($name, 0, 156), '/');
        if ($cut === false || strlen($name) - $cut - 1 > 100) {
            throw new RuntimeException(t('err_backup_file_name', ['file' => $name]));
        }
        $prefix = substr($name, 0, $cut);
        $name = substr($name, $cut + 1);
    }
    $h = str_pad($name, 100, "\0") . str_pad('0000640', 7, '0', STR_PAD_LEFT) . "\0" . str_pad('0', 7, '0', STR_PAD_LEFT) . "\0" . str_pad('0', 7, '0', STR_PAD_LEFT) . "\0"
        . str_pad(decoct($size), 11, '0', STR_PAD_LEFT) . "\0" . str_pad(decoct($mtime), 11, '0', STR_PAD_LEFT) . "\0" . '        ' . '0' . str_repeat("\0", 100)
        . "ustar\0" . '00' . str_repeat("\0", 32) . str_repeat("\0", 32) . str_repeat("\0", 8) . str_repeat("\0", 8) . str_pad($prefix, 155, "\0") . str_repeat("\0", 12);
    $sum = 0;
    for ($i = 0; $i < 512; $i++) {
        $sum += ord($h[$i]);
    }
    return substr_replace($h, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);
}

/** appends one file to a gzip-compressed tar stream (streamed in chunks); returns its SHA-256 */
function backup_tar_add(mixed $gz, string $name, string $path): string
{
    $size = (int)filesize($path);
    backup_gz_write($gz, backup_tar_header($name, $size, (int)filemtime($path)));
    $in = fopen($path, 'rb');
    if ($in === false) {
        throw new RuntimeException(t('err_backup_file_read', ['file' => $name]));
    }
    $ctx = hash_init('sha256');
    $done = 0;
    while (!feof($in)) {
        $chunk = (string)fread($in, 1048576);
        if ($chunk === '') {
            break;
        }
        hash_update($ctx, $chunk);
        backup_gz_write($gz, $chunk);
        $done += strlen($chunk);
    }
    fclose($in);
    if ($done !== $size) {
        throw new RuntimeException(t('err_backup_file_changed', ['file' => $name]));
    }
    if ($size % 512 !== 0) {
        backup_gz_write($gz, str_repeat("\0", 512 - $size % 512));
    }
    return hash_final($ctx);
}

/** the 2FA key file (storage/secrets/totp.key) */
function backup_totp_key_path(): string
{
    return function_exists('totp_secret_key_path') ? to_str(totp_secret_key_path()) : dirname(__DIR__, 2) . '/storage/secrets/totp.key';
}

/**
 * Writes the files archive of a backup set (.files.tar.gz): every file the database refers to (shipment files and
 * POD signatures, as read in the snapshot), the uploaded logos/backgrounds, and the 2FA key ONLY when $withKey (the
 * set is encrypted; a plain backup never holds the key next to the secrets it protects).
 * Missing files and files whose hash differs from shipment_files.sha256 are reported, not fatal.
 * @param array<string,string> $refs relative path under storage/shipment-files => expected SHA-256 ('' = unknown)
 * @return array{entries: array<string,string>, missing: list<string>, hash_mismatch: list<string>, totp_key: string, totp_key_fingerprint: string}
 */
function backup_write_files(string $path, array $refs, bool $withKey): array
{
    $gz = gzopen($path, 'wb1'); // photos and PDFs are already compressed
    if ($gz === false) {
        throw new RuntimeException(t('err_backup_db'));
    }
    $out = ['entries' => [], 'missing' => [], 'hash_mismatch' => [], 'totp_key' => 'absent', 'totp_key_fingerprint' => ''];
    try {
        $root = dirname(__DIR__, 2) . '/storage';
        foreach ($refs as $rel => $expected) {
            $rel = (string)$rel;
            $file = $root . '/shipment-files/' . $rel;
            if ($rel === '' || str_contains($rel, '..') || !is_file($file) || is_link($file)) {
                $out['missing'][] = $rel;
                continue;
            }
            fn_test_fault('backup_write_files');
            $sha = backup_tar_add($gz, 'shipment-files/' . $rel, $file);
            $out['entries']['shipment-files/' . $rel] = $sha;
            if ($expected !== '' && !hash_equals($expected, $sha)) {
                $out['hash_mismatch'][] = $rel;
            }
        }
        foreach (glob($root . '/uploads/*') ?: [] as $f) {
            if (is_file($f) && !is_link($f) && !str_starts_with(basename($f), '.')) {
                $out['entries']['uploads/' . basename($f)] = backup_tar_add($gz, 'uploads/' . basename($f), $f);
            }
        }
        $key = backup_totp_key_path();
        if (is_file($key)) {
            $out['totp_key_fingerprint'] = (string)hash_file('sha256', $key);
            if ($withKey) {
                $out['entries']['secrets/totp.key'] = backup_tar_add($gz, 'secrets/totp.key', $key);
                $out['totp_key'] = 'included';
            } else {
                $out['totp_key'] = 'not_included_unencrypted';
            }
        }
        backup_gz_write($gz, str_repeat("\0", 1024)); // end of archive
    } catch (Throwable $e) {
        gzclose($gz);
        throw $e;
    }
    if (!gzclose($gz)) {
        throw new RuntimeException(t('err_backup_db'));
    }
    return $out;
}

/**
 * 2.10.1: bytes the files archive may need: the referenced files, the uploads and the 2FA key, twice when the archive is
 * encrypted (the plain .partial and the encrypted copy exist together), plus 5 % and 64 MB of margin.
 * @param array<string,string> $refs relative path under storage/shipment-files => expected SHA-256
 */
function backup_files_space_needed(array $refs, bool $encrypted): int
{
    $root = dirname(__DIR__, 2) . '/storage';
    $bytes = 0;
    foreach (array_keys($refs) as $rel) {
        $rel = (string)$rel;
        $file = $root . '/shipment-files/' . $rel;
        if ($rel !== '' && !str_contains($rel, '..') && is_file($file)) {
            $bytes += (int)filesize($file) + 1024; // + tar header and padding
        }
    }
    foreach (glob($root . '/uploads/*') ?: [] as $f) {
        if (is_file($f)) {
            $bytes += (int)filesize($f) + 1024;
        }
    }
    $bytes *= $encrypted ? 2 : 1;
    return $bytes + intdiv($bytes, 20) + 64 * 1048576;
}

/** 2.10.1: free bytes where the backups are written; null when unknown (the archive is then attempted) */
function backup_disk_free(string $dir): ?float
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && isset($GLOBALS['FN_TEST_DISK_FREE']) && is_numeric($GLOBALS['FN_TEST_DISK_FREE'])) {
        return (float)$GLOBALS['FN_TEST_DISK_FREE'];
    }
    $free = @disk_free_space($dir);
    return $free === false ? null : $free;
}

/** "Include shipment files in scheduled backups" (General settings, default on) */
function backup_files_enabled(): bool
{
    return !function_exists('setting') || setting('backup_include_files', '1') === '1';
}

/** the companion files of a dump name: the base without ".sql.gz[.fncb]" */
function backup_set_base(string $dumpName): string
{
    return (string)preg_replace('/\.sql\.gz(\.fncb)?$/', '', $dumpName);
}

/** writes a file atomically (.partial + rename) */
function backup_write_atomic(string $path, string $content): void
{
    $tmp = $path . '.partial';
    if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException(t('err_backup_db'));
    }
    @chmod($path, 0640);
}

/** fsync of a finished file (best effort: not every stream wrapper supports it) */
function backup_fsync(string $path): void
{
    $h = @fopen($path, 'r+');
    if ($h !== false) {
        @fsync($h);
        fclose($h);
    }
}

/**
 * Creates a backup set. Returns the dump file name (as migration_backup() always did).
 * @param ?PDO $conn a connection of its own for the snapshot (tests); default a new connection from config.php
 * @param ?bool $withFiles add the files archive (default: scheduled backups when the setting is on)
 * A failure of the files archive keeps the (complete) database dump; the manifest and History say so, and
 * backup_last_files_error() returns the reason (the backup command exits with code 2).
 */
function backup_create(string $kind = 'before-migrations', string $source = 'web', ?PDO $conn = null, ?bool $withFiles = null): string
{
    // the files archive is part of the scheduled (command-line) backup; the backup before migrations stays database-only
    $withFiles ??= $kind === 'scheduled' && backup_files_enabled();
    $dir = backup_dir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException(t('err_backup_dir'));
    }
    $publicKey = backup_public_key();
    if ($publicKey !== null && !backup_crypto_available()) {
        throw new RuntimeException(t('err_backup_encryption_unavailable'));
    }
    $pdo = $conn ?? db_connect_new();
    if (!db_named_lock($pdo, FN_BACKUP_LOCK, 30)) {
        throw new RuntimeException(t('err_backup_running'));
    }
    $partials = [];
    try {
        $stamp = date('Ymd-His');
        $base = 'cmr-' . ($kind === 'scheduled' ? 'scheduled' : 'before-migrations') . '-' . $stamp;
        for ($i = 2; glob($dir . '/' . $base . '.*') !== [] && $i < 100; $i++) {
            $base = 'cmr-' . ($kind === 'scheduled' ? 'scheduled' : 'before-migrations') . '-' . $stamp . '-' . $i;
        }
        $name = $base . '.sql.gz';
        $plain = $dir . '/' . $name . '.partial';
        $partials[] = $plain;
        $attempt = 0;
        while (true) {
            $attempt++;
            $gz = gzopen($plain, 'wb6');
            if ($gz === false) {
                throw new RuntimeException(t('err_backup_db'));
            }
            try {
                $info = backup_write_database($pdo, $gz, $kind, $withFiles);
            } catch (PDOException $e) {
                // 1412: a table definition changed while the snapshot was open (DDL at the same moment); try once more
                gzclose($gz);
                if ($attempt === 1 && str_contains($e->getMessage(), '1412')) {
                    continue;
                }
                throw $e;
            } catch (Throwable $e) {
                gzclose($gz);
                throw $e;
            }
            if (!gzclose($gz)) {
                throw new RuntimeException(t('err_backup_db'));
            }
            break;
        }
        backup_fsync($plain);
        $plainSha = (string)hash_file('sha256', $plain);
        $encrypted = false;
        if ($publicKey !== null) {
            $encPartial = $dir . '/' . $name . '.fncb.partial';
            $partials[] = $encPartial;
            backup_encrypt_file($plain, $encPartial, $publicKey);
            @unlink($plain);
            backup_fsync($encPartial);
            $name .= '.fncb';
            if (!rename($encPartial, $dir . '/' . $name)) {
                throw new RuntimeException(t('err_backup_db'));
            }
            $encrypted = true;
        } elseif (!rename($plain, $dir . '/' . $name)) {
            throw new RuntimeException(t('err_backup_db'));
        }
        @chmod($dir . '/' . $name, 0640);
        $files = null;
        $GLOBALS['FN_BACKUP_FILES_ERROR'] = '';
        if ($withFiles) {
            $arch = $base . '.files.tar.gz';
            $archPartial = $dir . '/' . $arch . '.partial';
            $partials[] = $archPartial;
            try {
                // 2.10.1: not enough free space for the archive: the dump stays, the archive is skipped and recorded
                $need = backup_files_space_needed($info['file_refs'], $publicKey !== null);
                $free = backup_disk_free($dir);
                if ($free !== null && $free < $need) {
                    throw new RuntimeException(t('err_backup_files_disk_space', ['need' => (string)(int)ceil($need / 1048576), 'free' => (string)(int)floor($free / 1048576)]));
                }
                $files = backup_write_files($archPartial, $info['file_refs'], $publicKey !== null);
                backup_fsync($archPartial);
                $archPlainSha = (string)hash_file('sha256', $archPartial);
                if ($publicKey !== null) {
                    $encArch = $dir . '/' . $arch . '.fncb.partial';
                    $partials[] = $encArch;
                    backup_encrypt_file($archPartial, $encArch, $publicKey);
                    @unlink($archPartial);
                    $arch .= '.fncb';
                    $archPartial = $encArch;
                }
                if (!rename($archPartial, $dir . '/' . $arch)) {
                    throw new RuntimeException(t('err_backup_db'));
                }
                @chmod($dir . '/' . $arch, 0640);
                $files = ['file' => $arch, 'bytes' => (int)filesize($dir . '/' . $arch), 'sha256' => (string)hash_file('sha256', $dir . '/' . $arch), 'plain_sha256' => $archPlainSha, 'encrypted' => $publicKey !== null] + $files;
            } catch (Throwable $e) {
                @unlink($dir . '/' . $base . '.files.tar.gz.partial');
                @unlink($dir . '/' . $base . '.files.tar.gz.fncb.partial');
                $GLOBALS['FN_BACKUP_FILES_ERROR'] = $e->getMessage();
                $files = ['error' => $e->getMessage()];
            }
        }
        $manifest = [
            'format' => FN_BACKUP_FORMAT,
            'app' => 'fnCtrl',
            'app_version' => is_file(dirname(__DIR__, 2) . '/VERSION') ? trim((string)file_get_contents(dirname(__DIR__, 2) . '/VERSION')) : '',
            'kind' => $kind === 'scheduled' ? 'scheduled' : 'before-migrations',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'snapshot' => $info['consistent'] ? 'consistent-snapshot' : 'partial-non-innodb',
            'database' => [
                'file' => $name,
                'bytes' => (int)filesize($dir . '/' . $name),
                'sha256' => (string)hash_file('sha256', $dir . '/' . $name),
                'plain_sha256' => $plainSha, // of the .sql.gz before encryption (what the restore tool gets after decrypting)
                'encrypted' => $encrypted,
                'tables' => $info['tables'],
                'rows' => array_sum($info['tables']),
                'triggers' => $info['triggers'],
                'last_migration' => $info['last_migration'],
            ],
            'files' => $files ?? 'not included (database-only backup)',
            'warnings' => $info['warnings'],
        ];
        backup_write_atomic($dir . '/' . $base . '.manifest.json', (string)json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    } catch (Throwable $e) {
        foreach ($partials as $p) {
            @unlink($p);
        }
        throw $e;
    } finally {
        db_named_unlock($pdo, FN_BACKUP_LOCK);
    }
    // 2.10.1: no retention during maintenance (backup_prune() refuses then; an update may need any of the older sets)
    $GLOBALS['FN_BACKUP_PRUNE_SKIPPED'] = function_exists('maintenance_active') && maintenance_active();
    try {
        backup_prune($dir, backup_retention_days());
    } catch (Throwable $e) {
        error_log('[fnControl][backup] prune failed: ' . $e->getMessage());
    }
    if (function_exists('add_history')) {
        try {
            add_history(null, 'Backup created', null, $name, null, $encrypted ? 'Encrypted backup created' : '', $source);
            if ($withFiles && backup_last_files_error() !== '') {
                add_history(null, 'Backup files failed', null, $name, null, mb_substr(backup_last_files_error(), 0, 200), $source);
            }
        } catch (Throwable $e) {
        }
    }
    return $name;
}

/** 2.10.1: true when the last backup_create() in this process left retention out because maintenance was on */
function backup_last_prune_skipped(): bool
{
    return ($GLOBALS['FN_BACKUP_PRUNE_SKIPPED'] ?? false) === true;
}

/** why the files archive of the last backup_create() in this process failed ('' = it did not fail or was not made) */
function backup_last_files_error(): string
{
    return is_string($GLOBALS['FN_BACKUP_FILES_ERROR'] ?? null) ? $GLOBALS['FN_BACKUP_FILES_ERROR'] : '';
}
