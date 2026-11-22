<?php
declare(strict_types=1);
// overnight 2026-11-22 (SEC-01): the 2FA failure limit cannot be reset by entering the password again.
// Same in-memory login_attempts double as tests/totp_login_flow_test.php (copied, renamed).
class OvnTotpStatement extends PDOStatement {
    private mixed $result=false;private int $affected=0;
    public function __construct(private OvnTotpPDO $db,private string $sql){}
    public function execute(?array $params=null):bool{$r=$this->db->run($this->sql,$params??[]);$this->result=$r['result']??false;$this->affected=$r['affected']??0;return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->result;}
    public function fetchColumn(int $column=0):mixed{return is_array($this->result)?(array_values($this->result)[$column]??false):$this->result;}
    public function rowCount():int{return $this->affected;}
}
class OvnTotpPDO extends PDO {
    public array $user;public array $failures=[];public array $devices=[];public bool $transaction=false;
    public function __construct(){ $this->user=['id'=>1,'login'=>'totp-user','display_name'=>'TOTP User','password_hash'=>password_hash('CorrectPassword123',PASSWORD_DEFAULT),'role'=>'admin','active'=>1,'must_change_pw'=>0,'language'=>'en','deleted_at'=>null,'locked_until'=>null,'totp_enabled_at'=>'2026-11-18 00:00:00','totp_secret_enc'=>null,'totp_last_step'=>null]; }
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new OvnTotpStatement($this,$query);}
    public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false{$s=new OvnTotpStatement($this,$query);$s->execute();return $s;}
    public function exec(string $statement):int|false{return 0;}
    public function beginTransaction():bool{$this->transaction=true;return true;}
    public function commit():bool{$this->transaction=false;return true;}
    public function rollBack():bool{$this->transaction=false;return true;}
    public function inTransaction():bool{return $this->transaction;}
    public function run(string $sql,array $p):array{
        if(str_starts_with($sql,'SELECT * FROM users WHERE login=?')){return ['result'=>($this->user['login']===$p[0]?$this->user:false)];}
        if(str_contains($sql,'SELECT id,login,display_name,role,active,must_change_pw,language,totp_secret_enc,totp_last_step FROM users')){return ['result'=>((int)$this->user['id']===(int)$p[0]?$this->user:false)];}
        if(str_starts_with($sql,'SELECT id FROM trusted_devices')){foreach($this->devices as $d)if($d['user_id']===(int)$p[0]&&hash_equals($d['token_hash'],(string)$p[1])&&$d['expires']>time())return ['result'=>$d['id']];return ['result'=>false];}
        if(str_starts_with($sql,'SELECT COUNT(*) FROM login_attempts')){$count=0;foreach($this->failures as $f){$match=true;if(str_contains($sql,'ip=? AND login=?'))$match=$f['ip']===$p[0]&&$f['login']===$p[1];elseif(str_contains($sql,'ip=?'))$match=$f['ip']===$p[0];elseif(str_contains($sql,'login=?'))$match=$f['login']===$p[0];if($match)$count++;}return ['result'=>$count];}
        if(str_starts_with($sql,'SELECT MAX(UNIX_TIMESTAMP(created_at))'))return ['result'=>time()];
        if(str_starts_with($sql,'INSERT INTO login_attempts')){$this->failures[]=['ip'=>$p[0],'login'=>$p[1],'success'=>(int)$p[2]];return ['affected'=>1];}
        if(str_starts_with($sql,'DELETE FROM login_attempts WHERE ip=?')){$this->failures=array_values(array_filter($this->failures,fn($f)=>!($f['ip']===$p[0]&&$f['login']===$p[1]&&$f['success']===0)));return ['affected'=>1];}
        if(str_starts_with($sql,'UPDATE users SET totp_last_step=?')){if($this->user['totp_last_step']===null||(int)$this->user['totp_last_step']<(int)$p[0]){$this->user['totp_last_step']=(int)$p[0];return ['affected'=>1];}return ['affected'=>0];}
        if(str_starts_with($sql,'INSERT INTO trusted_devices')){$this->devices[]=['id'=>count($this->devices)+1,'user_id'=>(int)$p[0],'token_hash'=>(string)$p[1],'expires'=>(int)$p[2]];return ['affected'=>1];}
        if(str_starts_with($sql,'UPDATE trusted_devices SET last_used_at'))return ['affected'=>1];
        if(str_starts_with($sql,'UPDATE users SET failed_logins=0'))return ['affected'=>1];
        if(str_starts_with($sql,'UPDATE users SET language='))return ['affected'=>1];
        if(str_starts_with($sql,'INSERT INTO user_sessions')||str_starts_with($sql,'INSERT INTO history'))return ['affected'=>1];
        return ['affected'=>1];
    }
}
$GLOBALS['ovn_totp_db']=new OvnTotpPDO();
function db():PDO{return $GLOBALS['ovn_totp_db'];}
function t(string $key,array $vars=[]):string{$a=require dirname(__DIR__).'/lang/en.php';$v=(string)($a[$key]??$key);foreach($vars as $k=>$x)$v=str_replace('{'.$k.'}',(string)$x,$v);return $v;}
function client_ip():?string{return '192.0.2.44';}
function uuidv4():string{return bin2hex(random_bytes(16));}
function setting(string $key,string $default=''):string{return $default;}
$fnTotpTmp=sys_get_temp_dir().'/fnc-ovn-totp-'.getmypid().'-'.bin2hex(random_bytes(4));define('FN_TEST_TOTP_KEY_PATH',$fnTotpTmp.'/secrets/totp.key');
require dirname(__DIR__).'/app/core/totp.php';require dirname(__DIR__).'/app/core/auth.php';
if(session_status()!==PHP_SESSION_ACTIVE)session_start();ob_start(); // results are printed at the end, so session_regenerate_id() runs before any output$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 Chrome/130 Windows';
$fail=0;function ovn_check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$db=$GLOBALS['ovn_totp_db'];$secret=totp_generate_secret();$db->user['totp_secret_enc']=totp_encrypt_secret($secret);
$pairFails=fn()=>count(array_filter($db->failures,fn($f)=>$f['ip']==='192.0.2.44'&&$f['login']==='totp-user'&&$f['success']===0));
// 4 wrong 2FA codes (recorded exactly like public/login.php does), then the correct password again.
$_SESSION=[];$_COOKIE=[];$db->failures=[];for($i=0;$i<4;$i++)login_attempt_record('192.0.2.44','totp-user',false);
$error=attempt_login('totp-user','CorrectPassword123');
ovn_check('correct password with 2FA pending: second step opened',$error===null&&!empty($_SESSION['pending_2fa'])&&empty($_SESSION['uid']));
ovn_check('correct password does NOT clear the earlier failed 2FA codes',$pairFails()===4);
login_attempt_record('192.0.2.44','totp-user',false);$_SESSION=[];
$error=attempt_login('totp-user','CorrectPassword123');
ovn_check('fifth failure reaches the limit even after re-entering the password',is_string($error)&&$error!=='');
// A complete sign-in (valid code) clears the pair's failures.
$db->failures=[];for($i=0;$i<2;$i++)login_attempt_record('192.0.2.44','totp-user',false);$_SESSION=[];
attempt_login('totp-user','CorrectPassword123');$code=totp_code($secret,(int)floor(time()/30));
ovn_check('valid 2FA code completes the sign-in',totp_verify_pending_login($code,false)&&(int)($_SESSION['uid']??0)===1);
ovn_check('complete sign-in clears the failed attempts of the pair',$pairFails()===0);
// Without 2FA the password alone completes the sign-in and clears failures as before.
$db->user['totp_enabled_at']=null;$db->failures=[];for($i=0;$i<2;$i++)login_attempt_record('192.0.2.44','totp-user',false);$_SESSION=[];
$error=attempt_login('totp-user','CorrectPassword123');
ovn_check('no 2FA: password sign-in still clears failures',$error===null&&$pairFails()===0&&(int)($_SESSION['uid']??0)===1);
$path=totp_secret_key_path();if(str_starts_with($path,sys_get_temp_dir())){if(is_file($path))unlink($path);@rmdir(dirname($path));@rmdir(dirname(dirname($path)));}
ob_end_flush();
exit($fail===0?0:1);
