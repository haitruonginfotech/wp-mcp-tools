<?php
// php tests/backup-compress-smoke.php : backups are stored compressed, old plain ones still restore (v1.42.3).
define( 'ABSPATH', '/x/' );
$tmp = sys_get_temp_dir() . '/wpmcp-bk-' . getmypid(); mkdir( $tmp . '/themes/Lureen', 0777, true );
define( 'WP_CONTENT_DIR', $tmp );
class WP_Error { function __construct($c='',$m=''){} }
function wp_normalize_path($p){return str_replace('\\','/',$p);}
function wp_mkdir_p($d){return is_dir($d)||mkdir($d,0777,true);}
function wp_delete_file($f){@unlink($f);}
require __DIR__ . '/../includes/class-helpers.php'; require __DIR__ . '/../includes/class-file-ops.php';
$f = 0; function t( $c, $n ) { global $f; echo ( $c ? 'ok   ' : 'FAIL ' ) . $n . "\n"; if ( ! $c ) { $f++; } }
$abs = $tmp . '/themes/Lureen/functions.php'; $src = "<?php\nadd_action('init','x');\n";
file_put_contents( $abs, $src );
$file = array( 'abs' => $abs, 'rel' => 'functions.php', 'slug' => 'Lureen' );
// an old plain backup made by an earlier version
$dir = WPMCP_File_Ops::backup_dir( '', 'Lureen' ); file_put_contents( $dir . '/functions.php.20260101-000000-aaaa.bak', "<?php // old\n" );
$id = WPMCP_File_Ops::backup( $file, '' );
$p = WPMCP_File_Ops::backup_path( '', $id );
$raw = file_get_contents( $p );
t( preg_match( '/\.bak$/', $id ) === 1, 'id still ends in .bak: ' . $id );
t( strpos( $raw, '<?php' ) === false && "\x1f\x8b" === substr( $raw, 0, 2 ), 'stored bytes are gzip, no PHP text' );
t( WPMCP_File_Ops::read_backup( $p ) === $src, 'read_backup returns the original' );
$old = $dir . '/functions.php.20260101-000000-aaaa.bak';
t( strpos( file_get_contents( $old ), '<?php' ) === false, 'older plain backup got compressed' );
t( WPMCP_File_Ops::read_backup( $old ) === "<?php // old\n", 'older backup still reads back' );
file_put_contents( $dir . '/functions.php.20260102-000000-bbbb.bak', 'plain text' ); // plain backup that was never compressed
t( WPMCP_File_Ops::read_backup( $dir . '/functions.php.20260102-000000-bbbb.bak' ) === 'plain text', 'plain backup reads' );
$list = WPMCP_File_Ops::list_backups( '', 'Lureen', 'functions.php' );
t( count( $list ) === 3 && $list[0]['path'] === 'functions.php', 'list_backups still sees all 3' );
$pr = WPMCP_File_Ops::parse_backup_id( $id );
t( is_array( $pr ) && $pr[0] === 'Lureen' && $pr[1] === 'functions.php', 'parse_backup_id' );
echo $f ? "\n$f FAILED\n" : "\nall passed\n"; exit( $f ? 1 : 0 );
