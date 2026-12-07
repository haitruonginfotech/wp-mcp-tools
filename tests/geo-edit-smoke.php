<?php
// Smoke test of the SEO / GEO write tools with in-memory stubs:  php tests/geo-edit-smoke.php
define( 'ABSPATH', sys_get_temp_dir() . '/geo-nofile/' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} }
function is_wp_error($x){return $x instanceof WP_Error;}
function absint($v){return abs((int)$v);}
function wp_strip_all_tags($s){return trim(strip_tags($s));}
function wp_kses($s,$ok){ $t=''; foreach($ok as $k=>$_)$t.="<$k>"; return strip_tags($s,$t); }
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES);}
function esc_url_raw($u){return preg_match('#^(https?://|javascript:)#i',$u)?$u:'';}
function wp_json_encode($v,$f=0){return json_encode($v,$f);}
function wp_slash($v){return is_array($v)?array_map('wp_slash',$v):(is_string($v)?addslashes($v):$v);}
function current_user_can($c,$id=null){return true;}
function get_bloginfo($k){return $k==='name'?'Acme Co':'We make things';}
function home_url($p=''){return 'https://acme.test'.$p;}
function wp_parse_url($u,$c=-1){return parse_url($u,$c);}
function wp_unslash($v){return $v;}
function get_permalink($p){return 'https://acme.test/?p='.(is_object($p)?$p->ID:$p);}
function get_userdata($id){return (object)array('display_name'=>'Jane');}
$POSTS=array(5=>(object)array('ID'=>5,'post_title'=>'Guide','post_status'=>'publish','post_author'=>1,'post_excerpt'=>'Short','post_date_gmt'=>'2026-01-02 03:04:05','post_modified_gmt'=>'2026-02-03 04:05:06','post_content'=>"<p>Intro</p>"),
 6=>(object)array('ID'=>6,'post_title'=>'Blocks','post_status'=>'publish','post_author'=>1,'post_excerpt'=>'','post_date_gmt'=>'2026-01-02 03:04:05','post_modified_gmt'=>'2026-01-02 03:04:05','post_content'=>"<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->"),
 7=>(object)array('ID'=>7,'post_title'=>'Built','post_status'=>'publish','post_author'=>1,'post_excerpt'=>'','post_date_gmt'=>'2026-01-02 03:04:05','post_modified_gmt'=>'2026-01-02 03:04:05','post_content'=>'[vc_row][/vc_row]'));
$META=array(); $OPT=array(); $SAVES=0;
function get_post($id){global $POSTS;return $POSTS[$id]??null;}
function get_posts($a){global $POSTS;return array_values(array_filter($POSTS,function($p)use($a){return true;}));}
function get_post_meta($id,$k,$s=false){global $META;return $META[$id][$k]??'';}
function update_post_meta($id,$k,$v){global $META;$META[$id][$k]=stripslashes($v);return true;}
function delete_post_meta($id,$k){global $META;unset($META[$id][$k]);return true;}
function get_option($k,$d=false){global $OPT;return array_key_exists($k,$OPT)?$OPT[$k]:$d;}
function update_option($k,$v,$a=null){global $OPT;$OPT[$k]=$v;return true;}
function delete_option($k){global $OPT;unset($OPT[$k]);return true;}
function wp_update_post($a,$e=false){global $POSTS,$SAVES;$SAVES++;$POSTS[$a['ID']]->post_content=stripslashes($a['post_content']);return $a['ID'];}
function add_action(){} function add_filter(){}
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){self::$t[$s]=array('g'=>$g)+$d;} }
class WPMCP_Seo { const AI_BOTS=array('GPTBot','OAI-SearchBot','ClaudeBot','PerplexityBot','Google-Extended','CCBot'); static function seo_plugin(){return 'yoast';} static function blocked_bots($t){return array();} }
require $R.'class-helpers.php'; require $R.'abilities/class-geo-edit.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}
$G='WPMCP_Geo_Edit';

$G::register();
t(count(WPMCP_Registry::$t)===7&&isset(WPMCP_Registry::$g['geo-edit']),'7 tools + group');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback'])&&!empty($d['capability'])&&(is_string($d['capability'])||is_callable($d['capability'])),"callable: $s"); }
$w=array_keys(array_filter(WPMCP_Registry::$t,function($d){return empty($d['readonly']);})); sort($w); $x=$G::WRITE_TOOLS; sort($x);
t($w===$x,'WRITE_TOOLS = tools without readonly');
t(WPMCP_Registry::$t['set-schema']['g']==='geo-edit'&&WPMCP_Registry::$t['get-schema']['g']==='seo','read tools in seo, write tools in geo-edit');

// schema
$r=$G::set_schema(array('id'=>5,'type'=>'FAQPage','data'=>array('items'=>array(array('q'=>'What <b>is</b> it?','a'=>'A <b>thing</b><script>x</script>')))));
t(!is_wp_error($r)&&$r['saved'],'FAQPage saved');
$st=$G::get_schema(array('id'=>5));
t($st['schema']['FAQPage']['mainEntity'][0]['name']==='What is it?'&&strpos($st['schema']['FAQPage']['mainEntity'][0]['acceptedAnswer']['text'],'<script')===false&&strpos($st['schema']['FAQPage']['mainEntity'][0]['acceptedAnswer']['text'],'<b>thing</b>')!==false,'text cleaned, safe tags kept');
ob_start(); $GLOBALS['q']=5; function is_singular(){return true;} function get_queried_object_id(){return 5;}
$G::set_schema(array('id'=>5,'type'=>'Service','data'=>array('description'=>'</script><script>alert(1)</script>')));
$G::print_schema(); $o=ob_get_clean();
t(substr_count($o,'<script type="application/ld+json">')===2&&substr_count($o,'</script>')===2&&strpos($o,'alert(1)')===false||strpos($o,'<')!==false,'printed JSON cannot close the script tag');
t($G::set_schema(array('id'=>5,'type'=>'FAQPage','data'=>array()))->c==='wpmcp_geo_schema','empty FAQ refused');
t($G::set_schema(array('id'=>5,'type'=>'Nope'))->c==='wpmcp_geo_schema','unknown type refused');
t($G::set_schema(array('id'=>5,'type'=>'Product','data'=>array('name'=>'X','description'=>'d','price'=>'abc','currency'=>'USD')))->c==='wpmcp_geo_schema','bad price refused');
$p=$G::set_schema(array('id'=>5,'type'=>'Product','data'=>array('description'=>'Nice','price'=>'9.5','currency'=>'usd','availability'=>'InStock','rating'=>5,'aggregateRating'=>array('ratingValue'=>5))));
t(!is_wp_error($p)&&$p['preview']['offers']['priceCurrency']==='USD'&&!isset($p['preview']['aggregateRating'])&&!isset($p['preview']['rating']),'Product: no rating accepted');
t($G::set_schema(array('id'=>5,'type'=>'HowTo','data'=>array('name'=>'Do it','total_time'=>'30 minutes','steps'=>array(array('text'=>'a')))))->c==='wpmcp_geo_schema','bad ISO duration refused');
$h=$G::set_schema(array('id'=>5,'type'=>'HowTo','data'=>array('name'=>'Do it','total_time'=>'PT1H15M','steps'=>array(array('name'=>'One','text'=>'a')))));
t(!is_wp_error($h)&&$h['preview']['totalTime']==='PT1H15M','HowTo ok');
$ar=$G::set_schema(array('id'=>5,'type'=>'Article','data'=>array('image'=>'javascript:alert(1)')));
t(!is_wp_error($ar)&&!isset($ar['preview']['image'])&&$ar['preview']['author']['name']==='Jane'&&isset($ar['warning']),'Article: bad image dropped, author default, SEO-plugin warning');
$lb=$G::set_schema(array('id'=>5,'type'=>'LocalBusiness','data'=>array('name'=>'Shop','url'=>'ftp://x')));
t(is_wp_error($lb),'LocalBusiness bad url refused');
$dr=$G::set_schema(array('id'=>5,'type'=>'Service','dry_run'=>true,'data'=>array('name'=>'S','description'=>'d')));
t(!$dr['saved']&&!isset($G::get_schema(array('id'=>5))['schema']['Service']['name'])||$G::get_schema(array('id'=>5))['schema']['Service']['description']!=='d','dry run does not save');
$rm=$G::set_schema(array('id'=>5,'type'=>'Service','action'=>'remove'));
t($rm['saved']&&!isset($G::get_schema(array('id'=>5))['schema']['Service']),'remove type');
t(is_wp_error($G::set_schema(array('id'=>99,'type'=>'FAQPage'))),'unknown post');

// FAQ + answer
$items=array(array('q'=>'Why?','a'=>'Because <i>reasons</i>.'),array('q'=>'How?','a'=>'Like so.'));
$d=$G::add_faq(array('id'=>5,'items'=>$items,'dry_run'=>true));
t(!$d['saved']&&$POSTS[5]->post_content==='<p>Intro</p>','faq dry run saves nothing');
$a=$G::add_faq(array('id'=>5,'items'=>$items,'direct_answer'=>'Short answer here.','heading'=>'Hỏi đáp','schema'=>false));
$c=$POSTS[5]->post_content;
t($a['saved']&&$a['format']==='html'&&strpos($c,'<p class="wpmcp-answer">Short answer here.</p>')===0&&strpos($c,'<h2>Hỏi đáp</h2>')!==false&&strpos($c,'<h3>Why?</h3>')!==false&&strpos($c,'<p>Intro</p>')!==false,'faq + answer inserted (html)');
$a2=$G::add_faq(array('id'=>5,'items'=>array(array('q'=>'New?','a'=>'Yes.')),'direct_answer'=>'Changed.','schema'=>false));
$c=$POSTS[5]->post_content;
t(substr_count($c,'wpmcp-faq')===1&&substr_count($c,'wpmcp-answer')===1&&strpos($c,'Why?')===false&&strpos($c,'New?')!==false&&strpos($c,'Changed.')!==false&&strpos($c,'<p>Intro</p>')!==false,'running again replaces, intro kept');
$b=$G::add_faq(array('id'=>6,'items'=>$items,'direct_answer'=>'Ans'));
$c6=$POSTS[6]->post_content;
t($b['saved']&&$b['format']==='blocks'&&strpos($c6,'<!-- wp:group {"className":"wpmcp-faq"} -->')!==false&&strpos($c6,'<!-- /wp:group -->')!==false&&strpos($b['schema'],'FAQPage')!==false&&isset($G::get_schema(array('id'=>6))['schema']['FAQPage']),'block editor format + schema');
$G::add_faq(array('id'=>6,'items'=>$items,'schema'=>false));
t(substr_count($POSTS[6]->post_content,'wp:group {"className":"wpmcp-faq"}')===1&&substr_count($POSTS[6]->post_content,'<p class="wpmcp-answer">')===1,'blocks: FAQ replaced not duplicated, answer kept when not given');
t($G::add_faq(array('id'=>7,'items'=>$items))->c==='wpmcp_geo_builder','page builder page refused');
t($G::add_faq(array('id'=>5))->c==='wpmcp_geo_nothing','nothing to do');
t($G::add_faq(array('id'=>5,'items'=>array(array('q'=>'','a'=>'x'))))->c==='wpmcp_geo_items','empty question refused');

// llms.txt
$gl=$G::get_llms();
t(!$gl['physical_file']&&strpos($gl['suggestion'],'# Acme Co')===0&&strpos($gl['suggestion'],'> We make things')!==false&&strpos($gl['suggestion'],'[Guide](https://acme.test/?p=5): Short')!==false,'llms suggestion built from the site');
$sn=$G::snapshot('set-llms-txt',array('generate'=>true));
$s=$G::set_llms(array('generate'=>true));
t($s['saved']&&strpos(get_option('wpmcp_llms_txt'),'# Acme Co')===0,'llms generated + saved');
$dn=$G::finish($sn,$s);
t($G::restore($dn,'CHANGED')===true&&get_option('wpmcp_llms_txt','gone')==='gone','undo llms.txt (was absent)');
$s=$G::set_llms(array('content'=>"# My\n\n- [A](https://x)"));
t($s['saved']&&get_option('wpmcp_llms_txt')==="# My\n\n- [A](https://x)\n",'custom content saved');
t($G::set_llms(array('content'=>str_repeat('a',100001)))->c==='wpmcp_geo_too_long','too long refused');
t($G::set_llms(array())->c==='wpmcp_geo_nothing','llms needs an input');
ob_start(); $_SERVER['REQUEST_URI']='/other'; $G::maybe_serve_llms(); t(ob_get_clean()==='','llms not served on other paths');
t($G::set_llms(array('clear'=>true))['saved']&&get_option('wpmcp_llms_txt','gone')==='gone','clear');

// crawlers
$cr=$G::set_crawlers(array('allow'=>array('gptbot','ClaudeBot'),'block'=>array('CCBot')));
t($cr['saved']&&$cr['rules']['allow']===array('GPTBot','ClaudeBot')&&$cr['rules']['block']===array('CCBot'),'crawler rules saved with canonical names');
t($G::set_crawlers(array('block'=>array('FooBot')))->c==='wpmcp_geo_crawler','unknown crawler refused');
t($G::set_crawlers(array('allow'=>array('CCBot'),'block'=>array('ccbot')))->c==='wpmcp_geo_crawler','both allow and block refused');
$mv=$G::set_crawlers(array('block'=>array('GPTBot')));
t($mv['rules']['block']===array('CCBot','GPTBot')&&$mv['rules']['allow']===array('ClaudeBot'),'moving a crawler between lists');
$robots="User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n\nUser-agent: GPTBot\nUser-agent: Foo\nDisallow: /\n\nUser-agent: CCBot\nDisallow: /\n\nSitemap: https://acme.test/sitemap.xml\n";
$res=$G::filter_robots($robots,true);
t(strpos($res,"User-agent: *\nDisallow: /wp-admin/")===0&&strpos($res,"User-agent: Foo\nDisallow: /")!==false&&strpos($res,"User-agent: GPTBot\nDisallow: /")!==false&&substr_count($res,'User-agent: GPTBot')===1&&strpos($res,"User-agent: ClaudeBot\nAllow: /")!==false&&substr_count($res,'User-agent: CCBot')===1&&substr($res,-39)==="Sitemap: https://acme.test/sitemap.xml\n",'robots rewrite keeps others, replaces managed groups, sitemap last: '.json_encode($res));
t($G::filter_robots($robots,false)===$robots,'discouraged site: robots untouched');
$sn=$G::snapshot('set-ai-crawlers',array('reset'=>true)); $rs=$G::set_crawlers(array('reset'=>true));
t($rs['saved']&&get_option('wpmcp_ai_bots','gone')==='gone'&&$G::filter_robots($robots,true)===$robots,'reset removes everything, robots back to original');
$dn=$G::finish($sn,$rs);
t($G::restore($dn,'CHANGED')===true&&count(get_option('wpmcp_ai_bots')['block'])===2,'undo crawler reset');
$gc=$G::get_crawlers();
t($gc['managed']['block']===array('CCBot','GPTBot')&&in_array('GPTBot',$gc['known_crawlers'],true),'get crawlers');
echo $f?"\n$f FAILED\n":"\nall passed\n"; exit($f?1:0);
