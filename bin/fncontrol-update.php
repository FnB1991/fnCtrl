<?php

declare(strict_types=1);
/*
 * 2.14.0: applies an update package from the command line, for a hosting operator who updates many installations
 * (hosted mode hides the System update page from the customer's administrators). The same steps as the web page:
 * the package is validated (signature when signing is enabled, base version, files), then update_apply() takes a
 * database and file backup, swaps the files, runs the migrations and rolls the files back on failure.
 *
 * Run AS THE SITE USER (never as root), from anywhere:
 *   sudo -u <site-user> -H php bin/fncontrol-update.php check <package.zip>    # validates only, changes nothing
 *   sudo -u <site-user> -H php bin/fncontrol-update.php apply <package.zip>    # validates and applies
 *   add --json for one JSON object on the last line: {"ok":true,"from":"2.13.0","to":"2.14.0",...}
 * Exit code: 0 done, 1 refused or failed (nothing changed, or rolled back), 2 wrong use.
 * The package file is copied into storage/updates first, so the original is never moved or deleted.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
const FNCONTROL_NO_SESSION = true;
const FNCONTROL_CLI_MAINTENANCE_OK = true;
$args = array_values(array_filter(array_slice(is_array($argv ?? null) ? $argv : [], 1), static fn ($a) => $a !== '--json'));
$json = in_array('--json', is_array($argv ?? null) ? $argv : [], true);
require_once dirname(__DIR__) . '/app/core/typed.php';
$say = static function (array $r) use ($json): void {
    if ($json) {
        echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        return;
    }
    echo ($r['ok'] ? '✓ ' : '✗ ') . to_str($r['message'] ?? ''), "\n";
};
if (count($args) !== 2 || !in_array($args[0], ['check', 'apply'], true)) {
    fwrite(STDERR, "Usage: php bin/fncontrol-update.php check|apply <package.zip> [--json]\n");
    exit(2);
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $say(['ok' => false, 'message' => 'Run this as the site user, never as root (files written by root cannot be read by the website).']);
    exit(2);
}
[$mode, $src] = $args;
if (!is_file($src) || is_link($src)) {
    $say(['ok' => false, 'message' => 'Package not found: ' . $src]);
    exit(2);
}
require dirname(__DIR__) . '/app/core/bootstrap.php';
$from = trim((string)@file_get_contents(update_root() . '/VERSION'));
$dest = '';
try {
    update_dirs();
    $dest = update_storage('incoming/' . bin2hex(random_bytes(12)) . '.zip');
    if (!@copy($src, $dest)) {
        throw new RuntimeException('Could not copy the package into storage/updates/incoming.');
    }
    $plan = update_make_plan($dest);
    $m = to_arr($plan['manifest']);
    $to = to_str($m['version'] ?? '');
    $counts = ['create' => count(to_arr($plan['create'])), 'replace' => count(to_arr($plan['replace'])), 'delete' => count(to_arr($plan['delete']))];
    if ($mode === 'check') {
        update_remove_incoming($dest);
        $say(['ok' => true, 'mode' => 'check', 'from' => $from, 'to' => $to, 'files' => $counts, 'message' => 'Package valid: ' . $from . ' -> ' . $to]);
        exit(0);
    }
    $m = update_validate($dest);
    update_history_add('started', $from, to_str($m['version']), 'Package validated (command line)');
    update_apply($dest, $m);
    update_remove_incoming($dest);
    $now = trim((string)@file_get_contents(update_root() . '/VERSION'));
    $say(['ok' => true, 'mode' => 'apply', 'from' => $from, 'to' => $now, 'files' => $counts, 'message' => 'Updated ' . $from . ' -> ' . $now]);
    exit(0);
} catch (Throwable $e) {
    if ($dest !== '' && is_file($dest)) {
        update_remove_incoming($dest);
    }
    $say(['ok' => false, 'mode' => $mode, 'from' => $from, 'message' => $e->getMessage()]);
    exit(1);
}
