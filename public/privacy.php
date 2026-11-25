<?php
declare(strict_types=1);
if(!defined('FNCONTROL_TEST_BOOTSTRAP'))require dirname(__DIR__).'/app/core/bootstrap.php';
require_once dirname(__DIR__).'/app/core/lang_links.php';
$lang=current_lang();$T=require dirname(__DIR__).'/lang/'.$lang.'.php';
$signedIn=false;try{$signedIn=current_user()!==null;}catch(Throwable $e){$signedIn=false;}
require_once dirname(__DIR__) . '/app/core/product.php'; $appName=product_name(); /* v1.4.0-pl5: fixed by the author, never a setting */$systemLogo=setting('system_logo_path','');$brandSrc=$systemLogo!==''?'image.php?name='.rawurlencode(basename($systemLogo)):asset_url('assets/img/brand/fnctrl-mark.svg');
$backHref=$signedIn?'index.php':'login.php';
$langNames=['en'=>'English','pt'=>'Português','nl'=>'Nederlands'];
?>
<!doctype html><html lang="<?=h($lang)?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h(t('privacy_title'))?> · <?=h($appName)?></title><link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="alternate icon" href="favicon.ico"><link rel="apple-touch-icon" href="assets/img/brand/apple-touch-icon.png"><link rel="manifest" href="site.webmanifest"><meta name="theme-color" content="#14263D"><?=theme_init_script()?><link rel="preload" href="<?=h('assets/fonts/Inter-Variable.woff2')?>" as="font" type="font/woff2" crossorigin><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"></head><body class="login privacy-page"><a class="skip-link" href="#main"><?=h(t('skip_to_content'))?></a><main id="main" class="loginbox privacybox"><div class="card"><nav class="login-langs" aria-label="<?=h(t('language'))?>"><?php foreach($langNames as $code=>$name):?><a class="<?= $lang===$code?'active':'' ?>" href="?lang=<?=h($code)?>"<?=lang_link_attrs($code,$lang)?>><?=h(strtoupper($code))?></a><?php endforeach;?></nav><div class="login-brand"><img src="<?=h($brandSrc)?>" alt=""><span class="login-brand-divider"></span><span class="login-wordmark"><b><span>fn</span><em>Ctrl</em></b><small>Precision in Every Operation.</small></span></div>
<h1 class="privacy-title"><?=h(t('privacy_title'))?></h1>
<p><?=h(t('privacy_intro'))?></p>
<h2><?=h(t('privacy_data_h'))?></h2>
<ul class="privacy-list"><li><?=h(t('privacy_data_account'))?></li><li><?=h(t('privacy_data_history'))?></li><li><?=h(t('privacy_data_logins'))?></li><li><?=h(t('privacy_data_business'))?></li></ul>
<h2><?=h(t('privacy_purpose_h'))?></h2><p><?=h(t('privacy_purpose'))?></p>
<h2><?=h(t('privacy_cookies_h'))?></h2><p><?=h(t('privacy_cookies'))?></p>
<h2><?=h(t('privacy_services_h'))?></h2><p><?=h(t('privacy_services'))?></p>
<h2><?=h(t('privacy_rights_h'))?></h2><p><?=h(t('privacy_rights'))?></p>
<p><a class="btn btn-secondary" href="<?=h($backHref)?>"><?=h(t('privacy_back'))?></a></p>
</div><footer class="login-footer">fnControl v<?=h(trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')))?> · <?=h(t('developed_by_fnb'))?> · © <?=date('Y')?> FNB</footer></main></body></html>
