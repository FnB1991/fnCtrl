<?php
declare(strict_types=1);
if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
    require dirname(__DIR__).'/app/core/bootstrap.php';
}
require_once dirname(__DIR__).'/app/core/lang_links.php';
if (isset($_GET['expired']) && in_array(($_GET['lang'] ?? ''), ['en','pt','nl'], true)) {
    $T = require dirname(__DIR__).'/lang/'.lang_code($_GET['lang']).'.php';
}
try {
    $existingUser = current_user();
    if ($existingUser && (!maintenance_active() || $existingUser['role'] === 'admin')) {
        redirect('index.php');
    }
} catch (Throwable $e) {
    $error = t('err_database_unavailable');
}
$error = $error ?? '';
$lang = current_lang();
$T = require dirname(__DIR__).'/lang/'.lang_code($lang).'.php';
$maintenance = maintenance_active();
$adminAccess = isset($_GET['admin']) && $_GET['admin'] === '1';
$step = to_str($_GET['step'] ?? '');
// remember the page the user was sent here from, through the two-step verification step too
if (isset($_GET['next']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $nextTarget = login_return_target(to_str($_GET['next']));
    if ($nextTarget !== 'index.php') {
        $_SESSION['login_next'] = $nextTarget;
    } else {
        unset($_SESSION['login_next']);
    }
}
$afterLogin = static function (): never {
    $t = login_return_target(to_str($_SESSION['login_next'] ?? ''));
    unset($_SESSION['login_next']);
    redirect($t);
};
if ($step !== '2fa' && is_array($_SESSION['pending_2fa'] ?? null)) {
    $pendingExisting = $_SESSION['pending_2fa'];
    if (time() - to_int($pendingExisting['started_at'] ?? 0) <= 300) {
        redirect('login.php?step=2fa'.($adminAccess ? '&admin=1' : ''));
    } unset($_SESSION['pending_2fa']);
    $error = t('totp_invalid_or_expired');
}
if ($step === '2fa') {
    $pending = $_SESSION['pending_2fa'] ?? null;
    if (!is_array($pending)) {
        redirect('login.php');
    }
    if (time() - to_int($pending['started_at'] ?? 0) > 300) {
        unset($_SESSION['pending_2fa']);
        $error = t('totp_invalid_or_expired');
        $step = '';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = to_str($_POST['action'] ?? '');
    if ($action === 'cancel_2fa') {
        unset($_SESSION['pending_2fa']);
        redirect('login.php');
    }
    if ($action === 'verify_2fa') {
        $pending = $_SESSION['pending_2fa'] ?? null;
        if (!is_array($pending) || time() - to_int($pending['started_at'] ?? 0) > 300) {
            unset($_SESSION['pending_2fa']);
            $error = t('totp_invalid_or_expired');
            $step = '';
        } else {
            $login = to_str($pending['login'] ?? '');
            $ip = client_ip() ?? '0.0.0.0';
            $keyProblem = false;
            // a user locked after too many wrong codes cannot try again until the lock ends
            $lockLeft = totp_lock_remaining(to_int($pending['user_id'] ?? 0));
            if ($lockLeft > 0) {
                unset($_SESSION['pending_2fa']);
                $step = '';
                $error = t('totp_locked', ['minutes' => (string)max(1, (int)ceil($lockLeft / 60))]);
                $ok = false;
            } else {
                try {
                    $ok = totp_verify_pending_login(to_str($_POST['code'] ?? ''), isset($_POST['remember_device']));
                } catch (Throwable $e) {
                    error_log('[fnControl][totp-login] '.$e);
                    $ok = false;
                    $keyProblem = !totp_storage_available() || in_array($e->getMessage(), [t('totp_storage_unavailable'),t('totp_sodium_unavailable')], true);
                }
            }
            if ($ok) {
                $afterLogin();
            }
            if ($keyProblem) {
                // the server cannot read the 2FA key, so no code can ever be accepted. Not the user's fault:
                // do not count it as a failed attempt, keep the step open and show the recovery procedure.
                // Logged at most once per sign-in attempt and once per 5 minutes per login, so repeated POSTs cannot flood the history.
                if (empty($pending['key_problem_logged'])) {
                    $pending['key_problem_logged'] = 1;
                    $_SESSION['pending_2fa'] = $pending;
                    // Check + insert under a per-login named lock, so parallel sessions cannot both log. Any failure: do not log.
                    $lockName = 'fnc_2fa_keylog_'.substr(hash('sha256', $login), 0, 32);
                    $locked = false;
                    try {
                        $locked = db_named_lock(db(), $lockName, 2); // DB-01: schema-scoped
                        if ($locked) {
                            $rq = db()->prepare("SELECT 1 FROM history WHERE user_login=? AND event_type='2FA key unavailable' AND ts>=UTC_TIMESTAMP()-INTERVAL 5 MINUTE LIMIT 1");
                            $rq->execute([$login]);
                            if (!$rq->fetchColumn()) {
                                login_security_history($login, '2FA key unavailable', 'TOTP secret could not be decrypted on this server', $ip);
                            }
                        }
                    } catch (Throwable $e2) {
                        error_log('[fnControl][totp-keylog] '.$e2->getMessage());
                    } finally {
                        if ($locked) {
                            db_named_unlock(db(), $lockName);
                        }
                    }
                }
                $step = '2fa';
                $error = t('totp_key_unavailable_login');
            } elseif ($lockLeft > 0) {
                // already answered above
            } elseif (!empty($GLOBALS['totp_now_locked'])) {
                login_attempt_record($ip, $login, false);
                unset($_SESSION['pending_2fa']);
                $step = '';
                $error = t('totp_locked', ['minutes' => (string)FN_TOTP_LOCK_MINUTES]);
            } else {
                login_attempt_record($ip, $login, false);
                login_record_threshold_events($ip, $login);
                $pending['attempts'] = to_int($pending['attempts'] ?? 0) + 1;
                if ($pending['attempts'] >= 5) {
                    unset($_SESSION['pending_2fa']);
                    $step = '';
                    $error = t('totp_invalid_or_expired');
                } else {
                    $_SESSION['pending_2fa'] = $pending;
                    $step = '2fa';
                    $error = t('totp_invalid_or_expired');
                }
            }
        }
    } else {
        $error = attempt_login(to_str($_POST['login'] ?? ''), to_str($_POST['password'] ?? ''), $maintenance) ?? '';
        if ($error === '') {
            if (!empty($_SESSION['pending_2fa'])) {
                redirect('login.php?step=2fa'.($adminAccess ? '&admin=1' : ''));
            }$afterLogin();
        }
    }
}
require_once dirname(__DIR__) . '/app/core/product.php';
$appName = product_name();
/* fixed by the author, never a setting */$systemLogo = setting('system_logo_path', '');
$brandSrc = $systemLogo !== '' ? 'image.php?name='.rawurlencode(basename($systemLogo)) : asset_url('assets/img/brand/fnctrl-mark.svg');
?>
<!doctype html><html lang="<?=h($lang)?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($step === '2fa' ? t('totp_title') : t('login'))?> · <?=h($appName)?></title><link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="alternate icon" href="favicon.ico"><link rel="apple-touch-icon" href="assets/img/brand/apple-touch-icon.png"><link rel="manifest" href="site.webmanifest"><meta name="theme-color" content="#14263D"><?=theme_init_script()?><link rel="preload" href="<?=h('assets/fonts/Inter-Variable.woff2')?>" as="font" type="font/woff2" crossorigin><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"></head><body class="login"><a class="skip-link" href="#main"><?=h(t('skip_to_content'))?></a><main id="main" class="loginbox"><div class="card"><nav class="login-langs" aria-label="<?=h(t('language'))?>"><a class="<?= $lang === 'en' ? 'active' : '' ?>"<?=lang_link_attrs('en', $lang)?> href="?<?= $step === '2fa' ? 'step=2fa&amp;' : '' ?><?= $adminAccess ? 'admin=1&amp;' : '' ?>lang=en">EN</a><a class="<?= $lang === 'pt' ? 'active' : '' ?>"<?=lang_link_attrs('pt', $lang)?> href="?<?= $step === '2fa' ? 'step=2fa&amp;' : '' ?><?= $adminAccess ? 'admin=1&amp;' : '' ?>lang=pt">PT</a><a class="<?= $lang === 'nl' ? 'active' : '' ?>"<?=lang_link_attrs('nl', $lang)?> href="?<?= $step === '2fa' ? 'step=2fa&amp;' : '' ?><?= $adminAccess ? 'admin=1&amp;' : '' ?>lang=nl">NL</a></nav><div class="login-brand"><img src="<?=h($brandSrc)?>" alt=""><span class="login-brand-divider"></span><span class="login-wordmark"><b><span>fn</span><em>Ctrl</em></b><small>Precision in Every Operation.</small></span></div>
<?php if ($maintenance && !$adminAccess):?><div class="maintenance-login"><h2><?=h(t('maintenance_title'))?></h2><p><?=h(t('maintenance_description'))?></p><?php if (maintenance_message() !== ''):?><div class="alert warn"><?=h(maintenance_message())?></div><?php endif;?><a class="maintenance-admin-link" href="login.php?maintenance=1&amp;admin=1&amp;lang=<?=h($lang)?>"><?=h(t('maintenance_admin_access'))?></a></div>
<?php else:?>
<?php if (isset($_GET['password_set'])):?><div class="alert ok"><?=h(t('password_link_done'))?></div><?php endif;?><?php if (isset($_GET['session_revoked'])):?><div class="alert warn"><?=h(t('session_revoked_message'))?></div><?php endif;?><?php if (isset($_GET['expired'])):?><div class="alert warn"><?=h(t('session_expired'))?></div><?php endif;?><?php if ($error !== ''):?><div class="alert error"><?=h($error)?></div><?php endif;?>
<?php if ($step === '2fa'):?>
<h2><?=h(t('totp_title'))?></h2><p><?=h(t('totp_login_prompt'))?></p>
<form method="post"><?=csrf_field()?><input type="hidden" name="action" value="verify_2fa"><label><?=h(t('totp_code'))?><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required autofocus></label><label class="dialog-check"><input type="checkbox" name="remember_device" value="1" aria-describedby="totp-remember-hint"> <?=h(t('totp_remember_device'))?></label><small id="totp-remember-hint" class="muted totp-remember-hint"><?=h(t('totp_remember_hint'))?></small><button class="primary"><?=h(t('totp_verify'))?></button></form>
<form method="post" class="totp-back-form"><?=csrf_field()?><input type="hidden" name="action" value="cancel_2fa"><button type="submit" class="btn-secondary"><?=h(t('totp_back'))?></button></form>
<?php else:?>
<form method="post"><?=csrf_field()?><label><?=h(t('login'))?><input name="login" autocomplete="username" required autofocus></label><label><?=h(t('password'))?><span class="password-field"><input id="login-password" type="password" name="password" autocomplete="current-password" required><button type="button" class="password-toggle icon-btn" id="toggle-password" aria-label="<?=h(t('show_password'))?>" data-show-label="<?=h(t('show_password'))?>" data-hide-label="<?=h(t('hide_password'))?>" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button></span></label><button class="primary"><?=h(t('sign_in'))?></button></form><?php if (!$maintenance && function_exists('mail_feature') && mail_feature('reset')):/* 2.8.0 */?><p class="login-forgot"><a href="password-link.php?forgot=1&amp;lang=<?=h($lang)?>"><?=h(t('password_forgot_link'))?></a></p><?php endif;?><?php if ($maintenance):?><p class="muted maintenance-admin-note"><?=h(t('maintenance_admin_only'))?></p><?php endif;?>
<?php endif;?><?php endif;?></div><footer class="login-footer">fnCtrl v<?=h(trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')))?> · <a href="<?=h(app_url('changelog'))?>"><?=h(t('whats_new'))?></a> · <a href="privacy.php"><?=h(t('privacy'))?></a> · <?=h(t('developed_by_fnb'))?> · <span class="nowrap">© <?=date('Y')?> FNB</span></footer></main><script src="<?=h(asset_url('assets/app.js'))?>"></script></body></html>
