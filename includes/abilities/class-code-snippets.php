<?php
/**
 * Code Snippets (the plugin): list and read snippets, create and edit drafts, deactivate, trash, restore, delete.
 *
 * Everything goes through Code Snippets' own functions (get_snippets, save_snippet, deactivate_snippet, trash_snippet ...),
 * never straight into its table.
 *
 * Safety, because a snippet can run PHP on every page:
 *  - NOTHING here can turn a snippet on. New and edited snippets are saved inactive; the person reviews the code and
 *    activates it in Snippets, in the WordPress admin.
 *  - An active snippet cannot be edited (saving would run its code). Deactivate it first.
 *  - PHP is syntax-checked (without running it) before it is saved, and Code Snippets' own checker looks for functions
 *    or classes that are already defined.
 *  - Locked snippets are left alone. A snippet must be in the trash before it can be deleted for good.
 *
 * Group "code-snippets" (Tools tab, off by default). Needs Code Snippets 4.1.1+. Honours access levels (the writing tool
 * is not available in read-only or drafts-only), the activity log. Site snippets only, not network-wide ones.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Code_Snippets {

	const GROUP   = 'code-snippets';
	const MIN     = '4.1.1';
	const MAX_LEN = 200000;
	const ACTIONS = array( 'create', 'update', 'deactivate', 'trash', 'restore', 'delete' );

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'Code Snippets',
				'description' => 'List and read Code Snippets (PHP, CSS, JS, HTML); create and edit drafts, deactivate, trash, restore, delete. Cannot activate a snippet: that stays a click in the WordPress admin. Off by default',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'code-snippets-read',
			array(
				'label'       => 'Read Code Snippets',
				'description' => 'Without "id": list snippets (id, name, type, scope, active, trashed, locked, tags, code length), newest first, filtered by search / type / status. With "id": ONE snippet including its exact code.',
				'properties'  => array(
					'id'     => $h::s_int( 'Snippet id. Omit to list.' ),
					'search' => $h::s_str( 'List: text in the name or tags.' ),
					'type'   => $h::s_str( 'List: php, css, js, html.', array( 'enum' => array( 'php', 'css', 'js', 'html' ) ) ),
					'status' => $h::s_str( 'List: active, inactive, trashed or any (default: not trashed).', array( 'enum' => array( 'any', 'active', 'inactive', 'trashed' ) ) ),
					'limit'  => $h::s_int( 'List: most snippets (1-200). Default 50.', array( 'minimum' => 1, 'maximum' => 200 ) ),
				),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'read' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'code-snippets-write',
			array(
				'label'       => 'Write Code Snippets',
				'description' => 'ONE change to a snippet. action "create": new snippet, saved INACTIVE (name, code, scope, tags, desc, priority). "update": change an INACTIVE snippet (send only the fields to change). "deactivate": turn an active snippet off. "trash" / "restore". "delete": remove a TRASHED snippet for good. Nothing here can activate a snippet; tell the person to review the code and activate it in Snippets. PHP is syntax-checked first. Scopes: global, admin, front-end, single-use, content, head-content, body-content, footer-content, admin-css, site-css, site-head-js, site-footer-js.',
				'properties'  => array(
					'action'   => $h::s_str( 'What to do.', array( 'enum' => self::ACTIONS ) ),
					'id'       => $h::s_int( 'Snippet id (not for create).' ),
					'name'     => $h::s_str( 'Title.' ),
					'code'     => $h::s_str( 'The code. PHP without the opening <?php tag.' ),
					'scope'    => $h::s_str( 'Where it runs. Default global. The scope decides the type (php, css, js, html) and cannot change after creation.' ),
					'desc'     => $h::s_str( 'Description.' ),
					'tags'     => array( 'type' => 'array', 'description' => 'Tags.', 'items' => array( 'type' => 'string' ) ),
					'priority' => $h::s_int( 'Run order, lower first (default 10).' ),
				),
				'required'    => array( 'action' ),
				'idempotent'  => false,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'write' ),
			)
		);
	}

	public static function is_available(): bool {
		return defined( 'CODE_SNIPPETS_VERSION' ) && version_compare( (string) CODE_SNIPPETS_VERSION, self::MIN, '>=' ) && function_exists( 'Code_Snippets\\get_snippets' );
	}

	/** Call one of Code Snippets' namespaced functions. @return mixed */
	private static function cs( string $fn, ...$args ) {
		return call_user_func_array( 'Code_Snippets\\' . $fn, $args );
	}

	private static function state( $s ): string {
		return ! empty( $s->trashed ) ? 'trashed' : ( ! empty( $s->active ) ? 'active' : 'inactive' );
	}

	private static function summary( $s ): array {
		return array(
			'id'          => (int) $s->id,
			'name'        => (string) $s->name,
			'type'        => (string) $s->type,
			'scope'       => (string) $s->scope,
			'status'      => self::state( $s ),
			'locked'      => ! empty( $s->locked ),
			'priority'    => (int) $s->priority,
			'tags'        => array_values( (array) $s->tags ),
			'code_length' => strlen( (string) $s->code ),
			'modified'    => (string) $s->modified,
			'edit_url'    => admin_url( 'admin.php?page=edit-snippet&id=' . (int) $s->id ),
		);
	}

	public static function read( array $input ) {
		if ( ! self::is_available() ) {
			return WPMCP_Helpers::error( 'snippets_missing', 'Code Snippets ' . self::MIN . ' or newer is not active.', 409 );
		}
		$id = absint( $input['id'] ?? 0 );
		if ( $id > 0 ) {
			$s = self::cs( 'get_snippet', $id, false );
			if ( ! $s || (int) $s->id !== $id ) {
				return WPMCP_Helpers::error( 'snippets_not_found', 'Snippet ' . $id . ' was not found.', 404 );
			}
			return self::summary( $s ) + array(
				'desc'       => (string) $s->desc,
				'code'       => (string) $s->code,
				'code_error' => $s->code_error ? array( 'message' => $s->code_error[0] ?? '', 'line' => $s->code_error[1] ?? 0 ) : null,
			);
		}
		$status = (string) ( $input['status'] ?? '' );
		$type   = (string) ( $input['type'] ?? '' );
		$search = strtolower( trim( (string) ( $input['search'] ?? '' ) ) );
		$limit  = max( 1, min( 200, (int) ( $input['limit'] ?? 50 ) ) );
		$rows   = array();
		$all    = (array) self::cs( 'get_snippets', array(), false );
		usort( $all, static function ( $a, $b ) {
			return (int) $b->id <=> (int) $a->id;
		} );
		foreach ( $all as $s ) {
			$st = self::state( $s );
			if ( ( '' === $status && 'trashed' === $st ) || ( '' !== $status && 'any' !== $status && $status !== $st ) ) {
				continue;
			}
			if ( '' !== $type && $type !== (string) $s->type ) {
				continue;
			}
			if ( '' !== $search && false === strpos( strtolower( $s->name . ' ' . implode( ' ', (array) $s->tags ) ), $search ) ) {
				continue;
			}
			$rows[] = self::summary( $s );
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return array( 'total' => count( $rows ), 'snippets' => $rows );
	}

	/** Syntax-check PHP without running it. @return true|WP_Error */
	public static function check_php( string $code ) {
		try {
			token_get_all( "<?php\n" . $code, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return WPMCP_Helpers::error( 'snippets_syntax', 'PHP syntax error on line ' . max( 1, $e->getLine() - 1 ) . ': ' . $e->getMessage() . '. Nothing was saved.', 422 );
		}
		if ( class_exists( 'Code_Snippets\\Utils\\Validator' ) ) {
			$v   = new \Code_Snippets\Utils\Validator( $code );
			$res = $v->validate();
			if ( $res ) {
				return WPMCP_Helpers::error( 'snippets_conflict', 'Code Snippets says: ' . ( $res['message'] ?? 'invalid code' ) . ' (line ' . (int) ( $res['line'] ?? 0 ) . '). Nothing was saved.', 422 );
			}
		}
		return true;
	}

	public static function write( array $input ) {
		if ( ! self::is_available() ) {
			return WPMCP_Helpers::error( 'snippets_missing', 'Code Snippets ' . self::MIN . ' or newer is not active.', 409 );
		}
		$action = (string) ( $input['action'] ?? '' );
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return WPMCP_Helpers::error( 'snippets_action', 'action must be one of: ' . implode( ', ', self::ACTIONS ) . '.' );
		}
		if ( 'create' === $action ) {
			return self::create( $input );
		}

		$id = absint( $input['id'] ?? 0 );
		$s  = $id > 0 ? self::cs( 'get_snippet', $id, false ) : null;
		if ( ! $s || (int) $s->id !== $id ) {
			return WPMCP_Helpers::error( 'snippets_not_found', 'Snippet ' . $id . ' was not found.', 404 );
		}
		if ( ! empty( $s->locked ) ) {
			return WPMCP_Helpers::error( 'snippets_locked', 'Snippet ' . $id . ' is locked in Code Snippets. Unlock it there first.', 403 );
		}
		$st = self::state( $s );

		switch ( $action ) {
			case 'update':
				if ( 'inactive' !== $st ) {
					return WPMCP_Helpers::error( 'snippets_state', 'Only an inactive snippet can be edited (it is ' . $st . '). Active snippets run their code when saved, so deactivate it first' . ( 'trashed' === $st ? ' / restore it first' : '' ) . '.', 409 );
				}
				return self::update( $s, $input );
			case 'deactivate':
				if ( 'active' !== $st ) {
					return array( 'id' => $id, 'status' => $st, 'note' => 'Already not active.' );
				}
				self::cs( 'deactivate_snippet', $id, false );
				break;
			case 'trash':
				if ( 'trashed' === $st ) {
					return array( 'id' => $id, 'status' => $st, 'note' => 'Already in the trash.' );
				}
				if ( ! self::cs( 'trash_snippet', $id, false ) ) {
					return WPMCP_Helpers::error( 'snippets_failed', 'Code Snippets could not trash it.', 500 );
				}
				break;
			case 'restore':
				if ( 'trashed' !== $st ) {
					return array( 'id' => $id, 'status' => $st, 'note' => 'Not in the trash.' );
				}
				self::cs( 'restore_snippet', $id, false );
				break;
			case 'delete':
				if ( 'trashed' !== $st ) {
					return WPMCP_Helpers::error( 'snippets_state', 'Move it to the trash first (action "trash"); only a trashed snippet can be deleted for good.', 409 );
				}
				if ( ! self::cs( 'delete_snippet', $id, false ) ) {
					return WPMCP_Helpers::error( 'snippets_failed', 'Code Snippets could not delete it.', 500 );
				}
				return array( 'id' => $id, 'deleted' => true );
		}
		$now = self::cs( 'get_snippet', $id, false );
		return array( 'id' => $id, 'action' => $action, 'status' => $now ? self::state( $now ) : 'unknown' );
	}

	private static function clean_fields( array $in ) {
		$out = array();
		if ( isset( $in['name'] ) ) {
			$out['name'] = sanitize_text_field( (string) $in['name'] );
		}
		if ( isset( $in['desc'] ) ) {
			$out['desc'] = wp_kses_post( (string) $in['desc'] );
		}
		if ( isset( $in['code'] ) ) {
			if ( strlen( (string) $in['code'] ) > self::MAX_LEN ) {
				return WPMCP_Helpers::error( 'snippets_too_long', 'The code is longer than ' . self::MAX_LEN . ' characters.' );
			}
			$out['code'] = (string) $in['code'];
		}
		if ( isset( $in['tags'] ) ) {
			$out['tags'] = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) $in['tags'] ) ) ) );
		}
		if ( isset( $in['priority'] ) ) {
			$out['priority'] = max( 1, min( 1000, (int) $in['priority'] ) );
		}
		return $out;
	}

	private static function create( array $in ) {
		$scope = (string) ( $in['scope'] ?? 'global' );
		$scopes = class_exists( 'Code_Snippets\\Model\\Snippet' ) ? \Code_Snippets\Model\Snippet::get_all_scopes() : array();
		if ( ! in_array( $scope, $scopes, true ) || 'condition' === $scope ) {
			return WPMCP_Helpers::error( 'snippets_scope', 'scope must be one of: ' . implode( ', ', array_diff( $scopes, array( 'condition' ) ) ) . '.' );
		}
		$f = self::clean_fields( $in );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		if ( empty( $f['name'] ) || ! isset( $f['code'] ) || '' === trim( $f['code'] ) ) {
			return WPMCP_Helpers::error( 'snippets_fields', 'create needs a name and code.' );
		}
		$type = \Code_Snippets\Model\Snippet::get_type_from_scope( $scope );
		if ( 'php' === $type ) {
			$ok = self::check_php( $f['code'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		$data = $f + array( 'scope' => $scope, 'active' => 0, 'network' => false, 'priority' => 10 );
		$saved = self::cs( 'save_snippet', new \Code_Snippets\Model\Snippet( $data ) );
		if ( ! $saved || (int) $saved->id < 1 ) {
			return WPMCP_Helpers::error( 'snippets_failed', 'Code Snippets could not save the snippet.', 500 );
		}
		return array( 'created' => true ) + self::summary( $saved ) + array( 'note' => 'Saved inactive. Review the code, then activate it in Snippets in the WordPress admin: MCP cannot activate snippets.' );
	}

	private static function update( $s, array $in ) {
		if ( isset( $in['scope'] ) && (string) $in['scope'] !== (string) $s->scope ) {
			return WPMCP_Helpers::error( 'snippets_scope', 'The scope cannot be changed after creation. Create a new snippet instead.' );
		}
		$f = self::clean_fields( $in );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		if ( ! $f ) {
			return WPMCP_Helpers::error( 'snippets_fields', 'Nothing to change: send name, code, desc, tags or priority.' );
		}
		if ( isset( $f['code'] ) && 'php' === (string) $s->type ) {
			$ok = self::check_php( $f['code'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		foreach ( $f as $k => $v ) {
			$s->$k = $v;
		}
		$s->active = 0;
		$saved     = self::cs( 'save_snippet', $s );
		if ( ! $saved ) {
			return WPMCP_Helpers::error( 'snippets_failed', 'Code Snippets could not save the snippet.', 500 );
		}
		return array( 'updated' => array_keys( $f ) ) + self::summary( $saved );
	}
}
