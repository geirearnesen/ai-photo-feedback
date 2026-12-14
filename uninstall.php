<?php
/**
 * Removes the plugin's settings, per-user usage counters (daily and total) and usage logs when the plugin is deleted.
 * Logs in a custom AIPF_LOG_DIR are left alone, since that folder may hold other files.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'aipf_purge_logs' );
delete_option( 'aipf_settings' );
delete_metadata( 'user', 0, 'aipf_usage', '', true );
delete_metadata( 'user', 0, 'aipf_usage_total', '', true );

$aipf_log_dir = wp_upload_dir( null, false )['basedir'] . '/aipf-logs';
if ( ! defined( 'AIPF_LOG_DIR' ) && is_dir( $aipf_log_dir ) ) {
	foreach ( array_merge( (array) glob( $aipf_log_dir . '/*' ), (array) glob( $aipf_log_dir . '/.htaccess' ) ) as $aipf_file ) {
		if ( is_file( $aipf_file ) ) {
			wp_delete_file( $aipf_file );
		}
	}
	@rmdir( $aipf_log_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
}
