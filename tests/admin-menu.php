<?php
// Admin menu / tab routing test with in-memory stubs:  php tests/admin-menu.php
define( 'ABSPATH', '/x/' ); define( 'WPMCP_VERSION', '9.9.9' ); define( 'WPMCP_FILE', '/x/wp-mcp-tools.php' ); define( 'WPMCP_URL', 'http://x/' );
$R = __DIR__ . '/../includes/';
$GLOBALS['menus'] = array(); $GLOBALS['subs'] = array(); $_GET = array();
function add_menu_page( ...$a ) { $GLOBALS['menus'][] = $a; }
function add_submenu_page( ...$a ) { $GLOBALS['subs'][] = $a; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function admin_url( $p = '' ) { return 'http://x/wp-admin/' . $p; }
function esc_url( $u ) { return $u; } function esc_attr( $s ) { return (string) $s; } function esc_html( $s ) { return (string) $s; }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ); } function wp_unslash( $v ) { return $v; }
function current_user_can( $c ) { return true; } function get_transient( $k ) { return false; } function get_current_user_id() { return 1; }
function wp_safe_redirect( $u ) {} function checked() {} function selected() {} function wp_nonce_field() {}
function __( $s ) { return $s; } function esc_html__( $s ) { return $s; }
class WPMCP_Settings { const OPTION = 'o'; static function mcp_enabled() { return true; } }
class WPMCP_Registry { static function active_tool_slugs() { return array( 'a', 'b', 'c' ); } }
class WPMCP_Activity { static function render() { echo '[ACTIVITY-PANEL]'; } }
class WPMCP_Watch { static function render_tab() { echo '[SECURITY-PANEL]'; } }
require $R . 'class-admin.php';
$f = 0; function t( $c, $n ) { global $f; echo ( $c ? 'ok   ' : 'FAIL ' ) . $n . "\n"; if ( ! $c ) { $f++; } }

WPMCP_Admin::menu();
t( 1 === count( $GLOBALS['menus'] ) && 'wp-mcp-tools' === $GLOBALS['menus'][0][3], 'one top-level menu, original slug' );
$slugs = array_map( static function ( $a ) { return $a[4]; }, $GLOBALS['subs'] );
t( $slugs === array( 'wp-mcp-tools', 'wp-mcp-tools-tools', 'wp-mcp-tools-activity', 'wp-mcp-tools-security' ), 'submenu slugs: ' . implode( ', ', $slugs ) );
t( 'wp-mcp-tools' === $GLOBALS['subs'][0][0] && 'Connection' === $GLOBALS['subs'][0][2], 'first submenu replaces the duplicate top-level label' );
t( false !== strpos( WPMCP_Admin::url( 'activity', array( 'wpmcp_msg' => 'undone' ) ), 'page=wp-mcp-tools-activity' ), 'url(activity) targets the activity page' );
t( 'page=wp-mcp-tools' === substr( WPMCP_Admin::url(), -17 ), 'url() keeps the original slug for Connection' );
t( 'wp-mcp-tools' === WPMCP_Admin::page_slug( 'nonsense' ), 'unknown tab falls back to Connection' );

function page( $page, $tab = null ) { $_GET = array( 'page' => $page ); if ( $tab ) { $_GET['tab'] = $tab; } ob_start(); WPMCP_Admin::render(); return ob_get_clean(); }
$o = page( 'wp-mcp-tools-activity' );
t( false !== strpos( $o, '[ACTIVITY-PANEL]' ) && false === strpos( $o, 'wpmcp-endpoint' ), 'activity page shows Activity only' );
t( 1 === preg_match( '/wpmcp-tab is-active[^>]*>.*?Activity/s', $o ), 'Activity tab is highlighted' );
t( false === strpos( $o, 'form="wpmcp-settings"' ), 'no Save button on the Activity page' );
$o = page( 'wp-mcp-tools-security' );
t( false !== strpos( $o, '[SECURITY-PANEL]' ) && false === strpos( $o, 'form="wpmcp-settings"' ), 'security page, no Save button' );
$o = page( 'wp-mcp-tools', 'activity' );
t( false !== strpos( $o, '[ACTIVITY-PANEL]' ), 'old link ?tab=activity still works' );
$o = page( 'wp-mcp-tools', 'security' );
t( false !== strpos( $o, '[SECURITY-PANEL]' ), 'old link ?tab=security still works' );
$nav = page( 'wp-mcp-tools-activity' );
t( 4 === substr_count( $nav, 'class="wpmcp-tab ' ), 'four tabs in the header: ' . substr_count( $nav, 'class="wpmcp-tab ' ) );
t( false !== strpos( $nav, 'wpmcp-count">3<' ), 'Tools tab keeps its count badge' );
echo $f ? "\n$f FAILED\n" : "\nall passed\n"; exit( $f ? 1 : 0 );
