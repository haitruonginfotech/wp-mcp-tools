<?php
/**
 * Beaver Builder editing: outline, find, and one write tool that runs many changes in one call.
 *
 * Beaver Builder keeps a page in two meta keys, `_fl_builder_data` (published layout, what visitors see) and
 * `_fl_builder_draft` (what its editor opens). Both hold the same flat map of nodes (see class-beaver-tree.php).
 * These tools change the published layout and keep the draft in step, so the editor opens what you changed.
 * If the editor holds unpublished changes (draft differs from published) the write is refused, so a human's
 * work in the editor is never overwritten.
 *
 * Group "beaver-edit" (Tools tab). Honours access levels, the activity log and Undo.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Beaver_Edit {

	const GROUP     = 'beaver-edit';
	const PUBLISHED = '_fl_builder_data';
	const DRAFT     = '_fl_builder_draft';
	const ENABLED   = '_fl_builder_enabled';

	/** Write tools (for the access level "drafts only" and Undo). */
	const WRITE_TOOLS = array( 'beaver-edit-post' );

	public static function is_available(): bool {
		return ( defined( 'FL_BUILDER_VERSION' ) || class_exists( 'FLBuilderModel' ) ) && class_exists( 'WPMCP_Beaver_Tree' );
	}

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'Beaver Builder edit',
				'description' => 'Outline, find and edit Beaver Builder pages: change settings and text, add / move / duplicate / remove rows, columns and modules, in one call, with Undo',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		$id = $h::s_int( 'ID of the page / post built with Beaver Builder.' );

		WPMCP_Registry::add(
			self::GROUP,
			'beaver-get-layout',
			array(
				'label'       => 'Beaver Builder: outline of a page',
				'description' => 'Outline of a Beaver Builder page: rows, column groups, columns and modules with their ids, module type (heading, rich-text, photo, button ...) and a short text preview, plus a "hash" for safe writes and whether the editor holds unpublished changes. Start here, then use the ids with beaver-edit-post.',
				'properties'  => array(
					'id'       => $id,
					'root'     => $h::s_str( 'Only this node and its children (node id). Default: whole page.' ),
					'depth'    => $h::s_int( 'Levels to show (1-12). Default 6.', array( 'minimum' => 1, 'maximum' => 12 ) ),
					'settings' => $h::s_bool( 'Include every node\'s settings (large). Default false.' ),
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
			'beaver-get-node',
			array(
				'label'       => 'Beaver Builder: one node in full',
				'description' => 'Full settings of one node, so you see the exact setting names before you change them with beaver-edit-post.',
				'properties'  => array(
					'id'       => $id,
					'node'     => $h::s_str( 'Node id.' ),
					'children' => $h::s_bool( 'Include the nodes below it. Default false.' ),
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
			'beaver-find',
			array(
				'label'       => 'Beaver Builder: find nodes',
				'description' => 'Find nodes of a page by module type (heading, rich-text, photo, button, info-box ...) and/or text in their settings. Returns ids with the path of parent ids.',
				'properties'  => array(
					'id'     => $id,
					'module' => $h::s_str( 'Module type, e.g. heading, rich-text, photo.' ),
					'text'   => $h::s_str( 'Text to look for in the settings (case-insensitive).' ),
					'limit'  => $h::s_int( 'Max results (1-200). Default 50.', array( 'minimum' => 1, 'maximum' => 200 ) ),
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
			'beaver-edit-post',
			array(
				'label'       => 'Beaver Builder: change a page (and its SCF/ACF fields) in one call',
				'description' => 'ONE call, ONE approval. "operations" run in order on the page layout and are checked first; if any is invalid nothing is saved. Operations: {"op":"update","node":"id","settings":{"heading":"New","typography.font_size.length":"40"}} (names with dots reach into nested values), {"op":"replace_text","search":"old","replace":"new","node":"optional id to limit it"}, {"op":"remove","node":"id"}, {"op":"move","node":"id","parent":"new parent id (\"\" for a row)","position":0}, {"op":"duplicate","node":"id","ref":"copy"} (copies a row / column / module with everything below it; later operations may use "@copy" as an id; the quickest way to make a new row or card), {"op":"add","parent":"column id","module":"heading","settings":{...},"position":0} (a new module in a column). Rows, column groups and columns are made by duplicating one, not from nothing. Optional "fields" write SCF/ACF values of the same post. Use beaver-get-layout for ids and beaver-get-node for exact setting names. The editor must not hold unpublished changes. Undo in the Activity panel covers the layout.',
				'properties'  => array(
					'id'            => $id,
					'operations'    => array( 'type' => 'array', 'description' => 'Operations, max 200.', 'items' => array( 'type' => 'object' ) ),
					'fields'        => $h::s_obj( 'SCF/ACF values of this post: field name (or key) => value.' ),
					'expected_hash' => $h::s_str( 'Optional. The "hash" from beaver-get-layout: refused if the page changed since.' ),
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

	/* ------------------------------------------------------------------ */
	/* Load / save                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array{nodes:array,hash:string,draft_differs:bool,had_published:bool,had_draft:bool}|WP_Error
	 */
	private static function load( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return WPMCP_Helpers::error( 'beaver_not_found', 'Post ' . $id . ' was not found.', 404 );
		}
		if ( ! get_post_meta( $id, self::ENABLED, true ) && ! metadata_exists( 'post', $id, self::PUBLISHED ) && ! metadata_exists( 'post', $id, self::DRAFT ) ) {
			return WPMCP_Helpers::error( 'beaver_not_builder', 'Post ' . $id . ' was not built with Beaver Builder.', 409 );
		}
		$pub   = get_post_meta( $id, self::PUBLISHED, true );
		$draft = get_post_meta( $id, self::DRAFT, true );
		foreach ( array( $pub, $draft ) as $v ) {
			if ( '' !== $v && ! is_array( $v ) ) {
				return WPMCP_Helpers::error( 'beaver_corrupt', 'The Beaver Builder data of post ' . $id . ' cannot be read, so nothing was changed.', 409 );
			}
		}
		$has_pub   = is_array( $pub ) && $pub;
		$has_draft = is_array( $draft ) && $draft;
		$nodes     = $has_pub ? $pub : ( $has_draft ? $draft : array() );
		return array(
			'nodes'         => $nodes,
			'hash'          => WPMCP_Beaver_Tree::hash( $nodes ),
			'draft_differs' => $has_pub && $has_draft && WPMCP_Beaver_Tree::hash( $pub ) !== WPMCP_Beaver_Tree::hash( $draft ),
			'had_published' => $has_pub,
			'had_draft'     => metadata_exists( 'post', $id, self::DRAFT ),
		);
	}

	/** Forget Beaver Builder's generated CSS / JS of a post so it is rebuilt on the next view. */
	public static function flush( int $id ): bool {
		clean_post_cache( $id );
		$done = false;
		try {
			if ( class_exists( 'FLBuilderModel' ) ) {
				if ( method_exists( 'FLBuilderModel', 'delete_all_asset_cache' ) ) {
					FLBuilderModel::delete_all_asset_cache( $id );
					$done = true;
				} elseif ( method_exists( 'FLBuilderModel', 'delete_asset_cache_for_all_posts' ) ) {
					FLBuilderModel::delete_asset_cache_for_all_posts();
					$done = true;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Beaver Builder rebuilds on the next editor save or "Clear cache" anyway.
		}
		do_action( 'wpmcp_beaver_saved', $id );
		return $done;
	}

	/** Called by Undo after it put old layout data back. */
	public static function after_restore( int $id ): void {
		self::flush( $id );
	}

	private static function save( int $id, array $nodes, bool $had_draft, bool $had_published ): bool {
		// update_post_meta() strips slashes, also inside objects, and changes the object it is given: so every write
		// gets its own freshly slashed copy.
		update_post_meta( $id, self::PUBLISHED, WPMCP_Beaver_Tree::slash_deep( $nodes ) );
		if ( $had_draft || ! $had_published ) {
			update_post_meta( $id, self::DRAFT, WPMCP_Beaver_Tree::slash_deep( $nodes ) );
		}
		if ( ! get_post_meta( $id, self::ENABLED, true ) ) {
			update_post_meta( $id, self::ENABLED, 1 );
		}
		return self::flush( $id );
	}

	/** Default settings of a Beaver Builder module (null = no such module), for the "add" operation. */
	public static function module_defaults( string $type ) {
		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return new \stdClass();
		}
		if ( ! empty( FLBuilderModel::$modules ) && ! isset( FLBuilderModel::$modules[ $type ] ) ) {
			return null;
		}
		try {
			if ( method_exists( 'FLBuilderModel', 'get_module_defaults' ) ) {
				$d = FLBuilderModel::get_module_defaults( $type );
				return is_object( $d ) ? $d : (object) (array) $d;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return new \stdClass();
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                                 */
	/* ------------------------------------------------------------------ */

	/** Snapshot for WPMCP_Undo before a write; null when the layout is too large or the editor holds a different draft. */
	public static function snapshot( int $id ): ?array {
		$data = self::load( $id );
		if ( is_wp_error( $data ) || $data['draft_differs'] ) {
			return null;
		}
		$ser = serialize( get_post_meta( $id, self::PUBLISHED, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( strlen( $ser ) > WPMCP_Undo::MAX_LEN ) {
			return null;
		}
		$old = array(
			self::PUBLISHED => array( 'absent' => ! $data['had_published'], 'value' => $ser ),
		);
		if ( $data['had_draft'] ) {
			$old[ self::DRAFT ] = array( 'absent' => false, 'same' => true ); // Identical to the published layout (checked above).
		}
		return array( 'type' => 'postmeta', 'ser' => true, 'id' => $id, 'old' => $old );
	}

	/** Undo: put the old layout back. @return true|WP_Error */
	public static function restore( array $snap ) {
		$id  = (int) $snap['id'];
		$pub = $snap['old'][ self::PUBLISHED ] ?? null;
		if ( ! $pub ) {
			return new WP_Error( 'wpmcp_undo_failed', 'Nothing to restore.' );
		}
		if ( ! empty( $pub['absent'] ) ) {
			delete_post_meta( $id, self::PUBLISHED );
		} else {
			$value = unserialize( (string) $pub['value'], array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( false === $value ) {
				return new WP_Error( 'wpmcp_undo_failed', 'The saved layout could not be read.' );
			}
			update_post_meta( $id, self::PUBLISHED, WPMCP_Beaver_Tree::slash_deep( $value ) );
			if ( isset( $snap['old'][ self::DRAFT ] ) ) {
				update_post_meta( $id, self::DRAFT, WPMCP_Beaver_Tree::slash_deep( $value ) );
			}
		}
		if ( ! isset( $snap['old'][ self::DRAFT ] ) ) {
			delete_post_meta( $id, self::DRAFT );
		}
		self::flush( $id );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Tools                                                                */
	/* ------------------------------------------------------------------ */

	public static function get_layout( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$root = (string) ( $input['root'] ?? '' );
		if ( '' !== $root && ! isset( $data['nodes'][ $root ] ) ) {
			return WPMCP_Helpers::error( 'beaver_node_missing', 'Node "' . $root . '" was not found.', 404 );
		}
		$depth = max( 1, min( 12, (int) WPMCP_Helpers::arg( $input, 'depth', 6 ) ) );
		$out   = array(
			'id'     => $id,
			'title'  => get_the_title( $id ),
			'status' => get_post_status( $id ),
			'hash'   => $data['hash'],
			'nodes'  => count( $data['nodes'] ),
			'layout' => WPMCP_Beaver_Tree::outline( $data['nodes'], $root, $depth, ! empty( $input['settings'] ) ),
		);
		if ( $data['draft_differs'] ) {
			$out['warning'] = 'The Beaver Builder editor holds unpublished changes for this page. Writes are refused until they are published or discarded in the editor.';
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
		if ( ! isset( $data['nodes'][ $nid ] ) ) {
			return WPMCP_Helpers::error( 'beaver_node_missing', 'Node "' . $nid . '" was not found.', 404 );
		}
		$ids = ! empty( $input['children'] ) ? WPMCP_Beaver_Tree::subtree_ids( $data['nodes'], $nid ) : array( $nid );
		$out = array();
		foreach ( $ids as $one ) {
			$n     = $data['nodes'][ $one ];
			$out[] = array(
				'id'       => $one,
				'type'     => WPMCP_Beaver_Tree::type( $n ),
				'module'   => WPMCP_Beaver_Tree::module_type( $n ),
				'parent'   => WPMCP_Beaver_Tree::g( $n, 'parent' ),
				'position' => WPMCP_Beaver_Tree::g( $n, 'position' ),
				'settings' => WPMCP_Beaver_Tree::g( $n, 'settings' ),
			);
		}
		return array( 'id' => $id, 'nodes' => $out );
	}

	public static function find( array $input ) {
		$id   = absint( $input['id'] ?? 0 );
		$data = self::load( $id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$limit = max( 1, min( 200, (int) WPMCP_Helpers::arg( $input, 'limit', 50 ) ) );
		$found = WPMCP_Beaver_Tree::find( $data['nodes'], (string) ( $input['module'] ?? '' ), (string) ( $input['text'] ?? '' ), $limit );
		return array( 'id' => $id, 'count' => count( $found ), 'nodes' => $found );
	}

	public static function edit_post( array $input ) {
		$id     = absint( $input['id'] ?? 0 );
		$ops    = isset( $input['operations'] ) && is_array( $input['operations'] ) ? array_values( $input['operations'] ) : array();
		$fields = isset( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array();
		$dry    = ! empty( $input['dry_run'] );
		if ( ! $ops && ! $fields ) {
			return WPMCP_Helpers::error( 'beaver_nothing', 'Give "operations" and/or "fields".' );
		}
		if ( $fields ) {
			if ( ! class_exists( 'WPMCP_Fields' ) || ! function_exists( 'acf_get_fields' ) ) {
				return WPMCP_Helpers::error( 'beaver_no_fields', 'SCF/ACF is not active, so "fields" cannot be written.' );
			}
			if ( ! WPMCP_Fields::can_write_target( array( 'target' => $id ) ) ) {
				return WPMCP_Helpers::error( 'beaver_forbidden', 'You may not change the fields of post ' . $id . '. Nothing was changed.', 403 );
			}
		}

		$out  = array( 'id' => $id, 'dry_run' => $dry, 'saved' => false );
		$work = null;
		$data = null;
		if ( $ops ) {
			$data = self::load( $id );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( $data['draft_differs'] ) {
				return WPMCP_Helpers::error( 'beaver_unpublished', 'The Beaver Builder editor holds unpublished changes for this page, so nothing was changed. Publish or discard them in the editor first.', 409 );
			}
			if ( ! empty( $input['expected_hash'] ) && (string) $input['expected_hash'] !== $data['hash'] ) {
				return WPMCP_Helpers::error( 'beaver_conflict', 'The page changed since you read it (hash differs), so nothing was changed. Read it again with beaver-get-layout.', 409 );
			}
			$work                       = WPMCP_Beaver_Tree::copy( $data['nodes'] );
			WPMCP_Beaver_Tree::$defaults = array( __CLASS__, 'module_defaults' );
			try {
				$out['results'] = WPMCP_Beaver_Tree::apply( $work, $ops );
			} catch ( \InvalidArgumentException $e ) {
				return WPMCP_Helpers::error( 'beaver_invalid', $e->getMessage() . ' Nothing was changed.' );
			}
			$out['nodes'] = count( $work );
		}

		if ( $dry ) {
			if ( $fields ) {
				$out['fields_note'] = 'dry_run: the fields were not written.';
			}
			return $out;
		}

		if ( $ops ) {
			if ( WPMCP_Beaver_Tree::hash( $work ) === $data['hash'] ) {
				$out['note'] = 'Nothing to change in the layout.';
			} else {
				$guard = WPMCP_Helpers::unfiltered_guard( get_post_meta( $id, self::PUBLISHED, true ), $work );
				if ( is_wp_error( $guard ) ) {
					return $guard;
				}
				$out['cache_cleared'] = self::save( $id, $work, $data['had_draft'], $data['had_published'] );
				$out['saved']         = true;
				$out['hash']          = WPMCP_Beaver_Tree::hash( $work );
				if ( ! $out['cache_cleared'] ) {
					$out['hint'] = 'If the page still looks old on the site, clear the cache in Beaver Builder (Tools > Cache) and any caching plugin.';
				}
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
