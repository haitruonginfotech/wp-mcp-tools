<?php
// Smoke test of the Code Snippets tools with stand-ins for the plugin's functions:  php tests/code-snippets-smoke.php
namespace Code_Snippets\Model {
	class Snippet { public $id=0,$name='',$desc='',$code='',$tags=array(),$scope='global',$priority=10,$active=0,$trashed=false,$locked=false,$modified='2026-12-08',$code_error=null,$network=false;
		function __construct($d=array()){ foreach((array)$d as $k=>$v)$this->$k=$v; }
		function __get($k){ if($k==='type')return self::get_type_from_scope($this->scope); return null; }
		static function get_all_scopes(){return array('global','admin','front-end','single-use','content','head-content','body-content','footer-content','admin-css','site-css','site-head-js','site-footer-js','condition');}
		static function get_type_from_scope($s){ if(substr($s,-4)==='-css')return 'css'; if(substr($s,-3)==='-js')return 'js'; if(substr($s,-7)==='content')return 'html'; return 'php'; } }
}
namespace Code_Snippets\Utils { class Validator { function __construct(public $c){} function validate(){ return strpos($this->c,'function dup()')!==false ? array('message'=>'Function dup already exists','line'=>1) : false; } } }
namespace Code_Snippets {
	use Code_Snippets\Model\Snippet;
	global $DB,$LOG; $DB=array(); $LOG=array();
	function get_snippets($ids=array(),$n=null){ global $DB; return array_values($DB); }
	function get_snippet($id=0,$n=null){ global $DB; return $DB[$id]??new Snippet(); }
	function save_snippet($s){ global $DB,$LOG; if(!$s->id){ $s->id=count($DB)+1; } $DB[$s->id]=$s; $LOG[]='save:'.$s->id.':active='.$s->active; return $s; }
	function deactivate_snippet($id,$n=null){ global $DB,$LOG; $DB[$id]->active=0; $LOG[]='deactivate'; return $DB[$id]; }
	function trash_snippet($id,$n=null){ global $DB; $DB[$id]->trashed=true; $DB[$id]->active=0; return true; }
	function restore_snippet($id,$n=null){ global $DB; $DB[$id]->trashed=false; return true; }
	function delete_snippet($id,$n=null){ global $DB; unset($DB[$id]); return true; }
}
namespace {
define('ABSPATH','/x/'); define('CODE_SNIPPETS_VERSION','4.2.0');
class WP_Error{public $c,$m;function __construct($c='',$m=''){$this->c=$c;$this->m=$m;}function get_error_message(){return $this->m;}}
function is_wp_error($x){return $x instanceof WP_Error;} function absint($v){return abs((int)$v);}
function sanitize_text_field($s){return trim(strip_tags($s));} function wp_kses_post($s){return $s;} function admin_url($p=''){return 'https://x/wp-admin/'.$p;}
class WPMCP_Helpers{static function error($c,$m,$s=400){return new WP_Error('wpmcp_'.$c,$m);}
 static function s_str($d,$e=array()){return array_merge(array('type'=>'string','description'=>$d),$e);} static function s_int($d,$e=array()){return array_merge(array('type'=>'integer','description'=>$d),$e);}}
class WPMCP_Registry{static $t=array(); static function add_group($g,$a){} static function add($g,$s,$d){self::$t[$s]=$d;}}
require __DIR__.'/../includes/abilities/class-code-snippets.php';
$ok=0;$bad=0; function t($n,$c){global $ok,$bad; if($c){$ok++;}else{$bad++;echo "FAIL $n\n";}}
function code($r){return is_wp_error($r)?$r->c:'ok';}
$W=array('WPMCP_Code_Snippets','write'); $R=array('WPMCP_Code_Snippets','read');
WPMCP_Code_Snippets::register();
t('tools', array_keys(WPMCP_Registry::$t)===array('code-snippets-read','code-snippets-write') && !empty(WPMCP_Registry::$t['code-snippets-read']['readonly']) && empty(WPMCP_Registry::$t['code-snippets-write']['readonly']));
$c=$W(array('action'=>'create','name'=>'Hello','code'=>"add_action('init','x');",'tags'=>array('a','b')));
t('create inactive', !is_wp_error($c) && $c['id']===1 && $c['status']==='inactive' && in_array('save:1:active=0',$GLOBALS['LOG'],true));
t('create never active even if asked', ($x=$W(array('action'=>'create','name'=>'N','code'=>'echo 1;','active'=>true))) && $x['status']==='inactive');
t('syntax error refused', code($W(array('action'=>'create','name'=>'Bad','code'=>'if ( {')))==='wpmcp_snippets_syntax');
t('validator refused', code($W(array('action'=>'create','name'=>'D','code'=>'function dup(){}')))==='wpmcp_snippets_conflict');
t('bad scope', code($W(array('action'=>'create','name'=>'S','code'=>'x','scope'=>'nowhere')))==='wpmcp_snippets_scope');
t('condition scope refused', code($W(array('action'=>'create','name'=>'S','code'=>'x','scope'=>'condition')))==='wpmcp_snippets_scope');
t('css skips php check', !is_wp_error($W(array('action'=>'create','name'=>'C','code'=>'a{color:red','scope'=>'site-css'))));
t('needs name+code', code($W(array('action'=>'create','name'=>'x')))==='wpmcp_snippets_fields');
$u=$W(array('action'=>'update','id'=>1,'code'=>'echo 2;','priority'=>5));
t('update inactive', !is_wp_error($u) && $u['updated']===array('code','priority') && $GLOBALS['DB'][1]->code==='echo 2;');
t('update scope refused', code($W(array('action'=>'update','id'=>1,'scope'=>'admin')))==='wpmcp_snippets_scope');
t('update nothing', code($W(array('action'=>'update','id'=>1)))==='wpmcp_snippets_fields');
$GLOBALS['DB'][1]->active=1;
t('active cannot be edited', code($W(array('action'=>'update','id'=>1,'code'=>'x')))==='wpmcp_snippets_state');
t('deactivate', $W(array('action'=>'deactivate','id'=>1))['status']==='inactive');
t('delete needs trash', code($W(array('action'=>'delete','id'=>1)))==='wpmcp_snippets_state');
t('trash', $W(array('action'=>'trash','id'=>1))['status']==='trashed');
t('trashed cannot be edited', code($W(array('action'=>'update','id'=>1,'name'=>'x')))==='wpmcp_snippets_state');
t('restore', $W(array('action'=>'restore','id'=>1))['status']==='inactive');
$GLOBALS['DB'][2]->locked=true;
t('locked refused', code($W(array('action'=>'trash','id'=>2)))==='wpmcp_snippets_locked');
$W(array('action'=>'trash','id'=>1));
t('delete trashed', $W(array('action'=>'delete','id'=>1))['deleted']===true && !isset($GLOBALS['DB'][1]));
t('missing', code($W(array('action'=>'trash','id'=>99)))==='wpmcp_snippets_not_found');
t('bad action', code($W(array('action'=>'activate','id'=>2)))==='wpmcp_snippets_action');
t('no activate action', !in_array('activate',\WPMCP_Code_Snippets::ACTIONS,true));
$l=$R(array()); t('list hides trashed + no code', $l['total']===2 && !isset($l['snippets'][0]['code']));
t('list newest first', $l['snippets'][0]['id']===3);
t('list trashed', count($R(array('status'=>'trashed'))['snippets'])===0);
t('list type css', $R(array('type'=>'css'))['total']===1);
$g=$R(array('id'=>2)); t('get one has code', $g['code']==='echo 1;' && $g['edit_url']!=='');
t('get missing', code($R(array('id'=>77)))==='wpmcp_snippets_not_found');
echo $bad?"$bad FAILED, $ok passed\n":"All $ok checks passed\n"; exit($bad?1:0);
}
