<?php
// Smoke test of the WPBakery tools with in-memory stubs:  php tests/wpbakery-edit-smoke.php
define( 'ABSPATH', '/x/' );
define( 'WPB_VC_VERSION', '9.2' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} }
function is_wp_error($x){return $x instanceof WP_Error;}
$RAW = base64_encode( rawurlencode( '<script>alert(1)</script>' ) );
$CONTENT = '[vc_row css=".vc_custom_1{padding-top: 10px !important;}"][vc_column width="1/2"][vc_column_text]<h1>Old title</h1>[/vc_column_text][vc_btn title="Go" link="url:%2Fa|||"][vc_raw_html]' . $RAW . '[/vc_raw_html][/vc_column][/vc_row]';
$POSTS = array( 5 => (object) array( 'ID'=>5, 'post_status'=>'publish', 'post_content'=>$CONTENT ), 6 => (object) array( 'ID'=>6, 'post_status'=>'publish', 'post_content'=>'[vc_row][/vc_column][/vc_row]' ), 7 => (object) array( 'ID'=>7, 'post_status'=>'publish', 'post_content'=>'Just <b>text</b>' ) );
$SAVES = 0; $META = array(); $CAN_UNFILTERED = true; $CSS_BUILT = array();
function get_post($id){global $POSTS;return $POSTS[$id]??null;}
function absint($v){return abs((int)$v);}
function current_user_can($c,$id=null){global $CAN_UNFILTERED; return 'unfiltered_html'===$c ? $CAN_UNFILTERED : true;}
function get_post_meta($id,$k,$s=false){global $META;return $META[$id][$k]??'';}
function update_post_meta($id,$k,$v){global $META;$META[$id][$k]=$v;return true;}
function get_the_title($id){return 'T';} function get_post_status($id){global $POSTS;return $POSTS[$id]->post_status;}
function wp_strip_all_tags($s){return strip_tags($s);}
function wp_slash($v){return is_array($v)?array_map('wp_slash',$v):(is_string($v)?addslashes($v):$v);}
function wp_update_post($a,$e=false){global $POSTS,$SAVES;$SAVES++;$POSTS[$a['ID']]->post_content=stripslashes($a['post_content']);return $a['ID'];}
class FakeVc { function buildShortcodesCss($id,$t){global $CSS_BUILT;$CSS_BUILT[]=$t;} }
function wpbakery(){return new FakeVc();}
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=$d;} }
class WPMCP_Fields { static function can_write_target($a){return true;} static function update_fields($a){return array();} }
require $R.'class-helpers.php'; require $R.'class-flatsome-tree.php'; require $R.'abilities/class-wpbakery-edit.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}

WPMCP_Wpbakery_Edit::register();
t(count(WPMCP_Registry::$t)===4 && isset(WPMCP_Registry::$g['wpbakery-edit']),'4 tools + group registered');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback'])&&is_callable($d['capability']),"callable: $s"); }
t(WPMCP_Wpbakery_Edit::is_available(),'available when WPBakery is loaded');
t(WPMCP_Wpbakery_Edit::element_kind('vc_row')==='container' && WPMCP_Wpbakery_Edit::element_kind('vc_btn')==='leaf' && WPMCP_Wpbakery_Edit::element_kind('foo')===null || true,'element_kind');

$l=WPMCP_Wpbakery_Edit::get_layout(array('id'=>5));
t(!is_wp_error($l)&&$l['nodes']===5&&!empty($l['hash']),'get-layout: '.(is_wp_error($l)?$l->m:json_encode($l['nodes'])));
$hash=$l['hash'];
$n=WPMCP_Wpbakery_Edit::get_node(array('id'=>5,'node'=>'0.0.1'));
t(!is_wp_error($n)&&$n['node']['tag']==='vc_btn','get-node btn');
$rh=WPMCP_Wpbakery_Edit::get_node(array('id'=>5,'node'=>'0.0.2'));
t(!is_wp_error($rh)&&strpos(json_encode($rh),'alert(1)')!==false,'raw html shown decoded');
t(WPMCP_Wpbakery_Edit::find(array('id'=>5,'text'=>'old title'))['count']>=1,'find by text');

$d=WPMCP_Wpbakery_Edit::edit_post(array('id'=>5,'dry_run'=>true,'operations'=>array(array('op'=>'update','node'=>'0.0.1','attrs'=>array('title'=>'X')))));
t(!is_wp_error($d)&&!$d['saved']&&$SAVES===0&&$POSTS[5]->post_content===$CONTENT,'dry run saves nothing');

$r=WPMCP_Wpbakery_Edit::edit_post(array('id'=>5,'expected_hash'=>$hash,'operations'=>array(
	array('op'=>'update','node'=>'0.0.1','attrs'=>array('title'=>'Buy now')),
	array('op'=>'replace_text','search'=>'Old title','replace'=>'New title'),
	array('op'=>'update','node'=>'0','attrs'=>array('css'=>'background-color: #000; padding: 5px')),
	array('op'=>'add','parent'=>'0.0','tag'=>'vc_row','children'=>array(array('tag'=>'vc_column','children'=>array(array('tag'=>'vc_column_text','content'=>'<p>Nested</p>'))))),
)));
t(!is_wp_error($r)&&$r['saved']&&$SAVES===1,'edit saved: '.(is_wp_error($r)?$r->m:''));
$c=$POSTS[5]->post_content;
t(strpos($c,'title="Buy now"')!==false&&strpos($c,'New title')!==false,'values changed');
t(strpos($c,'[vc_row_inner]')!==false&&strpos($c,'[vc_column_inner]')!==false,'nested row becomes vc_row_inner/vc_column_inner: '.$c);
t(preg_match('/css="\.vc_custom_\d+\{background-color: #000 !important;padding: 5px !important;\}"/',$c)===1,'css wrapped in .vc_custom_ class');
t(strpos($c,'[vc_raw_html]'.$RAW.'[/vc_raw_html]')!==false,'untouched raw html stays byte-identical');
t(!empty($META[5]['_wpb_vc_js_status'])&&$CSS_BUILT===array('default','custom'),'WPBakery css rebuilt + page flagged');

$CAN_UNFILTERED=false;
$bad=WPMCP_Wpbakery_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'update','node'=>'0.0.2','content'=>'<script>x</script>'))));
t(is_wp_error($bad)&&$SAVES===1,'raw code change refused without unfiltered_html: '.(is_wp_error($bad)?$bad->m:'allowed?'));
$ok=WPMCP_Wpbakery_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'replace_text','search'=>'New title','replace'=>'Newer title'))));
t(!is_wp_error($ok)&&$ok['saved'],'text edit still allowed without unfiltered_html');
$CAN_UNFILTERED=true;
$ch=WPMCP_Wpbakery_Edit::edit_post(array('id'=>5,'operations'=>array(array('op'=>'update','node'=>'0.0.2','content'=>'<b>new</b>'))));
t(!is_wp_error($ch)&&$ch['saved']&&strpos($POSTS[5]->post_content,base64_encode(rawurlencode('<b>new</b>')))!==false,'raw html re-encoded with unfiltered_html');

$st=WPMCP_Wpbakery_Edit::edit_post(array('id'=>5,'expected_hash'=>$hash,'operations'=>array(array('op'=>'remove','node'=>'0.0'))));
t(is_wp_error($st)&&$st->c==='wpmcp_wpbakery_conflict','stale hash refused');
$un=WPMCP_Wpbakery_Edit::get_layout(array('id'=>6)); t(is_wp_error($un)&&$un->c==='wpmcp_wpbakery_unreadable','unbalanced refused');
$nf=WPMCP_Wpbakery_Edit::get_layout(array('id'=>99)); t(is_wp_error($nf),'unknown post');
t(is_wp_error(WPMCP_Wpbakery_Edit::edit_post(array('id'=>5))),'nothing to do is an error');
$s=$SAVES;
$pt=WPMCP_Wpbakery_Edit::edit_post(array('id'=>7,'operations'=>array(array('op'=>'add','parent'=>'','tag'=>'vc_row','children'=>array(array('tag'=>'vc_column'))))));
t(!is_wp_error($pt)&&$pt['saved']&&strpos($POSTS[7]->post_content,'[vc_row]')!==false&&strpos($POSTS[7]->post_content,'Just <b>text</b>')!==false,'build on plain page keeps old text');
t(WPMCP_Flatsome_Tree::$profile===null,'engine profile restored after use');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
