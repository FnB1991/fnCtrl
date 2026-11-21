<?php
declare(strict_types=1);
// v1.3.0-pl10: totp.key is re-checked after creation with a fresh stat (no cached result) and the symlink check stays.
$src=(string)file_get_contents(dirname(__DIR__).'/app/core/totp.php');
$i=strpos($src,'clearstatcache(true,$path);');$j=strpos($src,"if(is_link(\$path)||!is_file(\$path))throw new RuntimeException(t('totp_storage_unavailable'));");
$ok=$i!==false&&$j!==false&&$i<$j&&str_contains($src,"if(is_link(\$path))throw new RuntimeException(t('totp_storage_unavailable'));");
echo ($ok?'PASS':'FAIL')." totp.key: stat cache cleared before the final symlink/file check; both symlink checks kept\n";
exit($ok?0:1);
