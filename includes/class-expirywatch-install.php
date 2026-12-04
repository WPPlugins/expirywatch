<?php
/**
 * Tables, versioned migrations, activation and deactivation.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the five Free tables.
 */
final class ExpiryWatch_Install {

	public const DB_VERSION = 2;

	public const TABLES = array( 'items', 'reminders', 'events', 'results', 'notifications' );

	/**
	 * Full table name, e.g. wp_expirywatch_items.
	 *
	 * @param string $name Short name.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'expirywatch_' . $name;
	}

	/**
	 * Activation: tables, defaults and the cron event. Nothing is added to the
	 * register and nothing outside the site is contacted: checks only run for
	 * items the admin chooses to add (Guideline 7).
	 */
	public static function activate(): void {
		self::install();
		ExpiryWatch_Settings::ensure_defaults();
		add_option( 'expirywatch_installed_at', ExpiryWatch_Clock::now(), '', false );
		ExpiryWatch_Scheduler::schedule();
	}

	/**
	 * Deactivation: stop cron. Data stays until uninstall.
	 */
	public static function deactivate(): void {
		ExpiryWatch_Scheduler::unschedule();
	}

	/**
	 * Run install when the stored DB version is older than the code's.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( 'expirywatch_db_version', 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create or alter tables, then run migrations. Safe to run twice.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$c = $wpdb->get_charset_collate();

		$items         = self::table( 'items' );
		$reminders     = self::table( 'reminders' );
		$events        = self::table( 'events' );
		$results       = self::table( 'results' );
		$notifications = self::table( 'notifications' );

		$sql = array();

		$sql[] = "CREATE TABLE {$items} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
category varchar(32) NOT NULL DEFAULT 'other',
name varchar(191) NOT NULL DEFAULT '',
provider varchar(191) NOT NULL DEFAULT '',
used_on varchar(255) NOT NULL DEFAULT '',
expires_at datetime NULL DEFAULT NULL,
source varchar(16) NOT NULL DEFAULT 'manual',
target_host varchar(255) NOT NULL DEFAULT '',
status varchar(16) NOT NULL DEFAULT 'active',
responsible varchar(191) NOT NULL DEFAULT '',
notes text NULL,
last_renewed_at datetime NULL DEFAULT NULL,
last_checked_at datetime NULL DEFAULT NULL,
last_result varchar(16) NOT NULL DEFAULT '',
last_message varchar(255) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY expires_at (expires_at),
KEY status (status)
) {$c};";

		$sql[] = "CREATE TABLE {$reminders} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
item_id bigint(20) unsigned NOT NULL,
expires_at_snapshot datetime NOT NULL,
step varchar(20) NOT NULL,
sent_at datetime NOT NULL,
skipped tinyint(1) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY once_only (item_id,expires_at_snapshot,step)
) {$c};";

		$sql[] = "CREATE TABLE {$events} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
event_type varchar(32) NOT NULL,
object_type varchar(20) NOT NULL DEFAULT '',
object_id bigint(20) unsigned NOT NULL DEFAULT 0,
object_title varchar(255) NOT NULL DEFAULT '',
object_url text NULL,
detail text NULL,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
user_login varchar(60) NOT NULL DEFAULT '',
user_email varchar(100) NOT NULL DEFAULT '',
dedupe_key varchar(191) NOT NULL,
created_at datetime NOT NULL,
notified tinyint(1) unsigned NOT NULL DEFAULT 0,
notice_key varchar(191) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY dedupe_key (dedupe_key),
KEY created_at (created_at),
KEY event_type (event_type)
) {$c};";

		$sql[] = "CREATE TABLE {$results} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
check_key varchar(64) NOT NULL,
target varchar(191) NOT NULL,
status varchar(16) NOT NULL,
message varchar(255) NOT NULL DEFAULT '',
data longtext NULL,
checked_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY check_target (check_key,target,checked_at)
) {$c};";

		$sql[] = "CREATE TABLE {$notifications} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
event_key varchar(191) NOT NULL,
channel varchar(32) NOT NULL,
recipient varchar(191) NOT NULL DEFAULT '',
subject varchar(255) NOT NULL DEFAULT '',
body longtext NULL,
severity varchar(16) NOT NULL DEFAULT '',
status varchar(16) NOT NULL DEFAULT 'pending',
attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
last_error varchar(255) NOT NULL DEFAULT '',
next_attempt_at datetime NULL DEFAULT NULL,
created_at datetime NOT NULL,
sent_at datetime NULL DEFAULT NULL,
PRIMARY KEY  (id),
KEY event_key (event_key),
KEY status (status,next_attempt_at),
KEY recipient (recipient,created_at)
) {$c};";

		dbDelta( $sql );

		self::migrate( (int) get_option( 'expirywatch_db_version', 0 ) );
		update_option( 'expirywatch_db_version', self::DB_VERSION, true ); // Autoloaded: read on every request.
	}

	/**
	 * Data migrations, one function per step, each safe to run twice.
	 *
	 * @param int $from Stored DB version.
	 */
	private static function migrate( int $from ): void {
		// Version 2 adds reminders.skipped, which dbDelta creates (default 0 = sent): no data to move.
		unset( $from );
	}
}
