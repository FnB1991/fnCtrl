<?php

declare(strict_types=1);
/*
 * 2.8.0: password links by e-mail.
 *   password-link.php?forgot=1  "Forgot password?": asks for the sign-in name or e-mail and sends a reset link
 *   password-link.php?token=…   sets the password from a reset link or an invitation
 * Both answer the same way whether or not an account matched. Only available when an administrator switched the
 * matching e-mail use on (Settings > Email).
 */
if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
    require dirname(__DIR__) . '/app/core/bootstrap.php';
}
require_once dirname(__DIR__) . '/app/core/lang_links.php';
require_once dirname(__DIR__) . '/app/core/product.php';
header('Cache-Control: no-store');
// the token is in the address: never send it on to another site
header('Referrer-Policy: no-referrer', true);
$lang = current_lang();
$T = require dirname(__DIR__) . '/lang/' . lang_code($lang) . '.php';
$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$forgot = $token === '';
$error = '';
$done = '';
$link = null;
if (current_user() !== null) {
    redirect('index.php');
}
if (maintenance_active()) {
    redirect('login.php');
}
if ($forgot && !mail_feature('reset')) {
    redirect('login.php');
}
if (!$forgot) {
    $link = password_link_find($token);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if ($forgot) {
            password_reset_request((string)($_POST['identifier'] ?? ''), client_ip() ?? '0.0.0.0');
            $done = t('password_forgot_sent');
        } elseif ($link === null) {
            $error = t('password_link_invalid');
        } else {
            password_link_use($link, (string)($_POST['new'] ?? ''), (string)($_POST['repeat'] ?? ''));
            redirect('login.php?password_set=1&lang=' . rawurlencode($lang));
        }
    } catch (Throwable $e) {
        $error = user_error_message($e, 'password');
    }
}
$appName = product_name();
$systemLogo = setting('system_logo_path', '');
$brandSrc = $systemLogo !== '' ? 'image.php?name=' . rawurlencode(basename($systemLogo)) : asset_url('assets/img/brand/fnctrl-mark.svg');
$title = $forgot ? t('password_forgot_title') : (($link['purpose'] ?? '') === 'invite' ? t('password_invite_title') : t('password_reset_title'));
?>
<!doctype html><html lang="<?=h($lang)?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title><?=h($title)?> · <?=h($appName)?></title><link rel="icon" href="favicon.svg" type="image/svg+xml"><meta name="theme-color" content="#14263D"><?=theme_init_script()?><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"></head><body class="login"><main id="main" class="loginbox"><div class="card"><div class="login-brand"><img src="<?=h($brandSrc)?>" alt=""><span class="login-brand-divider"></span><span class="login-wordmark"><b><span>fn</span><em>Ctrl</em></b><small>Precision in Every Operation.</small></span></div>
<h2><?=h($title)?></h2>
<?php if ($error !== ''):?><div class="alert error"><?=h($error)?></div><?php endif;?>
<?php if ($done !== ''):?><div class="alert ok"><?=h($done)?></div><p><a href="login.php"><?=h(t('password_back_to_login'))?></a></p>
<?php elseif ($forgot):?>
<p><?=h(t('password_forgot_intro'))?></p>
<form method="post"><?=csrf_field()?><label><?=h(t('password_forgot_identifier'))?><input name="identifier" autocomplete="username" maxlength="190" required autofocus></label><button class="primary"><?=h(t('password_forgot_send'))?></button></form>
<p><a href="login.php"><?=h(t('password_back_to_login'))?></a></p>
<?php elseif ($link === null):?>
<div class="alert warn"><?=h(t('password_link_invalid'))?></div>
<p><?php if (mail_feature('reset')):?><a href="password-link.php?forgot=1"><?=h(t('password_forgot_link'))?></a> · <?php endif;?><a href="login.php"><?=h(t('password_back_to_login'))?></a></p>
<?php else:?>
<p><?=h(t('password_link_for', ['login' => (string)$link['login']]))?></p>
<form method="post"><?=csrf_field()?><input type="hidden" name="token" value="<?=h($token)?>"><input type="text" name="username" value="<?=h((string)$link['login'])?>" autocomplete="username" hidden><label><?=h(t('new_password'))?><input type="password" name="new" autocomplete="new-password" required autofocus></label><label><?=h(t('repeat_password'))?><input type="password" name="repeat" autocomplete="new-password" required></label><small class="field-help"><?=h(t('password_rules_hint'))?></small><button class="primary"><?=h(t('password_set_button'))?></button></form>
<?php endif;?>
</div></main></body></html>
