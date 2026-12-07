<?php
declare(strict_types=1);
// PL6 regression coverage for security controls introduced in PL5 and refined in PL6.
$root=dirname(__DIR__);$read=static fn(string $p):string=>(string)file_get_contents($root.'/'.$p);$checks=[];
$bootstrap=$read('app/core/bootstrap.php');
$checks['CSP nonce helper remains compatible']=str_contains($bootstrap,"base64_encode(random_bytes(16))")&&str_contains($bootstrap,'function csp_nonce()');
$checks['CSP Report-Only script-src is self only']=str_contains($bootstrap,"script-src 'self'")&&!str_contains($bootstrap,"script-src 'self' 'nonce-");
$checks['CSP enforcement is configured from config.php, not CSP_ENFORCE']=str_contains($bootstrap, '$GLOBALS[\'CONFIG\'][\'csp_enforce\'] ?? true')&&!str_contains($bootstrap,'CSP_ENFORCE');
$checks['CSP enforcement policy retains frame-ancestors self']=str_contains($bootstrap,"frame-ancestors 'self'")&&str_contains($bootstrap,"header('Content-Security-Policy: ' . \$cspPolicy)");
foreach(['Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()','Cross-Origin-Opener-Policy: same-origin','X-Robots-Tag: noindex, nofollow','X-XSS-Protection: 0'] as $header)$checks['security header '.$header]=str_contains($bootstrap,$header);
$checks['Host session cookie name']=str_contains($bootstrap,"session_name('__Host-fnc')");
$checks['session cookie Secure, HttpOnly, SameSite=Lax, path=/']=str_contains($bootstrap,"['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']");
foreach(['app/views/customers.php'=>'customers.js','app/views/new.php'=>'shipment-form.js','app/views/shipments.php'=>'shipments.js','app/views/update-database.php'=>'update-database.js'] as $view=>$asset)$checks['external script loaded by '.$view]=str_contains($read($view),"assets/{$asset}");
$checks['no runScripts or nonce meta in views']=!str_contains(implode('',array_map(static fn($f)=>(string)file_get_contents($f),glob($root.'/app/views/*.php')?:[])),'runScripts')&&!str_contains($read('app/core/render.php'),'csp-nonce')&&!str_contains($read('public/login.php'),'csp-nonce');
// TST-01: login-attempt retention (30 days) is checked by behaviour in tests/v127pl22_security_integration_test.php (privacy_housekeeping deletes 30-day-old attempts)
$css=$read('public/assets/app.css');// v1.4.0-pl3: three self-hosted Inter faces (variable up to 400, static Medium 500-700, Black 800-900); fonts never come from an external host
preg_match_all('/@font-face\{[^}]*\}/',$css,$ff);$checks['three self-hosted Inter @font-face rules, no external fonts']=count($ff[0])===3&&!array_filter($ff[0],fn($r)=>!preg_match('/font-family:Inter;src:url\(fonts\/Inter-[A-Za-z]+\.woff2\)/',$r))&&!preg_match('/@import|fonts\.googleapis|url\(https?:/i',$css);
foreach(['Inter-SemiBold.woff2','Inter-Bold.woff2','Inter-ExtraBold.woff2'] as $font)$checks['removed '.$font]=!is_file($root.'/public/assets/fonts/'.$font);
foreach(['app/core/render.php','public/login.php'] as $file){$src=$read($file);$checks['font preload unversioned in '.$file]=str_contains($src,'assets/fonts/Inter-Variable.woff2')&&!str_contains($src,'Inter-Variable.woff2?v=');}
$checks['installer endpoint removed']=!is_file($root.'/public/install/index.php')&&str_contains($read('app/core/system_updates.php'),'public/install/install.lock');
$checks['CMR missing SH is translated HTTP 404']=str_contains($read('app/core/documents.php'),"http_response_code(404)")&&str_contains($read('app/core/documents.php'),"exit(t('err_shipment_not_found'))");
$checks['login username and password autocomplete']=str_contains($read('public/login.php'),'autocomplete="username"')&&str_contains($read('public/login.php'),'autocomplete="current-password"');
$checks['password change autocomplete']=str_contains($read('app/views/password.php'),'autocomplete="current-password"')&&substr_count($read('app/views/password.php'),'autocomplete="new-password"')===2;
$checks['user creation password autocomplete']=str_contains($read('app/views/user-dialog.php'),'autocomplete="new-password"');
$checks['system update password fields use current-password']=substr_count($read('app/views/system-update.php'),'autocomplete="current-password"')>=4;
$failed=0;foreach($checks as $name=>$ok){echo ($ok?'PASS ':'FAIL ').$name."\n";if(!$ok)$failed++;}
echo count($checks).' checks, '.$failed." failed\n";exit($failed?1:0);
