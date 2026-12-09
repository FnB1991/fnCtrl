<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
/*
 * 2.7.0: updates offered by the author's fnAdmin.
 * - The online licence check (license_online.php) may carry a signed offer for exactly this version:
 *   {version, requires, sha256, notes, signed_update_id}. It is kept in the setting update_offer.
 * - System update shows it; an admin downloads it from fnAdmin's /api/update-download.php with the same proof as the
 *   licence check (licence number + installation hash). fnAdmin re-checks the licence and its "includes updates"
 *   entitlement on every download.
 * - The download must have the offered SHA-256, then goes through exactly the same checks as an uploaded package
 *   (update_make_plan(): signature with the fixed update keys, manifest, base version). Nothing is applied without the
 *   admin's password and confirmation, as with an upload.
 */

const FN_UPDATE_DOWNLOAD_MAX_BYTES = 67108864; // 64 MB; a full release is about 2 MB
const FN_UPDATE_DOWNLOAD_TIMEOUT = 120;

/** Download URL: fixed by the author. Tests may point it elsewhere. */
function update_online_download_url(): string
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && is_string(getenv('FN_TEST_UPDATE_DOWNLOAD_URL')) && getenv('FN_TEST_UPDATE_DOWNLOAD_URL') !== '') {
        return (string)getenv('FN_TEST_UPDATE_DOWNLOAD_URL');
    }
    return product_update_download_url();
}

/**
 * The offer stored by the last licence check, when it still applies to the running version. Pure apart from the
 * setting read: an offer made for another version (the installation was updated by hand since) is ignored.
 * @return array{version:string,requires:string,sha256:string,notes:string,signed_update_id:int}|null
 */
function update_online_offer(?string $stored = null, ?string $current = null): ?array
{
    $j = json_decode($stored ?? setting('update_offer', ''), true);
    if (!is_array($j)) {
        return null;
    }
    $offer = license_online_clean_update($j);
    return $offer !== null && $offer['requires'] === ($current ?? product_version()) ? $offer : null;
}

/**
 * 2.7.1: whether the current licence includes updates, as the last licence check reported it (fnAdmin 1.5.4+).
 * Null when unknown: no check answer yet, an older licence server, or details that belong to another licence.
 * Pure when both arguments are given (tests); otherwise reads the stored check answer and the installed licence.
 * @param array<mixed>|null $info cleaned check information (license_online_info())
 */
function update_online_entitlement(?array $info = null, ?string $lic = null): ?bool
{
    $info ??= license_online_info();
    if ($lic === null) {
        $data = license_state()['data'] ?? null;
        $lic = is_array($data) ? to_str($data['lic'] ?? '') : '';
    }
    $v = $info['updates'] ?? null;
    return is_bool($v) && $lic !== '' && ($info['licence'] ?? '') === $lic ? $v : null;
}

/** Translation key for a download failure, from the HTTP code fnAdmin answered (0 = no connection). Pure function. */
function update_online_http_error(int $http): string
{
    return match (true) {
        $http === 0 => 'update_online_err_connection',
        $http === 403 => 'update_online_err_not_entitled',
        $http === 404 => 'update_online_err_not_found',
        $http === 429 => 'update_online_err_busy',
        default => 'update_online_err_http',
    };
}

/**
 * POST the proof to fnAdmin and stream the answer into $dest (at most FN_UPDATE_DOWNLOAD_MAX_BYTES).
 * @return array{0:int,1:string} [http code, error text] — 0 when no connection was made
 */
function update_online_fetch(string $url, string $json, string $dest): array
{
    $fh = @fopen($dest, 'xb');
    if ($fh === false) {
        return [0, 'cannot write ' . basename($dest)];
    }
    try {
        if (function_exists('curl_init')) {
            $written = 0;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => FN_UPDATE_DOWNLOAD_TIMEOUT,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/zip, application/json'], CURLOPT_USERAGENT => 'fnControl/' . product_version(),
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fh, &$written): int {
                    $written += strlen($chunk);
                    if ($written > FN_UPDATE_DOWNLOAD_MAX_BYTES) {
                        return 0; // aborts the transfer
                    }
                    return (int)fwrite($fh, $chunk);
                }]);
            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($written > FN_UPDATE_DOWNLOAD_MAX_BYTES) {
                return [-1, 'too large'];
            }
            return $ok === false ? [0, $err] : [$code, ''];
        }
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/zip, application/json\r\n", 'content' => $json,
            'timeout' => FN_UPDATE_DOWNLOAD_TIMEOUT, 'ignore_errors' => true, 'follow_location' => 0]]);
        $in = @fopen($url, 'rb', false, $ctx);
        if ($in === false) {
            return [0, 'no connection'];
        }
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : (stream_get_meta_data($in)['wrapper_data'] ?? []);
        $code = 0;
        foreach ((array)$headers as $hl) {
            if (is_string($hl) && preg_match('#^HTTP/\S+\s+(\d{3})#', $hl, $m)) {
                $code = (int)$m[1];
            }
        }
        $copied = stream_copy_to_stream($in, $fh, FN_UPDATE_DOWNLOAD_MAX_BYTES + 1);
        fclose($in);
        if ($copied !== false && $copied > FN_UPDATE_DOWNLOAD_MAX_BYTES) {
            return [-1, 'too large'];
        }
        return [$code, ''];
    } finally {
        fclose($fh);
    }
}

/**
 * Download the offered package into storage/updates/incoming/ and return its path. Throws a translated
 * RuntimeException; a partial or wrong file is removed. The caller validates it with update_make_plan().
 * @param array{version:string,requires:string,sha256:string,notes:string,signed_update_id:int} $offer
 */
function update_online_download(array $offer, ?string $url = null): string
{
    $text = setting('license_text', '');
    if ($text === '') {
        throw new RuntimeException(t('update_online_err_no_licence'));
    }
    $code = license_install_code();
    $r = license_verify_text($text, product_license_public_keys(), $code, null);
    if (!$r['ok']) {
        throw new RuntimeException(t('update_online_err_no_licence'));
    }
    if ($offer['requires'] !== product_version()) {
        throw new RuntimeException(t('err_version_requires', ['requires' => $offer['requires'], 'current' => product_version()]));
    }
    $dest = update_storage('incoming/' . bin2hex(random_bytes(12)) . '.zip');
    $req = to_str(json_encode(['lic' => to_str($r['data']['lic']), 'install' => license_install_hash($code), 'signed_update_id' => $offer['signed_update_id']], JSON_UNESCAPED_SLASHES));
    [$http, $err] = update_online_fetch($url ?? update_online_download_url(), $req, $dest);
    if ($http !== 200) {
        @unlink($dest);
        if ($http !== 0) {
            error_log('[fnControl][update-online] download answered HTTP ' . $http);
        } else {
            error_log('[fnControl][update-online] download failed: ' . $err);
        }
        throw new RuntimeException(t($http === -1 ? 'err_zip_size' : update_online_http_error($http), ['code' => (string)$http]));
    }
    $sha = (string)hash_file('sha256', $dest);
    if (!hash_equals($offer['sha256'], $sha)) {
        @unlink($dest);
        throw new RuntimeException(t('update_online_err_hash'));
    }
    return $dest;
}
