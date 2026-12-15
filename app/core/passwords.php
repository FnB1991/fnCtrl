<?php

declare(strict_types=1);
/**
 * password hashing. Argon2id where PHP has it, otherwise bcrypt at cost 12 (was bcrypt cost 10).
 * Older hashes keep working and are upgraded at the next successful sign-in (fn_password_needs_rehash()).
 * 2.12.1: Argon2id with the OWASP Password Storage Cheat Sheet minimum (m=19 MiB, t=2, p=1) instead of PHP's default
 * (m=64 MiB, t=4). A sign-in then takes about 40 ms and 19 MiB instead of about 250 ms and 64 MiB, so a shift start with
 * many sign-ins no longer pushes a shared server into swap. Hashes made with the old settings still verify and are
 * re-hashed with these settings at the next successful sign-in.
 */
const FN_PASSWORD_ARGON2ID_OPTIONS = ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
function fn_password_algo(): string
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
}
/** @return array<mixed> */
function fn_password_options(): array
{
    return defined('PASSWORD_ARGON2ID') ? FN_PASSWORD_ARGON2ID_OPTIONS : ['cost' => 12];
}
function fn_password_hash(string $pw): string
{
    return password_hash($pw, fn_password_algo(), fn_password_options());
}
function fn_password_needs_rehash(string $hash): bool
{
    return password_needs_rehash($hash, fn_password_algo(), fn_password_options());
}
/** A hash of a random string with the current algorithm, so a sign-in with an unknown login takes as long as a real one. */
function fn_password_dummy_hash(): string
{
    /** @var string|null $h */
    static $h = null;
    return $h ??= fn_password_hash(bin2hex(random_bytes(16)));
}
if (!defined('FN_PASSWORD_MAX_LENGTH')) {
    define('FN_PASSWORD_MAX_LENGTH', 128);
}
