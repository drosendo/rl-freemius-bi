<?php
/**
 * Fired during plugin deactivation.
 *
 * @package    RL_Freemius_BI
 * @subpackage RL_Freemius_BI/includes
 */

class RL_FSBI_Deactivator {

	/**
	 * Runs on plugin deactivation.
	 *
	 * Note: Tables are NOT dropped on deactivation to preserve historical data.
	 */
	public static function deactivate() {
		// Clear scheduled cron event if it exists
		$timestamp = wp_next_scheduled( 'rl_fsbi_scheduled_sync' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'rl_fsbi_scheduled_sync' );
		}

		// A detection run in the background must not keep ticking once the
		// plugin is off: drop its events, its checkpoint and any stop request.
		wp_clear_scheduled_hook( 'rl_fsbi_detection_cron' );
		delete_option( 'rl_fsbi_detection_state' );
		delete_option( 'rl_fsbi_detection_progress' );
		delete_option( 'rl_fsbi_detection_cancel' );
	}
}
