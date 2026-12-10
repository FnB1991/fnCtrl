<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/new.php';
/**
 * Set up by app/pages/new.php (shared request setup, same scope):
 * @var string $createToken
 * @var string $edit
 * @var bool $partial
 * @var string $partialError
 * @var array<mixed> $u
 * @var array<mixed> $values
 * @var array<string,mixed>|null $old
 * @var int $inboundId
 * @var string $prefillNotice
 */
$values['goods'] = trim(to_str($values['goods'] ?? '')) !== '' ? to_str($values['goods']) : shipment_default_goods();
$selectedResponsible = to_str($_POST['responsible'] ?? $u['login']);
$carriers = to_str_list(pdo_query(db(), 'SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN));
$carrierAddr = [];
if ((function_exists('db_column_exists') && db_column_exists('carriers', 'street'))) {
    foreach (pdo_query(db(), 'SELECT name,street,postcode_city,country FROM carriers WHERE active=1') as $ca) {
        $ca = to_arr($ca);
        $ca['country'] = country_print_name(to_str($ca['country']));
        $carrierAddr[to_str($ca['name'])] = $ca;
    }
}$refs = to_arr($values['refs'] ?? []);
$responsibilityUsers = ($edit === '' && function_exists('actor_may_assign_responsible') && actor_may_assign_responsible($u, 'shipments.assign_responsible') && function_exists('active_responsibility_users')) ? active_responsibility_users() : [];
if (!$partial) {
    page_header($edit !== '' ? t('correct_shipment_title', ['sh' => $edit]) : t('new_cmr'));
    if ($inboundId > 0) {
        echo '<div class="alert" role="status">'.h(t('inbound_open_notice', ['id' => (string)$inboundId])).'</div>';
    }
    if ($prefillNotice !== '') {
        echo '<div class="alert" role="status">'.h($prefillNotice).'</div>';
    }
    // 2.9.0: start from a saved shipment template
    $templateChoices = ($edit === '' && $inboundId === 0) ? shipment_template_list() : [];
    if ($templateChoices !== []) {
        echo '<form method="get" action="index.php" class="template-picker"><input type="hidden" name="p" value="new"><label>'.h(t('template_start_from')).'<select name="template">';
        foreach ($templateChoices as $tc) {
            echo '<option value="'.$tc['id'].'">'.h($tc['name'].($tc['company'] !== '' ? ' · '.$tc['company'] : '')).'</option>';
        }
        echo '</select></label><button class="btn-secondary">'.h(t('template_use')).'</button>'.(can('shipments.templates') ? ' <a href="'.h(app_url('shipment-templates')).'">'.h(t('shipment_templates')).'</a>' : '').'</form>';
    }
}
/* no built-in sender any more (sale version ships without company data): warn while the sender is empty */
if (!$partial && trim(setting('sender_name', '')) === '') {
    echo '<div class="alert error sender-missing">'.h(t('sender_missing_hint')).(function_exists('can') && can('admin.settings') ? ' <a href="'.h(app_url('settings')).'">'.h(t('settings')).'</a>' : '').'</div>';
}
if (!$partial && trim(setting('place_city', '')) === '') {
    echo '<div class="alert error place-missing">'.h(t('place_city_missing_hint')).(function_exists('can') && can('admin.page_setup') ? ' <a href="'.h(app_url('page-setup')).'">'.h(t('admin_page_setup')).'</a>' : '').'</div>';
}$formAction = $partial ? app_url('new', ['edit' => $edit,'partial' => 1]) : '';
?><?php if ($partial):?><div class="shipment-correction-partial"><?php if ($partialError !== ''):?><div class="alert error" role="alert"><?=h($partialError)?></div><?php endif;?><?php endif;?><?php /* 2.11.x UI-11: server-side validation messages as a list; shipment-form.js marks each field from data-field-errors */
$formErrorList = isset($formErrors) && is_array($formErrors) ? to_str_list($formErrors['messages'] ?? []) : [];
$formErrorFields = isset($formErrors) && is_array($formErrors) ? to_arr($formErrors['fields'] ?? []) : [];
if ($formErrorList !== []):?><div class="alert error form-error-summary" role="alert" id="form-error-summary"><p><b><?=h(t('form_errors_heading'))?></b></p><ul><?php foreach ($formErrorList as $formErrorMessage):?><li><?=h($formErrorMessage)?></li><?php endforeach;?></ul></div><?php endif;?><form method="post" action="<?=h($formAction)?>" class="shipment-form" id="shipment-form" data-shipment-form<?=$formErrorFields !== [] ? ' data-field-errors="'.h((string)json_encode($formErrorFields)).'"' : ''?> data-partial="<?=$partial ? '1' : '0'?>" data-sh-prefix="<?=h(setting('sh_prefix', 'NL'))?>" <?php $refForm = ref_form_config();
$refCfgView = ref_config();?>data-ref-mode="<?=h($refForm['refMode'])?>" data-ref-regex="<?=h($refForm['refRegex'])?>" data-sh-sequential-preview="<?=h(setting('sh_prefix', 'NL').(new DateTimeImmutable('now', app_timezone()))->format('ym').'-…')?>" data-sh-manual-required="<?=h(t('sh_manual_required'))?>" data-sh-enter-reference="<?=h(t('sh_enter_reference'))?>" data-customer-placeholder="<?=h(t('preview_customer_placeholder'))?>" data-reference-placeholder="<?=h(($refCfgView['segments'] === [] ? t('reference_placeholder') : t('ref_placeholder_example', ['example' => ref_example_text($refCfgView)])))?>" data-reference-label="<?=h(t('reference'))?>" data-reference-numbered-label="<?=h(t('reference_n', ['n' => '{n}']))?>" data-po-label="<?=h(t('po'))?>" data-remove-reference-label="<?=h(t('remove_reference'))?>" data-qty-one="<?=h(strtoupper(qty_label(1, 'en')))?>" data-qty-many="<?=h(strtoupper(qty_label(2, 'en')))?>" data-unexpected-response="<?=h(t('request_failed'))?>" data-save-error="<?=h(t('request_failed'))?>" data-validation-error="<?=h(t('request_failed'))?>"><?=csrf_field()?><input type="hidden" name="customer_verify_check" value="1"><?php if ($edit === ''):?><input type="hidden" name="create_token" value="<?=h($createToken)?>"><?php if ($inboundId > 0):?><input type="hidden" name="inbound_id" value="<?=to_int($inboundId)?>"><?php endif;?><?php else:/* the version this correction was opened with */?><input type="hidden" name="expected_rev" value="<?=h(to_str(($_POST['expected_rev'] ?? $old['rev'] ?? '')))?>"><input type="hidden" name="expected_change" value="<?=h(to_str(($_POST['expected_change'] ?? $old['last_change_at'] ?? '')))?>"><?php endif;?><div class="card">
<h2><?=h(t('section_recipient'))?></h2><div class="formgrid">
<label><?=h(t('company'))?><input id="customer-name" name="company" value="<?=h(to_str($values['company']))?>" list="customer-list" required></label><datalist id="customer-list"></datalist>
<label><?=h(t('street'))?><input name="street" value="<?=h(to_str($values['street']))?>" required></label>
<label><?=h(t('postcode_city'))?><input name="postcode_city" value="<?=h(to_str($values['postcode_city']))?>" required></label>
<label><?=h(t('country'))?><input name="country" data-country-field value="<?=h(to_str($values['country']))?>" required></label>
<?php if ($edit === ''):?><label><?=h(t('customer_vat_optional'))?><input name="customer_vat_number" maxlength="20" value="<?=h(to_str($_POST['customer_vat_number'] ?? ''))?>"></label><?php endif;?>
</div>
<?php if ($edit === ''):/* 2.5.0: field-by-field check against the saved customers, filled by app.js */?><input type="hidden" name="customer_keep_typed" value=""><div id="customer-match" class="customer-match" hidden aria-live="polite" data-csrf="<?=h(csrf_token())?>" data-match-url="<?=h(app_url('api-customer-match'))?>" data-verify-url="<?=h(app_url('api-customer-verify'))?>" data-verify="<?=customer_online_verification_enabled() ? '1' : '0'?>" data-l-company="<?=h(t('company'))?>" data-l-street="<?=h(t('street'))?>" data-l-postcode-city="<?=h(t('postcode_city'))?>" data-l-country="<?=h(t('country'))?>" data-l-vat="<?=h(t('cm_vat'))?>" data-t-standardized="<?=h(t('cm_standardized'))?>" data-t-filled="<?=h(t('cm_filled'))?>" data-t-typo="<?=h(t('cm_typo'))?>" data-t-saved="<?=h(t('cm_saved_found'))?>" data-t-undo="<?=h(t('cm_undo'))?>" data-t-similar="<?=h(t('cm_similar'))?>" data-t-typed="<?=h(t('cm_typed'))?>" data-t-saved-head="<?=h(t('cm_saved'))?>" data-t-found="<?=h(t('cm_found'))?>" data-t-use-saved="<?=h(t('cm_use_saved'))?>" data-t-keep="<?=h(t('cm_keep_typed'))?>" data-t-checking="<?=h(t('cm_checking'))?>" data-t-verified="<?=h(t('cm_verified'))?>" data-t-suggest="<?=h(t('cm_suggest'))?>" data-t-use-suggestion="<?=h(t('cm_use_suggestion'))?>"></div><?php endif;?>
<h2><?=h(t('section_references'))?></h2><?php /* the installation's reference format ($refCfgView set with the form attributes) */ ?><p class="muted ref-format-hint"><?=h($refCfgView['segments'] === [] ? t('ref_hint_free') : t('ref_hint', ['pattern' => ref_describe($refCfgView['segments']),'example' => ref_example_text($refCfgView)]))?><?=$refCfgView['segments'] !== [] && $refCfgView['extra'] ? ' '.h(t('ref_hint_extra')) : ''?></p><p class="amazon-note" id="amazon-note"><?=h(t('amazon_order'))?> · <?=h(t('po_mandatory'))?></p>
<div class="refgrid" id="refgrid"><?php $visibleRefs = array_values(array_filter($refs, static fn ($r) => trim(to_str(to_arr($r)['ref_value'] ?? to_arr($r)['crn_display'] ?? '')) !== '' || trim(to_str(to_arr($r)['po'] ?? '')) !== ''));
if (!$visibleRefs) {
    $visibleRefs = [[]];
} foreach ($visibleRefs as $idx => $r):$i = $idx + 1;?><div class="refrow" data-ref-row><label><span class="ref-label-text"><?=h($idx === 0 ? t('reference') : t('reference_n', ['n' => str_pad(to_str($i), 2, '0', STR_PAD_LEFT)]))?></span><input name="crn[<?=$i?>]" class="ref-input" data-index="<?=$i?>" value="<?=h(to_str(to_arr($r)['ref_value'] ?? to_arr($r)['crn_display'] ?? ''))?>" maxlength="40" <?= $idx === 0 ? 'placeholder="'.h(($refCfgView['segments'] === [] ? t('reference_placeholder') : t('ref_placeholder_example', ['example' => ref_example_text($refCfgView)]))).'"' : '' ?>></label><label class="po-field" hidden><?=h(t('po'))?><input name="po[<?=$i?>]" value="<?=h(to_str(to_arr($r)['po'] ?? ''))?>"></label><button type="button" class="remove-ref" aria-label="<?=h(t('remove_reference'))?>" <?=$idx === 0 && count($visibleRefs) === 1 ? 'hidden' : ''?>>×</button></div><?php endforeach;?></div><button type="button" class="outline-button" id="add-ref"><?=h(t('add_crn_po'))?></button>
<div id="manual-panel" class="manual-panel" hidden><h3><?=h(t('manual_sh'))?></h3><label><?=h(t('manual_reason'))?><input name="manual_reason" minlength="5" maxlength="200"></label><label><?=h(t("sh_option"))?><select name="manual_sh_kind" id="manual-kind"><option value="sequence"><?=h(t("system_sequence"))?></option><option value="typed"><?=h(t("enter_manually"))?></option></select></label><label id="typed-sh-wrap" hidden><?=h(t("shipment_number"))?><input name="manual_sh" maxlength="20"></label><input type="hidden" name="sh_mode" id="sh-mode" value="auto"></div>
<button type="button" id="manual-toggle" class="outline-button"><?=h(t('create_manual_sh'))?></button>
<h2><?=h(t('section_cargo'))?></h2><div class="formgrid">
<label><?=h(t('pallets'))?><input type="number" name="pallets" min="1" max="99" value="<?=h(to_str($values['pallets']))?>" required></label>
<label><?=h(t('qty'))?><input type="number" name="ctn" min="0" placeholder="<?=h(t('enter_value'))?>" value="<?=h(to_str($values['ctn']))?>" required></label>
<label><?=h(t('gross_kg'))?><input type="number" step="0.01" min="0" name="gross_kg" placeholder="<?=h(t('enter_value'))?>" value="<?=h(to_str($values['gross_kg']))?>" required></label>
<label><?=h(t('goods'))?><input name="goods" placeholder="<?=h(shipment_default_goods())?>" value="<?=h(to_str($values['goods']))?>"></label>
<label><?=h(t('carrier'))?><select name="planned_carrier"><option value="">—</option><?php foreach ($carriers as $c):?><option value="<?=h($c)?>" data-street="<?=h(to_str($carrierAddr[$c]['street'] ?? ''))?>" data-city="<?=h(to_str($carrierAddr[$c]['postcode_city'] ?? ''))?>" data-country="<?=h(to_str($carrierAddr[$c]['country'] ?? ''))?>" <?=($values['planned_carrier'] ?? '') === $c ? 'selected' : ''?>><?=h($c)?></option><?php endforeach;?></select></label>
<label class="cmr-date-auto"><?=h(t('cmr_date'))?><input type="text" value="<?=h(date_text('d-m-Y', to_str($values['cmr_date'])))?>" readonly aria-describedby="cmr-date-note"><input type="hidden" name="cmr_date" value="<?=h(to_str($values['cmr_date']))?>"><small class="field-note" id="cmr-date-note"><?=h(t($edit !== '' ? 'cmr_date_auto_note_correction' : 'cmr_date_auto_note'))?></small></label>
<?php if (shipment_planned_transport_ready()): /* shown once migration 027 has run, so nothing typed here is silently dropped */ ?>
<label><?=h(t('planned_pickup_date'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input type="date" name="planned_pickup_date" value="<?=h(to_str($values['planned_pickup_date'] ?? ''))?>"></label>
<label><?=h(t('driver_name'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input name="planned_driver_name" maxlength="100" autocomplete="off" value="<?=h(to_str($values['planned_driver_name'] ?? ''))?>"></label>
<label><?=h(t('truck_plate'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input name="planned_truck_plate" maxlength="40" autocomplete="off" value="<?=h(to_str($values['planned_truck_plate'] ?? ''))?>"></label>
<label><?=h(t('trailer_plate'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input name="planned_trailer_plate" maxlength="40" autocomplete="off" value="<?=h(to_str($values['planned_trailer_plate'] ?? ''))?>"></label>
<?php endif;?>
<label class="wide"><?=h(t('additional_instructions'))?><textarea name="instructions" maxlength="500"><?=h(to_str($values['instructions']))?></textarea></label>
</div>
<details class="optional-net"><summary><?=h(t('net_kg_manual'))?></summary><label><?=h(t('net_kg_manual'))?><input type="number" step="0.01" min="0" name="net_kg_manual" value="<?=h(to_str($values['net_kg_manual'] ?? ''))?>"></label></details>
<?php if ($responsibilityUsers):?><section class="responsible-section"><h2><?=h(t('responsible_section'))?></h2><label class="responsible-field"><?=h(t('responsible_user'))?><select name="responsible"><?php foreach ($responsibilityUsers as $responsibleUser):?><option value="<?=h(to_arr($responsibleUser)['login'])?>" <?=to_arr($responsibleUser)['login'] === $selectedResponsible ? 'selected' : ''?>><?=h(to_str(to_arr($responsibleUser)['login']).' · '.to_str(to_arr($responsibleUser)['display_name']))?></option><?php endforeach;?></select></label></section><?php endif;?>
<div class="actions"><?php if (can('shipments.print')):?><button class="primary" name="submit_action" value="both"><?=h($edit !== '' ? t('save_and_print') : t('create_cmr'))?></button><?php else:?><button class="primary" name="submit_action" value="save"><?=h(t('save_shipment_no_print'))?></button><?php endif;?></div>
</div><aside class="live-label preview-panel-wrap label-v2-preview" aria-label="<?=h(t('live_preview'))?>"><div class="preview-tabs"><button type="button" class="preview-tab active" data-preview-tab="label"><?=h(t('preview_tab_label'))?></button><button type="button" class="preview-tab" data-preview-tab="cmr">CMR</button></div><div class="preview-panel active" data-preview-panel="label"><div class="label-top"><strong><?=h(t('label_preview'))?></strong><small>152 × 102 mm</small></div>
<div class="label-v2-head"><div><b><?=h(setting('label_company', setting('sender_name', '')))?></b><small><?=h(setting('label_address', setting('sender_street', '').' · '.setting('sender_postcode_city', '').' · '.setting('sender_country', '')))?></small></div><div class="label-v2-sh"><small>SH</small><b id="live-sh"><?=h(t('preview_waiting_sh'))?></b></div></div>
<div class="label-v2-recipient"><div><small>SHIP TO</small><b id="preview-company"><?=h(to_str($values['company']) !== '' ? to_str($values['company']) : t('preview_customer_placeholder'))?></b><span id="preview-city"><?=h(to_str($values['postcode_city']))?><?=!empty($values['country']) ? ', '.h(to_str($values['country'])) : ''?></span></div><div class="label-v2-country" id="preview-country"><?=h(country_iso(to_str($values['country'] ?? '')))?></div></div>
<div class="label-v2-middle"><div><small>PALLET</small><b id="preview-pallets">1 / 1</b></div><div class="label-v2-qr">QR<br><small><?=h(t('preview_qr_on_save'))?></small></div><div class="crn-preview"><small>CUSTOMER REFERENCE (CRN)</small><div class="preview-refs" id="preview-refs"></div></div></div>
<div class="label-v2-bottom"><div><small>CARRIER</small><b id="preview-carrier"><?=h(to_str($values['planned_carrier'] ?? ''))?></b></div><div><small>TOTAL QUANTITY</small><b id="preview-ctn"><?=trim(to_str($values['ctn'] ?? '')) !== '' ? h(strtoupper(qty_label(to_int($values['ctn']), 'en'))) : '—'?></b></div><div><small>WEIGHT / PALLET (AVG)</small><b id="preview-weight">—</b></div><div><small>DATE</small><b id="preview-date"><?=h(date_text('d-m-Y', to_str($values['cmr_date'])))?></b></div></div><small class="muted"><?=h(t('live_preview'))?></small></div>
<?php $cmrInstructionLines = array_values(array_filter(array_map('trim', explode("\n", to_str($values['instructions']))), static fn ($v) => $v !== ''));
$cmrData = ['s_name' => setting('sender_name', ''),'s_str' => setting('sender_street', ''),'s_city' => setting('sender_postcode_city', ''),'s_cty' => country_print_name(setting('sender_country', '')),'x_name' => setting('sender_name', ''),'x_str' => setting('sender_street', ''),'x_city' => setting('sender_postcode_city', ''),'x_cty' => country_print_name(setting('sender_country', '')),'c_name' => to_str($values['company']),'c_str' => to_str($values['street']),'c_city' => to_str($values['postcode_city']),'c_cty' => country_print_name(to_str($values['country'])),'d_city' => to_str($values['postcode_city']),'d_cty' => country_print_name(to_str($values['country'])),'t_city' => setting('sender_postcode_city', ''),'t_cty' => country_print_name(setting('sender_country', '')),'t_date' => date_text('d-m-Y', to_str($values['cmr_date'])),'docs' => 'See details in attached Packing List','g_l1' => 'This Order Contains:','g_u1' => (to_int($values['pallets']) === 1 ? 'Pallet' : 'Pallets'),'g_l2' => 'Quantity:','g_u2' => (to_int($values['ctn'] ?? 0) === 1 ? 'Carton' : 'Cartons'),'g_l3' => 'Goods:','g_l4' => 'Net Weight','g_u4' => 'Kgs','r_lbl' => 'Reference :','box11' => format_weight(to_float($values['gross_kg'] ?? 0)),'g_v4' => (to_str($values['net_kg_manual'] ?? '') !== '') ? format_weight(to_float($values['net_kg_manual']), false) : '','i13_1' => $cmrInstructionLines[1] ?? '','i13_2' => $cmrInstructionLines[2] ?? '','i13_3' => $cmrInstructionLines[3] ?? '','y_name' => 'Name:','y_truck' => 'TruckNr.:','y_date' => 'Date:','carrier' => to_str($values['planned_carrier'] ?? ''),'carrier_str' => to_str(($carrierAddr[to_str($values['planned_carrier'] ?? '')])['street'] ?? ''),'carrier_city' => to_str(($carrierAddr[to_str($values['planned_carrier'] ?? '')])['postcode_city'] ?? ''),'carrier_cty' => (($carrierAddr[to_str($values['planned_carrier'] ?? '')])['country'] ?? ''),'g_v1' => to_str($values['pallets']),'g_v2' => (string)to_int($values['ctn'] ?: 0),'g_desc' => to_str($values['goods']),'keepdry' => $cmrInstructionLines[0] ?? '','e_city' => setting('place_city', ''),'e_date' => date_text('d-m-Y', to_str($values['cmr_date']))];
for ($i = 0;$i < 10;$i++) {
    $r = $refs[$i] ?? [];
    $cmrData['ref'.$i] = to_str(to_arr($r)['crn_display'] ?? to_arr($r)['ref_value'] ?? '');
    $cmrData['po'.$i] = to_str(to_arr($r)['po'] ?? '');
}$cmrPositionFile = setting('cmr_position_file', 'app/data/cmr_field_positions_mm.csv');
$cmrPositionPath = dirname(__DIR__, 2).'/'.$cmrPositionFile;
$cmrPositionRows = parse_csv_rows($cmrPositionPath);
$cmrFields = [];
foreach ($cmrPositionRows as $row) {
    $row = to_arr($row);
    $font = to_str($row['font'] ?? 'Arial 9pt');
    preg_match('/(\\d+(?:\\.\\d+)?)pt/i', $font, $fontMatch);
    $align = str_contains(strtolower($font), 'right aligned') ? 'right' : (str_contains(strtolower($font), 'centred') ? 'center' : 'left');
    $cmrFields[] = ['field_key' => to_str($row['field']),'x_mm' => to_float($row['x_mm']),'y_mm' => to_float($row['y_mm']),'w_mm' => to_float($row['width_mm']),'h_mm' => to_float($row['height_mm']),'font' => $font,'size_pt' => to_float($fontMatch[1] ?? 9),'align' => $align];
}$cmrBg = setting('cmr_background_path', '');?>
<div class="preview-panel" data-preview-panel="cmr"><div class="cmr-preview-paper"><?php if ($cmrBg !== ''):?><img src="<?=h('image.php?name='.rawurlencode(basename($cmrBg)))?>" alt="Blank CMR form"><?php else:?><svg viewBox="0 0 210 297" aria-hidden="true"><rect x="1" y="1" width="208" height="295" fill="#fff" stroke="#555" stroke-width=".7"/><text x="105" y="7" text-anchor="middle" font-size="3.2" font-weight="bold">CMR INTERNATIONAL CONSIGNMENT NOTE</text><g fill="none" stroke="#777" stroke-width=".45"><rect x="5" y="10" width="104" height="29"/><rect x="5" y="39" width="104" height="29"/><rect x="5" y="68" width="104" height="14"/><rect x="5" y="82" width="104" height="14"/><rect x="5" y="96" width="104" height="14"/><rect x="109" y="10" width="96" height="100"/><rect x="5" y="110" width="200" height="52"/><rect x="5" y="162" width="104" height="35"/><rect x="109" y="162" width="96" height="35"/><rect x="5" y="197" width="104" height="29"/><rect x="109" y="197" width="96" height="29"/><rect x="5" y="226" width="200" height="26"/><rect x="5" y="252" width="104" height="39"/><rect x="109" y="252" width="48" height="39"/><rect x="157" y="252" width="48" height="39"/><path d="M5 120H205 M5 132H205 M5 144H205 M5 156H205 M57 110V162 M109 110V162 M157 110V162 M57 252V291 M133 252V291 M181 252V291"/></g><g fill="#555" font-size="2.5"><text x="7" y="13">1 Sender</text><text x="7" y="42">2 Consignee</text><text x="7" y="71">3 Place of delivery</text><text x="7" y="85">4 Place of taking over</text><text x="7" y="99">5 Documents attached</text><text x="111" y="13">16 Carrier</text><text x="7" y="113">6-12 Goods / References / Weight</text><text x="7" y="165">13 Instructions</text><text x="111" y="165">14-19 Special agreements</text><text x="7" y="200">20 Charges</text><text x="111" y="200">21 Established in</text><text x="7" y="229">22 Sender signature</text><text x="7" y="255">23 Carrier / 24 Consignee</text></g></svg><?php endif;?><?php /* The on-screen preview shows where the data lands on the PAPER (nominal form positions). The print transform
 (cmr_print_transform) exists only to cancel the printer's own error, so it is applied to the PDF, not to this picture.
 F-14: these positions come from a per-install CSV (cmr_field_positions_mm.csv) and used to be written as a
 style="..." attribute per field, which is exactly what forces style-src to allow 'unsafe-inline'. Emitting one
 nonced <style> block instead let the CSP drop 'unsafe-inline' for styles, but a nonced block only applies in
 the request it was made for: the Correct dialog loads this view as a fragment into another page, whose CSP refused
 the block (all fields at 0,0, UI-01). Each field now carries its box in data-box (percent of the sheet, font size,
 weight) and shipment-form.js applies it through the CSSOM, which style-src does not govern, in both contexts. */ ?>
<?php foreach ($cmrFields as $f):$k = $f['field_key'];
    if (in_array($k, ['g_v3','g_u3'], true)) {
        continue;
    }$v = (string)($cmrData[$k] ?? '');
    $safeKey = preg_replace('/[^A-Za-z0-9_]/', '', $k);
    $box = implode(' ', [round((float)$f['x_mm'] / 210 * 100, 4), round((float)$f['y_mm'] / 297 * 100, 4), round(max(1, (float)$f['w_mm'] / 210 * 100), 4), round(max(1, (float)$f['h_mm'] / 297 * 100), 4), round(max(4, min(9, (float)$f['size_pt'] * .58)), 4), str_contains(strtolower($f['font']), 'bold') ? '700' : '400']);?><span class="cmr-preview-field" data-cmr-bind="<?=h($safeKey)?>" data-align="<?=h($f['align'])?>" data-box="<?=h($box)?>"><?=h($v)?></span><?php endforeach;?></div></div></aside></form>

<?php if ($partial):?></div><?php else:?><script src="<?=h(asset_url('assets/shipment-form.js'))?>" defer></script><?php page_footer();endif;?>
