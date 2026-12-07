<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.3.0: nothing on screen may appear in a language other than the selected one.
 *
 * Part 1 (real code, PT and NL catalogues): every History event type the code writes has a label, and every details
 * template the code writes (plus the legacy ones) is rebuilt in the selected language, so no English sentence is left.
 * Part 2 (static guard): user-visible messages must come from t(): no literal text in exceptions shown to users,
 * flash(), JSON "error" answers, exit(), or as a JavaScript fallback. The browser crawl in tests/browser/ checks the
 * rendered pages themselves in CI.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}

// ---- Part 1 -------------------------------------------------------------------------------------------
$GLOBALS['FN_LANG'] = 'pt';
function current_lang(): string
{
    return (string)$GLOBALS['FN_LANG'];
}
function t(string $key, array $vars = []): string
{
    $T = $GLOBALS['T'];
    $v = (string)($T[$key] ?? $key);
    foreach ($vars as $k => $x) {
        $v = str_replace('{' . $k . '}', (string)$x, $v);
    } return $v;
}
function qty_label(int $n): string
{
    return (string)$n;
}
function fmt_local(?string $s): string
{
    return (string)$s;
}
function format_weight(mixed $v): string
{
    return number_format((float)$v, 2, ',', '') . ' kg';
}
function app_relative_path_text(string $s): string
{
    return $s;
}
function ref_describe(array $s): string
{
    return t('ref_free');
}
require $root . '/app/core/history_text.php';

// event types written by the code
$code = '';
foreach (['app', 'public', 'bin'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && !src_has($f->getPathname(), '/Lib/')) {
            $code .= file_get_contents($f->getPathname()) . "\n";
        }
    }
}
preg_match_all("/add_history\(\s*[^,]+,\s*'([^']+)'/", $code, $m1);
preg_match_all("/login_security_history\(\s*\\\$[a-z]+\s*,\s*'([^']+)'/", $code, $m2);
preg_match_all("/audit_party_change\([^;]*?'((?:Customer|Carrier) [a-z ]+)'/", $code, $m3);
preg_match_all("/VALUES\(\?,UTC_TIMESTAMP\(\),\?,NULL,'([A-Za-z ]+)'/", $code, $m4);
$types = array_unique(array_merge($m1[1], $m2[1], $m3[1], $m4[1], ['Setup wizard completed', 'Setup wizard skipped', 'Session expired', 'Logout', 'Protected user added', 'Protected user removed', 'Cancelled', 'Cancelled After Loading', 'System update started', 'System update applied', 'System update failed', 'System update rolled back']));
$types = array_filter($types, static fn (string $e): bool => !str_ends_with($e, ' ')); // 'Setup wizard '.$how and 'System update '.$status are listed above
$missing = array_values(array_filter($types, static fn (string $e): bool => !isset(history_event_registry()[$e])));
check('every History event type written by the code has a label' . ($missing ? ': ' . implode(', ', $missing) : ''), $missing === []);

$english = require $root . '/lang/en.php';
foreach (['pt', 'nl'] as $lang) {
    $GLOBALS['FN_LANG'] = $lang;
    $GLOBALS['T'] = require $root . "/lang/$lang.php";
    $untranslated = [];
    foreach (array_keys(history_event_registry()) as $ev) {
        if ((history_event_label($ev) === $ev && !in_array($ev, ['Login', 'Logout'], true)) || history_event_label($ev) === '') {
            $untranslated[] = $ev;
        }
    } // Login/Logout are the usual words in Portuguese too
    check("$lang: every event label is translated" . ($untranslated ? ': ' . implode(', ', $untranslated) : ''), $untranslated === []);
    $samples = [
        ['CMR created', 'CMR created; 3 pallet records created'],
        ['CMR created', 'CMR created; 2 pallet records created; SH Manual Created: label lost'],
        ['Correction', 'Shipment corrected: Pallets: 2 → 3; Amazon shipment: no → yes; Planned driver: — → Jan de Vries; previous references preserved in history; pallet records reconciled.'],
        ['Planned transport updated', 'Planned transport updated (not printed; revision and CMR date kept): Planned pickup date: 2026-12-06 → 2026-12-05; Planned truck plate: — → AB-12-CD'],
        ['Loaded', 'Loading registered; actual time and recorded time stored; [responsibility:dock.op|recorded:admin]'],
        ['Loaded with unscanned pallets', 'Confirmed with 1 of 4 pallets scanned'],
        ['Loading scan cancelled', 'Scan session cancelled by admin'],
        ['Customer reused', 'Existing customer reused (#4)'],
        ['Customer reused', 'cliente existente reutilizado (#4)'],
        ['Customer created', 'customer #7; created automatically by SH NL2612-0005; changed: company, street, postcode_city, country, country_iso, vat_number, active'],
        ['Customer updated', 'customer #7; Customer updated (correção do SH NL2612-0005); changed: street'],
        ['Customer updated', 'customer #7; CSV import; changed: company'],
        ['Customer updated', 'customer #7; review item #12 suggestion accepted; changed: postcode_city'],
        ['Carrier updated', 'carrier #3; changed: phone, email'],
        ['Customer merged', 'customer #3 merged into customer #5; shipments relinked by customer_id only'],
        ['Customer merge target', 'target of merge from customer #3; shipments relinked: 4'],
        ['Customer undo', 'undo of history event #88 for customer #5'],
        ['Customer verification cleared', 'customer #5 unresolved postcode difference'],
        ['Customer verified', 'customer #5 verified by online services'],
        ['Customer address normalized', 'customer #5; automatic normalization'],
        ['Customer bulk verification', 'bulk OSM verification; applied'],
        ['Login', 'Successful login'], ['Logout', 'User logged out'], ['Session expired', 'Inactivity/absolute timeout'],
        ['Login blocked', 'IP/login threshold reached (5 failures in 15 minutes)'], ['Login blocked', 'IP threshold reached (20 failures in 15 minutes)'],
        ['Login blocked', 'Account threshold reached (50 failures in 15 minutes, across IPs -- possible distributed credential-stuffing attempt)'],
        ['Login refused', 'Admin 2FA required but 2FA keys are unavailable on this server'], ['2FA key unavailable', 'TOTP secret could not be decrypted on this server'],
        ['Password changed', 'Other sessions signed out'], ['Temporary password generated', 'Temporary password issued'],
        ['User profile updated', 'User ID 4'], ['User permissions changed', 'Permissions for joao'], ['User deleted', 'Anonymized user ID 4; original login joao'],
        ['Role permissions changed', 'Permissions changed for role supervisor'], ['Setup wizard completed', 'First-access wizard'],
        ['Settings changed', 'First-access wizard: sender'], ['Settings changed', 'First-access wizard: place of issue'], ['CMR calibration applied', 'two-point calibration'],
        ['Customers imported', 'CSV import summary'], ['Carriers imported', 'CSV import processed; individual carrier events recorded'],
        ['Installed', 'fnControl installed by bin/fncontrol-install.php'],
        ['2FA key missing', 'Restore storage/secrets/totp.key from the backup, or run php bin/fncontrol-2fa-reset.php <login> for each user'],
        ['2FA reset via CLI', '2FA reset via CLI for joao'], ['Security setting changed', 'admin_2fa_required'], ['Customer quality setting changed', 'customer_auto_reuse'],
        ['License installed', 'FN Solutions · Dispatch · cmr+labels · 5 users · until 2027-12-31'],
        ['Customer verification failed', 'OSM request failed; reason=timeout'],
        ['2FA locked', 'Too many wrong two-step verification codes'], ['Backup created', 'Encrypted backup created'], ['Backup downloaded', 'Backup downloaded'],
        ['Stale shipments cancelled', 'Stale shipment: pending for more than 30 days'],
    ];
    $left = [];
    foreach ($samples as [$ev, $d]) {
        $out = history_detail_text(['event_type' => $ev, 'details' => $d, 'new_value' => null]);
        // an English template phrase surviving in the output means it was not translated
        if ($out === $d || preg_match('/\b(created automatically|corrected|pallet records|reconciled|threshold|failures|signed out|Successful|logged out|Anonymized|Permissions|wizard|calibration|import summary|installed by|verified by|merged into|undo of|unresolved|normalization|scanned|cancelled by|reused|users · until|not printed|Planned|changed:)\b/', $out)) {
            $left[] = "$ev => $out";
        }
    }
    check("$lang: every details template is rebuilt in the selected language" . ($left ? ":\n  " . implode("\n  ", $left) : ''), $left === []);
    // user free text keeps the typed words, with a translated caption
    $reason = history_detail_text(['event_type' => 'Cancelled', 'details' => 'Customer cancelled the order']);
    check("$lang: a typed cancellation reason keeps the user's words with a translated caption", str_starts_with($reason, t('history_reason') . ': ') && str_ends_with($reason, 'Customer cancelled the order'));
    $vals = [history_value_text('active', 1), history_value_text('is_amazon', '0'), history_value_text('cmr_status', 'Printed'), history_value_text('loading_status', 'Pending')];
    $leftVals = array_values(array_intersect($vals, ['Active', 'No', 'Printed', 'Pending']));
    check("$lang: status and yes/no values are translated" . ($leftVals ? ': ' . implode(', ', $leftVals) : ''), $leftVals === []);
    $payload = history_payload_text(json_encode(['planned_driver_name' => 'Jan', 'cmr_status' => 'Printed', 'street' => 'Kade 1']), 'Correction');
    check("$lang: technical before/after values use translated field names and keep addresses hidden", !str_contains($payload, 'planned_driver_name') && !str_contains($payload, 'Kade 1') && src_has($payload, 'Jan'));
}

// ---- Part 2: static guard -----------------------------------------------------------------------------
$offences = [];
// internal or CLI-only messages that never reach a screen (logged, or printed by a server command)
$allowed = ['/app/core/install.php', '/app/core/sql_statements.php', '/app/core/scanning.php', '/app/core/totp.php', '/bin/'];
foreach (['app', 'public'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $p = $f->getPathname();
        if (!$f->isFile() || !str_ends_with($p, '.php') || src_has($p, '/Lib/')) {
            continue;
        }
        $rel = substr($p, strlen($root));
        $src = (string)file_get_contents($p);
        foreach (explode("\n", $src) as $i => $line) {
            $at = $rel . ':' . ($i + 1);
            $skip = false;
            foreach ($allowed as $a) {
                if (src_has($rel, $a)) {
                    $skip = true;
                }
            }
            if (!$skip && preg_match("/new RuntimeException\(\s*'[A-Za-z]/", $line)) {
                $offences[] = "$at literal RuntimeException message";
            }
            if (preg_match("/flash\('(ok|error|warn|info)',\s*['\"][A-Za-z]/", $line)) {
                $offences[] = "$at literal flash message";
            }
            if (preg_match("/'error'\s*=>\s*'[A-Za-z][^']* [^']*'/", $line)) {
                $offences[] = "$at literal JSON error";
            }
            if (!$skip && preg_match("/\bexit\(\s*'[A-Za-z][^']*[a-z] [a-z]/", $line) && !src_has($line, "PHP_SAPI")) {
                $offences[] = "$at literal exit() text";
            }
        }
    }
}
foreach (glob($root . '/public/assets/*.js') ?: [] as $js) {
    $src = (string)file_get_contents($js);
    if (preg_match_all("/\|\|\s*'([A-Z][a-z][^']*)'/", $src, $m)) {
        foreach ($m[1] as $lit) {
            $offences[] = basename($js) . " English fallback '$lit'";
        }
    }
}
check('user-visible messages come from the language files' . ($offences ? ":\n  " . implode("\n  ", $offences) : ''), $offences === []);

$render = (string)file_get_contents($root . '/app/core/render.php');
preg_match_all("/'(js_[a-z0-9_]+)'/", $render, $jsKeys);
$jsUsed = [];
foreach (glob($root . '/public/assets/*.js') ?: [] as $js) {
    preg_match_all("/fnI18n\('([a-z0-9_]+)'\)/", (string)file_get_contents($js), $m);
    $jsUsed = array_merge($jsUsed, $m[1]);
}
$notServed = array_values(array_diff(array_unique($jsUsed), $jsKeys[1]));
check('every text a script asks for is in the page catalogue' . ($notServed ? ': ' . implode(', ', $notServed) : ''), $notServed === []);

exit($fail ? 1 : 0);
