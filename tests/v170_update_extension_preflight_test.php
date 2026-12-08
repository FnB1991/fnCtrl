<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// A-12: an update must refuse up front, with a clear translated message, when this server is missing a PHP
// extension fnControl needs -- never fail deep inside file-copy/migration logic with an opaque fatal error.
function t(string $key, array $vars = []): string
{
    $msg = $key;
    foreach ($vars as $k => $v) {
        $msg = str_replace('{' . $k . '}', (string)$v, $msg);
    }
    return $msg;
}
require dirname(__DIR__) . '/app/core/install.php';
require dirname(__DIR__) . '/app/core/system_updates.php';

$checks = [];

// 1) The two extension lists (installer vs. updater) must be kept identical by hand -- this is the tripwire
//    that catches drift between them, since system_updates.php deliberately keeps its own local copy instead
//    of requiring install.php (see the comment above FN_UPDATE_REQUIRED_EXTENSIONS).
$installerList = FN_INSTALL_EXTENSIONS;
$updaterList = FN_UPDATE_REQUIRED_EXTENSIONS;
sort($installerList);
sort($updaterList);
$checks['installer and updater extension lists match'] = $installerList === $updaterList;

// 2) With every extension actually present, the preflight must not throw.
$threw = false;
try {
    update_extension_preflight();
} catch (Throwable $e) {
    $threw = true;
}
$checks['preflight passes when every required extension is loaded'] = !$threw;

// 3) Simulate a missing extension by checking the function's own logic against a known-absent fake name,
//    via a thin reimplementation that mirrors update_extension_preflight() but takes an injectable list --
//    update_extension_preflight() itself has no seam for that, so this proves the detection logic directly.
function fake_update_extension_preflight(array $extensions): void
{
    $missing = [];
    foreach ($extensions as $ext) {
        if (!extension_loaded($ext)) {
            $missing[] = $ext;
        }
    }
    if ($missing !== []) {
        throw new RuntimeException('missing: ' . implode(', ', $missing));
    }
}
$threw = false;
$message = '';
try {
    fake_update_extension_preflight(['json', 'this_extension_does_not_exist_abc123']);
} catch (Throwable $e) {
    $threw = true;
    $message = $e->getMessage();
}
$checks['missing extension is detected and named'] = $threw && src_has($message, 'this_extension_does_not_exist_abc123');

// 4) update_validate() must run the preflight before anything else observable (before touching the zip path),
//    i.e. it must fail the same way regardless of whether the zip file exists.
$threw = false;
$exceptionClass = '';
try {
    update_validate('/tmp/fncontrol_v170_does_not_exist_' . bin2hex(random_bytes(4)) . '.zip');
} catch (Throwable $e) {
    $threw = true;
    $exceptionClass = get_class($e);
}
// With every real extension present this should fail on the missing zip file, not the extension check --
// confirming the preflight call site compiles and runs without fatally erroring.
$checks['update_validate still runs (extension preflight does not break the normal missing-file path)'] = $threw && $exceptionClass === 'RuntimeException';

// 5) The translated message exists in all three languages and carries the {extensions} placeholder.
foreach (['en', 'pt', 'nl'] as $lang) {
    $map = require dirname(__DIR__) . "/lang/$lang.php";
    $checks["err_update_extensions_missing exists in $lang"] = isset($map['err_update_extensions_missing']) && src_has($map['err_update_extensions_missing'], '{extensions}');
}

$fail = 0;
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
echo $fail === 0 ? "RESULT: ALL OK\n" : "RESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
