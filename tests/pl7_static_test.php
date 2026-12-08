<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$read = static fn (string $path): string => (string)file_get_contents($root . '/' . $path);
$bootstrap = $read('app/core/bootstrap.php');
$configSample = $read('config.sample.php');
$checks = [];
// F-14: style-src dropped 'unsafe-inline' in favor of 'self' plus the per-request nonce once every
// inline style="..." attribute in the app was converted to a CSS class or a nonced <style> block.
$policy = "default-src 'self'; script-src 'self'; style-src 'self' 'nonce-\" . \$GLOBALS['CSP_NONCE'] . \"'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";
$loadPos = src_pos($bootstrap, '$GLOBALS[\'CONFIG\'] = require $configFile;');
$sendPos = src_pos($bootstrap, '$sendSecurityHeaders($enforce);');
$checks['config.php is loaded before configured CSP headers are sent'] = $loadPos !== false && $sendPos !== false && $loadPos < $sendPos;
$checks['missing csp_enforce defaults to enforcement'] = src_has($bootstrap, "\$GLOBALS['CONFIG']['csp_enforce'] ?? true");
$checks['no CSP_ENFORCE constant remains'] = !str_contains($bootstrap, 'CSP_ENFORCE');
$checks['enforcement sends complete policy in normal CSP'] = src_has($bootstrap, "header('Content-Security-Policy: ' . \$cspPolicy)");
$checks['Report-Only mode sends normal CSP with frame-ancestors only'] = src_has($bootstrap, "header(\"Content-Security-Policy: frame-ancestors 'self'\")");
$checks['Report-Only mode sends complete policy in Report-Only header'] = src_has($bootstrap, "header('Content-Security-Policy-Report-Only: ' . \$cspPolicy)");
$checks['policy exactly matches PL7/F-14 policy (nonce-based style-src)'] = src_has($bootstrap, '$cspPolicy = "' . $policy . '";');
$cspLine = '';
foreach (explode("\n", $bootstrap) as $line) {
    if (str_starts_with(trim($line), '$cspPolicy = "')) {
        $cspLine = $line;
        break;
    }
}
$checks["F-14: style-src has no 'unsafe-inline'"] = $cspLine !== '' && !str_contains($cspLine, 'unsafe-inline');
$checks['F-14: style-src carries the per-request nonce'] = (bool)preg_match("/style-src 'self' 'nonce-\\\" \\. \\\$GLOBALS\\['CSP_NONCE'\\] \\. \\\"'/", $bootstrap);
$checks['missing config.php 503 path sends complete CSP directly'] = preg_match('/if\s*\(!is_file\(\$configFile\)\)\s*\{\s*\/\/[^\n]*\s*\$sendSecurityHeaders\(true\);\s*http_response_code\(503\);/s', $bootstrap) === 1;
$checks['config.sample documents csp_enforce true'] = preg_match("/'csp_enforce'\s*=>\s*true\s*,/", $configSample) === 1;
$checks['config.sample explains Report-Only diagnostic mode'] = src_has($configSample, 'false = report only (Content-Security-Policy-Report-Only); use only for diagnosis') /* 2.3.0 (C4): comment in English */;
foreach ([
    'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()',
    'Cross-Origin-Opener-Policy: same-origin',
    'X-Robots-Tag: noindex, nofollow',
    'X-XSS-Protection: 0',
] as $header) {
    $checks['unchanged security header ' . $header] = src_has($bootstrap, $header);
}
$failed = 0;
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $failed++;
    }
}
echo count($checks) . ' checks, ' . $failed . " failed\n";
exit($failed ? 1 : 0);
