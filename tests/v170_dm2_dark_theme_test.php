<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * 1.7.0 DM-2 (dark mode, stage 2) — dark palette, active only under <html data-theme="dark">.
 *
 * Verifies the DM-2 block appended to public/assets/app.css against the approved technical plan (Revision 6,
 * Appendix A and sections 8.3, 8.5 and 9.1):
 *  1. one block, the last thing in the file: it runs from its BEGIN marker to the end of the file (no END marker,
 *     because v127pl2_customers_columns_test requires app.css to end with "}"), and ends with its @media print group;
 *  2. app.css without the block is byte-identical to the approved DM-1 app.css (light theme untouched);
 *  3. every rule starts with :root[data-theme="dark"], no !important; the only at-rules are the @media print group and,
 *     right after it and closing the file, the approved narrow-screen print group (mobile search placeholder);
 *  4. the dark :root rule holds exactly the approved variables and values (literal, no var());
 *  5. every colour variable is either declared or on the "unchanged by decision" list (disjoint, complete);
 *  6. derived light variables (var(--y) with --y redefined) are declared too;
 *  7. scoped restores, 8. paper restore (light values computed here), 9. the four approved non-variable declarations;
 * 10. pinned literals present, legacy purples absent; 11. WCAG contrast of the design pairs from the block's values;
 * 12. the print restoration mirrors the dark rule with light values (+ color-scheme:light) and covers every scoped
 *     restore whose value differs from the light value;
 * 13. narrow-screen print (approved by Felipe during implementation): @media print and (max-width:760px) restores the
 *     mobile search placeholder to its light token, mirroring the light rule
 *     @media(max-width:760px){.global-search input::placeholder{color:var(--slate-text-afc0d0)}}.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$failures = 0;
function dm2_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

// 2026-12-07 (2.4.0 review L4/L5): re-pinned after adding three colourless rules before the DM-2 marker
// (.status-pill nowrap, .loading-refresh-actions wrap); the DM-2 block itself is unchanged.
// 2026-12-01 (2.2.0 planned transport fields): re-pinned after adding three colourless rules before the DM-2 marker
// and the 7/8-column #loading-table widths (Planned pickup column) -- the dark-theme block itself is unchanged.
// 2026-11-29 (2.1.2 UI/UX audit fix): re-pinned after adding .carrier-address{display:block} to app.css
// before the DM-2 marker (Carriers list address-on-own-line fix) -- a colourless layout fix, not a
// dark-theme change. See the matching comment in app.css and the DM-1 test.
// 2026-11-28 (v2.0.0 UI redesign, 6th re-pin): re-pinned after the UI/UX re-audit fixes -- adding
// .searchbar.history-filters to the existing max-width:899px filter-bar media group, adding
// summary:focus-visible to the shared focus-ring rule, adding .topbar-theme/.topbar-theme .theme-option
// colours inside the max-width:760px navy mobile-topbar block, and adding min-height:36px to
// .row-menu>summary -- all before the DM-2 marker, all colourless-or-literal-preserving layout/
// accessibility fixes, not a dark-theme change. See the matching comment in app.css and the DM-1 test.
// 2026-11-28 (v2.0.0 UI redesign, 5th re-pin): re-pinned after making .topbar-theme .theme-option icon-only
// and adding the compact square sizing for .sideuser-pw/.sideuser .logout-button to app.css before the DM-2
// block -- a colourless layout change only, so the dark-theme block itself is unchanged, but the light-theme
// prefix byte content grew.
// 2026-11-28 (v2.0.0 UI redesign, 4th re-pin): re-pinned after adding .global-search-recent to app.css
// before the DM-2 block -- reuses existing light-theme variables only, so the dark-theme block itself is
// unchanged, but the light-theme prefix byte content grew.
// 2026-11-28 (v2.0.0 UI redesign, 3rd re-pin): re-pinned after adding .history-event/.history-cat-*/
// .history-cat-icon and .history-hide-session-check to app.css before the DM-2 block -- reuses existing
// light-theme variables only, so the dark-theme block itself is unchanged, but the light-theme prefix
// byte content grew.
// 2026-11-28 (v2.0.0 UI redesign, 2nd re-pin): re-pinned after adding .row-menu/.row-menu-dropdown and
// .import-export-menu/.import-export-dropdown to app.css before the DM-2 block -- reuses existing light-theme
// variables only, so the dark-theme block itself is unchanged, but the light-theme prefix byte content grew.
// 2026-11-28 (v2.0.0 UI redesign): re-pinned after adding .topbar-theme/.topbar-theme .theme-option and
// .admin-breadcrumb/.admin-fnctrl-tabs to app.css before the DM-2 block -- reuses existing light-theme
// variables only, so the dark-theme block itself is unchanged, but the light-theme prefix byte content grew.
// 2026-11-25: re-pinned after adding .theme-switch/.theme-option to app.css before the DM-2 block (dark-mode toggle
// control for settings.php) -- it reuses existing light-theme variables only, so the dark-theme block itself is
// unchanged, but the light-theme prefix byte content grew.
// 2026-11-24 (post-release review): re-pinned after adding .loading-batch-select to app.css -- a colourless layout
// fix before the DM-2 block, not a dark-theme change. See the matching comment in app.css. (Also re-pinned earlier
// the same day after adding .loading-batch-bar/.is-empty.)
// 2026-11-28 (repository cleanup, Phase 3): re-pinned after removing two confirmed-unused, colourless selectors
// (.field-label, .loading-scan-link) from app.css before the DM-2 block -- the dark-theme block itself is
// unchanged; only the light-theme prefix byte content shrank.
// 2026-12-03 (2.2.3 audit fixes): re-pinned after the colourless layout rules listed in v170_dm1_theme_tokens_test.php.
// 2026-12-04 (2.3.0 layout): re-pinned after the layout rules listed in v170_dm1_theme_tokens_test.php (no dark-theme change).
// 2026-12-07 (2.4.1): re-pinned after the short-table rule listed in v170_dm1_theme_tokens_test.php (no dark-theme change).
// 2026-12-07 (2.5.0): re-pinned after the .customer-match block before the DM-2 marker (no dark-theme change)
// 2026-12-07 (2.6.0, DC-06): re-pinned after removing 60 unused rules and the two tokens only they used
// (--slate-border-d8dee5, --surface-border-edf0f3) from app.css.
// 2026-12-10 (2.12.0, UX-01/UX-01B): re-pinned after the Outbound loading workflow rules before the DM-2 marker
// (no dark-theme change: every colour is an existing DM-1 token with its DM-2 value).
const DM2_DM1_APP_CSS_SHA256 = 'cb091762bd6076f5b1f3d89d29864848506eab79c55e1c2e2bc2ddfb1550c3d5';
const DM2_BEGIN = '/* 1.7.0 DM-2 dark theme: BEGIN.';
const DM2_ROOT = ':root[data-theme="dark"]';
const DM2_PAPER = ':root[data-theme="dark"] :is(.live-label,.cmr-preview-paper,.totp-qr)';
const DM2_BASE_COLOUR_VARS = [
    '--accent', '--bg', '--surface', '--surface-2', '--line', '--ink', '--muted', '--muted-strong', '--sidebar',
    '--side-ink', '--shadow', '--brand-navy', '--brand-teal', '--brand-teal-dark', '--brand-mint', '--brand-mint-bright',
    '--brand-cloud',
];
const DM2_SCOPED = [
    [':root[data-theme="dark"] :is(.sidebar,.topbar,.setup-steps li.current)', '--brand-navy', '#14263D'],
    [':root[data-theme="dark"] :is(.login-brand-divider)', '--brand-navy', '#2A3A4E'],
    [':root[data-theme="dark"] :is(.btn-primary,.primary,.avatar,.preview-tab.active)', '--accent', '#087F8C'],
    [':root[data-theme="dark"] :is(button.primary,.btn.primary,.primary)', '--brand-teal-dark', '#066A75'],
    [':root[data-theme="dark"] :is(.chart-data>summary)', '--brand-teal', '#4CC4CD'],
];
const DM2_NON_VARIABLE = [
    [':root[data-theme="dark"]', 'color-scheme', 'dark'],
    [DM2_PAPER, 'color-scheme', 'light'],
    [':root[data-theme="dark"] :is(.admin-dialog,.confirm-dialog)', 'background-color', 'var(--surface)'],
    [':root[data-theme="dark"] ::placeholder', 'color', 'var(--muted)'],
];
const DM2_PINNED = [
    '.dashboard-kpis>.stat:focus-visible{outline:3px solid #087F8C',
    '.verification-status-ok .status-dot{background:#16A34A',
];
const DM2_FORBIDDEN = ['#6d28d9', '#6857d9', '#a78bfa', '#c4b5fd', '#f5f3ff'];
const DM2_PRINT_MOBILE_MEDIA = '@media print and (max-width:760px)';
const DM2_PRINT_MOBILE_SEL = ':root[data-theme="dark"] :is(.global-search input)';

/** Approved dark values: technical plan Revision 6, Appendix A ("declared" rows). */
const DM2_APPROVED = [
    '--accent' => '#4CC4CD',
    '--accent-bg-e6f4f2' => '#10343A',
    '--accent-border-066a75' => '#4CC4CD',
    '--accent-border-087f8c' => '#2BB3BE',
    '--accent-border-b7dcd8' => '#1E5A61',
    '--accent-control-066a75' => '#3DB7C1',
    '--accent-text-075e66' => '#7FD8DE',
    '--accent-text-087f8c' => '#4CC4CD',
    '--bg' => '#0B121B',
    '--brand-cloud' => '#0B121B',
    '--brand-navy' => '#E6EDF4',
    '--brand-teal-dark' => '#5CCAD2',
    '--danger-bg-fde2e1' => '#3A1518',
    '--danger-bg-fee2e2' => '#3A1518',
    '--danger-border-b42318' => '#F87171',
    '--danger-border-fecaca' => '#7F2A2A',
    '--danger-shadow-b42318' => '#F87171',
    '--danger-text-991b1b' => '#FCA5A5',
    '--danger-text-9b1c17' => '#FCA5A5',
    '--danger-text-b42318' => '#F89A9A',
    '--danger-text-b42318-uc' => '#F89A9A',
    '--danger-text-b91c1c' => '#F89A9A',
    '--info-bg-e8efff' => '#1A2547',
    '--info-text-20153b' => '#E6EDF4',
    '--info-text-5946c8' => '#B3A6F5',
    '--ink' => '#E6EDF4',
    '--line' => '#2A3A4E',
    '--muted' => '#A3B3C4',
    '--muted-strong' => '#B8C5D2',
    '--navy-bg-14263d' => '#7C93AD',
    '--navy-icon-14263d' => '#7C93AD',
    '--navy-text-14263d' => '#E6EDF4',
    '--navy-text-172033' => '#E6EDF4',
    '--navy-text-1d2939' => '#E6EDF4',
    '--neutral-bg-343b42' => '#2A3A4E',
    '--neutral-bg-e5e8ed' => '#1D2A3B',
    '--neutral-bg-e7e5e4' => '#243244',
    '--neutral-border-d6d3d1' => '#62758B',
    '--neutral-border-ddd' => '#2A3A4E',
    '--neutral-border-e1e5eb' => '#2A3A4E',
    '--neutral-border-e5e7eb' => '#2A3A4E',
    '--neutral-border-e7e5e4' => '#2A3A4E',
    '--neutral-border-e7eaf0' => '#2A3A4E',
    '--neutral-control-9aa3af' => '#5B6B7D',
    '--neutral-control-9ca3af' => '#5B6B7D',
    '--neutral-text-222' => '#E6EDF4',
    '--neutral-text-57534e' => '#C3CEDA',
    '--neutral-text-737b88' => '#A3B3C4',
    '--neutral-text-78716c' => '#A3B3C4',
    '--neutral-text-a8a29e' => '#8494A6',
    '--neutral-text-b8b8c0' => '#8494A6',
    '--ok-bg-dcf5e8' => '#12301F',
    '--ok-bg-dcfce7' => '#12301F',
    '--ok-bg-e3f4ea' => '#12301F',
    '--ok-bg-e5f4ea' => '#12301F',
    '--ok-bg-e7f6ee' => '#12301F',
    '--ok-bg-e8f7ef' => '#11281B',
    '--ok-bg-f1fbf5' => '#11261A',
    '--ok-border-7ccb9e' => '#2F6B47',
    '--ok-text-0b5d32' => '#86E0A8',
    '--ok-text-15803d' => '#86E0A8',
    '--ok-text-166534' => '#86E0A8',
    '--ok-text-16794b' => '#86E0A8',
    '--ok-text-17633d' => '#86E0A8',
    '--ok-text-176b37' => '#86E0A8',
    '--ok-text-1f7a46' => '#86E0A8',
    '--overlay-bg-00000010' => '#ffffff14',
    '--overlay-bg-10182788' => '#000000b3',
    '--overlay-bg-11182788' => '#000000b3',
    '--overlay-bg-11182799' => '#000000bf',
    '--overlay-bg-14263d80' => '#000000b3',
    '--overlay-shadow-0000000a' => '#00000033',
    '--overlay-shadow-0002' => '#00000080',
    '--overlay-shadow-0003' => '#00000099',
    '--overlay-shadow-0004' => '#000000a6',
    '--overlay-shadow-0005' => '#000000b3',
    '--overlay-shadow-14263d33' => '#00000080',
    '--overlay-shadow-17203340' => '#00000080',
    '--overlay-shadow-1c191714' => '#00000066',
    '--shadow' => '0 2px 12px #00000059',
    '--sidebar' => '#14263D',
    '--sidebar-text-596c7f' => '#A3B3C4',
    '--slate-bg-9aa5b1' => '#7D8FA3',
    '--slate-border-8794a2' => '#62758B',
    '--slate-border-8a97a5' => '#62758B',
    '--slate-border-d8dde3' => '#2A3A4E',
    '--slate-border-d9e0e6' => '#2A3A4E',
    '--slate-border-d9e1e8' => '#2A3A4E',
    '--slate-border-dce1e7' => '#2A3A4E',
    '--slate-border-dfe5ec' => '#2A3A4E',
    '--slate-border-e1e5e9' => '#2A3A4E',
    '--slate-text-234f9b' => '#A9C1F5',
    '--slate-text-46586a' => '#B8C5D2',
    '--slate-text-586273' => '#A3B3C4',
    '--slate-text-5b6775' => '#A3B3C4',
    '--slate-text-64748b' => '#A3B3C4',
    '--slate-text-667085' => '#A3B3C4',
    '--surface' => '#121C28',
    '--surface-2' => '#182434',
    '--surface-bg-eef0f3' => '#1D2A3B',
    '--surface-bg-eef2f5' => '#1D2A3B',
    '--surface-bg-eef2f6' => '#1D2A3B',
    '--surface-bg-f1f3f5' => '#182434',
    '--surface-bg-f2f4f6' => '#22324A',
    '--surface-bg-f3f4f6' => '#22324A',
    '--surface-bg-f4f5f8' => '#182434',
    '--surface-bg-f6f8fa' => '#182434',
    '--surface-bg-f8fafc' => '#182434',
    '--surface-bg-fafaf9' => '#152030',
    '--surface-bg-fef2f2' => '#2A1618',
    '--surface-bg-fff' => '#121C28',
    '--surface-bg-white' => '#121C28',
    '--warn-bg-fef3c7' => '#3A2E0F',
    '--warn-bg-fff0df' => '#3A2A12',
    '--warn-bg-fff4cc' => '#3A3010',
    '--warn-bg-fff4cc-uc' => '#3A3010',
    '--warn-bg-fff4d6' => '#3A2E0F',
    '--warn-text-6b4b00' => '#F5D27A',
    '--warn-text-7a5200' => '#F5C46B',
    '--warn-text-854d0e' => '#F5C46B',
    '--warn-text-8a4a00' => '#F5C46B',
    '--warn-text-a16207' => '#F5C46B',
    '--warn-text-b45309' => '#FDBA74',
];

/** Unchanged by decision (not declared in the block), with the approved reason. */
const DM2_UNCHANGED = [
    '--accent-bg-066a75' => 'brand teal fill with white text (4.75:1 on #087F8C; 6.31:1 on #066A75)',
    '--accent-bg-087f8c' => 'brand teal fill with white text (4.75:1 on #087F8C; 6.31:1 on #066A75)',
    '--accent-border-22ccaa' => 'brand mint: focus and accent, ≥3:1 in dark',
    '--accent-border-35b8ad' => 'brand mint: focus and accent, ≥3:1 in dark',
    '--accent-icon-087f8c' => '"loaded" chart bar: 3.62:1 on D1 (≥3:1 graphic)',
    '--brand-mint' => 'brand mint: focus and accent, ≥3:1 in dark',
    '--brand-mint-bright' => 'brand mint: focus and accent, ≥3:1 in dark',
    '--brand-teal' => 'brand teal fill with white text (4.75:1 on #087F8C; 6.31:1 on #066A75)',
    '--danger-bg-991b1b' => 'solid danger button with white text',
    '--danger-bg-b91c1c' => 'solid danger button with white text',
    '--danger-bg-d83b3b' => 'non-text indicator: ≥3:1 on dark surfaces (measured)',
    '--danger-bg-dc2626' => 'non-text indicator: ≥3:1 on dark surfaces (measured)',
    '--danger-bg-rgba-220-38-38-92' => 'full-screen pallet scan flash with white text',
    '--danger-border-b91c1c' => 'solid danger button with white text',
    '--info-bg-20153b' => 'dark session warning with white text',
    '--logo-chip-bg-fff' => 'white chip behind the sidebar logo',
    '--mobilebar-border-ffffff24' => 'mobile top bar stays navy',
    '--mobilebar-text-fff' => 'mobile top bar stays navy',
    '--navy-bg-12324f' => 'unused fallback; valid dark fill',
    '--neutral-bg-000' => 'camera video background',
    '--ok-bg-1f9d55' => 'non-text indicator: ≥3:1 on dark surfaces (measured)',
    '--ok-bg-rgba-22-163-74-88' => 'full-screen pallet scan flash with white text',
    '--ok-shadow-16a34a33' => 'non-text indicator: ≥3:1 on dark surfaces (measured)',
    '--side-ink' => 'sidebar stays brand navy in both themes',
    '--sidebar-bg-ffffff12' => 'sidebar stays brand navy in both themes',
    '--sidebar-bg-ffffff14' => 'sidebar stays brand navy in both themes',
    '--sidebar-bg-ffffff15' => 'sidebar stays brand navy in both themes',
    '--sidebar-bg-ffffff1a' => 'sidebar stays brand navy in both themes',
    '--sidebar-border-22ccaa' => 'sidebar stays brand navy in both themes',
    '--sidebar-border-ffffff20' => 'sidebar stays brand navy in both themes',
    '--sidebar-shadow-22ccaa' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-8fa0b2' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-9fb0c1' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-a8a29e' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-afc0cf' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-d5dee7' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-d6d3d1' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-ddd' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-fff' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-ffffff' => 'sidebar stays brand navy in both themes',
    '--sidebar-text-white' => 'sidebar stays brand navy in both themes',
    '--slate-text-afc0d0' => 'mobile top bar stays navy',
    '--slate-text-dce5ed' => 'mobile top bar stays navy',
    '--surface-text-fff' => 'white text on solid fills',
    '--warn-bg-d97706' => 'non-text indicator: ≥3:1 on dark surfaces (measured)',
    '--warn-bg-e99a22' => 'non-text indicator: ≥3:1 on dark surfaces (measured)',
    '--warn-bg-rgba-217-119-6-9' => 'full-screen pallet scan flash with white text',
];

/** Design pairs [label, foreground, background, minimum]: '--x' = effective dark value, 'scoped:--x' = scoped restore. */
const DM2_PAIRS = [
    ['Primary text', '--ink', '--bg', 4.5],
    ['Primary text', '--ink', '--surface', 4.5],
    ['Primary text', '--ink', '--surface-2', 4.5],
    ['Primary text', '--ink', '--surface-bg-eef2f5', 4.5],
    ['Primary text', '--ink', '--surface-bg-f3f4f6', 4.5],
    ['Secondary text', '--muted', '--bg', 4.5],
    ['Secondary text', '--muted', '--surface', 4.5],
    ['Secondary text', '--muted', '--surface-2', 4.5],
    ['Secondary text', '--muted', '--surface-bg-eef2f5', 4.5],
    ['Strong secondary text', '--muted-strong', '--bg', 4.5],
    ['Strong secondary text', '--muted-strong', '--surface', 4.5],
    ['Strong secondary text', '--muted-strong', '--surface-2', 4.5],
    ['Strong secondary text', '--muted-strong', '--surface-bg-eef2f5', 4.5],
    ['Incidental text / separator', '--neutral-text-a8a29e', '--surface', 3],
    ['Incidental text / separator', '--neutral-text-a8a29e', '--surface-2', 3],
    ['Link', '--brand-teal-dark', '--bg', 4.5],
    ['Link', '--brand-teal-dark', '--surface', 4.5],
    ['Link', '--brand-teal-dark', '--surface-2', 4.5],
    ['Teal text / active tab', '--accent', '--bg', 4.5],
    ['Teal text / active tab', '--accent', '--surface', 4.5],
    ['Teal text / active tab', '--accent', '--surface-2', 4.5],
    ['Teal text / active tab', '--accent', '--surface-bg-eef2f5', 4.5],
    ['Primary button: white on teal fill', '--surface-text-fff', 'scoped:--accent', 4.5],
    ['Primary button hover', '--surface-text-fff', 'scoped:--brand-teal-dark', 4.5],
    ['Danger button', '--surface-text-fff', '--danger-bg-b91c1c', 4.5],
    ['Danger button', '--surface-text-fff', '--danger-bg-991b1b', 4.5],
    ['Teal text on tint', '--accent-text-075e66', '--accent-bg-e6f4f2', 4.5],
    ['Success alert', '--ok-text-166534', '--ok-bg-dcfce7', 4.5],
    ['Success alert', '--ok-text-166534', '--ok-bg-e8f7ef', 4.5],
    ['Warning alert', '--warn-text-854d0e', '--warn-bg-fef3c7', 4.5],
    ['Warning alert', '--warn-text-854d0e', '--warn-bg-fff0df', 4.5],
    ['Differing field', '--warn-text-6b4b00', '--warn-bg-fff4cc', 4.5],
    ['Error alert', '--danger-text-991b1b', '--danger-bg-fee2e2', 4.5],
    ['Error text on surface', '--danger-text-b91c1c', '--surface', 4.5],
    ['Error text on surface', '--danger-text-b91c1c', '--surface-2', 4.5],
    ['Info', '--slate-text-234f9b', '--info-bg-e8efff', 4.5],
    ['Neutral pill', '--neutral-text-57534e', '--neutral-bg-e7e5e4', 4.5],
    ['Session warning', '--surface-text-fff', '--info-bg-20153b', 4.5],
    ['Field border', '--neutral-border-d6d3d1', '--surface', 3],
    ['Field border', '--neutral-border-d6d3d1', '--bg', 3],
    ['Mint focus ring', '--brand-mint', '--bg', 3],
    ['Mint focus ring', '--brand-mint', '--surface', 3],
    ['Mint focus ring', '--brand-mint', '--surface-2', 3],
    ['Teal field focus ring', '--accent-border-087f8c', '--surface', 3],
    ['Teal field focus ring', '--accent-border-087f8c', '--surface-2', 3],
    ['KPI focus literal (pinned)', '#087F8C', '--bg', 3],
    ['KPI focus literal (pinned)', '#087F8C', '--surface', 3],
    ['Green status dot literal (pinned)', '#16A34A', '--surface', 3],
    ['Green status dot literal (pinned)', '#16A34A', '--surface-2', 3],
    ['Red status dot', '--danger-bg-dc2626', '--surface', 3],
    ['Red status dot', '--danger-bg-dc2626', '--surface-2', 3],
    ['Amber status dot', '--warn-bg-d97706', '--surface', 3],
    ['Amber status dot', '--warn-bg-d97706', '--surface-2', 3],
    ['Invalid field border', '--danger-border-b42318', '--surface', 3],
    ['Chart bar "created"', '--navy-icon-14263d', '--surface', 3],
    ['Chart bar "loaded"', '--accent-icon-087f8c', '--surface', 3],
    ['Sidebar text', '--sidebar-text-d5dee7', '--sidebar', 4.5],
    ['Sidebar section', '--sidebar-text-9fb0c1', '--sidebar', 4.5],
];

/** @return list<array{media:string, sel:string, decls:list<array{0:string,1:string}>}> */
function dm2_parse_rules(string $css, string $media = ''): array
{
    $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
    $rules = [];
    $n = strlen($css);
    $i = 0;
    while ($i < $n) {
        $open = src_pos($css, '{', $i);
        if ($open === false) {
            break;
        }
        $sel = trim(substr($css, $i, $open - $i));
        $depth = 0;
        for ($j = $open; $j < $n; $j++) {
            if ($css[$j] === '{') {
                $depth++;
            } elseif ($css[$j] === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
        }
        $body = substr($css, $open + 1, $j - $open - 1);
        if (str_starts_with($sel, '@')) {
            foreach (dm2_parse_rules($body, $sel) as $r) {
                $rules[] = $r;
            }
        } else {
            $decls = [];
            foreach (explode(';', $body) as $d) {
                if (trim($d) === '') {
                    continue;
                }
                $parts = explode(':', $d, 2);
                $decls[] = [trim($parts[0]), trim($parts[1] ?? '')];
            }
            $rules[] = ['media' => $media, 'sel' => $sel, 'decls' => $decls];
        }
        $i = $j + 1;
    }
    return $rules;
}

/** @return array{0:float,1:float,2:float,3:float}|null */
function dm2_rgb(string $c): ?array
{
    if (preg_match('/^#([0-9a-fA-F]{3,8})$/', trim($c), $m) !== 1) {
        return null;
    }
    $h = $m[1];
    if (strlen($h) === 3 || strlen($h) === 4) {
        $h = implode('', array_map(static fn (string $x): string => $x . $x, str_split($h)));
    }
    if (strlen($h) !== 6 && strlen($h) !== 8) {
        return null;
    }
    return [(float)hexdec(substr($h, 0, 2)), (float)hexdec(substr($h, 2, 2)), (float)hexdec(substr($h, 4, 2)), strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0];
}

/** @param array{0:float,1:float,2:float,3:float} $c */
function dm2_lum(array $c): float
{
    $v = array_map(static function (float $x): float {
        $x /= 255;
        return $x <= 0.04045 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4;
    }, [$c[0], $c[1], $c[2]]);
    return 0.2126 * $v[0] + 0.7152 * $v[1] + 0.0722 * $v[2];
}

$css = (string)file_get_contents($root . '/public/assets/app.css');

// ---- 1. one block, last in the file (BEGIN marker to end of file; the file ends with "}")
$at = src_pos($css, DM2_BEGIN);
dm2_check('exactly one DM-2 block, from its BEGIN marker to the end of app.css, and the file ends with "}"', $at !== false && src_count($css, DM2_BEGIN) === 1 && !str_contains($css, '1.7.0 DM-2 dark theme: END') && str_ends_with(rtrim($css), '}'));
$light = $at === false ? $css : substr($css, 0, $at);
$block = $at === false ? '' : substr($css, $at);

// ---- 2. light theme untouched
dm2_check('app.css without the DM-2 block is byte-identical to the approved DM-1 app.css (SHA-256)', hash('sha256', $light) === DM2_DM1_APP_CSS_SHA256, hash('sha256', $light));

// ---- light :root values (resolved), as the light theme defines them
$lightRaw = [];
foreach (dm2_parse_rules($light) as $r) {
    if ($r['media'] === '' && $r['sel'] === ':root') {
        foreach ($r['decls'] as [$p, $v]) {
            if (str_starts_with($p, '--')) {
                $lightRaw[$p] = $v;
            }
        }
    }
}
$resolve = static function (string $v, int $depth = 0) use (&$resolve, $lightRaw): string {
    if ($depth < 10 && preg_match('/^var\((--[\w-]+)\)$/', $v, $m) === 1 && isset($lightRaw[$m[1]])) {
        return $resolve($lightRaw[$m[1]], $depth + 1);
    }
    return $v;
};
$lightVal = [];
foreach ($lightRaw as $k => $v) {
    $lightVal[$k] = $resolve($v);
}
preg_match('#/\* 1\.7\.0 DM-1 colour tokens: BEGIN\..*?/\* 1\.7\.0 DM-1 colour tokens: END \*/#s', $light, $dm1);
preg_match_all('/^ (--[a-z0-9-]+):/m', $dm1[0] ?? '', $dm1Tokens);
$universe = array_values(array_unique(array_merge(DM2_BASE_COLOUR_VARS, $dm1Tokens[1])));

// ---- 3. structure
$rules = dm2_parse_rules($block);
$selectorsOk = $rules !== [];
foreach ($rules as $r) {
    $selectorsOk = $selectorsOk && str_starts_with($r['sel'], DM2_ROOT);
}
dm2_check('every rule in the block starts with :root[data-theme="dark"] (nothing applies without the attribute)', $selectorsOk);
dm2_check('no !important in the DM-2 block', !str_contains($block, '!important'));
$stripped = (string)preg_replace('#/\*.*?\*/#s', '', $block);
preg_match_all('/@[a-z-]+[^{]*\{/', $stripped, $ats);
/** Index just after the group that opens at $from (brace matching), or -1. */
$groupEnd = static function (string $text, int $from): int {
    $depth = 0;
    for ($j = $from; $j < strlen($text); $j++) {
        if ($text[$j] === '{') {
            $depth++;
        } elseif ($text[$j] === '}' && --$depth === 0) {
            return $j + 1;
        }
    }
    return -1;
};
$printAt = src_pos($stripped, '@media print{');
$printGroupsLast = false;
if ($printAt !== false && ($e1 = $groupEnd($stripped, $printAt)) > 0) {
    $after = ltrim(substr($stripped, $e1));
    if (str_starts_with($after, DM2_PRINT_MOBILE_MEDIA . '{') && ($e2 = $groupEnd($after, 0)) > 0) {
        $printGroupsLast = trim(substr($after, $e2)) === '';
    }
}
dm2_check('the only at-rules are the "@media print" group followed by the narrow-screen print group, closing the block', count($ats[0]) === 2 && $ats[0][0] === '@media print{' && $ats[0][1] === DM2_PRINT_MOBILE_MEDIA . '{' && $printGroupsLast, implode(' ', $ats[0]));
$screen = array_values(array_filter($rules, static fn (array $r): bool => $r['media'] === ''));
$print = array_values(array_filter($rules, static fn (array $r): bool => $r['media'] === '@media print'));

// ---- 4. dark :root rule
$darkRoot = null;
$unexpected = [];
$scopedFound = [];
$nonVariable = [];
$paperVars = null;
$dupes = [];
foreach ($screen as $r) {
    $names = array_map(static fn (array $d): string => $d[0], $r['decls']);
    if (count($names) !== count(array_unique($names))) {
        $dupes[] = $r['sel'];
    }
    $vars = [];
    foreach ($r['decls'] as [$p, $v]) {
        if (str_starts_with($p, '--')) {
            $vars[$p] = $v;
        } else {
            $nonVariable[] = [$r['sel'], $p, $v];
        }
    }
    if ($vars === []) {
        continue;
    }
    if ($r['sel'] === DM2_ROOT) {
        if ($darkRoot !== null) {
            $unexpected[] = 'second dark :root variable rule';
        }
        $darkRoot = $vars;
    } elseif ($r['sel'] === DM2_PAPER) {
        $paperVars = $vars;
    } else {
        foreach ($vars as $k => $v) {
            $scopedFound[] = [$r['sel'], $k, $v];
        }
    }
}
dm2_check('no duplicate declaration inside a rule', $dupes === [], implode(' | ', $dupes));
$darkRoot ??= [];
$approved = DM2_APPROVED;
ksort($approved);
$got = $darkRoot;
ksort($got);
$diff = [];
foreach (array_unique(array_merge(array_keys($approved), array_keys($got))) as $k) {
    if (($approved[$k] ?? null) !== ($got[$k] ?? null)) {
        $diff[] = $k . ' approved=' . ($approved[$k] ?? '-') . ' block=' . ($got[$k] ?? '-');
    }
}
// DC-06 (2.6.0): 125 -> 123 and 172 -> 170 colour variables after removing the two tokens used only by removed rules
dm2_check('the dark :root rule declares exactly the 123 approved variables with the approved values (Appendix A)', count(DM2_APPROVED) === 123 && $diff === [], implode(' | ', array_slice($diff, 0, 6)));
$withVar = array_keys(array_filter($darkRoot, static fn (string $v): bool => src_has($v, 'var(')));
$unknown = array_diff(array_keys($darkRoot), array_keys($lightRaw));
dm2_check('dark :root values are literal (no var()) and every declared variable exists in the light :root', $withVar === [] && $unknown === [], implode(', ', array_merge($withVar, $unknown)));

// ---- 5. classification
$declared = array_keys(DM2_APPROVED);
$unchanged = array_keys(DM2_UNCHANGED);
$overlap = array_intersect($declared, $unchanged);
$missing = array_diff($universe, $declared, $unchanged);
$extra = array_diff(array_merge($declared, $unchanged), $universe);
dm2_check('complete classification: each of the ' . count($universe) . ' colour variables is declared or unchanged-by-decision (disjoint lists)', count($universe) === 170 && count($unchanged) === 47 && $overlap === [] && $missing === [] && $extra === [], 'overlap=' . implode(',', $overlap) . ' missing=' . implode(',', $missing) . ' extra=' . implode(',', $extra));
$reasonless = array_keys(array_filter(DM2_UNCHANGED, static fn (string $why): bool => trim($why) === ''));
dm2_check('every unchanged-by-decision variable has a recorded reason', $reasonless === [], implode(', ', $reasonless));

// ---- 6. derived variables
$derivedMissing = [];
foreach ($lightRaw as $k => $v) {
    if (preg_match('/^var\((--[\w-]+)\)$/', $v, $m) === 1 && isset($darkRoot[$m[1]]) && !isset($darkRoot[$k])) {
        $derivedMissing[] = $k . ' = ' . $v;
    }
}
dm2_check('derived variables: a light var(--y) whose --y is redefined is declared too (--sidebar, --ink, --bg)', $derivedMissing === [] && isset($darkRoot['--sidebar'], $darkRoot['--ink'], $darkRoot['--bg']), implode(' | ', $derivedMissing));

// ---- 7. scoped restores
$sortRows = static function (array $rows): array {
    $s = array_map(static fn (array $r): string => implode('|', $r), $rows);
    sort($s);
    return $s;
};
dm2_check('scoped restores are exactly the approved five', $sortRows($scopedFound) === $sortRows(DM2_SCOPED), implode(' ; ', array_diff($sortRows($scopedFound), $sortRows(DM2_SCOPED))));

// ---- 8. paper restore
$paperDiff = [];
foreach ($declared as $k) {
    if (($paperVars[$k] ?? null) !== ($lightVal[$k] ?? '?')) {
        $paperDiff[] = $k . '=' . ($paperVars[$k] ?? '-') . ' (light ' . ($lightVal[$k] ?? '?') . ')';
    }
}
$paperExtra = $paperVars === null ? [] : array_diff(array_keys($paperVars), $declared);
dm2_check('paper restore covers exactly .live-label, .cmr-preview-paper, .totp-qr with the light value of every declared variable', $paperVars !== null && $paperDiff === [] && $paperExtra === [], implode(' | ', array_slice(array_merge($paperDiff, $paperExtra), 0, 5)));

// ---- 9. non-variable declarations
dm2_check('screen non-variable declarations are exactly the four approved ones', $sortRows($nonVariable) === $sortRows(DM2_NON_VARIABLE), implode(' ; ', array_merge(array_diff($sortRows($nonVariable), $sortRows(DM2_NON_VARIABLE)), array_diff($sortRows(DM2_NON_VARIABLE), $sortRows($nonVariable)))));
dm2_check('no other screen rule in the block', $unexpected === [], implode(' | ', $unexpected));

// ---- 10. literals kept, legacy colours absent
$pinnedOk = true;
foreach (DM2_PINNED as $p) {
    $pinnedOk = $pinnedOk && src_has($light, $p);
}
dm2_check('the two literals pinned by old tests are unchanged (Option A)', $pinnedOk);
$forbidden = array_values(array_filter(DM2_FORBIDDEN, static fn (string $c): bool => src_has(strtolower($css), $c)));
dm2_check('no legacy purple forbidden by v126pl2 appears in app.css', $forbidden === [], implode(', ', $forbidden));

// ---- 11. contrast of the design pairs, computed from the block's own values
$scopedByVar = [];
foreach ($scopedFound as [$sel, $k, $v]) {
    $scopedByVar[$k] ??= $v;
}
$effective = static function (string $ref) use ($darkRoot, $lightVal, $scopedByVar): ?array {
    if (str_starts_with($ref, 'scoped:')) {
        return dm2_rgb($scopedByVar[substr($ref, 7)] ?? '');
    }
    if (str_starts_with($ref, '--')) {
        return dm2_rgb($darkRoot[$ref] ?? ($lightVal[$ref] ?? ''));
    }
    return dm2_rgb($ref);
};
$low = [];
foreach (DM2_PAIRS as [$label, $fgRef, $bgRef, $need]) {
    $fg = $effective($fgRef);
    $bg = $effective($bgRef);
    if ($fg === null || $bg === null) {
        $low[] = $label . ': unresolved ' . $fgRef . ' / ' . $bgRef;
        continue;
    }
    $a = $fg[3];
    $mix = [$fg[0] * $a + $bg[0] * (1 - $a), $fg[1] * $a + $bg[1] * (1 - $a), $fg[2] * $a + $bg[2] * (1 - $a), 1.0];
    $l1 = dm2_lum($mix);
    $l2 = dm2_lum($bg);
    $ratio = (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    if ($ratio + 1e-9 < $need) {
        $low[] = sprintf('%s: %s on %s = %.2f < %.1f', $label, $fgRef, $bgRef, $ratio, $need);
    }
}
dm2_check('WCAG contrast of the ' . count(DM2_PAIRS) . ' design pairs meets the minimum (4.5 text / 3 UI and graphics)', count(DM2_PAIRS) === 58 && $low === [], implode(' | ', $low));

// ---- 12. print restoration
$printRoot = null;
$printScoped = [];
$printOther = [];
foreach ($print as $r) {
    $vars = [];
    foreach ($r['decls'] as [$p, $v]) {
        if (str_starts_with($p, '--')) {
            $vars[$p] = $v;
        } elseif ($r['sel'] === DM2_ROOT && $p === 'color-scheme') {
            $vars['@color-scheme'] = $v;
        } else {
            $printOther[] = $r['sel'] . ' {' . $p . '}';
        }
    }
    if ($r['sel'] === DM2_ROOT) {
        $printRoot = $vars;
    } else {
        foreach ($vars as $k => $v) {
            $printScoped[] = [$r['sel'], $k, $v];
        }
    }
}
$printDiff = [];
foreach ($declared as $k) {
    if (($printRoot[$k] ?? null) !== ($lightVal[$k] ?? '?')) {
        $printDiff[] = $k . '=' . ($printRoot[$k] ?? '-') . ' (light ' . ($lightVal[$k] ?? '?') . ')';
    }
}
$printExtra = $printRoot === null ? [] : array_diff(array_keys($printRoot), $declared, ['@color-scheme']);
dm2_check('print: the @media print :root rule declares every dark variable at its light value, plus color-scheme:light, nothing else', $printRoot !== null && $printDiff === [] && $printExtra === [] && ($printRoot['@color-scheme'] ?? '') === 'light' && $printOther === [], implode(' | ', array_slice(array_merge($printDiff, $printExtra, $printOther), 0, 5)));
$expectedPrintScoped = [];
foreach ($scopedFound as [$sel, $k, $v]) {
    if ($v !== ($lightVal[$k] ?? null)) {
        $expectedPrintScoped[] = [$sel, $k, (string)($lightVal[$k] ?? '?')];
    }
}
$printMobile = array_values(array_filter($rules, static fn (array $r): bool => $r['media'] === DM2_PRINT_MOBILE_MEDIA));
dm2_check('print: every scoped restore with a dark-only value has a print line at its light value, and nothing more', $expectedPrintScoped !== [] && $sortRows($printScoped) === $sortRows($expectedPrintScoped), implode(' ; ', array_merge(array_diff($sortRows($printScoped), $sortRows($expectedPrintScoped)), array_diff($sortRows($expectedPrintScoped), $sortRows($printScoped)))));

// ---- 13. narrow-screen print: mobile search placeholder restored to its light token
$mirrored = false;
foreach (dm2_parse_rules($light) as $r) {
    if ($r['media'] === '@media(max-width:760px)' && $r['sel'] === '.global-search input::placeholder' && $r['decls'] === [['color', 'var(--slate-text-afc0d0)']]) {
        $mirrored = true;
    }
}
$expectedMobile = (string)($lightVal['--slate-text-afc0d0'] ?? '?');
dm2_check('narrow-screen print group: exactly one rule, ' . DM2_PRINT_MOBILE_SEL . ' {--muted: light --slate-text-afc0d0}, mirroring the light max-width:760px placeholder rule', $mirrored && count($printMobile) === 1 && $printMobile[0]['sel'] === DM2_PRINT_MOBILE_SEL && $printMobile[0]['decls'] === [['--muted', $expectedMobile]], json_encode($printMobile) . ' light token ' . $expectedMobile . ($mirrored ? '' : ' (light rule not found)'));

echo 'DM-2 dark theme: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
