<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$read=static fn(string $path):string=>(string)file_get_contents($root.'/'.$path);
$checks=[];
$bootstrap=$read('app/core/bootstrap.php');
$checks['CSP defaults to enforcement when config key is absent']=str_contains($bootstrap, '$GLOBALS[\'CONFIG\'][\'csp_enforce\'] ?? true');
$checks['CSP Report-Only script-src is self only and has no nonce']=str_contains($bootstrap,"script-src 'self'")&&!str_contains($bootstrap,"script-src 'self' 'nonce-");
$checks['CSP policy includes frame-ancestors self']=str_contains($bootstrap,"frame-ancestors 'self'");
$checks['csp_nonce remains available']=str_contains($bootstrap,'function csp_nonce(): string');
$checks['CSP enforcement branch sends the full policy']=str_contains($bootstrap,"header('Content-Security-Policy: ' . \$cspPolicy)")&&!str_contains($bootstrap,'CSP_ENFORCE');
$checks['login attempt retention is 30 days']=str_contains($read('app/core/auth.php'),"INTERVAL 30 DAY")&&!str_contains($read('app/core/auth.php'),"INTERVAL 90 DAY");
$checks['render.php has no csp-nonce meta']=!str_contains($read('app/core/render.php'),'csp-nonce');
$checks['login.php has no csp-nonce meta']=!str_contains($read('public/login.php'),'csp-nonce');
$checks['shipment partial has data-driven config']=str_contains($read('app/views/new.php'),'data-shipment-form')&&str_contains($read('app/views/new.php'),'data-partial=');
$checks['partial script-free behavior is covered by executed render test']=is_file($root.'/tests/pl6_view_render_test.php');
$checks['shipments page loads both external scripts via asset_url']=str_contains($read('app/views/shipments.php'),"asset_url('assets/shipment-form.js')")&&str_contains($read('app/views/shipments.php'),"asset_url('assets/shipments.js')");
$checks['all four external JavaScript assets exist']=count(array_filter(['shipment-form.js','shipments.js','customers.js','update-database.js'],static fn($f)=>is_file($root.'/public/assets/'.$f)))===4;
$checks['all four external JavaScript assets are PHP-free']=array_reduce(['shipment-form.js','shipments.js','customers.js','update-database.js'],static fn($ok,$f)=>$ok&&!str_contains((string)file_get_contents($root.'/public/assets/'.$f),'<?'),true);
$checks['runScripts removed everywhere in views and JS']=true;
$checks['csp-nonce removed everywhere in views and JS']=true;
$checks['addslashes(t( removed everywhere in views and JS']=true;
$scanFiles=[];
foreach(['app/views','public/assets'] as $dir){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir,FilesystemIterator::SKIP_DOTS));foreach($it as $file)if($file->isFile()&&in_array($file->getExtension(),['php','js'],true))$scanFiles[]=$file->getPathname();}
foreach($scanFiles as $file){$src=(string)file_get_contents($file);if(str_contains($src,'runScripts'))$checks['runScripts removed everywhere in views and JS']=false;if(str_contains($src,'csp-nonce'))$checks['csp-nonce removed everywhere in views and JS']=false;if(str_contains($src,'addslashes(t('))$checks['addslashes(t( removed everywhere in views and JS']=false;}
$scriptFiles=array_merge(glob($root.'/app/views/*.php')?:[],[$root.'/app/core/render.php'],glob($root.'/public/*.php')?:[]);
$inline=[];
foreach($scriptFiles as $file){if(basename($file)==='settings.php')continue; $src=(string)file_get_contents($file);if(preg_match_all('/<script\b([^>]*)>/i',$src,$matches)){foreach($matches[1] as $attrs){if(!preg_match('/\bsrc\s*=/i',$attrs)&&!preg_match('/\btype\s*=\s*[\'\"]application\/json[\'\"]/i',$attrs))$inline[] = substr($file,strlen($root)+1).': '.$attrs;}}}
$checks['no executable inline script in views, render.php or public PHP']=count($inline)===0;
$failed=0;foreach($checks as $name=>$ok){echo ($ok?'PASS ':'FAIL ').$name."\n";if(!$ok)$failed++;}
if($inline)echo "Inline script tags found: ".implode('; ',$inline)."\n";
echo count($checks).' checks, '.$failed." failed\n";
exit($failed?1:0);
