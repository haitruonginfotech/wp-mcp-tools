<?php
/**
 * Flatsome UX Builder layout engine (pure PHP, unit-tested without WordPress).
 *
 * UX Builder keeps a page as shortcodes in post_content:
 *   [section bg="1"][row][col span="6"]<p>HTML text</p>[ux_image id="12"][/col][/row][/section]
 * Containers (section, row, col, ux_banner, ...) hold children; "raw" containers (ux_text, ux_html, ux_gutenberg)
 * hold HTML that is never parsed; other elements (ux_image, button ...) have no closing tag; plain HTML between
 * shortcodes is Flatsome's own "text" element. A tag nested in the same tag is renamed row_inner, row_inner_1 ...
 *
 * This engine parses that text into a tree, changes the tree, and writes it back. Everything that is not changed is
 * written back byte for byte, so untouched parts of a page stay exactly as they were.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

/** One node: a shortcode tag or a piece of text. */
final class WPMCP_Flatsome_Node {
	/** @var string tag|text */
	public $kind = 'tag';
	public $tag = '';
	public $open = '';          // Original opening tag, kept until the attributes change.
	public $attrs = array();    // name => value (ordered).
	public $dirty = false;      // Attributes changed: rebuild the opening tag.
	public $container = false;  // Has a closing tag.
	public $raw = null;         // Verbatim content of raw containers.
	public $children = array();
	public $text = '';          // For kind=text.
	public $fresh = false;      // Created, copied or moved in this call: its tag names are re-checked.
}

final class WPMCP_Flatsome_Tree {

	const MAX_OPS   = 200;
	const MAX_DEPTH = 10;

	/** Containers whose content is HTML, never parsed. */
	const RAW_TAGS = array( 'ux_text', 'ux_html', 'ux_gutenberg', 'text' );

	/** Optional callable( string $tag ): ?string — 'container' | 'leaf' | null (unknown tag), for the "add" operation. */
	public static $kind = null;

	/**
	 * Dialect of the shortcode layout. null = Flatsome UX Builder. Another page builder that keeps its layout as shortcodes (WPBakery)
	 * sets: label (name in messages), layout_tool (name of its outline tool), raw (tags that hold HTML), raw_wrap [before, after],
	 * newline (bool: UX Builder puts elements on their own lines), inner (tags renamed when nested: row -> row_inner, or null for the
	 * Flatsome rule), codec [tags, decode, encode] (content stored encoded, e.g. base64).
	 *
	 * @var array|null
	 */
	public static $profile = null;

	private static function prof( string $key, $default ) {
		return is_array( self::$profile ) && array_key_exists( $key, self::$profile ) ? self::$profile[ $key ] : $default;
	}

	private static function is_raw( string $tag ): bool {
		return in_array( self::base_tag( $tag ), self::prof( 'raw', self::RAW_TAGS ), true );
	}

	private static function nl( string $s ): string {
		return self::prof( 'newline', true ) ? $s : '';
	}

	private static function coded( string $tag ): bool {
		$c = self::prof( 'codec', null );
		return is_array( $c ) && in_array( $tag, $c['tags'], true );
	}

	/** Content of a raw node as the user sees it (decoded when the tag stores it encoded). */
	public static function raw_text( WPMCP_Flatsome_Node $n ): string {
		$raw = (string) $n->raw;
		if ( self::coded( $n->tag ) ) {
			$c = self::$profile['codec'];
			return (string) call_user_func( $c['decode'], $raw );
		}
		return $raw;
	}

	private static function raw_from_content( string $tag, string $content ): string {
		if ( self::coded( $tag ) ) {
			return (string) call_user_func( self::$profile['codec']['encode'], $content );
		}
		$w = self::prof( 'raw_wrap', array( "\n\n", "\n" ) );
		return $w[0] . $content . $w[1];
	}

	/* ------------------------------------------------------------------ */
	/* Parse                                                                */
	/* ------------------------------------------------------------------ */

	public static function base_tag( string $tag ): string {
		return explode( '_inner', $tag )[0];
	}

	/** @return string[] [tag => ...] attribute map of an opening tag. */
	public static function parse_attrs( string $open ): array {
		$out = array();
		if ( preg_match_all( '/([A-Za-z_][\w\-:]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]\/]+))/', $open, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$out[ $a[1] ] = isset( $a[4] ) && '' !== $a[4] ? $a[4] : ( isset( $a[3] ) && '' !== $a[3] ? $a[3] : ( $a[2] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * @return WPMCP_Flatsome_Node[] Root nodes.
	 * @throws \InvalidArgumentException When the shortcodes are not balanced.
	 */
	public static function parse( string $s ): array {
		$re = '/\[(\/?)([a-z][a-z0-9_\-]*)((?:[^\]"\']|"[^"]*"|\'[^\']*\')*?)(\/?)\]/';
		preg_match_all( $re, $s, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$tokens = array();
		foreach ( $mm as $m ) {
			$start = $m[0][1];
			$len   = strlen( $m[0][0] );
			// "[[tag]]" is an escaped shortcode, plain text.
			if ( $start > 0 && '[' === $s[ $start - 1 ] && isset( $s[ $start + $len ] ) && ']' === $s[ $start + $len ] ) {
				continue;
			}
			$tokens[] = array( 'close' => '/' === $m[1][0], 'tag' => $m[2][0], 'self' => '/' === $m[4][0], 'start' => $start, 'end' => $start + $len, 'raw' => $m[0][0] );
		}
		$closers     = array();
		foreach ( $tokens as $i => $t ) {
			if ( $t['close'] ) {
				$closers[ $t['tag'] ][] = $i;
			}
		}

		$root  = array();
		$stack = array(); // [node, tag]
		$pos   = 0;
		$n     = count( $tokens );
		$add   = static function ( &$root, &$stack, WPMCP_Flatsome_Node $node ) {
			if ( $stack ) {
				$stack[ count( $stack ) - 1 ][0]->children[] = $node;
			} else {
				$root[] = $node;
			}
		};
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $tokens[ $i ];
			if ( $t['start'] > $pos ) {
				$tx       = new WPMCP_Flatsome_Node();
				$tx->kind = 'text';
				$tx->text = substr( $s, $pos, $t['start'] - $pos );
				$add( $root, $stack, $tx );
			}
			$pos = $t['end'];
			if ( $t['close'] ) {
				if ( ! $stack || $stack[ count( $stack ) - 1 ][1] !== $t['tag'] ) {
					throw new \InvalidArgumentException( 'The shortcodes of this page are not balanced (unexpected [/' . $t['tag'] . '] near character ' . $t['start'] . ').' );
				}
				$done = array_pop( $stack );
				$done[0]->container = true;
				continue;
			}
			$node            = new WPMCP_Flatsome_Node();
			$node->tag       = $t['tag'];
			$node->open      = $t['raw'];
			$node->attrs     = self::parse_attrs( $t['raw'] );
			if ( $t['self'] ) {
				$add( $root, $stack, $node );
				continue;
			}
			if ( self::is_raw( $t['tag'] ) ) {
				$close = null;
				foreach ( $closers[ $t['tag'] ] ?? array() as $ci ) {
					if ( $ci > $i ) {
						$close = $ci;
						break;
					}
				}
				if ( null !== $close ) {
					$node->container = true;
					$node->raw       = substr( $s, $t['end'], $tokens[ $close ]['start'] - $t['end'] );
					$pos             = $tokens[ $close ]['end'];
					$i               = $close;
				}
				$add( $root, $stack, $node );
				continue;
			}
			// A normal tag is a container when a closing tag is still available for it.
			$later = 0;
			foreach ( $closers[ $t['tag'] ] ?? array() as $ci ) {
				if ( $ci > $i ) {
					$later++;
				}
			}
			$open_same = 0;
			foreach ( $stack as $st ) {
				if ( $st[1] === $t['tag'] ) {
					$open_same++;
				}
			}
			$add( $root, $stack, $node );
			if ( $later > $open_same ) {
				$stack[] = array( $node, $t['tag'] );
			}
		}
		if ( $stack ) {
			throw new \InvalidArgumentException( 'The shortcodes of this page are not balanced ([' . $stack[ count( $stack ) - 1 ][1] . '] is never closed).' );
		}
		if ( $pos < strlen( $s ) ) {
			$tx       = new WPMCP_Flatsome_Node();
			$tx->kind = 'text';
			$tx->text = substr( $s, $pos );
			$root[]   = $tx;
		}
		return $root;
	}

	/* ------------------------------------------------------------------ */
	/* Write                                                                */
	/* ------------------------------------------------------------------ */

	private static function quote( string $v ): string {
		if ( false === strpos( $v, '"' ) ) {
			return '"' . $v . '"';
		}
		if ( false === strpos( $v, "'" ) ) {
			return "'" . $v . "'";
		}
		return '"' . str_replace( '"', '&quot;', $v ) . '"';
	}

	private static function open_tag( WPMCP_Flatsome_Node $n ): string {
		if ( ! $n->dirty ) {
			return $n->open;
		}
		$s = '[' . $n->tag;
		foreach ( $n->attrs as $k => $v ) {
			$s .= ' ' . $k . '=' . self::quote( (string) $v );
		}
		return $s . ']';
	}

	/** @param WPMCP_Flatsome_Node[] $nodes */
	public static function serialize( array $nodes ): string {
		$out = '';
		foreach ( $nodes as $n ) {
			if ( 'text' === $n->kind ) {
				$out .= $n->text;
				continue;
			}
			$out .= self::open_tag( $n );
			if ( $n->container ) {
				$out .= null !== $n->raw ? $n->raw : self::serialize( $n->children );
				$out .= '[/' . $n->tag . ']';
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Read                                                                 */
	/* ------------------------------------------------------------------ */

	/** A text node that is only whitespace and HTML comments (such as the block markers) is not shown. */
	public static function significant( WPMCP_Flatsome_Node $n ): bool {
		return 'tag' === $n->kind || '' !== trim( preg_replace( '/<!--.*?-->/s', '', $n->text ) );
	}

	/** @return WPMCP_Flatsome_Node[] Significant nodes, in order. */
	private static function sig( array $nodes ): array {
		return array_values( array_filter( $nodes, array( __CLASS__, 'significant' ) ) );
	}

	/** id => node map of significant nodes, ids are paths: "0", "0.2", "0.2.1". */
	public static function index( array $roots ): array {
		$map = array();
		$walk = static function ( array $nodes, string $prefix ) use ( &$walk, &$map ) {
			foreach ( WPMCP_Flatsome_Tree::sig_nodes( $nodes ) as $i => $n ) {
				$id         = '' === $prefix ? (string) $i : $prefix . '.' . $i;
				$map[ $id ] = $n;
				if ( 'tag' === $n->kind && $n->container && null === $n->raw ) {
					$walk( $n->children, $id );
				}
			}
		};
		$walk( $roots, '' );
		return $map;
	}

	public static function sig_nodes( array $nodes ): array {
		return self::sig( $nodes );
	}

	private static function plain( string $html, int $max = 80 ): string {
		$t = trim( preg_replace( '/\s+/', ' ', strip_tags( preg_replace( '/<!--.*?-->/s', '', $html ) ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, $max ) : substr( $t, 0, $max );
	}

	public static function preview( WPMCP_Flatsome_Node $n ): string {
		if ( 'text' === $n->kind ) {
			return self::plain( $n->text );
		}
		if ( null !== $n->raw ) {
			return self::plain( self::raw_text( $n ) );
		}
		foreach ( array( 'title', 'text', 'heading', 'label', 'src', 'id', 'link', 'url' ) as $k ) {
			if ( isset( $n->attrs[ $k ] ) && '' !== (string) $n->attrs[ $k ] ) {
				return self::plain( (string) $n->attrs[ $k ] );
			}
		}
		return '';
	}

	public static function outline( array $roots, string $root_id, int $depth, bool $attrs ): array {
		$map = self::index( $roots );
		if ( '' !== $root_id ) {
			return isset( $map[ $root_id ] ) ? array( self::outline_node( $map[ $root_id ], $root_id, $depth, $attrs ) ) : array();
		}
		$out = array();
		foreach ( self::sig( $roots ) as $i => $n ) {
			$out[] = self::outline_node( $n, (string) $i, $depth, $attrs );
		}
		return $out;
	}

	private static function outline_node( WPMCP_Flatsome_Node $n, string $id, int $depth, bool $attrs ): array {
		$row = array( 'id' => $id, 'tag' => 'text' === $n->kind ? 'text' : $n->tag );
		$p   = self::preview( $n );
		if ( '' !== $p ) {
			$row['text'] = $p;
		}
		if ( $attrs && 'tag' === $n->kind ) {
			$row['attrs'] = $n->attrs;
		}
		if ( 'tag' === $n->kind && $n->container && null === $n->raw ) {
			$kids = self::sig( $n->children );
			if ( $kids ) {
				if ( $depth > 1 ) {
					foreach ( $kids as $i => $k ) {
						$row['children'][] = self::outline_node( $k, $id . '.' . $i, $depth - 1, $attrs );
					}
				} else {
					$row['children_count'] = count( $kids );
				}
			}
		}
		return $row;
	}

	/** Full detail of one node. */
	public static function describe( WPMCP_Flatsome_Node $n, string $id ): array {
		$d = array( 'id' => $id, 'tag' => 'text' === $n->kind ? 'text' : $n->tag );
		if ( 'text' === $n->kind ) {
			$d['content'] = $n->text;
			return $d;
		}
		$d['attrs'] = $n->attrs;
		if ( null !== $n->raw ) {
			$d['content'] = self::raw_text( $n );
		}
		return $d;
	}

	public static function find( array $roots, string $tag, string $text, int $limit ): array {
		$out = array();
		foreach ( self::index( $roots ) as $id => $n ) {
			$t = 'text' === $n->kind ? 'text' : $n->tag;
			if ( '' !== $tag && $t !== $tag && self::base_tag( $t ) !== $tag ) {
				continue;
			}
			if ( '' !== $text ) {
				$hay = 'text' === $n->kind ? $n->text : ( null !== $n->raw ? self::raw_text( $n ) : '' ) . ' ' . implode( ' ', array_map( 'strval', $n->attrs ) );
				if ( false === stripos( $hay, $text ) ) {
					continue;
				}
			}
			$row = array( 'id' => (string) $id, 'tag' => $t );
			$p   = self::preview( $n );
			if ( '' !== $p ) {
				$row['text'] = $p;
			}
			$out[] = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** "tag(depth)" signature of the tree, to prove that the written text parses back to the same shape. */
	public static function signature( array $nodes, int $d = 0 ): string {
		$s = '';
		foreach ( self::sig( $nodes ) as $n ) {
			if ( 'text' === $n->kind ) {
				$s .= 't' . $d . ';';
				continue;
			}
			$s .= self::base_tag( $n->tag ) . $d . ( $n->container ? 'c' : 'l' ) . ';';
			if ( $n->container && null === $n->raw ) {
				$s .= self::signature( $n->children, $d + 1 );
			}
		}
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* Write operations                                                     */
	/* ------------------------------------------------------------------ */

	private static function clone_node( WPMCP_Flatsome_Node $n ): WPMCP_Flatsome_Node {
		$c = clone $n;
		foreach ( $n->children as $i => $k ) {
			$c->children[ $i ] = self::clone_node( $k );
		}
		$c->fresh = true;
		return $c;
	}

	private static function mark_fresh( WPMCP_Flatsome_Node $n ): void {
		$n->fresh = true;
		foreach ( $n->children as $k ) {
			self::mark_fresh( $k );
		}
	}

	/** Build a node from a spec {tag, attrs?, content?, children?}. */
	private static function build( array $spec, string $at ): WPMCP_Flatsome_Node {
		$tag = (string) ( $spec['tag'] ?? '' );
		if ( ! preg_match( '/^[a-z][a-z0-9_\-]*$/', $tag ) ) {
			throw new \InvalidArgumentException( $at . 'needs "tag" (section, row, col, ux_text, ux_image, button ...).' );
		}
		$n        = new WPMCP_Flatsome_Node();
		$n->fresh = true;
		$content  = isset( $spec['content'] ) ? (string) $spec['content'] : null;
		if ( 'text' === $tag ) { // Plain HTML between shortcodes is Flatsome's text element.
			$n->kind = 'text';
			$n->text = (string) $content . self::nl( "\n" );
			return $n;
		}
		$n->tag   = $tag;
		$n->dirty = true;
		foreach ( (array) ( $spec['attrs'] ?? array() ) as $k => $v ) {
			if ( ! preg_match( '/^[A-Za-z_][\w\-:]*$/', (string) $k ) ) {
				throw new \InvalidArgumentException( $at . 'attribute name "' . $k . '" is not valid.' );
			}
			if ( null !== $v && '' !== (string) $v ) {
				$n->attrs[ (string) $k ] = (string) $v;
			}
		}
		$kids = isset( $spec['children'] ) && is_array( $spec['children'] ) ? $spec['children'] : array();
		if ( self::is_raw( $tag ) ) {
			if ( $kids ) {
				throw new \InvalidArgumentException( $at . $tag . ' holds HTML ("content"), not child elements.' );
			}
			$n->container = true;
			$n->raw       = self::raw_from_content( $tag, (string) $content );
			return $n;
		}
		$kind = is_callable( self::$kind ) ? call_user_func( self::$kind, $tag ) : null;
		if ( is_callable( self::$kind ) && null === $kind ) {
			throw new \InvalidArgumentException( $at . 'unknown element "' . $tag . '" (' . self::prof( 'label', 'Flatsome' ) . ' does not know it).' );
		}
		if ( $kids || 'container' === $kind ) {
			$n->container = true;
			foreach ( $kids as $i => $k ) {
				if ( ! is_array( $k ) ) {
					throw new \InvalidArgumentException( $at . 'children[' . $i . '] must be an object.' );
				}
				$n->children[] = self::build( $k, $at . 'children[' . $i . ']: ' );
				$n->children[] = self::ws( self::nl( "\n" ) );
			}
			if ( null !== $content ) {
				$t             = new WPMCP_Flatsome_Node();
				$t->kind       = 'text';
				$t->text       = $content . self::nl( "\n" );
				$n->children[] = $t;
			}
			$n->raw = null;
			// Flatsome writes "[tag]\n\n" + children + "\n[/tag]\n".
			if ( self::prof( 'newline', true ) ) {
				array_unshift( $n->children, self::ws( "\n\n" ) );
				$n->children[] = self::ws( "\n" );
			}
		} elseif ( null !== $content ) {
			throw new \InvalidArgumentException( $at . '"' . $tag . '" has no content; use attrs.' );
		}
		return $n;
	}

	private static function ws( string $s ): WPMCP_Flatsome_Node {
		$t       = new WPMCP_Flatsome_Node();
		$t->kind = 'text';
		$t->text = $s;
		return $t;
	}

	/** Index in $siblings to insert at significant position $pos (null = end). */
	private static function insert_index( array $siblings, ?int $pos, bool $is_root ): int {
		$sig = array();
		foreach ( $siblings as $i => $n ) {
			if ( self::significant( $n ) ) {
				$sig[] = $i;
			}
		}
		if ( null !== $pos && $pos < count( $sig ) ) {
			return $sig[ max( 0, $pos ) ];
		}
		$end = count( $siblings );
		// Block-editor pages end with a closing marker: new top-level content goes before it.
		if ( $is_root ) {
			for ( $i = $end - 1; $i >= 0; $i-- ) {
				$n = $siblings[ $i ];
				if ( 'text' === $n->kind && false !== strpos( $n->text, '<!-- /wp:flatsome/uxbuilder -->' ) && ! self::significant( $n ) ) {
					return $i;
				}
				if ( self::significant( $n ) ) {
					break;
				}
			}
		}
		return $end;
	}

	/** Remove $target from wherever it is; returns [parent_node_or_null, found]. */
	private static function detach( array &$roots, WPMCP_Flatsome_Node $target ): bool {
		$walk = static function ( array &$list ) use ( &$walk, $target ) {
			foreach ( $list as $i => $n ) {
				if ( $n === $target ) {
					array_splice( $list, $i, 1 );
					return true;
				}
				if ( 'tag' === $n->kind && $n->container && null === $n->raw && $walk( $n->children ) ) {
					return true;
				}
			}
			return false;
		};
		return $walk( $roots );
	}

	private static function contains( WPMCP_Flatsome_Node $outer, WPMCP_Flatsome_Node $inner ): bool {
		foreach ( $outer->children as $k ) {
			if ( $k === $inner || self::contains( $k, $inner ) ) {
				return true;
			}
		}
		return false;
	}

	private static function replace_in( WPMCP_Flatsome_Node $n, string $search, string $replace ): int {
		$count = 0;
		if ( 'text' === $n->kind ) {
			$n->text = str_replace( $search, $replace, $n->text, $c );
			return $c;
		}
		foreach ( $n->attrs as $k => $v ) {
			$new = str_replace( $search, $replace, (string) $v, $c );
			if ( $c ) {
				$n->attrs[ $k ] = $new;
				$n->dirty       = true;
				$count         += $c;
			}
		}
		if ( null !== $n->raw ) {
			if ( self::coded( $n->tag ) ) {
				$text = str_replace( $search, $replace, self::raw_text( $n ), $c );
				if ( $c ) {
					$n->raw = self::raw_from_content( $n->tag, $text );
					$count += $c;
				}
			} else {
				$n->raw = str_replace( $search, $replace, $n->raw, $c );
				$count += $c;
			}
		}
		foreach ( $n->children as $k ) {
			$count += self::replace_in( $k, $search, $replace );
		}
		return $count;
	}

	/** Rename tags of fresh nodes so a tag inside the same tag is row_inner, row_inner_1 ... like Flatsome does. */
	private static function retag( array $nodes, array $chain, bool $fresh ): void {
		foreach ( $nodes as $n ) {
			if ( 'tag' !== $n->kind ) {
				continue;
			}
			$f = $fresh || $n->fresh;
			if ( $f ) {
				$base  = self::base_tag( $n->tag );
				$depth = isset( $chain[ $base ] ) ? $chain[ $base ] : 0;
				if ( $depth >= self::MAX_DEPTH ) {
					throw new \InvalidArgumentException( 'Elements can be nested at most ' . self::MAX_DEPTH . ' levels deep.' );
				}
				$inner = self::prof( 'inner', null );
				if ( is_array( $inner ) ) {
					if ( ! in_array( $base, $inner, true ) ) {
						$want = $n->tag; // Other elements keep their name when nested.
					} elseif ( $depth >= 2 ) {
						throw new \InvalidArgumentException( 'A ' . $base . ' can be nested one level only (row > column > inner row > inner column).' );
					} else {
						$want = 0 === $depth ? $base : $base . '_inner';
					}
				} else {
					$want = 0 === $depth ? $base : $base . '_inner' . ( $depth >= 2 ? '_' . ( $depth - 1 ) : '' );
				}
				if ( $want !== $n->tag ) {
					if ( ! $n->dirty && '' !== $n->open ) {
						$n->open = preg_replace( '/^\[[a-z0-9_\-]+/', '[' . $want, $n->open, 1 );
					}
					$n->tag = $want;
				}
			}
			if ( $n->container && null === $n->raw ) {
				$base           = self::base_tag( $n->tag );
				$chain2         = $chain;
				$chain2[ $base ] = ( $chain[ $base ] ?? 0 ) + 1;
				self::retag( $n->children, $chain2, $f );
			}
		}
	}

	/**
	 * Apply operations in order. Throws InvalidArgumentException on the first invalid one (the caller discards the tree).
	 *
	 * Ops: update {node, attrs?, content?}, replace_text {search, replace, node?}, remove {node},
	 *      move {node, parent?, position?}, duplicate {node, parent?, position?, ref?},
	 *      add {parent?, tag, attrs?, content?, children?, position?, ref?}. "parent": "" or omitted = top level.
	 *
	 * @param WPMCP_Flatsome_Node[] $roots
	 * @return array<int,array>
	 */
	public static function apply( array &$roots, array $ops ): array {
		if ( count( $ops ) > self::MAX_OPS ) {
			throw new \InvalidArgumentException( 'At most ' . self::MAX_OPS . ' operations per call.' );
		}
		$ids     = self::index( $roots ); // Ids refer to the page as it was read.
		$refs    = array();
		$gone    = array();
		$results = array();
		$find    = static function ( string $id, string $at ) use ( &$ids, &$refs, &$gone ): WPMCP_Flatsome_Node {
			$n = null;
			if ( '' !== $id && '@' === $id[0] ) {
				$n = $refs[ substr( $id, 1 ) ] ?? null;
			} else {
				$n = $ids[ $id ] ?? null;
			}
			if ( ! $n ) {
				throw new \InvalidArgumentException( $at . 'node "' . $id . '" was not found (see ' . self::prof( 'layout_tool', 'flatsome-get-layout' ) . '; ids are paths like 0.1.2).' );
			}
			if ( in_array( $n, $gone, true ) ) {
				throw new \InvalidArgumentException( $at . 'node "' . $id . '" was removed by an earlier operation.' );
			}
			return $n;
		};
		$parent_of = static function ( $op, string $at, ?WPMCP_Flatsome_Node $moving = null ) use ( $find ): ?WPMCP_Flatsome_Node {
			$pid = (string) ( $op['parent'] ?? '' );
			if ( '' === $pid ) {
				return null;
			}
			$p = $find( $pid, $at );
			if ( 'tag' !== $p->kind || ! $p->container || null !== $p->raw ) {
				throw new \InvalidArgumentException( $at . 'node "' . $pid . '" cannot hold elements (parent must be a container element or "" for the top level).' );
			}
			if ( $moving && ( $p === $moving || self::contains( $moving, $p ) ) ) {
				throw new \InvalidArgumentException( $at . 'a node cannot go into itself.' );
			}
			return $p;
		};
		$place = static function ( array &$roots, ?WPMCP_Flatsome_Node $parent, WPMCP_Flatsome_Node $node, ?int $pos ) {
			$sib   = &WPMCP_Flatsome_Tree::siblings_ref( $roots, $parent );
			$idx   = WPMCP_Flatsome_Tree::index_for( $sib, $pos, null === $parent );
			$parts = array( $node );
			if ( WPMCP_Flatsome_Tree::wants_newline() && "\n" !== substr( WPMCP_Flatsome_Tree::serialize( $parts ), -1 ) ) {
				$parts[] = WPMCP_Flatsome_Tree::new_line(); // Keep elements on their own lines, like UX Builder does.
			}
			array_splice( $sib, $idx, 0, $parts );
		};

		foreach ( array_values( $ops ) as $i => $op ) {
			$at   = 'Operation ' . $i . ': ';
			$kind = is_array( $op ) ? (string) ( $op['op'] ?? '' ) : '';
			if ( '' === $kind ) {
				throw new \InvalidArgumentException( $at . 'needs "op" (update, replace_text, remove, move, duplicate or add).' );
			}
			$pos = isset( $op['position'] ) ? (int) $op['position'] : null;
			if ( 'add' === $kind ) {
				$node = self::build( $op, $at );
				$par  = $parent_of( $op, $at );
				$place( $roots, $par, $node, $pos );
				if ( ! empty( $op['ref'] ) ) {
					$refs[ (string) $op['ref'] ] = $node;
				}
				$results[] = array( 'op' => $kind, 'tag' => 'text' === $node->kind ? 'text' : $node->tag );
				continue;
			}
			if ( 'replace_text' === $kind ) {
				$search = (string) ( $op['search'] ?? '' );
				if ( '' === $search ) {
					throw new \InvalidArgumentException( $at . 'replace_text needs "search".' );
				}
				$count = 0;
				if ( isset( $op['node'] ) && '' !== (string) $op['node'] ) {
					$count = self::replace_in( $find( (string) $op['node'], $at ), $search, (string) ( $op['replace'] ?? '' ) );
				} else {
					foreach ( $roots as $r ) {
						$count += self::replace_in( $r, $search, (string) ( $op['replace'] ?? '' ) );
					}
				}
				$results[] = array( 'op' => $kind, 'replacements' => $count );
				continue;
			}
			$n = $find( (string) ( $op['node'] ?? '' ), $at );
			if ( 'update' === $kind ) {
				$done = array();
				if ( isset( $op['attrs'] ) ) {
					if ( 'tag' !== $n->kind || ! is_array( $op['attrs'] ) ) {
						throw new \InvalidArgumentException( $at . 'attrs can be changed on a shortcode element only, as {name: value}.' );
					}
					foreach ( $op['attrs'] as $k => $v ) {
						if ( ! preg_match( '/^[A-Za-z_][\w\-:]*$/', (string) $k ) ) {
							throw new \InvalidArgumentException( $at . 'attribute name "' . $k . '" is not valid.' );
						}
						if ( null === $v || '' === (string) $v ) {
							unset( $n->attrs[ $k ] ); // An empty value removes the attribute (back to its default).
						} else {
							$n->attrs[ (string) $k ] = (string) $v;
						}
						$done[] = (string) $k;
					}
					if ( $op['attrs'] ) {
						$n->dirty = true;
					}
				}
				if ( array_key_exists( 'content', $op ) ) {
					if ( 'text' === $n->kind ) {
						$n->text = (string) $op['content'];
					} elseif ( null !== $n->raw ) {
						$n->raw = self::raw_from_content( $n->tag, (string) $op['content'] );
					} else {
						throw new \InvalidArgumentException( $at . 'only plain text and elements that hold text or HTML have "content".' );
					}
					$done[] = 'content';
				}
				if ( ! $done ) {
					throw new \InvalidArgumentException( $at . 'update needs "attrs" and/or "content".' );
				}
				$results[] = array( 'op' => $kind, 'node' => (string) $op['node'], 'changed' => $done );
			} elseif ( 'remove' === $kind ) {
				self::detach( $roots, $n );
				$gone[]    = $n;
				$results[] = array( 'op' => $kind, 'node' => (string) $op['node'] );
			} elseif ( 'move' === $kind ) {
				$par = $parent_of( $op, $at, $n );
				self::detach( $roots, $n );
				self::mark_fresh( $n );
				$place( $roots, $par, $n, $pos );
				$results[] = array( 'op' => $kind, 'node' => (string) $op['node'] );
			} elseif ( 'duplicate' === $kind ) {
				$copy = self::clone_node( $n );
				$par  = null;
				if ( array_key_exists( 'parent', $op ) ) {
					$par = $parent_of( $op, $at );
				} else {
					$par = self::parent_node( $roots, $n );
					$pos = null === $pos ? self::sig_pos( $roots, $par, $n ) + 1 : $pos;
				}
				$place( $roots, $par, $copy, $pos );
				if ( ! empty( $op['ref'] ) ) {
					$refs[ (string) $op['ref'] ] = $copy;
				}
				$results[] = array( 'op' => $kind, 'node' => (string) $op['node'] );
			} else {
				throw new \InvalidArgumentException( $at . 'unknown op "' . $kind . '".' );
			}
		}
		self::retag( $roots, array(), false );
		return $results;
	}

	public static function &siblings_ref( array &$roots, ?WPMCP_Flatsome_Node $parent ): array {
		if ( null === $parent ) {
			return $roots;
		}
		return $parent->children;
	}

	public static function wants_newline(): bool {
		return (bool) self::prof( 'newline', true );
	}

	public static function new_line(): WPMCP_Flatsome_Node {
		return self::ws( "\n" );
	}

	public static function index_for( array $siblings, ?int $pos, bool $is_root ): int {
		return self::insert_index( $siblings, $pos, $is_root );
	}

	private static function parent_node( array $roots, WPMCP_Flatsome_Node $target ): ?WPMCP_Flatsome_Node {
		$found = false;
		$res   = null;
		$walk  = static function ( array $list, ?WPMCP_Flatsome_Node $p ) use ( &$walk, $target, &$found, &$res ) {
			foreach ( $list as $n ) {
				if ( $n === $target ) {
					$found = true;
					$res   = $p;
					return;
				}
				if ( 'tag' === $n->kind && $n->container && null === $n->raw ) {
					$walk( $n->children, $n );
					if ( $found ) {
						return;
					}
				}
			}
		};
		$walk( $roots, null );
		return $res;
	}

	private static function sig_pos( array $roots, ?WPMCP_Flatsome_Node $parent, WPMCP_Flatsome_Node $target ): int {
		$list = null === $parent ? $roots : $parent->children;
		foreach ( self::sig( $list ) as $i => $n ) {
			if ( $n === $target ) {
				return $i;
			}
		}
		return 0;
	}
}
