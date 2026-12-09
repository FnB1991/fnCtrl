<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/license.php'; // v1.4.0-pl6

/* postcodes that contain a space (SE/CZ/SK/GR "111 51", GB "SW1A 1AA", CA "K1A 0B1",
 * IE "D02 X285", NL "1011 AB") are recognised by the country's own pattern before the generic
 * "first word = postcode" split, so they are no longer cut in two. */
/** @return array<mixed> */
function customer_spaced_postcode_patterns(): array
{
    return [
        'SE' => '\d{3}\s\d{2}','CZ' => '\d{3}\s\d{2}','SK' => '\d{3}\s\d{2}','GR' => '\d{3}\s\d{2}',
        'GB' => '[A-Z]{1,2}\d[A-Z\d]?\s\d[A-Z]{2}','CA' => '[A-Z]\d[A-Z]\s\d[A-Z]\d','IE' => '[A-Z]\d[\dW]\s[A-Z\d]{4}',
        'NL' => '\d{4}\s[A-Z]{2}',
    ];
}
/** @return array{0:string,1:string} */
function customer_quality_split(string $value, string $iso = ''): array
{
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $value, $m)) {
        return [trim($m[1]),trim($m[2])];
    }
    $spaced = customer_spaced_postcode_patterns()[strtoupper($iso)] ?? null;
    if ($spaced !== null) {
        if (preg_match('/^('.to_str($spaced).')(?:\s+(.+))?$/iu', $value, $m)) {
            return [trim($m[1]),trim($m[2] ?? '')];
        }
    }
    if (preg_match('/^(\S+)\s+(.+)$/u', $value, $m)) {
        return [trim($m[1]),trim($m[2])];
    }
    return [$value,''];
}
/** @return array<mixed> */
function customer_postcode_formats(): array
{
    return [
          'NL' => '/^\d{4}\s[A-Z]{2}$/','SE' => '/^\d{3}\s\d{2}$/','CZ' => '/^\d{3}\s\d{2}$/','SK' => '/^\d{3}\s\d{2}$/','GR' => '/^\d{3}\s\d{2}$/',
          'PL' => '/^\d{2}-\d{3}$/','PT' => '/^\d{4}-\d{3}$/','GB' => '/^[A-Z]{1,2}\d[A-Z\d]?\s\d[A-Z]{2}$/',
          'LV' => '/^LV-\d{4}$/','RO' => '/^\d{6}$/','DE' => '/^\d{5}$/','FR' => '/^\d{5}$/','IT' => '/^\d{5}$/','ES' => '/^\d{5}$/','FI' => '/^\d{5}$/','HR' => '/^\d{5}$/','EE' => '/^\d{5}$/',
          'BE' => '/^\d{4}$/','AT' => '/^\d{4}$/','CH' => '/^\d{4}$/','DK' => '/^\d{4}$/','NO' => '/^\d{4}$/','LU' => '/^\d{4}$/','HU' => '/^\d{4}$/','SI' => '/^\d{4}$/','BG' => '/^\d{4}$/','CA' => '/^[A-Z]\d[A-Z]\s\d[A-Z]\d$/'
        ];
}
/**
 * 2.5.0: letter case. A field typed entirely in lower case ("acme gmbh", "keizersgracht 12") is put in title case;
 * street, city and country typed entirely in capitals are too. A company name in capitals is kept ("IKEA", "DHL"),
 * and anything typed in mixed case is respected, apart from legal forms, which always get their usual spelling
 * ("Acme gmbh" -> "Acme GmbH", "b.v." -> "B.V.").
 */
function customer_case_needs_fix(string $value, bool $capitalsToo): bool
{
    if (!preg_match('/\p{L}/u', $value)) {
        return false;
    }
    $lower = mb_strtolower($value, 'UTF-8');
    $upper = mb_strtoupper($value, 'UTF-8');
    if ($value === $lower) {
        return true;
    }
    // capitals: only with at least 4 letters, so "NY" or "ZA" stay as they are
    return $capitalsToo && $value === $upper && preg_match_all('/\p{L}/u', $value) >= 4;
}
/**
 * words written in lower case inside a name (never as the first word)
 *
 * @return list<string>
 */
function customer_case_particles(): array
{
    return ['van','der','den','de','het','te','ten','ter','op','aan','bij','in','en','am','an','im','auf','bei','vor','zum','zur','und','la','le','les','du','des','di','da','del','della','dos','das','do','e','y','of','the','and','sur','sous','en','à','aux','upon','on'];
}
/**
 * legal forms: lower-case key (dots and spaces kept) => usual spelling
 *
 * @return array<string,string>
 */
function customer_legal_forms(): array
{
    return ['gmbh' => 'GmbH','gmbh & co. kg' => 'GmbH & Co. KG','gmbh & co kg' => 'GmbH & Co. KG','ag' => 'AG','kg' => 'KG','ohg' => 'OHG','ug' => 'UG','e.k.' => 'e.K.','ek' => 'e.K.',
        'bv' => 'BV','b.v.' => 'B.V.','nv' => 'NV','n.v.' => 'N.V.','vof' => 'VOF','v.o.f.' => 'V.O.F.','bvba' => 'BVBA','sprl' => 'SPRL','srl' => 'SRL','s.r.l.' => 'S.r.l.','sa' => 'SA','s.a.' => 'S.A.',
        'sas' => 'SAS','sarl' => 'SARL','s.à r.l.' => 'S.à r.l.','spa' => 'SpA','s.p.a.' => 'S.p.A.','sl' => 'SL','s.l.' => 'S.L.','slu' => 'SLU','s.l.u.' => 'S.L.U.','lda' => 'Lda','lda.' => 'Lda.',
        'ltd' => 'Ltd','ltd.' => 'Ltd.','limited' => 'Limited','plc' => 'PLC','llc' => 'LLC','inc' => 'Inc','inc.' => 'Inc.','llp' => 'LLP','ab' => 'AB','oy' => 'Oy','oyj' => 'Oyj','as' => 'AS','a/s' => 'A/S','aps' => 'ApS',
        'asa' => 'ASA','kft' => 'Kft.','kft.' => 'Kft.','zrt' => 'Zrt.','zrt.' => 'Zrt.','sro' => 's.r.o.','s.r.o.' => 's.r.o.','a.s.' => 'a.s.','sp. z o.o.' => 'Sp. z o.o.','sp. z o. o.' => 'Sp. z o.o.','sp.z o.o.' => 'Sp. z o.o.','sp z oo' => 'Sp. z o.o.',
        'd.o.o.' => 'd.o.o.','doo' => 'd.o.o.','se' => 'SE','co.' => 'Co.','& co.' => '& Co.','corp' => 'Corp','corp.' => 'Corp.'];
}
function customer_title_word(string $word, bool $first): string
{
    if ($word === '') {
        return $word;
    }
    $lower = mb_strtolower($word, 'UTF-8');
    if (!$first && in_array($lower, customer_case_particles(), true)) {
        return $lower;
    }
    if (preg_match("/^'s-/u", $lower)) {
        return "'s-".customer_title_word(mb_substr($lower, 3), true);
    } // 's-Hertogenbosch
    // capitalise after hyphens and apostrophes inside a word: Saint-Denis, D'Arcy; keep "Str." and numbers as they are
    $out = preg_replace_callback("/(^|[-'’\/(])(\p{L})/u", static fn (array $m): string => $m[1].mb_strtoupper($m[2], 'UTF-8'), $lower) ?? $lower;
    // house numbers with a letter: 12a stays 12a; Roman numerals in street names (Ii -> II)
    if (preg_match('/^(i|ii|iii|iv|vi|vii|viii|ix|xi|xii)$/u', $lower)) {
        return mb_strtoupper($lower, 'UTF-8');
    }
    return $out;
}
function customer_title_case(string $value): string
{
    $parts = preg_split('/(\s+)/u', $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];
    $out = '';
    $first = true;
    foreach ($parts as $p) {
        if ($p === '' || preg_match('/^\s+$/u', $p)) {
            $out .= $p;
            continue;
        }$out .= preg_match('/\d/u', $p) ? mb_strtolower($p, 'UTF-8') : customer_title_word($p, $first);
        $first = false;
    }
    return $out;
}
/** puts known legal forms at the end of a company name in their usual spelling ("acme gmbh & co. kg" -> "... GmbH & Co. KG") */
function customer_fix_legal_forms(string $company): string
{
    $forms = customer_legal_forms();
    uksort($forms, static fn ($a, $b) => mb_strlen((string)$b) <=> mb_strlen((string)$a));
    $rest = $company;
    $tail = '';
    for ($i = 0;$i < 3;$i++) {
        $hit = false;
        foreach ($forms as $key => $canonical) {
            if (preg_match('/^(.*?[^\s,])([\s,]+)'.preg_quote((string)$key, '/').'$/iu', $rest, $m)) {
                $tail = $m[2].$canonical.$tail;
                $rest = $m[1];
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            break;
        }
    }
    return $rest.$tail;
}
function customer_smart_case(string $field, string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return $value;
    }
    switch ($field) {
        case 'company':
            if (customer_case_needs_fix($value, false)) {
                $value = customer_title_case($value);
            }
            // "& co." may sit inside "GmbH & Co. KG", already handled by the longer key first
            return customer_fix_legal_forms($value);
        case 'street': case 'city': case 'country':
            return customer_case_needs_fix($value, true) ? customer_title_case($value) : $value;
        case 'postcode': // only real postcodes (with a digit): "Wan Chai" in a Hong Kong address is a district, not a code
            return (preg_match('/\d/', $value) && preg_match('/^[\p{L}\d \-]{2,10}$/u', $value)) ? mb_strtoupper($value, 'UTF-8') : $value;
        case 'vat_number': case 'country_iso':
            return mb_strtoupper($value, 'UTF-8');
    }
    return $value;
}
/**
 * @param array<mixed> $c
 * @return array{data:array<mixed>, changes:array<mixed>, warnings:list<string>}
 */
function customer_normalize(array $c): array
{
    $data = $c;
    $changes = [];
    $warnings = [];
    foreach (['company','street','postcode_city','country','country_iso','vat_number'] as $f) {
        if (!array_key_exists($f, $data)) {
            continue;
        }
        $v = trim(to_str($data[$f]));
        $v = preg_replace('/\s+/u', ' ', $v) ?? $v;
        $v = preg_replace('/\s+,/u', ',', $v) ?? $v;
        $v = preg_replace('/,(?=\S)/u', ', ', $v) ?? $v;
        $data[$f] = $v;
    }
    foreach (['company' => 'company','street' => 'street','country' => 'country','vat_number' => 'vat_number','country_iso' => 'country_iso'] as $f => $kind) {
        if (isset($data[$f]) && is_string($data[$f])) {
            $data[$f] = customer_smart_case($kind, $data[$f]);
        }
    }
    if (isset($data['vat_number']) && is_string($data['vat_number'])) {
        $data['vat_number'] = preg_replace('/[\s.\-]+/u', '', $data['vat_number']) ?? $data['vat_number'];
    }
    $iso = strtoupper((string)($data['country_iso'] ?? ''));
    $pc = (string)($data['postcode_city'] ?? '');
    if ($pc !== '') {
        [$postal,$city] = customer_quality_split($pc, $iso);
        $postal = customer_smart_case('postcode', trim($postal));
        $city = customer_smart_case('city', $city);
        $uppercasePostal = in_array($iso, ['NL','GB','CA','IE','MT','LV'], true)
            || (in_array($iso, ['PL','PT'], true) && preg_match('/^[0-9\s-]+$/', $postal));
        if ($uppercasePostal) {
            $postal = strtoupper($postal);
        }
        $prefixIso = ['DE-' => ['DE','/^\\d{5}$/'],'D-' => ['DE','/^\\d{5}$/'],'B-' => ['BE','/^\\d{4}$/'],'FI-' => ['FI','/^\\d{5}$/'],'F-' => ['FR','/^\\d{5}$/'],'NL-' => ['NL','/^\\d{4}[A-Z]{2}$/'],'A-' => ['AT','/^\\d{4}$/'],'CH-' => ['CH','/^\\d{4}$/'],'S-' => ['SE','/^\\d{5}$/'],'DK-' => ['DK','/^\\d{4}$/'],'I-' => ['IT','/^\\d{5}$/'],'E-' => ['ES','/^\\d{5}$/'],'P-' => ['PT','/^\\d{4}-\\d{3}$/'],'PL-' => ['PL','/^\\d{2}-?\\d{3}$/'],'CZ-' => ['CZ','/^\\d{5}$/'],'EL ' => ['GR','/^\\d{5}$/']];
        foreach ($prefixIso as $prefix => $rule) {
            if ($iso === $rule[0] && str_starts_with($postal, $prefix)) {
                $candidate = trim(substr($postal, strlen($prefix)));
                if (preg_match($rule[1], $candidate)) {
                    $postal = $candidate;
                    break;
                }
            }
        }
        $postal = preg_replace('/^(\d{2})-\s+(\d{3})$/', '$1-$2', $postal) ?? $postal;
        if ($iso === 'NL' && preg_match('/^(\d{4})$/', $postal) && preg_match('/^([A-Z]{2})\s+(.+)$/u', $city, $m)) {
            $postal .= ' '.$m[1];
            $city = $m[2];
        }
        if ($iso === 'NL' && preg_match('/^(\d{4})([A-Z]{2})$/', $postal, $m)) {
            $postal = $m[1].' '.$m[2];
        }
        if (in_array($iso, ['SE','CZ','SK','GR'], true) && preg_match('/^\d{5}$/', $postal)) {
            $postal = substr($postal, 0, 3).' '.substr($postal, 3, 2);
        }
        if ($iso === 'PL') {
            $postal = preg_replace('/^(\d{2})-?\s?(\d{3})$/', '$1-$2', $postal) ?? $postal;
        }
        if ($iso === 'GB' && preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)(\d[A-Z]{2})$/', $postal, $m)) {
            $postal = $m[1].' '.$m[2];
        }
        if ($iso === 'LV' && preg_match('/^\d{4}$/', $postal)) {
            $postal = 'LV-'.$postal;
        }
        if ($iso === 'RO' && preg_match('/^\d{5}$/', $postal)) {
            $postal = '0'.$postal;
        }
        if ($iso === 'CA') {
            $postal = preg_replace('/^[A-Z]{2}\s+/', '', $postal) ?? $postal;
            if (preg_match('/^([A-Z]\d[A-Z])\s?(\d[A-Z]\d)$/', $postal, $m)) {
                $postal = $m[1].' '.$m[2];
            }
        }
        $formats = customer_postcode_formats();
        if (isset($formats[$iso]) && !preg_match(to_str($formats[$iso]), $postal)) {
            $warnings[] = 'postcode_invalid';
        }
        if ($postal !== '' && $city !== '') {
            $data['postcode_city'] = $postal.' - '.$city;
        } elseif ($postal !== '') {
            $data['postcode_city'] = $postal;
        }
    }
    if (in_array($iso, ['DE','AT','CH'], true) && isset($data['street'])) {
        $street = (string)$data['street'];
        $street = preg_replace('/\bstr\.?(?=\s*\d)/iu', 'Str.', $street) ?? $street;
        $street = preg_replace('/\bStr\.(?=\d)/u', 'Str. ', $street) ?? $street;
        $data['street'] = $street;
    }
    $street = (string)($data['street'] ?? '');
    $city = customer_quality_split((string)($data['postcode_city'] ?? ''), strtoupper((string)($data['country_iso'] ?? '')))[1];
    if ($street !== '' && !preg_match('/\d/u', $street)) {
        $warnings[] = 'street_no_number';
    }
    if ($street !== '' && $city !== '' && mb_strtolower(trim($street), 'UTF-8') === mb_strtolower(trim($city), 'UTF-8')) {
        $warnings[] = 'street_is_city';
    }
    if ($city !== '' && preg_match('/^[A-Z]{1,2}\s+.+$/iu', $city) && !preg_match('/^(La|Le|El|Il|De|Den|St|Les|Los|Las|Am)\s/iu', $city)) {
        $warnings[] = 'split_city';
    }
    if (isset($c['country_iso']) && $iso !== '' && $iso !== strtoupper(to_str($c['country_iso']))) {
        $data['country_iso'] = $iso;
    }
    foreach ($c as $k => $v) {
        if (array_key_exists($k, $data) && $v !== $data[$k]) {
            $changes[$k] = [$v,$data[$k]];
        }
    }
    return ['data' => $data,'changes' => $changes,'warnings' => array_values(array_unique($warnings))];
}
/** @param array<mixed> $c */
function customer_identity_key(array $c): string
{
    $normal = static function (string $s, bool $compact = false): string {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = str_replace('ß', 'ss', $s);
        $s = preg_replace('/straße|strasse|str\.?|str\b/u', 'str', $s) ?? $s;
        if (class_exists('Normalizer')) {
            $decomp = Normalizer::normalize($s, Normalizer::FORM_D);
            if (is_string($decomp)) {
                $s = $decomp;
            }
            $s = preg_replace('/\\p{Mn}+/u', '', $s) ?? $s;
        } else {
            $map = ['ä' => 'a','ö' => 'o','ü' => 'u','å' => 'a','é' => 'e','è' => 'e','ê' => 'e','ë' => 'e','á' => 'a','à' => 'a','â' => 'a','ã' => 'a','ç' => 'c','ñ' => 'n','í' => 'i','ì' => 'i','î' => 'i','ï' => 'i','ó' => 'o','ò' => 'o','ô' => 'o','õ' => 'o','ú' => 'u','ù' => 'u','û' => 'u','ý' => 'y','ÿ' => 'y','æ' => 'ae','œ' => 'oe'];
            $s = strtr($s, $map);
        }
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s) ?? $s;
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        return $compact ? str_replace(' ', '', $s) : trim($s);
    };
    $name = $normal(to_str($c['company'] ?? ''));
    $name = preg_replace('/\b(gmbh|ag|bv|nv|sa|s a|b v|n v|sas|sarl|srl|s r l|spa|s p a|s l|s l u|sl|slu|ltd|limited|ab|oy|oyj|as|aps|kg|lda|bvba|sprl|se|plc|llc|inc|ug|kft|doo|sro|ek)\b/u', ' ', $name) ?? $name;
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    [$postal] = customer_quality_split(to_str($c['postcode_city'] ?? ''));
    return substr($name.'|'.$normal(to_str($c['street'] ?? '')).'|'.$normal($postal, true).'|'.strtoupper(trim(to_str($c['country_iso'] ?? ''))), 0, 255);
}
function customer_quality_similarity(string $a, string $b): float
{
    $clean = static function ($s) {
        $s = mb_strtolower($s, 'UTF-8');
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
    };
    $a = $clean($a);
    $b = $clean($b);
    if ($a === $b) {
        return 1.0;
    }if ($a === '' || $b === '') {
        return 0.0;
    }similar_text($a, $b, $pct);
    return $pct / 100;
}
/** @param array<mixed> $suggested */
function customer_review_hash(string $type, array $suggested): string
{
    unset($suggested['_verified_at'],$suggested['_verified_source']);
    return hash('sha256', $type.'|'.(string)json_encode($suggested, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
function customer_review_supersede(int $customerId, ?string $keepType = null, ?string $keepHash = null): void
{
    // pl18: a new verification result replaces older open verification items of the same customer (they were produced
    // by an earlier run/logic). Duplicates, merges and decisions already taken (accepted/rejected) are not touched.
    $types = "'address_suggestion','address_not_found','postcode_mismatch','city_mismatch'";
    if ($keepType !== null && $keepHash !== null) {
        db()->prepare("UPDATE customer_review_items SET status='auto_closed',resolved_at=UTC_TIMESTAMP() WHERE customer_id=? AND status='open' AND item_type IN ($types) AND NOT (item_type=? AND suggestion_hash=?)")->execute([$customerId,$keepType,$keepHash]);
    } else {
        db()->prepare("UPDATE customer_review_items SET status='auto_closed',resolved_at=UTC_TIMESTAMP() WHERE customer_id=? AND status='open' AND item_type IN ($types)")->execute([$customerId]);
    }
}
/**
 * @param array<mixed> $current
 * @param array<mixed> $suggested
 */
function customer_review_enqueue(int $customerId, string $type, array $current, array $suggested = [], ?int $otherId = null): void
{
    if ($customerId < 1) {
        return;
    }
    $exists = db()->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
    $exists->execute(['customer_review_items']);
    if (!$exists->fetchColumn()) {
        return;
    }
    $cur = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $sug = json_encode($suggested, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $hash = customer_review_hash($type, $suggested);
    // pl18/pl19: the same result seen again after it was superseded (auto_closed) is reopened with the CURRENT values
    // (the customer may have changed in between); rejected items stay rejected
    db()->prepare("UPDATE customer_review_items SET current_value=?,suggested_value=?,other_customer_id=?,status='open',created_at=CURRENT_TIMESTAMP,resolved_at=NULL,resolved_by=NULL WHERE customer_id=? AND item_type=? AND suggestion_hash=? AND status='auto_closed'")->execute([$cur,$sug,$otherId,$customerId,$type,$hash]);
    db()->prepare('INSERT IGNORE INTO customer_review_items(customer_id,other_customer_id,item_type,current_value,suggested_value,suggestion_hash) VALUES(?,?,?,?,?,?)')->execute([$customerId,$otherId,$type,$cur,$sug,$hash]);
}
/**
 * @param array<mixed> $candidate
 * @param array<mixed> $existing
 */
function customer_quality_is_suspect(array $candidate, array $existing): bool
{
    $name = customer_quality_similarity(to_str($candidate['company'] ?? ''), to_str($existing['company'] ?? ''));
    $addr = customer_quality_similarity(to_str($candidate['street'] ?? '').' '.to_str($candidate['postcode_city'] ?? ''), to_str($existing['street'] ?? '').' '.to_str($existing['postcode_city'] ?? ''));
    $sameAddress = customer_quality_similarity(to_str($candidate['street'] ?? ''), to_str($existing['street'] ?? '')) >= .99
        && customer_quality_similarity(to_str($candidate['postcode_city'] ?? ''), to_str($existing['postcode_city'] ?? '')) >= .99;
    // Same physical address with a different legal entity is review-only, never an automatic merge.
    return ($name >= .85 && $addr >= .85) || ($addr >= .93 && $name >= .5) || ($sameAddress && $name < .99);
}
/**
 * @param array<mixed> $c
 * @return array<mixed>
 */
function customer_quality_find_suspects(array $c, int $excludeId = 0): array
{
    $q = db()->prepare('SELECT id,company,street,postcode_city,country_iso FROM customers WHERE active=1 AND country_iso=? AND id<>? ORDER BY id DESC LIMIT 1000');
    $q->execute([strtoupper(to_str($c['country_iso'] ?? '')),$excludeId]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ns = customer_quality_similarity(to_str($c['company']), to_str($r['company']));
        $as = customer_quality_similarity(to_str($c['street']).' '.to_str($c['postcode_city']), to_str($r['street']).' '.to_str($r['postcode_city']));
        if (customer_quality_is_suspect($c, $r)) {
            $out[] = $r + ['name_score' => $ns,'address_score' => $as];
        }
    }return $out;
}
/**
 * @param array<mixed> $data
 * @return array<mixed>
 */
function customer_quality_apply(array $data, int $id = 0, string $source = 'manual'): array
{
    $normalized = customer_normalize($data);
    $enabled = setting('customer_auto_normalize', '1') === '1';
    $result = $normalized;
    if (!$enabled) {
        $result['data'] = $data;
        if ($normalized['changes']) {
            $result['warnings'] = array_values(array_unique(array_merge($result['warnings'], ['postcode_invalid'])));
        }
    }
    if ($id > 0) {
        foreach ($result['warnings'] as $w) {
            customer_review_enqueue($id, $w, $data, ($enabled ? [] : $normalized['data']));
        }
        if (!$enabled && $normalized['changes']) {
            customer_review_enqueue($id, 'postcode_invalid', $data, $normalized['data']);
        }
    }
    return $result;
}

/** @param array<mixed> $data */
function customer_quality_record_review(int $id, array $data, string $source = ''): void
{
    if ($id < 1) {
        return;
    }
    $normalized = customer_normalize($data);
    $auto = setting('customer_auto_normalize', '1') === '1';
    foreach ($normalized['warnings'] as $warning) {
        customer_review_enqueue($id, $warning, $data, []);
    }
    if (!$auto && $normalized['changes']) {
        customer_review_enqueue($id, 'postcode_invalid', $data, $normalized['data']);
    }
}
/** @param array<mixed> $data */
function customer_quality_store_key(int $id, array $data): void
{
    if ($id > 0 && db_column_exists('customers', 'identity_key')) {
        db()->prepare('UPDATE customers SET identity_key=? WHERE id=?')->execute([customer_identity_key($data),$id]);
    }
}
/** @return array<mixed> */
function customer_quality_rebuild_keys(int $limit = 200, int $after = 0): array
{
    $limit = max(1, min(200, $limit));
    $q = db()->prepare('SELECT id,company,street,postcode_city,country_iso FROM customers WHERE identity_key IS NULL OR identity_key=\'\' ORDER BY id LIMIT '.$limit);
    $q->execute();
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $up = db()->prepare('UPDATE customers SET identity_key=? WHERE id=?');
    foreach ($rows as $r) {
        $up->execute([customer_identity_key($r),(int)$r['id']]);
    }
    return ['processed' => count($rows),'last_id' => $rows ? (int)end($rows)['id'] : $after,'done' => count($rows) < $limit];
}



function customer_review_resolve(int $reviewId, string $status): void
{
    if (!in_array($status, ['accepted','rejected','auto_closed'], true)) {
        throw new InvalidArgumentException('Invalid review status');
    }
    db()->prepare('UPDATE customer_review_items SET status=?,resolved_at=UTC_TIMESTAMP(),resolved_by=? WHERE id=? AND status=\'open\'')
        ->execute([$status,to_int(current_user()['id'] ?? 0),$reviewId]);
}
function customer_merge_records(int $sourceId, int $targetId): void
{
    if ($sourceId < 1 || $targetId < 1 || $sourceId === $targetId) {
        throw new RuntimeException(t('err_merge_same_customer'));
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM customers WHERE id IN (?,?) ORDER BY id FOR UPDATE');
        $q->execute([$sourceId,$targetId]);
        $rows = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int)$r['id']] = $r;
        }
        if (!isset($rows[$sourceId],$rows[$targetId])) {
            throw new RuntimeException(t('err_customer_not_found'));
        }
        $source = $rows[$sourceId];
        $target = $rows[$targetId];
        if ((int)$source['active'] !== 1) {
            throw new RuntimeException(t('err_merge_source_inactive'));
        }
        if ((int)$target['active'] !== 1) {
            throw new RuntimeException(t('err_merge_target_inactive'));
        }
        // Only the foreign key is relinked. Historical shipment snapshots are intentionally untouched.
        $pdo->prepare('UPDATE shipments SET customer_id=? WHERE customer_id=?')->execute([$targetId,$sourceId]);
        $relinked = (int)pdo_query($pdo, 'SELECT ROW_COUNT()')->fetchColumn();
        $pdo->prepare('UPDATE customers SET active=0 WHERE id=?')->execute([$sourceId]);
        $after = $source;
        $after['active'] = 0;
        add_history(null, 'Customer merged', $source, $after, null, 'customer #'.$sourceId.' merged into customer #'.$targetId.'; shipments relinked by customer_id only', 'web');
        add_history(null, 'Customer merge target', null, ['customer_id' => $targetId,'relinked_shipments' => $relinked], null, 'target of merge from customer #'.$sourceId.'; shipments relinked: '.$relinked, 'web');
        $pdo->prepare("UPDATE customer_review_items SET status='accepted',resolved_at=UTC_TIMESTAMP(),resolved_by=? WHERE status='open' AND (customer_id=? OR other_customer_id=?)")
            ->execute([to_int(current_user()['id'] ?? 0),$sourceId,$sourceId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
}
function customer_undo_auto_event(int $historyId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM history WHERE id=? FOR UPDATE');
        $q->execute([$historyId]);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        if (!$event || ($event['source'] ?? '') !== 'auto') {
            throw new RuntimeException(t('err_undo_only_automatic'));
        }
        if (!in_array(to_str($event['event_type']), ['Customer updated','Customer address normalized'], true)) {
            throw new RuntimeException(t('err_undo_not_possible'));
        }
        if (!preg_match('/customer #(\d+)/', to_str($event['details']), $m)) {
            throw new RuntimeException(t('err_undo_no_customer'));
        }
        $id = (int)$m[1];
        $before = json_decode(to_str($event['previous_value']), true);
        $after = json_decode(to_str($event['new_value']), true);
        if (!is_array($before) || !is_array($after)) {
            throw new RuntimeException(t('err_undo_no_values'));
        }
        $curQ = $pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');
        $curQ->execute([$id]);
        $current = $curQ->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            throw new RuntimeException(t('err_customer_gone'));
        }
        foreach ($after as $field => $value) {
            if (array_key_exists($field, $current)) {
                $now = $current[$field];
                if (($now === null) !== ($value === null) || ($now !== null && to_str($now) !== to_str($value))) {
                    throw new RuntimeException(t('err_undo_customer_changed'));
                }
            }
        }
        $fields = ['company','street','postcode_city','country','country_iso','vat_number','active'];
        $sets = [];
        $vals = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $before) && db_column_exists('customers', $field)) {
                $sets[] = $field.'=?';
                $vals[] = $before[$field];
            }
        }
        if (!$sets) {
            throw new RuntimeException(t('err_undo_no_fields'));
        }
        if (db_column_exists('customers', 'identity_key')) {
            $sets[] = 'identity_key=?';
            $vals[] = customer_identity_key(array_merge($current, $before));
        }
        $vals[] = $id;
        $pdo->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($vals);
        add_history(null, 'Customer undo', $current, $before, null, 'undo of history event #'.$historyId.' for customer #'.$id, 'web');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
}


/**
 * @param array<mixed> $row
 * @param array<mixed> $notes
 */
function customer_verification_clear_unresolved(array $row, array $notes): void
{
    // pl16: an unresolved postcode/city difference means the record is no longer verified. The old timestamp is cleared
    // (verified_source is kept as the last source used) and the change is logged.
    if (empty($row['verified_at']) || !db_column_exists('customers', 'verified_at')) {
        return;
    }
    db()->prepare('UPDATE customers SET verified_at=NULL WHERE id=?')->execute([to_int($row['id'])]);
    $why = array_values(array_filter([!empty($notes['postcode_found']) ? 'postcode' : '',!empty($notes['city_found']) ? 'city' : '']));
    add_history(null, 'Customer verification cleared', ['verified_at' => $row['verified_at']], ['verified_at' => null], null, 'customer #'.to_int($row['id']).' unresolved '.implode('+', $why).' difference', 'auto');
}
/** @return array<mixed> */
function customer_bulk_verify_batch(int $limit = 10, ?int $afterId = null, bool $dryRun = false): array
{
    // the batch writes (verified_at, review queue, history) -> not while read-only, not without the module (web and CLI)
    if (!$dryRun && (!license_writable() || !license_feature('verification'))) {
        return ['processed' => 0,'verified' => 0,'review' => 0,'failed' => 0,'last_id' => $afterId ?? 0,'done' => true,'disabled' => true,'license' => true];
    }
    if (setting('customer_bulk_verify', '1') !== '1') {
        return ['processed' => 0,'verified' => 0,'review' => 0,'failed' => 0,'last_id' => $afterId ?? 0,'done' => true,'disabled' => true];
    }
    $limit = max(1, min(50, $limit));
    $days = max(1, (int)setting('customer_reverify_days', '365'));
    $sql = "SELECT * FROM customers WHERE active=1 AND (verified_at IS NULL OR verified_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY))";
    $args = [];
    if ($afterId !== null) {
        $sql .= ' AND id>?';
        $args[] = $afterId;
    }
    $sql .= ' ORDER BY id LIMIT '.$limit;
    $q = db()->prepare($sql);
    $q->execute($args);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $stats = ['processed' => 0,'verified' => 0,'review' => 0,'failed' => 0,'last_id' => 0,'done' => count($rows) < $limit];
    foreach ($rows as $row) {
        if (customer_nominatim_pause_remaining() > 0) {
            $stats['done'] = false;
            break;
        }
        $stats['processed']++;
        $stats['last_id'] = (int)$row['id'];
        $v = customer_verify_online($row);
        if (empty($v['available'])) {
            $stats['failed']++;
            continue;
        }
        if (!empty($v['verified']) && empty($v['differences']) && (!empty(to_arr($v['notes'] ?? null)['postcode_found']) || !empty(to_arr($v['notes'] ?? null)['city_found']))) {
            if (!$dryRun) {
                $current = ['company' => $row['company'],'street' => $row['street'],'postcode_city' => $row['postcode_city'],'country' => $row['country'],'country_iso' => $row['country_iso']];
                $flag = [];
                if (!empty(to_arr($v['notes'] ?? null)['postcode_found'])) {
                    $flag['postcode_found'] = to_str(to_arr($v['notes'])['postcode_found']);
                    $flag['postcode_source'] = to_str(to_arr($v['notes'] ?? null)['postcode_source'] ?? 'osm');
                }
                if (!empty(to_arr($v['notes'] ?? null)['city_found'])) {
                    $flag['city_found'] = to_str(to_arr($v['notes'])['city_found']);
                    $flag['city_source'] = to_str(to_arr($v['notes'] ?? null)['city_source'] ?? 'osm');
                }
                $flagType = !empty(to_arr($v['notes'] ?? null)['postcode_found']) ? 'postcode_mismatch' : 'city_mismatch';
                customer_review_enqueue((int)$row['id'], $flagType, $current, $flag);
                customer_review_supersede((int)$row['id'], $flagType, customer_review_hash($flagType, $flag));
                customer_verification_clear_unresolved($row, to_arr($v['notes']));
            }
            $stats['review']++;
            continue;
        }
        if (!empty($v['verified']) && empty($v['differences'])) {
            if (!$dryRun) {
                customer_review_supersede((int)$row['id']); // pl18: verified clean -> older open verification items are obsolete
                $before = ['verified_at' => $row['verified_at'] ?? null,'verified_source' => $row['verified_source'] ?? null];
                $sets = [];
                $vals = [];
                if (db_column_exists('customers', 'verified_at')) {
                    $sets[] = 'verified_at=?';
                    $vals[] = $v['verified_at'] ?? gmdate('Y-m-d H:i:s');
                }
                if (db_column_exists('customers', 'verified_source')) {
                    $sets[] = 'verified_source=?';
                    $vals[] = $v['source'] ?? implode('+', to_str_list($v['sources'] ?? ['osm']));
                }
                if ($sets) {
                    $vals[] = (int)$row['id'];
                    db()->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($vals);
                }
                add_history(null, 'Customer verified', $before, ['verified_at' => $v['verified_at'] ?? null,'verified_source' => $v['source'] ?? implode('+', to_str_list($v['sources'] ?? ['osm']))], null, 'customer #'.(int)$row['id'].' verified by online services', 'auto');
            }
            $stats['verified']++;
        } else {
            if (!$dryRun) {
                $current = ['company' => $row['company'],'street' => $row['street'],'postcode_city' => $row['postcode_city'],'country' => $row['country'],'country_iso' => $row['country_iso']];
                if (!empty($v['differences'])) {
                    $suggested = to_arr($v['suggestion'] ?? []);
                    $suggested['_verified_at'] = $v['verified_at'] ?? null;
                    /* pl16: null stays null (no artificial timestamp) */ $suggested['_verified_source'] = $v['source'] ?? implode('+', to_str_list($v['sources'] ?? ['osm']));
                    if (!empty(to_arr($v['notes'] ?? null)['city_found'])) {
                        $suggested['city_found'] = to_str(to_arr($v['notes'])['city_found']);
                        $suggested['city_source'] = to_str(to_arr($v['notes'] ?? null)['city_source'] ?? 'osm');
                    }
                    if (!empty(to_arr($v['notes'] ?? null)['postcode_found'])) {
                        $suggested['postcode_found'] = to_str(to_arr($v['notes'])['postcode_found']);
                        $suggested['postcode_source'] = to_str(to_arr($v['notes'] ?? null)['postcode_source'] ?? 'osm');
                    } // pl12: keep the postcode difference visible
                    customer_review_enqueue((int)$row['id'], 'address_suggestion', $current, $suggested);
                    customer_review_supersede((int)$row['id'], 'address_suggestion', customer_review_hash('address_suggestion', $suggested));
                    if (!empty(to_arr($v['notes'] ?? null)['postcode_found']) || !empty(to_arr($v['notes'] ?? null)['city_found'])) {
                        customer_verification_clear_unresolved($row, to_arr($v['notes']));
                    }
                } else {
                    customer_review_enqueue((int)$row['id'], 'address_not_found', $current, []);
                    customer_review_supersede((int)$row['id'], 'address_not_found', customer_review_hash('address_not_found', []));
                }
            }
            $stats['review']++;
        }
    }
    return $stats;
}

/**
 * @param array<mixed> $before
 * @param array<mixed> $after
 */
function customer_record_auto_normalization(int $id, ?array $before, array $after, string $source = 'auto'): void
{
    if ($id < 1 || !$before) {
        return;
    }
    $fields = ['company','street','postcode_city','country','country_iso','vat_number','active'];
    $b = [];
    $a = [];
    foreach ($fields as $f) {
        $b[$f] = $before[$f] ?? null;
        $a[$f] = $after[$f] ?? null;
    }
    if ($b === $a) {
        return;
    }
    add_history(null, 'Customer address normalized', $b, $a, null, 'customer #'.$id.'; automatic normalization', $source);
}

function customer_review_type_applicable(string $type): bool
{
    return !in_array($type, ['duplicate_suspect','address_not_found','postcode_mismatch','city_mismatch'], true);
}
function customer_review_apply_item(int $reviewId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM customer_review_items WHERE id=? AND status='open' FOR UPDATE");
        $q->execute([$reviewId]);
        $item = $q->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            throw new RuntimeException(t('err_review_item_not_found'));
        }
        $suggested = json_decode(to_str($item['suggested_value']), true);
        if (to_str($item['item_type']) === 'duplicate_suspect') {
            throw new RuntimeException(t('err_review_use_merge'));
        }
        if (!customer_review_type_applicable(to_str($item['item_type']))) {
            throw new RuntimeException(t('err_review_type_not_applicable'));
        }
        if (!is_array($suggested) || !$suggested) {
            throw new RuntimeException(t('err_review_no_suggestion'));
        }
        $cq = $pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');
        $cq->execute([to_int($item['customer_id'])]);
        $before = $cq->fetch(PDO::FETCH_ASSOC);
        if (!$before) {
            throw new RuntimeException(t('err_customer_not_found'));
        }
        $allowed = ['company','street','postcode_city','country','country_iso','vat_number'];
        $sets = [];
        $values = [];
        $unresolved = !empty($suggested['postcode_found']) || !empty($suggested['city_found']);
        if ($unresolved) {
            unset($allowed[array_search('postcode_city', $allowed, true)]);
        } // pl16: a flagged postcode/city is never changed indirectly
        foreach ($allowed as $field) {
            if (array_key_exists($field, $suggested) && db_column_exists('customers', $field)) {
                $sets[] = $field.'=?';
                $values[] = $suggested[$field];
            }
        }
        if (db_column_exists('customers', 'verified_at')) { // pl17: an unresolved flag always clears verified_at, even without _verified_at
            if ($unresolved) {
                $sets[] = 'verified_at=?';
                $values[] = null;
            } elseif (array_key_exists('_verified_at', $suggested)) {
                $sets[] = 'verified_at=?';
                $values[] = $suggested['_verified_at'];
            }
        }
        if (!$unresolved && !empty($suggested['_verified_at']) && isset($suggested['_verified_source']) && db_column_exists('customers', 'verified_source')) {
            $sets[] = 'verified_source=?';
            $values[] = $suggested['_verified_source'];
        }
        if (db_column_exists('customers', 'identity_key')) {
            $sets[] = 'identity_key=?';
            $values[] = customer_identity_key(array_merge($before, array_intersect_key($suggested, array_flip($allowed))));
        }
        if (!$sets) {
            throw new RuntimeException(t('err_review_no_fields'));
        }
        $values[] = to_int($item['customer_id']);
        $pdo->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($values);
        $aq = $pdo->prepare('SELECT * FROM customers WHERE id=?');
        $aq->execute([to_int($item['customer_id'])]);
        $after = $aq->fetch(PDO::FETCH_ASSOC) ?: null;
        audit_party_change('customer', to_int($item['customer_id']), $before, $after, 'Customer updated', null, 'review item #'.$reviewId.' suggestion accepted');
        customer_review_resolve($reviewId, 'accepted');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
}
/**
 * 2.5.0: a saved customer that differs from the typed one only by spelling (typing error): same country, same
 * postcode, the same numbers in the street (house number), and a name and street that are nearly the same. Such a
 * match is applied automatically (the operator can undo it); anything else that is merely similar (another house
 * number, another postcode, another branch of the same company) is always left to the operator.
 *
 * @param array<mixed> $std standardized customer (company, street, postcode_city, country_iso)
 */
function customer_typo_match(array $std): ?int
{
    $iso = strtoupper(to_str($std['country_iso'] ?? ''));
    if ($iso === '' || trim(to_str($std['company'] ?? '')) === '') {
        return null;
    }
    $digits = static function (string $v): string {
        preg_match_all('/\d+[a-z]?/i', $v, $m);
        return strtolower(implode(' ', $m[0]));
    };
    $postal = static fn (string $pc): string => strtoupper(preg_replace('/[\s-]+/', '', customer_quality_split($pc, $iso)[0]) ?? '');
    $typedPostal = $postal(to_str($std['postcode_city'] ?? ''));
    $typedNumbers = $digits(to_str($std['street'] ?? ''));
    if ($typedPostal === '' || $typedNumbers === '') {
        return null;
    }
    $q = db()->prepare('SELECT id,company,street,postcode_city FROM customers WHERE active=1 AND country_iso=? ORDER BY id LIMIT 2000');
    $q->execute([$iso]);
    $best = null;
    $bestScore = 0.0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($postal((string)$r['postcode_city']) !== $typedPostal || $digits((string)$r['street']) !== $typedNumbers) {
            continue;
        }
        $name = customer_quality_similarity(to_str($std['company']), to_str($r['company']));
        $street = customer_quality_similarity(to_str($std['street']), to_str($r['street']));
        if ($name >= .85 && $street >= .8 && $name + $street > $bestScore) {
            $best = (int)$r['id'];
            $bestScore = $name + $street;
        }
    }
    return $best;
}
/**
 * 2.5.0: field-by-field comparison of what was typed on the New CMR with the customers already saved.
 * Returns the typed values in their standardized form, and the saved customer that matches them:
 * 'exact' when it is the same customer (same identity key: name without legal form, street, postcode, country),
 * 'similar' when only a likely duplicate exists (same name with another address, or the same address with a
 * slightly different name). For each field: typed (standardized), saved, and whether they are equal.
 *
 * @param array<mixed> $typed company, street, postcode_city, country, country_iso, vat_number
 * @return array<mixed>
 */
function customer_match_report(array $typed): array
{
    $fields = ['company','street','postcode_city','country','vat_number'];
    $input = [];
    foreach ($fields as $f) {
        $input[$f] = trim(to_str($typed[$f] ?? ''));
    }
    $input['country_iso'] = strtoupper(trim(to_str($typed['country_iso'] ?? '')));
    if ($input['country_iso'] === '' && $input['country'] !== '') {
        $input['country_iso'] = country_iso($input['country']);
    }
    $normalized = setting('customer_auto_normalize', '1') === '1' ? customer_normalize($input) : ['data' => $input,'warnings' => []];
    $std = $normalized['data'];
    $standardized = [];
    foreach ($fields as $f) {
        if (to_str($std[$f] ?? '') !== $input[$f]) {
            $standardized[] = $f;
        }
    }
    $report = ['standardized' => $std,'changed' => $standardized,'warnings' => $normalized['warnings'],'match' => null];
    if ($std['company'] === '' || ($std['street'] === '' && $std['postcode_city'] === '')) {
        return $report;
    }
    $row = null;
    $kind = '';
    $id = find_matching_customer($std);
    if ($id !== null) {
        $q = db()->prepare('SELECT * FROM customers WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $kind = 'exact';
    }
    if ($row === null && setting('customer_auto_reuse', '1') === '1' && ($tid = customer_typo_match($std)) !== null) {
        $q = db()->prepare('SELECT * FROM customers WHERE id=?');
        $q->execute([$tid]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $kind = 'typo';
    }
    if ($row === null && $std['country_iso'] !== '' && setting('customer_auto_reuse', '1') === '1') {
        $best = null;
        $bestScore = 0.0;
        foreach (customer_quality_find_suspects($std) as $s) {
            $score = to_float(to_arr($s)['name_score']) + to_float(to_arr($s)['address_score']);
            if ($score > $bestScore) {
                $best = $s;
                $bestScore = $score;
            }
        }
        if ($best !== null) {
            $q = db()->prepare('SELECT * FROM customers WHERE id=?');
            $q->execute([to_int(to_arr($best)['id'])]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            $kind = 'similar';
        }
    }
    if ($row === null) {
        return $report;
    }
    $saved = $row;
    if (setting('customer_auto_normalize', '1') === '1') {
        $n = customer_normalize(array_intersect_key($row, array_flip(array_merge($fields, ['country_iso']))));
        $saved = array_merge($row, $n['data']);
    }
    $cmp = [];
    foreach ($fields as $f) {
        if ($f === 'vat_number' && !array_key_exists('vat_number', $row)) {
            continue;
        }
        $a = to_str($std[$f] ?? '');
        $b = to_str($saved[$f] ?? '');
        // an empty typed VAT number is not a difference: the saved one is simply used
        $same = $f === 'vat_number' && $a === '' ? true : customer_verification_same_text($a, $b);
        $cmp[$f] = ['typed' => $a,'saved' => $b,'same' => $same,'exact' => $a === $b];
    }
    $report['match'] = ['id' => to_int($row['id']),'kind' => $kind,'fields' => $cmp,'saved' => array_intersect_key($saved, array_flip(array_merge($fields, ['country_iso']))),
        'verified' => !empty($row['verified_at']),'differs' => array_keys(array_filter($cmp, static fn (array $c): bool => !$c['same']))];
    return $report;
}
/** equal apart from letter case, accents, spaces and punctuation */
function customer_verification_same_text(string $a, string $b): bool
{
    $clean = static function (string $s): string {
        $s = mb_strtolower($s, 'UTF-8');
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if (is_string($t) && $t !== '') {
            $s = $t;
        }return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
    };
    return $clean($a) === $clean($b);
}
/**
 * 2.5.0: standardize the customers already saved (older records typed in lower case, legal forms, postcode format).
 * The preview lists only customers that would change; nothing is written until the list is applied.
 *
 * @return list<array<mixed>>
 */
function customer_standardize_preview(int $limit = 2000): array
{
    $out = [];
    $cols = ['company','street','postcode_city','country','country_iso'];
    if (db_column_exists('customers', 'vat_number')) {
        $cols[] = 'vat_number';
    }
    $q = pdo_query(db(), 'SELECT id,'.implode(',', $cols).' FROM customers ORDER BY company,id');
    while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
        $before = array_intersect_key($r, array_flip($cols));
        $after = customer_normalize($before)['data'];
        $changed = [];
        foreach ($cols as $f) {
            if (to_str($after[$f] ?? '') !== to_str($before[$f] ?? '')) {
                $changed[] = $f;
            }
        }
        if ($changed) {
            $out[] = ['id' => to_int($r['id']),'before' => $before,'after' => array_intersect_key($after, array_flip($cols)),'fields' => $changed];
        }
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}
/**
 * Applies a preview. A customer changed by someone else since the preview was made is skipped.
 *
 * @param list<array<mixed>> $rows
 */
function customer_standardize_apply(array $rows): int
{
    $pdo = db();
    $done = 0;
    foreach ($rows as $row) {
        $id = to_int($row['id'] ?? 0);
        $before = (array)($row['before'] ?? []);
        $after = (array)($row['after'] ?? []);
        if ($id <= 0 || !$after) {
            continue;
        }
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $cur = $q->fetch(PDO::FETCH_ASSOC);
            $stale = !$cur;
            if ($cur) {
                foreach ($before as $f => $v) {
                    if (to_str($cur[$f] ?? '') !== to_str($v)) {
                        $stale = true;
                        break;
                    }
                }
            }
            if ($stale) {
                $pdo->rollBack();
                continue;
            }
            $sets = [];
            $params = [];
            foreach ($after as $f => $v) {
                if (!in_array($f, ['company','street','postcode_city','country','country_iso','vat_number'], true)) {
                    continue;
                }$sets[] = $f.'=?';
                $params[] = to_str($v);
            }
            if (db_column_exists('customers', 'identity_key')) {
                $sets[] = 'identity_key=?';
                $params[] = customer_identity_key($after);
            }
            $params[] = $id;
            $pdo->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($params);
            $q = $pdo->prepare('SELECT * FROM customers WHERE id=?');
            $q->execute([$id]);
            audit_party_change('customer', $id, $cur, $q->fetch(PDO::FETCH_ASSOC) ?: null, 'Customer updated', null, 'Customer details standardized');
            $pdo->commit();
            $done++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $e;
        }
    }
    return $done;
}
