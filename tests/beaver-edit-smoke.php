<?php
// Smoke test of the Beaver Builder tools' WordPress glue with in-memory stubs:  php tests/beaver-edit-smoke.php
define( 'ABSPATH', '/x/' ); define( 'FL_BUILDER_VERSION', '2.6.2.3' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} }
function is_wp_error($x){return $x instanceof WP_Error;}
$META=array(); $POSTS=array(5=>(object)array('ID'=>5,'post_status'=>'publish'),6=>(object)array('ID'=>6,'post_status'=>'draft'),7=>(object)array('ID'=>7,'post_status'=>'publish')); $FLUSH=0; $ACTIONS=0;
function get_post($id){global $POSTS;return $POSTS[$id]??null;}
function unslash($v){ if(is_string($v))return stripslashes($v); if(is_array($v)){foreach($v as $k=>$x)$v[$k]=unslash($x);return $v;} if(is_object($v)){foreach(get_object_vars($v) as $k=>$x)$v->$k=unslash($x);return $v;} return $v; }
function get_post_meta($id,$k,$single=false){global $META;return isset($META[$id][$k])?unserialize(serialize($META[$id][$k])):'';}
function update_post_meta($id,$k,$v){global $META;$META[$id][$k]=unserialize(serialize(unslash($v)));return true;}
function delete_post_meta($id,$k){global $META;unset($META[$id][$k]);return true;}
function metadata_exists($t,$id,$k){global $META;return isset($META[$id][$k]);}
function absint($v){return abs((int)$v);} function current_user_can($c,$id=null){return true;} function clean_post_cache($id){global $FLUSH;$FLUSH++;}
function do_action($a,...$x){global $ACTIONS;$ACTIONS++;} function get_the_title($id){return 'T';} function get_post_status($id){global $POSTS;return $POSTS[$id]->post_status;}
class FLBuilderModel { public static $modules=array('heading'=>1,'rich-text'=>1); static $cleared=array();
	static function delete_all_asset_cache($id){self::$cleared[]=$id;} static function get_module_defaults($t){return (object)array('tag'=>'h3','heading'=>'');} }
class WPMCP_Undo { const MAX_LEN = 300000; }
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=$d;} }
require $R.'class-helpers.php'; require $R.'class-beaver-tree.php'; require $R.'abilities/class-beaver-edit.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}
function nd($id,$type,$parent,$pos,$settings){return (object)array('node'=>$id,'type'=>$type,'parent'=>$parent,'position'=>$pos,'settings'=>$settings,'global'=>false);}
function layout(){return array(
 'r'=>nd('r','row',null,0,(object)array('css'=>"a\\b'c")),'g'=>nd('g','column-group','r',0,''),'c'=>nd('c','column','g',0,(object)array('size'=>100)),
 'h'=>nd('h','module','c',0,(object)array('type'=>'heading','heading'=>'Old title','tag'=>'h1')));}
$META[5]=array('_fl_builder_data'=>layout(),'_fl_builder_draft'=>layout(),'_fl_builder_enabled'=>1);
$META[6]=array('_fl_builder_data'=>layout(),'_fl_builder_enabled'=>1);
$META[7]=array('_fl_builder_data'=>layout(),'_fl_builder_draft'=>array_merge(layout(),array('h'=>nd('h','module','c',0,(object)array('type'=>'heading','heading'=>'EDITOR WORK','tag'=>'h1')))),'_fl_builder_enabled'=>1);
WPMCP_Beaver_Edit::register();
t(count(WPMCP_Registry::$t)===4 && isset(WPMCP_Registry::$g['beaver-edit']),'4 tools + group registered');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback'])&&is_callable($d['capability']),"callable: $s"); }
t(WPMCP_Beaver_Edit::is_available(),'available when Beaver Builder is active');
$l=WPMCP_Beaver_Edit::get_layout(array('id'=>5));
t($l['nodes']===4 && $l['layout'][0]['children'][0]['children'][0]['children'][0]['text']==='Old title' && !isset($l['warning']),'get-layout outline');
$hash=$l['hash'];
$n=WPMCP_Beaver_Edit::get_node(array('id'=>5,'node'=>'h'));
t($n['nodes'][0]['module']==='heading' && $n['nodes'][0]['settings']->tag==='h1','get-node');
t(WPMCP_Beaver_Edit::find(array('id'=>5,'text'=>'old title'))['count']===1,'find');
// dry run
$d=WPMCP_Beaver_Edit::edit_post(array('id'=>5,'dry_run'=>true,'operations'=>array(array('op'=>'update','node'=>'h','settings'=>array('heading'=>'X')))));
t(!is_wp_error($d)&&!$d['saved']&&get_post_meta(5,'_fl_builder_data')['h']->settings->heading==='Old title','dry run saves nothing');
// real edit: both keys, objects kept, slashes survive
$r=WPMCP_Beaver_Edit::edit_post(array('id'=>5,'expected_hash'=>$hash,'operations'=>array(array('op'=>'update','node'=>'h','settings'=>array('heading'=>"New \\ 'title'")),array('op'=>'add','parent'=>'c','module'=>'heading','settings'=>array('heading'=>'Second')))));
$pub=get_post_meta(5,'_fl_builder_data'); $dr=get_post_meta(5,'_fl_builder_draft');
t(!is_wp_error($r)&&$r['saved']&&$r['nodes']===5,'edit saved: '.(is_wp_error($r)?$r->m:''));
t($pub['h']->settings->heading==="New \\ 'title'" && is_object($pub['h']) && $pub['r']->settings->css==="a\\b'c",'objects kept, backslashes and quotes intact after WordPress unslash');
t(WPMCP_Beaver_Tree::hash($pub)===WPMCP_Beaver_Tree::hash($dr),'published and draft layouts identical');
t(FLBuilderModel::$cleared===array(5)&&$r['cache_cleared']===true,'Beaver Builder asset cache cleared');
$new=array_values(array_diff(array_keys($pub),array('r','g','c','h')))[0];
t($pub[$new]->settings->tag==='h3' && $pub[$new]->settings->type==='heading','new module got Beaver Builder defaults');
// stale hash, no-op, unpublished editor work, wrong post
$c=WPMCP_Beaver_Edit::edit_post(array('id'=>5,'expected_hash'=>$hash,'operations'=>array(array('op'=>'remove','node'=>'h'))));
t(is_wp_error($c)&&$c->c==='wpmcp_beaver_conflict','stale hash refused');
$u=WPMCP_Beaver_Edit::edit_post(array('id'=>7,'operations'=>array(array('op'=>'update','node'=>'h','settings'=>array('heading'=>'X')))));
t(is_wp_error($u)&&$u->c==='wpmcp_beaver_unpublished'&&get_post_meta(7,'_fl_builder_draft')['h']->settings->heading==='EDITOR WORK','editor draft is never overwritten');
t(isset(WPMCP_Beaver_Edit::get_layout(array('id'=>7))['warning']),'get-layout warns about the editor draft');
$bad=WPMCP_Beaver_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'update','node'=>'h','settings'=>array('heading'=>'Z')),array('op'=>'remove','node'=>'nope'))));
t(is_wp_error($bad)&&get_post_meta(5,'_fl_builder_data')['h']->settings->heading==="New \\ 'title'",'one invalid op: nothing saved');
$m=WPMCP_Beaver_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'add','parent'=>'c','module'=>'nope'))));
t(is_wp_error($m),'unknown module refused (checked against Beaver Builder modules)');
$nb=WPMCP_Beaver_Edit::get_layout(array('id'=>99)); t(is_wp_error($nb),'unknown post');
// published post without a draft key stays without one
$p6=WPMCP_Beaver_Edit::edit_post(array('id'=>6,'operations'=>array(array('op'=>'update','node'=>'h','settings'=>array('heading'=>'D')))));
t(!is_wp_error($p6)&&!metadata_exists('post',6,'_fl_builder_draft'),'no draft key created when the editor never had one');
// undo
$META[5]['_fl_builder_data']=layout(); $META[5]['_fl_builder_draft']=layout();
$snap=WPMCP_Beaver_Edit::snapshot(5);
t($snap&&$snap['ser']&&is_string($snap['old']['_fl_builder_data']['value'])&&!empty($snap['old']['_fl_builder_draft']['same']),'snapshot is serialized, draft marked identical');
WPMCP_Beaver_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'update','node'=>'h','settings'=>array('heading'=>'Changed')))));
$FL=count(FLBuilderModel::$cleared);
$ok=WPMCP_Beaver_Edit::restore($snap);
$pub=get_post_meta(5,'_fl_builder_data'); $dr=get_post_meta(5,'_fl_builder_draft');
t($ok===true&&$pub['h']->settings->heading==='Old title'&&is_object($pub['h'])&&$pub['r']->settings->css==="a\\b'c"&&WPMCP_Beaver_Tree::hash($pub)===WPMCP_Beaver_Tree::hash($dr)&&WPMCP_Beaver_Tree::hash($pub)===WPMCP_Beaver_Tree::hash(layout()),'undo restores objects, slashes and the draft');
t(count(FLBuilderModel::$cleared)===$FL+1,'undo clears the cache');
t(WPMCP_Beaver_Edit::snapshot(7)===null,'no snapshot while the editor holds a different draft');
$META[5]['_fl_builder_data']=array_fill(0,40000,nd('x','module','y',0,(object)array('type'=>'html','html'=>str_repeat('a',20)))); unset($META[5]['_fl_builder_draft']);
t(WPMCP_Beaver_Edit::snapshot(5)===null,'huge layouts are not snapshotted');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
