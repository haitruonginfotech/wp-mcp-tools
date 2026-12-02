<?php
// Smoke test of the LiteSpeed Cache tools with an in-memory stand-in for the plugin:  php tests/litespeed-smoke.php
namespace LiteSpeed {
	class Base { protected static $_default_options = array( '_version'=>'', 'hash'=>'', 'api_key'=>'', 'server_ip'=>'', 'cache'=>false, 'cache-ttl_pub'=>0, 'cache-exc_cookies'=>array(), 'optm-css_min'=>false, 'object-pswd'=>'', 'cdn-cloudflare_key'=>'' ); }
	class Conf extends Base {
		static $i; static $db = array(); static $saves = 0;
		static function cls(){ return self::$i ?: self::$i = new self; }
		function load_options( $b = null, $dry = false ) { return array_merge( self::$_default_options, self::$db ); }
		protected function type_casting( $val, $id ) {
			$d = self::$_default_options[ $id ];
			if ( is_bool( $d ) ) { return 'false' === $val ? false : (bool) $val; }
			if ( is_array( $d ) ) { return is_array( $val ) ? $val : array_values( array_filter( array_map( 'trim', explode( "\n", (string) $val ) ) ) ); }
			if ( is_string( $d ) ) { return (string) $val; }
			return (int) $val;
		}
		function update_confs( $m = array() ) { self::$saves++; foreach ( $m as $k => $v ) { self::$db[ $k ] = $this->type_casting( $v, $k ); } }
	}
}
namespace {
define( 'ABSPATH', '/x/' ); define( 'LSCWP_V', '7.9.4' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} }
function is_wp_error($x){return $x instanceof WP_Error;}
function absint($v){return abs((int)$v);} function get_post($id){return $id==5?(object)array('ID'=>5):null;}
function home_url(){return 'https://example.com';} function wp_parse_url($u,$c=-1){return parse_url($u,$c);}
$ACT=array(); function do_action($a,...$x){global $ACT;$ACT[]=array($a,$x);}
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=$d;} }
require $R.'class-helpers.php'; require $R.'abilities/class-litespeed.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}
WPMCP_Litespeed::register();
t(count(WPMCP_Registry::$t)===3&&isset(WPMCP_Registry::$g['litespeed']),'3 tools + group');
foreach(WPMCP_Registry::$t as $s=>$d){t(is_callable($d['callback']),"callable $s");}
t(WPMCP_Litespeed::is_available(),'available');
$g=WPMCP_Litespeed::get_settings(array());
t($g['count']===0&&$g['sections']['cache']===2,'default: only non-default shown ('.json_encode($g).')');
\LiteSpeed\Conf::$db=array('cache'=>true,'api_key'=>'SECRET','object-pswd'=>'');
$g=WPMCP_Litespeed::get_settings(array());
t($g['settings']==array('cache'=>true,'api_key'=>'***'),'secret hidden: '.json_encode($g['settings']));
t(WPMCP_Litespeed::get_settings(array('all'=>true))['settings']['object-pswd']==='','empty secret shown empty');
t(count(WPMCP_Litespeed::get_settings(array('section'=>'optm','all'=>true))['settings'])===1,'section filter');
t(is_wp_error(WPMCP_Litespeed::get_settings(array('keys'=>array('nope')))),'unknown key');
$snap=WPMCP_Litespeed::snapshot(array('settings'=>array('cache-ttl_pub'=>1,'cache-exc_cookies'=>'a')));
$d=WPMCP_Litespeed::update_settings(array('dry_run'=>true,'settings'=>array('cache-ttl_pub'=>'604800','optm-css_min'=>'true')));
t(!is_wp_error($d)&&count($d['changes'])===2&&$d['changes']['cache-ttl_pub']['to']===604800&&\LiteSpeed\Conf::$saves===0,'dry run, values cast like the plugin');
$r=WPMCP_Litespeed::update_settings(array('settings'=>array('cache-ttl_pub'=>'604800','cache-exc_cookies'=>"a\nb",'cache'=>true)));
t($r['saved']&&$r['ids']==array('cache-ttl_pub','cache-exc_cookies')&&\LiteSpeed\Conf::$db['cache-exc_cookies']==array('a','b'),'saved through update_confs, unchanged value skipped');
foreach(array('api_key','cdn-cloudflare_key','server_ip','hash','nope') as $k){ $e=WPMCP_Litespeed::update_settings(array('settings'=>array('cache-ttl_pub'=>5,$k=>'x'))); t(is_wp_error($e)&&\LiteSpeed\Conf::$db['cache-ttl_pub']===604800,"refused all-or-nothing: $k"); }
t(!empty(WPMCP_Litespeed::update_settings(array('settings'=>array('cache-ttl_pub'=>604800)))['note']),'same value: nothing to change');
$fin=WPMCP_Litespeed::finish($snap,$r);
t($fin&&$fin['old']==array('cache-ttl_pub'=>0,'cache-exc_cookies'=>array())&&$fin['after']['cache-ttl_pub']===604800,'undo snapshot keeps old values');
$res=WPMCP_Litespeed::restore($fin,new WP_Error('chg'));
t($res===true&&\LiteSpeed\Conf::$db['cache-ttl_pub']===0&&\LiteSpeed\Conf::$db['cache-exc_cookies']==array(),'undo restores');
\LiteSpeed\Conf::$db['cache-ttl_pub']=9;
t(is_wp_error(WPMCP_Litespeed::restore($fin,new WP_Error('chg'))),'undo refused when changed again');
t(WPMCP_Litespeed::finish($snap,array('dry_run'=>true,'ids'=>array()))===null,'dry run: no undo entry');
WPMCP_Litespeed::purge(array('scope'=>'all')); WPMCP_Litespeed::purge(array('scope'=>'post','post_id'=>5)); WPMCP_Litespeed::purge(array('scope'=>'url','url'=>'https://example.com/a/'));
t(array_column($ACT,0)==array('litespeed_purge_all','litespeed_purge_post','litespeed_purge_url'),'purge actions');
t(is_wp_error(WPMCP_Litespeed::purge(array('scope'=>'url','url'=>'https://evil.com/'))),'other host refused');
t(is_wp_error(WPMCP_Litespeed::purge(array('scope'=>'post','post_id'=>99))),'unknown post');
t(is_wp_error(WPMCP_Litespeed::purge(array('scope'=>'x'))),'bad scope');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
}
