<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/errors.php';
require_once __DIR__ . '/license.php'; // online verification is a licensed module

function customer_verification_transport_available(): bool
{
    return function_exists('curl_init') || (function_exists('file_get_contents') && filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN));
}
/**
 * 2.10.1 (R13): identifies this installation to the public address services (OpenStreetMap Nominatim asks for it):
 * "fnCtrl/<version> (<host of app.base_url>)". It used to be a fixed old version and the supplier's own host name.
 */
function customer_http_user_agent(): string
{
    $v = @file_get_contents(dirname(__DIR__, 2) . '/VERSION');
    $version = trim($v === false ? '' : $v);
    $host = strtolower(to_str(parse_url(to_str(config_value('app', 'base_url') ?? ''), PHP_URL_HOST) ?? ''));
    $host = preg_match('/^[a-z0-9.-]{1,253}$/', $host) === 1 ? $host : '';
    return 'fnCtrl/' . ($version !== '' ? $version : 'unknown') . ($host !== '' ? ' (' . $host . ')' : '');
}
/**
 * @param list<string> $headers
 * @return array<mixed>
 */
function customer_http_get(string $url, array $headers = [], int $timeout = 5): array
{
    $headers[] = 'User-Agent: ' . customer_http_user_agent();
    if (isset($GLOBALS['FN_CUSTOMER_HTTP_MOCK']) && is_callable($GLOBALS['FN_CUSTOMER_HTTP_MOCK'])) {
        return (array)($GLOBALS['FN_CUSTOMER_HTTP_MOCK'])($url, $headers, $timeout);
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true,CURLOPT_FOLLOWLOCATION => false,CURLOPT_CONNECTTIMEOUT => $timeout,CURLOPT_TIMEOUT => $timeout,CURLOPT_HTTPHEADER => $headers,CURLOPT_SSL_VERIFYPEER => true,CURLOPT_SSL_VERIFYHOST => 2]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return ['ok' => $body !== false && $status >= 200 && $status < 300,'status' => $status,'body' => $body === false ? '' : (string)$body,'error' => $error];
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET','timeout' => $timeout,'ignore_errors' => true,'header' => implode("\r\n", $headers)],'ssl' => ['verify_peer' => true,'verify_peer_name' => true]]);
    $streamError = '';
    set_error_handler(static function ($severity, $message) use (&$streamError) {
        $streamError = (string)$message;
        return true;
    });
    try {
        $body = file_get_contents($url, false, $ctx);
    } catch (Throwable $e) {
        $body = false;
        $streamError = $e->getMessage();
    } finally {
        restore_error_handler();
    }$status = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d+)~', $line, $m)) {
            $status = (int)$m[1];
        }
    }
    return ['ok' => $body !== false && $status >= 200 && $status < 300,'status' => $status,'body' => $body === false ? '' : (string)$body,'error' => $body === false ? $streamError : ''];
}
/**
 * 2.14.0: where the Nominatim rate and pause files live. OpenStreetMap allows one request per second per server IP, so
 * when several installations share one server the operator points them all at one shared folder (config.php
 * 'verification' => ['shared_dir' => '/var/lib/fnctrl-shared']; the folder and both files group-writable by every
 * site user). Without it, or when that folder is missing, each installation keeps its own files.
 */
function customer_nominatim_file(string $kind): string
{
    $shared = $GLOBALS['CONFIG']['verification']['shared_dir'] ?? null;
    if (is_string($shared) && $shared !== '' && is_dir($shared)) {
        return rtrim($shared, '/') . '/nominatim.' . $kind;
    }
    return dirname(__DIR__, 2) . '/storage/verification/nominatim.' . $kind;
}
function customer_nominatim_throttle(): void
{
    $dir = dirname(__DIR__, 2).'/storage/verification';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new FnInternalError('verification storage unavailable');
    }
    $file = to_str($GLOBALS['FN_CUSTOMER_RATE_PATH'] ?? customer_nominatim_file('rate'));
    if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0750, true) && !is_dir(dirname($file))) {
        throw new FnInternalError('verification storage unavailable');
    }$fp = fopen($file, 'c+');
    if (!$fp) {
        throw new FnInternalError('verification lock unavailable');
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            throw new FnInternalError('verification lock unavailable');
        }$raw = stream_get_contents($fp);
        $last = (float)$raw;
        $wait = 1.0 - (microtime(true) - $last);
        if ($wait > 0) {
            usleep((int)ceil($wait * 1000000));
        }rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, (string)microtime(true));
        fflush($fp);
        flock($fp, LOCK_UN);
    } finally {
        fclose($fp);
    }
}
/** @return array{0:string,1:string} */
function customer_postcode_city_parts(string $value, string $iso): array
{
    $value = trim(preg_text('/\s+/u', ' ', $value));
    if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $value, $m)) {
        return [trim($m[1]),trim($m[2])];
    }
    if ($iso === 'GB' && preg_match('/^(.+?)\s+([A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2})$/i', $value, $m)) {
        return [strtoupper(trim($m[2])),trim($m[1])];
    }
    if ($iso === 'NL' && preg_match('/^(\d{4}\s?[A-Z]{2})\s+(.+)$/i', $value, $m)) {
        return [strtoupper(preg_text('/\s+/', ' ', trim($m[1]))),trim($m[2])];
    }
    if (in_array($iso, ['FR','DE','BE','LU','ES','IT','PT'], true) && preg_match('/^(\d{4,5})\s+(.+)$/u', $value, $m)) {
        return [trim($m[1]),trim($m[2])];
    }
    if (preg_match('/^(\S+)\s+(.+)$/u', $value, $m)) {
        return [trim($m[1]),trim($m[2])];
    }
    return ['', $value];
}
function customer_verification_normalize(string $value): string
{
    $value = mb_strtolower(trim($value));
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($ascii !== false) {
            $value = $ascii;
        }
    }
    $value = preg_replace('/\s+-\s+/u', ' ', $value) ?? $value;
    $value = preg_replace('/\s*,\s*/u', ' ', $value) ?? $value;
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return trim($value);
}
function customer_verification_same(string $left, string $right): bool
{
    return customer_verification_normalize($left) === customer_verification_normalize($right);
}
function customer_postcode_city_format(string $postcode, string $city, string $iso): string
{
    $postcode = trim(preg_text('/\s+/u', ' ', $postcode));
    $city = trim(preg_text('/\s+/u', ' ', $city));
    if ($iso === 'GB') {
        $postcode = strtoupper($postcode);
    }
    if ($iso === 'NL') {
        $postcode = strtoupper($postcode);
    }
    if ($postcode !== '' && $city !== '') {
        return $postcode.' - '.$city;
    }
    return $postcode !== '' ? $postcode : $city;
}

/** @return array<mixed> */
function customer_split_street_number(string $street): array
{
    $street = trim(preg_text('/\s+/u', ' ', $street));
    if ($street === '') {
        return ['name' => '','number' => '','position' => 'suffix'];
    }
    $number = '(?:\d+[A-Za-z]?(?:\s*[-–\/]\s*\d+[A-Za-z]?)?(?:\s+(?:bis|ter|quater))?|Unit\s+\d+[A-Za-z]?)';
    if (preg_match('/^('.$number.')\s+(.+)$/iu', $street, $m)) {
        return ['name' => trim($m[2]),'number' => trim($m[1]),'position' => 'prefix'];
    }
    if (preg_match('/^(.+?)\s+('.$number.')$/iu', $street, $m)) {
        return ['name' => trim($m[1]),'number' => trim($m[2]),'position' => 'suffix'];
    }
    return ['name' => $street,'number' => '','position' => 'suffix'];
}
/** @param array<mixed> $parts */
function customer_compose_street(string $road, array $parts): string
{
    $road = trim($road);
    $number = trim(to_str($parts['number'] ?? ''));
    if ($number === '') {
        return $road;
    }
    return (($parts['position'] ?? 'suffix') === 'prefix' ? $number.' '.$road : $road.' '.$number);
}

function customer_verification_log_failure(string $service, string $reason = 'transport'): void
{
    $reason = preg_replace('/[^a-z0-9_:-]/i', '', substr($reason, 0, 40)) ?: 'transport';
    try {
        add_history(null, 'Customer verification failed', null, null, null, $service.' request failed; reason='.$reason, 'system');
    } catch (Throwable) {
    }
}
/** @phpstan-impure the pause can start while a batch runs (another request writes the file) */
function customer_nominatim_pause_remaining(): int
{
    $file = to_str($GLOBALS['FN_CUSTOMER_PAUSE_PATH'] ?? customer_nominatim_file('pause'));
    $until = is_file($file) ? (int)@file_get_contents($file) : 0;
    return max(0, $until - time());
}
function customer_nominatim_pause(): void
{
    $file = to_str($GLOBALS['FN_CUSTOMER_PAUSE_PATH'] ?? customer_nominatim_file('pause'));
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return;
    }
    @file_put_contents($file, (string)(time() + 600), LOCK_EX);
}
/** @param array<mixed> $res */
function customer_verification_failure_reason(array $res): string
{
    $status = to_int($res['status'] ?? 0);
    if ($status >= 400) {
        return 'http_'.$status;
    }
    $error = strtolower(to_str($res['error'] ?? ''));
    if (str_contains($error, 'timed out') || str_contains($error, 'timeout')) {
        return 'timeout';
    }
    if (str_contains($error, 'resolve') || str_contains($error, 'dns') || str_contains($error, 'could not resolve')) {
        return 'dns';
    }
    if (str_contains($error, 'ssl') || str_contains($error, 'certificate') || str_contains($error, 'tls')) {
        return 'tls';
    }
    return 'transport';
}
function customer_verification_exception_reason(Throwable $e): string
{
    $m = strtolower($e->getMessage());
    if (str_contains($m, 'timed out') || str_contains($m, 'timeout')) {
        return 'timeout';
    }
    if (str_contains($m, 'resolve') || str_contains($m, 'dns')) {
        return 'dns';
    }
    if (str_contains($m, 'ssl') || str_contains($m, 'certificate') || str_contains($m, 'tls')) {
        return 'tls';
    }
    return 'transport';
}
function customer_osm_language(string $iso): string
{
    // pl11: ask OSM for names in the country's own language (Den Haag, not "The Hague").
    // Countries whose local script is not Latin keep English (customer data is stored in Latin script).
    $map = ['NL' => 'nl','BE' => 'nl,fr,de','LU' => 'fr,de,lb','DE' => 'de','AT' => 'de','CH' => 'de,fr,it','LI' => 'de','FR' => 'fr','MC' => 'fr','ES' => 'es','PT' => 'pt','IT' => 'it','PL' => 'pl','CZ' => 'cs','SK' => 'sk','HU' => 'hu','RO' => 'ro','HR' => 'hr','SI' => 'sl','DK' => 'da','SE' => 'sv','NO' => 'nb,no','FI' => 'fi,sv','EE' => 'et','LV' => 'lv','LT' => 'lt','IE' => 'en','GB' => 'en','MT' => 'en','TR' => 'tr','IS' => 'is','RS' => 'sr-Latn','ME' => 'sr-Latn','BA' => 'bs,hr,sr-Latn'];
    $iso = strtoupper(trim($iso));
    return isset($map[$iso]) ? $map[$iso].',en' : 'en';
}
function customer_street_retry_candidate(string $street): string
{
    // pl11: "Het Rondeel, Ringveste 5" -> "Ringveste 5"; used for one extra OSM query when the full street is not found.
    $street = trim($street);
    if (!str_contains($street, ',')) {
        return '';
    }
    foreach (array_map('trim', explode(',', $street)) as $part) {
        if (preg_match('/^(apt|apartment|appartement|unit|suite|ste|nave|bus|box|bte|floor|fl|etage|étage|verdieping|piso|planta|lokal|local|room|kamer|building|gebouw|hal|hall|dock|gate|poort)\b/iu', $part)) {
            continue;
        } // unit/building part, not the street
        if ($part !== '' && preg_match('/\d/u', $part) && preg_match('/\p{L}{2,}/u', $part)) {
            return $part;
        }
    }
    return '';
}
function customer_postcode_format_ok(string $postcode, string $iso): bool
{
    $postcode = trim($postcode);
    if ($postcode === '') {
        return false;
    }
    $formats = function_exists('customer_postcode_formats') ? customer_postcode_formats() : [];
    $iso = strtoupper($iso);
    if (!isset($formats[$iso])) {
        return (bool)preg_match('/\d/u', $postcode);
    }
    return (bool)preg_match(to_str($formats[$iso]), strtoupper($postcode));
}
/**
 * @param array<mixed> $input
 * @return array<mixed>
 */
function customer_verify_online(array $input): array
{
    if (!customer_online_verification_enabled()) {
        return ['available' => false,'verified' => false,'message' => t('customer_verify_disabled'),'suggestion' => [],'differences' => [],'sources' => [],'verified_at' => null];
    }
    if (!customer_verification_transport_available()) {
        customer_verification_log_failure('OSM', 'transport');
        return ['available' => false,'verified' => false,'message' => t('customer_verify_unavailable'),'suggestion' => [],'differences' => [],'sources' => [],'verified_at' => null];
    }
    $company = trim(to_str($input['company'] ?? ''));
    $street = trim(to_str($input['street'] ?? ''));
    $postcodeCity = trim(to_str($input['postcode_city'] ?? ''));
    $country = trim(to_str($input['country'] ?? ''));
    $iso = strtoupper(trim(to_str($input['country_iso'] ?? '')));
    if ($iso === '') {
        $iso = country_iso($country);
    }
    $vat = strtoupper(preg_text('/\s+/', '', trim(to_str($input['vat_number'] ?? ''))));
    $suggestion = ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso];
    $sources = [];
    $messages = [];
    $serviceOk = false;
    $serviceAvailable = false;
    $osmAddress = [];
    $usedRetry = false;
    $notes = [];
    $osmAttempted = false;
    $osmAnswered = false;
    $viesRaw = null;
    if ($iso !== '' && $street !== '' && $postcodeCity !== '' && $country !== '') {
        $osmAttempted = true;
        try {
            if (customer_nominatim_pause_remaining() > 0) {
                $messages[] = t('customer_verify_paused');
                $serviceAvailable = false;
                throw new FnInternalError('nominatim paused');
            }
            customer_nominatim_throttle();
            [$postal,$city] = customer_postcode_city_parts($postcodeCity, $iso);
            $query = ['format' => 'jsonv2','addressdetails' => '1','limit' => '1','accept-language' => customer_osm_language($iso),'street' => $street,'postalcode' => $postal,'city' => $city,'countrycodes' => strtolower($iso)];
            $url = 'https://nominatim.openstreetmap.org/search?'.http_build_query($query);
            $res = customer_http_get($url, ['Accept: application/json'], 5);
            if (!empty($res['ok'])) {
                $rows = json_decode(to_str($res['body']), true);
                $retryStreet = customer_street_retry_candidate($street);
                if (is_array($rows) && !$rows && $retryStreet !== '' && customer_nominatim_pause_remaining() === 0) {
                    customer_nominatim_throttle();
                    $query['street'] = $retryStreet;
                    $res2 = customer_http_get('https://nominatim.openstreetmap.org/search?'.http_build_query($query), ['Accept: application/json'], 5);
                    if (!empty($res2['ok'])) {
                        $rows2 = json_decode(to_str($res2['body']), true);
                        if (!is_array($rows2)) {
                            customer_verification_log_failure('OSM', 'json_invalid');
                            $messages[] = t('customer_verify_unavailable');
                            throw new FnInternalError('nominatim retry failed');
                        }
                        if ($rows2) {
                            $rows = $rows2;
                            $usedRetry = true;
                        }
                        json_decode('[]'); // the first response was valid JSON; reset json_last_error for the check below
                    } else {
                        // pl12: a failed retry means "could not check", never "address not found"
                        if (in_array(to_int($res2['status'] ?? 0), [403,429], true)) {
                            customer_nominatim_pause();
                            $messages[] = t('customer_verify_paused');
                        } else {
                            $messages[] = t('customer_verify_unavailable');
                        }
                        customer_verification_log_failure('OSM', customer_verification_failure_reason($res2));
                        throw new FnInternalError('nominatim retry failed');
                    }
                }
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($rows)) {
                    $messages[] = t('customer_verify_unavailable');
                    customer_verification_log_failure('OSM', 'json_invalid');
                } else {
                    $serviceAvailable = true;
                    $osmAnswered = true;
                    if (isset(to_arr($rows[0] ?? null)['address']) && is_array(to_arr($rows[0])['address'])) {
                        $a = to_arr($rows[0])['address'];
                        $osmAddress = $a;
                        $road = trim(to_str($a['road'] ?? $a['pedestrian'] ?? $a['residential'] ?? ''));
                        $house = trim(to_str($a['house_number'] ?? ''));
                        $streetParts = customer_split_street_number($street);
                        if (preg_match('/[;,]/', $house)) { // pl18: OSM lists several numbers ("117;119"): use the typed one, else the first
                            $list = array_values(array_filter(array_map('trim', preg_split('/[;,]/', $house) ?: [])));
                            $house = in_array(to_str($streetParts['number']), $list, true) ? to_str($streetParts['number']) : $list[0] ?? '';
                        }
                        if ($house !== '' && preg_match('/(^|\s)'.preg_quote($house, '/').'($|\s)/u', $road)) {
                            $house = '';
                        } // pl18: number already part of the road name ("Stafford Park 6")
                        if ($road !== '') {
                            if ($house === '') {
                                if (customer_verification_same(to_str($streetParts['name']), $road)) {
                                    $suggestion['street'] = $street;
                                    $suggestion['_street_level'] = 'street';
                                } else {
                                    $suggestion['street'] = customer_compose_street($road, $streetParts);
                                }
                            } else {
                                $osmStreet = customer_compose_street($road, ['number' => $house,'position' => $streetParts['position']]);
                                $suggestion['street'] = customer_verification_same($street, $osmStreet) ? $street : $osmStreet;
                            }
                        }
                        $pc = trim(to_str($a['postcode'] ?? ''));
                        if ($iso === 'GB') {
                            $pc = strtoupper($pc);
                        }
                        $town = trim(to_str($a['city'] ?? $a['town'] ?? $a['village'] ?? $a['municipality'] ?? ''));
                        if ($pc !== '' || $town !== '') {
                            $suggestion['postcode_city'] = customer_postcode_city_format($pc, $town, $iso);
                        }
                        $countryCode = strtoupper(to_str($a['country_code'] ?? $iso));
                        if ($countryCode !== '') {
                            $suggestion['country_iso'] = $countryCode;
                        }
                        $suggestion['country'] = country_name_from_iso($countryCode) ?: $country;
                        $sources[] = 'osm';
                        $serviceOk = true;
                    } else {
                        $messages[] = t('customer_verify_no_result');
                    }
                }
            } else {
                $reason = customer_verification_failure_reason($res);
                if (in_array(to_int($res['status'] ?? 0), [403,429], true)) {
                    customer_nominatim_pause();
                    $messages[] = t('customer_verify_paused');
                } else {
                    $messages[] = t('customer_verify_unavailable');
                } customer_verification_log_failure('OSM', $reason);
            }
        } catch (Throwable $e) {
            if (!in_array($e->getMessage(), ['nominatim paused','nominatim retry failed'], true)) {
                error_log('[fnControl][customer-verification][osm] '.$e->getMessage());
                customer_verification_log_failure('OSM', customer_verification_exception_reason($e));
                $messages[] = t('customer_verify_unavailable');
            }
        }
    }
    $beforeVies = $suggestion;
    if ($vat !== '') {
        $cc = substr($vat, 0, 2);
        $number = substr($vat, 2);
        if ($cc === 'GB') {
            $messages[] = t('customer_vat_gb_unavailable');
        } elseif (preg_match('/^[A-Z]{2}$/', $cc) && $number !== '') {
            try {
                $url = 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/'.rawurlencode($cc).'/vat/'.rawurlencode($number);
                $res = customer_http_get($url, ['Accept: application/json'], 5);
                if (!empty($res['ok'])) {
                    $data = json_decode(to_str($res['body']), true);
                    if (is_array($data)) {
                        $serviceAvailable = true;
                    } else {
                        customer_verification_log_failure('VIES', 'json_invalid');
                    }
                    if (is_array($data) && !empty($data['isValid'])) {
                        $sources[] = 'vies';
                        $serviceOk = true;
                        $name = trim(to_str($data['name'] ?? ''));
                        $addr = trim(to_str($data['address'] ?? ''));
                        if ($name !== '' && $name !== '---') {
                            $suggestion['company'] = $name;
                        }
                        if ($addr !== '' && $addr !== '---') {
                            $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $addr) ?: [])));
                            if ($lines) {
                                $suggestion['street'] = array_shift($lines);
                                $rest = trim(implode(' ', $lines));
                                if ($rest !== '') {
                                    $suggestion['postcode_city'] = $rest;
                                }$viesRaw = ['street' => (string)$suggestion['street'],'rest' => $rest];
                            }
                        }
                        if (($name === '' || $name === '---') && ($addr === '' || $addr === '---')) {
                            $messages[] = t('customer_vat_valid');
                        }
                    } else {
                        $messages[] = t('customer_vat_invalid');
                    }
                } else {
                    $messages[] = t('customer_verify_unavailable');
                    customer_verification_log_failure('VIES', customer_verification_failure_reason($res));
                }
            } catch (Throwable $e) {
                error_log('[fnControl][customer-verification][vies] '.$e->getMessage());
                customer_verification_log_failure('VIES', customer_verification_exception_reason($e));
                $messages[] = t('customer_verify_unavailable');
            }
        }
    }
    $typedStreetParts = customer_split_street_number($street);
    if ($typedStreetParts['number'] !== '' && trim((string)$suggestion['street']) !== '') {
        $suggestedStreetParts = customer_split_street_number((string)$suggestion['street']);
        if ($suggestedStreetParts['number'] === '') {
            $suggestion['street'] = customer_compose_street((string)$suggestion['street'], $typedStreetParts);
        }
    }
    $postcodeKey = static fn (string $v): string => strtoupper((string)preg_replace('/[\s\-]+/u', '', $v));
    $viesChangedAddress = in_array('vies', $sources, true) && (!customer_verification_same((string)$beforeVies['street'], (string)$suggestion['street']) || !customer_verification_same((string)$beforeVies['postcode_city'], (string)$suggestion['postcode_city']));
    if ($viesChangedAddress) {
        // pl13: VIES returns the registered address. Its street/postcode are only accepted when VIES itself sent a postcode
        // that matches the typed one (same place), or corrects a typed postcode that is empty/invalid. Otherwise the
        // delivery address is kept as a whole: a street from one source is never combined with a postcode from another.
        [$typedPc] = customer_postcode_city_parts($postcodeCity, $iso);
        $viesRest = trim((string)($viesRaw['rest'] ?? ''));
        [$viesPc] = $viesRest !== '' ? customer_postcode_city_parts($viesRest, $iso) : [''];
        $typedValid = $typedPc !== '' && customer_postcode_format_ok($typedPc, $iso);
        $samePlace = $viesPc !== '' && (!$typedValid || $postcodeKey($typedPc) === $postcodeKey($viesPc));
        if (!$samePlace) {
            if ($viesPc !== '' && $typedValid) {
                $notes['postcode_found'] = $viesPc;
                $notes['postcode_source'] = 'vies';
                $messages[] = t('customer_verify_postcode_mismatch', ['postcode' => $viesPc]);
            }
            $suggestion['street'] = $beforeVies['street'];
            $suggestion['postcode_city'] = $beforeVies['postcode_city'];
            $viesChangedAddress = false;
        }
    }
    // pl11 guards: a suggestion may never lose information the customer record already has.
    $suggestedStreet = trim((string)$suggestion['street']);
    if ($street !== '' && $suggestedStreet !== '') {
        if ($usedRetry && !$viesChangedAddress) {
            $suggestion['street'] = $street;
        } // matched only a part of the street: keep building/extra parts
        else {
            // pl13: "Het Rondeel, Ringveste 5" / "Apt 3, Main Street 10": correct only the street segment, keep the other parts
            if (str_contains($street, ',') && !str_contains($suggestedStreet, ',')) {
                $segment = customer_street_retry_candidate($street);
                if ($segment !== '') {
                    $parts = array_map('trim', explode(',', $street));
                    $pos = array_search($segment, $parts, true);
                    if ($pos !== false) {
                        $parts[$pos] = $suggestedStreet;
                        $suggestion['street'] = implode(', ', $parts);
                        $suggestedStreet = $suggestion['street'];
                    }
                } else {
                    $suggestion['street'] = $street;
                    $suggestedStreet = $street;
                }
            }
            preg_match_all('/\d+/u', $street, $typedNumbers);
            preg_match_all('/\d+/u', $suggestedStreet, $suggestedNumbers);
            $typedCount = array_count_values($typedNumbers[0]);
            foreach (array_count_values($suggestedNumbers[0]) as $n => $cnt) {
                if ($cnt > ($typedCount[$n] ?? 0) && isset($typedCount[$n])) {
                    $suggestion['street'] = $street;
                    $suggestedStreet = $street;
                    $suggestedNumbers = $typedNumbers;
                    break;
                }
            } // pl18: never duplicate a number
            foreach ($typedNumbers[0] as $n) {
                if (!in_array($n, $suggestedNumbers[0], true)) { // never drop or change a house number
                    $typedParts = customer_split_street_number($street);
                    $foundParts = customer_split_street_number($suggestedStreet);
                    $composed = ($typedParts['number'] !== '' && $foundParts['name'] !== '') ? customer_compose_street(to_str($foundParts['name']), $typedParts) : $street;
                    preg_match_all('/\d+/u', $composed, $composedNumbers);
                    foreach ($typedNumbers[0] as $m) {
                        if (!in_array($m, $composedNumbers[0], true)) {
                            $composed = $street;
                            break;
                        }
                    } // unit/apartment/building numbers too: keep the typed street
                    $suggestion['street'] = $composed;
                    break;
                }
            }
        }
    }
    if ($postcodeCity !== '' && trim((string)$suggestion['postcode_city']) !== '') {
        [$typedPc,$typedCity] = customer_postcode_city_parts($postcodeCity, $iso);
        [$foundPc,$foundCity] = customer_postcode_city_parts((string)$suggestion['postcode_city'], $iso);
        if ($osmAddress && $typedCity !== '' && $foundCity !== '' && !customer_verification_same($typedCity, $foundCity)) {
            foreach (['city','town','village','municipality','suburb','hamlet','city_district','county','state_district','locality','borough','district','quarter','neighbourhood','province','state'] as $k) {
                if (isset($osmAddress[$k]) && customer_verification_same($typedCity, to_str($osmAddress[$k]))) {
                    $foundCity = $typedCity;
                    break;
                }
            } // typed city is one of the OSM levels: keep it
            // pl15: same postcode, typed city not found in any OSM level. Similarity only separates a typo from a case to
            // review; it never hides a difference. >= 80% (Eindhovn/Eindhoven) = normal suggestion. < 80% (Hüllhorst/
            // Schnathorst, Veldhoven/Eindhoven) = typed city kept AND the OSM city is flagged for review (city_mismatch).
            if ($foundCity !== $typedCity && $typedPc !== '' && $foundPc !== '' && $postcodeKey($typedPc) === $postcodeKey($foundPc)) {
                similar_text(customer_verification_normalize($typedCity), customer_verification_normalize($foundCity), $percent);
                if ($percent < 80.0) {
                    $notes['city_found'] = $foundCity;
                    $notes['city_source'] = 'osm';
                    $messages[] = t('customer_verify_city_mismatch', ['city' => $foundCity]);
                    $foundCity = $typedCity;
                }
            }
        }
        if ($foundCity === '') {
            $foundCity = $typedCity;
        }
        if ($typedPc !== '' && $foundPc !== '') {
            if ($postcodeKey($typedPc) === $postcodeKey($foundPc)) {
                $foundPc = $typedPc;
            } // spacing/hyphen only
            elseif (customer_postcode_format_ok($typedPc, $iso)) {
                if (!isset($notes['postcode_found'])) {
                    $notes['postcode_found'] = $foundPc;
                    $notes['postcode_source'] = $viesChangedAddress ? 'vies' : 'osm';
                    $messages[] = t('customer_verify_postcode_mismatch', ['postcode' => $foundPc]);
                }
                $foundPc = $typedPc; // a valid postcode is never replaced automatically, whatever the source
                // pl20: OSM found another postcode = another place. Its city is not mixed with the typed postcode either.
                if ($typedCity !== '' && $foundCity !== '' && !customer_verification_same($typedCity, $foundCity)) {
                    if (!isset($notes['city_found'])) {
                        $notes['city_found'] = $foundCity;
                        $notes['city_source'] = $notes['postcode_source'];
                    }
                    $foundCity = $typedCity;
                }
            }
        }
        if ($foundPc === '') {
            $foundPc = $typedPc;
        }
        $rebuilt = customer_postcode_city_format($foundPc, $foundCity, $iso);
        $suggestion['postcode_city'] = customer_verification_same($rebuilt, $postcodeCity) ? $postcodeCity : $rebuilt;
    }
    // pl20: records typed in Latin script never receive a suggestion in another script (OSM returned "Цара Душана").
    $latinOnly = static fn (string $v): bool => !preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $v);
    foreach (['street' => $street,'postcode_city' => $postcodeCity] as $field => $typedValue) {
        if ($typedValue !== '' && $latinOnly($typedValue) && !$latinOnly((string)$suggestion[$field])) {
            $suggestion[$field] = $typedValue;
        }
    }
    // pl20: a house-number letter is never added, dropped or changed ("28 B" -> "28", "3" -> "3B")
    $numberTokens = static function (string $v): array {
        preg_match_all('/(\d+)(?:\s*([A-Za-z])(?![A-Za-z]))?/u', $v, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[] = [$x[1],strtolower($x[2] ?? '')];
        }return $out;
    };
    if ($street !== '' && trim((string)$suggestion['street']) !== '' && $suggestion['street'] !== $street) {
        $found = $numberTokens((string)$suggestion['street']);
        foreach ($numberTokens($street) as [$num,$letter]) {
            foreach ($found as [$n2,$l2]) {
                if ($n2 === $num && $l2 !== $letter) {
                    $suggestion['street'] = $street;
                    break 2;
                }
            }
        }
    }
    $differences = [];
    foreach (['company','street','postcode_city','country','country_iso'] as $key) {
        $typed = to_str($input[$key] ?? ($key === 'country_iso' ? $iso : ''));
        $found = (string)$suggestion[$key];
        if ($key === 'country' && strtoupper((string)$suggestion['country_iso']) === strtoupper($iso)) {
            continue;
        }
        if ($found !== '' && !customer_verification_same($typed, $found)) {
            $differences[$key] = ['typed' => $typed,'found' => $found];
        }
    }
    $verificationSource = implode('+', $sources);
    if (($suggestion['_street_level'] ?? '') === 'street' && in_array('osm', $sources, true)) {
        $verificationSource = 'osm-street';
    }
    unset($suggestion['_street_level']);
    if ($osmAttempted && !$osmAnswered) {
        $serviceAvailable = false;
        $serviceOk = false;
    } // pl13: OSM failure is never turned into "not found" (or "verified") by a VIES answer
    return ['available' => $serviceAvailable,'verified' => $serviceOk,'message' => implode(' · ', array_unique($messages)),'suggestion' => $suggestion,'differences' => $differences,'sources' => $sources,'source' => $verificationSource,'notes' => $notes,'verified_at' => ($serviceOk && empty($notes['postcode_found']) && empty($notes['city_found'])) ? gmdate('Y-m-d H:i:s') : null]; // pl15: an unresolved postcode/city difference is never stored as verified
}
/**
 * 2.5.0: online check results are kept for 30 days per address, so the same address is never looked up twice and
 * saving a New CMR never waits for the map or VAT services. The New CMR page asks for the check in the background
 * (api-customer-verify) while the operator is still filling in the form; the save only reads this cache.
 */
function customer_verify_cache_dir(): string
{
    return to_str($GLOBALS['FN_CUSTOMER_VERIFY_CACHE_DIR'] ?? (dirname(__DIR__, 2).'/storage/verification/cache'));
}
/** @param array<mixed> $input */
function customer_verify_cache_key(array $input): string
{
    $iso = strtoupper(trim(to_str($input['country_iso'] ?? '')));
    if ($iso === '') {
        $iso = country_iso(to_str($input['country'] ?? ''));
    }
    $vat = strtoupper(preg_replace('/[\s.\-]+/', '', to_str($input['vat_number'] ?? '')) ?? '');
    $parts = [customer_verification_normalize(to_str($input['company'] ?? '')),customer_verification_normalize(to_str($input['street'] ?? '')),customer_verification_normalize(to_str($input['postcode_city'] ?? '')),$iso,$vat];
    return hash('sha256', implode('|', $parts));
}
/**
 * @param array<mixed> $input
 * @return array<mixed>|null
 */
function customer_verify_cache_get(array $input): ?array
{
    $file = customer_verify_cache_dir().'/'.customer_verify_cache_key($input).'.json';
    if (!is_file($file) || filemtime($file) < time() - 30 * 86400) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($file), true);
    return is_array($data) ? $data : null;
}
/**
 * @param array<mixed> $input
 * @param array<mixed> $result
 */
function customer_verify_cache_put(array $input, array $result): void
{
    if (empty($result['available'])) {
        return;
    } // "could not check" is never kept: the next attempt asks again
    $dir = customer_verify_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return;
    }
    @file_put_contents($dir.'/'.customer_verify_cache_key($input).'.json', json_encode($result, JSON_UNESCAPED_UNICODE), LOCK_EX);
    // the suggestion itself is what the services returned: when the operator takes it, the save finds it as checked
    if (!empty($result['differences']) && !empty($result['verified_at']) && is_array($result['suggestion'] ?? null)) {
        $sg = $result['suggestion'] + ['vat_number' => $input['vat_number'] ?? ''];
        $clean = $result;
        $clean['differences'] = [];
        @file_put_contents($dir.'/'.customer_verify_cache_key($sg).'.json', json_encode($clean, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}
/**
 * @param array<mixed> $input
 * @return array<mixed>
 */
function customer_verify_with_cache(array $input): array
{
    $cached = customer_verify_cache_get($input);
    if ($cached !== null) {
        return $cached + ['cached' => true];
    }
    $result = customer_verify_online($input);
    customer_verify_cache_put($input, $result);
    return $result;
}
