<?php

declare(strict_types=1);
/*
 * fnControl test runner — used by `composer test`.
 * 1. php -l on every changed-able PHP file (app/, public/, bin/, tests/, lang/, config.sample.php)
 * 2. every tests/*.php in its own process (a test passes when it exits 0 and prints no "FAIL"/"Fatal");
 *    a failing test is retried once after removing storage/updates/maintenance.flag (known flaky admin test)
 * 3. vendor/bin/phpstan and vendor/bin/pest when they are installed
 * Exit code 0 only when everything passed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
$root = dirname(__DIR__);
chdir($root);
$php = escapeshellarg(PHP_BINARY);
$failed = [];

/** @param-out string $out */
function fn_run(string $cmd, ?string &$out = null): int
{
    $lines = [];
    exec($cmd . ' 2>&1', $lines, $rc);
    $out = implode("\n", $lines);
    return $rc;
}

// 1. lint
$lintFiles = [];
foreach (['app', 'public', 'bin', 'tests', 'lang'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $f */
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
            $lintFiles[] = $f->getPathname();
        }
    }
}
$lintFiles[] = $root . '/config.sample.php';
$lintBad = 0;
$o = null;
foreach ($lintFiles as $f) {
    if (fn_run($php . ' -l ' . escapeshellarg($f), $o) !== 0) {
        $lintBad++;
        echo "LINT FAIL {$f}\n{$o}\n";
    }
}
echo 'lint: ' . (count($lintFiles) - $lintBad) . '/' . count($lintFiles) . " ok\n";
if ($lintBad > 0) {
    $failed[] = 'lint';
}

// 2. test suite
// the tests must never change the installation's secrets (2FA key). Snapshot them, and after the suite put back
// anything a test removed or changed, and report it as a failure (running the tests on a live server lost the 2FA key).
$secretsDir = $root . '/storage/secrets';
$secretsBefore = [];
foreach (glob($secretsDir . '/*') ?: [] as $sf) {
    if (is_file($sf) && !is_link($sf)) {
        $secretsBefore[$sf] = ['data' => (string)file_get_contents($sf), 'perms' => fileperms($sf) & 0777];
    }
}
$flag = $root . '/storage/updates/maintenance.flag';
$tests = glob($root . '/tests/*.php') ?: [];
sort($tests);
$ok = 0;
$bad = [];
foreach ($tests as $t) {
    $passed = false;
    for ($attempt = 1; $attempt <= 2 && !$passed; $attempt++) {
        @unlink($flag);
        $rc = fn_run('timeout 120 ' . $php . ' ' . escapeshellarg($t), $o);
        $passed = $rc === 0 && !preg_match('/^(FAIL|PHP Fatal|Fatal)/m', (string)$o);
    }
    if ($passed) {
        $ok++;
    } else {
        $bad[] = basename($t);
        echo 'FAIL ' . basename($t) . "\n" . $o . "\n";
    }
}
@unlink($flag);
clearstatcache();
foreach ($secretsBefore as $sf => $orig) {
    if (is_file($sf) && hash_equals(hash('sha256', $orig['data']), (string)hash_file('sha256', $sf))) {
        continue;
    }
    if (!is_dir(dirname($sf))) {
        @mkdir(dirname($sf), 0700, true);
    }
    $old = umask(0077);
    @file_put_contents($sf . '.restore', $orig['data'], LOCK_EX);
    umask($old);
    @chmod($sf . '.restore', $orig['perms']);
    @rename($sf . '.restore', $sf);
    $bad[] = 'storage/secrets/' . basename($sf) . ' changed by a test (restored)';
    echo 'FAIL a test changed ' . 'storage/secrets/' . basename($sf) . " — the original was put back\n";
}
echo "tests: {$ok}/" . count($tests) . " ok\n";
if ($bad) {
    $failed[] = 'tests (' . implode(', ', $bad) . ')';
}

// 3. optional static analysis / Pest
foreach (['phpstan' => 'vendor/bin/phpstan analyse --no-progress --memory-limit=1G', 'pest' => 'vendor/bin/pest'] as $tool => $cmd) {
    // CI sets FN_REQUIRE_TOOLS=phpstan, so a missing analyser fails the run instead of being skipped quietly
    $required = in_array($tool, array_filter(array_map('trim', explode(',', (string)getenv('FN_REQUIRE_TOOLS')))), true);
    if (!is_file($root . '/vendor/bin/' . $tool)) {
        echo "{$tool}: not installed (" . ($required ? 'REQUIRED' : 'skipped') . ")\n";
        if ($required) {
            $failed[] = $tool . ' missing';
        } continue;
    }
    $rc = fn_run($cmd, $o);
    echo $o . "\n{$tool}: " . ($rc === 0 ? 'ok' : 'FAILED') . "\n";
    if ($rc !== 0) {
        $failed[] = $tool;
    }
}

echo $failed ? 'RESULT: FAILED — ' . implode('; ', $failed) . "\n" : "RESULT: ALL OK\n";
exit($failed ? 1 : 0);
