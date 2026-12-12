<?php
/**
 * Removes the plugin's settings and per-user usage counters when the plugin is deleted.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'aipf_settings' );
delete_metadata( 'user', 0, 'aipf_usage', '', true );
