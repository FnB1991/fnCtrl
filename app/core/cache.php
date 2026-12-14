<?php

declare(strict_types=1);
// 2.12.1 (PERF-04, PERF-05): small per-installation cache files in storage/cache/ (never part of a backup; every entry
// can be deleted at any time and is then computed again).

/** 2.12.1 (PERF-04): how long a remembered "column exists" answer is trusted before it is checked again. */
const FN_DB_COLUMNS_CACHE_SECONDS = 86400;
/** 2.12.1 (PERF-05): age limit of the Dashboard's 90-day customer and carrier rankings. */
const FN_DASHBOARD_TOP_CACHE_SECONDS = 300;

/** 2.12.1: folder of the small per-installation cache files (never part of a backup; safe to delete at any time). */
function fn_cache_dir(): string
{
    // tests point the cache at a temporary folder; nothing else sets this
    $override = $GLOBALS['FN_CACHE_DIR'] ?? null;
    return is_string($override) && $override !== '' ? $override : dirname(__DIR__, 2) . '/storage/cache';
}
/** 2.12.1: path of one cache entry; the key is restricted to [a-z0-9_-] so it can never leave the folder. */
function fn_cache_path(string $key): ?string
{
    return preg_match('/^[a-z0-9_-]{1,64}$/', $key) ? fn_cache_dir() . '/' . $key . '.json' : null;
}
/**
 * 2.12.1: the cached value of $key when it was written less than $ttl seconds ago, otherwise null (also when the file
 * is missing, unreadable or not valid JSON: a cache miss is never an error).
 */
function fn_cache_get(string $key, int $ttl): mixed
{
    $path = fn_cache_path($key);
    if ($path === null || is_link($path)) {
        return null;
    }
    $mtime = @filemtime($path);
    if ($mtime === false || time() - $mtime >= $ttl) {
        return null;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) && array_key_exists('v', $data) ? $data['v'] : null;
}
/** 2.12.1: stores $value under $key (written to a temporary file and renamed, so a reader never sees half a file). */
function fn_cache_put(string $key, mixed $value): void
{
    $path = fn_cache_path($key);
    if ($path === null) {
        return;
    }
    $dir = fn_cache_dir();
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir))) {
        return;
    }
    $json = json_encode(['v' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return;
    }
    $tmp = $dir . '/.' . $key . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return;
    }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
    }
}
/** 2.12.1: removes every cache entry (after migrations and restores, which can change what the cache describes). */
function fn_cache_forget(): void
{
    $dir = fn_cache_dir();
    if (is_link($dir) || !is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        @unlink($f);
    }
}
