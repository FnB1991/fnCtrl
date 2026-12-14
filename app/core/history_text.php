<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
/**
 * one place that turns stored History rows into text in the signed-in user's language.
 *
 * History rows are append-only (database triggers) and keep their original English event type and details text, which
 * stay the canonical audit record and are what exports and support see. Nothing in the database is rewritten. Every
 * screen that shows History (History timeline, technical table, shipment detail, global search) renders through the
 * functions below:
 *   - history_event_registry()  every event type the application writes, its label key and its category;
 *   - history_detail_text()     the details sentence, rebuilt in the user's language from the known templates
 *                               (current and legacy, including old Portuguese ones); unknown text is shown as stored;
 *   - history_payload_text()    the before/after snapshots as "Field: value" pairs with translated field names;
 *   - history_value_text()      one field value (status, yes/no, dates, carrier "to define"…).
 * tests/v230_i18n_history_test.php checks that every event type written by the code is in the registry and that every
 * details template written by the code is recognised.
 */

/** @return array<string,array{0:string,1:string}> event type => [label key, category session|system|operational] */
function history_event_registry(): array
{
    /** @var array<string,array{0:string,1:string}>|null $r */
    static $r = null;
    if ($r !== null) {
        return $r;
    }
    $session = [
        'Login' => 'event_login','Login locked' => 'event_login_locked','Login blocked' => 'event_login_blocked','Login refused' => 'event_login_refused',
        'Login attempts unblocked' => 'event_login_unblocked','Logout' => 'event_logout','Session expired' => 'event_session_expired',
        '2FA enabled' => 'event_2fa_enabled','2FA disabled' => 'event_2fa_disabled','2FA reset via CLI' => 'event_2fa_reset_cli','2FA locked' => 'event_2fa_locked',
        'Trusted device removed' => 'event_trusted_device_removed','All trusted devices removed' => 'event_all_trusted_devices_removed',
        'Password changed' => 'event_password_changed','Password reset' => 'event_password_reset','Temporary password generated' => 'event_temporary_password_generated',
        'Licence offline warning sent' => 'event_license_offline_warning','Password reset requested' => 'event_password_reset_requested','Password reset limited' => 'event_password_reset_limited',
        'Password reset by e-mail link' => 'event_password_reset_by_link','Password set from invitation' => 'event_password_set_from_invitation',
    ];
    $system = [
        'Settings changed' => 'event_settings_changed','Security setting changed' => 'event_security_setting_changed','Customer quality setting changed' => 'event_customer_quality_setting_changed',
        'User created' => 'event_user_created','Protected user added' => 'event_protected_user_added','Protected user removed' => 'event_protected_user_removed',
        'User deleted' => 'event_user_deleted','User profile updated' => 'event_user_profile_updated','User permissions changed' => 'event_user_permissions_changed',
        'User status changed' => 'event_user_status_changed','User role changed' => 'event_user_role_changed',
        'Role created' => 'event_role_created','Role renamed' => 'event_role_renamed','Role deleted' => 'event_role_deleted','Role permissions changed' => 'event_role_permissions_changed',
        'Maintenance enabled' => 'event_maintenance_enabled','Maintenance disabled' => 'event_maintenance_disabled',
        'System update started' => 'event_system_update_started','System update applied' => 'event_system_update_applied','System update migration_failed' => 'event_system_update_migration_failed',
        'System update failed' => 'event_system_update_failed','System update rolled back' => 'event_system_update_rolled_back','System update maintenance_disabled' => 'event_system_update_maintenance_disabled',
        '2FA key missing' => 'event_2fa_key_missing','2FA key unavailable' => 'event_2fa_key_unavailable',
        'Installed' => 'event_installed','Setup wizard completed' => 'event_setup_wizard_completed','Setup wizard skipped' => 'event_setup_wizard_skipped',
        'License installed' => 'event_license_installed','License updated online' => 'event_license_updated_online','License status online' => 'event_license_status_online','License activated online' => 'event_license_activated_online','Installation registration' => 'event_installation_registration',
        'Reference format learned' => 'event_reference_format_learned','Reference format changed' => 'event_reference_format_changed',
        'CMR calibration applied' => 'event_cmr_calibration_applied','Backup created' => 'event_backup_created','Backup files failed' => 'event_backup_files_failed','Orphan files moved' => 'event_orphan_files_moved','Backup downloaded' => 'event_backup_downloaded',
        'Stale shipments cancelled' => 'event_stale_shipments_cancelled',
        'User invited' => 'event_user_invited','E-mail settings changed' => 'event_email_settings_changed','Test e-mail sent' => 'event_test_email_sent',
        'E-mail failed' => 'event_email_failed','API settings changed' => 'event_api_settings_changed','API token created' => 'event_api_token_created',
        'API token revoked' => 'event_api_token_revoked','Webhook failed' => 'event_webhook_failed',
    ];
    $operational = [
        'CMR created' => 'event_cmr_created','Correction' => 'event_correction','Planned transport updated' => 'event_planned_transport_updated',
        'SH Manual Created' => 'event_sh_manual_created','Shipment cancelled' => 'event_shipment_cancelled','Shipment loaded' => 'event_shipment_loaded',
        'Cancelled' => 'event_cancelled','Cancelled After Loading' => 'event_cancelled_after_loading','Reprint requested' => 'event_reprint_requested',
        'CMR PDF prepared' => 'event_cmr_pdf_prepared','Labels generated' => 'event_labels_generated','Loaded' => 'event_loaded',
        'Loaded with unscanned pallets' => 'event_loaded_unscanned','Loading reverted' => 'event_loading_reverted','Loading scan cancelled' => 'event_loading_scan_cancelled',
        // 2.9.0
        'Shipment template saved' => 'event_template_saved','Shipment template deleted' => 'event_template_deleted','Loading photos added' => 'event_loading_photos_added',
        'Delivery photos added' => 'event_delivery_photos_added','Proof of delivery uploaded' => 'event_pod_uploaded','Delivery confirmed' => 'event_delivery_confirmed','Delivery refused' => 'event_delivery_refused',
        'Customer created' => 'event_customer_created','Customer updated' => 'event_customer_updated','Customer active changed' => 'event_customer_active_changed',
        'Customer reused' => 'event_customer_reused','Customer address normalized' => 'event_customer_address_normalized',
        'Customer verified' => 'event_customer_verified','Customer verification failed' => 'event_customer_verification_failed',
        'Customer verification cleared' => 'event_customer_verification_cleared','Customer bulk verification' => 'event_customer_bulk_verification',
        'Customer merged' => 'event_customer_merged','Customer merge target' => 'event_customer_merge_target','Customer undo' => 'event_customer_undo',
        'Customers imported' => 'event_customers_imported',
        'Carrier created' => 'event_carrier_created','Carrier updated' => 'event_carrier_updated','Carrier active changed' => 'event_carrier_active_changed',
        'Carriers imported' => 'event_carriers_imported',
        'CMR e-mailed' => 'event_cmr_emailed','Incoming order received' => 'event_incoming_order_received','Incoming order cancelled' => 'event_incoming_order_cancelled',
        'Incoming order rejected' => 'event_incoming_order_rejected','Shipment created from incoming order' => 'event_shipment_from_incoming_order',
    ];
    $r = [];
    foreach ($session as $k => $v) {
        $r[$k] = [$v, 'session'];
    }
    foreach ($system as $k => $v) {
        $r[$k] = [$v, 'system'];
    }
    foreach ($operational as $k => $v) {
        $r[$k] = [$v, 'operational'];
    }
    return $r;
}

function history_event_label(string $event): string
{
    $r = history_event_registry();
    if (isset($r[$event])) {
        return t($r[$event][0]);
    }
    if (str_starts_with($event, 'System update ')) {
        return t('event_system_update_other', ['status' => substr($event, 14)]);
    }
    return $event;
}

function history_event_category(string $event): string
{
    return history_event_registry()[$event][1] ?? 'operational';
}

/** @return list<string> */
function history_session_event_types(): array
{
    return array_keys(array_filter(history_event_registry(), static fn (array $e): bool => $e[1] === 'session'));
}


/**
 * Field name (database column or the English label a v2.2.2+ correction writes) => translation key.
 * @return array<string,string>
 */
function history_field_keys(): array
{
    return [
        // shipment columns
        'sh' => 'hf_sh','rev' => 'revision','cmr_status' => 'cmr_status','loading_status' => 'loading_status','customer_id' => 'hf_customer_id',
        'company' => 'field_company','street' => 'field_street','postcode_city' => 'field_postcode_city','country' => 'field_country','country_iso' => 'field_iso',
        'is_amazon' => 'hf_amazon','pallets' => 'field_pallets','ctn' => 'field_quantity','gross_kg' => 'field_gross_kg','net_kg' => 'hf_net_kg','net_kg_manual' => 'hf_net_kg',
        'sh_mode' => 'hf_sh_mode','manual_reason' => 'hf_manual_reason','goods' => 'field_goods','instructions' => 'hf_instructions',
        'planned_carrier' => 'field_planned_carrier','loaded_carrier' => 'field_carrier','truck_plate' => 'field_truck_plate','load_notes' => 'field_load_notes',
        'seal_no' => 'hf_seal_no','load_photo' => 'hf_load_photo','cmr_date' => 'field_cmr_date',
        'planned_pickup_date' => 'field_planned_pickup_date','planned_driver_name' => 'field_planned_driver_name','planned_truck_plate' => 'field_planned_truck_plate','planned_trailer_plate' => 'field_planned_trailer_plate',
        'printed_at' => 'hf_printed_at','printed_by' => 'hf_printed_by','printed_recorded_by' => 'hf_printed_recorded_by',
        'loaded_at' => 'hf_loaded_at','loaded_at_local' => 'hf_loaded_at','loaded_by' => 'hf_loaded_by','loaded_recorded_at' => 'hf_loaded_recorded_at','loaded_recorded_by' => 'hf_loaded_recorded_by',
        'loaded_source' => 'hf_source','loading_event_id' => 'event_id','last_change_at' => 'hf_last_change_at','last_change_by' => 'hf_last_change_by',
        'cancelled_at' => 'hf_cancelled_at','cancelled_by' => 'hf_cancelled_by','cancel_reason' => 'cancel_reason',
        // references
        'position' => 'th_position','crn' => 'th_crn','crn_display' => 'th_crn','po' => 'th_po','typed' => 'th_crn','ref_type' => 'hf_ref_type','ref_value' => 'th_crn','active_ref' => 'active',
        // customers and carriers
        'vat_number' => 'vat_number','active' => 'active','name' => 'name','contact' => 'contact','phone' => 'phone','email' => 'email','notes' => 'notes',
        'verified_at' => 'hf_verified_at','verified_source' => 'hf_verified_source','identity_key' => 'hf_identity_key','created_at' => 'hf_created_at',
        // loading / scans / imports / misc
        'scanned' => 'hf_scanned','total' => 'hf_total','pallets_reset' => 'hf_pallets_reset','rows' => 'hf_rows','kind' => 'hf_document',
        'created' => 'hf_created','updated' => 'hf_updated','skipped' => 'hf_skipped','unchanged' => 'hf_unchanged','errors' => 'hf_errors',
        'relinked_shipments' => 'hf_relinked_shipments','version' => 'hf_version','admin' => 'hf_admin','demo' => 'hf_demo','from' => 'hf_from','to' => 'hf_to',
        'detail' => 'th_details','update_id' => 'hf_update_id','sender_name' => 'hf_sender_name','sh_prefix' => 'hf_sh_prefix',
        'stale_days' => 'hf_stale_days','count' => 'hf_count','file' => 'hf_file',
        // English labels written by shipment_correction_diff() (2.2.2+)
        'Company' => 'field_company','Street' => 'field_street','Postcode / city' => 'field_postcode_city','Country' => 'field_country','Country code' => 'field_iso',
        'Amazon shipment' => 'hf_amazon','Pallets' => 'field_pallets','Cartons' => 'field_quantity','Gross weight (kg)' => 'field_gross_kg','Net weight (kg)' => 'hf_net_kg',
        'Goods' => 'field_goods','Instructions' => 'hf_instructions','Planned carrier' => 'field_planned_carrier','Customer VAT number' => 'vat_number','References' => 'hf_references',
        'Planned pickup date' => 'field_planned_pickup_date','Planned driver' => 'field_planned_driver_name','Planned truck plate' => 'field_planned_truck_plate','Planned trailer plate' => 'field_planned_trailer_plate',
    ];
}

function history_field_label(string $field): string
{
    $keys = history_field_keys();
    return isset($keys[$field]) ? t($keys[$field]) : $field;
}

/** One stored value in the user's language. */
function history_value_text(string $key, mixed $value): string
{
    if ($key === 'active') {
        return ($value === null || $value === '') ? '—' : (to_int($value) === 1 ? t('status_active') : t('status_inactive'));
    }
    if ($key === 'ctn') {
        return ($value === null || $value === '') ? '—' : qty_label(to_int($value));
    } // 2.4.0 (review L8)
    if (in_array($key, ['loaded_carrier', 'planned_carrier', 'Planned carrier'], true) && trim(to_str($value)) === '') {
        return t('to_define');
    }
    if ($value === null || $value === '' || $value === '—') {
        return '—';
    }
    if (is_bool($value)) {
        return $value ? t('hv_yes') : t('hv_no');
    }
    if (in_array($key, ['is_amazon', 'demo', 'Amazon shipment'], true)) {
        $v = strtolower(to_str($value));
        return in_array($v, ['1', 'yes', 'true'], true) ? t('hv_yes') : t('hv_no');
    }
    if (in_array($key, ['cmr_date', 'planned_pickup_date', 'Planned pickup date'], true) && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return date('d-m-Y', (int)strtotime($value));
    }
    if (in_array($key, ['printed_at', 'loaded_at', 'loaded_recorded_at', 'last_change_at', 'cancelled_at', 'verified_at', 'created_at'], true) && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $value)) {
        return fmt_local($value);
    }
    if (in_array($key, ['cmr_status', 'loading_status'], true)) {
        return history_status_text(to_str($value));
    }
    if ($key === 'sh_mode') {
        return in_array(to_str($value), ['manual', 'auto'], true) ? t('hv_sh_mode_' . to_str($value)) : to_str($value);
    }
    if ($key === 'kind') {
        return in_array(to_str($value), ['cmr', 'labels'], true) ? t('hv_kind_' . to_str($value)) : to_str($value);
    }
    if (in_array($key, ['loaded_source', 'source'], true)) {
        return history_source_text(to_str($value));
    }
    if ($key === 'country' && function_exists('country_display_name')) {
        return country_display_name(to_str($value));
    }
    if (in_array($key, ['gross_kg', 'net_kg', 'net_kg_manual', 'Gross weight (kg)', 'Net weight (kg)'], true) && is_numeric($value)) {
        return format_weight($value);
    }
    if (is_scalar($value)) {
        return (string)$value;
    }
    return '—';
}

/** Printed / Pending / Loaded / Partial / Cancelled in the user's language (raw value when unknown). */
function history_status_text(string $status): string
{
    $k = 'status_' . strtolower(trim($status));
    return in_array($k, ['status_printed', 'status_pending', 'status_loaded', 'status_partial', 'status_cancelled'], true) ? t($k) : $status;
}

function history_source_text(string $source): string
{
    $known = ['web', 'auto', 'system', 'import', 'cli', 'camera', 'manual', 'batch', 'scan'];
    return in_array($source, $known, true) ? t('hv_source_' . $source) : $source;
}

/**
 * A before/after snapshot as translated "Field: value" pairs (the technical table). Sensitive address and contact
 * fields stay masked, as before. A scalar is translated when it is one of the known stored phrases.
 */
function history_payload_text(?string $raw, string $event = ''): string
{
    if ($raw === null || $raw === '' || $raw === 'null') {
        return '—';
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return history_scalar_text($raw, $event);
    }
    $sensitive = ['street', 'address', 'postcode_city', 'postal_code', 'email', 'phone', 'recipient_address'];
    $parts = [];
    $walk = static function (array $node, string $prefix = '') use (&$walk, &$parts, $sensitive): void {
        $isList = array_is_list($node);
        foreach ($node as $k => $v) {
            $key = (string)$k;
            if (is_array($v)) {
                if ($v === []) {
                    continue;
                }
                $label = $isList ? '#' . ((int)$k + 1) : history_field_label($key);
                $walk($v, $prefix === '' ? $label : $prefix . ' › ' . $label);
                continue;
            }
            if ($v === null || $v === '') {
                continue;
            }
            $label = $isList ? '#' . ((int)$k + 1) : history_field_label($key);
            $value = in_array(strtolower($key), $sensitive, true) ? t('hv_masked') : history_value_text($key, $v);
            $parts[] = ($prefix !== '' ? $prefix . ' › ' : '') . $label . ': ' . $value;
        }
    };
    if (isset($decoded['shipment']) && is_array($decoded['shipment'])) {
        $walk($decoded['shipment']);
        if (!empty($decoded['refs']) && is_array($decoded['refs'])) {
            $walk(['References' => $decoded['refs']]);
        }
    } elseif (isset($decoded['segments']) || isset($decoded['mode'])) {
        $parts[] = function_exists('ref_describe') && isset($decoded['segments']) && is_array($decoded['segments']) ? ref_describe($decoded['segments']) : t('ref_free');
    } else {
        $walk($decoded);
    }
    return $parts ? app_relative_path_text(implode(' · ', $parts)) : '—';
}

/** Plain stored phrases that appear as before/after values. */
function history_scalar_text(string $value, string $event = ''): string
{
    /** @var array<string,string> $map */
    static $map = [
        'System settings updated' => 'hd_system_settings_updated','Manual maintenance enabled' => 'hd_manual_maintenance_enabled',
        'Manual maintenance disabled' => 'hd_manual_maintenance_disabled','TOTP enabled' => 'hd_totp_enabled','Page setup CMR' => 'hd_page_setup_cmr',
        'Page setup Label' => 'hd_page_setup_label','none' => 'hd_none',
    ];
    if (isset($map[$value])) {
        return t($map[$value]);
    }
    if (in_array($value, ['Printed', 'Pending', 'Loaded', 'Partial', 'Cancelled'], true)) {
        return history_status_text($value);
    }
    if ($event === 'Security setting changed' || $event === 'Customer quality setting changed') {
        if ($value === '1') {
            return t('hv_on');
        }
        if ($value === '0') {
            return t('hv_off');
        }
    }
    if (preg_match('/^IP=([^;]*); login=(.*)$/', $value, $m)) {
        return t('hd_ip_login', ['ip' => $m[1], 'login' => $m[2]]);
    }
    return app_relative_path_text($value);
}

/** "Pallets: 2 → 3; Planned driver: — → J. Smith" (English labels) => the same in the user's language. */
function history_diff_text(string $diff): string
{
    $labels = ['Company','Street','Postcode / city','Country code','Country','Amazon shipment','Pallets','Cartons','Gross weight (kg)','Net weight (kg)','Goods','Instructions','Planned carrier','Customer VAT number','References','Planned pickup date','Planned driver','Planned truck plate','Planned trailer plate'];
    $alt = implode('|', array_map(static fn (string $l): string => preg_quote($l, '/'), $labels));
    if (!preg_match_all('/(?:^|; )(' . $alt . '): (.*?) → (.*?)(?=; (?:' . $alt . '): |$)/su', $diff, $m, PREG_SET_ORDER)) {
        return $diff;
    }
    $out = [];
    foreach ($m as $part) {
        $label = $part[1];
        $show = static function (string $v) use ($label): string {
            if ($v === '—' || $v === '') {
                return '—';
            }
            if ($label === 'Amazon shipment') {
                return in_array(strtolower($v), ['yes', '1'], true) ? t('hv_yes') : t('hv_no');
            }
            if ($label === 'Planned pickup date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return date('d-m-Y', (int)strtotime($v));
            }
            if (in_array($label, ['Gross weight (kg)', 'Net weight (kg)'], true) && is_numeric($v)) {
                return format_weight($v);
            }
            if ($label === 'Country' && function_exists('country_display_name')) {
                return country_display_name($v);
            }
            return $v;
        };
        $out[] = history_field_label($label) . ': ' . $show($part[2]) . ' → ' . $show($part[3]);
    }
    return implode('; ', $out);
}

/** Field list "company, street, postcode_city" => translated names. */
function history_field_list_text(string $list): string
{
    $list = trim($list);
    if ($list === '' || $list === 'none') {
        return t('hd_none');
    }
    return implode(', ', array_map(static fn (string $f): string => history_field_label(trim($f)), explode(',', $list)));
}

/**
 * The details text of one History row in the user's language. Free text typed by a user (a cancellation reason,
 * a reprint reason, a manual SH reason) is kept as typed, with a translated caption.
 * @param array<mixed> $row
 */
function history_detail_text(array $row): string
{
    $details = trim(to_str($row['details'] ?? ''));
    $event = to_str($row['event_type'] ?? '');
    if ($details === '') {
        return '';
    }
    $annotation = '';
    if (preg_match('/\[responsibility:([a-z0-9._-]+)\|recorded:([a-z0-9._-]+)\]/i', $details, $m)) {
        $annotation = t('history_responsibility_detail', ['responsible' => $m[1], 'recorded_by' => $m[2]]);
        $details = trim(str_replace($m[0], '', $details), '; ');
    }
    $text = history_detail_template_text($details, $event, $row);
    if ($annotation !== '') {
        $text = $text !== '' ? $text . ' · ' . $annotation : $annotation;
    }
    return app_relative_path_text($text);
}

/**
 * @internal the template catalogue behind history_detail_text(); returns the input when nothing matches.
 * @param array<mixed> $row
 */
function history_detail_template_text(string $d, string $event, array $row = []): string
{
    if ($d === '') {
        return '';
    }
    // Shipments
    if (preg_match('/^CMR created; (\d+) pallet records created(?:; SH Manual Created: (.*))?$/su', $d, $m)) {
        return t('history_cmr_created_detail', ['count' => $m[1]]) . (isset($m[2]) && $m[2] !== '' ? ' · ' . t('hd_manual_sh_reason') . ': ' . $m[2] : '');
    }
    if (preg_match('/^Shipment corrected: (.*?)(?:; previous references preserved in history; pallet records reconciled\.)?$/su', $d, $m)) {
        return t('hd_shipment_corrected') . ': ' . history_diff_text($m[1]);
    }
    if (preg_match('/^Planned transport updated \(not printed; revision and CMR date kept\): (.*)$/su', $d, $m)) {
        return t('hd_planned_transport_updated') . ': ' . history_diff_text($m[1]);
    }
    if ($d === 'Loading registered' || str_starts_with($d, 'Loading registered;')) {
        return t('history_loading_registered');
    }
    if (preg_match('/^Confirmed with (\d+) of (\d+) pallets scanned$/', $d, $m)) {
        return t('hd_loaded_unscanned', ['scanned' => $m[1], 'total' => $m[2]]);
    }
    if (preg_match('/^Scan session cancelled by (.+)$/', $d, $m)) {
        return t('hd_scan_cancelled', ['user' => $m[1]]);
    }
    if (preg_match('/^(?:Existing customer reused|cliente existente reutilizado) \(#(\d+)\)$/iu', $d, $m)) {
        return t('customer_existing_reused', ['id' => $m[1]]);
    }
    if (preg_match('/^Stale shipment: pending for more than (\d+) days$/', $d, $m)) {
        return t('hd_stale_cancel', ['days' => $m[1]]);
    }
    // Customer and carrier audit events (audit_party_change)
    if (preg_match('/^(customer|carrier) #(\d+)(?:; (.*?))?; changed: (.*)$/su', $d, $m)) {
        $out = t($m[1] === 'customer' ? 'hd_customer_ref' : 'hd_carrier_ref', ['id' => $m[2]]);
        if ($m[3] !== '') {
            $out .= ' · ' . history_context_text($m[3]);
        }
        return $out . ' · ' . t('hd_changed_fields') . ': ' . history_field_list_text($m[4]);
    }
    if (preg_match('/^customer #(\d+) merged into customer #(\d+); shipments relinked by customer_id only$/', $d, $m)) {
        return t('hd_customer_merged', ['source' => $m[1], 'target' => $m[2]]);
    }
    if (preg_match('/^target of merge from customer #(\d+); shipments relinked: (\d+)$/', $d, $m)) {
        return t('hd_customer_merge_target', ['source' => $m[1], 'count' => $m[2]]);
    }
    if (preg_match('/^undo of history event #(\d+) for customer #(\d+)$/', $d, $m)) {
        return t('hd_customer_undo', ['event' => $m[1], 'id' => $m[2]]);
    }
    if (preg_match('/^customer #(\d+) unresolved (.+) difference$/', $d, $m)) {
        return t('hd_customer_verification_cleared', ['id' => $m[1], 'what' => $m[2]]);
    }
    if (preg_match('/^customer #(\d+) verified by online services$/', $d, $m)) {
        return t('hd_customer_verified', ['id' => $m[1]]);
    }
    if (preg_match('/^customer #(\d+); automatic normalization$/', $d, $m)) {
        return t('hd_customer_normalized', ['id' => $m[1]]);
    }
    if ($event === 'Customer verification failed') {
        if (str_contains($d, 'OSM')) {
            return t('history_verification_osm_failed');
        }
        if (str_contains($d, 'VIES')) {
            return t('history_verification_vies_failed');
        }
        return t('history_verification_transport_failed');
    }
    if ($d === 'bulk OSM verification; applied') {
        return t('hd_bulk_verification');
    }
    // Sessions and security
    /** @var array<string,string> $fixed */
    static $fixed = [
        'Successful login' => 'hd_successful_login','User logged out' => 'hd_user_logged_out','Inactivity/absolute timeout' => 'hd_session_timeout',
        'IP/login threshold reached (5 failures in 15 minutes)' => 'hd_blocked_pair','IP threshold reached (20 failures in 15 minutes)' => 'hd_blocked_ip',
        'Account threshold reached (50 failures in 15 minutes, across IPs -- possible distributed credential-stuffing attempt)' => 'hd_blocked_account',
        'Admin 2FA required but 2FA keys are unavailable on this server' => 'hd_login_refused_2fa_keys',
        'TOTP secret could not be decrypted on this server' => 'hd_totp_undecryptable','Other sessions signed out' => 'hd_other_sessions_signed_out',
        'Temporary password issued' => 'hd_temporary_password_issued','First-access wizard' => 'hd_setup_wizard','First-access wizard: sender' => 'hd_setup_wizard_sender',
        'First-access wizard: place of issue' => 'hd_setup_wizard_place','two-point calibration' => 'hd_two_point_calibration','CSV import summary' => 'hd_csv_import_summary',
        'CSV import processed; individual carrier events recorded' => 'hd_carrier_csv_processed','fnControl installed by bin/fncontrol-install.php' => 'hd_installed_cli',
        'Restore storage/secrets/totp.key from the backup, or run php bin/fncontrol-2fa-reset.php <login> for each user' => 'hd_2fa_key_missing',
        'admin_2fa_required' => 'admin_2fa_required_label','client_ip_header' => 'client_ip_header_label','backup_public_key' => 'backup_public_key_label','backup_include_files' => 'backup_include_files','Too many wrong two-step verification codes' => 'hd_2fa_locked',
        'Encrypted backup created' => 'hd_backup_created','Backup downloaded' => 'hd_backup_downloaded',
    ];
    if (isset($fixed[$d])) {
        return t($fixed[$d]);
    }
    if (preg_match('/^User ID (\d+)$/', $d, $m)) {
        return t('hd_user_id', ['id' => $m[1]]);
    }
    if (preg_match('/^Permissions for (.+)$/', $d, $m)) {
        return t('hd_permissions_for', ['login' => $m[1]]);
    }
    if (preg_match('/^Anonymized user ID (\d+); original login (.+)$/', $d, $m)) {
        return t('hd_user_anonymized', ['id' => $m[1], 'login' => $m[2]]);
    }
    if (preg_match('/^Permissions changed for role (.+)$/', $d, $m)) {
        return t('hd_role_permissions_for', ['role' => $m[1]]);
    }
    if (preg_match('/^2FA reset via CLI for (.+)$/', $d, $m)) {
        return t('hd_2fa_reset_cli', ['login' => $m[1]]);
    }
    if (preg_match('/^(.*) · (.*) · (.*) · (\d+) users · until (.*)$/u', $d, $m)) {
        return $m[1] . ' · ' . $m[2] . ' · ' . $m[3] . ' · ' . t('hd_license_users_until', ['users' => $m[4], 'until' => $m[5]]);
    }
    if ($event === 'Customer quality setting changed' || $event === 'Security setting changed' || ($event === 'Settings changed' && history_setting_label($d) !== $d)) {
        return history_setting_label($d);
    }
    if ($event === 'Reference format changed' || $event === 'Reference format learned') {
        $after = json_decode(to_str($row['new_value'] ?? ''), true);
        if (is_array($after) && function_exists('ref_describe')) {
            return isset($after['segments']) && is_array($after['segments']) ? ref_describe($after['segments']) : t('ref_free');
        }
        return $d;
    }
    // Free text typed by a user, with a caption
    if (preg_match('/(?:^|;\s*)Reason:\s*(.+)$/u', $d, $m)) {
        return t('history_reason') . ': ' . trim($m[1]);
    }
    if (in_array($event, ['Cancelled', 'Cancelled After Loading', 'Reprint requested', 'Loading reverted'], true)) {
        return t('history_reason') . ': ' . $d;
    }
    if ($event === 'SH Manual Created') {
        return t('hd_manual_sh_reason') . ': ' . $d;
    }
    if (in_array($event, ['User created', 'Role created', 'Role renamed'], true)) {
        return t('name') . ': ' . $d;
    }
    return $d;
}

/** Context part of a customer/carrier audit line. */
function history_context_text(string $context): string
{
    if (preg_match('/^created automatically by SH (.+)$/', $context, $m)) {
        return t('hd_created_by_sh', ['sh' => $m[1]]);
    }
    if (preg_match('/^Customer updated \((?:correção do SH|correction of SH) (.+)\)$/u', $context, $m)) {
        return t('hd_updated_by_correction', ['sh' => $m[1]]);
    }
    if ($context === 'CSV import') {
        return t('hd_csv_import');
    }
    if (preg_match('/^review item #(\d+) suggestion accepted$/', $context, $m)) {
        return t('hd_review_accepted', ['id' => $m[1]]);
    }
    return $context;
}

/** Setting key written as details of a setting event => its label on the Settings page. */
function history_setting_label(string $key): string
{
    $map = ['admin_2fa_required' => 'admin_2fa_required_label','verify_customers_online' => 'verify_customers_online','customer_auto_normalize' => 'customer_auto_normalize',
        'customer_auto_reuse' => 'customer_auto_reuse','customer_bulk_verify' => 'customer_bulk_verify','customer_reverify_days' => 'customer_reverify_days',
        // General Settings keys, logged as "Settings changed"
        'sender_name' => 'sender_company','sender_street' => 'sender_street','sender_postcode_city' => 'sender_postcode_city','sender_country' => 'sender_country',
        'sh_prefix' => 'sh_prefix','session_idle_minutes' => 'session_idle_minutes','session_max_hours' => 'session_max_hours','trusted_proxies' => 'trusted_proxies_label',
        'privacy_authority' => 'privacy_authority_label','reprint_search_days' => 'search_days','stale_pending_days' => 'stale_pending_days_label',
        // 2.11.2 (UI-30): settings added in 2.7.x-2.9.0 were shown as raw keys in History
        'csv_separator' => 'csv_separator_label','loading_photos_enabled' => 'loading_photos_enabled','pod_enabled' => 'pod_enabled',
        'pod_notify_email' => 'pod_notify_email','pwa_enabled' => 'pwa_enabled'];
    return isset($map[$key]) ? t($map[$key]) : $key;
}

/**
 * The timeline lines of one row: field-by-field changes from the before/after snapshots, then the details sentence
 * when the snapshots say nothing (or when it carries something the snapshots do not, such as a reason).
 * @return list<string>
 * @param array<mixed> $r
 */
function history_timeline_changes(array $r): array
{
    // add_history() stores scalar values as plain text ("Printed"), which json_decode() turns into null;
    // keep the plain text so status changes (cancel, loading reverted) show up in the timeline.
    $rawBefore = to_str($r['previous_value'] ?? '');
    $rawAfter = to_str($r['new_value'] ?? '');
    $before = json_decode($rawBefore, true);
    if ($before === null && $rawBefore !== '' && $rawBefore !== 'null') {
        $before = $rawBefore;
    }
    $after = json_decode($rawAfter, true);
    if ($after === null && $rawAfter !== '' && $rawAfter !== 'null') {
        $after = $rawAfter;
    }
    $event = to_str($r['event_type'] ?? '');
    $fieldKeys = ['pallets','ctn','loaded_carrier','planned_carrier','planned_pickup_date','planned_driver_name','planned_truck_plate','planned_trailer_plate','cmr_date','truck_plate','load_notes','company','street','postcode_city','country','country_iso','vat_number','active','name','contact','phone','email','notes','goods','gross_kg','loading_status','cmr_status'];
    $changes = [];
    $b = is_array($before) ? ($before['shipment'] ?? $before) : [];
    if (!is_array($b)) {
        $b = [];
    }
    $a = is_array($after) ? ($after['shipment'] ?? $after) : [];
    if (!is_array($a)) {
        $a = [];
    }
    if (is_array($before) || is_array($after)) {
        foreach ($fieldKeys as $key) {
            if (!array_key_exists($key, $b) && !array_key_exists($key, $a) && !($key === 'loaded_carrier' && array_key_exists('planned_carrier', $b))) {
                continue;
            }
            if ($key === 'planned_carrier' && array_key_exists('loaded_carrier', $a) && !array_key_exists('planned_carrier', $a)) {
                continue;
            }
            // a correction's "before" is the whole shipment row, so these keys are compared only when the "after"
            // snapshot carries them too (entries written before 2.2.0 do not, and must not show a change to "—")
            if (in_array($key, ['cmr_date','planned_pickup_date','planned_driver_name','planned_truck_plate','planned_trailer_plate'], true) && !array_key_exists($key, $a)) {
                continue;
            }
            $bv = $b[$key] ?? (($key === 'loaded_carrier') ? ($b['planned_carrier'] ?? null) : null);
            $av = $a[$key] ?? null;
            if ($bv === $av || ($bv === null && $av === null) || ($bv === null && $av === '')) {
                continue;
            }
            if (is_numeric($bv) && is_numeric($av) && (float)$bv === (float)$av) {
                continue;
            }
            // a creation has no "before", so it lists the values only
            if ($b === []) {
                if ($av === null || $av === '') {
                    continue;
                } $changes[] = history_field_label($key) . ': ' . history_value_text($key, $av);
                continue;
            }
            $changes[] = history_field_label($key) . ': ' . history_value_text($key, $bv) . ' → ' . history_value_text($key, $av);
        }
    } elseif ($before !== null || $after !== null) {
        if (str_contains($event, 'Cancel')) {
            $changes[] = t('status') . ': ' . history_value_text('cmr_status', $before) . ' → ' . history_value_text('cmr_status', $after);
        } elseif ($event === 'Loading reverted') {
            $changes[] = t('loading_status') . ': ' . history_value_text('loading_status', $before) . ' → ' . history_value_text('loading_status', $after);
        }
    }
    $detail = history_detail_text($r);
    // the correction/planned sentences repeat the field changes already listed above
    $repeats = $changes !== [] && in_array($event, ['Correction', 'Planned transport updated', 'Customer created', 'Customer updated', 'Customer active changed', 'Carrier created', 'Carrier updated', 'Carrier active changed', 'Customer address normalized'], true);
    if ($detail !== '' && !$repeats) {
        $changes[] = $detail;
    } elseif ($repeats && preg_match('/\[responsibility:([a-z0-9._-]+)\|recorded:([a-z0-9._-]+)\]/i', to_str($r['details'] ?? ''), $m)) {
        $changes[] = t('history_responsibility_detail', ['responsible' => $m[1], 'recorded_by' => $m[2]]);
    }
    return array_values(array_unique(array_map('app_relative_path_text', $changes)));
}
