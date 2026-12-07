<?php
// Stub-based smoke test: php tests/revslider-smoke.php
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error { public $c; public $m; function __construct( $c = '', $m = '' ) { $this->c = $c; $this->m = $m; } function get_error_message() { return $this->m; } function get_error_code() { return $this->c; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
class WPMCP_Helpers { public static function s_any( $d ) { return array(); } public static function s_int( $d, $e = array() ) { return array(); } public static function s_str( $d, $e = array() ) { return array(); } public static function s_bool( $d ) { return array(); } public static function s_obj( $d ) { return array(); } public static function s_list( $d, $t = 'string' ) { return array(); } public static function error( $c, $m, $s = 400 ) { return new WP_Error( 'wpmcp_' . $c, $m ); } public static function arg( array $i, $k, $d = null ) { return $i[ $k ] ?? $d; } }
class WPMCP_Undo { const MAX_LEN = 300000; }
class WPMCP_Registry { public static $t = array(); public static function add_group( $g, $d ) {} public static function add( $g, $s, $d ) { self::$t[ $s ] = $d; } }
function wp_kses_post( $s ) { return preg_replace( '#<script.*?</script>#is', '', $s ); }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function esc_url_raw( $u ) { return preg_match( '#^(https?:)?//#', $u ) || 0 === strpos( $u, '/' ) ? $u : ''; }
function wp_get_attachment_url( $id ) { return 42 === $id ? 'https://s.test/wp-content/uploads/a.jpg' : false; }
function sanitize_text_field( $s ) { return trim( strip_tags( $s ) ); }
function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function absint( $v ) { return abs( (int) $v ); }
class FakeDB {
	public $prefix = 'wp_'; public $posts = 'wp_posts'; public $tables = array();
	function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	function prepare( $q, ...$a ) { $i = 0; return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (int) $v : "'" . $v . "'"; }, $q ); }
	function get_var( $q ) { return null; }
	function get_row( $q, $o = null ) {
		if ( ! preg_match( "/FROM `wp_revslider_(\w+)` WHERE (\w+) = ('?)(.*?)'?$/", $q, $m ) ) { return null; }
		foreach ( $this->tables[ $m[1] ] as $r ) { if ( (string) $r[ $m[2] ] === $m[4] ) { return $r; } }
		return null;
	}
	function get_results( $q, $o = null ) {
		if ( false !== strpos( $q, 'COUNT(*)' ) ) { return array( array( 'slider_id' => 1, 'n' => 1 ) ); }
		if ( preg_match( '/FROM `wp_revslider_slides7` WHERE slider_id = (\d+)/', $q, $m ) ) { return array_values( array_filter( $this->tables['slides7'], fn( $r ) => (int) $r['slider_id'] === (int) $m[1] ) ); }
		if ( false !== strpos( $q, 'FROM `wp_revslider_sliders7`' ) ) { return $this->tables['sliders7']; }
		if ( false !== strpos( $q, 'FROM `wp_revslider_slides7`' ) ) { return $this->tables['slides7']; }
		return array();
	}
	function update( $t, $d, $w ) { $t = substr( $t, 13 ); foreach ( $this->tables[ $t ] as &$r ) { if ( (int) $r['id'] === (int) $w['id'] ) { $r = array_merge( $r, $d ); return 1; } } return false; }
}
$wpdb = new FakeDB();
$wpdb->tables['sliders7'] = array( array( 'id' => 1, 'title' => 'Home', 'alias' => 'home', 'type' => '', 'params' => json_encode( array( 'title' => 'Home', 'alias' => 'home', 'size' => array( 'width' => 1240 ), 'codes' => array( 'js' => '' ) ) ), 'settings' => '{"version":"7.2.17"}' ), array( 'id' => 2, 'title' => 'Other', 'alias' => 'other', 'type' => '', 'params' => '{}', 'settings' => '{}' ) );
$wpdb->tables['slides7'] = array( array( 'id' => 10, 'slider_id' => 1, 'slide_order' => 1, 'static' => '', 'params' => json_encode( array( 'title' => 'Hello', 'actions' => array( array( 'a' => 'link', 'src' => array( '3' ), 'link' => 'https://old.test', 'target' => '_self' ), array( 'a' => 'callback', 'src' => array( '3' ), 'js' => 'x()' ) ) ) ), 'layers' => json_encode( array( '1' => array( 'id' => '1', 'type' => 'shape', 'subtype' => 'slidebg' ), '3' => array( 'id' => '3', 'type' => 'text', 'alias' => 'Title', 'content' => array( 'text' => 'Old <b>title</b>' ) ), '5' => array( 'id' => '5', 'type' => 'image', 'bg' => array( 'type' => 'image', 'image' => array( 'src' => 'https://s.test/o.jpg', 'srcs' => array( 'd' => 'x' ) ) ) ) ) ) ) );
require __DIR__ . '/../includes/abilities/class-revslider.php';
function ok( $c, $m ) { echo ( $c ? 'ok   ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $GLOBALS['bad'] = 1; } }

$r = WPMCP_Revslider::list_sliders( array() );
ok( 2 === $r['count'] && '[rev_slider alias="home"]' === $r['sliders'][0]['shortcode'] && 1 === $r['sliders'][0]['slides'], 'list works' );
$s = WPMCP_Revslider::get_slider( array( 'slider' => 'home' ) );
ok( 1 === $s['id'] && 1 === count( $s['slides'] ) && 3 === $s['slides'][0]['layers'] && in_array( 'size', $s['settings_keys'], true ), 'get slider by alias' );
ok( 1240 === WPMCP_Revslider::get_slider( array( 'slider' => 1, 'path' => 'size.width' ) )['value'], 'get slider path' );
$d = WPMCP_Revslider::get_slide( array( 'slide_id' => 10 ) );
$t = array_values( array_filter( $d['layers'], fn( $l ) => '3' === $l['id'] ) )[0];
ok( 'Old title' === $t['text'] && 'https://old.test' === $t['link']['url'] && 'Title' === $t['name'], 'slide summary has text, name, link' );
ok( isset( WPMCP_Revslider::get_slide( array( 'slide_id' => 10, 'layer' => '5' ) )['layer']['bg'] ), 'one layer' );
ok( is_wp_error( WPMCP_Revslider::get_slide( array( 'slide_id' => 99 ) ) ), 'missing slide' );
$f = WPMCP_Revslider::find( array( 'query' => 'old' ) );
ok( 2 === $f['count'], 'find: text and link' );
ok( 1 === WPMCP_Revslider::find( array( 'query' => 'o.jpg' ) )['count'], 'find: image' );

$snap = WPMCP_Revslider::snapshot( 'revslider-edit-layers', array( 'slide_id' => 10, 'changes' => array() ) );
$e = WPMCP_Revslider::edit_layers( array( 'slide_id' => 10, 'dry_run' => true, 'changes' => array( array( 'layer' => '3', 'text' => 'New' ) ) ) );
ok( ! $e['saved'] && json_decode( $wpdb->tables['slides7'][0]['layers'], true )['3']['content']['text'] === 'Old <b>title</b>', 'dry run saves nothing' );
$e = WPMCP_Revslider::edit_layers( array( 'slide_id' => 10, 'changes' => array(
	array( 'layer' => '3', 'text' => 'New <script>x</script><b>t</b>', 'link' => array( 'url' => 'https://new.test', 'target' => '_self' ), 'set' => array( 'size.w' => 300 ) ),
	array( 'layer' => '5', 'image' => 42 ),
) ) );
ok( ! is_wp_error( $e ) && $e['saved'], 'edit saved' );
$row = $wpdb->tables['slides7'][0]; $layers = json_decode( $row['layers'], true ); $params = json_decode( $row['params'], true );
ok( 'New <b>t</b>' === $layers['3']['content']['text'], 'text cleaned' );
ok( 300 === $layers['3']['size']['w'], 'set by path' );
ok( 'https://s.test/wp-content/uploads/a.jpg' === $layers['5']['bg']['image']['src'] && ! isset( $layers['5']['bg']['image']['srcs'] ), 'image by media id, srcs dropped' );
ok( 'https://new.test' === $params['actions'][0]['link'] && 2 === count( $params['actions'] ) && 'callback' === $params['actions'][1]['a'], 'link updated, callback untouched' );
$fin = WPMCP_Revslider::finish( $snap, $e );
ok( null !== $fin && isset( $fin['after'] ), 'undo snapshot finished' );
$before = $wpdb->tables['slides7'][0]['layers'];
ok( true === WPMCP_Revslider::restore( $fin, 'CHANGED' ) && $wpdb->tables['slides7'][0]['layers'] !== $before && 'Old <b>title</b>' === json_decode( $wpdb->tables['slides7'][0]['layers'], true )['3']['content']['text'], 'undo restores' );
$fin2 = $fin; $wpdb->tables['slides7'][0]['layers'] = '{}';
ok( 'CHANGED' === WPMCP_Revslider::restore( $fin2, 'CHANGED' ), 'undo refuses after a later change' );

$bad = WPMCP_Revslider::edit_layers( array( 'slide_id' => 10, 'changes' => array( array( 'layer' => '9', 'text' => 'x' ) ) ) );
ok( is_wp_error( $bad ), 'unknown layer refused' );
$wpdb->tables['slides7'][0]['layers'] = json_encode( array( '3' => array( 'id' => '3', 'type' => 'text' ) ) );
foreach ( array( array( 'set' => array( 'actions.0.js' => 'x' ) ), array( 'set' => array( 'content.text' => 'x' ) ), array( 'text' => 'ok', 'link' => 'javascript:alert(1)' ), array( 'set' => array( 'a.b' => 'javascript:alert(1)' ) ), array( 'set' => array( 'x' => array( 'callback' => 1 ) ) ) ) as $i => $c ) {
	ok( is_wp_error( WPMCP_Revslider::edit_layers( array( 'slide_id' => 10, 'changes' => array( array( 'layer' => '3' ) + $c ) ) ) ), "blocked case $i" );
}
$u = WPMCP_Revslider::update_slide( array( 'slide_id' => 10, 'title' => 'T2', 'state' => 'unpublished', 'order' => 3, 'set' => array( 'bg.color' => '#000' ) ) );
$p = json_decode( $wpdb->tables['slides7'][0]['params'], true );
ok( $u['saved'] && 'T2' === $p['title'] && 'unpublished' === $p['publish']['state'] && '#000' === $p['bg']['color'] && 3 === (int) $wpdb->tables['slides7'][0]['slide_order'], 'update slide' );
ok( is_wp_error( WPMCP_Revslider::update_slide( array( 'slide_id' => 10, 'set' => array( 'actions' => array() ) ) ) ), 'slide actions blocked' );
$u = WPMCP_Revslider::update_slider( array( 'slider' => 1, 'title' => 'Home 2', 'alias' => 'home-2', 'set' => array( 'size.width' => 1000 ) ) );
$p = json_decode( $wpdb->tables['sliders7'][0]['params'], true );
ok( $u['saved'] && 'home-2' === $wpdb->tables['sliders7'][0]['alias'] && 'Home 2' === $p['title'] && 1000 === $p['size']['width'], 'update slider' );
ok( is_wp_error( WPMCP_Revslider::update_slider( array( 'slider' => 1, 'alias' => 'other' ) ) ), 'duplicate alias refused' );
ok( is_wp_error( WPMCP_Revslider::update_slider( array( 'slider' => 1, 'set' => array( 'codes.js' => 'alert(1)' ) ) ) ), 'custom js refused' );
WPMCP_Revslider::register();
ok( count( WPMCP_Registry::$t ) === 11, 'eleven tools registered (' . count( WPMCP_Registry::$t ) . ')' );
exit( empty( $GLOBALS['bad'] ) ? 0 : 1 );
