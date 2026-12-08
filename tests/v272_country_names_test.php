<?php

declare(strict_types=1);
/*
 * 2.7.2: every country is stored and printed as its full English name ("NL" -> "The Netherlands"), from one table
 * (app/data/countries.php); CMR box 4 is the sender's country; the SH is printed in full unless the form has the
 * prefix pre-printed (Page setup).
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
require $root . '/app/core/helpers.php';
$GLOBALS['_settings_cache'] = []; // setting() reads this cache; no database is needed
require $root . '/app/core/documents.php';

$table = country_table();
check('the table has the 249 ISO 3166-1 countries plus Kosovo (XK)', count($table) === 250 && isset($table['XK']), (string)count($table));
check('every code is two capital letters', count(array_filter(array_keys($table), static fn ($c) => !preg_match('/^[A-Z]{2}$/', (string)$c))) === 0);

// no spelling may point to two countries (the map keeps the first one silently, so check here)
$seen = [];
$collisions = [];
foreach ($table as $iso => [$name, $aliases]) {
    foreach (array_merge([$iso, $name], $aliases) as $spelling) {
        $key = country_key($spelling);
        if ($key !== '' && isset($seen[$key]) && $seen[$key] !== $iso) {
            $collisions[] = $spelling . ' (' . $seen[$key] . '/' . $iso . ')';
        }
        $seen[$key] = $seen[$key] ?? $iso;
    }
}
check('no spelling points to two different countries', $collisions === [], implode(', ', array_slice($collisions, 0, 5)));

$notPrintable = [];
foreach ($table as $iso => [$name]) {
    if (@iconv('UTF-8', 'Windows-1252', $name) === false || $name !== trim($name) || $name === '') {
        $notPrintable[] = $iso;
    }
}
check('every printed name fits the PDF font (Windows-1252) and is trimmed', $notPrintable === [], implode(',', $notPrintable));
check('only the Netherlands starts with "The"', array_keys(array_filter($table, static fn ($r) => str_starts_with($r[0], 'The '))) === ['NL']);

$cases = [
    'NL' => 'The Netherlands', 'nl' => 'The Netherlands', 'NLD' => 'The Netherlands', 'Netherlands' => 'The Netherlands',
    'the netherlands' => 'The Netherlands', 'Nederland' => 'The Netherlands', 'Holland' => 'The Netherlands',
    'Holanda' => 'The Netherlands', 'Países Baixos' => 'The Netherlands', 'Paises Baixos' => 'The Netherlands',
    'D' => 'Germany', 'DE' => 'Germany', 'DEU' => 'Germany', 'Duitsland' => 'Germany', 'Alemanha' => 'Germany', 'Deutschland' => 'Germany',
    'UK' => 'United Kingdom', 'GB' => 'United Kingdom', 'Reino Unido' => 'United Kingdom', 'Verenigd Koninkrijk' => 'United Kingdom',
    'England' => 'United Kingdom', 'Engeland' => 'United Kingdom', 'XI' => 'United Kingdom',
    'EL' => 'Greece', 'Grécia' => 'Greece', 'Griekenland' => 'Greece',
    'CH' => 'Switzerland', 'F' => 'France', 'I' => 'Italy', 'E' => 'Spain', 'A' => 'Austria', 'B' => 'Belgium', 'IRL' => 'Ireland',
    'FIN' => 'Finland', 'SLO' => 'Slovenia', 'Österreich' => 'Austria', 'Tsjechië' => 'Czechia', 'Czech Republic' => 'Czechia',
    'Polônia' => 'Poland', 'Polónia' => 'Poland', 'Belgie' => 'Belgium', 'België' => 'Belgium', 'Turkey' => 'Türkiye',
    'USA' => 'United States', 'EUA' => 'United States', 'UAE' => 'United Arab Emirates', 'Congo' => 'Republic of the Congo',
    'DR Congo' => 'Democratic Republic of the Congo', 'Kosovo' => 'Kosovo', 'Curaçao' => 'Curaçao', 'Aruba' => 'Aruba',
];
$wrong = [];
foreach ($cases as $typed => $expected) {
    if (country_print_name($typed) !== $expected) {
        $wrong[] = $typed . ' -> ' . country_print_name($typed);
    }
}
check('abbreviations, codes and NL/PT/EN names give the full English name', $wrong === [], implode('; ', $wrong));
check('an unknown country is kept as typed (trimmed)', country_print_name('  Atlantis ') === 'Atlantis');
check('no code is guessed from the first letters any more', country_iso('Reino Unido') === 'GB' && country_iso('Duitsland') === 'DE' && country_iso('Atlantis') === '');
check('the typed text decides over a stored code guessed before 2.7.2 (Reino Unido / RE)', country_resolve('Reino Unido', 'RE') === 'GB');
check('a stored code next to an unknown name is not trusted (Kingdom of Spain / KI)', country_resolve('Kingdom of Spain', 'KI') === '');
check('the stored code is used only when no country text is stored', country_resolve('', 'de') === 'DE' && country_resolve('', 'ZZ') === '');
check('saved as [full English name, ISO code]', country_canonical('NL') === ['The Netherlands', 'NL'] && country_canonical('Atlantis', 'at') === ['Atlantis', 'AT']);
check('English screens show the printed name; unknown text unchanged', country_display_name('NL') === 'The Netherlands' && country_display_name('Atlantis') === 'Atlantis');
check('the old built-in names still resolve the same way', country_iso('sverige') === 'SE' && country_iso('españa') === 'ES' && country_iso('macedonia') === 'MK' && country_iso('uk') === 'GB');

// SH on the CMR
check('installations from before 2.7.2 (no setting): NL printed beside the pre-printed NL', cmr_sh_print('NL2612M0042') === ['2612M0042', 0.0]);
check('another prefix is printed in full, shifted over the prefix place', cmr_sh_print('ANT2612M0042') === ['ANT2612M0042', CMR_SH_FULL_SHIFT_MM]);
$GLOBALS['_settings_cache']['cmr_sh_preprinted_prefix'] = '';
check('no pre-printed prefix: the full number', cmr_sh_print('NL2612M0042') === ['NL2612M0042', CMR_SH_FULL_SHIFT_MM]);
$GLOBALS['_settings_cache']['cmr_sh_preprinted_prefix'] = 'ANT';
check('a 3-letter pre-printed prefix is removed only on an exact match', cmr_sh_print('ANT2612M0042') === ['2612M0042', 0.0] && cmr_sh_print('AN2612M0042') === ['AN2612M0042', CMR_SH_FULL_SHIFT_MM]);

$base = ['cmr_copies' => '1', 'cmr_offset_x_mm' => '0', 'cmr_offset_y_mm' => '0', 'cmr_scale_x' => '1', 'cmr_scale_y' => '1.02', 'place_city' => 'Rotterdam'];
check('Page setup saves the pre-printed prefix in capitals', (page_setup_cmr_values($base + ['cmr_sh_preprinted_prefix' => 'nl'])['cmr_sh_preprinted_prefix'] ?? null) === 'NL');
check('Page setup accepts an empty prefix', (page_setup_cmr_values($base + ['cmr_sh_preprinted_prefix' => ''])['cmr_sh_preprinted_prefix'] ?? null) === '');
foreach (['NL1', 'ABCDE', 'N-L'] as $bad) {
    $refused = false;
    try {
        page_setup_cmr_values($base + ['cmr_sh_preprinted_prefix' => $bad]);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    check('Page setup refuses the prefix ' . $bad, $refused);
}

// where the names are used
$doc = (string)file_get_contents($root . '/app/core/documents.php');
check('CMR box 4 is no longer fixed text', !str_contains($doc, "'t_cty' => 'The Netherlands'") && str_contains($doc, "'t_cty' => \$senderCountry"));
check('the SH is no longer cut by two letters', !str_contains($doc, "preg_replace('/^[A-Z]{2}/', '', \$s['sh'])"));
$new = (string)file_get_contents($root . '/app/views/new.php');
check('the New CMR preview uses the same names', !str_contains($new, "'t_cty' => 'The Netherlands'") && str_contains($new, "'c_cty' => country_print_name("));
foreach (['customers', 'new', 'carriers', 'settings', 'setup'] as $view) {
    check("country field of $view is replaced when left", str_contains((string)file_get_contents($root . "/app/views/$view.php"), 'data-country-field'));
}
fn_harness_finish('v272_country_names');
