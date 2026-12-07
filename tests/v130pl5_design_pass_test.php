<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl5: design pass on phone / tablet — guards the CSS and markup fixes found in the browser review.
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
$read = fn (string $p) => (string)src_file("$root/$p");
$css = $read('public/assets/app.css');
$i = src_pos($css, '/* 1.3.0-pl5');
$pl5 = $i === false ? '' : substr($css, $i);
check('pl5 block comes after all older 1.3.0 blocks (wins over older rules)', $i !== false && !preg_match('~/\* 1\.3\.0-pl[1-4]\b~', substr($css, $i + 5)));
check('scan page: manual field full width on phones', src_has($pl5, '@media(max-width:700px){.scan-manual{flex-direction:column;align-items:stretch}'));
check('cards on phones: no grey zebra box inside the card', src_has($pl5, 'table.grid tbody tr:nth-child(even) td{background:transparent!important}'));
check('shipments/loading cards: extra lines stay in the value column, compact rows', src_has($pl5, '.shipments-table td>*,#loading-table td>*{grid-column:2}') && src_has($pl5, 'row-gap:2px'));
check('users cards: label above value', src_has($pl5, '.users-table tbody td::before{display:block}'));
check('Check customers: cards on phones', src_has($pl5, '.customer-review-table tr{border:1px solid'));
check('shipment page tables fit the phone; dates on one line', src_has($pl5, 'table.grid.detail-table{min-width:0!important') && src_count($read('app/views/detail.php'), 'class="tablewrap detail-tablewrap"><table class="grid detail-table') === 3 && src_has($pl5, 'table.grid.detail-table td:first-child,table.grid.detail-table .date-cell{white-space:nowrap}'));
check('tablet shows the logo in the top bar in the theme text colour: navy on the light bar, light on the dark bar (2.6.0)', src_has($pl5, '@media(min-width:761px) and (max-width:899px){.mobile-brand{display:flex;color:var(--ink)!important}}') && !str_contains($pl5, '(max-width:899px){.mobile-brand{display:flex;color:#fff'));
check("What's new: badges same width so the text lines up", src_has($pl5, '.changelog-version li>.pill{flex:none;min-width:84px'));
check('no "*" on tick boxes (it appeared before the checkbox)', src_has($read('public/assets/app.js'), ':not([type="checkbox"]):not([type="radio"]),select[required],textarea[required]'));
$ch = $read('app/data/changelog.php');
check("What's new describes the Start button, not the old Scan pallets link", src_has($ch, 'Iniciar abre a câmera') && !str_contains($ch, 'Ler paletes abre a câmera'));
exit($fail === 0 ? 0 : 1);
