<?php
// Smoke test of the Elementor edit tools' WordPress glue with in-memory stubs:  php tests/elementor-edit-smoke.php
define( 'ABSPATH', '/x/' ); define( 'ELEMENTOR_VERSION', '4.3.5' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; public $d; function __construct($c='',$m='',$d=null){$this->c=$c;$this->m=$m;$this->d=$d;} function get_error_message(){return $this->m;} function get_error_code(){return $this->c;} }
function is_wp_error($x){return $x instanceof WP_Error;}
$META=array(); $POSTS=array(1=>(object)array('ID'=>1,'post_status'=>'draft','post_type'=>'page')); $NEXT=10; $SAVES=0; $FLUSH=0;
function get_post($id){global $POSTS;return $POSTS[$id]??null;}
function get_post_meta($id,$k,$single=false){global $META;return $META[$id][$k]??'';}
function update_post_meta($id,$k,$v){global $META;$META[$id][$k]=$v;return true;}
function metadata_exists($t,$id,$k){global $META;return isset($META[$id][$k]);}
function wp_slash($v){return $v;} function absint($v){return abs((int)$v);} function sanitize_key($k){return strtolower(preg_replace('/[^a-z0-9_-]/i','',$k));}
function sanitize_text_field($s){return trim(strip_tags($s));} function wp_json_encode($v){return json_encode($v);}
function current_user_can($c,$id=null){return true;} function clean_post_cache($id){global $FLUSH;$FLUSH++;}
function get_the_title($id){return 'T';} function get_permalink($id){return "http://x/?p=$id";} function admin_url($p){return "http://x/wp-admin/$p";}
function get_post_type_object($t){return (object)array('cap'=>(object)array('create_posts'=>'edit_pages','publish_posts'=>'publish_pages'));}
function wp_insert_post($a,$e=false){global $POSTS,$NEXT;$id=$NEXT++;$POSTS[$id]=(object)array('ID'=>$id,'post_status'=>$a['post_status'],'post_type'=>$a['post_type']);return $id;}
function wp_delete_post($id,$f=false){global $POSTS;unset($POSTS[$id]);}
function get_post_status($id){return 'draft';} function get_post_type($id){global $POSTS;return isset($POSTS[$id])?$POSTS[$id]->post_type:false;}
require $R.'class-helpers.php'; require $R.'class-elementor-tree.php';
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=$d;} }
require $R.'abilities/class-elementor-edit.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}
WPMCP_Elementor_Edit::register();
t(count(WPMCP_Registry::$t)===13,'13 tools registered: '.count(WPMCP_Registry::$t));
t(WPMCP_Registry::$g['elementor-edit']['label']!=='' ,'group declared');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback']) && is_callable($d['capability'] ?? array('WPMCP_Elementor_Edit','can_edit')) ,"callable: $s"); }
// build a new page
$r=WPMCP_Elementor_Edit::build_page(array('title'=>'Home','elements'=>array(array('type'=>'container','children'=>array(array('widget'=>'heading','settings'=>array('title'=>'Hi')),array('widget'=>'button','settings'=>array('text'=>'Go')))))));
t(!is_wp_error($r)&&$r['created']&&$r['saved']&&$r['id']===10,'build-page creates and saves');
t(json_decode($META[10]['_elementor_data'],true)[0]['elements'][0]['settings']['title']==='Hi','meta holds the tree (no Elementor class = meta fallback)');
t($META[10]['_elementor_edit_mode']==='builder','edit mode set');
$tree=WPMCP_Elementor_Edit::get_tree(array('id'=>10));
t($tree['elements']===3 && $tree['tree'][0]['children'][0]['text']==='Hi','get-tree outline');
$hash=$tree['hash']; $hid=$tree['tree'][0]['children'][0]['id'];
// batch with refs + conflict guard
$b=WPMCP_Elementor_Edit::batch(array('id'=>10,'expected_hash'=>$hash,'operations'=>array(
 array('op'=>'update','element_id'=>$hid,'settings'=>array('title'=>'Hello')),
 array('op'=>'add','ref'=>'b','element'=>array('type'=>'e-flexbox')),
 array('op'=>'add','parent_id'=>'@b','element'=>array('widget'=>'e-heading','settings'=>array('title'=>'Atomic'))),
)));
t(!is_wp_error($b)&&$b['saved']&&$b['elements']===5,'batch saved: '.(is_wp_error($b)?$b->m:''));
$c=WPMCP_Elementor_Edit::update_element(array('id'=>10,'expected_hash'=>$hash,'element_id'=>$hid,'settings'=>array('title'=>'X')));
t(is_wp_error($c)&&$c->c==='wpmcp_elementor_conflict','stale hash refused');
$d=WPMCP_Elementor_Edit::remove_element(array('id'=>10,'element_id'=>$hid,'dry_run'=>true));
t(!is_wp_error($d)&&!$d['saved']&&$d['dry_run'],'dry run does not save');
$e=WPMCP_Elementor_Edit::add_element(array('id'=>10,'element'=>array('widget'=>'heading')));
t(is_wp_error($e)&&strpos($e->m,'root')!==false,'widget at root refused with hint');
$g=WPMCP_Elementor_Edit::find(array('id'=>10,'widget_type'=>'e-heading'));
t($g['count']===1,'find');
$h=WPMCP_Elementor_Edit::replace_text(array('id'=>10,'search'=>'Hello','replace'=>'Bye'));
t(!is_wp_error($h)&&$h['results'][0]['replacements']===1&&$h['saved'],'replace-text');
$el=WPMCP_Elementor_Edit::get_element(array('id'=>10,'element_id'=>$hid));
t($el['element']['settings']['title']==='Bye','get-element');
$bad=WPMCP_Elementor_Edit::get_tree(array('id'=>999)); t(is_wp_error($bad),'unknown post');
$META[1]['_elementor_data']='{broken'; $cor=WPMCP_Elementor_Edit::add_element(array('id'=>1,'element'=>array('type'=>'container')));
t(is_wp_error($cor)&&$cor->c==='wpmcp_elementor_corrupt','corrupt data never overwritten');

/* ---- combined tools: get-context / edit-post ---- */
class WPMCP_Fields { static $vals=array('external_link'=>'old'); static $writes=0; static $deny=false;
 static function can_write_target($i){return !self::$deny;}
 static function get_fields($i){return array('target'=>$i['target'],'types'=>array('external_link'=>'url'),'values'=>self::$vals);}
 static function update_fields($i){self::$writes++; foreach($i['fields'] as $k=>$v){self::$vals[$k]=$v;} return array('target'=>$i['target'],'result'=>array(),'values'=>self::$vals);} }
function acf_get_fields($g=null){return array();}
$POSTS[20]=(object)array('ID'=>20,'post_status'=>'draft','post_type'=>'post','post_title'=>'Job','post_content'=>'');
$POSTS[21]=(object)array('ID'=>21,'post_status'=>'publish','post_type'=>'elementor_library','post_title'=>'Loop','post_content'=>'');
$mk=WPMCP_Elementor_Edit::batch(array('id'=>20,'operations'=>array(array('op'=>'add','ref'=>'c','element'=>array('type'=>'container')),array('op'=>'add','parent_id'=>'@c','element'=>array('widget'=>'heading','settings'=>array('title'=>'Card'))))));
$mk2=WPMCP_Elementor_Edit::batch(array('id'=>21,'operations'=>array(array('op'=>'add','element'=>array('type'=>'container')))));
$cx=WPMCP_Elementor_Edit::get_context(array('id'=>20,'extra_ids'=>array(21,21,0)));
t(!is_wp_error($cx)&&$cx['post']['title']==='Job'&&$cx['elementor']['elements']===2&&$cx['fields']['values']['external_link']==='old'&&count($cx['extra'])===1&&$cx['extra'][0]['id']===21,'get-context returns post + fields + tree + extra (deduped)');
$cx2=WPMCP_Elementor_Edit::get_context(array('id'=>20,'fields'=>false)); t(!isset($cx2['fields']),'get-context fields:false skips ACF');
t(is_wp_error(WPMCP_Elementor_Edit::get_context(array('id'=>999))),'get-context unknown post');
$cid=$cx['elementor']['tree'][0]['id']; $lid=$cx['extra'][0]['tree'][0]['id']; $h20=$cx['elementor']['hash'];
$btn=array('widget'=>'button','settings'=>array('text'=>'More details','link'=>array('url'=>'https://x.test','is_external'=>'on')));
// invalid op in extra: nothing saved anywhere, fields untouched
$w0=WPMCP_Fields::$writes;
$bad=WPMCP_Elementor_Edit::edit_post(array('id'=>20,'fields'=>array('external_link'=>'new'),'operations'=>array(array('op'=>'add','parent_id'=>$cid,'element'=>$btn)),'extra'=>array(array('id'=>21,'operations'=>array(array('op'=>'remove','element_id'=>'nope123'))))));
t(is_wp_error($bad)&&strpos($bad->m,'Nothing was changed')!==false,'invalid extra op refuses the whole call');
t(WPMCP_Fields::$writes===$w0&&WPMCP_Elementor_Edit::get_context(array('id'=>20,'fields'=>false))['elementor']['hash']===$h20,'...and saved nothing (trees and fields)');
$dry=WPMCP_Elementor_Edit::edit_post(array('id'=>20,'dry_run'=>true,'fields'=>array('external_link'=>'new'),'operations'=>array(array('op'=>'add','parent_id'=>$cid,'element'=>$btn))));
t(!is_wp_error($dry)&&!$dry['saved']&&WPMCP_Fields::$writes===$w0,'dry run saves nothing');
$ok=WPMCP_Elementor_Edit::edit_post(array('id'=>20,'expected_hash'=>$h20,'fields'=>array('external_link'=>'https://new.test'),'operations'=>array(array('op'=>'add','parent_id'=>$cid,'element'=>$btn)),'extra'=>array(array('id'=>21,'operations'=>array(array('op'=>'add','parent_id'=>$lid,'element'=>$btn))))));
t(!is_wp_error($ok)&&$ok['saved']&&count($ok['elementor'])===2&&$ok['elementor'][0]['saved']&&$ok['elementor'][1]['saved']&&$ok['fields']['values']['external_link']==='https://new.test','one call changed main tree + listing template + field');
t(WPMCP_Elementor_Edit::get_context(array('id'=>20,'fields'=>false))['elementor']['elements']===3,'main tree has the new button');
$st=WPMCP_Elementor_Edit::edit_post(array('id'=>20,'expected_hash'=>$h20,'operations'=>array(array('op'=>'add','parent_id'=>$cid,'element'=>$btn))));
t(is_wp_error($st)&&$st->c==='wpmcp_elementor_conflict','stale hash refused in edit-post');
$dup=WPMCP_Elementor_Edit::edit_post(array('id'=>20,'operations'=>array(array('op'=>'add','element'=>array('type'=>'container'))),'extra'=>array(array('id'=>20,'operations'=>array(array('op'=>'add','element'=>array('type'=>'container')))))));
t(is_wp_error($dup),'same post twice refused');
WPMCP_Fields::$deny=true; $dn=WPMCP_Elementor_Edit::edit_post(array('id'=>20,'fields'=>array('a'=>1))); t(is_wp_error($dn)&&$dn->c==='wpmcp_elementor_forbidden','no field permission -> refused'); WPMCP_Fields::$deny=false;
t(is_wp_error(WPMCP_Elementor_Edit::edit_post(array('id'=>20))),'nothing to do -> error');
t(in_array('elementor-edit-post',WPMCP_Elementor_Edit::WRITE_TOOLS,true),'edit-post counted as a write tool (access + undo)');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
