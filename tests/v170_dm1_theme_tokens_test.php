<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * 1.7.0 DM-1 (dark mode, stage 1) — semantic colour tokens without any visual change.
 *
 * 1. Frozen reference: tests/fixtures/theme_gallery_reference.css is the stylesheet exactly as it was before DM-1
 *    (SHA-256 pinned below), so the comparison itself cannot drift.
 * 2. Equivalence proof, without any normalisation: remove the DM-1 token block (placed right after the first rule,
 *    "[hidden]{display:none!important}", which alpha5_static_test requires at the very start) from public/assets/app.css and put
 *    every var(--token) back as the token's light value; the result must be BYTE-IDENTICAL to the reference
 *    (same rules, order, selectors, comments, !important, media queries and colour spelling).
 *    The substitution is only valid because every token is defined exactly once, in that single top-level :root
 *    block, never redefined anywhere, and used without fallbacks — all checked here.
 * 3. Static check: outside custom-property definitions, a colour literal may only appear in the approved exceptions:
 *    physical-document previews (label, CMR, QR) and the two declarations pinned by existing tests
 *    (v127pl23 focus outline #087F8C, v130pl2 status dot #16A34A).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$failures = 0;
function dm1_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

// 2026-12-07 (2.4.0 review L4/L5): re-pinned after adding three colourless rules before the DM-2 marker
// (.status-pill{white-space:nowrap}, .loading-refresh-actions{flex-wrap:wrap} and its children max-width) plus the
// identical lines in the reference fixture -- not a DM-1/DM-2 change; no variable, token or colour literal.
// 2026-12-01 (2.2.0 planned transport fields): re-pinned after adding three colourless rules before the DM-2 marker
// (.cmr-date-auto input[readonly], .field-note, .loading-transport-line) and replacing the Outbound list's six
// #loading-table column widths (max-width:900px group) with 7- and 8-column variants for the new Planned pickup
// column, plus the identical lines in the reference fixture -- not a DM-1/DM-2 change; only general variables
// (--surface-2, --muted, --fs-xs), no DM-1 token or colour literal.
// 2026-11-29 (2.1.2 UI/UX audit fix): re-pinned after adding .carrier-address{display:block} (fixes the
// carrier street/postcode/country address running into the carrier name on one line in the Carriers list,
// app/views/carriers.php) and the identical colourless rule to the reference fixture -- not a DM-1/DM-2
// change. No var()/colour literal used.
// 2026-11-28 (v2.0.0 UI redesign, 6th re-pin): re-pinned after the UI/UX re-audit fixes -- adding
// .searchbar.history-filters to the existing max-width:899px filter-bar media group (History gets the
// same mobile layout as Customers/Carriers), adding summary:focus-visible to the shared focus-ring rule
// (fixes missing focus outline on <details><summary> triggers like .row-menu>summary), adding
// .topbar-theme/.topbar-theme .theme-option colours inside the max-width:760px navy mobile-topbar block
// (fixes low-contrast theme-switch icons on the dark mobile header), and adding min-height:36px to
// .row-menu>summary -- all colourless-or-literal-preserving layout/accessibility fixes, not a DM-1/DM-2
// change. The focus-visible and topbar-theme additions reuse existing DM-1 tokens
// (--accent-border-087f8c, --mobilebar-border-ffffff24, --mobilebar-text-fff) expanded to their light
// literal in the reference, same as every other use of those tokens elsewhere in the file.
// 2026-11-28 (v2.0.0 UI redesign, 5th re-pin): re-pinned after making .topbar-theme .theme-option icon-only
// (Felipe's request: light/dark/auto buttons as icons, not text) and adding the matching compact square sizing
// for .sideuser-pw/.sideuser .logout-button (fixes the cramped sidebar footer row), plus the identical rules
// to the reference fixture -- a colourless layout change, not a DM-1/DM-2 change. No var()/colour literals used.
// 2026-11-28 (v2.0.0 UI redesign, 4th re-pin): re-pinned after adding .global-search-recent (the "recent
// searches" dropdown shown on focus, see app.js) and the identical rule to the reference fixture --
// a colourless layout addition, not a DM-1/DM-2 change. Reuses existing var(--surface/--line/--shadow/
// --ink/--surface-2) general variables unexpanded (not DM-1 tokens).
// 2026-11-28 (v2.0.0 UI redesign, 3rd re-pin): re-pinned after adding .history-event/.history-cat-*/
// .history-cat-icon (History timeline category colour+icon) and .history-hide-session-check (the
// "hide session events" filter checkbox), plus the identical rules to the reference fixture -- a
// colourless layout addition, not a DM-1/DM-2 change. Reuses existing var(--muted/--ink/--accent) general
// variables unexpanded (not DM-1 tokens) -- deliberately NOT the hex-suffixed semantic tokens (e.g.
// --warn-text-854d0e), which the DM-1 equivalence check expands to their literal value.
// 2026-11-28 (v2.0.0 UI redesign, 2nd re-pin): re-pinned after adding .row-menu/.row-menu-dropdown (Customers/
// Carriers row "more" menu) and .import-export-menu/.import-export-dropdown (unified Import/Export control),
// plus the identical rules to the reference fixture -- a colourless layout addition, not a DM-1/DM-2 change.
// Reuses existing var(--surface/--line/--shadow/--ink/--surface-2) general variables unexpanded (not DM-1 tokens).
// 2026-11-28 (v2.0.0 UI redesign): re-pinned after adding .topbar-theme/.topbar-theme .theme-option (compact
// header variant of the existing toggle) and .admin-breadcrumb/.admin-fnctrl-tabs (General Settings tab group),
// plus the identical rules to the reference fixture -- a colourless layout addition, not a DM-1/DM-2 change.
// Reuses existing var(--muted/--line/--accent/--ink) general variables unexpanded (not DM-1 tokens).
// 2026-11-25: re-pinned after adding .theme-switch/.theme-option (dark-mode toggle control, settings.php) and the
// matching rule to the reference fixture -- reuses existing var(--line/--surface/--ink/--accent) general variables
// unexpanded (they are not DM-1 tokens), but var(--surface-text-fff) IS a DM-1 token, so in the reference it is
// expanded to its light literal (#fff), same as every other use of that token elsewhere in the file.
// 2026-11-24 (post-release review): re-pinned after adding .loading-batch-select (and the identical rule to the
// reference fixture) -- a colourless layout fix, not a DM-1/DM-2 change. See the matching comment in
// public/assets/app.css and tests/fixtures/theme_gallery_reference.css. (Also re-pinned earlier the same day after
// adding .loading-batch-bar/.is-empty.)
// 2026-11-28 (repository cleanup, Phase 3): re-pinned after removing two confirmed-unused, colourless selectors
// (.field-label, .loading-scan-link) from app.css and the identical lines from the reference fixture -- no DM-1/
// DM-2 token or colour change.
// 2026-12-03 (2.2.3 audit fixes): re-pinned after adding colourless layout rules (.report-filter-actions/.report-save-filter/
// .report-saved-filter-delete/.report-filter-delete, .loading-refresh-actions, .report-compact-table, the floating
// .loading-batch-bar (D1, removing .loading-batch-bar.is-empty{visibility:hidden}), the >=1280px Outbound table with .loading-crn (D2, compact-card range widened to 1279px) and
// .detail-kpis (D6)) and regenerating the reference fixture. .report-filter-delete uses the existing token
// var(--danger-text-b42318) and the batch bar var(--overlay-shadow-14263d33), expanded to their light literals in the
// reference as everywhere else -- no DM-1/DM-2 token added or changed.
// 2026-12-04 (2.3.0 layout D3/U1, D4, D5, D9, D10, D11, U2, U5): re-pinned after adding layout rules that reuse existing tokens
// (--line, --ink, --slate-text-dce5ed, --mobilebar-border-ffffff24) and regenerating the reference fixture; no token added or changed.
// 2026-12-07 (2.4.1): re-pinned after adding one colourless rule before the DM-2 marker (short tables: min-width 0
// 2026-12-07 (2.5.0): re-pinned after the New CMR customer check block (.customer-match, light colours expanded in the fixture)
// from 701px) and the identical lines in the reference fixture; no token added or changed.
// 2026-12-07 (2.6.0, DC-06): re-pinned after removing 60 unused leaf rules (no selector of theirs can match any
// markup or script) and the two tokens only they used, then regenerating the fixture with
// tests/tools/regenerate_theme_reference.php.
// 2026-12-10 (2.12.0, UX-01/UX-01B): re-pinned after the Outbound loading workflow rules before the DM-2 marker
// (existing tokens only; fixture regenerated with tests/tools/regenerate_theme_reference.php).
const DM1_REFERENCE_SHA256 = 'f9eb0351480dcb7392022ea9299e0ecc93fd2a52f264828d2fde8af4de3bd0b4';
const DM1_BEGIN = '/* 1.7.0 DM-1 colour tokens: BEGIN.';
const DM1_END = "/* 1.7.0 DM-1 colour tokens: END */\n";
const DM1_FIRST_RULE = "[hidden]{display:none!important}\n";
const DM1_COLOR = '/#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)|(?<![-\w])(?:white|black)(?![-\w])/';
const DM1_PAPER = '/\.(labelpreview|live-label|label-v2-[\w-]+|preview-qr|label-top|preview-meta|cmr-preview-[\w-]+)\b|\.totp-qr\b/';
const DM1_PINNED = [
    ['.dashboard-kpis>.stat:focus-visible', 'outline', '#087F8C'],
    ['.verification-status-ok .status-dot', 'background', '#16A34A'],
];

$referencePath = $root . '/tests/fixtures/theme_gallery_reference.css';
$reference = (string)src_file($referencePath);
$css = (string)src_file($root . '/public/assets/app.css');

// 1.7.0 DM-2 (approved adjustment, Decision 3): the DM-2 dark-theme block is appended at the very end of app.css and
// verified by v170_dm2_dark_theme_test.php. It runs from its BEGIN marker to the end of the file (no END marker:
// v127pl2_customers_columns_test requires app.css to end with "}"), and it ends with a "@media print" group.
// Only that block is excluded here, before every original DM-1 check below runs unchanged on the rest of the file.
const DM1_DM2_BEGIN = '/* 1.7.0 DM-2 dark theme: BEGIN.';
$dm2At = src_pos($css, DM1_DM2_BEGIN);
$dm2AtEnd = false;
if ($dm2At !== false && ($printAt = strrpos($css, '@media print')) !== false && $printAt > $dm2At) {
    $depth = 0;
    for ($j = $printAt; $j < strlen($css); $j++) {
        if ($css[$j] === '{') {
            $depth++;
        } elseif ($css[$j] === '}' && --$depth === 0) {
            break;
        }
    }
    $dm2AtEnd = $j < strlen($css) && rtrim(substr($css, $j + 1)) === '';
}
dm1_check('the DM-2 block is a single block at the very end of app.css (BEGIN marker once, a @media print group closes the file)', $dm2At !== false && src_count($css, DM1_DM2_BEGIN) === 1 && $dm2AtEnd);
if ($dm2At !== false) {
    $css = substr($css, 0, $dm2At);
}

// ---- 1. frozen reference
dm1_check('reference stylesheet is the frozen pre-DM-1 app.css (SHA-256)', hash('sha256', $reference) === DM1_REFERENCE_SHA256, hash('sha256', $reference));

// ---- token block
// The block sits right after the first rule, because alpha5_static_test requires app.css to START with
// "[hidden]{display:none!important}" (that rule has no colour, so it is unaffected by the tokens).
$begin = src_pos($css, DM1_BEGIN);
$end = src_pos($css, DM1_END);
$blockAt = strlen(DM1_FIRST_RULE);
dm1_check('app.css still starts with the [hidden] rule required by alpha5_static_test', str_starts_with($css, DM1_FIRST_RULE) && str_starts_with($reference, DM1_FIRST_RULE));
dm1_check('exactly one DM-1 token block, directly after the first rule of app.css', $begin === $blockAt && $end !== false && $end > $begin && src_count($css, DM1_BEGIN) === 1 && src_count($css, DM1_END) === 1);
$block = $begin === $blockAt && $end !== false && $end > $begin ? substr($css, $begin, $end + strlen(DM1_END) - $begin) : '';
$body = $block !== '' ? substr($css, 0, $begin) . substr($css, $begin + strlen($block)) : $css;
$blockLines = explode("\n", trim($block));
$tokens = [];
$blockShapeOk = count($blockLines) >= 4 && $blockLines[1] === ':root{' && $blockLines[count($blockLines) - 2] === '}';
foreach (array_slice($blockLines, 2, -2) as $line) {
    if (preg_match('/^ (--[a-z0-9-]+):([^;{}]+);$/', $line, $m) !== 1 || isset($tokens[$m[1]])) {
        $blockShapeOk = false;
        continue;
    }
    $tokens[$m[1]] = $m[2];
}
dm1_check('token block is one top-level :root rule with one "--token:value;" per line, no duplicates', $blockShapeOk && $tokens !== []);
$valuesAreColours = true;
foreach ($tokens as $value) {
    $valuesAreColours = $valuesAreColours && preg_match('/^(?:' . trim(DM1_COLOR, '/') . ')$/', $value) === 1;
}
dm1_check('every token value is a single colour literal', $valuesAreColours);

$redefined = [];
foreach (array_keys($tokens) as $name) {
    if (preg_match('/' . preg_quote($name, '/') . '\s*:/', $body) === 1) {
        $redefined[] = $name;
    }
}
dm1_check('no token is defined or redefined anywhere else in app.css', $redefined === [], implode(', ', $redefined));
preg_match_all('/var\(\s*(--[a-z0-9-]+)\s*([,)])/', $body, $uses, PREG_SET_ORDER);
$fallback = [];
$undefinedDm1 = [];
$used = [];
foreach ($uses as $u) {
    if (isset($tokens[$u[1]])) {
        $used[$u[1]] = true;
        if ($u[2] === ',') {
            $fallback[] = $u[1];
        }
    }
}
dm1_check('tokens are used without fallbacks', $fallback === [], implode(', ', $fallback));
dm1_check('every token is used', count($used) === count($tokens), implode(', ', array_diff(array_keys($tokens), array_keys($used))));

// ---- 2. equivalence proof: byte-identical after expansion, no normalisation
$expanded = (string)preg_replace_callback('/var\((--[a-z0-9-]+)\)/', static fn (array $m): string => $tokens[$m[1]] ?? $m[0], $body);
$identical = $expanded === $reference;
$firstDiff = '';
if (!$identical) {
    $len = min(strlen($expanded), strlen($reference));
    for ($i = 0; $i < $len && $expanded[$i] === $reference[$i]; $i++) {
    }
    $firstDiff = 'first difference at byte ' . $i . ': ' . json_encode(substr($reference, max(0, $i - 30), 60)) . ' vs ' . json_encode(substr($expanded, max(0, $i - 30), 60));
}
dm1_check('equivalence: app.css minus the token block, with every token expanded to its light value, is byte-identical to the reference', $identical, $firstDiff);

// ---- 3. static check: colour literals only in definitions and approved exceptions
/** @return list<array{sel:string, prop:string, lit:string}> */
function dm1_colour_literals(string $css): array
{
    $out = [];
    $n = strlen($css);
    $i = 0;
    $selStart = 0;
    $depth = 0;
    while ($i < $n) {
        if (substr($css, $i, 2) === '/*') {
            $close = src_pos($css, '*/', $i + 2);
            $i = $close === false ? $n : $close + 2;
            continue;
        }
        $c = $css[$i];
        if ($c === '{') {
            $sel = trim((string)preg_replace('#/\*.*?\*/#s', '', substr($css, $selStart, $i - $selStart)));
            if (str_starts_with($sel, '@media') || str_starts_with($sel, '@supports')) {
                $depth++;
                $i++;
                $selStart = $i;
                continue;
            }
            $close = src_pos($css, '}', $i);
            $body = (string)preg_replace('#/\*.*?\*/#s', '', substr($css, $i + 1, (int)$close - $i - 1));
            preg_match_all('/([-\w]+)\s*:([^;]*)/', $body, $decls, PREG_SET_ORDER);
            foreach ($decls as $d) {
                if (str_starts_with($d[1], '--')) {
                    continue; // custom-property definitions hold the colour values
                }
                preg_match_all(DM1_COLOR, $d[2], $lits);
                foreach ($lits[0] as $lit) {
                    $out[] = ['sel' => (string)preg_replace('/\s+/', ' ', $sel), 'prop' => $d[1], 'lit' => $lit];
                }
            }
            $i = (int)$close + 1;
            $selStart = $i;
            continue;
        }
        if ($c === '}') {
            $depth = max(0, $depth - 1);
            $i++;
            $selStart = $i;
            continue;
        }
        $i++;
    }
    return $out;
}
$stray = [];
$paperKept = 0;
$pinnedKept = 0;
foreach (dm1_colour_literals($css) as $o) {
    if (preg_match(DM1_PAPER, $o['sel']) === 1) {
        $paperKept++;
        continue;
    }
    if (in_array([$o['sel'], $o['prop'], $o['lit']], DM1_PINNED, true)) {
        $pinnedKept++;
        continue;
    }
    $stray[] = $o['sel'] . ' { ' . $o['prop'] . ': ' . $o['lit'] . ' }';
}
dm1_check('no colour literal outside token definitions and the approved exceptions', $stray === [], implode(' | ', array_slice($stray, 0, 5)));
// DC-06 (2.6.0): 21 -> 16 after removing the unused .labelpreview, .preview-qr and .preview-meta rules
dm1_check('physical-document previews kept their literal colours (16 declarations)', $paperKept === 16, (string)$paperKept);
dm1_check('the two declarations pinned by existing tests kept their literals', $pinnedKept === 2, (string)$pinnedKept);
$referenceLiterals = count(dm1_colour_literals($reference));
$tokenUses = array_sum(array_map(static fn (string $name): int => src_count($body, 'var(' . $name . ')'), array_keys($tokens)));
dm1_check('colour literals in the reference = token uses + kept literals (no colour lost or added)', $referenceLiterals > 0 && $referenceLiterals === $tokenUses + $paperKept + $pinnedKept, $referenceLiterals . ' vs ' . $tokenUses . '+' . $paperKept . '+' . $pinnedKept);

echo 'DM-1 theme tokens: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
