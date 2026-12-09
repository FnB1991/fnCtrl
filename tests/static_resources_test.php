<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * Static resource validation (tooling item of the 2.6 remediation):
 *  1. every literal t('key') used by the PHP code exists in lang/en.php (keys built at run time, t('prefix_'.$x),
 *     end with "_" and are checked by their own tests);
 *  2. lang/en.php, pt.php and nl.php have exactly the same keys and the same {placeholders} per key;
 *  3. every literal class="..." in PHP views and JS is styled in public/assets/*.css, or is a known hook class
 *     (used only as a JavaScript or test selector). A new unstyled class, usually a typo, fails here.
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);

$en = require $root . '/lang/en.php';
$langs = ['pt' => require $root . '/lang/pt.php', 'nl' => require $root . '/lang/nl.php'];
$php = array_merge(glob($root . '/app/core/*.php') ?: [], glob($root . '/app/views/*.php') ?: [], glob($root . '/app/views/*/*.php') ?: [], glob($root . '/public/*.php') ?: [], glob($root . '/bin/*.php') ?: []);

$missing = [];
foreach ($php as $f) {
    preg_match_all("/\\bt\\(\\s*'([a-z0-9_]+)'/", (string)src_file($f), $m);
    foreach ($m[1] as $k) {
        if (!str_ends_with($k, '_') && !array_key_exists($k, $en)) {
            $missing[$k] = basename($f);
        }
    }
}
check('every literal translation key exists in lang/en.php', $missing === [], json_encode($missing));

$placeholders = static function (string $s): array {
    preg_match_all('/\{([a-z0-9_]+)\}/', $s, $m);
    $p = array_unique($m[1]);
    sort($p);
    return $p;
};
foreach ($langs as $code => $tr) {
    check("lang/$code.php has every key of en.php", array_diff_key($en, $tr) === [], implode(',', array_slice(array_keys(array_diff_key($en, $tr)), 0, 10)));
    check("lang/$code.php has no key missing from en.php", array_diff_key($tr, $en) === [], implode(',', array_slice(array_keys(array_diff_key($tr, $en)), 0, 10)));
    $bad = [];
    foreach ($en as $k => $v) {
        if (is_string($v) && isset($tr[$k]) && is_string($tr[$k]) && $placeholders($v) !== $placeholders($tr[$k])) {
            $bad[] = $k;
        }
    }
    check("lang/$code.php uses the same {placeholders} as en.php", $bad === [], implode(',', array_slice($bad, 0, 10)));
}

// classes that carry no style on purpose (JavaScript / test hooks); keep this list short and sorted
$hooks = [
    'backup-download-form',
    'calibration-form',
    'carrier-address-hint',
    'customer-company-cell',
    'customer-import-preview',
    'customer-match-checking',
    'customer-match-note',
    'customer-match-similar',
    'customer-match-suggest',
    'customer-standardize',
    'customer-standardize-table',
    'customer-verify-result-row',
    'dashboard-pending',
    'detail-pod',
    'database-status-card',
    'info',
    'integrity-ignored',
    'license-banner',
    'license-code',
    'loading-batch-col',
    'loading-batch-review-list',
    'loading-crns',
    'loading-empty',
    'loading-start',
    'matrix-form',
    'matrix-permission-label',
    'merge-keep-form',
    'place-missing',
    'print-docs',
    'privacy-page',
    'ref-input',
    'reference-extra',
    'report-lead-time',
    'responsible-field',
    'responsible-section',
    'review-postcode-note',
    'scan-confirm',
    'scan-group-list',
    'scan-page',
    'scan-pallet-group',
    'scan-pallet-no',
    'scan-pallets-groups',
    'scan-summary-group',
    'sender-missing',
    'setup-form',
    'shipment-history-dialog',
    'shipments-default-window-notice',
    'templates-table',
    'update-offer-card',
    'update-offer-none',
    'update-offer-notes',
    'update-signing-status',
    'user-create-dialog-form',
    'user-exceptions-form',
];
$css = '';
foreach (glob($root . '/public/assets/*.css') ?: [] as $c) {
    $css .= src_file($c);
}
preg_match_all('/\.(-?[A-Za-z_][A-Za-z0-9_-]*)/', $css, $m);
$defined = array_flip($m[1]);
$unstyled = [];
foreach (array_merge($php, glob($root . '/public/assets/*.js') ?: []) as $f) {
    preg_match_all('/class=(?:\\\\?["\'])([^"\'$<{}\\\\]*)(?:\\\\?["\'])/', (string)src_file($f), $m);
    foreach ($m[1] as $list) {
        foreach (preg_split('/\s+/', trim($list)) ?: [] as $c) {
            if ($c === '' || str_ends_with($c, '-') || !preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $c)) {
                continue;
            }
            if (!isset($defined[$c]) && !in_array($c, $hooks, true)) {
                $unstyled[$c] = basename($f);
            }
        }
    }
}
check('every literal class is styled or a known hook class', $unstyled === [], json_encode($unstyled));
$stale = array_values(array_filter($hooks, static fn (string $h): bool => isset($defined[$h])));
check('hook list holds no class that has a style now', $stale === [], implode(',', $stale));

fn_harness_finish('static_resources_test');
