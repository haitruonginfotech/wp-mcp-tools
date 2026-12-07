<?php
// Smoke test of the Wordfence tools with in-memory stand-ins for Wordfence's classes:  php tests/wordfence-smoke.php
define( 'ABSPATH', '/x/' );
define( 'WORDFENCE_VERSION', '9.2.0' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} }
function is_wp_error($x){return $x instanceof WP_Error;}
function absint($v){return abs((int)$v);}
function wp_strip_all_tags($s){return strip_tags($s);}
function sanitize_text_field($s){return trim(strip_tags($s));}
class wfConfig {
	static $d=array('whitelisted'=>'10.0.0.1','loginSecurityEnabled'=>'1','loginSec_maxFailures'=>'20','alertEmails'=>'a@x.com','totalIPsBlocked'=>3,'lastScanCompleted'=>'ok','scanTime'=>1796000000,'isPaid'=>'');
	static $saved=0;
	static function get($k,$def=false){return self::$d[$k]??$def;}
	static function set($k,$v){self::$d[$k]=$v;}
	static function remove($k){unset(self::$d[$k]);}
	static function preprocess(&$c,$tz=null){}
	static function validate($c){ $e=array(); if(isset($c['loginSec_maxFailures'])&&((int)$c['loginSec_maxFailures']<1||(int)$c['loginSec_maxFailures']>1000))$e[]=array('option'=>'loginSec_maxFailures','error'=>'Out of range'); return $e?:true; }
	static function clean($c){return $c;}
	static function save($c){ self::$saved++; foreach($c as $k=>$v){ if($k==='wafStatus') wfWAFStub::$cfg['wafStatus']=$v; else self::$d[$k]=$v; } }
}
class wfWAFStub { static $cfg=array('wafStatus'=>'enabled'); function getConfig($k){return self::$cfg[$k]??null;} function getStorageEngine(){return $this;} }
class wfWAF { static function getInstance(){return new wfWAFStub();} }
class wfUtils { static $me='198.51.100.9'; static $scanLock=0; static function getIP(){return self::$me;} static function clearScanLock(){self::$scanLock++;} }
class wfUserIPRange { private $v; function __construct($v){$this->v=$v;} function isValidRange(){ return (bool)preg_match('/^[0-9a-f:.\/\-*]+$/i',$this->v); } }
class wfBlock {
	static $rows=array(); static $next=10;
	public $id,$type,$ip,$reason,$blockedHits=0,$blockedTime=1796000000,$lastAttempt=0,$expiration=0,$parameters=null;
	static function isWhitelisted($ip){ return in_array($ip,array('10.0.0.1'),true); }
	static function createIP($reason,$ip,$duration=0){ if(self::isWhitelisted($ip))return; $b=new self; $b->id=self::$next++; $b->type=1; $b->ip=$ip; $b->reason=$reason; $b->expiration=$duration?time()+$duration:0; self::$rows[]=$b; }
	static function findIPBlock($ip){ foreach(self::$rows as $b){ if($b->ip===$ip&&in_array($b->type,array(1,2,5,8,9),true))return $b; } return false; }
	static function unblockIP($ip){ self::$rows=array_values(array_filter(self::$rows,function($b)use($ip){return $b->ip!==$ip;})); }
	static function allBlocks($pre=false,$types=array(),$o=0,$l=-1,$s='type',$d='asc',$f=''){ return array_values(array_filter(self::$rows,function($b)use($types){return !$types||in_array($b->type,$types,true);})); }
	function __isset($k){return isset($this->$k);}
}
class wfIssues {
	static $i; static $rows=array();
	static function shared(){ return self::$i ?: self::$i=new self; }
	function getIssueCounts(){ $c=array(); foreach(self::$rows as $r){$c[$r['status']]=($c[$r['status']]??0)+1;} return $c; }
	function getIssues($o,$l,$io,$il){ $n=array(); $g=array(); foreach(self::$rows as $r){ if($r['status']==='new')$n[]=$r; else $g[]=$r; } return array('new'=>$n,'ignored'=>$g); }
	function getIssuesByIDs($ids){ return array_values(array_filter(self::$rows,function($r)use($ids){return in_array($r['id'],$ids);})); }
	function updateIssue($id,$st){ foreach(self::$rows as $k=>&$r){ if($r['id']==$id){ if($st==='delete')unset(self::$rows[$k]); else $r['status']=$st; } } }
}
class wfScanner { static $running=false; static function shared(){return new self;} function isRunning(){return self::$running;} function scanType(){return 'standard';} function lastScanTime(){return wfConfig::get('scanTime');} }
class wfScanEngine { static $started=0; static $kill=0; static function startScan(){ self::$started++; wfScanner::$running=true; return false; } static function requestKill(){self::$kill++;} }
class wfFirewall { function protectionMode(){return 'extended';} function ruleMode(){return 'community';} function overallStatus(){return 71.5;} }
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=$d;} }
require $R.'class-helpers.php'; require $R.'abilities/class-wordfence.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}

WPMCP_Wordfence::register();
t(count(WPMCP_Registry::$t)===10&&isset(WPMCP_Registry::$g['wordfence']),'10 tools + group');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback'])&&!empty($d['capability']),"callable: $s"); }
$write=array_keys(array_filter(WPMCP_Registry::$t,function($d){return empty($d['readonly']);}));
sort($write); $w=WPMCP_Wordfence::WRITE_TOOLS; sort($w);
t($write===$w,'WRITE_TOOLS matches the tools without readonly');
t(WPMCP_Wordfence::is_available(),'available');

wfIssues::$rows=array(
 array('id'=>1,'status'=>'new','type'=>'file','severity'=>100,'time'=>1796000000,'shortMsg'=>'Bad file','longMsg'=>'<b>Backdoor</b> in x.php','data'=>array('file'=>'wp-content/x.php')),
 array('id'=>2,'status'=>'ignoreP','type'=>'wfPluginUpgrade','severity'=>50,'time'=>1796000000,'shortMsg'=>'Old plugin','longMsg'=>'Upgrade','data'=>array('slug'=>'foo')),
);
$st=WPMCP_Wordfence::status();
t($st['version']==='9.2.0'&&$st['firewall']['mode']==='enabled'&&$st['scan']['issues']['new']===1&&$st['scan']['running']===false&&$st['totals']['allowlisted_ips']===1,'status: '.json_encode($st['firewall']));
$li=WPMCP_Wordfence::list_issues(array());
t($li['count']===1&&$li['issues'][0]['file']==='wp-content/x.php'&&strpos($li['issues'][0]['long'],'<b>')===false,'issues new only, tags stripped');
t(WPMCP_Wordfence::list_issues(array('status'=>'all'))['count']===2,'issues all');

// block / unblock
$b=WPMCP_Wordfence::block_ip(array('ip'=>'203.0.113.7','reason'=>'scanner','duration'=>3600));
t(!is_wp_error($b)&&$b['saved'],'block ip');
t(is_wp_error(WPMCP_Wordfence::block_ip(array('ip'=>'198.51.100.9')))&&WPMCP_Wordfence::block_ip(array('ip'=>'198.51.100.9'))->c==='wpmcp_wordfence_self','own address refused');
t(WPMCP_Wordfence::block_ip(array('ip'=>'10.0.0.1'))->c==='wpmcp_wordfence_allowlisted','allowlisted refused');
t(WPMCP_Wordfence::block_ip(array('ip'=>'nope'))->c==='wpmcp_wordfence_ip','bad ip refused');
$lb=WPMCP_Wordfence::list_blocks(array('kind'=>'ip'));
t($lb['total']===1&&$lb['blocks'][0]['ip']==='203.0.113.7'&&$lb['blocks'][0]['kind']==='ip','list blocks');
t(WPMCP_Wordfence::list_blocks(array('search'=>'zzz'))['total']===0,'search filter');
t(is_wp_error(WPMCP_Wordfence::list_blocks(array('kind'=>'x'))),'bad kind');
$u=WPMCP_Wordfence::unblock_ip(array('ip'=>'203.0.113.7'));
t($u['unblocked']&&$u['had_block']&&WPMCP_Wordfence::list_blocks(array())['total']===0,'unblock');

// allowlist + undo
$snap=WPMCP_Wordfence::snapshot('wordfence-allowlist',array('action'=>'add','ips'=>array('192.0.2.0/24')));
$a=WPMCP_Wordfence::allowlist(array('action'=>'add','ips'=>array('192.0.2.0/24','10.0.0.1')));
t($a['saved']&&$a['allowlisted_ips']===array('10.0.0.1','192.0.2.0/24'),'allowlist add (dup skipped)');
t(WPMCP_Wordfence::allowlist(array('action'=>'add','ips'=>array('bad ip!')))->c==='wpmcp_wordfence_ips','bad range refused');
t(WPMCP_Wordfence::allowlist(array('action'=>'add','ips'=>array('1.1.1.1,2.2.2.2')))->c==='wpmcp_wordfence_ips','comma refused');
$done=WPMCP_Wordfence::finish($snap,$a);
t(is_array($done)&&WPMCP_Wordfence::restore($done,'CHANGED')===true&&wfConfig::get('whitelisted')==='10.0.0.1','undo allowlist');
WPMCP_Wordfence::allowlist(array('action'=>'add','ips'=>array('192.0.2.5')));
t(WPMCP_Wordfence::restore($done,'CHANGED')==='CHANGED','undo refused when changed again');
t(WPMCP_Wordfence::allowlist(array('action'=>'remove','ips'=>array('192.0.2.5')))['allowlisted_ips']===array('10.0.0.1'),'allowlist remove');

// issues
$ui=WPMCP_Wordfence::update_issues(array('ids'=>array(1,99),'action'=>'ignore_always'));
t($ui['saved']&&$ui['changed']===array(1)&&$ui['not_found']===array(99)&&wfIssues::$rows[0]['status']==='ignoreP','ignore issue, missing reported');
t(WPMCP_Wordfence::update_issues(array('ids'=>array(1),'action'=>'zap'))->c==='wpmcp_wordfence_action','bad issue action');
t(WPMCP_Wordfence::update_issues(array('ids'=>range(1,101),'action'=>'delete'))->c==='wpmcp_wordfence_ids','over 100 ids refused');

// options
$go=WPMCP_Wordfence::get_options(array('keys'=>array('loginSec_maxFailures','wafStatus')));
t($go['options']['loginSec_maxFailures']==='20'&&$go['options']['wafStatus']==='enabled','get options');
t(is_wp_error(WPMCP_Wordfence::get_options(array('keys'=>array('apiKey')))),'secret not readable');
t(WPMCP_Wordfence::update_options(array('options'=>array('apiKey'=>'x')))->c==='wpmcp_wordfence_option','secret not writable');
t(WPMCP_Wordfence::update_options(array('options'=>array('wafStatus'=>'disabled')))->c==='wpmcp_wordfence_value','firewall off refused');
t(WPMCP_Wordfence::update_options(array('options'=>array('loginSec_maxFailures'=>5000)))->c==='wpmcp_wordfence_invalid'&&wfConfig::$saved===0,'Wordfence validation error: nothing saved');
$dr=WPMCP_Wordfence::update_options(array('dry_run'=>true,'options'=>array('loginSec_maxFailures'=>5)));
t(!is_wp_error($dr)&&!$dr['saved']&&$dr['changes']['loginSec_maxFailures']['to']==='5'&&wfConfig::get('loginSec_maxFailures')==='20','dry run');
$in=array('options'=>array('loginSec_maxFailures'=>5,'loginSecurityEnabled'=>false,'wafStatus'=>'learning-mode'));
$s2=WPMCP_Wordfence::snapshot('wordfence-update-options',$in);
$r=WPMCP_Wordfence::update_options($in);
t(!is_wp_error($r)&&$r['saved']&&wfConfig::get('loginSec_maxFailures')==='5'&&wfConfig::get('loginSecurityEnabled')==='0'&&wfWAFStub::$cfg['wafStatus']==='learning-mode','options saved: '.json_encode($r['changes']??$r));
$d2=WPMCP_Wordfence::finish($s2,$r);
t(WPMCP_Wordfence::restore($d2,'CHANGED')===true&&wfConfig::get('loginSec_maxFailures')==='20'&&wfConfig::get('loginSecurityEnabled')==='1'&&wfWAFStub::$cfg['wafStatus']==='enabled','undo options');
$same=WPMCP_Wordfence::update_options(array('options'=>array('loginSec_maxFailures'=>20)));
t(!$same['saved']&&isset($same['note']),'same value saves nothing');
t(WPMCP_Wordfence::finish(WPMCP_Wordfence::snapshot('wordfence-update-options',array('dry_run'=>true,'options'=>array('alertEmails'=>'x')))??array('old'=>array()),array('saved'=>false))===null,'no undo entry for dry run');

// scan
$sc=WPMCP_Wordfence::scan(array('action'=>'start'));
t($sc['started']&&wfScanEngine::$started===1,'scan start');
t(WPMCP_Wordfence::scan(array('action'=>'start'))['started']===false&&wfScanEngine::$started===1,'already running: not started twice');
t(WPMCP_Wordfence::scan(array('action'=>'stop'))['stop_requested']&&wfScanEngine::$kill===1&&wfUtils::$scanLock===1,'scan stop');
t(WPMCP_Wordfence::scan(array('action'=>'x')) instanceof WP_Error,'bad scan action');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
