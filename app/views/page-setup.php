<?php
declare(strict_types=1);
$u = require_perm('admin.page_setup');
$root = dirname(__DIR__, 2);
$tab = (string)($_GET['tab'] ?? 'cmr');
if (!in_array($tab, ['cmr','label'], true)) {
    $tab = 'cmr';
}
/** @param array<mixed> $allowed */
function page_setup_upload(string $field, string $key, string $prefix, array $allowed): void
{
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return;
    }$f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException(t('logo_upload_failed'));
    }$mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = $allowed[$mime] ?? null;
    if (!$ext) {
        throw new RuntimeException(t('logo_unsupported'));
    }$name = $prefix.'-'.bin2hex(random_bytes(8)).'.'.$ext;
    $uploadDir = dirname(__DIR__, 2).'/storage/uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        throw new RuntimeException(t('logo_save_failed'));
    }$dest = $uploadDir.'/'.$name;
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        throw new RuntimeException(t('logo_save_failed'));
    }upload_setting_replace($key, 'storage/uploads/'.$name);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $postedTab = (string)($_POST['tab'] ?? 'cmr');
    try {
        if ($postedTab === 'cmr') {
            foreach (page_setup_cmr_values($_POST) as $k => $v) {
                save_setting($k, $v);
            }page_setup_upload('cmr_background', 'cmr_background_path', 'cmr-background', ['image/png' => 'png','image/jpeg' => 'jpg']);
            if (isset($_POST['remove_cmr_background'])) {
                $old = setting('cmr_background_path', '');
                if ($old !== '' && str_starts_with($old, 'storage/uploads/')) {
                    @unlink($root.'/'.$old);
                }save_setting('cmr_background_path', '');
            }
        } elseif ($postedTab === 'cmr_calibrate') {
            // A4 portrait: X 0–210 mm, Y 0–297 mm
            $num = static function (string $k, float $max): float {
                $v = str_replace(',', '.', trim((string)($_POST[$k] ?? '')));
                if ($v === '' || !is_numeric($v) || (float)$v < 0 || (float)$v > $max) {
                    throw new RuntimeException(t('calibration_enter_all'));
                }return (float)$v;
            };
            $before = cmr_print_transform();
            $new = cmr_calibration_solve($before, $num('cal_ax', 210), $num('cal_ay', 297), $num('cal_bx', 210), $num('cal_by', 297));
            // the result must be a setting the CMR form accepts too (SEC-03 ranges); a wildly off measurement is refused
            page_setup_cmr_values(['cmr_copies' => setting('cmr_copies', '1'),'cmr_offset_x_mm' => (string)$new['ox'],'cmr_offset_y_mm' => (string)$new['oy'],'cmr_scale_x' => (string)$new['sx'],'cmr_scale_y' => (string)$new['sy'],'place_city' => setting('place_city', '')]);
            save_setting('cmr_scale_x', (string)$new['sx']);
            save_setting('cmr_scale_y', (string)$new['sy']);
            save_setting('cmr_offset_x_mm', (string)$new['ox']);
            save_setting('cmr_offset_y_mm', (string)$new['oy']);
            add_history(null, 'CMR calibration applied', $before, $new, null, 'two-point calibration', 'web');
            flash('ok', t('calibration_applied', ['sx' => number_format($new['sx'], 4),'sy' => number_format($new['sy'], 4),'ox' => number_format($new['ox'], 2),'oy' => number_format($new['oy'], 2)]));
            if (abs($new['sx'] - 1) > 0.03 || abs($new['sy'] - 1) > 0.03) {
                flash('warn', t('calibration_scale_warning'));
            }
            redirect(app_url('page-setup', ['tab' => 'cmr']));
        } elseif ($postedTab === 'label') {
            $keys = ['label_company','label_address'];
            foreach ($keys as $k) {
                save_setting($k, trim((string)($_POST[$k] ?? '')));
            }page_setup_upload('label_logo', 'label_logo_path', 'label-logo', ['image/png' => 'png','image/jpeg' => 'jpg']);
            if (isset($_POST['remove_label_logo'])) {
                $old = setting('label_logo_path', '');
                if ($old !== '' && str_starts_with($old, 'storage/uploads/')) {
                    @unlink($root.'/'.$old);
                }save_setting('label_logo_path', '');
            }
        }
        add_history(null, 'Settings changed', null, 'Page setup '.($postedTab === 'cmr' ? 'CMR' : 'Label'));
        flash('ok', t('settings_saved'));
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'page-setup'));
    }redirect(app_url('page-setup', ['tab' => $postedTab]));
}
page_header(t('admin_page_setup'));
$cmrBg = setting('cmr_background_path', '');
$labelLogo = setting('label_logo_path', '');
?><div class="dialog-tabs page-setup-tabs" role="tablist"><a class="<?= $tab === 'cmr' ? 'active' : '' ?>" href="<?=h(app_url('page-setup', ['tab' => 'cmr']))?>"><?=h(t('cmr_section'))?></a><a class="<?= $tab === 'label' ? 'active' : '' ?>" href="<?=h(app_url('page-setup', ['tab' => 'label']))?>"><?=h(t('label_section'))?></a></div>
<?php if ($tab === 'cmr'):?><form method="post" enctype="multipart/form-data" class="card settings-form"><?=csrf_field()?><input type="hidden" name="tab" value="cmr"><h2><?=h(t('cmr_section'))?></h2><div class="formgrid"><label><?=h(t('cmr_pages'))?><input type="number" min="1" max="4" name="cmr_copies" value="<?=h(setting('cmr_copies', '1'))?>"></label><label><?=h(t('offset_x'))?><input name="cmr_offset_x_mm" value="<?=h(setting('cmr_offset_x_mm', '0'))?>"></label><label><?=h(t('offset_y'))?><input name="cmr_offset_y_mm" value="<?=h(setting('cmr_offset_y_mm', '0'))?>"></label><label><?=h(t('scale_x'))?><input name="cmr_scale_x" value="<?=h(setting('cmr_scale_x', '1.00'))?>"></label><label><?=h(t('scale_y'))?><input name="cmr_scale_y" value="<?=h(setting('cmr_scale_y', '1.02'))?>"></label><label><?=h(t('box21_city'))?><input name="place_city" maxlength="80" value="<?=h(setting('place_city', ''))?>"></label><label><?=h(t('cmr_default_goods_label'))?><input name="cmr_default_goods" maxlength="200" value="<?=h(setting('cmr_default_goods', ''))?>" placeholder="<?=h(FN_DEFAULT_GOODS)?>"><small class="field-help"><?=h(t('cmr_default_goods_help'))?></small></label></div><h3><?=h(t('cmr_preview_background'))?></h3><label><?=h(t('cmr_background_file'))?><input type="file" name="cmr_background" accept="image/png,image/jpeg"></label><?php if ($cmrBg !== ''):?><p><?=h(basename($cmrBg))?> <button name="remove_cmr_background" value="1" class="outline-button"><?=h(t('cmr_background_remove'))?></button></p><?php endif;?><p class="muted"><?=h(t('calibration_help'))?></p><div class="actions"><button class="primary"><?=h(t('save'))?></button><a class="btn btn-secondary" href="<?=h(app_url('calibration'))?>"><?=h(t('download_calibration_pdf'))?></a></div></form>
<form method="post" class="card settings-form calibration-form"><?=csrf_field()?><input type="hidden" name="tab" value="cmr_calibrate"><h2><?=h(t('calibration_two_point'))?></h2>
<ol class="calibration-steps"><li><?=h(t('calibration_step_print'))?> <a href="<?=h(app_url('calibration'))?>"><?=h(t('download_calibration_pdf'))?></a></li><li><?=h(t('calibration_step_measure'))?></li><li><?=h(t('calibration_step_enter'))?></li></ol>
<?php [$cmA,$cmB] = array_values(cmr_calibration_marks());?>
<fieldset class="calibration-point"><legend><?=h(t('calibration_point', ['name' => 'A']))?> <span class="muted"><?=h(t('calibration_expected', ['x' => number_format($cmA[0], 0),'y' => number_format($cmA[1], 0)]))?></span></legend><div class="formgrid"><label><?=h(t('calibration_from_left'))?><input name="cal_ax" inputmode="decimal" required></label><label><?=h(t('calibration_from_top'))?><input name="cal_ay" inputmode="decimal" required></label></div></fieldset>
<fieldset class="calibration-point"><legend><?=h(t('calibration_point', ['name' => 'B']))?> <span class="muted"><?=h(t('calibration_expected', ['x' => number_format($cmB[0], 0),'y' => number_format($cmB[1], 0)]))?></span></legend><div class="formgrid"><label><?=h(t('calibration_from_left'))?><input name="cal_bx" inputmode="decimal" required></label><label><?=h(t('calibration_from_top'))?><input name="cal_by" inputmode="decimal" required></label></div></fieldset>
<p class="muted"><?=h(t('calibration_note'))?></p><div class="actions"><button class="primary"><?=h(t('calibration_apply'))?></button></div></form>
<?php else:?><form method="post" enctype="multipart/form-data" class="card settings-form"><?=csrf_field()?><input type="hidden" name="tab" value="label"><h2><?=h(t('label_section'))?></h2><div class="formgrid"><label><?=h(t('label_company'))?><input name="label_company" value="<?=h(setting('label_company', setting('sender_name', '')))?>"></label><label><?=h(t('label_address'))?><input name="label_address" value="<?=h(setting('label_address', ''))?>"></label></div><h3><?=h(t('label_logo'))?></h3><?php if ($labelLogo !== ''):?><div class="label-logo-current"><img class="settings-logo" src="<?=h('image.php?name='.rawurlencode(basename($labelLogo)))?>" alt="Label logo"><button type="submit" name="remove_label_logo" value="1" class="btn btn-secondary btn-sm"><?=h(t('remove_logo'))?></button></div><?php endif;?><label><?=h(t('label_upload_help'))?><input type="file" name="label_logo" accept="image/png,image/jpeg"></label><p class="muted"><?=h(t('label_size_qr_info'))?></p><div class="actions"><button class="primary"><?=h(t('save'))?></button><a class="btn btn-secondary" target="_blank" rel="noopener" href="<?=h(app_url('pdf-label-test',['carrier' => 'DSV']))?>"><?=h(t('label_test_with_carrier'))?></a><a class="btn btn-secondary" target="_blank" rel="noopener" href="<?=h(app_url('pdf-label-test',['carrier' => 'none']))?>"><?=h(t('label_test_without_carrier'))?></a></div></form><?php endif;?><?php page_footer();?>