<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
/*
 * Error summary for the author's fnAdmin panel.
 * Every request that ends in the "temporarily unavailable" response (an uncaught exception, a fatal error, a database
 * outage) adds one to a running total kept in storage/logs/error-summary.json, together with the time and a short,
 * scrubbed description of the last one. The online licence check (license_online.php) sends this summary to fnAdmin,
 * which shows a notice when the total has grown since the operator last looked.
 * - A file, not the database: the database may be the thing that failed.
 * - The total only grows (fnAdmin compares it with the last total it saw), so a lost answer loses nothing.
 * - The description never carries paths, quoted values or numbers of 5 or more digits (SQLSTATE codes excepted), so no customer data or
 *   credentials leave the server. Full detail stays in the PHP error log.
 */

const FN_ERROR_REPORT_MAX_TEXT = 160;

function error_report_file(): string
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && is_string(getenv('FN_TEST_ERROR_REPORT_FILE')) && getenv('FN_TEST_ERROR_REPORT_FILE') !== '') {
        return (string)getenv('FN_TEST_ERROR_REPORT_FILE');
    }
    return dirname(__DIR__, 2) . '/storage/logs/error-summary.json';
}

/** Short description safe to send outside the server. Pure function. */
function error_report_scrub(string $context, string $class, string $message): string
{
    $m = preg_replace('~(?:[A-Za-z]:)?[\\\\/](?:[\w.@-]+[\\\\/])+[\w.@-]*~', '<path>', $message) ?? '';
    $m = preg_replace('~([\'"`]).*?\1~s', '<value>', $m) ?? '';
    $m = preg_replace('~\b[\w.+-]+@[\w-]+(?:\.[\w-]+)+\b~', '<email>', $m) ?? '';
    $m = preg_replace('~(?<!SQLSTATE\[)\d{5,}~', '<n>', $m) ?? '';
    $m = trim(preg_replace('~\s+~', ' ', $m) ?? '');
    $c = preg_replace('~[^\w-]~', '', $context) ?? '';
    $k = preg_replace('~[^\w\\\\]~', '', $class) ?? '';
    return mb_substr('[' . $c . '] ' . $k . ($m !== '' ? ': ' . $m : ''), 0, FN_ERROR_REPORT_MAX_TEXT);
}

/**
 * Current summary: total since installation, time of the last error (0 = never) and its description.
 * @return array{total:int,last_at:int,last:string}
 */
function error_report_summary(): array
{
    $empty = ['total' => 0, 'last_at' => 0, 'last' => ''];
    $file = error_report_file();
    if (!is_file($file)) {
        return $empty;
    }
    $j = json_decode((string)@file_get_contents($file, false, null, 0, 4096), true);
    if (!is_array($j)) {
        return $empty;
    }
    return ['total' => max(0, to_int($j['total'] ?? 0)), 'last_at' => max(0, to_int($j['last_at'] ?? 0)), 'last' => mb_substr(to_str($j['last'] ?? ''), 0, FN_ERROR_REPORT_MAX_TEXT)];
}

/** Count one error. Never throws: it runs inside the error handler. */
function error_report_record(Throwable $e, string $context): void
{
    try {
        $file = error_report_file();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return;
            }
            $j = json_decode((string)stream_get_contents($fh, 4096), true);
            $total = is_array($j) ? max(0, to_int($j['total'] ?? 0)) : 0;
            $data = ['total' => $total + 1, 'last_at' => time(), 'last' => error_report_scrub($context, get_class($e), $e->getMessage())];
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    } catch (Throwable $ignored) {
    }
}
