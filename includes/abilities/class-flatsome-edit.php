<?php
/**
 * Flatsome theme / UX Builder editing: outline, find, and one write tool that runs many changes in one call.
 *
 * UX Builder keeps a page as shortcodes in post_content (see class-flatsome-tree.php), so these tools read and write
 * post_content through wp_update_post(): WordPress revisions apply and Undo in the Activity panel covers every
 * change. The page is parsed, changed and written back; whatever you do not touch stays byte for byte as it was.
 * A change is saved only if the result parses back to exactly the layout that was intended.
 *
 * Group "flatsome-edit" (Tools tab). Honours access levels and the activity log.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Flatsome_Edit {

	const GROUP = 'flatsome-edit';

	/** Write tools (for the access level "drafts only" and Undo). */
	const WRITE_TOOLS = array( 'flatsome-edit-post' );

	/** Containers Flatsome ships, used when its element registry cannot be asked. */
	const KNOWN_CONTAINERS = array( 'section', 'row', 'col', 'col_grid', 'ux_banner', 'ux_banner_grid', 'ux_slider', 'ux_stack', 'text_box', 'tabgroup', 'tab', 'accordion', 'accordion_item', 'ux_hotspot', 'featured_box', 'message_box', 'ux_image_box', 'ux_menu', 'testimonial', 'team_member', 'price_table', 'map' );

	public static function is_available(): bool {
		return ( 'flatsome' === get_template() || function_exists( 'add_ux_builder_shortcode' ) ) && class_exists( 'WPMCP_Flatsome_Tree' );
	}

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'Flatsome UX Builder edit',
				'description' => 'Outline, find and edit pages built with the Flatsome theme\'s UX Builder: change element settings and text, add / move / duplicate / remove sections, rows, columns and elements, in one call, with Undo',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$id = $h::s_int( 'ID of the page / post built with Flatsome UX Builder.' );

		WPMCP_Registry::add(
			self::GROUP,
			'flatsome-get-layout',
			array(
				'label'       => 'Flatsome: outline of a page',
				'description' => 'Outline of a UX Builder page: sections, rows, columns and elements (ux_banner, ux_image, button, ux_text ...) with ids, a short text preview and a "hash" for safe writes. Ids are paths such as "0.0.1" (first section > first row > second column) and are valid until the page changes. Start here, then use the ids with flatsome-edit-post.',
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
			'flatsome-get-node',
			array(
				'label'       => 'Flatsome: one element in full',
				'description' => 'Attributes (and HTML content for ux_text / ux_html / plain text) of one node, so you see the exact attribute names before changing them with flatsome-edit-post.',
				'properties'  => array(
					'id'   => $id,
					'node' => $h::s_str( 'Node id from flatsome-get-layout.' ),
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
			'flatsome-find',
			array(
				'label'       => 'Flatsome: find elements',
				'description' => 'Find elements by tag (button, ux_image, ux_banner, row, col, text ...) and/or text in their attributes or content. Returns ids.',
				'properties'  => array(
					'id'    => $id,
					'tag'   => $h::s_str( 'Element tag, e.g. button, ux_image, section. "text" = plain HTML text.' ),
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
			'flatsome-edit-post',
			array(
				'label'       => 'Flatsome: change a page (and its SCF/ACF fields) in one call',
				'description' => 'ONE call, ONE approval. "operations" run in order and are checked first; if any is invalid nothing is saved. Ids always refer to the page as flatsome-get-layout showed it, new elements can be named with "ref" and used later as "@ref". Operations: {"op":"update","node":"0.0.1","attrs":{"span":"4","bg_color":""}} (an empty value removes the attribute), {"op":"update","node":"0.0.1.0","content":"<p>New HTML</p>"} (ux_text, ux_html or plain text), {"op":"replace_text","search":"old","replace":"new","node":"optional id to limit it"}, {"op":"remove","node":"id"}, {"op":"move","node":"id","parent":"new parent id (\"\" = top level)","position":0}, {"op":"duplicate","node":"id","ref":"copy"}, {"op":"add","parent":"id or \"\"","tag":"section","attrs":{...},"children":[{"tag":"row","children":[{"tag":"col","attrs":{"span":"6"},"children":[{"tag":"ux_text","content":"<h2>Hi</h2>"},{"tag":"button","attrs":{"text":"Go","link":"/x"}}]}]}],"position":0} (builds a whole tree at once; tag "text" = plain HTML). Tags nested in the same tag are named row_inner, col_inner ... for you. Optional "fields" write SCF/ACF values of the same post. The page is saved as a WordPress revision and Undo in the Activity panel covers it.',
				'properties'  => array(
					'id'            => $id,
					'operations'    => array( 'type' => 'array', 'description' => 'Operations, max 200.', 'items' => array( 'type' => 'object' ) ),
					'fields'        => $h::s_obj( 'SCF/ACF values of this post: field name (or key) => value.' ),
					'expected_hash' => $h::s_str( 'Optional. The "hash" from flatsome-get-layout: refused if the page changed since.' ),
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

	/** Container / leaf for the "add" operation, asked from Flatsome's own element registry when it is loaded. */
	public static function element_kind( string $tag ): ?string {
		try {
			if ( function_exists( 'ux_builder' ) ) {
				$els = ux_builder( 'elements' );
				if ( is_object( $els ) && method_exists( $els, 'exists' ) ) {
					if ( ! $els->exists( $tag ) ) {
						return null;
					}
					$data = $els->get( $tag );
					return is_array( $data ) && ! empty( $data['type'] ) ? 'container' : 'leaf';
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return in_array( $tag, self::KNOWN_CONTAINERS, true ) ? 'container' : 'leaf';
	}

	/** @return array{content:string,hash:string,roots:array}|WP_Error */
	private static function load( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return WPMCP_Helpers::error( 'flatsome_not_found', 'Post ' . $id . ' was not found.', 404 );
		}
		$content = (string) $post->post_content;
		try {
			$roots = WPMCP_Flatsome_Tree::parse( $content );
		} catch ( \InvalidArgumentException $e ) {
			return WPMCP_Helpers::error( 'flatsome_unreadable', $e->getMessage() . ' Nothing was changed; fix it in UX Builder first.', 409 );
		}
		return array( 'content' => $content, 'hash' => md5( $content ), 'roots' => $roots );
	}

	public static function get_layout( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$root = (string) ( $input['root'] ?? '' );
		if ( '' !== $root && ! isset( WPMCP_Flatsome_Tree::index( $data['roots'] )[ $root ] ) ) {
			return WPMCP_Helpers::error( 'flatsome_node_missing', 'Node "' . $root . '" was not found.', 404 );
		}
		$depth = max( 1, min( 12, (int) WPMCP_Helpers::arg( $input, 'depth', 6 ) ) );
		$out   = array(
			'id'     => $id,
			'title'  => get_the_title( $id ),
			'status' => get_post_status( $id ),
			'hash'   => $data['hash'],
			'nodes'  => count( WPMCP_Flatsome_Tree::index( $data['roots'] ) ),
			'layout' => WPMCP_Flatsome_Tree::outline( $data['roots'], $root, $depth, ! empty( $input['attrs'] ) ),
		);
		if ( ! $out['nodes'] || false === strpos( $data['content'], '[' ) ) {
			$out['note'] = 'This page has no UX Builder shortcodes yet. Add them with flatsome-edit-post ("add").';
		}
		return $out;
	}

	public static function get_node( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$nid = (string) ( $input['node'] ?? '' );
		$map = WPMCP_Flatsome_Tree::index( $data['roots'] );
		if ( ! isset( $map[ $nid ] ) ) {
			return WPMCP_Helpers::error( 'flatsome_node_missing', 'Node "' . $nid . '" was not found.', 404 );
		}
		return array( 'id' => $id, 'node' => WPMCP_Flatsome_Tree::describe( $map[ $nid ], $nid ) );
	}

	public static function find( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$limit = max( 1, min( 200, (int) WPMCP_Helpers::arg( $input, 'limit', 50 ) ) );
		$found = WPMCP_Flatsome_Tree::find( $data['roots'], (string) ( $input['tag'] ?? '' ), (string) ( $input['text'] ?? '' ), $limit );
		return array( 'id' => $id, 'count' => count( $found ), 'nodes' => $found );
	}

	public static function edit_post( array $input ) {
		$id     = absint( $input['id'] ?? 0 );
		$ops    = isset( $input['operations'] ) && is_array( $input['operations'] ) ? array_values( $input['operations'] ) : array();
		$fields = isset( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array();
		$dry    = ! empty( $input['dry_run'] );
		if ( ! $ops && ! $fields ) {
			return WPMCP_Helpers::error( 'flatsome_nothing', 'Give "operations" and/or "fields".' );
		}
		if ( $fields ) {
			if ( ! class_exists( 'WPMCP_Fields' ) || ! function_exists( 'acf_get_fields' ) ) {
				return WPMCP_Helpers::error( 'flatsome_no_fields', 'SCF/ACF is not active, so "fields" cannot be written.' );
			}
			if ( ! WPMCP_Fields::can_write_target( array( 'target' => $id ) ) ) {
				return WPMCP_Helpers::error( 'flatsome_forbidden', 'You may not change the fields of post ' . $id . '. Nothing was changed.', 403 );
			}
		}

		$out     = array( 'id' => $id, 'dry_run' => $dry, 'saved' => false );
		$new     = null;
		$data    = null;
		if ( $ops ) {
			$data = self::load( $id );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! empty( $input['expected_hash'] ) && (string) $input['expected_hash'] !== $data['hash'] ) {
				return WPMCP_Helpers::error( 'flatsome_conflict', 'The page changed since you read it (hash differs), so nothing was changed. Read it again with flatsome-get-layout.', 409 );
			}
			$roots                    = $data['roots'];
			WPMCP_Flatsome_Tree::$kind = array( __CLASS__, 'element_kind' );
			try {
				$out['results'] = WPMCP_Flatsome_Tree::apply( $roots, $ops );
				$new            = WPMCP_Flatsome_Tree::serialize( $roots );
				// Proof: the text we are about to save must read back as the layout we built.
				if ( WPMCP_Flatsome_Tree::signature( WPMCP_Flatsome_Tree::parse( $new ) ) !== WPMCP_Flatsome_Tree::signature( $roots ) ) {
					throw new \InvalidArgumentException( 'The result would not read back as the intended layout.' );
				}
			} catch ( \InvalidArgumentException $e ) {
				return WPMCP_Helpers::error( 'flatsome_invalid', $e->getMessage() . ' Nothing was changed.' );
			}
			$out['nodes'] = count( WPMCP_Flatsome_Tree::index( $roots ) );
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
				$guard = WPMCP_Helpers::unfiltered_guard( $data['content'], $new );
				if ( is_wp_error( $guard ) ) {
					return $guard;
				}
				$res = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $new ) ), true );
				if ( is_wp_error( $res ) || ! $res ) {
					return WPMCP_Helpers::error( 'flatsome_save_failed', 'WordPress could not save the page: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'unknown error' ) );
				}
				$out['saved'] = true;
				$out['hash']  = md5( $new );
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
}
