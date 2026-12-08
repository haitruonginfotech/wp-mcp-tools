<?php
// Smoke test of the Search Console tools with stand-ins for WordPress and Site Kit:  php tests/search-console-smoke.php
define('ABSPATH','/x/'); define('DAY_IN_SECONDS',86400); define('GOOGLESITEKIT_VERSION','1.193.0');
$R=__DIR__.'/../includes/';
class WP_Error{public $c,$m;function __construct($c='',$m='',$d=null){$this->c=$c;$this->m=$m;}function get_error_message(){return $this->m;}function get_error_code(){return $this->c;}}
function is_wp_error($x){return $x instanceof WP_Error;}
function esc_url_raw($u){return $u;} function sanitize_text_field($s){return trim(strip_tags($s));}
function get_current_user_id(){return 1;} function wp_json_encode($v){return json_encode($v);}
$T=array(); function get_transient($k){global $T;return $T[$k]??false;} function set_transient($k,$v,$t){global $T;$T[$k]=$v;}
class WP_REST_Request{public $p=array();function __construct($m,$r){}function set_query_params($p){$this->p=$p;}}
class WP_REST_Resp{function __construct(public $d,public $err=null){}function is_error(){return (bool)$this->err;}function get_data(){return $this->d;}function as_error(){return new WP_Error('x',$this->err);}}
$calls=array(); $fail=false;
function rest_do_request($r){global $calls,$fail;$calls[]=$r->p; if($fail)return new WP_REST_Resp(null,'Not signed in');
 $keys=isset($r->p['dimensions'])?explode(',',$r->p['dimensions']):array();
 $rows=array(); foreach(array(array('a',10,100,0.1,3.2),array('b',5,300,0.0166,8.0)) as $x){ $rows[]=array('keys'=>$keys?array_slice(array($x[0],'/p/'),0,count($keys)):array(),'clicks'=>$x[1],'impressions'=>$x[2],'ctr'=>$x[3],'position'=>$x[4]); }
 return new WP_REST_Resp($rows);}
class WPMCP_Helpers{static function error($c,$m,$s=400){return new WP_Error('wpmcp_'.$c,$m);}
 static function s_str($d,$e=array()){return array_merge(array('type'=>'string','description'=>$d),$e);} static function s_int($d,$e=array()){return array_merge(array('type'=>'integer','description'=>$d),$e);}}
class WPMCP_Registry{static $t=array(); static function add_group($g,$a){} static function add($g,$s,$d){self::$t[$s]=$d;}}
require $R.'abilities/class-search-console.php';
$ok=0;$bad=0; function t($n,$c){global $ok,$bad; if($c){$ok++;}else{$bad++;echo "FAIL $n\n";}}
WPMCP_Search_Console::register();
t('2 tools registered', array_keys(WPMCP_Registry::$t)===array('search-performance','compare-performance'));
t('readonly', !empty(WPMCP_Registry::$t['search-performance']['readonly']));
t('available', WPMCP_Search_Console::is_available());
$r=WPMCP_Search_Console::performance(array('start_date'=>'2026-11-01','end_date'=>'2026-11-30','dimensions'=>array('query','page'),'limit'=>5));
t('rows keyed', $r['rows'][0]['query']==='a' && $r['rows'][0]['page']==='/p/' && $r['rows'][0]['ctr']===10.0);
t('totals', $r['totals']['clicks']===15 && $r['totals']['impressions']===400 && $r['totals']['ctr']===3.75 && $r['totals']['position']===6.8);
t('params passed', $calls[0]['startDate']==='2026-11-01' && $calls[0]['dimensions']==='query,page' && $calls[0]['limit']===5);
$n=count($calls); $r2=WPMCP_Search_Console::performance(array('start_date'=>'2026-11-01','end_date'=>'2026-11-30','dimensions'=>array('query','page'),'limit'=>5));
t('cached second call', $r2['cached']===true && count($calls)===$n);
t('default dates', ($d=WPMCP_Search_Console::dates(array()))&&strtotime($d[1])<time()-2*86400&&(int)round((strtotime($d[1])-strtotime($d[0]))/86400)===27);
t('days', (int)round((strtotime(($d=WPMCP_Search_Console::dates(array("end_date"=>"2026-11-30","days"=>7)))[1])-strtotime($d[0]))/86400)===6);
t('bad date', is_wp_error(WPMCP_Search_Console::performance(array('start_date'=>'11/01/2026'))));
t('reversed dates', is_wp_error(WPMCP_Search_Console::performance(array('start_date'=>'2026-12-01','end_date'=>'2026-11-01'))));
t('bad dimension', WPMCP_Search_Console::performance(array('dimensions'=>array('city')))->c==='wpmcp_sc_bad_dimension');
$c=WPMCP_Search_Console::compare(array('reports'=>array(array('name'=>'A','end_date'=>'2026-11-30'),array('end_date'=>'bad'))));
t('compare ok+error', $c['reports'][0]['name']==='A' && isset($c['reports'][0]['rows']) && isset($c['reports'][1]['error']) && $c['reports'][1]['name']==='report 2');
t('compare too many', is_wp_error(WPMCP_Search_Console::compare(array('reports'=>array_fill(0,6,array())))));
$fail=true; $e=WPMCP_Search_Console::performance(array('end_date'=>'2026-10-01'));
t('site kit error', is_wp_error($e) && strpos($e->get_error_message(),'Not signed in')!==false);
echo $bad?"$bad FAILED, $ok passed\n":"All $ok checks passed\n"; exit($bad?1:0);
