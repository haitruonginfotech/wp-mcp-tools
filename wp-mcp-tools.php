<?php
/**
 * Plugin Name:       WP MCP Tools
 * Description:       Registers WordPress abilities (posts, pages, CPT, taxonomies, SCF/ACF fields, media, menus, options, theme files) and exposes them as a dedicated MCP server through the bundled WordPress MCP Adapter, with OAuth 2.1 or Application Password sign-in.
 * Version:           1.42.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Hai Truong IT
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 * Update URI:        https://github.com/haitruonginfotech/wp-mcp-tools
 * Text Domain:       wp-mcp-tools
 *
 * @package WPMCPTools
 */

defined( 'ABSPATH' ) || exit;

define( 'WPMCP_VERSION', '1.42.0' );
define( 'WPMCP_FILE', __FILE__ );
define( 'WPMCP_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMCP_URL', plugin_dir_url( __FILE__ ) );

/**
 * Keep PHP notices and deprecations out of the sign-in and MCP responses.
 *
 * With WP_DEBUG on, another plugin's notice is printed into the response and the JSON the client reads (the OAuth
 * discovery documents, the MCP replies) no longer parses. For these URLs only, stop PHP from displaying errors (they are
 * still logged) and hold back early output so the JSON helper can discard it. Turn off with:
 * add_filter( 'wpmcp_suppress_error_output', '__return_false' );
 * Output printed by a plugin that loads before this one cannot be recalled when PHP is not buffering: the Diagnose tool
 * reports it as "oauth_json_polluted". A must-use plugin calling the same code fixes that case.
 */
if ( ! function_exists( 'wpmcp_guard_output' ) ) {
	function wpmcp_guard_output(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $uri ) {
			return;
		}
		$oauth = false !== strpos( $uri, '/.well-known/oauth-' ) || false !== strpos( $uri, '/wpmcp-oauth/' );
		$mcp   = false !== strpos( $uri, '/wp-json/wp-mcp-tools/' ) || false !== strpos( $uri, 'rest_route=/wp-mcp-tools/' ) || false !== strpos( $uri, 'rest_route=%2Fwp-mcp-tools%2F' );
		if ( ! $oauth && ! $mcp ) {
			return;
		}
		if ( ! apply_filters( 'wpmcp_suppress_error_output', true ) ) {
			return;
		}
		@ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $oauth && 0 === ob_get_level() ) {
			ob_start();
		}
	}
}
wpmcp_guard_output();

/** Ability namespace. MCP tool names become "wpmcp-<tool>". */
define( 'WPMCP_NS', 'wpmcp' );

/** Server identifiers. Endpoint: /wp-json/wp-mcp-tools/mcp */
define( 'WPMCP_SERVER_ID', 'wp-mcp-tools' );
define( 'WPMCP_ROUTE_NAMESPACE', 'wp-mcp-tools' );
define( 'WPMCP_ROUTE', 'mcp' );

/**
 * Bundled WordPress MCP Adapter (Composer package wordpress/mcp-adapter in vendor/).
 *
 * Loaded through the Jetpack Autoloader: when the standalone "MCP Adapter" plugin (or another plugin that
 * bundles it, e.g. Elementor) is also active, only the newest copy of the WP\MCP classes is loaded.
 * The adapter itself is started in WPMCP_Plugin::boot_adapter(). Update it with Composer (see README).
 */
if ( is_readable( WPMCP_DIR . 'vendor/autoload_packages.php' ) ) {
	require_once WPMCP_DIR . 'vendor/autoload_packages.php';
}

require_once WPMCP_DIR . 'includes/class-settings.php';
require_once WPMCP_DIR . 'includes/class-helpers.php';
require_once WPMCP_DIR . 'includes/class-registry.php';
require_once WPMCP_DIR . 'includes/abilities/class-site.php';
require_once WPMCP_DIR . 'includes/abilities/class-posts.php';
require_once WPMCP_DIR . 'includes/abilities/class-taxonomies.php';
require_once WPMCP_DIR . 'includes/abilities/class-fields.php';
require_once WPMCP_DIR . 'includes/abilities/class-media.php';
require_once WPMCP_DIR . 'includes/class-uploads.php';
require_once WPMCP_DIR . 'includes/abilities/class-menus.php';
require_once WPMCP_DIR . 'includes/class-file-ops.php';
require_once WPMCP_DIR . 'includes/abilities/class-theme.php';
require_once WPMCP_DIR . 'includes/abilities/class-plugin-files.php';
require_once WPMCP_DIR . 'includes/abilities/class-manage.php';
require_once WPMCP_DIR . 'includes/class-blockers.php';
require_once WPMCP_DIR . 'includes/class-oauth-conflicts.php';
require_once WPMCP_DIR . 'includes/class-access.php';
require_once WPMCP_DIR . 'includes/class-activity.php';
require_once WPMCP_DIR . 'includes/class-undo.php';
require_once WPMCP_DIR . 'includes/class-unlock.php';
require_once WPMCP_DIR . 'includes/abilities/class-seo.php';
require_once WPMCP_DIR . 'includes/abilities/class-seo-fields.php';
require_once WPMCP_DIR . 'includes/abilities/class-rankmath-score.php';
require_once WPMCP_DIR . 'includes/abilities/class-integrity.php';
require_once WPMCP_DIR . 'includes/class-watch.php';
require_once WPMCP_DIR . 'includes/class-login-alerts.php';
require_once WPMCP_DIR . 'includes/class-audit.php';
require_once WPMCP_DIR . 'includes/class-htaccess-history.php';
require_once WPMCP_DIR . 'includes/class-site-probe.php';
require_once WPMCP_DIR . 'includes/abilities/class-forensics.php';
require_once WPMCP_DIR . 'includes/class-hit-log.php';
require_once WPMCP_DIR . 'includes/abilities/class-diagnose.php';
require_once WPMCP_DIR . 'includes/integrations/class-elementor.php';
require_once WPMCP_DIR . 'includes/class-elementor-tree.php';
require_once WPMCP_DIR . 'includes/abilities/class-elementor-edit.php';
require_once WPMCP_DIR . 'includes/class-beaver-tree.php';
require_once WPMCP_DIR . 'includes/abilities/class-beaver-edit.php';
require_once WPMCP_DIR . 'includes/class-flatsome-tree.php';
require_once WPMCP_DIR . 'includes/abilities/class-flatsome-edit.php';
require_once WPMCP_DIR . 'includes/abilities/class-wpbakery-edit.php';
require_once WPMCP_DIR . 'includes/abilities/class-litespeed.php';
require_once WPMCP_DIR . 'includes/abilities/class-revslider.php';
require_once WPMCP_DIR . 'includes/abilities/class-wordfence.php';
require_once WPMCP_DIR . 'includes/abilities/class-easyparcel.php';
require_once WPMCP_DIR . 'includes/abilities/class-geo-edit.php';
require_once WPMCP_DIR . 'includes/abilities/class-search-console.php';
require_once WPMCP_DIR . 'includes/abilities/class-code-snippets.php';
require_once WPMCP_DIR . 'includes/oauth/class-oauth-store.php';
require_once WPMCP_DIR . 'includes/oauth/class-oauth-server.php';
require_once WPMCP_DIR . 'includes/class-connection-check.php';
require_once WPMCP_DIR . 'includes/class-desktop.php';
require_once WPMCP_DIR . 'includes/class-admin.php';
require_once WPMCP_DIR . 'includes/class-admin-bar.php';
require_once WPMCP_DIR . 'includes/class-plugin.php';
require_once WPMCP_DIR . 'includes/class-updater.php';
require_once WPMCP_DIR . 'includes/class-update-log.php';

WPMCP_Updater::init();
WPMCP_Update_Log::init();

add_action( 'plugins_loaded', array( 'WPMCP_Plugin', 'init' ) );
register_activation_hook( __FILE__, array( 'WPMCP_OAuth_Store', 'install' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'wpmcp_oauth_purge' );
		delete_option( 'wpmcp_unlock_until' ); // Never leave a file-editing unlock behind.
	}
);
