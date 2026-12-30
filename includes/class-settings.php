<?php
/**
 * Settings storage (option `wpmcp_settings`). The admin screen lives in class-admin.php.
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

class WPMCP_Settings {

	const OPTION = 'wpmcp_settings';

	const CAPABILITIES = array( 'read', 'edit_posts', 'publish_pages', 'edit_others_pages', 'manage_options' );

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			// Master switch: when off, no abilities, no MCP server and no OAuth endpoints are registered.
			'enabled'               => 1,
			'groups'                => array(
				'site'        => 1,
				'content'     => 1,
				'taxonomies'  => 1,
				'fields'      => 1,
				'media'       => 1,
				'menus'       => 1,
				'theme'       => 1,
				'theme-write' => 1,
				'elementor'   => 1,
				// Fast tree editing of Elementor pages, classic and atomic (v0.18.0).
				'elementor-edit' => 1,
				// Page builders that need their plugin / theme active to show as available (v0.20.0, v0.30.0).
				'beaver-edit'   => 0,
				'flatsome-edit' => 0,
				'wpbakery-edit' => 0,
				// LiteSpeed Cache settings and purge (v0.31.1). On by default since 1.42.2.
				'litespeed'     => 1,
				'revslider'      => 0,
				'wordfence'      => 1,
				// EasyParcel shipping (v1.42.0): both groups off by default; booking a parcel spends money.
				'easyparcel'     => 0,
				'easyparcel-edit' => 0,
				// Read-only audits (v0.15.0).
				'seo'         => 1,
				'security'    => 1,
				// Putting an earlier .htaccess back (v1.41.0): opt-in.
				'recovery'    => 0,
				// Typed SEO field writes (v0.17.0). On by default since 1.42.2.
				'seo-edit'    => 1,
				// Structured data, FAQ blocks, llms.txt and AI crawler rules. On by default since 1.42.2.
				'geo-edit'    => 1,
				// Google Search Console reports through Site Kit (on since 1.42.2); code snippets (never activated by MCP): opt-in.
				'searchconsole' => 1,
				'code-snippets' => 0,
				// Installing / updating / deleting plugins and themes. On by default since 1.42.2.
				'manage'      => 1,
				// Plugin source files: read is on since 1.42.2; write stays opt-in and also needs a ticked plugin below.
				'plugin-read'  => 1,
				'plugin-write' => 0,
			),
			// Plugin folder slugs whose files may be written through MCP (never WP MCP Tools itself).
			'editable_plugins'      => array(),
			// Also flag abilities as public on the MCP Adapter default server.
			'expose_default_server' => 0,
			// Minimum capability to reach the MCP endpoint at all (also required to approve OAuth).
			'endpoint_capability'   => 'edit_posts',
			// OAuth 2.1 sign-in for MCP clients (Application Passwords always keep working).
			'oauth_enabled'         => 1,
			// Public base URL override (tunnel / proxy). Empty = home_url().
			'public_url'            => '',
			// Meta keys MCP may write even when a plugin marks them protected (comma separated, trailing * = prefix).
			'meta_allow'            => 'rank_math_*,_yoast_wpseo_*,_aioseo_*,_seopress_*',
			// Where clients find the sign-in metadata: auto (probe), path (/wpmcp-oauth/..., for hosts that block /.well-known/), wellknown.
			'discovery'             => 'auto',
			// Auth method shown in the "Connect your AI client" instructions.
			'auth_method'           => 'oauth',
			// Let WordPress install new WP MCP Tools releases by itself (this plugin only).
			'auto_update'           => 1,
			// Show the "MCP" menu in the top admin bar (v1.34.5): opt-in, off by default.
			'admin_bar'             => 0,
			// Access level for connections without their own setting: full, read-only or drafts-only.
			'access_default'        => 'full',
			// Tool calls per minute per connection. 0 = no limit.
			'rate_limit'            => 120,
		);
	}

	/** @return array<string, mixed> */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$def   = self::defaults();
		$out   = array_merge( $def, $saved );

		$out['groups'] = array_merge( $def['groups'], is_array( $saved['groups'] ?? null ) ? $saved['groups'] : array() );
		return $out;
	}

	/** @return mixed */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function mcp_enabled(): bool {
		return (bool) self::get( 'enabled' );
	}

	/** Flip the master switch (used by the admin bar). */
	public static function set_enabled( bool $on ): void {
		// Start from the full merged settings so the registered sanitize callback keeps every other key.
		$all            = self::all();
		$all['enabled'] = $on ? 1 : 0;
		update_option( self::OPTION, $all );
	}

	public static function group_enabled( string $group ): bool {
		$groups = self::get( 'groups' );
		return ! empty( $groups[ $group ] );
	}

	/**
	 * Theme writes are allowed only when the group is on and core file editing is not disabled.
	 */
	public static function theme_write_allowed(): bool {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT && ! ( class_exists( 'WPMCP_Unlock' ) && WPMCP_Unlock::active() ) ) {
			return false;
		}
		return self::group_enabled( 'theme-write' );
	}

	/**
	 * Plugin file writes: group on, core file editing not disabled.
	 */
	public static function plugin_write_allowed(): bool {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT && ! ( class_exists( 'WPMCP_Unlock' ) && WPMCP_Unlock::active() ) ) {
			return false;
		}
		return self::group_enabled( 'plugin-write' );
	}

	/** MCP endpoint as clients should use it (honours the public URL override). */
	public static function endpoint_url(): string {
		return WPMCP_OAuth_Server::mcp_url();
	}

	/**
	 * @param mixed $input Raw form input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$def   = self::defaults();
		$out   = array( 'groups' => array() );

		foreach ( array_keys( $def['groups'] ) as $group ) {
			$out['groups'][ $group ] = empty( $input['groups'][ $group ] ) ? 0 : 1;
		}
		// Editable plugins: the Tools form sends a marker so "all unticked" can be told apart from "form not shown".
		if ( ! empty( $input['editable_plugins_present'] ) || isset( $input['editable_plugins'] ) ) {
			$list = array();
			foreach ( (array) ( $input['editable_plugins'] ?? array() ) as $slug ) {
				$slug = (string) $slug;
				if ( WPMCP_Plugin_Files::valid_slug( $slug ) && strtolower( $slug ) !== strtolower( WPMCP_Plugin_Files::self_slug() ) && 'wp-mcp-tools' !== strtolower( $slug ) ) {
					$list[] = $slug;
				}
			}
			$out['editable_plugins'] = array_values( array_unique( $list ) );
		} else {
			$prev                    = get_option( self::OPTION, array() );
			$out['editable_plugins'] = is_array( $prev ) && is_array( $prev['editable_plugins'] ?? null ) ? $prev['editable_plugins'] : array();
		}
		$out['enabled']               = empty( $input['enabled'] ) ? 0 : 1;
		$out['expose_default_server'] = empty( $input['expose_default_server'] ) ? 0 : 1;
		$out['oauth_enabled']         = empty( $input['oauth_enabled'] ) ? 0 : 1;
		$out['auto_update']           = empty( $input['auto_update'] ) ? 0 : 1;
		$out['admin_bar']             = empty( $input['admin_bar'] ) ? 0 : 1;
		$level                        = class_exists( 'WPMCP_Access' ) ? WPMCP_Access::normalize( $input['access_default'] ?? '' ) : '';
		$out['access_default']        = '' === $level ? $def['access_default'] : $level;
		$out['rate_limit']            = min( 6000, max( 0, (int) ( $input['rate_limit'] ?? $def['rate_limit'] ) ) );

		$cap                        = sanitize_key( $input['endpoint_capability'] ?? $def['endpoint_capability'] );
		$out['endpoint_capability'] = in_array( $cap, self::CAPABILITIES, true ) ? $cap : $def['endpoint_capability'];

		$url               = trim( (string) ( $input['public_url'] ?? '' ) );
		$out['public_url'] = '' === $url ? '' : untrailingslashit( esc_url_raw( $url, array( 'http', 'https' ) ) );

		$keys = array();
		foreach ( preg_split( '/[\\s,;]+/', (string) ( $input['meta_allow'] ?? $def['meta_allow'] ), -1, PREG_SPLIT_NO_EMPTY ) as $k ) {
			$k = preg_replace( '/[^A-Za-z0-9_\\-*]/', '', $k );
			if ( '' !== $k && '*' !== $k && 0 !== strpos( $k, '_wp_' ) ) {
				$keys[ $k ] = $k;
			}
		}
		$out['meta_allow']  = implode( ',', array_slice( array_values( $keys ), 0, 50 ) );
		$out['discovery']   = in_array( $input['discovery'] ?? '', array( 'auto', 'path', 'wellknown' ), true ) ? $input['discovery'] : $def['discovery'];
		$out['auth_method'] = in_array( $input['auth_method'] ?? '', array( 'oauth', 'app_password' ), true ) ? $input['auth_method'] : $def['auth_method'];

		return $out;
	}
}
