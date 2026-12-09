<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.9.0 (module B): start a new CMR from an existing shipment ("Duplicate") or from a saved shipment template.
 * Only the consignee, the cargo and the planned carrier are copied. References, planned pickup date, driver and plates
 * belong to one shipment and always start empty; the CMR date is always the date of the new save.
 */

/** the New CMR fields copied by Duplicate and stored in a template */
const SHIPMENT_COPY_FIELDS = ['company', 'street', 'postcode_city', 'country', 'pallets', 'ctn', 'gross_kg', 'net_kg_manual', 'goods', 'planned_carrier', 'instructions'];
const SHIPMENT_TEMPLATE_MAX = 200;

/**
 * @param array<mixed> $s a shipment row (get_shipment) or a template's stored values
 * @return array<string, string>
 */
function shipment_copy_values(array $s): array
{
    $out = [];
    foreach (SHIPMENT_COPY_FIELDS as $k) {
        if (array_key_exists($k, $s) && $s[$k] !== null) {
            $out[$k] = to_str($s[$k]);
        }
    }
    if (isset($out['net_kg_manual']) && (float)$out['net_kg_manual'] <= 0) {
        $out['net_kg_manual'] = '';
    }
    return $out;
}
function shipment_templates_ready(): bool
{
    return function_exists('db_column_exists') && db_column_exists('shipment_templates', 'payload');
}
/** @return list<array{id:int,name:string,company:string,pallets:string,created_by:string,updated_at:string}> */
function shipment_template_list(): array
{
    if (!shipment_templates_ready()) {
        return [];
    }
    $out = [];
    foreach (fetch_rows(pdo_query(db(), 'SELECT id,name,payload,created_by,updated_at FROM shipment_templates ORDER BY name LIMIT ' . SHIPMENT_TEMPLATE_MAX)) as $r) {
        $v = to_arr(json_decode(to_str($r['payload']), true));
        $out[] = ['id' => to_int($r['id']), 'name' => to_str($r['name']), 'company' => to_str($v['company'] ?? ''), 'pallets' => to_str($v['pallets'] ?? ''), 'created_by' => to_str($r['created_by']), 'updated_at' => to_str($r['updated_at'])];
    }
    return $out;
}
/** @return array{id:int,name:string,values:array<string,string>}|null */
function shipment_template_get(int $id): ?array
{
    if ($id <= 0 || !shipment_templates_ready()) {
        return null;
    }
    $q = db()->prepare('SELECT id,name,payload FROM shipment_templates WHERE id=?');
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) {
        return null;
    }
    return ['id' => to_int($r['id']), 'name' => to_str($r['name']), 'values' => shipment_copy_values(to_arr(json_decode(to_str($r['payload']), true)))];
}
/** a template from an existing shipment; the name must be unique (2-80 characters). Returns the new id. */
function shipment_template_save_from(string $name, string $sh, string $login): int
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
        throw new RuntimeException(t('err_template_name'));
    }
    $s = get_shipment($sh);
    if (!$s) {
        throw new RuntimeException(t('err_shipment_not_found'));
    }
    if (count(shipment_template_list()) >= SHIPMENT_TEMPLATE_MAX) {
        throw new RuntimeException(t('err_template_limit', ['max' => (string)SHIPMENT_TEMPLATE_MAX]));
    }
    $exists = db()->prepare('SELECT 1 FROM shipment_templates WHERE name=?');
    $exists->execute([$name]);
    if ($exists->fetchColumn()) {
        throw new RuntimeException(t('err_template_exists'));
    }
    db()->prepare('INSERT INTO shipment_templates(name,payload,created_by,created_at,updated_at) VALUES(?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())')
        ->execute([$name, json_encode(shipment_copy_values($s), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $login]);
    $id = (int)db()->lastInsertId();
    add_history($sh, 'Shipment template saved', null, $name, null, 'template #' . $id);
    return $id;
}
function shipment_template_delete(int $id): void
{
    $t = shipment_template_get($id);
    if ($t === null) {
        throw new RuntimeException(t('err_template_not_found'));
    }
    db()->prepare('DELETE FROM shipment_templates WHERE id=?')->execute([$id]);
    add_history(null, 'Shipment template deleted', $t['name'], null, null, 'template #' . $id);
}
