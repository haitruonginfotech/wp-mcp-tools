<?php
// Stub-based smoke test: php tests/login-alerts-smoke.php
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
$GLOBALS['opt'] = array(); $GLOBALS['meta'] = array(); $GLOBALS['mails'] = array(); $GLOBALS['tr'] = array();
class WP_User { public $ID=0; public $user_login=''; public $roles=array(); public $user_registered='2020-01-01 00:00:00'; public $user_pass=''; public $user_email=''; }
class WP_Error {}
class WPMCP_Watch { public static function parse_emails( string $r ): array { return array_values( array_filter( array_map( 'trim', explode( ',', $r ) ) ) ); } }
class WPMCP_Admin { public static function url( $t ) { return 'http://x/' . $t; } }
class WPMCP_Registry { public static $t = array(); public static function add( $g, $s, $d ) { self::$t[ $s ] = $d; } }
class WPMCP_Helpers { public static function s_str( $d ) { return array(); } public static function s_bool( $d ) { return array(); } public static function s_int( $d, $e = array() ) { return array(); } public static function arg( array $i, $k, $d = null ) { return $i[ $k ] ?? $d; } }
function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function get_user_meta( $u, $k, $s ) { return $GLOBALS['meta'][ $u ][ $k ] ?? ''; }
function update_user_meta( $u, $k, $v ) { $GLOBALS['meta'][ $u ][ $k ] = $v; }
function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['tr'][ $k ] = $v; }
function wp_hash( $s ) { return md5( 'salt' . $s ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_unslash( $s ) { return $s; }
function user_can( $u, $c ) { return false; }
function wp_get_current_user() { return $GLOBALS['me'] ?? new WP_User(); }
function get_userdata( $id ) { return $GLOBALS['users'][ $id ] ?? false; }
function get_bloginfo( $x ) { return 'Site'; }
function wp_specialchars_decode( $s, $q = 0 ) { return $s; }
function home_url() { return 'https://s.test'; }
function wp_mail( $to, $s, $b ) { $GLOBALS['mails'][] = array( $to, $s, $b ); return true; }
function admin_url( $p = '' ) { return 'http://x/' . $p; }
function add_action() {}
function is_admin() { return false; }
require __DIR__ . '/../includes/class-login-alerts.php';
function ok( $c, $m ) { echo ( $c ? 'ok   ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $GLOBALS['bad'] = 1; } }
$admin = new WP_User(); $admin->ID = 5; $admin->user_login = 'boss'; $admin->roles = array( 'administrator' );
$ed = new WP_User(); $ed->ID = 6; $ed->user_login = 'ed'; $ed->roles = array( 'editor' );
$GLOBALS['users'] = array( 5 => $admin, 6 => $ed );
$_SERVER['REMOTE_ADDR'] = '212.193.14.60'; $_SERVER['HTTP_CF_IPCOUNTRY'] = 'ru';

WPMCP_Login_Alerts::on_login( 'ed', $ed );
ok( 0 === count( WPMCP_Login_Alerts::rows() ), 'editor login ignored' );
WPMCP_Login_Alerts::on_login( 'boss', $admin );
ok( 1 === count( WPMCP_Login_Alerts::rows() ) && 1 === count( $GLOBALS['mails'] ), 'first admin login logged + mailed' );
ok( false !== strpos( $GLOBALS['mails'][0][2], '212.193.14.60' ) && false !== strpos( $GLOBALS['mails'][0][2], 'RU' ), 'mail has IP and country' );
WPMCP_Login_Alerts::on_login( 'boss', $admin );
ok( 2 === count( WPMCP_Login_Alerts::rows() ) && 1 === count( $GLOBALS['mails'] ), 'same IP: logged, no new mail' );
$_SERVER['REMOTE_ADDR'] = '1.2.3.4';
WPMCP_Login_Alerts::on_login( 'boss', $admin );
ok( 2 === count( $GLOBALS['mails'] ), 'new IP mails' );
$GLOBALS['me'] = $admin; $admin->user_registered = gmdate( 'Y-m-d H:i:s' );
WPMCP_Login_Alerts::on_register( 5 );
ok( 3 === count( $GLOBALS['mails'] ), 'new admin mailed' );
WPMCP_Login_Alerts::on_set_role( 5, 'administrator', array() );
ok( 3 === count( $GLOBALS['mails'] ), 'fresh account promotion not double reported' );
$ed->user_registered = '2019-01-01 00:00:00';
WPMCP_Login_Alerts::on_set_role( 6, 'administrator', array( 'editor' ) );
ok( 4 === count( $GLOBALS['mails'] ), 'promotion mailed' );
$old = clone $admin; $admin->user_pass = 'new';
WPMCP_Login_Alerts::on_profile_update( 5, $old );
ok( 5 === count( $GLOBALS['mails'] ), 'password change mailed' );
update_option( 'wpmcp_sec_alerts', array( 'log' => 1, 'email' => 0, 'emails' => '' ) );
$n = count( $GLOBALS['mails'] ); $_SERVER['REMOTE_ADDR'] = '9.9.9.9';
WPMCP_Login_Alerts::on_login( 'boss', $admin );
ok( $n === count( $GLOBALS['mails'] ), 'email off: no mail' );
update_option( 'wpmcp_sec_alerts', array( 'log' => 1, 'email' => 1, 'emails' => 'a@x.com, b@x.com' ) );
ok( array( 'a@x.com', 'b@x.com' ) === WPMCP_Login_Alerts::recipients(), 'custom recipients' );
WPMCP_Login_Alerts::register();
ok( isset( WPMCP_Registry::$t['security-login-history'] ), 'tool registered' );
$r = WPMCP_Login_Alerts::tool_history( array( 'source' => 'events', 'user' => 'boss', 'limit' => 2 ) );
ok( 2 === count( $r['events'] ) && ! isset( $r['wordfence'] ), 'tool filters + limit' );
ok( '212.193.14.60' === WPMCP_Login_Alerts::binary_ip( inet_pton( '::ffff:212.193.14.60' ) ), 'wordfence ipv4 decode' );
ok( '2001:db8::1' === WPMCP_Login_Alerts::binary_ip( inet_pton( '2001:db8::1' ) ), 'wordfence ipv6 decode' );
exit( empty( $GLOBALS['bad'] ) ? 0 : 1 );
