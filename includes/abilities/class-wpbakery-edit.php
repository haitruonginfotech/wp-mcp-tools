<?php
/**
 * WPBakery Page Builder editing: outline, find, and one write tool that runs many changes in one call.
 *
 * WPBakery keeps a page as shortcodes in post_content:
 *   [vc_row css=".vc_custom_1{padding-top:20px !important;}"][vc_column width="1/2"][vc_column_text]<p>Hi</p>[/vc_column_text][/vc_column][/vc_row]
 * This class uses the same layout engine as the Flatsome tools (class-flatsome-tree.php) with WPBakery's own rules: a row inside a
 * column is vc_row_inner and its columns vc_column_inner, HTML elements (vc_column_text, vc_message, vc_toggle ...) hold HTML, and
 * vc_raw_html / vc_raw_js keep their code encoded (base64 of the URL-encoded text); here it is shown and written as plain text.
 * Whatever is not changed is written back byte for byte. A change is saved only if the result parses back to the intended layout.
 *
 * After saving, the page's design CSS (the "css" attribute: padding, background, border ...) is rebuilt the way WPBakery does on its
 * own save, and the page is marked as built with the WPBakery backend editor.
 *
 * Group "wpbakery-edit" (Tools tab). Honours access levels, the activity log and Undo.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Wpbakery_Edit {

	const GROUP = 'wpbakery-edit';

	/** Write tools (for the access level "drafts only" and Undo). */
	const WRITE_TOOLS = array( 'wpbakery-edit-post' );

	/** Elements whose content is HTML (never parsed as child elements). */
	const RAW_TAGS = array( 'vc_column_text', 'vc_raw_html', 'vc_raw_js', 'vc_message', 'vc_toggle', 'vc_cta', 'vc_hoverbox', 'vc_gutenberg' );

	/** Elements that keep their content encoded. */
	const CODED_TAGS = array( 'vc_raw_html', 'vc_raw_js' );

	/** Containers WPBakery ships, used when its element map cannot be asked. */
	const KNOWN_CONTAINERS = array( 'vc_section', 'vc_row', 'vc_row_inner', 'vc_column', 'vc_column_inner', 'vc_tta_tabs', 'vc_tta_tour', 'vc_tta_accordion', 'vc_tta_pageable', 'vc_tta_section', 'vc_tabs', 'vc_tour', 'vc_accordion', 'vc_tab', 'vc_accordion_tab', 'vc_flexbox_container', 'vc_flexbox_container_item' );

	private static $stamp = 0;

	public static function is_available(): bool {
		return ( defined( 'WPB_VC_VERSION' ) || class_exists( 'Vc_Manager' ) || function_exists( 'vc_map' ) ) && class_exists( 'WPMCP_Flatsome_Tree' );
	}

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'WPBakery edit',
				'description' => 'Outline, find and edit pages built with WPBakery Page Builder: change element settings and text, add / move / duplicate / remove rows, columns and elements, in one call, with Undo',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$id = $h::s_int( 'ID of the page / post built with WPBakery.' );

		WPMCP_Registry::add(
			self::GROUP,
			'wpbakery-get-layout',
			array(
				'label'       => 'WPBakery: outline of a page',
				'description' => 'Outline of a WPBakery page: sections, rows, columns and elements (vc_column_text, vc_single_image, vc_btn, vc_custom_heading ...) with ids, a short text preview and a "hash" for safe writes. Ids are paths such as "0.0.1" (first row > first column > second element) and are valid until the page changes. Start here, then use the ids with wpbakery-edit-post.',
				'properties'  => array(
					'id'    => $id,
					'root'  => $h::s_str( 'Only this node and its children (id). Default: whole page.' ),
					'depth' => $h::s_int( 'Levels to show (1-12). Default 6.', array( 'minimum' => 1, 'maximum' => 12 ) ),
					'attrs' => $h::s_bool( 'Include every element\'s attributes (large). Default false.' ),
				),
				'required'    => array( 'id' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'get_layout' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wpbakery-get-node',
			array(
				'label'       => 'WPBakery: one element in full',
				'description' => 'Attributes (and HTML content for vc_column_text, vc_raw_html (decoded), vc_message ... and plain text) of one node, so you see the exact attribute names before changing them with wpbakery-edit-post.',
				'properties'  => array(
					'id'   => $id,
					'node' => $h::s_str( 'Node id from wpbakery-get-layout.' ),
				),
				'required'    => array( 'id', 'node' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'get_node' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wpbakery-find',
			array(
				'label'       => 'WPBakery: find elements',
				'description' => 'Find elements by tag (vc_btn, vc_single_image, vc_row, vc_column_text ...) and/or text in their attributes or content. Returns ids.',
				'properties'  => array(
					'id'    => $id,
					'tag'   => $h::s_str( 'Element tag, e.g. vc_btn, vc_single_image, vc_row. "text" = plain HTML text between elements.' ),
					'text'  => $h::s_str( 'Text to look for (case-insensitive).' ),
					'limit' => $h::s_int( 'Max results (1-200). Default 50.', array( 'minimum' => 1, 'maximum' => 200 ) ),
				),
				'required'    => array( 'id' ),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'find' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'wpbakery-edit-post',
			array(
				'label'       => 'WPBakery: change a page (and its SCF/ACF fields) in one call',
				'description' => 'ONE call, ONE approval. "operations" run in order and are checked first; if any is invalid nothing is saved. Ids always refer to the page as wpbakery-get-layout showed it, new elements can be named with "ref" and used later as "@ref". Operations: {"op":"update","node":"0.0.1","attrs":{"width":"1/3","el_class":""}} (an empty value removes the attribute), {"op":"update","node":"0.0.1.0","content":"<p>New HTML</p>"} (vc_column_text, vc_raw_html, vc_message ... or plain text), {"op":"replace_text","search":"old","replace":"new","node":"optional id to limit it"}, {"op":"remove","node":"id"}, {"op":"move","node":"id","parent":"new parent id (\"\" = top level)","position":0}, {"op":"duplicate","node":"id","ref":"copy"}, {"op":"add","parent":"id or \"\"","tag":"vc_row","children":[{"tag":"vc_column","attrs":{"width":"1/2"},"children":[{"tag":"vc_column_text","content":"<h2>Hi</h2>"},{"tag":"vc_btn","attrs":{"title":"Go","link":"url:%2Fcontact|title:Contact|target:%20_blank|"}}]}],"position":0} (builds a whole tree at once). A row inside a column is named vc_row_inner (its columns vc_column_inner) for you. Design options: give "css" as plain declarations, e.g. {"css":"padding-top: 40px; background-color: #f5f5f5"}, and the .vc_custom_ class is made for you; WPBakery\'s own value looks like ".vc_custom_1700000000000{padding-top: 40px !important;}". Links use WPBakery\'s format "url:<encoded address>|title:<text>|target:%20_blank|". Optional "fields" write SCF/ACF values of the same post. The page is saved as a WordPress revision, its design CSS is rebuilt, and Undo in the Activity panel covers it. Code in vc_raw_html / vc_raw_js needs the unfiltered_html capability.',
				'properties'  => array(
					'id'            => $id,
					'operations'    => array( 'type' => 'array', 'description' => 'Operations, max 200.', 'items' => array( 'type' => 'object' ) ),
					'fields'        => $h::s_obj( 'SCF/ACF values of this post: field name (or key) => value.' ),
					'expected_hash' => $h::s_str( 'Optional. The "hash" from wpbakery-get-layout: refused if the page changed since.' ),
					'dry_run'       => $h::s_bool( 'Check and report what would change without saving.' ),
				),
				'required'    => array( 'id' ),
				'capability'  => array( __CLASS__, 'can_edit' ),
				'callback'    => array( __CLASS__, 'edit_post' ),
			)
		);
	}

	/** @param mixed $input */
	public static function can_edit( $input = null ): bool {
		$id = absint( is_array( $input ) ? ( $input['id'] ?? 0 ) : 0 );
		return $id > 0 && current_user_can( 'edit_post', $id );
	}

	/** Container / leaf for the "add" operation, asked from WPBakery's own element map when it is loaded. */
	public static function element_kind( string $tag ): ?string {
		try {
			if ( class_exists( 'WPBMap' ) && method_exists( 'WPBMap', 'getShortCode' ) ) {
				$s = WPBMap::getShortCode( $tag );
				if ( is_array( $s ) && $s ) {
					return ! empty( $s['is_container'] ) || ! empty( $s['as_parent'] ) ? 'container' : 'leaf';
				}
				if ( ! in_array( $tag, self::KNOWN_CONTAINERS, true ) && 0 !== strpos( $tag, 'vc_' ) ) {
					return null; // Not a WPBakery element and not mapped: refuse it, a typo would break the page.
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return in_array( $tag, self::KNOWN_CONTAINERS, true ) ? 'container' : 'leaf';
	}

	/** Dialect for the layout engine. */
	public static function profile(): array {
		return array(
			'label'       => 'WPBakery',
			'layout_tool' => 'wpbakery-get-layout',
			'raw'         => self::RAW_TAGS,
			'raw_wrap'    => array( '', '' ),
			'newline'     => false,
			'inner'       => array( 'vc_row', 'vc_column' ),
			'codec'       => array(
				'tags'   => self::CODED_TAGS,
				'decode' => static function ( string $s ): string {
					return rawurldecode( (string) base64_decode( wp_strip_all_tags( $s ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				},
				'encode' => static function ( string $s ): string {
					return base64_encode( rawurlencode( $s ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				},
			),
		);
	}

	/** Runs $fn with the WPBakery dialect, then puts the engine back as it was. @return mixed */
	private static function with_profile( callable $fn ) {
		$old_p = WPMCP_Flatsome_Tree::$profile;
		$old_k = WPMCP_Flatsome_Tree::$kind;
		WPMCP_Flatsome_Tree::$profile = self::profile();
		WPMCP_Flatsome_Tree::$kind    = array( __CLASS__, 'element_kind' );
		try {
			return $fn();
		} finally {
			WPMCP_Flatsome_Tree::$profile = $old_p;
			WPMCP_Flatsome_Tree::$kind    = $old_k;
		}
	}

	/** @return array{content:string,hash:string,roots:array}|WP_Error */
	private static function load( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return WPMCP_Helpers::error( 'wpbakery_not_found', 'Post ' . $id . ' was not found.', 404 );
		}
		$content = (string) $post->post_content;
		try {
			$roots = self::with_profile(
				static function () use ( $content ) {
					return WPMCP_Flatsome_Tree::parse( $content );
				}
			);
		} catch ( \InvalidArgumentException $e ) {
			return WPMCP_Helpers::error( 'wpbakery_unreadable', $e->getMessage() . ' Nothing was changed; fix it in WPBakery first.', 409 );
		}
		return array( 'content' => $content, 'hash' => md5( $content ), 'roots' => $roots );
	}

	public static function get_layout( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$root  = (string) ( $input['root'] ?? '' );
		$depth = max( 1, min( 12, (int) WPMCP_Helpers::arg( $input, 'depth', 6 ) ) );
		$attrs = ! empty( $input['attrs'] );
		$r     = self::with_profile(
			static function () use ( $data, $root, $depth, $attrs ) {
				$idx = WPMCP_Flatsome_Tree::index( $data['roots'] );
				if ( '' !== $root && ! isset( $idx[ $root ] ) ) {
					return null;
				}
				return array( count( $idx ), WPMCP_Flatsome_Tree::outline( $data['roots'], $root, $depth, $attrs ) );
			}
		);
		if ( null === $r ) {
			return WPMCP_Helpers::error( 'wpbakery_node_missing', 'Node "' . $root . '" was not found.', 404 );
		}
		$out = array(
			'id'     => $id,
			'title'  => get_the_title( $id ),
			'status' => get_post_status( $id ),
			'hash'   => $data['hash'],
			'nodes'  => $r[0],
			'layout' => $r[1],
		);
		if ( ! $r[0] || false === strpos( $data['content'], '[vc_' ) ) {
			$out['note'] = 'This page has no WPBakery shortcodes yet. Add them with wpbakery-edit-post ("add").';
		}
		return $out;
	}

	public static function get_node( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$nid  = (string) ( $input['node'] ?? '' );
		$node = self::with_profile(
			static function () use ( $data, $nid ) {
				$map = WPMCP_Flatsome_Tree::index( $data['roots'] );
				return isset( $map[ $nid ] ) ? WPMCP_Flatsome_Tree::describe( $map[ $nid ], $nid ) : null;
			}
		);
		if ( null === $node ) {
			return WPMCP_Helpers::error( 'wpbakery_node_missing', 'Node "' . $nid . '" was not found.', 404 );
		}
		return array( 'id' => $id, 'node' => $node );
	}

	public static function find( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$limit = max( 1, min( 200, (int) WPMCP_Helpers::arg( $input, 'limit', 50 ) ) );
		$found = self::with_profile(
			static function () use ( $data, $input, $limit ) {
				return WPMCP_Flatsome_Tree::find( $data['roots'], (string) ( $input['tag'] ?? '' ), (string) ( $input['text'] ?? '' ), $limit );
			}
		);
		return array( 'id' => $id, 'count' => count( $found ), 'nodes' => $found );
	}

	/**
	 * "css": "padding-top: 40px; color: red" -> ".vc_custom_<unique>{padding-top: 40px !important;color: red !important;}".
	 * A value that already has a selector is left alone.
	 */
	public static function normalize_css( string $v ): string {
		$v = trim( $v );
		if ( '' === $v || '.' === $v[0] || false !== strpos( $v, '{' ) ) {
			return $v;
		}
		$decl = array();
		foreach ( explode( ';', $v ) as $d ) {
			$d = trim( $d );
			if ( '' === $d || false === strpos( $d, ':' ) ) {
				continue;
			}
			$d = preg_replace( '/\s*!important\s*$/i', '', $d );
			$d = str_replace( array( '"', '{', '}' ), '', $d );
			$decl[] = $d . ' !important;';
		}
		if ( ! $decl ) {
			return '';
		}
		$ms = (int) ( microtime( true ) * 1000 ) + ( self::$stamp++ );
		return '.vc_custom_' . $ms . '{' . implode( '', $decl ) . '}';
	}

	/** Gives every "css" attribute in the operations its .vc_custom_ class. */
	public static function prepare_ops( array $ops ): array {
		$walk = static function ( $spec ) use ( &$walk ) {
			if ( ! is_array( $spec ) ) {
				return $spec;
			}
			if ( isset( $spec['attrs'] ) && is_array( $spec['attrs'] ) && isset( $spec['attrs']['css'] ) && is_string( $spec['attrs']['css'] ) ) {
				$spec['attrs']['css'] = WPMCP_Wpbakery_Edit::normalize_css( $spec['attrs']['css'] );
			}
			if ( isset( $spec['children'] ) && is_array( $spec['children'] ) ) {
				foreach ( $spec['children'] as $i => $c ) {
					$spec['children'][ $i ] = $walk( $c );
				}
			}
			return $spec;
		};
		return array_map( $walk, $ops );
	}

	/** Code the account may not write: the encoded content of vc_raw_html / vc_raw_js. @return string[] */
	private static function code_of( array $roots ): array {
		$out = array();
		foreach ( WPMCP_Flatsome_Tree::index( $roots ) as $n ) {
			if ( 'tag' === $n->kind && in_array( $n->tag, self::CODED_TAGS, true ) ) {
				$out[] = $n->tag . '|' . (string) $n->raw;
			}
		}
		return $out;
	}

	public static function edit_post( array $input ) {
		$id     = absint( $input['id'] ?? 0 );
		$ops    = isset( $input['operations'] ) && is_array( $input['operations'] ) ? array_values( $input['operations'] ) : array();
		$fields = isset( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array();
		$dry    = ! empty( $input['dry_run'] );
		if ( ! $ops && ! $fields ) {
			return WPMCP_Helpers::error( 'wpbakery_nothing', 'Give "operations" and/or "fields".' );
		}
		if ( $fields ) {
			if ( ! class_exists( 'WPMCP_Fields' ) || ! function_exists( 'acf_get_fields' ) ) {
				return WPMCP_Helpers::error( 'wpbakery_no_fields', 'SCF/ACF is not active, so "fields" cannot be written.' );
			}
			if ( ! WPMCP_Fields::can_write_target( array( 'target' => $id ) ) ) {
				return WPMCP_Helpers::error( 'wpbakery_forbidden', 'You may not change the fields of post ' . $id . '. Nothing was changed.', 403 );
			}
		}

		$out  = array( 'id' => $id, 'dry_run' => $dry, 'saved' => false );
		$new  = null;
		$data = null;
		if ( $ops ) {
			$data = self::load( $id );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! empty( $input['expected_hash'] ) && (string) $input['expected_hash'] !== $data['hash'] ) {
				return WPMCP_Helpers::error( 'wpbakery_conflict', 'The page changed since you read it (hash differs), so nothing was changed. Read it again with wpbakery-get-layout.', 409 );
			}
			$roots  = $data['roots'];
			$ops    = self::prepare_ops( $ops );
			$before = self::with_profile(
				static function () use ( $roots ) {
					return WPMCP_Wpbakery_Edit::code_of( $roots );
				}
			);
			try {
				$res            = self::with_profile(
					static function () use ( &$roots, $ops ) {
						$results = WPMCP_Flatsome_Tree::apply( $roots, $ops );
						$text    = WPMCP_Flatsome_Tree::serialize( $roots );
						// Proof: the text we are about to save must read back as the layout we built.
						if ( WPMCP_Flatsome_Tree::signature( WPMCP_Flatsome_Tree::parse( $text ) ) !== WPMCP_Flatsome_Tree::signature( $roots ) ) {
							throw new \InvalidArgumentException( 'The result would not read back as the intended layout.' );
						}
						return array( $results, $text, count( WPMCP_Flatsome_Tree::index( $roots ) ), WPMCP_Wpbakery_Edit::code_of( $roots ) );
					}
				);
				$out['results'] = $res[0];
				$new            = $res[1];
				$out['nodes']   = $res[2];
				if ( $res[3] !== $before && ! current_user_can( 'unfiltered_html' ) ) {
					throw new \InvalidArgumentException( 'Changing the code in vc_raw_html / vc_raw_js needs the unfiltered_html capability, which this account does not have.' );
				}
			} catch ( \InvalidArgumentException $e ) {
				return WPMCP_Helpers::error( 'wpbakery_invalid', $e->getMessage() . ' Nothing was changed.' );
			}
		}

		if ( $dry ) {
			if ( $fields ) {
				$out['fields_note'] = 'dry_run: the fields were not written.';
			}
			return $out;
		}

		if ( $ops ) {
			if ( $new === $data['content'] ) {
				$out['note'] = 'Nothing to change in the layout.';
			} else {
				$res = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $new ) ), true );
				if ( is_wp_error( $res ) || ! $res ) {
					return WPMCP_Helpers::error( 'wpbakery_save_failed', 'WordPress could not save the page: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'unknown error' ) );
				}
				$out['saved'] = true;
				$out['hash']  = md5( $new );
				self::after_save( $id, $new );
			}
		}
		if ( $fields ) {
			$res = WPMCP_Fields::update_fields( array( 'target' => $id, 'fields' => $fields ) );
			if ( is_wp_error( $res ) ) {
				$out['fields_error'] = $res->get_error_message();
			} else {
				$out['fields'] = $res;
				$out['saved']  = true;
			}
		}
		return $out;
	}

	/** Rebuilds the design CSS the way WPBakery does on save, and marks the page as a WPBakery page. */
	public static function after_save( int $id, string $content ): void {
		if ( false !== strpos( $content, '[vc_row' ) || false !== strpos( $content, '[vc_section' ) ) {
			if ( '' === (string) get_post_meta( $id, '_wpb_vc_js_status', true ) ) {
				update_post_meta( $id, '_wpb_vc_js_status', 'true' );
			}
		}
		try {
			if ( function_exists( 'wpbakery' ) ) {
				$wb = wpbakery();
				if ( is_object( $wb ) && method_exists( $wb, 'buildShortcodesCss' ) ) {
					foreach ( array( 'default', 'custom' ) as $type ) {
						$wb->buildShortcodesCss( $id, $type );
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // The page is saved; WPBakery rebuilds the CSS the next time it is opened in the editor.
		}
	}
}
