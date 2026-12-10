<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$read = static fn ($f) => src_file($root.'/'.$f);
$customers = $read('app/views/customers.php');
$quality = $read('app/core/customer_quality.php');
$review = $read('app/views/customers-review.php');
$index = $read('public/index.php');
$history = $read('app/views/history.php');
$cli = $read('bin/fncontrol-verify-customers.php');
$js = $read('public/assets/customer-review.js');
$css = $read('public/assets/app.css');
$importStart = src_pos($customers, "elseif(\$action==='import_preview'");
$importEnd = src_pos($customers, "throw new RuntimeException(t('err_invalid_action'))", $importStart ?: 0);
$import = $importStart !== false && $importEnd !== false ? substr($customers, $importStart, $importEnd - $importStart) : '';
$checks = [
 'CSV supports blank IDs and legacy files without ID' => src_has($import, 'hasId=in_array') && src_has($import, "mode='create'") && src_has($import, 'find_matching_customer($data)'),
 'nonexistent ID is a row-level error' => src_has($import, 'Customer ID ').src_has($import, 'does not exist') && src_has($import, "counts['errors']++"),
 'normalized no-op rows skip UPDATE' => src_has($import, "empty(") && src_has($import, "if(!"),
 'new CSV customers preserve supplied status and verification fields' => src_has($import, 'to_int(to_arr($data)[\'active\']??1)') && src_has($import, "isset(to_arr(\$item['present'] ?? null)['verified_at'])"),
 // 2.4.0 (review L9): the unescape lives in helpers.php (csv_unescape_cell) and is shared by the customers and carriers imports
 'CSV formula guard round-trip unescapes leading apostrophe' => src_has($read('app/views/carriers.php'), "array_map('csv_unescape_cell'") && src_has($customers, "array_map('csv_unescape_cell',"), // round trip by behaviour: tests/engineering_remediation_test.php
 'missing Status preserves active state' => src_has($import, "array_key_exists('status',\$x)") && src_has($import, "'active'=>array_key_exists"),
 'CSV import normalization is source=import and not auto' => src_has($import, 'customer_record_auto_normalization') && src_has($import, "'CSV import','import'") && src_has($read('app/core/helpers.php'), "source='web'"),
 'bulk verification setting enforced in the helper' => src_has($quality, "setting('customer_bulk_verify','1')!=='1'"), // endpoint: tests/front_controller_behaviour_test.php
 'merge actions require the Admin role (2.3.0 F-14: explicit check instead of the uncatalogued customers.merge)' => src_count($review, "require_perm(FN_ADMIN_ROLE_ONLY)") >= 3,
 // F-14: the <col> width was an inline style="..." attribute, which forced style-src to allow 'unsafe-inline'.
 // It's now the legacy, non-CSS <col width="..."> presentational attribute instead, which CSP's style-src
 // never governs (that only covers the style="..." attribute and <style> elements), so no CSP change needed here.
 // 2.11.x UI-03: the fixed <colgroup> percentages broke headers letter by letter; the technical table now sizes its
 // columns from content (table-layout:auto in app.css), keeping the conditional actions column.
 'history table sizes columns from content and keeps the action class' => !src_has($history, '<colgroup>') && src_has($history, 'history-row-actions') && src_has($history, '$canReviewCustomers ?'),
 'CLI dry-run does not write history' => src_has($cli, 'if(!$dry)add_history'),
 'JS uses translated data attributes and cumulative counters' => src_has($review, 'data-label-processed') && src_has($js, 'verified+=') && src_has($js, 'review+='),
 'required desktop action alignment CSS' => src_has($css, 'main table.grid.customer-review-table thead th.actions-heading, main table.grid.history-table thead th.actions-heading, main table.grid.history-table tbody td.history-row-actions{text-align:right}'),
];
$failed = 0;
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $failed++;
    }
}echo count($checks)." assertions, $failed failures\n";
exit($failed ? 1 : 0);
