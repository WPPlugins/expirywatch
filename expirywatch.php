<?php
/**
 * Plugin Name:       ExpiryWatch
 * Plugin URI:        https://expirywatch-landing.vercel.app
 * Description:       Monitor SSL certificate expiry and domain renewals in WordPress. Get renewal reminders, site change alerts and email failure notifications.
 * Version:           1.0.0
 * Author:            Nagaraj
 * Author URI:        https://twitter.com/Nagaraj_Dev143
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       expirywatch
 * Requires PHP:      8.0
 * Requires at least: 6.0
 * Tested up to:      7.1
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'EXPIRYWATCH_VERSION' ) ) {
	return; // Another copy is already loaded.
}

define( 'EXPIRYWATCH_VERSION', '1.0.0' );
define( 'EXPIRYWATCH_FILE', __FILE__ );
define( 'EXPIRYWATCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'EXPIRYWATCH_URL', plugin_dir_url( __FILE__ ) );

require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-clock.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-result.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-settings.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-install.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-lock.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-url-guard.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-checks.php';
require_once EXPIRYWATCH_DIR . 'includes/channels/interface-expirywatch-channel.php';
require_once EXPIRYWATCH_DIR . 'includes/channels/class-expirywatch-channel-email.php';
require_once EXPIRYWATCH_DIR . 'includes/channels/class-expirywatch-channel-telegram.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-notifier.php';
require_once EXPIRYWATCH_DIR . 'includes/items/class-expirywatch-items.php';
require_once EXPIRYWATCH_DIR . 'includes/items/class-expirywatch-reminders.php';
require_once EXPIRYWATCH_DIR . 'includes/items/class-expirywatch-check-ssl.php';
require_once EXPIRYWATCH_DIR . 'includes/items/class-expirywatch-check-domain.php';
require_once EXPIRYWATCH_DIR . 'includes/events/class-expirywatch-events.php';
require_once EXPIRYWATCH_DIR . 'includes/events/class-expirywatch-mail-failures.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-weekly-summary.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-scheduler.php';
require_once EXPIRYWATCH_DIR . 'includes/class-expirywatch-plugin.php';

if ( is_admin() ) {
	require_once EXPIRYWATCH_DIR . 'admin/class-expirywatch-admin.php';
}

register_activation_hook( __FILE__, array( 'ExpiryWatch_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ExpiryWatch_Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'ExpiryWatch_Plugin', 'boot' ) );
