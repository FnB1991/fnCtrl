<?php

declare(strict_types=1);
/*
 * 2.7.2 country check. Lists the stored countries that differ from the country table: abbreviations ("NL", "UK"),
 * other languages ("Holanda", "Duitsland"), names without "The" ("Netherlands") and ISO codes that do not match the
 * name (a code guessed from the first letters before 2.7.2, such as "RE" for "Reino Unido").
 *
 *   php bin/fncontrol-country-check.php            # read-only report
 *   php bin/fncontrol-country-check.php --apply    # corrects customers, carriers and the sender country (History)
 *
 * Printed shipments are listed but never changed: they are issued documents. A reprint already uses the full English
 * name. Countries the table does not know are listed as "unknown" and left as they are.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/app/core/bootstrap.php';
$args = array_slice((array)($_SERVER['argv'] ?? []), 1);
if (in_array('--help', $args, true)) {
    echo "Usage: php bin/fncontrol-country-check.php [--apply]\n";
    exit(0);
}
$apply = in_array('--apply', $args, true);
if ($apply && !license_writable()) {
    fwrite(STDERR, "Not available with the current licence (read-only).\n");
    exit(2);
}
$pdo = db();
$changes = 0;
$unknown = 0;
$report = static function (string $what, string $before, string $after) use (&$changes, &$unknown): void {
    if ($after === '') {
        $unknown++;
        echo str_pad($what, 34).' unknown       '.$before."\n";
        return;
    }
    $changes++;
    echo str_pad($what, 34).' '.$before.'  ->  '.$after."\n";
};

// customers: name and ISO code
foreach (pdo_query($pdo, 'SELECT id,company,country,country_iso FROM customers ORDER BY id') as $r) {
    $country = to_str(to_arr($r)['country']);
    $iso = to_str(to_arr($r)['country_iso']);
    $code = country_resolve($country, $iso);
    if ($code === '') {
        if (trim($country) !== '') {
            $report('customer #'.to_str(to_arr($r)['id']), $country.' ('.$iso.')', '');
        }
        continue;
    }
    $name = country_name_from_iso($code);
    if ($name === $country && $code === $iso) {
        continue;
    }
    $report('customer #'.to_str(to_arr($r)['id']), $country.' ('.$iso.')', $name.' ('.$code.')');
    if ($apply) {
        $pdo->prepare('UPDATE customers SET country=?,country_iso=? WHERE id=?')->execute([$name,$code,to_int(to_arr($r)['id'])]);
        add_history(null, 'Customer updated', ['country' => $country,'country_iso' => $iso], ['country' => $name,'country_iso' => $code], null, 'Country check 2.7.2: customer #'.to_str(to_arr($r)['id']), 'cli');
    }
}
// carriers: name only
if (db_column_exists('carriers', 'country')) {
    foreach (pdo_query($pdo, 'SELECT id,name,country FROM carriers ORDER BY id') as $r) {
        $country = to_str(to_arr($r)['country']);
        if (trim($country) === '') {
            continue;
        }
        $code = country_iso($country);
        if ($code === '') {
            $report('carrier #'.to_str(to_arr($r)['id']), $country, '');
            continue;
        }
        $name = country_name_from_iso($code);
        if ($name === $country) {
            continue;
        }
        $report('carrier #'.to_str(to_arr($r)['id']), $country, $name);
        if ($apply) {
            $pdo->prepare('UPDATE carriers SET country=? WHERE id=?')->execute([$name,to_int(to_arr($r)['id'])]);
            add_history(null, 'Carrier updated', ['country' => $country], ['country' => $name], null, 'Country check 2.7.2: carrier #'.to_str(to_arr($r)['id']), 'cli');
        }
    }
}
// the sender (Settings > Company), also box 4 of the CMR
$sender = setting('sender_country', '');
if (trim($sender) !== '') {
    $code = country_iso($sender);
    if ($code === '') {
        $report('sender country', $sender, '');
    } elseif (country_name_from_iso($code) !== $sender) {
        $report('sender country', $sender, country_name_from_iso($code));
        if ($apply) {
            save_setting('sender_country', country_name_from_iso($code));
            add_history(null, 'Settings changed', ['sender_country' => $sender], ['sender_country' => country_name_from_iso($code)], null, 'Country check 2.7.2', 'cli');
        }
    }
}
// shipments: listed only
$shipments = 0;
foreach (pdo_query($pdo, 'SELECT sh,country,country_iso FROM shipments ORDER BY sh') as $r) {
    $code = country_resolve(to_str(to_arr($r)['country']), to_str(to_arr($r)['country_iso']));
    if ($code !== '' && (country_name_from_iso($code) !== to_str(to_arr($r)['country']) || $code !== to_str(to_arr($r)['country_iso']))) {
        $shipments++;
    }
}
echo "\n".$changes.' record(s) '.($apply ? 'corrected' : 'to correct (run with --apply)').', '.$unknown." unknown (left as they are).\n";
echo $shipments." printed shipment(s) store another spelling; they are not changed, a reprint prints the full English name.\n";
exit(0);
