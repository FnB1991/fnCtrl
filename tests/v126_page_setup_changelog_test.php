<?php
declare(strict_types=1);
$root=dirname(__DIR__);$settings=(string)file_get_contents($root.'/app/views/settings.php');$page=(string)file_get_contents($root.'/app/views/page-setup.php');$render=(string)file_get_contents($root.'/app/core/render.php');$index=(string)file_get_contents($root.'/public/index.php');$auth=(string)file_get_contents($root.'/app/core/auth.php');$data=require $root.'/app/data/changelog.php';$view=(string)file_get_contents($root.'/app/views/changelog.php');$new=(string)file_get_contents($root.'/app/views/new.php');$detail=(string)file_get_contents($root.'/app/views/detail.php');
$checks=[
 'Settings keeps sender and system but not print fields'=>str_contains($settings,'sender_name')&&!str_contains($settings,'cmr_copies')&&!str_contains($settings,'label_company')&&!str_contains($settings,'cmr_background'),
 'Page setup has CMR calibration and label tests'=>str_contains($page,'cmr_copies')&&str_contains($page,'cmr_offset_x_mm')&&str_contains($page,'calibration')&&str_contains($page,'label_company')&&str_contains($page,'pdf-label-test'),
 // TST-01: old label-test route -> label tab is checked by request in tests/front_controller_behaviour_test.php
 'New page setup permission is catalogued'=>str_contains($auth,"'admin.page_setup'")&&str_contains($render,"'page-setup'=>'admin.page_setup'"),
 'Operator default denies admin.page_setup'=>str_contains($auth,"if (str_starts_with(\$perm, 'admin.')) return false;"),
 'Footer and login expose What’s new'=>str_contains($render,"app_url('changelog')")&&str_contains((string)file_get_contents($root.'/public/login.php'),"app_url('changelog')"),
 'Changelog starts at the newest version (VERSION) and includes 1.0.x'=>($data[0]['version']??'')===trim((string)file_get_contents(dirname(__DIR__).'/VERSION'))&&in_array('1.0.x',array_column($data,'version'),true),
 'Changelog content is translated in EN/PT/NL'=>isset($data[0]['items'][0]['en'],$data[0]['items'][0]['pt'],$data[0]['items'][0]['nl']),
 'Current version shows installed pill (computed from VERSION, pl21)'=>str_contains($view,"\$installed=\$belongsTo(\$currentVersion")&&str_contains($view,"t('installed')"),
 'New CMR responsible block follows cargo and precedes generate buttons'=>strpos($new,"t('section_cargo')")<strpos($new,"t('responsible_section')")&&strpos($new,"t('responsible_section')")<strpos($new,"t('create_cmr')"), /* v1.3.0-pl2: single Create CMR button */
 'New CMR optional VAT and user-controlled suggestion flow exist'=>str_contains($new,'customer_vat_number')&&str_contains($new,'id="customer-match"'), // 2.5.0: suggestions are offered beside the fields (Use suggestion / Keep as typed)
 'Shipment detail formats weights and resolves display names'=>str_contains($detail,'format_weight')&&str_contains($detail,'display_user_identity'),
 'No inline scripts or event attributes added to new views'=>!preg_match('/<script\b(?![^>]*\bsrc=)|\son[a-z]+\s*=/i',$page.$view),
];
foreach($checks as $label=>$ok)echo ($ok?'PASS':'FAIL').' '.$label.PHP_EOL;
exit(in_array(false,$checks,true)?1:0);
