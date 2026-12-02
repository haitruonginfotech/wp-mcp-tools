<?php
// Smoke test of the Flatsome / UX Builder tools' WordPress glue with in-memory stubs:  php tests/flatsome-edit-smoke.php
define( 'ABSPATH', '/x/' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} }
function is_wp_error($x){return $x instanceof WP_Error;}
function get_template(){return 'flatsome';}
function add_ux_builder_shortcode(){}
$CONTENT = "[section bg_color=\"rgb(0,0,0)\"]\n\n[row]\n\n[col span=\"6\"]\n\n[ux_text]\n\n<h1>Old title</h1>\n\n[/ux_text]\n[button text=\"Go\" link=\"/a\"]\n\n[/col]\n\n[/row]\n\n[/section]";
$POSTS = array( 5 => (object) array( 'ID'=>5, 'post_status'=>'publish', 'post_content'=>$CONTENT ), 6 => (object) array( 'ID'=>6, 'post_status'=>'publish', 'post_content'=>'[row][/col][/row]' ), 7 => (object) array( 'ID'=>7, 'post_status'=>'publish', 'post_content'=>'Just <b>text</b>' ) );
$SAVES = 0;
function get_post($id){global $POSTS;return $POSTS[$id]??null;}
function absint($v){return abs((int)$v);} function current_user_can($c,$id=null){return true;}
function get_the_title($id){return 'T';} function get_post_status($id){global $POSTS;return $POSTS[$id]->post_status;}
function wp_slash($v){return is_array($v)?array_map('wp_slash',$v):(is_string($v)?addslashes($v):$v);}
function wp_update_post($a,$e=false){global $POSTS,$SAVES;$SAVES++;$POSTS[$a['ID']]->post_content=stripslashes($a['post_content']);return $a['ID'];}
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=$d;} }
class WPMCP_Fields { static $got; static function can_write_target($a){return true;} static function update_fields($a){self::$got=$a;return array('updated'=>array_keys($a['fields']));} }
if ( ! function_exists( 'acf_get_fields' ) ) { function acf_get_fields(){return array();} }
require $R.'class-helpers.php'; require $R.'class-flatsome-tree.php'; require $R.'abilities/class-flatsome-edit.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}

WPMCP_Flatsome_Edit::register();
t(count(WPMCP_Registry::$t)===4 && isset(WPMCP_Registry::$g['flatsome-edit']),'4 tools + group registered');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback'])&&is_callable($d['capability']),"callable: $s"); }
t(WPMCP_Flatsome_Edit::is_available(),'available with the Flatsome theme');
t(WPMCP_Flatsome_Edit::element_kind('row')==='container' && WPMCP_Flatsome_Edit::element_kind('button')==='leaf','element_kind fallback list');

$l=WPMCP_Flatsome_Edit::get_layout(array('id'=>5));
t(!is_wp_error($l) && $l['nodes']===5 && !empty($l['hash']),'get-layout');
$hash=$l['hash'];
$n=WPMCP_Flatsome_Edit::get_node(array('id'=>5,'node'=>'0.0.0.1'));
t(!is_wp_error($n) && $n['node']['tag']==='button','get-node: '.json_encode($n));
t(WPMCP_Flatsome_Edit::find(array('id'=>5,'text'=>'old title'))['count']>=1,'find by text');
t(WPMCP_Flatsome_Edit::find(array('id'=>5,'tag'=>'button'))['count']===1,'find by tag');

$d=WPMCP_Flatsome_Edit::edit_post(array('id'=>5,'dry_run'=>true,'operations'=>array(array('op'=>'update','node'=>'0.0.0.1','attrs'=>array('text'=>'X')))));
t(!is_wp_error($d)&&!$d['saved']&&$SAVES===0&&$POSTS[5]->post_content===$CONTENT,'dry run saves nothing');

$r=WPMCP_Flatsome_Edit::edit_post(array('id'=>5,'expected_hash'=>$hash,'operations'=>array(
	array('op'=>'update','node'=>'0.0.0.1','attrs'=>array('text'=>"It's \"new\"",'link'=>'/b')),
	array('op'=>'replace_text','search'=>'Old title','replace'=>'New title'),
	array('op'=>'add','parent'=>'0.0','tag'=>'col','attrs'=>array('span'=>'6'),'children'=>array(array('tag'=>'ux_text','content'=>'<p>Second</p>'))),
)));
t(!is_wp_error($r)&&$r['saved']&&$SAVES===1,'edit saved: '.(is_wp_error($r)?$r->m:''));
$c=$POSTS[5]->post_content;
t(strpos($c,'New title')!==false && strpos($c,'<p>Second</p>')!==false && strpos($c,'bg_color="rgb(0,0,0)"')!==false,'content changed, untouched attrs kept');
t(WPMCP_Flatsome_Tree::signature(WPMCP_Flatsome_Tree::parse($c))!=='','result parses');

$st=WPMCP_Flatsome_Edit::edit_post(array('id'=>5,'expected_hash'=>$hash,'operations'=>array(array('op'=>'remove','node'=>'0.0'))));
t(is_wp_error($st)&&$st->c==='wpmcp_flatsome_conflict'&&$SAVES===1,'stale hash refused');
$bad=WPMCP_Flatsome_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'update','node'=>'0','attrs'=>array('a'=>'1')),array('op'=>'remove','node'=>'nope'))));
t(is_wp_error($bad)&&$SAVES===1,'one invalid op: nothing saved');
$nb=WPMCP_Flatsome_Edit::get_layout(array('id'=>99)); t(is_wp_error($nb),'unknown post');
$un=WPMCP_Flatsome_Edit::get_layout(array('id'=>6)); t(is_wp_error($un)&&$un->c==='wpmcp_flatsome_unreadable','unbalanced shortcodes refused, not guessed');
$un2=WPMCP_Flatsome_Edit::edit_post(array('id'=>6,'operations'=>array(array('op'=>'remove','node'=>'0'))));
t(is_wp_error($un2)&&$SAVES===1,'no write on unreadable page');
$pt=WPMCP_Flatsome_Edit::edit_post(array('id'=>7,'operations'=>array(array('op'=>'add','parent'=>'','tag'=>'section','children'=>array(array('tag'=>'row'))))));
t(!is_wp_error($pt)&&$pt['saved']&&strpos($POSTS[7]->post_content,'[section]')!==false&&strpos($POSTS[7]->post_content,'Just <b>text</b>')!==false,'build on a page without shortcodes keeps the old text');
$nop=WPMCP_Flatsome_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'update','node'=>'0.0.0.1','attrs'=>array('link'=>'/b')))));
t(!is_wp_error($nop)&&empty($nop["saved"]),"same value again saves nothing: ".json_encode($nop));
$fl=WPMCP_Flatsome_Edit::edit_post(array('id'=>5,'fields'=>array('subtitle'=>'Hi')));
t(!is_wp_error($fl)&&$fl['saved']&&WPMCP_Fields::$got['target']===5,'fields only');
t(is_wp_error(WPMCP_Flatsome_Edit::edit_post(array('id'=>5))),'nothing to do is an error');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
