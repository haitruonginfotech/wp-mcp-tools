<?php
// Smoke test of the EasyParcel tools with in-memory stand-ins for WooCommerce and the EasyParcel plugin:
//   php tests/easyparcel-smoke.php
define( 'ABSPATH', '/x/' );
define( 'EASYPARCEL_VERSION', '1.0.79' );
$R = __DIR__ . '/../includes/';
class WP_Error { public $c; public $m; function __construct($c='',$m=''){$this->c=$c;$this->m=$m;} function get_error_message(){return $this->m;} function get_error_code(){return $this->c;} }
function is_wp_error($x){return $x instanceof WP_Error;}
function absint($v){return abs((int)$v);}
function sanitize_text_field($s){return trim(strip_tags((string)$s));}
function sanitize_key($s){return strtolower(preg_replace('/[^a-z0-9_\-]/i','',(string)$s));}
function wp_strip_all_tags($s){return strip_tags($s);}
function wp_json_encode($v){return json_encode($v);}
function wp_date($f){return gmdate($f);}
function get_woocommerce_currency(){return 'SGD';}
class WooCommerce {}
class WC_Countries { function get_base_country(){return 'SG';} }

class WC_Order {
	public $id; public $meta=array(); public $status='processing'; public $country='SG';
	function __construct($id){$this->id=$id;}
	function get_id(){return $this->id;} function get_order_number(){return 'N'.$this->id;} function get_status(){return $this->status;}
	function get_meta($k){return $this->meta[$k]??'';}
	function get_shipping_country(){return $this->country;} function get_shipping_postcode(){return '018956';}
	function get_shipping_first_name(){return 'Ann';} function get_shipping_last_name(){return 'Lee';}
	function get_shipping_address_1(){return '1 Raffles';} function get_shipping_address_2(){return '';}
	function get_shipping_city(){return 'Singapore';} function get_shipping_state(){return '';}
	function get_shipping_phone(){return '';} function get_billing_phone(){return '+6590000000';}
	function get_date_created(){return null;} function get_total(){return '50.00';} function get_currency(){return 'SGD';}
	function get_item_count(){return 2;} function needs_shipping_address(){return true;}
}
$orders = array( 1 => new WC_Order(1), 2 => new WC_Order(2), 3 => new WC_Order(3) );
$orders[2]->meta = array( '_ep_payment_status' => '1', '_ep_awb' => 'AWB123', '_ep_awb_id_link' => 'https://x/l.pdf' );
$orders[3]->country = 'MY';
function wc_get_order($id){global $orders; return $orders[$id]??false;}
function wc_get_orders($a){global $orders; return array_values(array_filter($orders,function($o)use($a){return in_array($o->status,$a['status'],true);}));}

class Easyparcel_Shipping_API {
	static $label=''; static $inits=0; static $balance='120.50';
	static function init(){self::$inits++;}
	static function getCreditBalance($k=null,$c=null){return self::$balance;}
	static function getAPIVersion($k=null,$c=null){return 'Next Gen';}
	static function getCourierList(){return array((object)array('courier_id'=>'EP-C1','courier_name'=>'Ninja','api'=>'SECRET'));}
	static function getAWBBulk($a){return self::$label;}
}
class WC_Easyparcel_Shipping_Method {
	public $settings=array('sender_country'=>'SG','integration_id'=>'SECRET-KEY','conversion_rate'=>'');
	static $booked=array(); static $fail='';
	function get_order_shipping_price_list($id,$o=null,$c=null,$a=null){
		return array(
			array('id'=>'EP-SV1','label'=>'Ninja Standard','service_name'=>'Standard','service_detail'=>'2d','courier_id'=>'EP-C1','cost'=>'4.50','ep_cost'=>'5.00','coupon_discount'=>'0.50','dropoff_point'=>false,'is_deliver_to_point'=>false,'easycover'=>true,'easycover_price'=>'0.30','ddp_available'=>false,'cod_available'=>false,'is_byoc'=>false),
			array('id'=>'EP-SV2','label'=>'Locker','service_name'=>'Locker','service_detail'=>'3d','courier_id'=>'EP-C2','cost'=>'3.00','ep_cost'=>'3.00','dropoff_point'=>true,'is_deliver_to_point'=>true,'easycover'=>false,'ddp_available'=>false,'cod_available'=>false,'is_byoc'=>false),
			array('id'=>'EP-DYR','label'=>'Pricey','service_name'=>'Pricey','service_detail'=>'1d','courier_id'=>'EP-C3','cost'=>'999.00','ep_cost'=>'999.00','dropoff_point'=>false,'is_deliver_to_point'=>false,'easycover'=>false,'ddp_available'=>false,'cod_available'=>false,'is_byoc'=>false),
		);
	}
	function process_booking_order($obj){
		global $orders; self::$booked[]=$obj;
		if(self::$fail) return 'EasyParcel Order Failed. '.self::$fail;
		$o=$orders[$obj->order_id]; $o->meta['_ep_payment_status']=1; $o->meta['_ep_awb']='AWB999'; $o->meta['_ep_shipping_provider']=$obj->shipping_provider;
		return '';
	}
}
class WPMCP_Registry { static $g=array(); static $t=array(); static function add_group($g,$a){self::$g[$g]=$a;} static function add($g,$s,$d){$d['group']=$g; self::$t[$s]=$d;} }
require $R.'class-helpers.php'; require $R.'abilities/class-easyparcel.php';
$f=0; function t($c,$n){global $f; echo ($c?'ok   ':'FAIL ').$n."\n"; if(!$c)$f++;}

WPMCP_Easyparcel::register();
t(count(WPMCP_Registry::$t)===7&&isset(WPMCP_Registry::$g['easyparcel'])&&isset(WPMCP_Registry::$g['easyparcel-edit']),'7 tools + 2 groups');
foreach(WPMCP_Registry::$t as $s=>$d){ t(is_callable($d['callback'])&&!empty($d['capability']),"callable: $s"); }
$write=array_keys(array_filter(WPMCP_Registry::$t,function($d){return empty($d['readonly']);}));
sort($write); $w=WPMCP_Easyparcel::WRITE_TOOLS; sort($w);
t($write===$w,'WRITE_TOOLS matches the tools without readonly');
t(array_unique(array_map(function($s){return WPMCP_Registry::$t[$s]['group'];},$w))===array('easyparcel-edit'),'write tools only in easyparcel-edit');
t(WPMCP_Easyparcel::is_available(),'available');

// status
$st=WPMCP_Easyparcel::status();
t($st['sender_country']==='SG'&&$st['country_matches']===true&&$st['integration_key_set']===true&&$st['credit_balance']==='120.50'&&$st['account_currency']==='SGD','status');
t(strpos(json_encode($st),'SECRET')===false,'status never shows the key');

// shipment
$s=WPMCP_Easyparcel::order_shipment(array('order_id'=>2));
t($s['shipment']['paid']===true&&$s['shipment']['awb']==='AWB123'&&$s['shipment']['fulfilled']===true,'shipment of a paid order');
t(WPMCP_Easyparcel::order_shipment(array('order_id'=>1))['shipment']['paid']===false,'shipment of an open order');
t(is_wp_error(WPMCP_Easyparcel::order_shipment(array('order_id'=>99))),'unknown order -> error');
t(WPMCP_Easyparcel::order_shipment(array('order_id'=>3))['country_check']['international']===true,'international detected');

// unfulfilled
$u=WPMCP_Easyparcel::list_unfulfilled(array());
$ids=array_column($u['orders'],'order_id'); sort($ids);
t($ids===array(1,3),'unfulfilled skips paid orders: '.json_encode($ids));
t(WPMCP_Easyparcel::list_unfulfilled(array('limit'=>1))['count']===1,'limit');

// rates / couriers
$r=WPMCP_Easyparcel::shipping_rates(array('order_id'=>1));
t($r['count']===3&&$r['rates'][0]['service_id']==='EP-SV1'&&$r['rates'][0]['price']==='4.50'&&$r['rates'][0]['price_before_coupon']==='5.00','rates slimmed');
$c=WPMCP_Easyparcel::couriers();
t($c['count']===1&&!isset($c['couriers'][0]['api'])&&strpos(json_encode($c),'SECRET')===false,'couriers, key stripped');

// fulfil: validation
$base=array('order_id'=>1,'service_id'=>'EP-SV1','pick_up_date'=>gmdate('Y-m-d',time()+86400));
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('order_id'=>2)+$base)),'refuses an order already booked');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('pick_up_date'=>'30-12-2026')+$base)),'bad date format');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('pick_up_date'=>'2020-01-01')+$base)),'past date');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('service_id'=>'NOPE')+$base)),'service not in quote');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('service_id'=>'EP-SV2')+$base)),'collection-point service needs pickup_point');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('order_id'=>3)+$base)),'international needs customs data');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order(array('cod_amount'=>'abc')+$base)),'bad COD amount');

// dry run: nothing booked
$d=WPMCP_Easyparcel::fulfill_order($base);
t($d['dry_run']===true&&$d['booked']===false&&$d['summary']['will_pay']==='4.50'&&$d['summary']['credit_balance']==='120.50'&&WC_Easyparcel_Shipping_Method::$booked===array(),'dry run books nothing');
$e=WPMCP_Easyparcel::fulfill_order(array('service_id'=>'EP-DYR')+$base);
t(!empty($e['summary']['warnings'])&&strpos(implode(' ',$e['summary']['warnings']),'lower than the price')!==false,'warns when balance is below price');
t(WC_Easyparcel_Shipping_Method::$booked===array(),'still nothing booked');

// confirm: books
$b=WPMCP_Easyparcel::fulfill_order(array('confirm'=>true)+$base);
t($b['booked']===true&&$b['shipment']['awb']==='AWB999'&&count(WC_Easyparcel_Shipping_Method::$booked)===1,'confirm books and pays');
$o=WC_Easyparcel_Shipping_Method::$booked[0];
t($o->shipping_provider==='EP-SV1'&&$o->courier_name==='Ninja Standard'&&$o->easycover==='false'&&$o->coupon_codes===array(),'booking object shape');
t(is_wp_error(WPMCP_Easyparcel::fulfill_order($base)),'second booking of the same order is refused');

// failure is reported, not hidden
$orders[1]->meta=array(); WC_Easyparcel_Shipping_Method::$fail='Insufficient credit';
$x=WPMCP_Easyparcel::fulfill_order(array('confirm'=>true)+$base);
t($x['booked']===false&&strpos($x['error'],'Insufficient credit')!==false,'failed booking reported');

// label
Easyparcel_Shipping_API::$label='https://label.example/a.pdf';
t(WPMCP_Easyparcel::get_label(array('order_id'=>2))['label_url']==='https://label.example/a.pdf','label link');
Easyparcel_Shipping_API::$label='';
t(WPMCP_Easyparcel::get_label(array('order_id'=>2))['source']==='stored link from the booking','label falls back to the stored link');
t(is_wp_error(WPMCP_Easyparcel::get_label(array('order_id'=>1))),'label of an unbooked order -> error');

echo $f ? "\n$f FAILED\n" : "\nall passed\n";
exit($f?1:0);
