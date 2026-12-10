<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.11.x UI remediation (FNCTRL_UI_QUALITY_AUDIT UI-01..UI-29).
 *
 * Part 1 runs the real validate_shipment() / save_shipment() against the shared SQLite shim to check the per-field
 * validation messages (UI-11). Part 2 checks h_wbr() and the language files (UI-04 webhook labels, UI-13, UI-29).
 * Part 3 is static wiring of the CSS / view fixes that tests/v2111_ui_remediation_browser_test.py measures in
 * Chromium. Nothing here is MariaDB or a real HTTP request.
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

// Part 2a: language files. Every webhook event has a description in every language (UI-04: shipment.delivered and
// shipment.refused showed raw keys), and the new keys exist in all three files.
require_once $root . '/app/core/api.php';
$langs = [];
foreach (['en', 'pt', 'nl'] as $l) {
    $langs[$l] = require $root . "/lang/$l.php";
}
foreach (FN_WEBHOOK_EVENTS as $event) {
    $key = 'api_event_' . str_replace('shipment.', '', $event);
    foreach ($langs as $l => $T) {
        check("webhook event $event has a label in $l ($key)", isset($T[$key]) && is_string($T[$key]) && trim($T[$key]) !== '' && $T[$key] !== $key);
    }
}
foreach (['form_errors_heading', 'global_search_short', 'report_carrier_field'] as $key) {
    check("new key $key exists in en, pt and nl", isset($langs['en'][$key], $langs['pt'][$key], $langs['nl'][$key]));
}
check(
    'UI-13: the short search placeholder is shorter than the full one in every language',
    mb_strlen($langs['en']['global_search_short']) < mb_strlen($langs['en']['global_search'])
    && mb_strlen($langs['pt']['global_search_short']) < mb_strlen($langs['pt']['global_search'])
    && mb_strlen($langs['nl']['global_search_short']) < mb_strlen($langs['nl']['global_search'])
);
check('UI-29: the carrier-basis filter label is not its own first option', $langs['en']['report_carrier_field'] !== $langs['en']['report_carrier_field_loaded']);

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP v2111 functional part (pdo_sqlite not available)\n";
    exit($fail ? 1 : 0);
}
require $root . '/tests/_fn_shipment_sqlite_shim.php';
function current_user(): ?array
{
    return ['login' => 'joao', 'role' => 'operator'];
}
function db(): PDO
{
    return $GLOBALS['pdo'];
}
$T = $langs['en'];
require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
date_default_timezone_set('Europe/Amsterdam');
$GLOBALS['pdo'] = fn_build_test_db(true);
$GLOBALS['FN_LAST_CUSTOMER_CREATED'] = false;

// Part 2b: h_wbr() adds break opportunities after separators of identifiers, escapes first, never before the end.
check('h_wbr breaks a dotted login after each dot', h_wbr('warehouse.operator.nightshift') === 'warehouse.<wbr>operator.<wbr>nightshift');
check('h_wbr breaks an e-mail address after @ and dots', h_wbr('dispatch@example.com') === 'dispatch@<wbr>example.<wbr>com');
check('h_wbr escapes HTML before adding <wbr>', h_wbr('<b>a.b</b>') === '&lt;b&gt;a.<wbr>b&lt;/b&gt;');
check('h_wbr adds nothing after a trailing separator', h_wbr('abc.') === 'abc.');

// Part 1: UI-11 per-field validation messages.
$result = validate_shipment(['company' => '', 'street' => '', 'postcode_city' => '', 'country' => '', 'pallets' => '', 'ctn' => '', 'gross_kg' => '', 'crn' => [], 'po' => []]);
$fields = $result[5] ?? null;
check('validate_shipment() returns the per-field map as its 6th element', is_array($fields));
$fields = is_array($fields) ? $fields : [];
foreach (['company', 'street', 'postcode_city', 'country', 'pallets', 'ctn', 'gross_kg', 'crn[1]'] as $name) {
    check("empty New CMR marks field $name", isset($fields[$name]) && is_string($fields[$name]) && $fields[$name] !== '');
}
check('every field message is also in the ordered list', array_diff(array_values($fields), $result[0]) === []);
check('company message is the translated text', ($fields['company'] ?? '') === $T['err_company_required']);
$caught = null;
try {
    save_shipment(['company' => '', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [], 'po' => []]);
} catch (Throwable $e) {
    $caught = $e;
}
check('save_shipment() throws ShipmentValidationException', $caught instanceof ShipmentValidationException);
check('the exception message stays the joined text (API, logs)', $caught instanceof ShipmentValidationException && $caught->getMessage() === implode(' ', $caught->messages));
check('the exception carries the field map', $caught instanceof ShipmentValidationException && isset($caught->fields['company']));
check('a ShipmentValidationException is still shown to the user (RuntimeException)', $caught instanceof RuntimeException);

// Part 3: static wiring.
$css = (string)src_file("$root/public/assets/app.css");
$newView = (string)src_file("$root/app/views/new.php");
$newAction = (string)src_file("$root/app/actions/new.php");
$formJs = (string)src_file("$root/public/assets/shipment-form.js");
$appJs = (string)src_file("$root/public/assets/app.js");
$history = (string)src_file("$root/app/views/history.php");
$render = (string)src_file("$root/app/core/render.php");
$changelog = (string)src_file("$root/app/views/changelog.php");
$dm2 = strpos($css, '/* 1.7.0 DM-2 dark theme: BEGIN');
$light = $dm2 === false ? $css : substr($css, 0, $dm2);
check('UI-01: the New CMR view emits no nonced <style> element (refused when loaded as a fragment)', !src_has($newView, '<style nonce='));
check('UI-01: CMR field boxes travel in data-box and are applied through the CSSOM', src_has($newView, 'data-box="<?=h($box)?>"') && src_has($formJs, "el.dataset.box.split(' ')") && src_has($formJs, 'el.style.left'));
check('UI-03: history technical table has no fixed <colgroup> and is a focusable scroll region', !src_has($history, '<colgroup>') && src_has($history, 'tabindex="0" role="region"'));
check('UI-02/06: data tables size columns from content on wide screens', src_has($light, '.users-table,.customers-table,.carriers-table,.history-table,#loading-table{table-layout:auto}'));
check('UI-06: data table words wrap only at word boundaries', src_has($light, '#loading-table .loading-customer{overflow-wrap:break-word;word-break:normal}'));
check('UI-05/21/25: secondary tables stack into cards below 900px', src_has($light, '.stack-table tbody tr{display:grid') && src_count((string)src_file("$root/app/views/incoming-orders.php"), 'stack-table') === 2);
check('UI-05/25: every stacked table cell carries data-label', (function () use ($root): bool {
    foreach (['incoming-orders', 'shipment-templates', 'api-settings', 'password', 'system-update', 'update-database'] as $v) {
        if (!src_has((string)src_file("$root/app/views/$v.php"), 'stack-table') || !src_has((string)src_file("$root/app/views/$v.php"), 'data-label')) {
            return false;
        }
    }
    return true;
})());
check('UI-07: the label preview SH never breaks inside the number', src_has($light, '.label-v2-sh b{overflow-wrap:normal;word-break:normal}'));
check('UI-19: the label preview date stays whole', src_has($light, '.label-v2-bottom #preview-date{white-space:nowrap'));
check('UI-08: the import / export menu aligns to the button end when it would leave the screen', src_has($appJs, "panel.classList.add('align-end')") && src_has($light, '.import-export-dropdown.align-end{left:auto;right:0}'));
check('UI-09: the top bar mark is inline and its F follows the bar colour', src_has($render, 'function render_mobile_brand_mark()') && src_has($light, '.mobile-brand-f{fill:currentColor}'));
check('UI-10: the scan flash sits above the bottom navigation on phones', src_has($light, '.scan-viewport:has(video[hidden]) .scan-flash{bottom:calc(76px + env(safe-area-inset-bottom))}'));
check('UI-11: validation errors are listed and each field is marked', src_has($newAction, '$e instanceof ShipmentValidationException') && src_has($newView, 'form-error-summary') && src_has($formJs, "field.setAttribute('aria-invalid', 'true')"));
check('UI-12: Admin role header uses the darker text token', src_has($light, '.role-matrix thead .admin-role-col{color:var(--slate-text-586273)}'));
check('UI-13: phones get the short search placeholder', src_has($render, 'data-placeholder-short=') && src_has($appJs, 'search.dataset.placeholderShort'));
check('UI-15: filter controls share the standard height', src_has($light, '.searchbar select{height:var(--control-h,44px)'));
check('UI-17: pallets and quantity stay together; only the quantity text may wrap', src_has($light, '.shipment-qty-inline{flex-wrap:nowrap}.shipment-qty-inline>span:last-child{white-space:normal}'));
check('UI-20: the phone More sheet keeps the account part visible', src_has($light, '.mobile-more-sheet>.mobile-more-links{flex:1 1 auto'));
check('UI-26: copyright kept whole in every footer', src_has($render, '<span class="nowrap">© ') && src_has((string)src_file("$root/public/login.php"), '<span class="nowrap">© ') && src_has((string)src_file("$root/public/privacy.php"), '<span class="nowrap">© '));
check('UI-27: no "date not recorded" label on changelog cards', !src_has($changelog, "t('date_not_recorded')"));
check('UI-28: the New CMR preview landmark has its own name', src_has($newView, '<aside class="live-label preview-panel-wrap label-v2-preview" aria-label='));
check('UI-03 follow-up: shipment history on the shipment page stacks into cards on phones', src_has((string)src_file("$root/app/views/detail.php"), '<table class="grid detail-table stack-table">') && src_has((string)src_file("$root/app/views/detail.php"), 'data-label="<?=h(t(\'th_details\'))?>"'));
check('UI-14: the Analytics carrier filter gets a flex basis, not a grid track', src_has($light, '#reports-filterbar>label{flex:1 1 220px}'));
check('UI-25 follow-up: webhook event rows wrap their description on narrow screens', src_has($light, '.api-events{min-width:0}.api-events .dialog-check{flex-wrap:wrap;'));
check('no overflow:hidden added by the remediation blocks (outside the visually-hidden table header)', (function () use ($light): bool {
    $blocks = [];
    preg_match_all('#/\* 2\.11\.x UI remediation.*?(?=/\* |\z)#s', $light, $blocks);
    foreach ($blocks[0] as $b) {
        $b = str_replace('.stack-table thead{display:block;position:absolute;width:1px;height:1px;margin:-1px;padding:0;border:0;overflow:hidden;', '', $b);
        if (preg_match('/overflow(-x|-y)?:hidden/', $b)) {
            return false;
        }
    }
    return $blocks[0] !== [];
})());
// 2.11.1: offline.html changed in this remediation, so the service worker cache name must change with it;
// otherwise installed phone apps keep serving the old cached offline page.
$sw = src_file("$root/public/sw.js");
check('2.11.1 service worker cache name bumped to fnctrl-static-v2', src_has($sw, "const CACHE = 'fnctrl-static-v2';") && !src_has($sw, 'fnctrl-static-v1'));
exit($fail ? 1 : 0);
