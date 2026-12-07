<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.9.0 Fase 1.2: Shipments shows a visible notice when the list is silently limited to the default
// reprint_search_days window (no period/from/to filter applied), instead of letting someone conclude an
// older shipment "doesn't exist" in the system. Structural checks only -- no DB connection required.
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

$view = file_get_contents("$root/app/views/shipments.php");

check(
    'the day count is read dynamically from the reprint_search_days setting, not hardcoded',
    src_has($view, "\$reprintSearchDays=(int)setting('reprint_search_days','90');")
);

check(
    'the 90 is only ever a fallback default, never a bare literal driving the window itself',
    !preg_match('/INTERVAL\s+90\s+DAY/', $view)
);

check(
    'the default-window flag is true only when no period/from/to filter is active',
    src_has($view, "\$usingDefaultWindow=(\$period===''&&\$dateFrom===''&&\$dateTo==='');")
);

check(
    'the SQL window clause reuses the same flag (query and notice cannot disagree)',
    src_has($view, '$baseWindow=$usingDefaultWindow?')
);

check(
    'the notice is rendered only when the default window is actually in effect',
    src_has($view, 'if($usingDefaultWindow):') && src_has($view, 'shipments_default_window_notice')
);

check(
    'the notice passes the real day count into the translation, not a fixed number',
    src_has($view, "t('shipments_default_window_notice',['days'=>(string)\$reprintSearchDays])")
);

foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    check(
        "$l has the shipments_default_window_notice text with a {days} placeholder",
        !empty($L['shipments_default_window_notice']) && src_has($L['shipments_default_window_notice'], '{days}')
    );
}

exit($fail === 0 ? 0 : 1);
