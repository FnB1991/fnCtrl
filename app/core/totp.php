<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

function totp_base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $ch) {
        $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0');
        } $out .= alphabet_char($alphabet, bits_to_int($chunk));
    }
    return $out;
}
function totp_base32_decode(string $value): string
{
    $value = strtoupper(preg_replace('/\s+/', '', trim($value)) ?? '');
    $value = rtrim($value, '=');
    if ($value === '' || !preg_match('/^[A-Z2-7]+$/', $value)) {
        throw new InvalidArgumentException('Invalid Base32 secret.');
    }
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($value) as $ch) {
        $n = strpos($alphabet, $ch);
        if ($n === false) {
            throw new InvalidArgumentException('Invalid Base32 secret.');
        } $bits .= str_pad(decbin($n), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $out .= chr(bits_to_int($chunk));
        }
    }
    if ($out === '') {
        throw new InvalidArgumentException('Invalid Base32 secret.');
    } return $out;
}
function totp_generate_secret(): string
{
    return totp_base32_encode(random_bytes(20));
}
function totp_code_from_key(string $key, int $step): string
{
    $counter = pack('N2', ($step >> 32) & 0xffffffff, $step & 0xffffffff);
    $hash = hash_hmac('sha1', $counter, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $binary = ((ord($hash[$offset]) & 0x7f) << 24) | ((ord($hash[$offset + 1]) & 0xff) << 16) | ((ord($hash[$offset + 2]) & 0xff) << 8) | (ord($hash[$offset + 3]) & 0xff);
    return str_pad((string)($binary % 1000000), 6, '0', STR_PAD_LEFT);
}
function totp_code(string $secret, int $step): string
{
    return totp_code_from_key(totp_base32_decode($secret), $step);
}
/** Return the matching time-step, or null. The caller enforces and persists anti-replay. */
function totp_verify(string $secret, string $code, ?int $time = null, ?int $lastAcceptedStep = null): ?int
{
    if (!preg_match('/^\d{6}$/', $code)) {
        return null;
    } $time ??= time();
    $current = (int)floor($time / 30);
    for ($step = $current - 1;$step <= $current + 1;$step++) {
        if ($step < 0 || ($lastAcceptedStep !== null && $step <= $lastAcceptedStep)) {
            continue;
        } if (hash_equals(totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}
/** tests (CLI only) point the key to a temporary folder; the web always uses the installation's own key. */
function totp_secret_key_path(): string
{
    if (PHP_SAPI === 'cli' && defined('FN_TEST_TOTP_KEY_PATH')) {
        return to_str(constant('FN_TEST_TOTP_KEY_PATH'));
    }
    return dirname(__DIR__, 2).'/storage/secrets/totp.key';
}
/** True when some user still has a 2FA secret encrypted with the key (so a missing key must not be replaced). */
function totp_secrets_exist(): bool
{
    try {
        return (int)pdo_query(db(), 'SELECT COUNT(*) FROM users WHERE totp_secret_enc IS NOT NULL')->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}
function totp_key_missing_record(): void
{
    try {
        if (setting('totp_key_missing_reported', '') === '') {
            add_history(null, '2FA key missing', null, 'storage/secrets/totp.key', null, 'Restore storage/secrets/totp.key from the backup, or run php bin/fncontrol-2fa-reset.php <login> for each user', 'system');
        } save_setting('totp_key_missing_reported', gmdate('c'));
    } catch (Throwable $e) {
    }
}
function totp_encryption_key(): string
{
    if (!extension_loaded('sodium') || !function_exists('sodium_crypto_secretbox')) {
        throw new RuntimeException(t('totp_sodium_unavailable'));
    }
    $path = totp_secret_key_path();
    $dir = dirname($path);
    if (is_link(dirname($dir)) || is_link($dir)) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    @chmod($dir, 0700);
    if (is_link($path)) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    if (!is_file($path) && totp_secrets_exist()) {
        // the key is gone but 2FA secrets encrypted with it still exist. A new key could never open them,
        // so do NOT create one silently: record it once and tell the admin to restore the backup or reset 2FA.
        totp_key_missing_record();
        throw new RuntimeException(t('totp_key_missing'));
    }
    if (!is_file($path)) {
        $oldMask = umask(0077);
        $fp = @fopen($path, 'x+b');
        umask($oldMask);
        if ($fp !== false) {
            @chmod($path, 0600);
            $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            $written = fwrite($fp, $key);
            fflush($fp);
            if (function_exists('fsync')) {
                @fsync($fp);
            }fclose($fp);
            @chmod($path, 0600);
            if ($written !== strlen($key)) {
                @unlink($path);
                throw new RuntimeException(t('totp_storage_unavailable'));
            }
        }
    }
    // re-check after the file may have been created: drop PHP's stat cache so the disk is asked again,
    // and keep the symlink check (the path could have been swapped for a link since line 39; PHPStan cannot see that).
    clearstatcache(true, $path);
    // @phpstan-ignore booleanOr.leftAlwaysFalse
    if (is_link($path) || !is_file($path)) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    $key = @file_get_contents($path);
    @chmod($path, 0600);
    if ((fileperms($dir) & 0777) !== 0700 || (fileperms($path) & 0777) !== 0600) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    return $key;
}
function totp_encrypt_secret(string $secret): string
{
    if (!extension_loaded('sodium')) {
        throw new RuntimeException(t('totp_sodium_unavailable'));
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($secret, $nonce, totp_encryption_key());
    return base64_encode($nonce.$cipher);
}
function totp_decrypt_secret(string $encoded): string
{
    if (!extension_loaded('sodium')) {
        throw new RuntimeException(t('totp_sodium_unavailable'));
    }
    $raw = base64_decode($encoded, true);
    $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if (!is_string($raw) || strlen($raw) < $n + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), totp_encryption_key());
    if (!is_string($plain)) {
        throw new RuntimeException(t('totp_storage_unavailable'));
    } return $plain;
}
function totp_trusted_cookie_name(): string
{
    return '__Host-fnc_td';
}
function totp_clear_trusted_cookie(): void
{
    setcookie(totp_trusted_cookie_name(), '', ['expires' => time() - 3600,'path' => '/','secure' => true,'httponly' => true,'samesite' => 'Lax']);
    unset($_COOKIE[totp_trusted_cookie_name()]);
}
function totp_issue_trusted_device(int $userId): void
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = time();
    $expires = $now + 30 * 86400;
    db()->prepare('INSERT INTO trusted_devices(user_id,token_hash,created_at,expires_at,last_used_at,ip_address,user_agent) VALUES(?,?,UTC_TIMESTAMP(),FROM_UNIXTIME(?),UTC_TIMESTAMP(),?,?)')
        ->execute([$userId,hash('sha256', $token),$expires,client_ip() ?? '0.0.0.0',substr(to_str($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190)]);
    setcookie(totp_trusted_cookie_name(), $token, ['expires' => $expires,'path' => '/','secure' => true,'httponly' => true,'samesite' => 'Lax']);
    $_COOKIE[totp_trusted_cookie_name()] = $token;
}
function totp_trusted_device_valid(int $userId): bool
{
    $token = to_str($_COOKIE[totp_trusted_cookie_name()] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
        return false;
    }
    $st = db()->prepare('SELECT id FROM trusted_devices WHERE user_id=? AND token_hash=? AND expires_at>UTC_TIMESTAMP() LIMIT 1');
    $st->execute([$userId,hash('sha256', $token)]);
    $id = $st->fetchColumn();
    if (!$id) {
        return false;
    } db()->prepare('UPDATE trusted_devices SET last_used_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int)$id]);
    return true;
}
/** @param array<mixed> $u */
function totp_complete_login(array $u, string $ip): void
{
    db()->prepare('UPDATE users SET failed_logins=0,locked_until=NULL,last_login_at=UTC_TIMESTAMP() WHERE id=?')->execute([$u['id']]);
    session_regenerate_id(true);
    unset($_SESSION['_csrf']);
    /* SEC-02: a fresh CSRF token for the signed-in session */ $_SESSION['uid'] = to_int($u['id']);
    $selectedLang = to_str($_SESSION['lang'] ?? $u['language']);
    if (!in_array($selectedLang, ['en','pt','nl'], true)) {
        $selectedLang = to_str($u['language']);
    } $_SESSION['lang'] = $selectedLang;
    if ($selectedLang !== $u['language']) {
        db()->prepare('UPDATE users SET language=? WHERE id=?')->execute([$selectedLang,$u['id']]);
    }
    $_SESSION['login_at'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['session_version'] = session_global_version();
    $_SESSION['session_registered'] = 1;
    user_session_register(to_int($u['id']), session_global_version());
    history_insert_raw(to_str($u['login']), 'Login', 'Successful login', $ip);
}
/*
 * a per-user limit on wrong two-step verification codes, stored in the database (migration 029),
 * so starting a new sign-in no longer resets the count. 10 wrong codes lock two-step verification for that user for
 * 15 minutes; a correct code clears the count. Before migration 029 runs, the old per-session limit is the only one.
 */
const FN_TOTP_MAX_FAILURES = 10;
const FN_TOTP_LOCK_MINUTES = 15;
function totp_lock_ready(): bool
{
    /** @var bool|null $ready */
    static $ready = null;
    return $ready ??= (function_exists('db_column_exists') && db_column_exists('users', 'totp_locked_until') && db_column_exists('users', 'totp_failed'));
}
/** Seconds until the user's two-step verification lock ends (0 = not locked). */
function totp_lock_remaining(int $userId): int
{
    if (!totp_lock_ready()) {
        return 0;
    }
    $q = db()->prepare('SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), totp_locked_until)) FROM users WHERE id=? AND totp_locked_until IS NOT NULL');
    $q->execute([$userId]);
    return (int)$q->fetchColumn();
}
/** Counts one wrong code; returns true when this failure locks the user. */
function totp_register_failure(int $userId, string $login): bool
{
    if (!totp_lock_ready()) {
        return false;
    }
    $pdo = db();
    $pdo->prepare('UPDATE users SET totp_failed=LEAST(totp_failed+1,1000), totp_locked_until=IF(totp_failed>=?, UTC_TIMESTAMP() + INTERVAL ' . FN_TOTP_LOCK_MINUTES . ' MINUTE, totp_locked_until) WHERE id=?')
        ->execute([FN_TOTP_MAX_FAILURES, $userId]);
    $q = $pdo->prepare('SELECT totp_failed FROM users WHERE id=?');
    $q->execute([$userId]);
    if ((int)$q->fetchColumn() < FN_TOTP_MAX_FAILURES) {
        return false;
    }
    $pdo->prepare('UPDATE users SET totp_failed=0 WHERE id=?')->execute([$userId]);
    if (function_exists('login_security_history')) {
        login_security_history($login, '2FA locked', 'Too many wrong two-step verification codes', client_ip() ?? '0.0.0.0');
    }
    return true;
}
function totp_clear_failures(int $userId): void
{
    if (!totp_lock_ready()) {
        return;
    }
    db()->prepare('UPDATE users SET totp_failed=0, totp_locked_until=NULL WHERE id=?')->execute([$userId]);
}
function totp_verify_pending_login(string $code, bool $remember): bool
{
    $pending = $_SESSION['pending_2fa'] ?? null;
    if (!is_array($pending) || time() - to_int($pending['started_at'] ?? 0) > 300) {
        unset($_SESSION['pending_2fa']);
        return false;
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id,login,display_name,role,active,must_change_pw,language,totp_secret_enc,totp_last_step FROM users WHERE id=? AND active=1 AND deleted_at IS NULL AND (locked_until IS NULL OR locked_until<=UTC_TIMESTAMP()) FOR UPDATE');
        $st->execute([to_int($pending['user_id'])]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || empty($u['totp_secret_enc'])) {
            $pdo->rollBack();
            return false;
        }
        $secret = totp_decrypt_secret(to_str($u['totp_secret_enc']));
        $last = $u['totp_last_step'] === null ? null : to_int($u['totp_last_step']);
        $step = totp_verify($secret, $code, null, $last);
        if ($step === null) {
            $pdo->rollBack();
            $GLOBALS['totp_now_locked'] = totp_register_failure(to_int($u['id']), to_str($u['login']));
            return false;
        }
        $up = $pdo->prepare('UPDATE users SET totp_last_step=? WHERE id=? AND (totp_last_step IS NULL OR totp_last_step<?)');
        $up->execute([$step,to_int($u['id']),$step]);
        if ($up->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $pdo->commit();
        totp_clear_failures(to_int($u['id']));
        if ($remember) {
            totp_issue_trusted_device(to_int($u['id']));
        }
        $ip = client_ip() ?? '0.0.0.0';
        unset($_SESSION['pending_2fa']);
        if (function_exists('login_failures_clear')) {
            login_failures_clear($ip, to_str($pending['login'] ?? $u['login']));
        }
        totp_complete_login($u, $ip);
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
}
/** Build a PNG data URI from the bundled QR matrix encoder without requiring GD. */
function totp_qr_png_data_uri(string $payload): string
{
    require_once dirname(__DIR__).'/Lib/QR/qrlib.php';
    $matrix = QRcode::text($payload, false, QR_ECLEVEL_M, 1, 2);
    if (!is_array($matrix) || !$matrix) {
        throw new RuntimeException(t('totp_qr_unavailable'));
    }
    $scale = 5;
    $width = count($matrix);
    $quiet = 4;
    $pixels = ($width + $quiet * 2) * $scale;
    $raw = '';
    for ($y = 0;$y < $pixels;$y++) {
        $raw .= "\0";
        $my = intdiv($y, $scale) - $quiet;
        for ($x = 0;$x < $pixels;$x++) {
            $mx = intdiv($x, $scale) - $quiet;
            $dark = ($mx >= 0 && $my >= 0 && $my < $width && $mx < $width && substr(to_str($matrix[$my] ?? ''), $mx, 1) === '1');
            $raw .= chr($dark ? 0 : 255);
        }
    }
    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    };
    $idat = gzcompress($raw, 9);
    if ($idat === false) {
        throw new RuntimeException('QR image compression failed');
    }
    $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $pixels, $pixels, 8, 0, 0, 0, 0)).$chunk('IDAT', $idat).$chunk('IEND', '');
    return 'data:image/png;base64,'.base64_encode($png);
}
