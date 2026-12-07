<?php
declare(strict_types=1);
/*
 * 2.4.0: fixes from the 2.3.0 bug/UX review.
 *  H1 a parked customer review belongs to one form and is never shown on, or applied to, another shipment.
 *  H2 spaced postcodes (SE/CZ/SK/GR/GB/CA/IE/NL) are no longer cut in two.
 *  M1 General Settings applies the wizard's SH prefix rule.
 *  M2/M3 a login in use, or still recorded in the audit trail, cannot be given to another user.
 *  M4 street and postcode/city are marked required on New CMR.
 *  L1 length checks for loading notes, truck plate, carrier, reasons and display name.
 *  L2 the verified date/source are never taken from the request.
 *  L3 General Settings changes are logged under their own kind.
 *  L6 a count of 1 uses the singular text.  L7 sequential mode preview.  L8 creation history lists values only.
 *  L9 carriers CSV import removes the formula guard.  L10 array query parameters are dropped centrally.
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);

// ---- H2: real normalisation ------------------------------------------------------------------------------------
require_once $root . '/app/core/customer_quality.php';
$cases = [
    ['111 51 Stockholm', 'SE', '111 51 - Stockholm'], ['11151 Stockholm', 'SE', '111 51 - Stockholm'],
    ['SW1A 1AA London', 'GB', 'SW1A 1AA - London'], ['sw1a 1aa London', 'GB', 'SW1A 1AA - London'],
    ['110 00 Praha 1', 'CZ', '110 00 - Praha 1'], ['811 01 Bratislava', 'SK', '811 01 - Bratislava'],
    ['105 57 Athina', 'GR', '105 57 - Athina'], ['K1A 0B1 Ottawa', 'CA', 'K1A 0B1 - Ottawa'],
    ['D02 X285 Dublin', 'IE', 'D02 X285 - Dublin'], ['1011 AB Amsterdam', 'NL', '1011 AB - Amsterdam'],
    ['10115 Berlin', 'DE', '10115 - Berlin'], ['111 51 - Stockholm', 'SE', '111 51 - Stockholm'],
];
foreach ($cases as [$typed, $iso, $expected]) {
    $r = customer_normalize(['postcode_city' => $typed, 'country_iso' => $iso]);
    check("H2 $typed ($iso) is stored as \"$expected\"", ($r['data']['postcode_city'] ?? null) === $expected);
}
check('H2 split keeps a postcode with no city whole', customer_quality_split('SW1A 1AA', 'GB') === ['SW1A 1AA', '']);
check('H2 split without a country behaves as before', customer_quality_split('111 51 Stockholm') === ['111', '51 Stockholm']);

// ---- L6 / L9: real helpers --------------------------------------------------------------------------------------
$T = require $root . '/lang/en.php';
if (!function_exists('db')) { function db(): PDO { throw new RuntimeException('no db in this test'); } }
if (!function_exists('current_user')) { function current_user(): ?array { return null; } }
require_once $root . '/app/core/helpers.php';
check('L6 a count of 1 uses the singular', t('customer_review_open_count', ['count' => 1]) === '1 item open');
check('L6 other counts keep the plural', t('customer_review_open_count', ['count' => 3]) === '3 items open' && t('customer_review_open_count', ['count' => 0]) === '0 items open');
check('L6 {n} counts work too', t('health_days_ago', ['n' => 1]) === '1 day ago' && t('health_days_ago', ['n' => 2]) === '2 days ago');
check('L6 a key without a singular is unchanged', t('loading_batch_bar_count', ['n' => 1]) === '1 selected');
foreach (['en', 'pt', 'nl'] as $lang) {
    $cat = require $root . "/lang/$lang.php"; $missing = [];
    foreach (array_keys($cat) as $k) if (str_ends_with((string)$k, '_one') && !isset($cat[substr((string)$k, 0, -4)]) && !isset($cat[substr((string)$k, 0, -4) . '_many'])) $missing[] = $k;
    check("L6 every singular has its plural ($lang)", $missing === []);
}
check('L9 csv_unescape_cell removes the formula guard', csv_unescape_cell("'+31 20 123 4567") === '+31 20 123 4567' && csv_unescape_cell("'=SUM(A1)") === '=SUM(A1)');
check('L9 csv_unescape_cell leaves normal text alone', csv_unescape_cell("O'Brien Logistics") === "O'Brien Logistics" && csv_unescape_cell(null) === '');
check('L9 carriers import uses the shared unescape', str_contains($read('app/views/carriers.php'), "array_map('csv_unescape_cell'"));

// ---- H1 / L2 / M4 / L7: New CMR ---------------------------------------------------------------------------------
$new = $read('app/views/new.php');
check('H1 the parked review is keyed by form (SH of the correction, or the New CMR token)', str_contains($new, "\$verifyFormKey=\$edit!==''?'edit:'.\$edit:'new:'.\$createToken;") && str_contains($new, "['form'=>\$verifyFormKey,'post'=>\$_POST"));
check('H1 the parked review is no longer loaded from the session on every page', !str_contains($new, "if(isset(\$_SESSION['new_customer_verification']))\$newCustomerReview=\$_SESSION['new_customer_verification'];"));
check('H1 loading any form (GET) drops a parked review', str_contains($new, "if(\$_SERVER['REQUEST_METHOD']!=='POST')unset(\$_SESSION['new_customer_verification']);"));
check('H1 a choice is applied only when it comes from the same form', str_contains($new, "hash_equals((string)(\$pendingReview['form']??''),\$postedVerifyForm)") && str_contains($new, "\$postedVerifyForm==='edit:'.\$edit") && str_contains($new, 'name="customer_verify_form"'));
check('H1 a choice from another form is refused without saving', str_contains($new, "if(isset(\$_POST['customer_verify_choice'])&&!\$pendingMatches){unset(\$_SESSION['new_customer_verification']);flash('error',t('customer_verify_review_expired'));redirect("));
check('L2 the verified date and source are removed from the request', str_contains($new, "unset(\$_POST['customer_verified_at'],\$_POST['customer_verified_source']);"));
check('M4 street and postcode/city are required on New CMR', str_contains($new, '<input name="street" value="<?=h((string)$values[\'street\'])?>" required>') && str_contains($new, '<input name="postcode_city" value="<?=h((string)$values[\'postcode_city\'])?>" required>'));
check('L7 sequential mode asks for a reference instead of a manual SH', str_contains($read('public/assets/shipment-form.js'), 'waitingForRef') && str_contains($new, 'data-sh-enter-reference='));

// ---- M1 / L3: General Settings ----------------------------------------------------------------------------------
$settings = $read('app/views/settings.php');
check('M1 General Settings refuses a prefix other than 1-4 letters', str_contains($settings, "if(!preg_match('/^[A-Z]{1,4}\$/',\$_POST['sh_prefix']))throw new RuntimeException(t('setup_err_sh_prefix'));"));
check('L3 non-customer settings are logged as "Settings changed" with their key', str_contains($settings, "?'Customer quality setting changed':'Settings changed';add_history(null,\$event,\$oldValue,\$v,null,\$k,'web');"));
check('L3 a disabled online-verification box is not saved as off', str_contains($settings, "if(\$k==='verify_customers_online'&&!customer_verification_transport_available())continue;"));
check('L3 the history shows the setting name', str_contains($read('app/core/history_text.php'), "'sh_prefix'=>'sh_prefix'"));

// ---- M2 / M3 / L1: users ------------------------------------------------------------------------------------------
$users = $read('app/views/users.php');
check('M3 a login in use gets its own message', str_contains($users, "throw new RuntimeException(t('login_in_use'));"));
check('M2 a login still in the audit trail is reserved', str_contains($users, "SELECT COUNT(*) FROM history WHERE user_login=? OR (event_type='User deleted' AND new_value=?)") && str_contains($users, "t('login_reserved')"));
check('M2/M3 both add and rename check the login', substr_count($users, 'user_login_available_guard($pdo,$login') === 2);
check('L1 the display name is limited to 120 characters', substr_count($users, 'user_display_name_guard($name)') === 2);
$ship = $read('app/core/shipments.php');
check('L1 loading values and reasons are length-checked', str_contains($ship, 'function loading_input_length_guard') && substr_count($ship, 'loading_input_length_guard($d);') === 2 && substr_count($ship, 'reason_length_guard($reason,') === 2);

// ---- Names instead of logins, L8, L10 -----------------------------------------------------------------------------
check('History and shipment detail show the person\'s name', str_contains($read('app/views/history.php'), "display_user_identity((string)\$r['user_login'])") && str_contains($read('app/views/detail.php'), "display_user_identity((string)\$e['user_login'])"));
check('History user filter also matches a name', str_contains($read('app/views/history.php'), 'display_name LIKE ?'));
$ht = $read('app/core/history_text.php');
check('L8 a creation lists values only', str_contains($ht, "if (\$b === []) { if (\$av === null || \$av === '') continue;"));
check('L8 an empty quantity is shown as a dash', str_contains($ht, "if (\$key === 'ctn') return (\$value === null || \$value === '') ? '—'"));
check('L10 array query parameters are dropped in bootstrap', str_contains($read('app/core/bootstrap.php'), 'if (!is_scalar($fnGetValue)) unset($_GET[$fnGetKey]);'));

echo $fail === 0 ? "v240 review fixes: all checks passed\n" : "v240 review fixes: $fail check(s) FAILED\n";
exit($fail === 0 ? 0 : 1);
