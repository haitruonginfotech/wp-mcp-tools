<?php
/**
 * Runs when the plugin is deleted from wp-admin. Removes the audit trail table and its settings only;
 * the other settings are kept so a reinstall picks up where it left off.
 *
 * @package WPMCPTools
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'wpmcp_audit`' ); // phpcs:ignore WordPress.DB
delete_option( 'wpmcp_audit_db' );
delete_option( 'wpmcp_audit_cfg' );
delete_option( 'wpmcp_audit_since' );

// Version 1.41.0: traceability data.
$wpmcp_dir = (string) get_option( 'wpmcp_htaccess_dir', '' );
if ( preg_match( '/^htaccess-[a-f0-9]{16}$/', $wpmcp_dir ) ) {
	$wpmcp_path = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/wpmcp-backups/' . $wpmcp_dir;
	foreach ( (array) glob( $wpmcp_path . '/{,.}*', GLOB_BRACE ) as $wpmcp_f ) {
		if ( is_file( $wpmcp_f ) ) {
			@unlink( $wpmcp_f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
	}
	@rmdir( $wpmcp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
}
foreach ( array( 'wpmcp_trace_since', 'wpmcp_trace_ver', 'wpmcp_htaccess_cfg', 'wpmcp_htaccess_state', 'wpmcp_htaccess_index', 'wpmcp_htaccess_dir', 'wpmcp_probe_cfg', 'wpmcp_probe_state', 'wpmcp_watch_base_auto' ) as $wpmcp_opt ) {
	delete_option( $wpmcp_opt );
}
delete_transient( 'wpmcp_probe_lock' );
foreach ( array( 'wpmcp_htaccess_check', 'wpmcp_htaccess_check_first', 'wpmcp_probe_hourly', 'wpmcp_watch_autobase' ) as $wpmcp_hook ) {
	wp_clear_scheduled_hook( $wpmcp_hook );
}
