<?php
// Stub-based smoke test for the audit trail (items 1, 2, 4, 5): php tests/audit-trail-smoke.php
// Uses an in-memory SQLite database in place of $wpdb.
define( 'ABSPATH', sys_get_temp_dir() . '/wpmcp-audit-root-' . getmypid() . '/' );
define( 'WPMCP_NS', 'wpmcp' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['opt'] = array(); $GLOBALS['meta'] = array(); $GLOBALS['tr'] = array(); $GLOBALS['users'] = array(); $GLOBALS['cur'] = 0; $GLOBALS['filters'] = array();

class WP_Error { public $code; public $message; public function __construct( $c = '', $m = '' ) { $this->code = $c; $this->message = $m; } public function get_error_code() { return $this->code; } }
class WP_User { public $ID = 0; public $user_login = ''; public $user_email = ''; public $user_pass = ''; public $roles = array(); public $user_registered = '2020-01-01 00:00:00'; }
class FakeTheme { public $slug; function __construct( $s ) { $this->slug = $s; } function get_stylesheet() { return $this->slug; } function exists() { return false; } }
class FakeUpgrader { public $skin; public $theme; function __construct( $t ) { $this->theme = $t; $this->skin = new stdClass(); } function theme_info() { return new FakeTheme( $this->theme ); } }
class WPMCP_Registry { public static $t = array(); public static function add( $g, $s, $d ) { self::$t[ $s ] = $d; } }
class WPMCP_Admin { public static function url( $t ) { return 'http://x/' . $t; } }
class WPMCP_Watch { public static function parse_emails( string $r ): array { return array(); } }
class WPMCP_Integrity { public static function walk( $dir, $base, $dl, $limit, $skip, &$tmo ) { $out = array(); $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ); foreach ( $it as $f ) { if ( $f->isFile() && ! $f->isLink() ) { $out[] = ltrim( substr( str_replace( '\\', '/', $f->getPathname() ), strlen( rtrim( str_replace( '\\', '/', $base ), '/' ) ) ), '/' ); } } return $out; } }
class WPMCP_Helpers {
	public static function error( $c, $m, $s = 400 ) { return new WP_Error( 'wpmcp_' . $c, $m ); }
	public static function s_str( $d, $e = array() ) { return array(); } public static function s_bool( $d ) { return array(); } public static function s_int( $d, $e = array() ) { return array(); }
	public static function arg( array $i, $k, $d = null ) { return $i[ $k ] ?? $d; }
}
class FakeWpdb {
	public $prefix = 'wp_'; public $pdo; public $fail = false;
	function __construct() { $this->pdo = new PDO( 'sqlite::memory:' ); $this->pdo->exec( 'CREATE TABLE wp_wpmcp_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, t INTEGER, cat TEXT, kind TEXT, user_id INTEGER, user_login TEXT, ip TEXT, ua TEXT, object TEXT, detail TEXT, result TEXT)' ); }
	function suppress_errors( $b = true ) { return false; }
	function insert( $table, $row, $fmt = null ) { if ( $this->fail ) { throw new RuntimeException( 'db down' ); } $cols = implode( ',', array_keys( $row ) ); $q = implode( ',', array_fill( 0, count( $row ), '?' ) ); $st = $this->pdo->prepare( "INSERT INTO $table ($cols) VALUES ($q)" ); $st->execute( array_values( $row ) ); return 1; }
	function prepare( $sql, ...$args ) { if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; } $i = 0; return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) { $v = $args[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v ); }, $sql ); }
	function get_results( $sql, $o = null ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	function get_var( $sql ) { $r = $this->pdo->query( $sql )->fetchColumn(); return false === $r ? null : $r; }
	function query( $sql ) { return $this->pdo->exec( $sql ); }
	function get_charset_collate() { return ''; }
}
$GLOBALS['wpdb'] = new FakeWpdb();

function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opt'][ $k ] ); }
function add_action() {} function add_filter() {} function is_admin() { return false; }
function apply_filters( $tag, $v ) { return isset( $GLOBALS['filters'][ $tag ] ) ? ( $GLOBALS['filters'][ $tag ] )( $v ) : $v; }
function get_current_user_id() { return $GLOBALS['cur']; }
function get_userdata( $id ) { return $GLOBALS['users'][ $id ] ?? false; }
function get_user_by( $f, $v ) { foreach ( $GLOBALS['users'] as $u ) { if ( $u->user_login === $v ) { return $u; } } return false; }
function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['tr'][ $k ] = $v; }
function update_user_meta( $u, $k, $v ) { $GLOBALS['meta'][ $u ][ $k ] = $v; }
function get_user_meta( $u, $k, $s ) { return $GLOBALS['meta'][ $u ][ $k ] ?? ''; }
function get_bloginfo( $x ) { return '7.2'; }
function home_url() { return 'https://s.test'; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_get_theme( $s = '' ) { return new FakeTheme( $s ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
function wp_next_scheduled( $h ) { return true; }
function wp_get_upload_dir() { return array( 'basedir' => ABSPATH . 'wp-content/uploads' ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }

require __DIR__ . '/../includes/class-audit.php';
require __DIR__ . '/../includes/class-activity.php';
require __DIR__ . '/../includes/class-login-alerts.php';
require __DIR__ . '/../includes/abilities/class-forensics.php';

$bad = 0; $n = 0;
function ok( $c, $m ) { global $bad, $n; ++$n; echo ( $c ? 'ok   ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $bad = 1; } }
function rows( $cat = 'all', $extra = array() ) { return WPMCP_Audit::query( array_merge( array( 'cat' => $cat, 'limit' => 5000 ), $extra ) ); }

$boss = new WP_User(); $boss->ID = 5; $boss->user_login = 'boss'; $boss->user_email = 'john.doe@example.com'; $boss->roles = array( 'administrator' );
$ed = new WP_User(); $ed->ID = 6; $ed->user_login = 'ed'; $ed->roles = array( 'editor' ); $ed->user_pass = 'h1';
$GLOBALS['users'] = array( 5 => $boss, 6 => $ed );
update_option( WPMCP_Audit::OPT_DB, WPMCP_Audit::DB_VERSION );
WPMCP_Audit::init();
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 (X11)\r\nInjected: header " . str_repeat( 'x', 300 );

// ---- Item 1: change events from any source ----
$GLOBALS['cur'] = 5;
WPMCP_Audit::on_upgrader( new FakeUpgrader( 'ipsum' ), array( 'type' => 'theme', 'action' => 'install' ) );
$r = rows( 'wp' );
ok( 1 === count( $r ) && 'theme_installed' === $r[0]['kind'] && 'ipsum' === $r[0]['object'], 'theme install logged with slug' );
ok( 'boss' === $r[0]['user_login'] && 5 === (int) $r[0]['user_id'] && '203.0.113.9' === $r[0]['ip'] && 'ok' === $r[0]['result'], 'row has user, IP and result' );
ok( abs( (int) $r[0]['t'] - time() ) < 5, 'row has the time (UTC unix)' );
WPMCP_Audit::on_upgrader( new FakeUpgrader( 'x' ), array( 'type' => 'plugin', 'action' => 'update', 'plugins' => array( 'akismet/akismet.php', 'hello.php' ) ) );
$kinds = array_column( rows( 'wp', array( 'kind' => 'plugin_updated' ) ), 'object' );
sort( $kinds );
ok( array( 'akismet', 'hello' ) === $kinds, 'plugin updates logged per plugin slug' );
WPMCP_Audit::on_upgrader( new FakeUpgrader( 'x' ), array( 'type' => 'core', 'action' => 'update' ) );
ok( 1 === count( rows( 'wp', array( 'kind' => 'core_updated' ) ) ), 'core update logged' );
WPMCP_Audit::on_upgrader( new FakeUpgrader( 'x' ), array( 'type' => 'translation', 'action' => 'update' ) );
ok( 0 === count( rows( 'wp', array( 'kind' => 'translation_updated' ) ) ), 'translation updates ignored' );
WPMCP_Audit::on_switch_theme( 'Ipsum', new FakeTheme( 'ipsum' ), new FakeTheme( 'flatsome' ) );
$r = rows( 'wp', array( 'kind' => 'theme_switched' ) );
ok( 'ipsum' === $r[0]['object'] && 'from flatsome' === $r[0]['detail'], 'theme switch logged' );
WPMCP_Audit::on_plugin_activated( 'evil/evil.php' ); WPMCP_Audit::on_plugin_deactivated( 'evil/evil.php' ); WPMCP_Audit::on_plugin_deleted( 'evil/evil.php', true ); WPMCP_Audit::on_theme_deleted( 'old', true );
ok( 1 === count( rows( 'wp', array( 'kind' => 'plugin_activated' ) ) ) && 1 === count( rows( 'wp', array( 'kind' => 'plugin_deactivated' ) ) ) && 1 === count( rows( 'wp', array( 'kind' => 'plugin_deleted' ) ) ) && 1 === count( rows( 'wp', array( 'kind' => 'theme_deleted' ) ) ), 'activate / deactivate / delete plugin and delete theme logged' );
WPMCP_Audit::on_user_register( 5 );
$r = rows( 'wp', array( 'kind' => 'user_created' ) );
ok( 1 === count( $r ) && false !== strpos( $r[0]['detail'], '[ADMINISTRATOR]' ), 'new administrator is flagged' );
WPMCP_Audit::on_set_role( 6, 'administrator', array( 'editor' ) );
$r = rows( 'wp', array( 'kind' => 'user_role_changed' ) );
ok( 'ed' === $r[0]['object'] && false !== strpos( $r[0]['detail'], 'editor -> administrator [ADMINISTRATOR]' ), 'promotion to administrator logged and flagged' );
WPMCP_Audit::on_delete_user( 5, null, $boss );
ok( false !== strpos( rows( 'wp', array( 'kind' => 'user_deleted' ) )[0]['detail'], '[ADMINISTRATOR]' ), 'deleting an administrator is flagged' );
$old = clone $ed; $ed->user_pass = 'h2'; $ed->user_email = 'new@x.test';
WPMCP_Audit::on_profile_update( 6, $old );
$d = rows( 'wp', array( 'kind' => 'user_updated' ) )[0]['detail'];
ok( false !== strpos( $d, 'email' ) && false !== strpos( $d, 'password' ) && false === strpos( $d, 'h2' ) && false === strpos( $d, 'new@x.test' ), 'profile update logs what changed, never the values' );
WPMCP_Audit::on_option( 'siteurl', 'https://a.test', 'https://evil.test' ); WPMCP_Audit::on_option( 'admin_email', 'john.doe@example.com', 'x@y.com' ); WPMCP_Audit::on_option( 'blogname', 'a', 'b' ); WPMCP_Audit::on_option( 'home', 'same', 'same' );
$o = rows( 'wp', array( 'kind' => 'option_changed' ) );
ok( 2 === count( $o ), 'only changed watched options are logged' );
$by = array_column( $o, 'detail', 'object' );
ok( 'https://a.test -> https://evil.test' === $by['siteurl'] && false === strpos( $by['admin_email'], 'john.doe' ), 'siteurl change shows values, admin_email is masked' );

// ---- Item 2: sign-ins ----
$GLOBALS['cur'] = 0;
WPMCP_Audit::on_login( 'boss', $boss );
$GLOBALS['filters'] = array();
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
WPMCP_Audit::on_login_failed( 'admin', new WP_Error( 'incorrect_password' ) );
WPMCP_Audit::on_login_failed( 'ghost', new WP_Error( 'invalid_username' ) );
$l = rows( 'login' );
ok( 3 === count( $l ), 'one success + two failures logged' );
$fail = array_values( array_filter( $l, function ( $r ) { return 'login_failed' === $r['kind']; } ) );
ok( 2 === count( $fail ) && 'failed' === $fail[0]['result'] && '198.51.100.20' === $fail[0]['ip'], 'failed sign-in has result failed and the IP' );
ok( strlen( $l[0]['ua'] ) <= 120 && false === strpos( $l[0]['ua'], "\n" ), 'user-agent truncated and stripped of control characters' );
ok( 'incorrect_password' === $fail[1]['detail'], 'failure keeps only the error code' );
ok( is_int( $GLOBALS['meta'][5]['wpmcp_last_login'] ), 'last login stored per user' );
for ( $i = 0; $i < 60; ++$i ) { WPMCP_Audit::on_login_failed( 'root', new WP_Error( 'incorrect_password' ) ); }
$flood = array_filter( rows( 'login', array( 'ip' => '198.51.100.20' ) ), function ( $r ) { return 'login_failed' === $r['kind']; } );
ok( count( $flood ) <= 30, 'a brute-force flood from one IP is capped (' . count( $flood ) . ' rows)' );

// ---- log failure never breaks a sign-in / request ----
$GLOBALS['wpdb']->fail = true;
$threw = false;
try { WPMCP_Audit::on_login( 'boss', $boss ); WPMCP_Audit::on_login_failed( 'x', new WP_Error( 'y' ) ); WPMCP_Audit::on_upgrader( new FakeUpgrader( 'a' ), array( 'type' => 'theme', 'action' => 'install' ) ); WPMCP_Audit::on_option( 'siteurl', 'a', 'b' ); } catch ( \Throwable $e ) { $threw = true; }
ok( ! $threw, 'database failure is swallowed (never breaks a request)' );
$GLOBALS['wpdb']->fail = false;

// ---- client IP ----
$cfg = array( 'record_ip' => 1, 'trusted_proxies' => '' );
ok( '198.51.100.1' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => '198.51.100.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6' ), $cfg ), 'X-Forwarded-For ignored unless the peer is a trusted proxy' );
$cfg['trusted_proxies'] = '10.0.0.0/8, 2001:db8::/32';
ok( '198.51.100.7' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7, 10.0.0.9' ), $cfg ), 'behind a trusted proxy the client IP is read from X-Forwarded-For' );
ok( '198.51.100.7' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1, 198.51.100.7, 10.0.0.9' ), $cfg ), 'a forged left-most entry is skipped (right-most untrusted wins)' );
ok( '10.1.2.3' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => 'garbage' ), $cfg ), 'garbage header falls back to the peer address' );
ok( '203.0.113.50' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => '2001:db8::1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50' ), $cfg ), 'IPv6 CIDR proxy matches' );
ok( '' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => '1.2.3.4' ), array( 'record_ip' => 0, 'trusted_proxies' => '' ) ), 'IP logging can be switched off' );
ok( '' === WPMCP_Audit::client_ip( array( 'REMOTE_ADDR' => 'not-an-ip' ), $cfg ), 'invalid REMOTE_ADDR gives no IP' );
update_option( WPMCP_Audit::OPT_CFG, array( 'record_ip' => 0 ) );
$before = count( rows( 'wp' ) );
WPMCP_Audit::on_plugin_activated( 'noip/noip.php' );
ok( $before + 1 === count( rows( 'wp' ) ) && '' === rows( 'wp' )[0]['ip'], 'row is still written, without an IP, when IP logging is off' );
update_option( WPMCP_Audit::OPT_CFG, array() );

// ---- helpers ----
ok( 'j***@e***.com' === WPMCP_Audit::mask_email( 'john.doe@example.com' ), 'email mask' );
ok( null === WPMCP_Audit::parse_time( '' ) && null === WPMCP_Audit::parse_time( 'nonsense-time' ), 'bad time ignored' );
ok( abs( WPMCP_Audit::parse_time( '24h' ) - ( time() - 86400 ) ) < 3 && abs( WPMCP_Audit::parse_time( '7d' ) - ( time() - 7 * 86400 ) ) < 3, 'relative times' );
ok( gmmktime( 0, 0, 0, 12, 1, 2026 ) === WPMCP_Audit::parse_time( '2026-12-01' ) && gmmktime( 10, 0, 0, 12, 1, 2026 ) === WPMCP_Audit::parse_time( '2026-12-01T17:00:00+07:00' ), 'dates are UTC, offsets honoured' );

// ---- list-activity source / since / until ----
update_option( 'wpmcp_activity', array( array( 't' => time() - 100, 'conn' => 'app:1', 'user' => 5, 'tool' => 'update-post', 'target' => '12', 'result' => 'ok', 'code' => '' ) ) );
$m = WPMCP_Activity::list_activity( array() );
ok( 1 === $m['count'] && 'Application Password' === $m['activity'][0]['connection'] && 'wpmcp-update-post' === $m['activity'][0]['tool'], 'default source (mcp) keeps the old output' );
$w = WPMCP_Activity::list_activity( array( 'source' => 'wordpress', 'limit' => 500 ) );
ok( $w['count'] >= 10 && 'theme_installed' === array_values( array_filter( $w['activity'], function ( $r ) { return 'theme_installed' === $r['event']; } ) )[0]['event'], 'source=wordpress returns the audit trail' );
$ti = array_values( array_filter( $w['activity'], function ( $r ) { return 'theme_installed' === $r['event']; } ) )[0];
ok( 'boss' === $ti['user'] && '203.0.113.9' === $ti['ip'] && 'ipsum' === $ti['object'], 'wordpress row shows user and IP (acceptance: theme installed in wp-admin)' );
$all = WPMCP_Activity::list_activity( array( 'source' => 'all', 'limit' => 500 ) );
ok( count( array_unique( array_column( $all['activity'], 'source' ) ) ) === 2, 'source=all merges both' );
$none = WPMCP_Activity::list_activity( array( 'source' => 'wordpress', 'since' => gmdate( 'c', time() + 3600 ) ) );
ok( 0 === $none['count'], 'since in the future gives nothing' );
$past = WPMCP_Activity::list_activity( array( 'source' => 'wordpress', 'until' => '2020-01-01' ) );
ok( 0 === $past['count'], 'until in the past gives nothing' );
$ev = WPMCP_Activity::list_activity( array( 'source' => 'wordpress', 'event' => 'switch_nothing' ) );
ok( 0 === $ev['count'], 'event filter' );

// ---- security-login-history from the audit trail ----
update_option( 'wpmcp_audit_since', time() - 1000 );
$h = WPMCP_Login_Alerts::tool_history( array( 'source' => 'events', 'limit' => 200 ) );
$res = array_count_values( array_column( $h['events'], 'result' ) );
ok( ( $res['ok'] ?? 0 ) >= 1 && ( $res['failed'] ?? 0 ) >= 2, 'events show successful and failed sign-ins (acceptance)' );
$f = WPMCP_Login_Alerts::tool_history( array( 'source' => 'events', 'only_failed' => true, 'limit' => 200 ) );
ok( count( $f['events'] ) >= 2 && 'failed' === implode( ',', array_unique( array_column( $f['events'], 'result' ) ) ), 'only_failed works for events' );
$u = WPMCP_Login_Alerts::tool_history( array( 'source' => 'events', 'user' => 'ghost' ) );
ok( 1 === count( $u['events'] ) && 'ghost' === $u['events'][0]['account'], 'user filter' );
$ipf = WPMCP_Login_Alerts::tool_history( array( 'source' => 'events', 'ip' => '203.0.113.9' ) );
ok( 1 === count( $ipf['events'] ) && 'Sign-in' === $ipf['events'][0]['event'], 'ip filter' );
$sn = WPMCP_Login_Alerts::tool_history( array( 'source' => 'events', 'since' => '1h' ) );
ok( count( $sn['events'] ) >= 3, 'since filter keeps recent rows' );
ok( ! isset( $h['wordfence'] ), 'source=events does not touch Wordfence' );

// ---- export tool ----
$ex = WPMCP_Audit::tool_export( array( 'category' => 'logins', 'limit' => 10 ) );
ok( 'UTC' === $ex['timezone'] && $ex['count'] <= 10 && 'logins' === $ex['events'][0]['category'] && 90 === $ex['retention']['days'], 'export: JSON shape, UTC, retention shown' );
ok( ! preg_match( '/pass(word)?["\']?\s*:\s*"[^"]{4,}/i', json_encode( $ex ) ), 'export carries no password values' );
$ch = WPMCP_Audit::tool_export( array( 'category' => 'changes', 'kind' => 'theme_installed' ) );
ok( 1 === $ch['count'] && 'theme_installed' === $ch['events'][0]['event'], 'export filters by category and kind' );

// ---- retention ----
$pdo = $GLOBALS['wpdb']->pdo;
$pdo->exec( 'DELETE FROM wp_wpmcp_audit' );
$ins = $pdo->prepare( "INSERT INTO wp_wpmcp_audit (t,cat,kind,user_id,user_login,ip,ua,object,detail,result) VALUES (?, 'wp', 'x', 0, '', '', '', '', '', 'ok')" );
for ( $i = 0; $i < 150; ++$i ) { $ins->execute( array( time() - 200 * 86400 ) ); }
for ( $i = 0; $i < 20; ++$i ) { $ins->execute( array( time() - 3600 ) ); }
update_option( WPMCP_Audit::OPT_CFG, array( 'retention_days' => 90, 'keep_rows' => 100 ) );
$del = WPMCP_Audit::prune();
ok( 70 === $del && 100 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_wpmcp_audit' )->fetchColumn(), 'prune: old rows beyond the newest 100 removed, never fewer than keep_rows' );
ok( 20 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_wpmcp_audit WHERE t > ' . ( time() - 7200 ) )->fetchColumn(), 'prune: recent rows untouched' );
update_option( WPMCP_Audit::OPT_CFG, array( 'retention_days' => 90, 'keep_rows' => 5000 ) );
ok( 0 === WPMCP_Audit::prune(), 'prune: a small log is kept whole even when old' );
$pdo->exec( 'DELETE FROM wp_wpmcp_audit' );
$pdo->beginTransaction(); for ( $i = 0; $i < 1300; ++$i ) { $ins->execute( array( time() - 60 ) ); } $pdo->commit();
update_option( WPMCP_Audit::OPT_CFG, array( 'retention_days' => 90, 'keep_rows' => 100, 'max_rows' => 1000 ) );
WPMCP_Audit::prune();
ok( 1000 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_wpmcp_audit' )->fetchColumn(), 'prune: hard cap bounds the table' );
update_option( WPMCP_Audit::OPT_CFG, array() );
ok( 90 === WPMCP_Audit::config()['retention_days'] && 5000 === WPMCP_Audit::config()['keep_rows'], 'defaults: 90 days, newest 5000 rows' );
$GLOBALS['filters']['wpmcp_audit_config'] = function ( $c ) { $c['retention_days'] = 400; return $c; };
ok( 400 === WPMCP_Audit::config()['retention_days'], 'retention can be set with the wpmcp_audit_config filter' );
$GLOBALS['filters'] = array();

// ---- Item 4: read-site-file ----
$root = rtrim( ABSPATH, '/' );
mkdir( $root . '/wp-content/uploads/2024/05', 0777, true );
file_put_contents( $root . '/wp-load.php', "<?php\n// loader\n" );
file_put_contents( $root . '/wp-config.php', "<?php\ndefine( 'DB_PASSWORD', 'secret' );\n" );
file_put_contents( $root . '/.htaccess', "# BEGIN WordPress\n" );
file_put_contents( $root . '/.env', "KEY=1\n" );
file_put_contents( $root . '/readme.html', '<p>x</p>' );
file_put_contents( $root . '/dump.sql', 'select 1;' );
file_put_contents( $root . '/copy-of-config.php', "<?php\ndefine( 'DB_PASSWORD', 'x' );\n" );
file_put_contents( $root . '/big.php', '<?php // ' . str_repeat( 'a', 300000 ) );
file_put_contents( $root . '/wp-content/uploads/.htaccess', "php_flag engine off\n" );
file_put_contents( $root . '/wp-content/uploads/2024/05/shell.php', "<?php echo 1;\n" );
file_put_contents( $root . '/wp-content/uploads/2024/05/pic.jpg', 'x' );
file_put_contents( $root . '/outside.php', '' ); // placeholder to compute a path outside uploads
$outside = sys_get_temp_dir() . '/wpmcp-outside-' . getmypid() . '.php'; file_put_contents( $outside, "<?php // outside\n" );
@symlink( $root . '/wp-config.php', $root . '/link.php' );
@symlink( $outside, $root . '/wp-content/uploads/link.php' );
$GLOBALS['cur'] = 5;
$before = count( rows( 'wp', array( 'kind' => 'site_file_read' ) ) );
$r = WPMCP_Forensics::read_site_file( array( 'path' => 'wp-load.php' ) );
ok( is_array( $r ) && hash( 'sha256', "<?php\n// loader\n" ) === $r['sha256'] && 'wp-load.php' === $r['path'] && isset( $r['mtime'], $r['ctime'], $r['size'], $r['content'] ), 'reads wp-load.php with sha256, mtime, size (acceptance)' );
$r = WPMCP_Forensics::read_site_file( array( 'path' => 'wp-content/uploads/.htaccess' ) );
ok( is_array( $r ) && false !== strpos( $r['content'], 'engine off' ), 'reads uploads/.htaccess (acceptance)' );
$r = WPMCP_Forensics::read_site_file( array( 'path' => '.htaccess' ) );
ok( is_array( $r ), 'reads root .htaccess' );
$r = WPMCP_Forensics::read_site_file( array( 'path' => 'wp-content/uploads/2024/05/shell.php' ) );
ok( is_array( $r ), 'reads PHP inside uploads' );
foreach ( array(
	'wp-config.php'                     => 'file_excluded',
	'WP-CONFIG.PHP'                     => 'file_excluded',
	'wp-config.php.bak'                 => 'file_excluded',
	'.env'                              => 'file_excluded',
	'dump.sql'                          => 'file_excluded',
	'../etc/passwd'                     => 'invalid_path',
	'wp-content/../wp-config.php'       => 'invalid_path',
	'/etc/passwd'                       => 'invalid_path',
	'readme.html'                       => 'file_not_allowed',
	'wp-content/uploads/2024/05/pic.jpg' => 'file_not_allowed',
	'copy-of-config.php'                => 'file_excluded',
	'big.php'                           => 'too_large',
	'link.php'                          => 'file_excluded',
	'wp-content/uploads/link.php'       => 'file_not_allowed',
	'nope.php'                          => 'not_found',
) as $path => $code ) {
	$r = WPMCP_Forensics::read_site_file( array( 'path' => $path ) );
	ok( $r instanceof WP_Error && 'wpmcp_' . $code === $r->code, "refuses {$path} ({$code})" . ( $r instanceof WP_Error ? '' : ' GOT DATA' ) );
}
$r = WPMCP_Forensics::read_site_file( array( 'path' => 'wp-config.php' ) );
ok( $r instanceof WP_Error && false !== strpos( $r->message, 'never readable' ), 'wp-config.php gives a clear error' );
ok( ! is_array( $r ) || ! isset( $r['content'] ), 'no content leaks from a refused file' );
$after = count( rows( 'wp', array( 'kind' => 'site_file_read' ) ) );
ok( $after - $before >= 19, 'every read and refusal is written to the audit trail (' . ( $after - $before ) . ' rows)' );
$res = array_column( rows( 'wp', array( 'kind' => 'site_file_read' ) ), 'result' );
ok( in_array( 'ok', $res, true ) && in_array( 'refused', $res, true ), 'audit rows tell ok from refused' );
$l = WPMCP_Forensics::read_site_file( array( 'list' => 'root' ) );
$names = array_column( $l['files'], 'path' );
ok( in_array( 'wp-load.php', $names, true ) && in_array( '.htaccess', $names, true ) && ! in_array( 'wp-config.php', $names, true ) && ! in_array( 'copy-of-config.php', $names, true ), 'list=root: PHP and .htaccess, never wp-config.php' );
$wl = array_values( array_filter( $l['files'], function ( $f ) { return 'wp-load.php' === $f['path']; } ) )[0];
ok( isset( $wl['sha256'], $wl['mtime'], $wl['size'] ), 'list rows carry size, mtime, sha256' );
$l = WPMCP_Forensics::read_site_file( array( 'list' => 'uploads' ) );
$names = array_column( $l['files'], 'path' );
ok( in_array( 'wp-content/uploads/2024/05/shell.php', $names, true ) && in_array( 'wp-content/uploads/.htaccess', $names, true ) && ! in_array( 'wp-content/uploads/2024/05/pic.jpg', $names, true ), 'list=uploads: PHP and .htaccess only' );
ok( WPMCP_Forensics::read_site_file( array() ) instanceof WP_Error, 'no path and no list is an error' );

// ---- list-users helpers ----


// cleanup
exec( 'rm -rf ' . escapeshellarg( $root ) ); @unlink( $outside );
echo $bad ? "\nSOME CHECKS FAILED\n" : "\nAll {$n} checks passed\n";
exit( $bad );
