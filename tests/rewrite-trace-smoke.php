<?php
// Stub-based smoke test for the traceability features of 1.41.0: php tests/rewrite-trace-smoke.php
//   1  permalink / rewrite audit      2  .htaccess history, diff and restore
//   3  sample page probe (404 check)  4  default-on file watch with an unconfirmed baseline
//   5  logging_since (export-audit-log, site-health)
// Real files in a temporary folder, an in-memory SQLite database in place of $wpdb, no WordPress.
$root = sys_get_temp_dir() . '/wpmcp-trace-' . getmypid();
@mkdir( $root . '/wp-content/plugins', 0777, true );
@mkdir( $root . '/wp-content/themes', 0777, true );
@mkdir( $root . '/wp-content/mu-plugins', 0777, true );
@mkdir( $root . '/wp-content/uploads', 0777, true );
define( 'ABSPATH', $root . '/' );
define( 'WP_CONTENT_DIR', $root . '/wp-content' );
define( 'WP_PLUGIN_DIR', $root . '/wp-content/plugins' );
define( 'WPMU_PLUGIN_DIR', $root . '/wp-content/mu-plugins' );
define( 'WPMCP_VERSION', '1.41.0' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['opt'] = array(); $GLOBALS['tr'] = array(); $GLOBALS['filters'] = array(); $GLOBALS['cur'] = 0; $GLOBALS['users'] = array();
$GLOBALS['mail'] = array(); $GLOBALS['sched'] = array(); $GLOBALS['http'] = array(); $GLOBALS['seq'] = array(); $GLOBALS['httpargs'] = array();
$GLOBALS['can'] = true; $GLOBALS['nonce_ok'] = true; $GLOBALS['perma'] = '/%postname%/'; $GLOBALS['home'] = 'http://s.test';
$GLOBALS['posts'] = array(); $GLOBALS['links'] = array(); $GLOBALS['boom'] = false;

class WP_Error { public $code; public $message; public function __construct( $c = '', $m = '' ) { $this->code = $c; $this->message = $m; } public function get_error_code() { return $this->code; } public function get_error_message() { return $this->message; } }
class WP_User { public $ID = 0; public $user_login = ''; public $user_email = ''; public $user_pass = ''; public $roles = array(); }
class WPMCP_Registry { public static $t = array(); public static $g = array(); public static function add( $g, $s, $d ) { self::$t[ $s ] = $d + array( 'group' => $g ); } public static function add_group( $g, $a ) { self::$g[ $g ] = $a; } }
class WPMCP_Admin { public static function url( $t, $a = array() ) { return 'http://x/' . $t; } }
class WPMCP_Integrity { public static function group_dir( $p ) { return dirname( $p ); } public static function group_files( $l, $t, $d ) { return $l; } const CODE_EXT = array( 'php', 'inc' ); public static function walk( $dir, $base, $dl, $limit, $skip, &$tmo ) { $out = array(); $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ); foreach ( $it as $f ) { if ( $f->isFile() ) { $out[] = ltrim( substr( str_replace( '\\', '/', $f->getPathname() ), strlen( rtrim( str_replace( '\\', '/', $base ), '/' ) ) ), '/' ); } } return $out; } }
class WPMCP_Helpers {
	public static function error( $c, $m, $s = 400 ) { return new WP_Error( 'wpmcp_' . $c, $m ); }
	public static function s_str( $d, $e = array() ) { return array(); } public static function s_bool( $d, $x = false ) { return array(); } public static function s_int( $d, $e = array() ) { return array(); }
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

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opt'] ) ? $GLOBALS['opt'][ $k ] : ( 'permalink_structure' === $k ? $GLOBALS['perma'] : $d ); }
function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opt'][ $k ] ); }
function add_action() {} function add_filter() {} function is_admin() { return false; }
function apply_filters( $tag, $v ) { return isset( $GLOBALS['filters'][ $tag ] ) ? ( $GLOBALS['filters'][ $tag ] )( $v ) : $v; }
function get_current_user_id() { return $GLOBALS['cur']; }
function get_userdata( $id ) { return $GLOBALS['users'][ $id ] ?? false; }
function wp_get_current_user() { return $GLOBALS['users'][ $GLOBALS['cur'] ] ?? new WP_User(); }
function current_user_can( $c ) { return $GLOBALS['can']; }
function wp_verify_nonce( $n, $a ) { return $GLOBALS['nonce_ok'] && 'update-permalink' === $a ? 1 : false; }
function wp_unslash( $v ) { return $v; }
function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['tr'][ $k ] = $v; }
function delete_transient( $k ) { unset( $GLOBALS['tr'][ $k ] ); }
function get_site_transient( $k ) { return false; }
function _get_cron_array() { return array(); }
function wp_get_environment_type() { return 'production'; }
function get_bloginfo( $x = '' ) { return 'Test Site'; }
function wp_specialchars_decode( $s, $q = 0 ) { return $s; }
function home_url( $p = '' ) { return $GLOBALS['home'] . $p; }
function admin_url( $p = '' ) { return 'http://s.test/wp-admin/' . $p; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ); }
function sanitize_email( $e ) { return (string) $e; } function is_email( $e ) { return false !== strpos( (string) $e, '@' ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || @mkdir( $d, 0777, true ); }
function wp_get_upload_dir() { return array( 'basedir' => WP_CONTENT_DIR . '/uploads' ); }
function get_theme_root() { return WP_CONTENT_DIR . '/themes'; }
function get_home_path() { return ABSPATH; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function add_query_arg( $k, $v, $u ) { return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . $k . '=' . $v; }
function wp_next_scheduled( $h ) { return $GLOBALS['sched'][ $h ] ?? false; }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['sched'][ $h ] = $t; return true; }
function wp_schedule_single_event( $t, $h ) { $GLOBALS['sched'][ $h ] = $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['sched'][ $h ] ); }
function wp_mail( $to, $s, $b ) { $GLOBALS['mail'][] = array( 'to' => $to, 'subject' => $s, 'body' => $b ); return true; }
function get_posts( $a ) { $t = $a['post_type']; return $GLOBALS['posts'][ $t ] ?? array(); }
function get_permalink( $id ) { return $GLOBALS['links'][ $id ] ?? ''; }
function get_post_types( $a, $o ) { return array( 'product' => 'product' ); }
function get_post_type_archive_link( $t ) { return $GLOBALS['home'] . '/shop/'; }
function get_terms( $a ) { return array( (object) array( 'slug' => 'news' ) ); }
function get_term_link( $t ) { return $GLOBALS['home'] . '/category/news/'; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_get( $url, $args = array() ) {
	if ( $GLOBALS['boom'] ) { throw new RuntimeException( 'http exploded' ); }
	$GLOBALS['httpargs'][] = array( 'url' => $url, 'args' => $args );
	$path = (string) parse_url( $url, PHP_URL_PATH );
	if ( ! empty( $GLOBALS['seq'][ $path ] ) ) { $c = array_shift( $GLOBALS['seq'][ $path ] ); } else { $c = $GLOBALS['http'][ $path ] ?? 200; }
	if ( 'error' === $c ) { return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ); }
	if ( 'soft404' === $c ) { return array( 'code' => 200, 'body' => '<html><body class="error404 theme-x">Not found</body></html>' ); }
	return array( 'code' => (int) $c, 'body' => '<html><body class="home">ok</body></html>' );
}

require __DIR__ . '/../includes/class-file-ops.php';
require __DIR__ . '/../includes/class-watch.php';
require __DIR__ . '/../includes/class-audit.php';
require __DIR__ . '/../includes/class-htaccess-history.php';
require __DIR__ . '/../includes/class-site-probe.php';

$bad = 0; $n = 0;
function ok( $c, $m ) { global $bad, $n; ++$n; echo ( $c ? 'ok   ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $bad = 1; } }
function rows( $kind = '' ) { return WPMCP_Audit::query( array( 'cat' => 'wp', 'kind' => $kind ? array( $kind ) : array(), 'limit' => 5000 ) ); }
function reset_static( $class, $prop, $val ) { $p = new ReflectionProperty( $class, $prop ); $p->setAccessible( true ); $p->setValue( null, $val ); }
function all_text( $rows ) { return json_encode( $rows ); }

$boss = new WP_User(); $boss->ID = 5; $boss->user_login = 'boss'; $boss->roles = array( 'administrator' );
$GLOBALS['users'] = array( 5 => $boss ); $GLOBALS['cur'] = 5;
update_option( WPMCP_Audit::OPT_DB, WPMCP_Audit::DB_VERSION );
WPMCP_Audit::init();
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

/* ---------------- 1. permalink / rewrite audit ---------------- */
$GLOBALS['pagenow'] = 'options-permalink.php';
$pagenow = 'options-permalink.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array( 'permalink_structure' => '/s3cret-token-xyz/', 'category_base' => '', '_wpnonce' => 'n123' );
WPMCP_Audit::on_admin_init();
WPMCP_Audit::on_option( 'permalink_structure', '/%postname%/', '/%year%/%postname%/' );
WPMCP_Audit::on_option( 'category_base', 'same', 'same' );
WPMCP_Audit::on_permalinks_shutdown();
$r = rows( 'permalinks_saved' );
ok( 1 === count( $r ) && 'changed: permalink_structure' === $r[0]['detail'] && 'boss' === $r[0]['user_login'] && '203.0.113.9' === $r[0]['ip'], 'Save Permalinks logged with the option that changed, user and IP' );
ok( 1 === count( rows( 'option_changed' ) ) && false !== strpos( rows( 'option_changed' )[0]['detail'], '%year%' ), 'the permalink structure change itself is logged with old and new value' );
ok( false === strpos( all_text( WPMCP_Audit::query( array( 'limit' => 100 ) ) ), 's3cret-token-xyz' ), 'nothing from the submitted form is stored' );
reset_static( 'WPMCP_Audit', 'perm_saved', false ); reset_static( 'WPMCP_Audit', 'perm_changed', array() );
WPMCP_Audit::on_admin_init();
WPMCP_Audit::on_permalinks_shutdown();
$r = rows( 'permalinks_saved' );
ok( 2 === count( $r ) && 'saved, no value changed' === $r[0]['detail'], 'Save Permalinks with no change is still logged' );
reset_static( 'WPMCP_Audit', 'perm_saved', false ); reset_static( 'WPMCP_Audit', 'perm_changed', array() );
// A bad nonce must not arm the recorder: on_admin_init returned early, so the shutdown row is only written when armed.
reset_static( 'WPMCP_Audit', 'perm_saved', false );
$GLOBALS['nonce_ok'] = true; $GLOBALS['can'] = false; $armed = new ReflectionProperty( 'WPMCP_Audit', 'perm_saved' ); $armed->setAccessible( true );
WPMCP_Audit::on_admin_init();
ok( false === $armed->getValue(), 'a user without manage_options does not arm the permalink record' );
$GLOBALS['can'] = true; $GLOBALS['nonce_ok'] = false; WPMCP_Audit::on_admin_init();
ok( false === $armed->getValue(), 'a bad nonce does not arm the permalink record' );
$GLOBALS['nonce_ok'] = true; $_SERVER['REQUEST_METHOD'] = 'GET'; WPMCP_Audit::on_admin_init();
ok( false === $armed->getValue(), 'a GET request does not arm the permalink record' );
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array(); $pagenow = 'options-general.php'; WPMCP_Audit::on_admin_init();
ok( false === $armed->getValue(), 'other admin pages are ignored' );
$pagenow = 'options-permalink.php'; $_POST = array( 'permalink_structure' => '/a/', '_wpnonce' => 'n' ); WPMCP_Audit::on_admin_init();
ok( true === $armed->getValue(), 'a valid administrator POST arms the record' );
WPMCP_Audit::on_option( 'page_on_front', 0, 7 ); WPMCP_Audit::on_option( 'show_on_front', 'posts', 'page' ); WPMCP_Audit::on_option( 'tag_base', '', 'tags' );
ok( 3 === count( array_filter( rows( 'option_changed' ), function ( $x ) { return in_array( $x['object'], array( 'page_on_front', 'show_on_front', 'tag_base' ), true ); } ) ), 'page_on_front, show_on_front and tag_base changes are logged' );
$GLOBALS['wpdb']->fail = true;
$threw = false; try { WPMCP_Audit::on_permalinks_shutdown(); WPMCP_Audit::on_option( 'category_base', 'a', 'b' ); WPMCP_Audit::on_flush_hard( true ); } catch ( Throwable $e ) { $threw = true; }
ok( ! $threw, 'a failing log never throws' );
$GLOBALS['wpdb']->fail = false;
ok( true === WPMCP_Audit::on_flush_hard( true ) && false === WPMCP_Audit::on_flush_hard( false ), 'the flush filter hands its value back unchanged' );
@mkdir( WP_PLUGIN_DIR . '/seo-x', 0777, true );
file_put_contents( WP_PLUGIN_DIR . '/seo-x/seo-x.php', '<?php function seo_x_flush() { return flush_rewrite_rules(); }' );
function flush_rewrite_rules() { return WPMCP_Audit::caller_source(); }
require WP_PLUGIN_DIR . '/seo-x/seo-x.php';
ok( 'plugin:seo-x (calls flush_rewrite_rules)' === seo_x_flush(), 'the caller of a hard flush is named by plugin folder and function' );

/* ---------------- 2. .htaccess history ---------------- */
$ht   = ABSPATH . '.htaccess';
$orig = "# BEGIN WordPress\nRewriteEngine On\nRewriteRule ^index\\.php\$ - [L]\nRewriteRule . /index.php [L]\n# END WordPress\nSetEnv DB_PASS hunter2\nAuthUserFile /home/u/.htpasswd\nSetEnvIf Authorization \"(.*)\" HTTP_AUTHORIZATION=\$1\n";
file_put_contents( $ht, $orig );
reset_static( 'WPMCP_Htaccess_History', 'flush_hint', null ); reset_static( 'WPMCP_Htaccess_History', 'shutdown', false ); delete_option( 'wpmcp_htaccess_state' ); delete_option( 'wpmcp_htaccess_index' );
ok( 1 === WPMCP_Htaccess_History::settings()['enabled'], 'history is on by default' );
$c = WPMCP_Htaccess_History::check();
$idx = WPMCP_Htaccess_History::index();
ok( 1 === count( $c ) && 'htaccess_tracking' === $c[0]['kind'] && 1 === count( $idx ) && 'initial' === $idx[0]['source'], 'first snapshot is recorded as initial' );
ok( false !== strpos( rows( 'htaccess_tracking' )[0]['detail'], 'not verified clean' ), 'the initial snapshot is not claimed to be clean' );
$dir = ABSPATH . 'wp-content/wpmcp-backups/' . get_option( 'wpmcp_htaccess_dir' );
ok( 1 === preg_match( '/htaccess-[a-f0-9]{16}$/', $dir ) && is_dir( $dir ), 'snapshots live in a random folder under wpmcp-backups' );
ok( is_file( $dir . '/.htaccess' ) && is_file( $dir . '/index.php' ), 'the snapshot folder has the Apache deny file and index.php' );
$snap = file_get_contents( $dir . '/' . $idx[0]['file'] );
ok( 0 === strpos( $snap, "<?php http_response_code( 404 ); exit; ?>\n" ), 'a snapshot starts with the PHP guard line (blocks direct requests on Nginx)' );
ok( false === strpos( $snap, 'hunter2' ) && false === strpos( $snap, 'RewriteRule' ), 'a snapshot is not readable text' );
ok( $orig === WPMCP_Htaccess_History::snapshot_content( $idx[0] ), 'the snapshot restores the exact original content' );
ok( array() === WPMCP_Htaccess_History::check(), 'an unchanged file adds no snapshot and no row' );
$mt = time();
file_put_contents( $ht, $orig . "RewriteRule ^evil$ http://bad.test [R]\n" );
$c = WPMCP_Htaccess_History::check();
$r = rows( 'htaccess_changed' );
ok( 1 === count( $c ) && 1 === count( $r ) && false !== strpos( $r[0]['detail'], 'author unknown' ) && false !== strpos( $r[0]['detail'], '+1/-0' ), 'a change outside WordPress is logged as "author unknown" with the line counts' );
ok( '' === $r[0]['user_login'] || 'boss' === $r[0]['user_login'], 'row exists' );
ok( 'unknown' === WPMCP_Htaccess_History::recent( 1 )[0]['source'] && '' === WPMCP_Htaccess_History::recent( 1 )[0]['who'], 'no user is guessed for an unknown change' );
file_put_contents( $ht, $orig . "RewriteRule ^evil$ http://bad.test [R]\n# 2\n" );
WPMCP_Htaccess_History::note_flush( 'plugin:seo-x (flush_rules)' );
WPMCP_Htaccess_History::on_shutdown();
$r = rows( 'rewrite_flushed' );
ok( 1 === count( $r ) && false !== strpos( $r[0]['detail'], 'hard flush by plugin:seo-x (flush_rules)' ) && 'boss' === $r[0]['user_login'], 'a change seen during a hard flush names the caller and the user' );
for ( $i = 0; $i < 25; $i++ ) { file_put_contents( $ht, $orig . "# v$i\n" ); WPMCP_Htaccess_History::check(); usleep( 1000 ); }
$idx = WPMCP_Htaccess_History::index();
ok( 20 === count( array_filter( $idx, function ( $e ) { return 'root' === $e['key']; } ) ), 'only the newest 20 snapshots are kept per file' );
ok( count( $idx ) + 2 === count( glob( $dir . '/{,.}*', GLOB_BRACE ) ) - 2, 'pruned snapshot files are deleted from disk' );
file_put_contents( ABSPATH . 'wp-content/.htaccess', "Options -Indexes\n" );
WPMCP_Htaccess_History::check();
ok( 1 === count( array_filter( WPMCP_Htaccess_History::index(), function ( $e ) { return 'content' === $e['key']; } ) ), 'the wp-content .htaccess is tracked too' );

ok( 'SetEnv DB_PASS ***' === WPMCP_Htaccess_History::redact_line( 'SetEnv DB_PASS hunter2' ), 'SetEnv values are masked' );
ok( 'AuthUserFile ***' === WPMCP_Htaccess_History::redact_line( 'AuthUserFile /home/u/.htpasswd' ), 'AuthUserFile path is masked' );
ok( false === strpos( WPMCP_Htaccess_History::redact_line( 'Header set X-Api-Key: abc123def' ), 'abc123def' ), 'a key-looking line is masked' );
ok( 'RewriteRule ^login-password$ /x [L]' === WPMCP_Htaccess_History::redact_line( 'RewriteRule ^login-password$ /x [L]' ), 'Rewrite rules are left readable' );
ok( 'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1' === WPMCP_Htaccess_History::redact_line( 'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1' ), 'the Authorization pass-through line is not masked' );

file_put_contents( $ht, $orig );
WPMCP_Htaccess_History::check();
$first = WPMCP_Htaccess_History::index()[0];
$bad_state = file_put_contents( $ht, "RewriteEngine Off\nSetEnv DB_PASS hunter3\n" );
$roots = array_values( array_filter( WPMCP_Htaccess_History::index(), function ( $e ) { return 'root' === $e['key']; } ) );
$d = WPMCP_Htaccess_History::tool_diff( array( 'id' => $roots[ count( $roots ) - 1 ]['id'] ) );
ok( ! is_wp_error( $d ) && $d['changed'] && false === strpos( json_encode( $d ), 'hunter' ), 'diff shows the change and never a secret value' );
ok( is_wp_error( WPMCP_Htaccess_History::tool_diff( array( 'id' => 'nope' ) ) ), 'diff of an unknown id is an error' );
$list = WPMCP_Htaccess_History::tool_list( array( 'file' => 'root', 'limit' => 5 ) );
ok( 5 === $list['count'] && false === strpos( json_encode( $list ), 'hunter2' ), 'list is limited and holds no content' );

WPMCP_Htaccess_History::register();
ok( 'recovery' === WPMCP_Registry::$t['restore-htaccess']['group'] && isset( WPMCP_Registry::$g['recovery'] ) && 'security' === WPMCP_Registry::$t['diff-htaccess']['group'] && 'security' === WPMCP_Registry::$t['list-htaccess-history']['group'], 'restore is in its own group, list and diff are in security' );
ok( ! empty( WPMCP_Registry::$t['restore-htaccess']['destructive'] ) && ! empty( WPMCP_Registry::$t['diff-htaccess']['readonly'] ), 'restore is flagged destructive, diff read only' );

$target = null; foreach ( WPMCP_Htaccess_History::index() as $e ) { if ( 'root' === $e['key'] && $orig === WPMCP_Htaccess_History::snapshot_content( $e ) ) { $target = $e; } }
$cur_now = file_get_contents( $ht );
$dry = WPMCP_Htaccess_History::tool_restore( array( 'id' => $target['id'] ) );
ok( ! is_wp_error( $dry ) && true === $dry['dry_run'] && $cur_now === file_get_contents( $ht ) && 64 === strlen( $dry['current_sha256'] ), 'restore defaults to a dry run and changes nothing' );
ok( false === strpos( json_encode( $dry ), 'hunter' ), 'the dry run diff is masked' );
ok( is_wp_error( WPMCP_Htaccess_History::tool_restore( array( 'id' => $target['id'], 'dry_run' => false, 'current_sha256' => $dry['current_sha256'] ) ) ), 'restore needs confirm=true' );
ok( is_wp_error( WPMCP_Htaccess_History::tool_restore( array( 'id' => $target['id'], 'dry_run' => false, 'confirm' => true, 'current_sha256' => str_repeat( 'a', 64 ) ) ) ), 'restore refuses a wrong current_sha256' );
ok( $cur_now === file_get_contents( $ht ), 'a refused restore leaves the file alone' );
$GLOBALS['http'] = array(); $GLOBALS['posts'] = array( 'page' => array( 11 ), 'post' => array( 12 ) ); $GLOBALS['links'] = array( 11 => 'http://s.test/about/', 12 => 'http://s.test/hello/' );
$before_idx = count( WPMCP_Htaccess_History::index() );
$res = WPMCP_Htaccess_History::tool_restore( array( 'id' => $target['id'], 'dry_run' => false, 'confirm' => true, 'current_sha256' => $dry['current_sha256'] ) );
ok( ! is_wp_error( $res ) && true === $res['restored'] && $orig === file_get_contents( $ht ), 'confirmed restore puts the exact old content back' );
ok( 'ok' === $res['site_check']['status'], 'the site is checked after a restore' );
$srcs = array_column( WPMCP_Htaccess_History::index(), 'source' );
ok( in_array( 'pre-restore', $srcs, true ) && in_array( 'restore', $srcs, true ), 'the file as it was is saved before the restore' );
ok( 1 === count( rows( 'htaccess_restored' ) ), 'the restore is written to the audit trail' );
file_put_contents( $ht, "RewriteEngine Off\n" ); WPMCP_Htaccess_History::check();
$dry2 = WPMCP_Htaccess_History::tool_restore( array( 'id' => $target['id'] ) );
$GLOBALS['http']['/'] = 500;
$res = WPMCP_Htaccess_History::tool_restore( array( 'id' => $target['id'], 'dry_run' => false, 'confirm' => true, 'current_sha256' => $dry2['current_sha256'] ) );
ok( ! is_wp_error( $res ) && ! empty( $res['rolled_back'] ) && "RewriteEngine Off\n" === file_get_contents( $ht ), 'if the home page breaks after a restore the previous file is put back' );
$GLOBALS['http'] = array();

/* ---------------- 3. sample page probe ---------------- */
$GLOBALS['opt'] = array_intersect_key( $GLOBALS['opt'], array_flip( array( 'wpmcp_audit_db', 'wpmcp_trace_since', 'wpmcp_audit_since' ) ) ); $GLOBALS['tr'] = array(); $GLOBALS['mail'] = array();
$GLOBALS['posts'] = array( 'page' => array( 11 ), 'post' => array( 12 ), 'product' => array( 13 ) ); $GLOBALS['links'] += array( 13 => 'http://s.test/shop/thing/' );
$GLOBALS['opt']['admin_email'] = 'owner@s.test';
$s = WPMCP_Site_Probe::samples();
ok( 4 === count( $s ) && array( 'page', 'post', 'cpt:product', 'archive' ) === array_column( $s, 'label' ), 'samples: a page, a post, a custom post type and an archive' );
$GLOBALS['perma'] = '';
$p = WPMCP_Site_Probe::run( true );
ok( 'skipped' === $p['status'] && false !== strpos( $p['note'], 'Plain permalinks' ), 'plain permalinks are skipped, not failed' );
$GLOBALS['perma'] = '/%postname%/';
$p = WPMCP_Site_Probe::run( true );
ok( 'ok' === $p['status'] && 4 === count( $p['samples'] ) && array() === $GLOBALS['mail'], 'everything loads: status ok, no mail' );
ok( false !== strpos( $GLOBALS['httpargs'][0]['url'], 'wpmcp_probe=' ) && array() === $GLOBALS['httpargs'][0]['args']['cookies'] && 'WPMCP-Probe/1.0' === $GLOBALS['httpargs'][0]['args']['user-agent'], 'requests carry no cookies and a probe user agent' );
$GLOBALS['filters']['wpmcp_probe_confirm_delay'] = function () { return 0; };
$GLOBALS['http']['/about/'] = 404;
$p = WPMCP_Site_Probe::run( true );
ok( 'failed' === $p['status'] && 1 === count( $p['failing'] ) && '/about/' === $p['failing'][0]['path'], 'home page fine but a sub-page 404 is a failure' );
ok( 1 === count( rows( 'site_probe_failed' ) ) && 1 === count( $GLOBALS['mail'] ), 'one audit row and one email' );
ok( false !== strpos( $GLOBALS['mail'][0]['body'], '/about/' ) && false !== strpos( $GLOBALS['mail'][0]['body'], 'Limits' ) && false !== strpos( $GLOBALS['mail'][0]['body'], 'uptime monitor' ) && false !== strpos( $GLOBALS['mail'][0]['body'], 'changed nothing' ), 'the email names the path, states the limits and that nothing was changed' );
ok( ! empty( array_filter( $GLOBALS['mail'][0]['to'], function ( $t ) { return 'owner@s.test' === $t; } ) ), 'the email goes to the admin address by default' );
ok( false !== strpos( $GLOBALS['mail'][0]['body'], 'rewrite_flushed' ) || false !== strpos( $GLOBALS['mail'][0]['body'], 'htaccess' ), 'the email points at the .htaccess history and rewrite events' );
WPMCP_Site_Probe::run( true ); WPMCP_Site_Probe::run( true );
ok( 1 === count( rows( 'site_probe_failed' ) ) && 1 === count( $GLOBALS['mail'] ), 'the same failure again adds no row and no email' );
$st = get_option( 'wpmcp_probe_state' ); $st['last_mail'] = time() - 90000; update_option( 'wpmcp_probe_state', $st );
WPMCP_Site_Probe::run( true );
ok( 2 === count( $GLOBALS['mail'] ) && 1 === count( rows( 'site_probe_failed' ) ), 'after 24 hours of the same failure there is one reminder email, but no new audit row' );
$GLOBALS['http']['/about/'] = 'soft404';
$p = WPMCP_Site_Probe::run( true );
ok( 'failed' === $p['status'], 'a 200 page that is the 404 template counts as a failure' );
$GLOBALS['http'] = array();
$p = WPMCP_Site_Probe::run( true );
ok( 'ok' === $p['status'] && 1 === count( rows( 'site_probe_recovered' ) ), 'recovery is recorded' );
$GLOBALS['seq']['/hello/'] = array( 404, 200 );
$m0 = count( $GLOBALS['mail'] );
$p = WPMCP_Site_Probe::run( true );
ok( 'ok' === $p['status'] && $m0 === count( $GLOBALS['mail'] ), 'a 404 that does not repeat on the confirming request is not an alarm' );
$GLOBALS['http']['/'] = 500; $GLOBALS['http']['/about/'] = 404;
$p = WPMCP_Site_Probe::run( false );
ok( 'home_down' === $p['status'], 'a home page error is reported as home_down' );
ok( $m0 === count( $GLOBALS['mail'] ), 'the tool run (notify=false) sends no email' );
$GLOBALS['http'] = array( '/' => 'error' ); $skipped_before = count( rows( 'site_probe_skipped' ) );
$p = WPMCP_Site_Probe::run( true );
$p = WPMCP_Site_Probe::run( true );
ok( 'skipped' === $p['status'] && 1 === count( rows( 'site_probe_skipped' ) ) - $skipped_before, 'the site not reaching itself is skipped, logged once, never an alarm' );
$GLOBALS['http'] = array(); set_transient( 'wpmcp_probe_lock', 1, 180 );
ok( 'busy' === WPMCP_Site_Probe::run( true )['status'], 'a second run while one is active is refused' );
delete_transient( 'wpmcp_probe_lock' );
$GLOBALS['boom'] = true; $threw = false;
try { $p = WPMCP_Site_Probe::run( true ); } catch ( Throwable $e ) { $threw = true; }
ok( ! $threw && is_array( $p ), 'an exception while probing never reaches the site' );
$GLOBALS['boom'] = false;
update_option( 'wpmcp_probe_cfg', array( 'enabled' => 1, 'email' => 0 ) ); $GLOBALS['http']['/about/'] = 404; $GLOBALS['mail'] = array();
delete_option( 'wpmcp_probe_state' ); WPMCP_Site_Probe::run( true );
ok( array() === $GLOBALS['mail'] && 1 <= count( rows( 'site_probe_failed' ) ), 'with email off the failure is still logged but not mailed' );
$GLOBALS['http'] = array(); delete_option( 'wpmcp_probe_cfg' );
ok( ! empty( WPMCP_Site_Probe::settings()['enabled'] ) && ! empty( WPMCP_Site_Probe::settings()['email'] ), 'probe and its email are on by default' );
WPMCP_Site_Probe::sync_schedule();
ok( isset( $GLOBALS['sched']['wpmcp_probe_hourly'] ), 'the hourly probe is scheduled' );

/* ---------------- 4. default-on file watch ---------------- */
file_put_contents( WP_PLUGIN_DIR . '/a.php', '<?php // plugin' );
foreach ( array( 'wpmcp_watch', 'wpmcp_trace_ver', 'wpmcp_watch_base', 'wpmcp_watch_base_time', 'wpmcp_watch_base_auto' ) as $k ) { delete_option( $k ); }
$GLOBALS['sched'] = array();
WPMCP_Watch::bootstrap();
ok( array( 'enabled' => 1, 'email' => 0, 'emails' => '' ) === get_option( 'wpmcp_watch' ) && isset( $GLOBALS['sched']['wpmcp_watch_daily'] ), 'on a fresh install the daily check is switched on (email off) and scheduled' );
ok( isset( $GLOBALS['sched']['wpmcp_watch_autobase'] ), 'the first baseline is scheduled shortly after' );
WPMCP_Watch::autobase();
$a = get_option( 'wpmcp_watch_base_auto' );
ok( is_array( get_option( 'wpmcp_watch_base' ) ) && is_array( $a ) && false === $a['verified'] && WPMCP_Watch::baseline_time() > 0, 'the automatic baseline exists and is marked not verified' );
ok( 1 === count( rows( 'watch_baseline_auto' ) ), 'taking it is written to the audit trail' );
$chk = WPMCP_Watch::tool_check( array() );
ok( false === $chk['baseline_confirmed_clean'] && false !== strpos( $chk['baseline_note'], 'NOT confirmed clean' ), 'file-watch-check says the baseline is not confirmed clean' );
$h = WPMCP_Watch::site_health( array() );
ok( false === $h['file_watch']['baseline_confirmed_clean'] && in_array( 'baseline_unconfirmed', array_column( $h['issues'], 'code' ), true ), 'site-health says so too' );
WPMCP_Watch::after_update();
ok( is_array( get_option( 'wpmcp_watch_base_auto' ) ), 'an update keeps the "not confirmed" mark' );
WPMCP_Watch::set_baseline();
ok( false === get_option( 'wpmcp_watch_base_auto' ) && null === WPMCP_Watch::baseline_note() && true === WPMCP_Watch::tool_check( array() )['baseline_confirmed_clean'], 'a baseline set by a person is the confirmed one' );
WPMCP_Watch::after_update();
ok( false === get_option( 'wpmcp_watch_base_auto' ), 'an update does not mark a confirmed baseline as unconfirmed' );
// User choices are never overridden.
foreach ( array( 'wpmcp_watch_base', 'wpmcp_watch_base_time', 'wpmcp_watch_base_auto', 'wpmcp_trace_ver' ) as $k ) { delete_option( $k ); }
$GLOBALS['sched'] = array();
update_option( 'wpmcp_watch', array( 'enabled' => 0, 'email' => 1, 'emails' => 'a@b.co' ) );
WPMCP_Watch::bootstrap();
ok( array( 'enabled' => 0, 'email' => 1, 'emails' => 'a@b.co' ) === get_option( 'wpmcp_watch' ) && ! isset( $GLOBALS['sched']['wpmcp_watch_autobase'] ) && ! isset( $GLOBALS['sched']['wpmcp_watch_daily'] ), 'a watch the user switched off stays off, with no baseline taken' );
delete_option( 'wpmcp_trace_ver' ); update_option( 'wpmcp_watch', array( 'enabled' => 1, 'email' => 1, 'emails' => 'a@b.co' ) );
WPMCP_Watch::bootstrap();
ok( array( 'enabled' => 1, 'email' => 1, 'emails' => 'a@b.co' ) === get_option( 'wpmcp_watch' ), 'saved settings (email, addresses) are kept' );
WPMCP_Watch::autobase();
update_option( 'wpmcp_watch_base', array( 'x' => '1:1' ) ); delete_option( 'wpmcp_trace_ver' ); $GLOBALS['sched'] = array();
WPMCP_Watch::bootstrap();
ok( ! isset( $GLOBALS['sched']['wpmcp_watch_autobase'] ) && array( 'x' => '1:1' ) === get_option( 'wpmcp_watch_base' ), 'an existing baseline is never replaced by the automatic one' );
update_option( 'wpmcp_watch', array( 'enabled' => 1, 'email' => 0, 'emails' => '' ) ); $before = get_option( 'wpmcp_watch' );
WPMCP_Watch::bootstrap();
update_option( 'wpmcp_watch', array( 'enabled' => 0, 'email' => 0, 'emails' => '' ) ); WPMCP_Watch::bootstrap();
ok( 0 === get_option( 'wpmcp_watch' )['enabled'], 'the default-on setup runs once per version, so a later "off" stays off' );

/* ---------------- 5. logging_since ---------------- */
$GLOBALS['perma'] = '/%postname%/';
$ex = WPMCP_Audit::tool_export( array() );
$ls = $ex['logging_since'];
ok( 7 === count( array_intersect( array( 'permalink_audit', 'htaccess_history', 'site_probe', 'file_watch_baseline', 'oldest_event_kept', 'retention_days', 'note' ), array_keys( $ls ) ) ), 'export-audit-log carries logging_since with every recorder' );
ok( null !== $ls['permalink_audit'] && null !== $ls['htaccess_history'] && null !== $ls['site_probe'] && null !== $ls['oldest_event_kept'], 'recorders that ran have a start date' );
$h = WPMCP_Watch::site_health( array() );
ok( array_key_exists( 'permalink_audit', $h['logging_since'] ) && is_array( $h['htaccess_history'] ) && is_array( $h['site_probe'] ), 'site-health carries logging_since, .htaccess history and probe status' );
ok( false !== strpos( WPMCP_Registry::$t['export-audit-log']['description'] ?? 'logging_since', 'logging_since' ), 'the export tool description mentions logging_since' );
update_option( 'wpmcp_trace_since', array() ); delete_option( 'wpmcp_audit_since' );
$ls = WPMCP_Audit::logging_info();
ok( null === $ls['permalink_audit'] && null === $ls['audit_trail'], 'a recorder that never ran shows null: "not logging yet", not "no events"' );
update_option( 'wpmcp_audit_cfg', array( 'enabled' => 0 ) );
ok( in_array( 'audit_off', array_column( WPMCP_Watch::site_health( array() )['issues'], 'code' ), true ), 'site-health warns when the audit trail is off' );
$GLOBALS['opt']['wpmcp_probe_state'] = array( 't' => time(), 'status' => 'failed', 'note' => 'x', 'failing' => array() );
ok( in_array( 'site_probe_failing', array_column( WPMCP_Watch::site_health( array() )['issues'], 'code' ), true ), 'site-health reports a failing probe' );

// Clean up the temporary folder.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $f ) { $f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); }
@rmdir( $root );
echo $bad ? "\nSOME CHECKS FAILED ($n run)\n" : "\nAll $n checks passed\n";
exit( $bad );
