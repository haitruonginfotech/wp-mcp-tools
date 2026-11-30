<?php
/**
 * Beaver Builder layout engine (pure PHP, unit-tested without WordPress).
 *
 * Beaver Builder stores a page as ONE flat map: node id => node, where a node is
 * {node, type: row|column-group|column|module, parent, position, settings, global}. Rows have no parent,
 * a module's type name is in settings->type. Nodes are stdClass objects (settings too, nested values may be
 * arrays or objects), and Beaver Builder's own code reads them with `->`, so this engine keeps whatever class
 * each value already has and only creates stdClass nodes for new ones.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Beaver_Tree {

	const MAX_OPS = 200;

	/** Optional callable( string $module_type ): ?object, the default settings of a module (null = unknown module). */
	public static $defaults = null;

	/* ------------------------------------------------------------------ */
	/* Value helpers                                                        */
	/* ------------------------------------------------------------------ */

	/** @param mixed $o @param mixed $d @return mixed */
	public static function g( $o, string $k, $d = null ) {
		if ( is_object( $o ) ) {
			return isset( $o->$k ) ? $o->$k : $d;
		}
		if ( is_array( $o ) ) {
			return array_key_exists( $k, $o ) ? $o[ $k ] : $d;
		}
		return $d;
	}

	/** @param mixed $o @param mixed $v */
	public static function s( &$o, string $k, $v ): void {
		if ( is_object( $o ) ) {
			$o->$k = $v;
			return;
		}
		if ( ! is_array( $o ) ) {
			$o = array();
		}
		$o[ $k ] = $v;
	}

	/** Deep copy that keeps classes. @param mixed $v @return mixed */
	public static function copy( $v ) {
		return is_scalar( $v ) || null === $v ? $v : unserialize( serialize( $v ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** addslashes() on every string, because update_post_meta() strips slashes (also inside objects). @param mixed $v @return mixed */
	public static function slash_deep( $v ) {
		if ( is_string( $v ) ) {
			return addslashes( $v );
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) {
				$v[ $k ] = self::slash_deep( $x );
			}
			return $v;
		}
		if ( is_object( $v ) ) {
			$c = clone $v;
			foreach ( get_object_vars( $c ) as $k => $x ) {
				$c->$k = self::slash_deep( $x );
			}
			return $c;
		}
		return $v;
	}

	private static function strip( string $s ): string {
		return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $s ) : strip_tags( $s );
	}

	/** @param mixed $v */
	private static function json( $v ): string {
		return (string) ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $v ) : json_encode( $v ) );
	}

	public static function hash( array $nodes ): string {
		return md5( serialize( $nodes ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function type( $node ): string {
		return (string) self::g( $node, 'type', '' );
	}

	public static function module_type( $node ): string {
		return 'module' === self::type( $node ) ? (string) self::g( self::g( $node, 'settings' ), 'type', '' ) : '';
	}

	private static function parent_of( $node ): string {
		return (string) self::g( $node, 'parent', '' );
	}

	/** @return string[] Child ids of a parent ('' = rows), in order. */
	public static function children( array $nodes, string $parent ): array {
		$out = array();
		foreach ( $nodes as $id => $n ) {
			if ( self::parent_of( $n ) === $parent ) {
				$out[ (string) $id ] = (int) self::g( $n, 'position', 0 );
			}
		}
		asort( $out );
		return array_map( 'strval', array_keys( $out ) );
	}

	/** Short text of a module for the outline. @param mixed $node */
	public static function preview( $node ): string {
		$s = self::g( $node, 'settings' );
		foreach ( array( 'heading', 'text', 'title', 'content', 'description', 'label', 'btn_text', 'button_text', 'html' ) as $k ) {
			$v = self::g( $s, $k );
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				$t = trim( preg_replace( '/\s+/', ' ', self::strip( $v ) ) );
				if ( '' !== $t ) {
					return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, 80 ) : substr( $t, 0, 80 );
				}
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Read                                                                 */
	/* ------------------------------------------------------------------ */

	/** Nested outline. @return array<int,array> */
	public static function outline( array $nodes, string $root, int $depth, bool $settings ): array {
		$ids = '' === $root ? self::children( $nodes, '' ) : ( isset( $nodes[ $root ] ) ? array( $root ) : array() );
		return self::outline_ids( $nodes, $ids, $depth, $settings );
	}

	private static function outline_ids( array $nodes, array $ids, int $depth, bool $settings ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$n   = $nodes[ $id ];
			$row = array( 'id' => $id, 'type' => self::type( $n ) );
			$m   = self::module_type( $n );
			if ( '' !== $m ) {
				$row['module'] = $m;
				$p             = self::preview( $n );
				if ( '' !== $p ) {
					$row['text'] = $p;
				}
			}
			if ( self::g( $n, 'global' ) ) {
				$row['global'] = true;
			}
			if ( $settings ) {
				$row['settings'] = self::g( $n, 'settings' );
			}
			$kids = self::children( $nodes, $id );
			if ( $kids ) {
				if ( $depth > 1 ) {
					$row['children'] = self::outline_ids( $nodes, $kids, $depth - 1, $settings );
				} else {
					$row['children_count'] = count( $kids );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Find nodes by module type and/or text. */
	public static function find( array $nodes, string $module, string $text, int $limit ): array {
		$out = array();
		foreach ( $nodes as $id => $n ) {
			if ( '' !== $module && self::module_type( $n ) !== $module ) {
				continue;
			}
			if ( '' !== $text && false === stripos( (string) self::json( self::g( $n, 'settings' ) ), $text ) ) {
				continue;
			}
			$path = array();
			$p    = self::parent_of( $n );
			while ( '' !== $p && isset( $nodes[ $p ] ) && count( $path ) < 10 ) {
				array_unshift( $path, $p );
				$p = self::parent_of( $nodes[ $p ] );
			}
			$row = array( 'id' => (string) $id, 'type' => self::type( $n ), 'path' => $path );
			if ( '' !== self::module_type( $n ) ) {
				$row['module'] = self::module_type( $n );
				$row['text']   = self::preview( $n );
			}
			$out[] = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	public static function subtree_ids( array $nodes, string $id ): array {
		$out = array( $id );
		foreach ( self::children( $nodes, $id ) as $c ) {
			$out = array_merge( $out, self::subtree_ids( $nodes, $c ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Write                                                                */
	/* ------------------------------------------------------------------ */

	/** Which node type a parent of this type accepts. */
	private static function child_type( string $parent_type ): string {
		$map = array( '' => 'row', 'row' => 'column-group', 'column-group' => 'column', 'column' => 'module' );
		return $map[ $parent_type ] ?? '';
	}

	private static function new_id( array $nodes, array $taken ): string {
		$chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
		do {
			$id = '';
			for ( $i = 0; $i < 12; $i++ ) {
				$id .= $chars[ random_int( 0, 35 ) ];
			}
		} while ( isset( $nodes[ $id ] ) || isset( $taken[ $id ] ) );
		return $id;
	}

	private static function renumber( array &$nodes, string $parent ): void {
		foreach ( self::children( $nodes, $parent ) as $i => $cid ) {
			self::s( $nodes[ $cid ], 'position', $i );
		}
	}

	/** Insert $id under $parent at $pos (null = end), renumbering the siblings. */
	private static function attach( array &$nodes, string $id, string $parent, ?int $pos ): void {
		$sibs = array_values( array_diff( self::children( $nodes, $parent ), array( $id ) ) );
		$pos  = null === $pos ? count( $sibs ) : max( 0, min( $pos, count( $sibs ) ) );
		array_splice( $sibs, $pos, 0, array( $id ) );
		self::s( $nodes[ $id ], 'parent', '' === $parent ? null : $parent );
		foreach ( $sibs as $i => $cid ) {
			self::s( $nodes[ $cid ], 'position', $i );
		}
	}

	/** Resolve "@ref" ids made by earlier operations. */
	private static function rid( string $v, array $refs ): string {
		return ( '' !== $v && '@' === $v[0] && isset( $refs[ substr( $v, 1 ) ] ) ) ? $refs[ substr( $v, 1 ) ] : $v;
	}

	/** Set a value in settings; "a.b.c" reaches into nested values. */
	private static function set_path( &$settings, string $path, $value ): void {
		$parts = explode( '.', $path );
		$last  = array_pop( $parts );
		$ref   = &$settings;
		foreach ( $parts as $p ) {
			$next = self::g( $ref, $p );
			if ( ! is_array( $next ) && ! is_object( $next ) ) {
				self::s( $ref, $p, array() );
			}
			if ( is_object( $ref ) ) {
				$ref = &$ref->$p;
			} else {
				$ref = &$ref[ $p ];
			}
		}
		self::s( $ref, $last, $value );
	}

	/** Replace text in every string of $v; returns the number of replacements. @param mixed $v */
	private static function replace_in( &$v, string $search, string $replace ): int {
		if ( is_string( $v ) ) {
			$n = 0;
			$v = str_replace( $search, $replace, $v, $n );
			return $n;
		}
		$total = 0;
		if ( is_array( $v ) ) {
			foreach ( $v as $k => &$x ) {
				$total += self::replace_in( $x, $search, $replace );
			}
		} elseif ( is_object( $v ) ) {
			foreach ( get_object_vars( $v ) as $k => $x ) {
				$total  += self::replace_in( $x, $search, $replace );
				$v->$k   = $x;
			}
		}
		return $total;
	}

	/**
	 * Apply operations in order. Throws InvalidArgumentException on the first invalid one; the caller works on a
	 * copy, so nothing is saved then.
	 *
	 * Ops: update {node, settings}, replace_text {search, replace, node?}, remove {node},
	 *      move {node, parent?, position?}, duplicate {node, parent?, position?, ref?},
	 *      add {parent, module, settings?, position?, ref?}.
	 *
	 * @return array<int,array> One result per operation.
	 */
	public static function apply( array &$nodes, array $ops ): array {
		if ( count( $ops ) > self::MAX_OPS ) {
			throw new \InvalidArgumentException( 'At most ' . self::MAX_OPS . ' operations per call.' );
		}
		$refs    = array();
		$results = array();
		$taken   = array();
		foreach ( array_values( $ops ) as $i => $op ) {
			$at   = 'Operation ' . $i . ': ';
			$kind = is_array( $op ) ? (string) ( $op['op'] ?? '' ) : '';
			$nid  = is_array( $op ) ? self::rid( (string) ( $op['node'] ?? '' ), $refs ) : '';
			if ( '' === $kind ) {
				throw new \InvalidArgumentException( $at . 'needs "op" (update, replace_text, remove, move, duplicate or add).' );
			}
			if ( 'replace_text' === $kind ) {
				$search = (string) ( $op['search'] ?? '' );
				if ( '' === $search ) {
					throw new \InvalidArgumentException( $at . 'replace_text needs "search".' );
				}
				$ids = '' === $nid ? array_keys( $nodes ) : ( isset( $nodes[ $nid ] ) ? self::subtree_ids( $nodes, $nid ) : null );
				if ( null === $ids ) {
					throw new \InvalidArgumentException( $at . 'node "' . $nid . '" was not found.' );
				}
				$count = 0;
				foreach ( $ids as $id ) {
					$s = self::g( $nodes[ $id ], 'settings' );
					if ( is_array( $s ) || is_object( $s ) ) {
						$count += self::replace_in( $s, $search, (string) ( $op['replace'] ?? '' ) );
						self::s( $nodes[ $id ], 'settings', $s );
					}
				}
				$results[] = array( 'op' => $kind, 'replacements' => $count );
				continue;
			}
			if ( 'add' === $kind ) {
				$parent = self::rid( (string) ( $op['parent'] ?? '' ), $refs );
				$module = (string) ( $op['module'] ?? '' );
				if ( ! isset( $nodes[ $parent ] ) || 'column' !== self::type( $nodes[ $parent ] ) ) {
					throw new \InvalidArgumentException( $at . 'add needs "parent" = the id of a column (a module lives inside a column). See beaver-get-layout for column ids.' );
				}
				if ( '' === $module ) {
					throw new \InvalidArgumentException( $at . 'add needs "module" (heading, rich-text, button, photo ...).' );
				}
				$base = new \stdClass();
				if ( is_callable( self::$defaults ) ) {
					$d = call_user_func( self::$defaults, $module );
					if ( null === $d ) {
						throw new \InvalidArgumentException( $at . 'unknown module "' . $module . '".' );
					}
					$base = $d;
				}
				$settings = is_object( $base ) ? clone $base : (object) $base;
				$settings->type = $module;
				foreach ( (array) ( $op['settings'] ?? array() ) as $k => $v ) {
					self::set_path( $settings, (string) $k, $v );
				}
				$id         = self::new_id( $nodes, $taken );
				$taken[ $id ] = true;
				$node       = new \stdClass();
				$node->node = $id;
				$node->type = 'module';
				$node->parent   = $parent;
				$node->position = 0;
				$node->settings = $settings;
				$node->global   = false;
				$nodes[ $id ]   = $node;
				self::attach( $nodes, $id, $parent, isset( $op['position'] ) ? (int) $op['position'] : null );
				if ( ! empty( $op['ref'] ) ) {
					$refs[ (string) $op['ref'] ] = $id;
				}
				$results[] = array( 'op' => $kind, 'node' => $id );
				continue;
			}
			if ( '' === $nid || ! isset( $nodes[ $nid ] ) ) {
				throw new \InvalidArgumentException( $at . 'node "' . $nid . '" was not found (see beaver-get-layout).' );
			}
			$node = $nodes[ $nid ];
			if ( 'update' === $kind ) {
				$set = $op['settings'] ?? null;
				if ( ! is_array( $set ) || ! $set ) {
					throw new \InvalidArgumentException( $at . 'update needs "settings" {name: value}.' );
				}
				$s = self::g( $node, 'settings' );
				if ( ! is_array( $s ) && ! is_object( $s ) ) {
					$s = new \stdClass();
				}
				foreach ( $set as $k => $v ) {
					if ( 'type' === $k && 'module' === self::type( $node ) ) {
						throw new \InvalidArgumentException( $at . 'the module type cannot be changed; add a new module instead.' );
					}
					self::set_path( $s, (string) $k, $v );
				}
				self::s( $nodes[ $nid ], 'settings', $s );
				$results[] = array( 'op' => $kind, 'node' => $nid, 'keys' => array_map( 'strval', array_keys( $set ) ) );
			} elseif ( 'remove' === $kind ) {
				$parent = self::parent_of( $node );
				if ( 'column' === self::type( $node ) && count( self::children( $nodes, $parent ) ) < 2 ) {
					throw new \InvalidArgumentException( $at . 'this is the only column of its group; remove the column group instead.' );
				}
				$gone = self::subtree_ids( $nodes, $nid );
				foreach ( $gone as $g ) {
					unset( $nodes[ $g ] );
				}
				self::renumber( $nodes, $parent );
				$results[] = array( 'op' => $kind, 'node' => $nid, 'removed' => count( $gone ) );
			} elseif ( 'move' === $kind ) {
				$parent = array_key_exists( 'parent', $op ) ? self::rid( (string) $op['parent'], $refs ) : self::parent_of( $node );
				$ptype  = '' === $parent ? '' : ( isset( $nodes[ $parent ] ) ? self::type( $nodes[ $parent ] ) : '?' );
				if ( '?' === $ptype || self::child_type( $ptype ) !== self::type( $node ) ) {
					throw new \InvalidArgumentException( $at . 'a ' . self::type( $node ) . ' cannot go there (row > column-group > column > module; rows are at the root, parent "").' );
				}
				if ( '' !== $parent && in_array( $parent, self::subtree_ids( $nodes, $nid ), true ) ) {
					throw new \InvalidArgumentException( $at . 'a node cannot move into itself.' );
				}
				$old = self::parent_of( $node );
				self::attach( $nodes, $nid, $parent, isset( $op['position'] ) ? (int) $op['position'] : null );
				if ( $old !== $parent ) {
					self::renumber( $nodes, $old );
				}
				$results[] = array( 'op' => $kind, 'node' => $nid );
			} elseif ( 'duplicate' === $kind ) {
				$parent = array_key_exists( 'parent', $op ) ? self::rid( (string) $op['parent'], $refs ) : self::parent_of( $node );
				$ptype  = '' === $parent ? '' : ( isset( $nodes[ $parent ] ) ? self::type( $nodes[ $parent ] ) : '?' );
				if ( '?' === $ptype || self::child_type( $ptype ) !== self::type( $node ) ) {
					throw new \InvalidArgumentException( $at . 'a ' . self::type( $node ) . ' cannot be copied there.' );
				}
				$map = array();
				foreach ( self::subtree_ids( $nodes, $nid ) as $old_id ) {
					$map[ $old_id ] = self::new_id( $nodes, $taken );
					$taken[ $map[ $old_id ] ] = true;
				}
				foreach ( $map as $old_id => $new ) {
					$c = self::copy( $nodes[ $old_id ] );
					self::s( $c, 'node', $new );
					if ( $old_id !== $nid ) {
						self::s( $c, 'parent', $map[ self::parent_of( $nodes[ $old_id ] ) ] );
					}
					$nodes[ $new ] = $c;
				}
				$pos = isset( $op['position'] ) ? (int) $op['position'] : ( (int) self::g( $node, 'position', 0 ) + 1 );
				self::attach( $nodes, $map[ $nid ], $parent, $pos );
				if ( ! empty( $op['ref'] ) ) {
					$refs[ (string) $op['ref'] ] = $map[ $nid ];
				}
				$results[] = array( 'op' => $kind, 'node' => $map[ $nid ], 'copied' => count( $map ) );
			} else {
				throw new \InvalidArgumentException( $at . 'unknown op "' . $kind . '".' );
			}
		}
		return $results;
	}
}
