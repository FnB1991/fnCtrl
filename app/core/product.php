<?php

declare(strict_types=1);
// product identity, fixed by the author. Not a setting: no admin screen can change it.
if (!function_exists('product_name')) {
    function product_name(): string
    {
        return 'fnCtrl';
    }
}
if (!function_exists('product_version')) {
    function product_version(): string
    {
        $v = @file_get_contents(dirname(__DIR__, 2) . '/VERSION');
        return trim($v === false ? '' : $v);
    }
}
/*
 * the author's public keys (fnAdmin). Public keys can only CHECK signatures, never create them; the private
 * keys never leave the author's fnAdmin. Fixed here on purpose: config.php or a setting must never be able to add a key.
 * Key ids allow a key to be replaced later without invalidating licences signed with the older one.
 */
// No function_exists() guard here: a function of the same name defined earlier (config.php, a plugin) is a fatal error,
// so these keys cannot be swapped without editing this file.
/** @return array<string,string> key id => base64 Ed25519 public key */
function product_license_public_keys(): array
{
    return [
        'L1' => '2y3LtBnyxmPbr5GuS6pm2Pvy4CXut/Eynq1i20IswUI=', // fnAdmin, created 2026-11-20
    ];
}
/** @return array<string,string> key id => base64 Ed25519 public key; non-empty = every update package must be signed */
function product_update_public_keys(): array
{
    return [
        'U1' => 'dlqvZh2SqltFWH/niT/JGNSZP2UxczOLfkim0ICsN3A=', // fnAdmin, created 2026-11-20
    ];
}
/** where the online licence check asks (the author's fnAdmin, public endpoint without Cloudflare Access). Fixed on purpose. */
function product_license_check_url(): string
{
    return 'https://licence.fnsolutions.online/api/check.php';
}
/** 2.13.0: where an installation without a licence registers itself (same fnAdmin host, no Cloudflare Access). Fixed on purpose. */
function product_license_register_url(): string
{
    return 'https://licence.fnsolutions.online/api/register.php';
}
/**
 * where a signed update offered by the licence check is downloaded (same fnAdmin endpoint host, no Cloudflare Access).
 * Fixed on purpose. The package is still checked against the offered SHA-256 and the update keys above before use.
 */
function product_update_download_url(): string
{
    return 'https://licence.fnsolutions.online/api/update-download.php';
}
