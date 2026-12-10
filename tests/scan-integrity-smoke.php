<?php
// Stub-based smoke test for the scanner and integrity fixes (items 6-10): php tests/scan-integrity-smoke.php
$tmp = sys_get_temp_dir() . '/wpmcp-scan-' . getmypid();
define( 'ABSPATH', $tmp . '/' );
define( 'WP_CONTENT_DIR', $tmp . '/wp-content' );
define( 'WP_PLUGIN_DIR', $tmp . '/wp-content/plugins' );
define( 'WPMU_PLUGIN_DIR', $tmp . '/wp-content/mu-plugins' );
define( 'WPMCP_DIR', $tmp . '/wp-content/plugins/wp-mcp-tools/' );
define( 'WPMCP_VERSION', '1.35.6' );
define( 'DAY_IN_SECONDS', 86400 ); define( 'HOUR_IN_SECONDS', 3600 ); define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['opt'] = array(); $GLOBALS['http'] = array(); $GLOBALS['http_calls'] = 0; $GLOBALS['wp_version'] = '7.2';
class WP_Error { public $c; function __construct( $c = '' ) { $this->c = $c; } }
class FakeTheme { public $s; function __construct( $s ) { $this->s = $s; } function get_stylesheet_directory() { return WP_CONTENT_DIR . '/themes/' . $this->s; } }
class WPMCP_Registry { public static function add( $g, $s, $d ) {} public static function add_group( $g, $d ) {} }
class WPMCP_Admin { public static function url( $t ) { return 'http://x/' . $t; } }
class WPMCP_Helpers { public static function error( $c, $m, $s = 400 ) { return new WP_Error( $c ); } public static function s_bool( $d ) { return array(); } public static function s_int( $d ) { return array(); } public static function s_list( $d ) { return array(); } public static function s_str( $d ) { return array(); } }
class WPMCP_Updater {
	public static function public_key(): string { return $GLOBALS['pem'] ?? ''; }
	public static function verify_file( string $path, string $sig, string $pem ): bool { $k = openssl_pkey_get_public( $pem ); return 1 === openssl_verify( file_get_contents( $path ), base64_decode( $sig ), $k, OPENSSL_ALGO_SHA256 ); }
}
function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opt'][ $k ] ); }
function add_action() {} function is_admin() { return false; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_remote_get( $url, $a = array() ) { ++$GLOBALS['http_calls']; $next = array_shift( $GLOBALS['http'] ); return $next ?? new WP_Error( 'offline' ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function get_locale() { return 'en_GB'; }
function get_plugins() { return $GLOBALS['plugins'] ?? array(); }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', $s ); }
function wp_get_upload_dir() { return array( 'basedir' => WP_CONTENT_DIR . '/uploads' ); }
function get_stylesheet() { return 'flatsome'; } function get_template() { return 'flatsome'; }
function wp_get_themes() { $o = array(); foreach ( glob( WP_CONTENT_DIR . '/themes/*', GLOB_ONLYDIR ) as $d ) { $o[ basename( $d ) ] = new FakeTheme( basename( $d ) ); } return $o; }
function get_users( $a ) { return array(); }
function get_theme_root() { return WP_CONTENT_DIR . '/themes'; }

$bad = 0; $n = 0;
function ok( $c, $m ) { global $bad, $n; ++$n; echo ( $c ? 'ok   ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $bad = 1; } }
function put( $rel, $body, $time = null ) { $f = ABSPATH . $rel; @mkdir( dirname( $f ), 0777, true ); file_put_contents( $f, $body ); if ( $time ) { touch( $f, $time ); } return $f; }

// The class is loaded from inside the fake plugin folder, so "its own file" is one of the scanned files.
$plugin_dir = WPMCP_DIR;
@mkdir( $plugin_dir . 'includes/abilities', 0777, true );
copy( __DIR__ . '/../includes/abilities/class-integrity.php', $plugin_dir . 'includes/abilities/class-integrity.php' );
define( 'WPMCP_TEST_INTEGRITY', $plugin_dir . 'includes/abilities/class-integrity.php' );
require WPMCP_TEST_INTEGRITY;
touch( WPMCP_TEST_INTEGRITY, time() - 40 * 86400 );
require __DIR__ . '/../includes/class-watch.php';

/* ================= Item 6: preg_e_modifier false positives ================= */
$rank_math = <<<'PHP'
<?php
$content = preg_replace( '/\s+/', ' ', $content );
$doc = 'https://rankmath.com/kb/example';
$title = preg_replace( '/<(\/?)(h[1-6])[^>]*>/i', '', $title ); $link = "/wp-admin/page/else";
PHP;
$flatsome = <<<'PHP'
<?php
$text = preg_replace( '/\[\/?(.*?)\]/', '', $text );
wp_enqueue_style( 'flatsome', get_template_directory_uri() . '/assets/css/flatsome.css' ); $x = 'assets/js/theme';
$s = preg_replace( "/(\d+)px/", '$1', $s ); $p = 'wp/tree';
PHP;
foreach ( array( 'Rank Math' => $rank_math, 'Flatsome' => $flatsome ) as $name => $src ) {
	$hits = array_column( WPMCP_Integrity::scan_source( $src ), 'pattern' );
	ok( ! in_array( 'preg_e_modifier', $hits, true ), "{$name}-style code is not flagged as preg_e_modifier" );
}
ok( null !== WPMCP_Integrity::find_preg_e( "<?php preg_replace('/x/e', 'strtoupper(\"\\\\1\")', \$s);" ), 'a real /e modifier is still found' );
ok( null !== WPMCP_Integrity::find_preg_e( '<?php preg_replace("/x/ies", "a", $s);' ) && null !== WPMCP_Integrity::find_preg_e( "<?php preg_replace('#x#e', 'a', \$s);" ) && null !== WPMCP_Integrity::find_preg_e( "<?php preg_replace('{x}e', 'a', \$s);" ), 'real /e found with other flags and delimiters' );
ok( null === WPMCP_Integrity::find_preg_e( "<?php preg_replace('/x/i', 'a', \$s); 'name/e'; preg_replace('/a/', 'b/e', \$s);" ), 'an e in the replacement or in later strings does not count' );
$line = WPMCP_Integrity::find_preg_e( "<?php\n\n\$a = 1;\npreg_replace('/x/e', 'a', \$s);" );
ok( 4 === $line['line'], 'line number of the finding' );
$sig_src = (string) file_get_contents( __DIR__ . '/../includes/abilities/class-integrity.php' );
ok( in_array( 'webshell_name', array_column( WPMCP_Integrity::scan_source( $sig_src ), 'pattern' ), true ), 'the signature list itself would match a webshell pattern (hence the exclusion)' );

/* ================= Item 6: .htaccess classification ================= */
$cls = static function ( $t ) { return WPMCP_Integrity::classify_htaccess( $t )['verdict']; };
ok( 'blocks_php' === $cls( "# BEGIN\nphp_flag engine off\n" ), 'php_flag engine off blocks PHP (benign)' );
ok( 'blocks_php' === $cls( "<FilesMatch \"\\.(php|phtml)$\">\nRequire all denied\n</FilesMatch>\n" ), 'FilesMatch .php + Require all denied blocks PHP' );
ok( 'blocks_php' === $cls( "<FilesMatch \"\\.php$\">\nOrder allow,deny\nDeny from all\n</FilesMatch>" ), 'FilesMatch .php + Deny from all blocks PHP' );
ok( 'blocks_php' === $cls( "AddHandler cgi-script .php .phtml\nOptions -ExecCGI\n" ), 'cgi-script + -ExecCGI blocks PHP' );
ok( 'blocks_php' === $cls( "SetHandler None\n" ), 'SetHandler None blocks PHP' );
$bad1 = WPMCP_Integrity::classify_htaccess( "AddHandler application/x-httpd-php .jpg\n" );
ok( 'suspicious' === $bad1['verdict'] && 'AddHandler application/x-httpd-php .jpg' === $bad1['lines'][0], 'AddHandler to PHP is suspicious and the line is quoted' );
ok( 'suspicious' === $cls( "SetHandler application/x-httpd-php\n" ), 'SetHandler to PHP is suspicious' );
ok( 'suspicious' === $cls( "php_value auto_prepend_file /tmp/x.php\n" ), 'php_value auto_prepend_file is suspicious' );
ok( 'suspicious' === $cls( "AddType application/x-httpd-php .png\n" ), 'AddType x-httpd-php is suspicious' );
ok( 'suspicious' === $cls( "php_flag engine off\nAddHandler application/x-httpd-php .jpg\n" ), 'blocking and forcing together: suspicious wins' );
ok( 'neutral' === $cls( "RewriteEngine On\n# AddHandler application/x-httpd-php .jpg\n" ), 'plain rewrite rules and comments are neutral' );

/* ================= Item 6 / 8: full scan on a fake site ================= */
$now = time();
put( 'wp-load.php', "<?php // core\n" ); put( 'index.php', "<?php // core\n" ); put( 'wp-config.php', "<?php\n" );
put( 'evil-root.php', "<?php echo 1;\n" );
// Plugins: akismet updated as a whole (same time), rank-math has one lone recent file among old ones.
for ( $i = 1; $i <= 8; ++$i ) { put( "wp-content/plugins/akismet/inc/f{$i}.php", "<?php // f{$i}\n", $now - 300 + $i ); }
put( 'wp-content/plugins/akismet/akismet.php', "<?php // main\n", $now - 280 );
put( 'wp-content/plugins/rank-math/rank-math.php', $rank_math, $now - 40 * 86400 );
for ( $i = 1; $i <= 20; ++$i ) { put( "wp-content/plugins/rank-math/inc/g{$i}.php", "<?php // g\n", $now - 40 * 86400 ); }
put( 'wp-content/plugins/rank-math/inc/dropped.php', "<?php // new\n", $now - 60 );
// Active theme (flatsome) has eval: not an "inactive theme" finding.
put( 'wp-content/themes/flatsome/functions.php', $flatsome . "\n// eval( \$x );\n", $now - 40 * 86400 );
put( 'wp-content/themes/flatsome/inc/dyn.php', "<?php eval( base64_decode( \$x ) );\n", $now - 40 * 86400 );
// Inactive themes.
put( 'wp-content/themes/ipsum/functions.php', "<?php require get_theme_file_path( 'inc/abilities.php' );\n", $now - 40 * 86400 );
put( 'wp-content/themes/ipsum/inc/abilities.php', "<?php\nwp_register_ability( 'ipsum/run', array( 'execute_callback' => 'x', 'permission_callback' => '__return_true' ) );\nadd_action( 'wp_ajax_nopriv_ipsum', 'f' );\n\$d = base64_decode( \$_REQUEST['d'] ); eval( \$d );\n", $now - 40 * 86400 );
put( 'wp-content/themes/ipsum/inc/rest.php', "<?php\nregister_rest_route( 'a/v1', '/b', array( 'callback' => 'cb' ) );\n", $now - 40 * 86400 );
put( 'wp-content/themes/clean/functions.php', "<?php\nadd_action( 'init', 'f' );\nregister_rest_route( 'a/v1', '/ok', array( 'callback' => 'cb', 'permission_callback' => function () { return current_user_can( 'edit_posts' ); } ) );\n", $now - 40 * 86400 );
put( 'wp-content/themes/ajaxok/functions.php', "<?php\nadd_action( 'wp_ajax_save', function () { check_ajax_referer( 'x' ); if ( ! current_user_can( 'edit_posts' ) ) { wp_die(); } } );\n", $now - 40 * 86400 );
// Uploads.
put( 'wp-content/uploads/2024/blocker/.htaccess', "php_flag engine off\n", $now - 40 * 86400 );
put( 'wp-content/uploads/2024/evil/.htaccess', "# x\nAddHandler application/x-httpd-php .jpg\n", $now - 40 * 86400 );
put( 'wp-content/uploads/2024/evil/a.jpg', "<?php echo 1;", $now - 40 * 86400 );
put( 'wp-content/uploads/2024/shell.php', "<?php echo 2;\n", $now - 40 * 86400 );
put( 'wp-content/uploads/index.php', "<?php // Silence is golden.\n", $now - 40 * 86400 );
// A copy of the signature file outside the plugin is a real finding.
put( 'wp-content/plugins/copycat/sig-copy.php', $sig_src, $now - 40 * 86400 );

$r = WPMCP_Integrity::scan_suspicious( array( 'days' => 7, 'max_files' => 20000 ) );
$types = array(); foreach ( $r['findings'] as $f ) { $types[ $f['type'] ][] = $f; }
$where = static function ( $t ) use ( $types ) { return array_column( $types[ $t ] ?? array(), 'where' ); };
ok( empty( $types['pattern:preg_e_modifier'] ), 'scan: no preg_e_modifier for Rank Math / Flatsome code' );
ok( $r['excluded_self_signature_file'] && ! array_filter( $r['findings'], static function ( $f ) { return false !== strpos( $f['where'], 'wp-mcp-tools/includes/abilities/class-integrity.php' ); } ), 'scan: the plugin does not flag its own signature list (c99shell)' );
ok( (bool) array_filter( $where( 'pattern:webshell_name' ), static function ( $w ) { return 0 === strpos( $w, 'wp-content/plugins/copycat/sig-copy.php:' ); } ), 'scan: a copy of the signature text elsewhere is still found' );
ok( 1 === count( $types['htaccess_blocks_php'] ?? array() ) && 'info' === $types['htaccess_blocks_php'][0]['severity'] && false !== strpos( $types['htaccess_blocks_php'][0]['detail'], 'php_flag engine off' ), 'scan: .htaccess that blocks PHP is benign (info) with the line quoted' );
ok( 1 === count( $types['htaccess_php_handler'] ?? array() ) && 'high' === $types['htaccess_php_handler'][0]['severity'] && false !== strpos( $types['htaccess_php_handler'][0]['detail'], 'AddHandler application/x-httpd-php .jpg' ), 'scan: .htaccess that forces PHP is high, the line is quoted' );
ok( in_array( 'wp-content/uploads/2024/shell.php', $where( 'php_in_uploads' ), true ) && ! in_array( 'wp-content/uploads/index.php', $where( 'php_in_uploads' ), true ), 'scan: PHP in uploads found, "silence is golden" index ignored' );
ok( array( 'evil-root.php' ) === $where( 'unknown_root_php' ), 'scan: unknown PHP in the root found, core file names are not (offline fallback list)' );
$inact = array_column( $types['inactive_theme_code'] ?? array(), 'detail', 'where' );
ok( isset( $inact['wp-content/themes/ipsum/inc/abilities.php'] ) && false !== strpos( $inact['wp-content/themes/ipsum/inc/abilities.php'], 'ability_without_permission_check' ) && false !== strpos( $inact['wp-content/themes/ipsum/inc/abilities.php'], 'unauthenticated_ajax_action' ) && false !== strpos( $inact['wp-content/themes/ipsum/inc/abilities.php'], 'eval' ) && false !== strpos( $inact['wp-content/themes/ipsum/inc/abilities.php'], 'base64_decode' ) && false !== strpos( $inact['wp-content/themes/ipsum/inc/abilities.php'], '$_REQUEST' ), 'scan: inactive theme file with ability, AJAX, eval, base64_decode, $_REQUEST is reported' );
ok( isset( $inact['wp-content/themes/ipsum/inc/rest.php'] ) && false !== strpos( $inact['wp-content/themes/ipsum/inc/rest.php'], 'rest_route_without_permission_check' ), 'scan: REST route without permission_callback in an inactive theme' );
ok( ! isset( $inact['wp-content/themes/clean/functions.php'] ) && ! isset( $inact['wp-content/themes/ajaxok/functions.php'] ) && ! isset( $inact['wp-content/themes/ipsum/functions.php'] ), 'scan: protected routes / AJAX and plain files are not reported' );
ok( ! array_filter( array_keys( $inact ), static function ( $w ) { return false !== strpos( $w, 'themes/flatsome' ); } ), 'scan: the active theme is not scanned as inactive' );

/* ================= Item 8: grouping ================= */
$groups = array_column( $r['recently_modified_code'], null, 'dir' );
ok( isset( $groups['wp-content/plugins/akismet'] ) && 9 === $groups['wp-content/plugins/akismet']['file_count'] && true === $groups['wp-content/plugins/akismet']['whole_directory'], 'recent code is grouped by plugin; a whole-directory change looks like an update' );
$ak = $groups['wp-content/plugins/akismet'];
ok( isset( $ak['mtime_min'], $ak['mtime_max'], $ak['sample_files'] ) && count( $ak['sample_files'] ) <= 5 && ! isset( $ak['files'] ), 'group has dir, file_count, mtime_min/max, sample_files (no full list by default)' );
ok( isset( $groups['wp-content/plugins/rank-math'] ) && 1 === $groups['wp-content/plugins/rank-math']['file_count'] && false === $groups['wp-content/plugins/rank-math']['whole_directory'] && 'wp-content/plugins/rank-math/inc/dropped.php' === $groups['wp-content/plugins/rank-math']['sample_files'][0]['path'], 'a lone new file among old ones is not an update' );
ok( 10 === $r['recently_modified_total'], 'total of recent files reported' );
$rd = WPMCP_Integrity::scan_suspicious( array( 'days' => 7, 'detail' => true ) );
$gd = array_column( $rd['recently_modified_code'], null, 'dir' );
ok( 9 === count( $gd['wp-content/plugins/akismet']['files'] ) && isset( $gd['wp-content/plugins/akismet']['files'][0]['mtime'], $gd['wp-content/plugins/akismet']['files'][0]['size'] ), 'detail=true returns every file with mtime and size' );
ok( 'wp-content/plugins/foo' === WPMCP_Integrity::group_dir( 'wp-content/plugins/foo/inc/a.php' ) && 'wp-content/themes/t' === WPMCP_Integrity::group_dir( 'wp-content/themes/t/functions.php' ) && 'wp-content/uploads/2024/05' === WPMCP_Integrity::group_dir( 'wp-content/uploads/2024/05/a.php' ) && '' === WPMCP_Integrity::group_dir( 'wp-load.php' ), 'group_dir' );

/* ================= Item 7: core checksums offline / cache ================= */
unlink( ABSPATH . 'evil-root.php' );
$GLOBALS['plugins'] = array();
put( 'wp-includes/version.php', "<?php \$wp_version = '7.2';\n" );
put( 'wp-admin/index.php', "<?php // admin\n" );
$sums = array( 'wp-includes/version.php' => md5_file( ABSPATH . 'wp-includes/version.php' ), 'wp-admin/index.php' => md5_file( ABSPATH . 'wp-admin/index.php' ), 'wp-load.php' => md5_file( ABSPATH . 'wp-load.php' ), 'index.php' => md5_file( ABSPATH . 'index.php' ) );
$ok_resp  = static function ( $s ) { return array( 'code' => 200, 'body' => json_encode( array( 'checksums' => $s ) ) ); };
$check    = static function () { $x = WPMCP_Integrity::check_integrity( array( 'core' => true, 'plugins' => array( 'none-such' ) ) ); return $x; };

$GLOBALS['http'] = array(); $GLOBALS['http_calls'] = 0;
$c = $check()['core'];
ok( 'unverified' === $c['status'] && 'offline' === $c['reason'] && null === $c['ok'] && ! empty( $c['note'] ), 'offline, no cache: core.status=unverified, reason=offline' );
ok( 2 === $GLOBALS['http_calls'], 'offline: retried once (' . $GLOBALS['http_calls'] . ' requests)' );
$GLOBALS['http'] = array( array( 'code' => 502, 'body' => '' ), array( 'code' => 503, 'body' => '' ) );
$c = $check()['core'];
ok( 'unverified' === $c['status'] && 'http_error' === $c['reason'], 'HTTP error: reason=http_error' );
$GLOBALS['http'] = array( array( 'code' => 200, 'body' => '{"checksums":false}' ), array( 'code' => 200, 'body' => '{"checksums":false}' ) );
$c = $check()['core'];
ok( 'unverified' === $c['status'] && 'no_published_checksums' === $c['reason'], 'nothing published: reason=no_published_checksums' );
$GLOBALS['http'] = array( array( 'code' => 200, 'body' => '{"checksums":false}' ), $ok_resp( $sums ) );
$c = $check()['core'];
ok( 'ok' === $c['status'] && true === $c['ok'], 'locale without checksums falls back to en_US' );
// Now the saved copy exists. Tamper with wp-load.php and go offline.
put( 'wp-load.php', "<?php // changed by someone\n" );
$GLOBALS['http'] = array(); $GLOBALS['http_calls'] = 0;
$full = $check();
$c = $full['core'];
ok( 'modified' === $c['status'] && false === $c['ok'] && in_array( 'wp-load.php', $c['modified'], true ), 'offline with a saved copy: still compares, lists the modified core file' );
ok( false !== strpos( $c['checksums'], 'saved copy' ) && 'modified' === $full['summary']['core_status'], 'it says the saved copy was used' );
$GLOBALS['wp_version'] = '7.3';
$c = $check()['core'];
ok( 'unverified' === $c['status'], 'a saved copy of another version is never used' );
$GLOBALS['wp_version'] = '7.2';
put( 'wp-load.php', "<?php // core\n" );
put( 'wp-includes/evil.php', "<?php\n" );
$GLOBALS['http'] = array( new WP_Error( 'timeout' ), $ok_resp( $sums ) );
$c = $check()['core'];
ok( 'modified' === $c['status'] && array( 'wp-includes/evil.php' ) === $c['unknown'], 'one failed attempt is retried and succeeds; unknown core file listed' );
unlink( ABSPATH . 'wp-includes/evil.php' );

/* ================= Item 10: self integrity ================= */
$GLOBALS['plugins'] = array( 'wp-mcp-tools/wp-mcp-tools.php' => array( 'Version' => WPMCP_VERSION ) );
put( 'wp-content/plugins/wp-mcp-tools/wp-mcp-tools.php', "<?php // main\n" );
put( 'wp-content/plugins/wp-mcp-tools/includes/helper.php', "<?php // helper\n" );
$res = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $res, $priv ); $GLOBALS['pem'] = openssl_pkey_get_details( $res )['key'];
$build = static function ( $sign = true ) use ( $priv ) {
	$files = array(); $dir = rtrim( WPMCP_DIR, '/' );
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) { $rel = ltrim( substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $dir ) ), '/' ); if ( ! in_array( $rel, array( 'checksums.json', 'checksums.json.sig' ), true ) ) { $files[ $rel ] = hash_file( 'sha256', $f->getPathname() ); } }
	ksort( $files );
	file_put_contents( $dir . '/checksums.json', json_encode( array( 'plugin' => 'wp-mcp-tools', 'version' => WPMCP_VERSION, 'algorithm' => 'sha256', 'files' => $files ), JSON_PRETTY_PRINT ) );
	@unlink( $dir . '/checksums.json.sig' );
	if ( $sign ) { openssl_sign( file_get_contents( $dir . '/checksums.json' ), $sig, $priv, OPENSSL_ALGO_SHA256 ); file_put_contents( $dir . '/checksums.json.sig', base64_encode( $sig ) ); }
};
$self = static function () { $o = WPMCP_Integrity::check_integrity( array( 'core' => false, 'plugins' => array( 'wp-mcp-tools' ) ) ); return array( $o['plugins'][0] ?? array(), $o['summary'] ); };
$build();
list( $s, $sum ) = $self();
ok( 'verified' === $s['status'] && 'valid' === $s['signature'] && 'verified' === $sum['self_status'], 'self: untouched release is "verified" with a valid signature' );
file_put_contents( WPMCP_DIR . 'includes/helper.php', "<?php // helper\nsystem( \$_GET['c'] );\n" );
list( $s, $sum ) = $self();
ok( 'modified' === $s['status'] && array( 'includes/helper.php' ) === $s['modified'] && 1 === $sum['plugins_modified'], 'self: an edited file is "modified"' );
$build();
file_put_contents( WPMCP_DIR . 'includes/extra.php', "<?php\n" );
list( $s ) = $self();
ok( 'modified' === $s['status'] && array( 'includes/extra.php' ) === $s['unknown'], 'self: an added file is listed as unknown' );
unlink( WPMCP_DIR . 'includes/extra.php' ); unlink( WPMCP_DIR . 'includes/helper.php' );
list( $s ) = $self();
ok( 'modified' === $s['status'] && array( 'includes/helper.php' ) === $s['missing'], 'self: a missing file is listed' );
file_put_contents( WPMCP_DIR . 'includes/helper.php', "<?php // helper\n" ); $build();
$j = json_decode( file_get_contents( WPMCP_DIR . 'checksums.json' ), true ); $j['files']['includes/helper.php'] = str_repeat( '0', 64 );
file_put_contents( WPMCP_DIR . 'checksums.json', json_encode( $j ) );
list( $s ) = $self();
ok( 'modified' === $s['status'] && 'invalid' === $s['signature'], 'self: a doctored checksums.json fails the signature check' );
$build( false );
list( $s ) = $self();
ok( 'unverifiable' === $s['status'] && 'missing' === $s['signature'], 'self: checksums.json without a signature is not trusted' );
unlink( WPMCP_DIR . 'checksums.json' );
list( $s ) = $self();
ok( 'unverifiable' === $s['status'] && ! empty( $s['note'] ), 'self: no checksums.json (dev copy) is unverifiable, not an error' );
$GLOBALS['pem'] = ''; $build( false );
list( $s ) = $self();
ok( 'verified' === $s['status'] && 'not_applicable' === $s['signature'], 'self: without a bundled public key the list alone is compared' );
$GLOBALS['pem'] = openssl_pkey_get_details( $res )['key'];

/* ================= Item 9: file watch ================= */
$GLOBALS['opt'] = array();
exec( 'rm -rf ' . escapeshellarg( $tmp . '/wp-content/plugins' ) . ' ' . escapeshellarg( $tmp . '/wp-content/themes' ) . ' ' . escapeshellarg( $tmp . '/wp-content/uploads' ) );
$t0 = $now - 5000;
for ( $i = 1; $i <= 6; ++$i ) { put( "wp-content/plugins/foo/f{$i}.php", "<?php // f{$i}\n", $t0 ); }
put( 'wp-content/plugins/bar/b.php', "<?php // b\n", $t0 );
$n_base = WPMCP_Watch::set_baseline();
$base = get_option( WPMCP_Watch::BASE );
ok( $n_base > 0 && preg_match( '/^\d+:\d+:[0-9a-f]{64}$/', $base['wp-content/plugins/foo/f1.php'] ), 'baseline keeps size, mtime and sha256 per file' );
$old_hash = hash( 'sha256', "<?php // f1\n" );
ok( explode( ':', $base['wp-content/plugins/foo/f1.php'] )[2] === $old_hash, 'baseline sha256 is the real hash' );
put( 'wp-content/plugins/foo/f1.php', "<?php // f1 changed!\n", $now - 30 );
put( 'wp-content/plugins/foo/new1.php', "<?php // n1\n", $now - 20 ); put( 'wp-content/plugins/foo/new2.php', "<?php // n2\n", $now - 20 ); put( 'wp-content/plugins/foo/new3.php', "<?php // n3\n", $now - 20 );
unlink( ABSPATH . 'wp-content/plugins/bar/b.php' );
$c = WPMCP_Watch::tool_check( array() );
ok( array( 'wp-content/plugins/foo/f1.php' ) === $c['modified'] && 3 === count( $c['added'] ) && array( 'wp-content/plugins/bar/b.php' ) === $c['removed'], 'check: added / modified / removed lists keep their old shape' );
ok( isset( $c['baseline'], $c['t'] ) && false !== strpos( $c['baseline'], 'T' ) && false !== strpos( $c['t'], 'T' ), 'check reports the baseline time and the check time' );
$gm = $c['groups']['modified'][0]; $f1 = $gm['sample_files'][0];
ok( 'wp-content/plugins/foo' === $gm['dir'] && 1 === $gm['file_count'] && $f1['sha256'] === hash( 'sha256', "<?php // f1 changed!\n" ) && $f1['baseline_sha256'] === $old_hash, 'modified file: current and baseline sha256' );
ok( isset( $f1['size'], $f1['mtime'], $f1['baseline_size'], $f1['baseline_mtime'] ), 'modified file: size and mtime (now and baseline)' );
$ga = $c['groups']['added'][0];
ok( 3 === $ga['file_count'] && isset( $ga['mtime_min'], $ga['mtime_max'] ) && 64 === strlen( $ga['sample_files'][0]['sha256'] ) && isset( $ga['sample_files'][0]['size'], $ga['sample_files'][0]['mtime'] ) && ! isset( $ga['files'] ), 'added files: grouped by directory with sha256, size, mtime' );
ok( 'wp-content/plugins/foo' === $ga['dir'] && false === $ga['whole_directory'], 'three new files among six old ones are not a whole-directory change' );
$gr = $c['groups']['removed'][0];
ok( 'wp-content/plugins/bar' === $gr['dir'] && 64 === strlen( $gr['sample_files'][0]['baseline_sha256'] ), 'removed file: baseline sha256 and size kept' );
$cd = WPMCP_Watch::tool_check( array( 'detail' => true ) );
ok( 3 === count( $cd['groups']['added'][0]['files'] ), 'detail=true lists every changed file' );
// An older baseline (size:mtime only) still works.
$legacy = array(); foreach ( $base as $p => $sig ) { $legacy[ $p ] = implode( ':', array_slice( explode( ':', $sig ), 0, 2 ) ); }
update_option( WPMCP_Watch::BASE, $legacy );
$c2 = WPMCP_Watch::tool_check( array() );
ok( array( 'wp-content/plugins/foo/f1.php' ) === $c2['modified'] && null === $c2['groups']['modified'][0]['sample_files'][0]['baseline_sha256'], 'old baselines (no hash) still compare; baseline_sha256 is null' );
update_option( WPMCP_Watch::BASE, $base );
// Unchanged files must not show up just because the baseline carries a hash.
WPMCP_Watch::set_baseline();
$c3 = WPMCP_Watch::tool_check( array() );
ok( 0 === $c3['total'], 'fresh baseline: no changes' );

exec( 'rm -rf ' . escapeshellarg( $tmp ) );
echo $bad ? "\nSOME CHECKS FAILED\n" : "\nAll {$n} checks passed\n";
exit( $bad );
