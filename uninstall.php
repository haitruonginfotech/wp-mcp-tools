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
