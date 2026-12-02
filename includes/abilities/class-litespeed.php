<?php
/**
 * LiteSpeed Cache: read and change its settings, and purge the cache.
 *
 * Settings are saved through the plugin's own Conf::update_confs(), exactly like its Settings screen: the plugin then
 * rewrites .htaccess, refreshes its cron jobs and purges whatever the change makes stale. Values are cast by the plugin
 * itself (a list can be given as an array or as one line per entry). Secrets (API keys, passwords) are never shown and
 * never written here.
 *
 * Group "litespeed" (Tools tab, off by default). Honours access levels, the activity log and Undo.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

final class WPMCP_Litespeed {

	const GROUP = 'litespeed';

	/** Write tools (for the access level and Undo). */
	const WRITE_TOOLS = array( 'litespeed-update-settings', 'litespeed-purge' );

	/** Settings that hold credentials: hidden when reading, refused when writing. */
	const SECRETS = array( 'api_key', 'object-pswd', 'object-user', 'cdn-cloudflare_key', 'cdn-cloudflare_email' );

	/** Settings the plugin manages itself. */
	const LOCKED = array( '_version', 'hash', 'server_ip' );

	public static function is_available(): bool {
		return class_exists( '\LiteSpeed\Conf' ) && class_exists( '\LiteSpeed\Base' );
	}

	public static function register(): void {
		$h = 'WPMCP_Helpers';

		WPMCP_Registry::add_group(
			self::GROUP,
			array(
				'label'       => 'LiteSpeed Cache',
				'description' => 'Read and change LiteSpeed Cache settings (cache, purge rules, CSS/JS optimisation, media, CDN ...) and purge the cache. Saved like its Settings screen; keys and passwords are never shown or changed',
				'available'   => array( __CLASS__, 'is_available' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'litespeed-get-settings',
			array(
				'label'       => 'LiteSpeed: get settings',
				'description' => 'LiteSpeed Cache settings by their ids (e.g. "cache", "cache-priv", "optm-css_min", "optm-js_defer", "media-lazy", "cdn"). Default: only settings that differ from the plugin default, plus the list of sections. Use "section" (the part of the id before the dash: cache, purge, optm, media, img_optm, cdn, crawler, object, esi, misc, util, debug ...) or "keys" for more. Secrets are shown as "***".',
				'properties'  => array(
					'section'  => $h::s_str( 'Only settings of this section.' ),
					'keys'     => $h::s_list( 'Only these setting ids.' ),
					'all'      => $h::s_bool( 'Include settings that still have the default value. Default false.' ),
				),
				'readonly'    => true,
				'idempotent'  => true,
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'get_settings' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'litespeed-update-settings',
			array(
				'label'       => 'LiteSpeed: change settings',
				'description' => 'Change several LiteSpeed Cache settings in ONE call: {"settings":{"cache":true,"optm-css_min":true,"cache-ttl_pub":604800,"cache-exc_cookies":["a","b"]}}. Booleans for switches, numbers for seconds / counts, an array (or one entry per line) for lists. Saved through the plugin itself, so .htaccess and the cache are refreshed as on its Settings screen. Unknown ids, keys / passwords and plugin-managed values are refused and nothing is saved. dry_run shows what would change.',
				'properties'  => array(
					'settings' => $h::s_obj( 'Setting id => new value.' ),
					'dry_run'  => $h::s_bool( 'Report what would change without saving.' ),
				),
				'required'    => array( 'settings' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'update_settings' ),
			)
		);

		WPMCP_Registry::add(
			self::GROUP,
			'litespeed-purge',
			array(
				'label'       => 'LiteSpeed: purge cache',
				'description' => 'Empty LiteSpeed Cache: scope "all" (every cached page), "url" (one page of this site), "post" (one post and the pages that show it) or "object" (the object cache).',
				'properties'  => array(
					'scope'   => array( 'type' => 'string', 'enum' => array( 'all', 'url', 'post', 'object' ), 'description' => 'What to purge.' ),
					'url'     => $h::s_str( 'Page address on this site (scope "url").' ),
					'post_id' => $h::s_int( 'Post ID (scope "post").' ),
				),
				'required'    => array( 'scope' ),
				'capability'  => 'manage_options',
				'callback'    => array( __CLASS__, 'purge' ),
			)
		);
	}

	/** @return array<string,mixed> Current value of every setting (database + defaults), as the plugin sees it. */
	public static function current(): array {
		$all = \LiteSpeed\Conf::cls()->load_options( null, true );
		return is_array( $all ) ? $all : array();
	}

	/** @return array<string,mixed> Plugin defaults (empty if they cannot be read). */
	public static function defaults(): array {
		try {
			$p = new \ReflectionProperty( '\LiteSpeed\Base', '_default_options' );
			$p->setAccessible( true );
			$v = $p->getValue();
			return is_array( $v ) ? $v : array();
		} catch ( \Throwable $e ) {
			unset( $e );
			return array();
		}
	}

	public static function section( string $id ): string {
		$pos = strpos( $id, '-' );
		return false === $pos ? 'general' : substr( $id, 0, $pos );
	}

	private static function shown( string $id, $val ) {
		return in_array( $id, self::SECRETS, true ) ? ( '' === (string) ( is_array( $val ) ? '' : $val ) ? '' : '***' ) : $val;
	}

	public static function get_settings( array $input ) {
		$cur = self::current();
		if ( ! $cur ) {
			return WPMCP_Helpers::error( 'litespeed_unreadable', 'LiteSpeed Cache settings could not be read.', 500 );
		}
		$def     = self::defaults();
		$section = strtolower( trim( (string) ( $input['section'] ?? '' ) ) );
		$keys    = isset( $input['keys'] ) && is_array( $input['keys'] ) ? array_map( 'strval', $input['keys'] ) : array();
		$all     = ! empty( $input['all'] ) || $keys || ! $def;
		$counts  = array();
		$out     = array();
		foreach ( $cur as $id => $val ) {
			$id = (string) $id;
			if ( in_array( $id, array( '_version', 'hash' ), true ) ) {
				continue;
			}
			$sec = self::section( $id );
			$counts[ $sec ] = ( $counts[ $sec ] ?? 0 ) + 1;
			if ( '' !== $section && $sec !== $section ) {
				continue;
			}
			if ( $keys && ! in_array( $id, $keys, true ) ) {
				continue;
			}
			if ( ! $all && array_key_exists( $id, $def ) && ( is_array( $val ) ? $def[ $id ] === $val : $def[ $id ] == $val ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 0 and false are the same default.
				continue;
			}
			$out[ $id ] = self::shown( $id, $val );
		}
		if ( $keys ) {
			foreach ( $keys as $k ) {
				if ( ! array_key_exists( $k, $cur ) ) {
					return WPMCP_Helpers::error( 'litespeed_unknown_setting', 'Unknown LiteSpeed setting "' . $k . '".', 404 );
				}
			}
		}
		return array(
			'version'  => defined( 'LSCWP_V' ) ? LSCWP_V : '',
			'mode'     => $all ? 'all settings' : 'only settings that differ from the default',
			'sections' => $counts,
			'count'    => count( $out ),
			'settings' => $out,
		);
	}

	/** @return array{changes:array,error:?WP_Error} What the plugin would store for these inputs. */
	private static function plan( array $settings, array $cur ): array {
		$changes = array();
		foreach ( $settings as $id => $val ) {
			$id = (string) $id;
			if ( ! array_key_exists( $id, $cur ) ) {
				return array( 'changes' => array(), 'error' => WPMCP_Helpers::error( 'litespeed_unknown_setting', 'Unknown LiteSpeed setting "' . $id . '". Nothing was changed. See litespeed-get-settings.' ) );
			}
			if ( in_array( $id, self::SECRETS, true ) || in_array( $id, self::LOCKED, true ) ) {
				return array( 'changes' => array(), 'error' => WPMCP_Helpers::error( 'litespeed_protected_setting', '"' . $id . '" holds a key / password or is managed by the plugin and cannot be changed here. Nothing was changed.', 403 ) );
			}
			$new = self::cast( $id, $val );
			if ( $new !== $cur[ $id ] ) {
				$changes[ $id ] = array( 'from' => $cur[ $id ], 'to' => $new );
			}
		}
		return array( 'changes' => $changes, 'error' => null );
	}

	/** The value the plugin would store (it casts types itself). */
	private static function cast( string $id, $val ) {
		try {
			$m = new \ReflectionMethod( '\LiteSpeed\Conf', 'type_casting' );
			$m->setAccessible( true );
			return $m->invoke( \LiteSpeed\Conf::cls(), $val, $id );
		} catch ( \Throwable $e ) {
			unset( $e );
			return $val;
		}
	}

	public static function update_settings( array $input ) {
		$settings = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : array();
		if ( ! $settings ) {
			return WPMCP_Helpers::error( 'litespeed_nothing', 'Give "settings", e.g. {"cache": true}.' );
		}
		if ( count( $settings ) > 100 ) {
			return WPMCP_Helpers::error( 'litespeed_too_many', 'At most 100 settings per call.' );
		}
		$cur  = self::current();
		$plan = self::plan( $settings, $cur );
		if ( $plan['error'] ) {
			return $plan['error'];
		}
		$out = array( 'dry_run' => ! empty( $input['dry_run'] ), 'saved' => false, 'changes' => $plan['changes'] );
		if ( ! $plan['changes'] ) {
			$out['note'] = 'Every value is already set; nothing to change.';
			return $out;
		}
		if ( $out['dry_run'] ) {
			return $out;
		}
		$send = array();
		foreach ( $plan['changes'] as $id => $c ) {
			$send[ $id ] = $c['to'];
		}
		\LiteSpeed\Conf::cls()->update_confs( $send );
		$after  = self::current();
		$failed = array();
		foreach ( $plan['changes'] as $id => $c ) {
			if ( ( $after[ $id ] ?? null ) !== $c['to'] ) {
				$failed[] = $id;
			}
		}
		$out['saved'] = count( $failed ) < count( $plan['changes'] );
		$out['ids']   = array_values( array_diff( array_keys( $plan['changes'] ), $failed ) );
		if ( $failed ) {
			$out['not_saved'] = $failed;
			$out['note']      = 'LiteSpeed refused these values (it keeps its own validation); the previous values stay.';
		}
		return $out;
	}

	public static function purge( array $input ) {
		$scope = (string) ( $input['scope'] ?? '' );
		switch ( $scope ) {
			case 'all':
				do_action( 'litespeed_purge_all' );
				return array( 'purged' => 'all' );
			case 'object':
				do_action( 'litespeed_purge_all_object' );
				return array( 'purged' => 'object cache' );
			case 'post':
				$id = absint( $input['post_id'] ?? 0 );
				if ( ! $id || ! get_post( $id ) ) {
					return WPMCP_Helpers::error( 'litespeed_post_missing', 'Post not found.', 404 );
				}
				do_action( 'litespeed_purge_post', $id );
				return array( 'purged' => 'post ' . $id );
			case 'url':
				$url  = trim( (string) ( $input['url'] ?? '' ) );
				$host = wp_parse_url( $url, PHP_URL_HOST );
				$mine = wp_parse_url( home_url(), PHP_URL_HOST );
				if ( '' === $url || ( $host && $mine && strtolower( $host ) !== strtolower( $mine ) ) ) {
					return WPMCP_Helpers::error( 'litespeed_url', 'Give a page address on this site.' );
				}
				do_action( 'litespeed_purge_url', $url );
				return array( 'purged' => $url );
		}
		return WPMCP_Helpers::error( 'litespeed_scope', 'scope must be all, url, post or object.' );
	}

	/** Snapshot for WPMCP_Undo before a settings change. */
	public static function snapshot( array $input ): ?array {
		if ( ! self::is_available() || empty( $input['settings'] ) || ! is_array( $input['settings'] ) ) {
			return null;
		}
		$cur = self::current();
		$old = array();
		foreach ( array_keys( $input['settings'] ) as $id ) {
			if ( array_key_exists( (string) $id, $cur ) ) {
				$old[ (string) $id ] = $cur[ (string) $id ];
			}
		}
		return $old ? array( 'type' => 'litespeed', 'old' => $old ) : null;
	}

	/** After a successful write: keep only what was really saved, and remember the new values. */
	public static function finish( array $snap, $result ): ?array {
		if ( ! is_array( $result ) || empty( $result['ids'] ) ) {
			return null; // purge, dry run or nothing saved: nothing to undo.
		}
		$cur  = self::current();
		$keep = array();
		foreach ( $result['ids'] as $id ) {
			if ( isset( $snap['old'][ $id ] ) || array_key_exists( $id, $snap['old'] ) ) {
				$keep[ $id ] = $snap['old'][ $id ];
			}
		}
		if ( ! $keep ) {
			return null;
		}
		$snap['old']   = $keep;
		$snap['after'] = array_intersect_key( $cur, $keep );
		return $snap;
	}

	/** Undo. @return true|array|WP_Error */
	public static function restore( array $snap, $changed ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'wpmcp_undo_failed', 'LiteSpeed Cache is not active.' );
		}
		$cur = self::current();
		foreach ( $snap['after'] as $id => $val ) {
			if ( ( $cur[ $id ] ?? null ) !== $val ) {
				return $changed; // Changed again since: do not overwrite.
			}
		}
		\LiteSpeed\Conf::cls()->update_confs( $snap['old'] );
		return true;
	}
}
