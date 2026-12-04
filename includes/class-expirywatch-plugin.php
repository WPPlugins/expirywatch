<?php
/**
 * Boots the modules.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires everything up on plugins_loaded.
 */
final class ExpiryWatch_Plugin {

	/**
	 * Boot.
	 */
	public static function boot(): void {
		// Upgrade tables before anything can write to them, on any request
		// (cron and front end too, not just wp-admin). One autoloaded option read.
		ExpiryWatch_Install::maybe_upgrade();

		ExpiryWatch_Scheduler::init();
		ExpiryWatch_Events::init();
		ExpiryWatch_Mail_Failures::init();

		if ( is_admin() ) {
			ExpiryWatch_Admin::init();
		}

		/**
		 * ExpiryWatch is loaded. Pro hooks in here.
		 */
		do_action( 'expirywatch_loaded' );
	}
}
