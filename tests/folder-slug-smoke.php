<?php
// php tests/folder-slug-smoke.php : theme / plugin folder names keep their letter case (v1.42.1).
define( 'ABSPATH', '/x/' );
class WP_Error { function __construct($c='',$m=''){} }
require __DIR__ . '/../includes/class-helpers.php';
$f = 0; function t( $c, $n ) { global $f; echo ( $c ? 'ok   ' : 'FAIL ' ) . $n . "\n"; if ( ! $c ) { $f++; } }
$s = array( 'Lureen', 'twentytwentyfive', 'Flatsome-Child', 'my_theme.2', '../Lureen', 'a/b\\c', ' Lureen ', '', '..', 'Lureen<script>' );
$e = array( 'Lureen', 'twentytwentyfive', 'Flatsome-Child', 'my_theme.2', 'Lureen', 'abc', 'Lureen', '', '', 'Lureenscript' );
foreach ( $s as $i => $v ) { t( WPMCP_Helpers::folder_slug( $v ) === $e[ $i ], 'folder_slug(' . json_encode( $v ) . ')' ); }
t( WPMCP_Helpers::folder_slug( null ) === '', 'null' );
echo $f ? "\n$f FAILED\n" : "\nall passed\n"; exit( $f ? 1 : 0 );
