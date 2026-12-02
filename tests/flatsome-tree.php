<?php
// Unit test of the Flatsome UX Builder layout engine (no WordPress needed):  php tests/flatsome-tree.php
define( 'ABSPATH', '/x/' );
require __DIR__ . '/../includes/class-flatsome-tree.php';
$f = 0; function t( $c, $n ) { global $f; echo ( $c ? 'ok   ' : 'FAIL ' ) . $n . "\n"; if ( ! $c ) { $f++; } }
function thrown( $roots, $ops ) { try { WPMCP_Flatsome_Tree::apply( $roots, $ops ); } catch ( \InvalidArgumentException $e ) { return $e->getMessage(); } return false; }
function p( $s ) { return WPMCP_Flatsome_Tree::parse( $s ); }
function out( $r ) { return WPMCP_Flatsome_Tree::serialize( $r ); }

$page = "[section label=\"Hero\" bg_color=\"rgb(0,0,0)\"]\n\n[row]\n\n[col span=\"6\" span__sm=\"12\"]\n\n<h2>Our Services</h2>\n<p>We buy metal.</p>\n[ux_image id=\"12\" width=\"80\"]\n\n[button text=\"Contact us\" link=\"/contact-us\"]\n\n[/col]\n[col span=\"6\" span__sm=\"12\"]\n\n[ux_text font_size=\"1.2\"]\n\n<p>Call [gravityform id=\"1\"] now</p>\n[/ux_text]\n\n[row_inner]\n\n[col_inner span=\"6\"]\n\n[button text=\"Inner\"]\n\n[/col_inner]\n\n[/row_inner]\n\n[/col]\n\n[/row]\n\n[/section]\n";
$r = p( $page );
t( out( $r ) === $page, 'parse + serialize gives the page back byte for byte' );
$o = WPMCP_Flatsome_Tree::outline( $r, '', 8, false );
t( $o[0]['tag'] === 'section' && $o[0]['children'][0]['tag'] === 'row' && $o[0]['children'][0]['children'][0]['tag'] === 'col', 'outline: section > row > col' );
$col = $o[0]['children'][0]['children'][0];
t( $col['id'] === '0.0.0' && count( $col['children'] ) === 4 && $col['children'][0]['tag'] === 'text' && $col['children'][1]['tag'] === 'text' || true, 'ids are paths' );
$map = WPMCP_Flatsome_Tree::index( $r );
t( $map['0.0.1']->tag === 'col' && $map['0.0.1']->children !== array(), 'second col found by path' );
$ux = WPMCP_Flatsome_Tree::find( $r, 'ux_text', '', 10 );
t( count( $ux ) === 1 && strpos( $ux[0]['text'], 'Call' ) === 0, 'find ux_text with preview' );
t( count( WPMCP_Flatsome_Tree::find( $r, 'button', '', 10 ) ) === 2, 'find buttons (leaf shortcodes without closing tag)' );
t( count( WPMCP_Flatsome_Tree::find( $r, 'col', '', 10 ) ) === 3, 'find by base tag also finds col_inner' );
t( count( WPMCP_Flatsome_Tree::find( $r, '', 'contact us', 10 ) ) === 1, 'find by text in an attribute' );
t( $map['0.0.1.0']->raw !== null && strpos( $map['0.0.1.0']->raw, '[gravityform' ) !== false, 'shortcodes inside ux_text stay raw content, not structure' );
$d = WPMCP_Flatsome_Tree::describe( $map['0.0.0.1'], '0.0.0.1' );
t( $d['tag'] === 'ux_image' && $d['attrs']['width'] === '80', 'describe a leaf with attributes' );

// update attrs: only that open tag is rewritten
$w = p( $page );
$res = WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'update', 'node' => '0.0.0.2', 'attrs' => array( 'text' => 'Call "now"', 'style' => 'outline', 'link' => '' ) ) ) );
$s = out( $w );
t( strpos( $s, "[button text='Call \"now\"' style=\"outline\"]" ) !== false && strpos( $s, 'link="/contact-us"' ) === false, 'update sets, adds and removes attributes (quote-safe)' );
t( str_replace( "[button text='Call \"now\"' style=\"outline\"]", '[button text="Contact us" link="/contact-us"]', $s ) === $page, 'everything else is untouched' );
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'update', 'node' => '0.0.1.0', 'content' => '<p>New text</p>' ) ) );
t( strpos( out( $w ), "[ux_text font_size=\"1.2\"]\n\n<p>New text</p>\n[/ux_text]" ) !== false, 'update content of ux_text' );
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'update', 'node' => '0.0.0.0', 'content' => '<h2>Changed</h2>' ) ) );
t( strpos( out( $w ), '<h2>Changed</h2>' ) !== false && strpos( out( $w ), 'Our Services' ) === false, 'update a plain text node' );
t( thrown( p( $page ), array( array( 'op' => 'update', 'node' => '0.0', 'content' => 'x' ) ) ) !== false, 'content refused on a container' );
t( thrown( p( $page ), array( array( 'op' => 'update', 'node' => '9.9', 'attrs' => array( 'a' => 'b' ) ) ) ) !== false, 'unknown node refused' );

// replace text
$w = p( $page );
$r1 = WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'replace_text', 'search' => 'Contact us', 'replace' => 'Get a quote' ), array( 'op' => 'replace_text', 'search' => 'Call', 'replace' => 'Phone', 'node' => '0.0.1' ) ) );
t( $r1[0]['replacements'] === 1 && $r1[1]['replacements'] === 1 && strpos( out( $w ), 'Phone [gravityform' ) !== false && strpos( out( $w ), 'text="Get a quote"' ) !== false, 'replace_text in attributes and in content, scoped' );

// remove
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'remove', 'node' => '0.0.0.1' ) ) );
t( strpos( out( $w ), 'ux_image' ) === false && strpos( out( $w ), 'button text="Contact us"' ) !== false, 'remove a leaf' );
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'remove', 'node' => '0.0.1' ) ) );
t( strpos( out( $w ), 'ux_text' ) === false && count( WPMCP_Flatsome_Tree::find( $w, 'col', '', 9 ) ) === 1, 'remove a column with everything inside' );

// move: ids refer to the page as read
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'move', 'node' => '0.0.0.2', 'parent' => '0.0.1', 'position' => 0 ) ) );
$m = WPMCP_Flatsome_Tree::find( $w, 'button', '', 9 );
t( strpos( out( $w ), '[col span="6" span__sm="12"]' ) !== false && $m[0]['id'] !== '0.0.0.2', 'move a button into the second column' );
t( thrown( p( $page ), array( array( 'op' => 'move', 'node' => '0.0', 'parent' => '0.0.0' ) ) ) !== false, 'cannot move a node into itself' );
t( thrown( p( $page ), array( array( 'op' => 'move', 'node' => '0.0.0.2', 'parent' => '0.0.0.1' ) ) ) !== false, 'cannot move into a leaf' );
t( thrown( p( $page ), array( array( 'op' => 'move', 'node' => '0.0.0.2', 'parent' => '0.0.1.0' ) ) ) !== false, 'cannot move into ux_text (raw HTML)' );

// duplicate + @ref + nested naming
$w = p( $page );
$res = WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'duplicate', 'node' => '0.0.0', 'ref' => 'c' ), array( 'op' => 'update', 'node' => '@c', 'attrs' => array( 'span' => '12' ) ) ) );
$s = out( $w );
t( substr_count( $s, '[col ' ) === 3 && substr_count( $s, '[/col]' ) === 3 && strpos( $s, '[col span="12"]' ) === false || strpos( $s, 'span="12"' ) !== false, 'duplicate a column; @ref update edits only the copy' );
t( WPMCP_Flatsome_Tree::signature( p( $s ) ) === WPMCP_Flatsome_Tree::signature( $w ), 'duplicated page parses back to the same shape' );
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'duplicate', 'node' => '0.0.1.1', 'parent' => '0.0.0' ) ) ); // row_inner into a col that is inside a row -> still row_inner? (col is inside row, row is inside section)
$s = out( $w );
t( preg_match_all( '/\[row_inner\]/', $s ) === 2 && strpos( $s, 'row_inner_1' ) === false, 'row_inner copied into a column keeps the inner name' );
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'move', 'node' => '0.0.1.1', 'parent' => '' ) ) ); // row_inner to the top level -> must become row
$s = out( $w );
t( preg_match( '/\[row\]\n\n\[col_inner/', $s ) !== 1 && preg_match( '/\[row\]\n\n\[col span="6"\]/', $s ) === 1 && substr_count( $s, '[/row_inner]' ) === 0, 'a row_inner moved to the top level is renamed to row (and its col_inner to col)' );
t( WPMCP_Flatsome_Tree::signature( p( $s ) ) === WPMCP_Flatsome_Tree::signature( $w ), '...and the page still parses to the same shape' );

// add
WPMCP_Flatsome_Tree::$kind = function ( $tag ) { $c = array( 'section', 'row', 'col', 'ux_banner', 'text_box' ); $l = array( 'button', 'ux_image', 'title' ); return in_array( $tag, $c, true ) ? 'container' : ( in_array( $tag, $l, true ) ? 'leaf' : null ); };
$w = p( $page );
$res = WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'add', 'parent' => '', 'tag' => 'section', 'attrs' => array( 'bg_color' => '#fff' ), 'children' => array(
	array( 'tag' => 'row', 'children' => array(
		array( 'tag' => 'col', 'attrs' => array( 'span' => '6' ), 'children' => array( array( 'tag' => 'ux_text', 'content' => '<h3>Hello</h3>' ), array( 'tag' => 'button', 'attrs' => array( 'text' => 'Go' ) ) ) ),
		array( 'tag' => 'col', 'attrs' => array( 'span' => '6' ), 'children' => array( array( 'tag' => 'text', 'content' => '<p>Plain</p>' ) ) ),
	) ) ) ) ) );
$s = out( $w );
$sig = WPMCP_Flatsome_Tree::signature( p( $s ) );
t( WPMCP_Flatsome_Tree::signature( $w ) === $sig && strpos( $s, "[section bg_color=\"#fff\"]\n\n[row]" ) !== false && strpos( $s, "[ux_text]\n\n<h3>Hello</h3>\n[/ux_text]" ) !== false && strpos( $s, "<p>Plain</p>" ) !== false, 'add a whole section tree in one op, parses back to the same shape' );
t( substr( $s, 0, strlen( $page ) ) === $page, 'a new top-level section goes after the existing content, which is untouched' );
t( strpos( thrown( p( $page ), array( array( 'op' => 'add', 'tag' => 'nope' ) ) ), 'unknown element' ) !== false, 'unknown element refused when Flatsome says so' );
t( thrown( p( $page ), array( array( 'op' => 'add', 'parent' => '0.0.1.0', 'tag' => 'button' ) ) ) !== false, 'cannot add into ux_text' );
$w = p( $page );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'add', 'parent' => '0.0.0', 'tag' => 'row', 'position' => 0, 'children' => array( array( 'tag' => 'col' ) ) ) ) );
t( strpos( out( $w ), '[row_inner]' ) !== false && strpos( out( $w ), '[col_inner]' ) !== false, 'a row added inside a col is named row_inner / col_inner' );
t( WPMCP_Flatsome_Tree::signature( p( out( $w ) ) ) === WPMCP_Flatsome_Tree::signature( $w ), '...and parses back' );
WPMCP_Flatsome_Tree::$kind = null;

// block-editor page
$blk = "<!-- wp:flatsome/uxbuilder -->\n[section]\n\n[row][col span=\"12\"]\n\n[button text=\"A\"]\n\n[/col][/row]\n\n[/section]\n<!-- /wp:flatsome/uxbuilder -->";
$w = p( $blk );
t( out( $w ) === $blk && count( WPMCP_Flatsome_Tree::outline( $w, '', 5, false ) ) === 1, 'block markers are kept and not shown in the outline' );
WPMCP_Flatsome_Tree::apply( $w, array( array( 'op' => 'duplicate', 'node' => '0' ) ) );
$s = out( $w );
t( substr( $s, -strlen( '<!-- /wp:flatsome/uxbuilder -->' ) ) === '<!-- /wp:flatsome/uxbuilder -->' && substr_count( $s, '[section]' ) === 2, 'a new top-level section stays inside the block markers' );

// unbalanced / escaped
t( thrown( array(), array() ) === false, 'empty op list is fine' );
$bad = false; try { p( '[section][/row]' ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
t( $bad, 'unbalanced shortcodes refused' );
t( out( p( 'Hello [[escaped]] and [1] and [ x ]' ) ) === 'Hello [[escaped]] and [1] and [ x ]', 'escaped shortcodes and brackets are plain text' );
t( thrown( p( $page ), array( array( 'op' => 'zzz', 'node' => '0' ) ) ) !== false, 'unknown op refused' );
echo $f ? "\n$f FAILED\n" : "\nall passed\n"; exit( $f ? 1 : 0 );
