<?php

declare(strict_types=1);

/**
 * Set up by app/pages/page-setup.php (shared request setup, same scope):
 * @var string $root
 */

// ARC-02: POST handling for the 'page-setup' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/page-setup.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/page-setup.php in the same scope.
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
