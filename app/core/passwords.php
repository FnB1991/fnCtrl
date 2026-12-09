<?php

declare(strict_types=1);
/**
 * password hashing. Argon2id where PHP has it, otherwise bcrypt at cost 12 (was bcrypt cost 10).
 * Older hashes keep working and are upgraded at the next successful sign-in (fn_password_needs_rehash()).
 */
function fn_password_algo(): string
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
}
/** @return array<mixed> */
function fn_password_options(): array
{
    return defined('PASSWORD_ARGON2ID') ? [] : ['cost' => 12];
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
