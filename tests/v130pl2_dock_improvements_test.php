<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl2: references (+1 copy, labels), shipments date wrap, single Create CMR + print page, Check customers,
// merge buttons, online-verification status pill.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$read = fn (string $p) => (string)file_get_contents("$root/$p");
$form = $read('public/assets/shipment-form.js');
$new = $read('app/views/new.php');
// 1. references
$node = trim((string)shell_exec('command -v node'));
$nextRef = src_function($form, 'nextReference');
if ($node !== '' && $nextRef !== null) {
    $js = $nextRef."\nconst c=[['2611NNR3790011','2611NNR3790012'],['2611NNR3790099','2611NNR3790100'],['AE-132045','AE-132046'],['X9','X10'],['0099','0100'],['ABC','ABC'],['','']];console.log(JSON.stringify(c.map(([a,b])=>nextReference(a)===b)));";
    $out = trim((string)shell_exec(escapeshellarg($node).' -e '.escapeshellarg($js).' 2>&1'));
    check('next reference = previous +1 on trailing digits, zeros kept (7 cases) '.$out, $out === '[true,true,true,true,true,true,true]');
} elseif ($node === '') {
    echo "SKIP +1 cases need Node (not installed here)\n";
    check('nextReference() present', $nextRef !== null && src_has($nextRef, 'return m[1]+next;'));
} else {
    check('nextReference() present', false);
}
check('new reference row is prefilled from the previous one', src_has($form, 'refInput.value=prev?nextReference(prev.value):\'\';'));
check('no number beside the reference; labels "Reference" then "Reference 02"', !str_contains($new, 'class="ref-number"') && src_has($new, "t('reference_n',['n'=>str_pad((string)\$i,2,'0',STR_PAD_LEFT)])") && src_has($form, "String(n).padStart(2,'0')"));
// 2. shipments date
check('"Loaded at" wraps on its own line', src_has($read('app/views/shipments.php'), 'class="muted date-cell loaded-cell"') && src_has($read('public/assets/app.css'), '.shipments-table td.shipment-date .date-cell.loaded-cell{white-space:normal}'));
// 3. one button + print page
check('New CMR has one print button (Create CMR)', src_count($new, 'name="submit_action"') === 2 && src_has($new, "t('create_cmr')") && !str_contains($new, 't("generate_labels")'));
check('after saving, the print page opens with auto print', src_has($new, "redirect(app_url('print-docs',['sh'=>\$sh,'only'=>\$only,'first'=>1,'auto'=>1]))"));
$idx = $read('public/index.php');
// TST-01: checked by request in tests/front_controller_behaviour_test.php (print-docs needs shipments.print; old print pages redirect)
// TST-01: checked by request in tests/front_controller_behaviour_test.php (print-event JSON answer)
$pj = $read('public/assets/print-docs.js');
check('PDF printed from a frame, not a new tab', src_has($pj, 'frame.contentWindow.print()') && !str_contains($pj, 'window.open'));
check('reprint no longer opens a new tab', !str_contains($read('public/assets/shipments.js'), 'window.open'));
check('CMR first, then labels; each can be printed alone', src_has($read('app/views/print-docs.php'), "if(\$only!=='labels')\$docs[]=['kind'=>'cmr'") && src_has($read('app/views/print-docs.php'), "if(\$only!=='cmr')\$docs[]=['kind'=>'labels'"));
// 5. Check customers
$names = ['en' => 'Check customers','pt' => 'Checar clientes','nl' => 'Klanten controleren'];
foreach ($names as $l => $n) {
    $L = require "$root/lang/$l.php";
    check("$l: review is called \"$n\"", ($L['customer_review_title'] ?? '') === $n);
}
// 4. merge buttons
$rev = $read('app/views/customers-review.php');
check('duplicates: two clear "merge, keep #id" buttons (no hidden selects)', src_has($rev, "t('customer_merge_keep'") && !str_contains($rev, '<label class="sr-only"><?=h(t(\'customer_merge_source\'))?><select') && src_has($rev, 'is_admin_role_user($u)'));
// 6. status pill
$set = $read('app/views/settings.php');
check('online verification shows a coloured status (available / paused / unavailable)', src_has($set, 'verification-status-<?=h($vsState)?>') && src_has($set, "t('status_available')") && src_has($read('public/assets/app.css'), '.verification-status-ok .status-dot{background:#16A34A'));
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['reference_n','create_cmr','save_and_print','print_docs_title','print_docs_loading','print_docs_done','print_docs_error','print_docs_open_pdf','verification_online_label','status_available','status_unavailable','status_paused','customer_merge_keep','customer_merge_keep_hint'], fn ($k) => empty($L[$k]));
    check("$l has all pl2 texts",!$miss);
}
exit($fail === 0 ? 0 : 1);
