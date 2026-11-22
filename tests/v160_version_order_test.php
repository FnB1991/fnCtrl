<?php
declare(strict_types=1);
// Regression test for the update version rules (app/core/system_updates.php). The updater itself is frozen and is not
// loaded here: the rules are reproduced with the same expressions and the test also checks that those expressions are
// still present in the updater, so a change to the rule fails this test instead of passing silently.
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

// Same manifest regex as system_updates.php (manifest version and requires).
const MANIFEST_VERSION_RE = '/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/';

// Reproduces: version_compare($m['version'],$current,'<=') && $m['version']!==$current.'-test' => refused.
function package_accepted(string $version, string $current): bool {
    if (version_compare($version, $current, '<=') && $version !== $current . '-test') return false;
    return true;
}

// Reproduces: ($m['requires']??'')!==$current => refused.
function requires_accepted(string $requires, string $current): bool { return $requires === $current; }

// --- PHP version_compare results (verified with PHP 8.3) ---
check('1.6.0 equals 1.6.0', version_compare('1.6.0', '1.6.0') === 0);
check('1.6.0-pl1 is above 1.6.0 (pl is a post-release level)', version_compare('1.6.0-pl1', '1.6.0') === 1);
check('1.6.0-pl10 is above 1.6.0-pl1 (numeric)', version_compare('1.6.0-pl10', '1.6.0-pl1') === 1);
check('1.6.1 is above 1.6.0-pl10', version_compare('1.6.1', '1.6.0-pl10') === 1);
check('1.7.0-alpha.1 is above 1.6.1', version_compare('1.7.0-alpha.1', '1.6.1') === 1);
check('1.7.0-alpha.1 < 1.7.0-beta.1', version_compare('1.7.0-alpha.1', '1.7.0-beta.1') === -1);
check('1.7.0-beta.1 < 1.7.0-rc.1', version_compare('1.7.0-beta.1', '1.7.0-rc.1') === -1);
check('1.7.0-rc.1 < 1.7.0', version_compare('1.7.0-rc.1', '1.7.0') === -1);
check('1.6.0-alpha.1 is below 1.6.0', version_compare('1.6.0-alpha.1', '1.6.0') === -1);
check('1.6.0-rc.1 is below 1.6.0', version_compare('1.6.0-rc.1', '1.6.0') === -1);
check('1.6.0-test is below 1.6.0-alpha.1', version_compare('1.6.0-test', '1.6.0-alpha.1') === -1);
check('1.7.0-alpha.1 < 1.7.0-alpha.2', version_compare('1.7.0-alpha.1', '1.7.0-alpha.2') === -1);
check('1.7.0-alpha.10 is above 1.7.0-alpha.9 (numeric)', version_compare('1.7.0-alpha.10', '1.7.0-alpha.9') === 1);
check('1.6.0-rc < 1.6.0-rc.1', version_compare('1.6.0-rc', '1.6.0-rc.1') === -1);
check('1.2.7-pl24 is above 1.2.7-pl9 (numeric)', version_compare('1.2.7-pl24', '1.2.7-pl9') === 1);
// Documented behaviours that the rules depend on (not desirable, but they must be known if they change):
check('1.7.0-alpha1 equals 1.7.0-alpha.1 (equivalent forms collide)', version_compare('1.7.0-alpha1', '1.7.0-alpha.1') === 0);
check('1.6.0-PL1 is below 1.6.0 (uppercase is not recognised as pl)', version_compare('1.6.0-PL1', '1.6.0') === -1);

// --- updater acceptance rules, for the production version 1.6.0 ---
check('1.6.1 is accepted over 1.6.0', package_accepted('1.6.1', '1.6.0'));
check('1.6.0 (same version) is refused', !package_accepted('1.6.0', '1.6.0'));
check('1.6.0-pl1 is accepted over 1.6.0', package_accepted('1.6.0-pl1', '1.6.0'));
check('1.6.0-alpha.1 is refused over 1.6.0 (pre-release is older)', !package_accepted('1.6.0-alpha.1', '1.6.0'));
check('1.6.0-test is accepted over 1.6.0 (test exception)', package_accepted('1.6.0-test', '1.6.0'));
check('1.7.0-alpha.1 is accepted over 1.6.0-pl10', package_accepted('1.7.0-alpha.1', '1.6.0-pl10'));
check('serial lock: 1.6.0-pl11 is refused after 1.7.0-alpha.1 is installed', !package_accepted('1.6.0-pl11', '1.7.0-alpha.1'));
check('serial lock: 1.6.1 is refused after 1.7.0-alpha.1 is installed', !package_accepted('1.6.1', '1.7.0-alpha.1'));
check('equivalent forms: 1.7.0-alpha1 is refused over 1.7.0-alpha.1', !package_accepted('1.7.0-alpha1', '1.7.0-alpha.1'));

// --- requires: exact match against the installed VERSION ---
check('requires 1.6.0 matches installed 1.6.0', requires_accepted('1.6.0', '1.6.0'));
check('requires 1.6.0 does not match installed 1.6.0-pl3', !requires_accepted('1.6.0', '1.6.0-pl3'));
check('requires 1.6 does not match installed 1.6.0', !requires_accepted('1.6', '1.6.0'));

// --- manifest regex ---
check('1.6.0 matches the manifest version regex', preg_match(MANIFEST_VERSION_RE, '1.6.0') === 1);
check('1.6.0-pl1 matches the manifest version regex', preg_match(MANIFEST_VERSION_RE, '1.6.0-pl1') === 1);
check('1.7.0-alpha.1 matches the manifest version regex', preg_match(MANIFEST_VERSION_RE, '1.7.0-alpha.1') === 1);
check('1.7.0-rc.1 matches the manifest version regex', preg_match(MANIFEST_VERSION_RE, '1.7.0-rc.1') === 1);
check('v1.6.0 does not match the manifest version regex', preg_match(MANIFEST_VERSION_RE, 'v1.6.0') !== 1);
check('build metadata (+build5) does not match the manifest version regex', preg_match(MANIFEST_VERSION_RE, '1.7.0-alpha.1+build5') !== 1);

// --- the updater must still contain the rules reproduced above ---
$updater = (string)file_get_contents($root . '/app/core/system_updates.php');
check('updater still uses version_compare(version, current, "<=") with the -test exception',
    str_contains($updater, "version_compare(\$m['version'],\$current,'<=') && \$m['version']!==\$current.'-test'"));
check('updater still requires exact match with installed VERSION',
    str_contains($updater, "if((\$m['requires']??'')!==\$current)"));
check('updater still validates version and requires with the same regex',
    str_contains($updater, "preg_match('/^\\d+\\.\\d+\\.\\d+(?:-[A-Za-z0-9.-]+)?\$/'"));

exit($fail ? 1 : 0);
