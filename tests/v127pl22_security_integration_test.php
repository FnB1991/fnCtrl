<?php
declare(strict_types=1);
// v1.2.7-pl22: manual SH numbering inside the shipment transaction, 90-day IP removal and the admin 2FA policy,
// run against a real database (SQLite in memory) through the real helpers.php / auth.php functions.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
final class FnSqlitePdo extends PDO{
  public static function tr(string $sql):string{
    $sql=str_replace(['INSERT IGNORE','UTC_TIMESTAMP()'],['INSERT OR IGNORE',"datetime('now')"],$sql);
    $sql=preg_replace('/\s+FOR UPDATE/i','',$sql);
    $sql=str_replace('ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)','ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value',$sql);
    $sql=preg_replace("/datetime\('now'\) - INTERVAL (\d+) DAY/","datetime('now','-$1 days')",$sql);
    return $sql;
  }
  public function prepare(string $query,array $options=[]):PDOStatement|false{return parent::prepare(self::tr($query),$options);}
  public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false{return parent::query(self::tr($query));}
  public function exec(string $statement):int|false{return parent::exec(self::tr($statement));}
}
$pdo=new FnSqlitePdo('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT,description TEXT DEFAULT '')");
$pdo->exec("CREATE TABLE sh_counters(period TEXT PRIMARY KEY,last_no INTEGER NOT NULL)");
$pdo->exec("CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT,ts TEXT,user_login TEXT,event_type TEXT,details TEXT,ip_address TEXT)");
$pdo->exec("CREATE TABLE login_attempts(id INTEGER PRIMARY KEY,created_at TEXT)");
$pdo->exec("CREATE TABLE trusted_devices(id INTEGER PRIMARY KEY,expires_at TEXT)");
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,totp_enabled_at TEXT)");
function db():PDO{return $GLOBALS['pdo'];}
$T=[];
require "$root/app/core/helpers.php";
require "$root/app/core/auth.php";

// --- manual SH numbering ---
$threw=false;try{sh_manual_next($pdo);}catch(LogicException $e){$threw=true;}
check('sh_manual_next refuses to run outside a transaction',$threw);
$pdo->beginTransaction();$first=sh_manual_next($pdo);$pdo->commit();
check('first manual SH ends with M0001',str_ends_with($first,'M0001')&&str_starts_with($first,'NL'));
$pdo->beginTransaction();$burned=sh_manual_next($pdo);$pdo->rollBack();
$pdo->beginTransaction();$next=sh_manual_next($pdo);$pdo->commit();
check('a rolled-back save does not burn the number (M0002 reused)',str_ends_with($burned,'M0002')&&$next===$burned);
check('sh_manual_next does not commit by itself',(function()use($pdo){$pdo->beginTransaction();sh_manual_next($pdo);$in=$pdo->inTransaction();$pdo->rollBack();return $in;})());
$ship=file_get_contents("$root/app/core/shipments.php");
$lockPos=strpos($ship,'GET_LOCK("cmr_shipment_write"');$callPos=strpos($ship,'sh_manual_next($pdo)');$beginPos=strpos($ship,'$pdo=db();$pdo->beginTransaction();');
check('save_shipment numbers the SH after beginTransaction and GET_LOCK',$lockPos!==false&&$callPos!==false&&$beginPos!==false&&$beginPos<$lockPos&&$lockPos<$callPos);
check('no other caller uses the old signature',!preg_match('/sh_manual_next\(\s*\)\s*;/',$ship.file_get_contents("$root/app/core/helpers.php")));

// --- IP removed after 90 days ---
$pdo->exec("INSERT INTO history(ts,user_login,event_type,ip_address) VALUES(datetime('now','-91 days'),'a','Login','10.0.0.1'),(datetime('now','-89 days'),'b','Login','10.0.0.2'),(datetime('now'),'c','Login','10.0.0.3')");
login_attempt_cleanup();
$ips=$pdo->query("SELECT user_login,ip_address FROM history ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
check('IP older than 90 days is removed',$ips['a']===null);
check('IP younger than 90 days is kept',$ips['b']==='10.0.0.2'&&$ips['c']==='10.0.0.3');
check('the log line itself is kept',count($ips)===3);
$pdo->exec("INSERT INTO history(ts,user_login,event_type,details,ip_address) VALUES(datetime('now','-100 days'),'d','Login blocked','IP threshold reached (20 failures in 15 minutes); IP=2001:db8::1',NULL),(datetime('now','-10 days'),'e','Login blocked','IP/login threshold reached (5 failures in 15 minutes); IP=10.1.2.3','10.1.2.3')");
history_ip_cleanup();
$det=$pdo->query("SELECT user_login,details FROM history WHERE user_login IN ('d','e')")->fetchAll(PDO::FETCH_KEY_PAIR);
check('old "IP=" text inside details is removed after 90 days',$det['d']==='IP threshold reached (20 failures in 15 minutes)');
check('recent details keep their text until day 90',str_contains($det['e'],'IP=10.1.2.3'));
check('new "Login blocked" lines no longer copy the IP into details',!str_contains(file_get_contents("$root/app/core/auth.php"),'IP=\'.$ip'));
// daily housekeeping without any sign-in
$pdo->exec("INSERT INTO history(ts,user_login,event_type,ip_address) VALUES(datetime('now','-120 days'),'f','Login','10.9.9.9')");
$GLOBALS['_settings_cache']['privacy_housekeeping_at']=(string)(time()-3600);
privacy_housekeeping_daily();
check('daily housekeeping waits 24 h between runs',$pdo->query("SELECT ip_address FROM history WHERE user_login='f'")->fetchColumn()==='10.9.9.9');
$GLOBALS['_settings_cache']['privacy_housekeeping_at']=(string)(time()-90000);
privacy_housekeeping_daily();
check('daily housekeeping runs from normal traffic (no sign-in needed)',$pdo->query("SELECT ip_address FROM history WHERE user_login='f'")->fetchColumn()===null&&(int)setting('privacy_housekeeping_at')>time()-60);
check('require_login triggers the daily housekeeping',str_contains(file_get_contents("$root/app/core/auth.php"),'privacy_housekeeping_daily();'));
// more than one batch of old "IP=" texts: all are cleaned in one run
$ins=$pdo->prepare("INSERT INTO history(ts,user_login,event_type,details) VALUES(datetime('now','-200 days'),'bulk','Login blocked',?)");
for($k=0;$k<1203;$k++)$ins->execute(['IP threshold reached; IP=10.0.'.intdiv($k,250).'.'.($k%250)]);
history_ip_cleanup(500);
check('all old IP texts cleaned in one run, past the 500-row batch',(int)$pdo->query("SELECT COUNT(*) FROM history WHERE user_login='bulk' AND details LIKE '%IP=%'")->fetchColumn()===0);
// login path: history clean-up only once a day
$pdo->exec("INSERT INTO history(ts,user_login,event_type,ip_address) VALUES(datetime('now','-120 days'),'g','Login','10.8.8.8')");
$pdo->exec("INSERT INTO login_attempts(created_at) VALUES(datetime('now','-40 days'))");
$GLOBALS['_settings_cache']['privacy_housekeeping_at']=(string)(time()-3600);
login_attempt_cleanup();
check('login path still deletes 30-day-old attempts every time',(int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE created_at < datetime('now','-30 days')")->fetchColumn()===0);
check('login path does not rescan history more than once a day',$pdo->query("SELECT ip_address FROM history WHERE user_login='g'")->fetchColumn()==='10.8.8.8');
$login=file_get_contents("$root/public/login.php");
check('2FA key unavailable at sign-in: recovery message instead of "wrong code"',str_contains($login,"t('totp_key_unavailable_login')")&&str_contains($login,'$keyProblem'));
check('key-problem history line is rate limited (once per sign-in, once per 5 minutes per login)',str_contains($login,'empty($pending[\'key_problem_logged\'])')&&str_contains($login,"event_type='2FA key unavailable' AND ts>=UTC_TIMESTAMP()-INTERVAL 5 MINUTE"));
check('key-problem check and insert are atomic (per-login GET_LOCK) and fail closed',str_contains($login,"SELECT GET_LOCK(?,2)")&&str_contains($login,"SELECT RELEASE_LOCK(?)")&&str_contains($login,'if($locked){')&&!str_contains($login,'$recent=false'));
check('cron script exists for idle days',is_file("$root/bin/fncontrol-housekeeping.php")&&str_contains(file_get_contents("$root/bin/fncontrol-housekeeping.php"),'privacy_housekeeping();'));

// --- admin 2FA policy ---
$pdo->exec("INSERT INTO users(id,role,totp_enabled_at) VALUES(1,'admin',NULL),(2,'admin','2026-01-01 00:00:00'),(3,'operator',NULL)");
$sodium=true;$GLOBALS['FN_TOTP_STORAGE_AVAILABLE']=true; // key storage OK
check('policy on by default (when sodium exists)',admin_2fa_policy_active()===$sodium);
check('admin without 2FA must enroll',admin_2fa_enrollment_required(['id'=>1,'role'=>'admin'])===$sodium);
check('admin with 2FA passes',admin_2fa_enrollment_required(['id'=>2,'role'=>'admin'])===false);
check('operator without 2FA is not forced',admin_2fa_enrollment_required(['id'=>3,'role'=>'operator','totp_enabled_at'=>null])===false);
$GLOBALS['_settings_cache']['admin_2fa_required']='0';
$GLOBALS['_settings_cache']['admin_2fa_required']='1';$GLOBALS['FN_TOTP_STORAGE_AVAILABLE']=false;
check('key storage unusable: admin is not locked out',admin_2fa_policy_active()===false&&admin_2fa_enrollment_required(['id'=>1,'role'=>'admin'])===false);
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE']=true;
$pdo->exec("ALTER TABLE users RENAME COLUMN totp_enabled_at TO totp_x");
check('2FA state unreadable: fail closed (admin must go to the password page)',admin_2fa_enrollment_required(['id'=>2,'role'=>'admin'])===true);
$pdo->exec("ALTER TABLE users RENAME COLUMN totp_x TO totp_enabled_at");
unset($GLOBALS['FN_TOTP_STORAGE_AVAILABLE']);
check('without totp.php loaded, storage counts as unavailable',totp_storage_available()===false);
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE']=true;$GLOBALS['_settings_cache']['admin_2fa_required']='0';
check('setting off disables the policy',admin_2fa_enrollment_required(['id'=>1,'role'=>'admin'])===false);
$GLOBALS['_settings_cache']['admin_2fa_required']='1';
$auth=file_get_contents("$root/app/core/auth.php");
check('require_login redirects to the password page but lets session pings through',str_contains($auth,"['password','keepalive','session-status','update-database']")&&str_contains($auth,"t('admin_2fa_unavailable')")&&str_contains($auth,"t('admin_2fa_required_message')"));
check('admins cannot turn 2FA off while required',str_contains(file_get_contents("$root/app/views/password.php"),"t('admin_2fa_cannot_disable')"));
check('settings page has the admin 2FA switch',str_contains(file_get_contents("$root/app/views/settings.php"),'name="admin_2fa_required"'));
exit($fail===0?0:1);
