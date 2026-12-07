<?php

declare(strict_types=1);
if (!function_exists('mb_strtolower')) {
    function mb_strtolower($s, $enc = null)
    {
        return strtolower($s);
    }
}
require dirname(__DIR__).'/app/core/customer_quality.php';
$cases = [
 ['NL','5626 - DC Eindhoven','5626 DC - Eindhoven'],
 ['NL','7207HR - Zutphen','7207 HR - Zutphen'],
 ['SE','55454 - Jönköping','554 54 - Jönköping'],
 ['DE','D-04610 - Meuselwitz','04610 - Meuselwitz'],
 ['BE','B-3900 - Aalst','3900 - Aalst'],
 ['FI','FI-33720 - Tampere','33720 - Tampere'],
 ['RO','60044 - București','060044 - București'],
 ['LV','2167 - Mārupe','LV-2167 - Mārupe'],
 ['PT','4440-239 Campo','4440-239 - Campo'],
 ['CA','QC J4G 1R7 - Longueuil','J4G 1R7 - Longueuil'],
 ['PL','01- 796 - Warszawa','01-796 - Warszawa'],
];
foreach ($cases as [$iso,$input,$expected]) {
    $r = customer_normalize(['postcode_city' => $input,'country_iso' => $iso]);
    if ($r['data']['postcode_city'] !== $expected) {
        throw new RuntimeException("$iso: expected $expected got ".$r['data']['postcode_city']);
    }
    $r2 = customer_normalize($r['data']);
    if ($r2['data'] !== $r['data']) {
        throw new RuntimeException("$iso normalization is not idempotent");
    }
}
$streets = [
 ['DE','Konrad-Zuse-STR 7','Konrad-Zuse-Str. 7'],
 ['DE','Geschwister-Scholl-Str.11a','Geschwister-Scholl-Str. 11a'],
 ['GB','12 Jubilee Way , Grange Moor','12 Jubilee Way, Grange Moor'],
];
foreach ($streets as [$iso,$input,$expected]) {
    $r = customer_normalize(['street' => $input,'country_iso' => $iso]);
    if ($r['data']['street'] !== $expected) {
        throw new RuntimeException("$input => ".$r['data']['street']);
    }
}
$split = customer_normalize(['postcode_city' => '42289 - WU Ppertal','country_iso' => 'DE']);
if ($split['data']['postcode_city'] !== '42289 - WU Ppertal' || !in_array('split_city', $split['warnings'], true)) {
    throw new RuntimeException('split_city warning failed');
}
$wrongPrefix = customer_normalize(['postcode_city' => 'D-04610 - Meuselwitz','country_iso' => 'BE']);
$invalidPrefix = customer_normalize(['postcode_city' => 'D-123 - Teststadt','country_iso' => 'DE']);
if ($invalidPrefix['data']['postcode_city'] === '123 - Teststadt') {
    throw new RuntimeException('Invalid prefixed postcode stripped');
}
if ($wrongPrefix['data']['postcode_city'] === '04610 - Meuselwitz') {
    throw new RuntimeException('Country prefix removed for wrong ISO');
}
$invalid = customer_normalize(['postcode_city' => '6604 - Wijchen','country_iso' => 'NL']);
if (!in_array('postcode_invalid', $invalid['warnings'], true)) {
    throw new RuntimeException('postcode_invalid warning failed');
}
$streetWarnings = customer_normalize(['street' => 'Factory Road','postcode_city' => '12345 - Factory Road','country_iso' => 'DE']);
if (!in_array('street_no_number', $streetWarnings['warnings'], true) || !in_array('street_is_city', $streetWarnings['warnings'], true)) {
    throw new RuntimeException('street warning rules failed');
}

$wave = ['company' => 'WAVE Distribution & Computersysteme GmbH','street' => 'Konrad-Zuse-Str. 7','postcode_city' => '35440 - Linden','country_iso' => 'DE'];
$wave2 = ['company' => 'WAVE Distribution & Computersysteme GmbH','street' => 'Konrad-Zuse-STR 7','postcode_city' => '35440 - Linden','country_iso' => 'DE'];
if (customer_identity_key($wave) !== customer_identity_key($wave2)) {
    throw new RuntimeException('WAVE identity should match');
}
$cool = ['company' => 'Coolmod Informática S.L.','street' => 'Calle Uno 1','postcode_city' => '28001 - Madrid','country_iso' => 'ES'];
$cool2 = ['company' => 'Coolmod Informatica SL','street' => 'Calle Uno 1','postcode_city' => '28001 - Madrid','country_iso' => 'ES'];
if (customer_identity_key($cool) !== customer_identity_key($cool2)) {
    throw new RuntimeException('Coolmod identity should match');
}
$c1 = ['company' => 'Cdiscount','street' => 'Rue A 1','postcode_city' => '33000 - Bordeaux','country_iso' => 'FR'];
$c2 = ['company' => 'C Discount','street' => 'Rue A 1','postcode_city' => '33000 - Bordeaux','country_iso' => 'FR'];
if (customer_identity_key($c1) === customer_identity_key($c2)) {
    throw new RuntimeException('C Discount must not share identity key');
}

$wave3 = $wave2;
if (customer_identity_key($wave) !== customer_identity_key($wave3)) {
    throw new RuntimeException('WAVE pair not reusable');
}
if (customer_identity_key($cool) !== customer_identity_key($cool2)) {
    throw new RuntimeException('Coolmod pair not reusable');
}
if (customer_identity_key($c1) === customer_identity_key($c2) || !customer_quality_is_suspect($c1, $c2)) {
    throw new RuntimeException('Cdiscount pair should be review');
}
$blue = ['company' => 'Bluechip Computer AG','street' => 'Industriestrasse 1','postcode_city' => '04610 - Meuselwitz','country_iso' => 'DE'];
$brunen = ['company' => 'Brunen IT Service GmbH','street' => 'Industriestrasse 1','postcode_city' => '04610 - Meuselwitz','country_iso' => 'DE'];
if (customer_identity_key($blue) === customer_identity_key($brunen) || !customer_quality_is_suspect($blue, $brunen)) {
    throw new RuntimeException('same-address different-company pair should be review');
}

echo "v1.2.7 customer normalization: PASS (16 production cases + idempotence + all 4 identity pairs)\n";
