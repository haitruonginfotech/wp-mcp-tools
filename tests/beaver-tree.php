<?php
// Unit test of the Beaver Builder layout engine (no WordPress needed):  php tests/beaver-tree.php
define( 'ABSPATH', '/x/' );
require __DIR__ . '/../includes/class-beaver-tree.php';
$f = 0; function t( $c, $n ) { global $f; echo ( $c ? 'ok   ' : 'FAIL ' ) . $n . "\n"; if ( ! $c ) { $f++; } }
function node( $id, $type, $parent, $pos, $settings ) { return (object) array( 'node' => $id, 'type' => $type, 'parent' => $parent, 'position' => $pos, 'settings' => $settings, 'global' => false ); }
function layout() {
	return array(
		'row1' => node( 'row1', 'row', null, 0, (object) array( 'width' => 'full' ) ),
		'row2' => node( 'row2', 'row', null, 1, (object) array() ),
		'grp1' => node( 'grp1', 'column-group', 'row1', 0, '' ),
		'grp2' => node( 'grp2', 'column-group', 'row2', 0, '' ),
		'colA' => node( 'colA', 'column', 'grp1', 0, (object) array( 'size' => 50 ) ),
		'colB' => node( 'colB', 'column', 'grp1', 1, (object) array( 'size' => 50 ) ),
		'colC' => node( 'colC', 'column', 'grp2', 0, (object) array( 'size' => 100 ) ),
		'h1'   => node( 'h1', 'module', 'colA', 0, (object) array( 'type' => 'heading', 'heading' => 'Our Services', 'tag' => 'h1', 'typography' => array( 'font_size' => array( 'length' => '', 'unit' => 'px' ) ) ) ),
		'p1'   => node( 'p1', 'module', 'colA', 1, (object) array( 'type' => 'rich-text', 'text' => '<p>We buy <b>scrap</b> metal. Scrap is good.</p>' ) ),
		'p2'   => node( 'p2', 'module', 'colB', 0, (object) array( 'type' => 'rich-text', 'text' => '<p>Contact us</p>' ) ),
	);
}
$n = layout();
$o = WPMCP_Beaver_Tree::outline( $n, '', 6, false );
t( count( $o ) === 2 && $o[0]['id'] === 'row1' && $o[0]['children'][0]['children'][0]['children'][0]['text'] === 'Our Services', 'outline nests row > group > column > module with text' );
t( WPMCP_Beaver_Tree::outline( $n, '', 1, false )[0]['children_count'] === 1, 'depth 1 shows counts' );
t( count( WPMCP_Beaver_Tree::find( $n, 'rich-text', '', 10 ) ) === 2, 'find by module' );
t( WPMCP_Beaver_Tree::find( $n, '', 'contact', 10 )[0]['id'] === 'p2' && WPMCP_Beaver_Tree::find( $n, '', 'contact', 10 )[0]['path'] === array( 'row1', 'grp1', 'colB' ), 'find by text with path' );
$h0 = WPMCP_Beaver_Tree::hash( $n );
// update keeps classes, supports dot paths
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'update', 'node' => 'h1', 'settings' => array( 'heading' => 'New', 'typography.font_size.length' => '40', 'color' => 'fff' ) ) ) );
t( is_object( $w['h1'] ) && is_object( $w['h1']->settings ) && $w['h1']->settings->heading === 'New' && $w['h1']->settings->typography['font_size']['length'] === '40' && $w['h1']->settings->color === 'fff', 'update merges, nested path, node and settings stay objects' );
t( WPMCP_Beaver_Tree::hash( $w ) !== $h0 && WPMCP_Beaver_Tree::hash( layout() ) === $h0, 'hash changes only on change' );
$bad = false; try { $x = layout(); WPMCP_Beaver_Tree::apply( $x, array( array( 'op' => 'update', 'node' => 'h1', 'settings' => array( 'type' => 'button' ) ) ) ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
t( $bad, 'module type cannot be changed' );
// replace text
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'replace_text', 'search' => 'Scrap', 'replace' => 'Metal' ) ) );
t( $r[0]['replacements'] === 1 && strpos( $w['p1']->settings->text, 'Metal is good' ) !== false, 'replace_text counts (case-sensitive)' );
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'replace_text', 'node' => 'colB', 'search' => 'us', 'replace' => 'them' ) ) );
t( $r[0]['replacements'] === 1 && $w['p2']->settings->text === '<p>Contact them</p>' && $w['p1']->settings->text === layout()['p1']->settings->text, 'replace_text limited to a subtree' );
// remove
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'remove', 'node' => 'colA' ) ) );
t( ! isset( $w['colA'], $w['h1'], $w['p1'] ) && $w['colB']->position === 0 && $r[0]['removed'] === 3, 'remove a column with its modules, siblings renumbered' );
$bad = false; try { $x = layout(); WPMCP_Beaver_Tree::apply( $x, array( array( 'op' => 'remove', 'node' => 'colC' ) ) ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
t( $bad, 'only column of a group is protected' );
// move
$w = layout();
WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'move', 'node' => 'p2', 'parent' => 'colA', 'position' => 0 ) ) );
t( WPMCP_Beaver_Tree::children( $w, 'colA' ) === array( 'p2', 'h1', 'p1' ) && WPMCP_Beaver_Tree::children( $w, 'colB' ) === array(), 'move a module to another column' );
$w = layout();
WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'move', 'node' => 'row2', 'parent' => '', 'position' => 0 ) ) );
t( WPMCP_Beaver_Tree::children( $w, '' ) === array( 'row2', 'row1' ) && $w['row2']->parent === null, 'move a row up (parent stays null)' );
foreach ( array( array( 'node' => 'p2', 'parent' => 'row1' ), array( 'node' => 'row1', 'parent' => 'colA' ), array( 'node' => 'grp1', 'parent' => 'grp1' ) ) as $mv ) {
	$bad = false; try { $x = layout(); WPMCP_Beaver_Tree::apply( $x, array( array( 'op' => 'move' ) + $mv ) ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
	t( $bad, 'refused move ' . $mv['node'] . ' -> ' . $mv['parent'] );
}
// nested column group inside a column (real Beaver Builder pages do this)
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'move', 'node' => 'grp2', 'parent' => 'colA' ), array( 'op' => 'duplicate', 'node' => 'grp2', 'parent' => 'colB' ) ) );
t( WPMCP_Beaver_Tree::children( $w, 'colA' ) === array( 'h1', 'p1', 'grp2' ) && $w['grp2']->parent === 'colA' && count( WPMCP_Beaver_Tree::children( $w, 'colB' ) ) === 2, 'a column group can be moved / copied into a column' );
// duplicate
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'duplicate', 'node' => 'row1', 'ref' => 'c' ), array( 'op' => 'update', 'node' => '@c', 'settings' => array( 'width' => 'fixed' ) ) ) );
$new = $r[0]['node'];
t( $r[0]['copied'] === 7 && count( $w ) === 17 && $w['row1']->position === 0 && $w[ $new ]->position === 1 && $w['row2']->position === 2, 'duplicate a row with all its descendants, placed after the original' );
$kids = WPMCP_Beaver_Tree::subtree_ids( $w, $new );
$ok = true; foreach ( $kids as $k ) { if ( isset( layout()[ $k ] ) || $w[ $k ]->node !== $k ) { $ok = false; } }
t( $ok && $w[ $new ]->settings->width === 'fixed' && $w['row1']->settings->width === 'full', 'new ids, the copy is independent of the original (@ref update)' );
$cg = WPMCP_Beaver_Tree::children( $w, $new )[0]; $cc = WPMCP_Beaver_Tree::children( $w, $cg )[0]; $mm = WPMCP_Beaver_Tree::children( $w, $cc )[0];
t( $w[ $mm ]->settings->heading === 'Our Services' && $w[ $mm ]->parent === $cc && $w[ $cc ]->parent === $cg, 'copied parents are remapped' );
// add
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'add', 'parent' => 'colB', 'module' => 'heading', 'settings' => array( 'heading' => 'Hi' ), 'position' => 0 ) ) );
$id = $r[0]['node'];
t( $w[ $id ]->type === 'module' && $w[ $id ]->settings->type === 'heading' && $w[ $id ]->settings->heading === 'Hi' && WPMCP_Beaver_Tree::children( $w, 'colB' ) === array( $id, 'p2' ), 'add a module into a column' );
WPMCP_Beaver_Tree::$defaults = function ( $m ) { return 'heading' === $m ? (object) array( 'tag' => 'h2', 'heading' => '' ) : null; };
$w = layout();
$r = WPMCP_Beaver_Tree::apply( $w, array( array( 'op' => 'add', 'parent' => 'colB', 'module' => 'heading', 'settings' => array( 'heading' => 'Z' ) ) ) );
t( $w[ $r[0]['node'] ]->settings->tag === 'h2' && $w[ $r[0]['node'] ]->settings->heading === 'Z', 'module defaults are applied under your settings' );
$bad = false; try { $x = layout(); WPMCP_Beaver_Tree::apply( $x, array( array( 'op' => 'add', 'parent' => 'colB', 'module' => 'nope' ) ) ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
t( $bad, 'unknown module refused' );
$bad = false; try { $x = layout(); WPMCP_Beaver_Tree::apply( $x, array( array( 'op' => 'add', 'parent' => 'row1', 'module' => 'heading' ) ) ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
t( $bad, 'module outside a column refused' );
$bad = false; try { $x = layout(); WPMCP_Beaver_Tree::apply( $x, array( array( 'op' => 'remove', 'node' => 'zzz' ) ) ); } catch ( \InvalidArgumentException $e ) { $bad = true; }
t( $bad, 'unknown node refused' );
// slashing round trip
$s = WPMCP_Beaver_Tree::slash_deep( array( 'a' => (object) array( 'css' => "a\\b'c" ) ) );
t( $s['a']->css === "a\\\\b\\'c" && is_object( $s['a'] ), 'slash_deep handles objects and arrays' );
t( stripslashes( $s['a']->css ) === "a\\b'c", 'WordPress unslash gives the original back' );
echo $f ? "\n$f FAILED\n" : "\nall passed\n"; exit( $f ? 1 : 0 );
