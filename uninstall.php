<?php
/**
 * Uninstall Scholarship Pulse Auto Publisher.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'ffs_sp_daily_roundup_event' );
delete_option( 'ffs_sp_settings' );
delete_option( 'ffs_sp_seen_items' );
delete_option( 'ffs_sp_last_run' );
