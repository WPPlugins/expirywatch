<?php
/**
 * A lock two processes can't both hold.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Where a lock lives. The real store is the options table; tests use an array.
 */
interface ExpiryWatch_Lock_Store {

	/**
	 * Insert only if the name is free. True if this call created it.
	 *
	 * @param string $name  Lock name.
	 * @param string $value Value.
	 */
	public function insert( string $name, string $value ): bool;

	/**
	 * Current value, or null.
	 *
	 * @param string $name Lock name.
	 */
	public function get( string $name ): ?string;

	/**
	 * Replace $old with $new only if the value is still $old.
	 *
	 * @param string $name Lock name.
	 * @param string $old  Expected value.
	 * @param string $new  New value.
	 */
	public function swap( string $name, string $old, string $new ): bool;

	/**
	 * Delete only if the value is still $value (the owner releases).
	 *
	 * @param string $name  Lock name.
	 * @param string $value Owner's value.
	 */
	public function delete_if( string $name, string $value ): bool;
}

/**
 * Options-table store. add_option() is not atomic (it reads, then runs
 * INSERT ... ON DUPLICATE KEY UPDATE), so this uses INSERT IGNORE and a
 * compare-and-swap UPDATE directly.
 */
final class ExpiryWatch_Lock_Store_WPDB implements ExpiryWatch_Lock_Store {

	/** {@inheritDoc} */
	public function insert( string $name, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
		$ok = 1 === (int) $wpdb->rows_affected;
		wp_cache_delete( $name, 'options' );
		return $ok;
	}

	/** {@inheritDoc} */
	public function get( string $name ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		return null === $v ? null : (string) $v;
	}

	/** {@inheritDoc} */
	public function swap( string $name, string $old, string $new ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new, $name, $old ) );
		$ok = 1 === (int) $wpdb->rows_affected;
		wp_cache_delete( $name, 'options' );
		return $ok;
	}

	/** {@inheritDoc} */
	public function delete_if( string $name, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $value ) );
		wp_cache_delete( $name, 'options' );
		return 1 === (int) $wpdb->rows_affected;
	}
}

/**
 * A named lock with a time-to-live. A lock older than its TTL is stale and
 * can be taken over, by exactly one process.
 */
final class ExpiryWatch_Lock {

	/**
	 * The value we wrote, so only we can release it.
	 *
	 * @var string
	 */
	private string $token = '';

	/**
	 * Store.
	 *
	 * @var ExpiryWatch_Lock_Store
	 */
	private ExpiryWatch_Lock_Store $store;

	/**
	 * Constructor.
	 *
	 * @param string              $name  Lock name.
	 * @param int                 $ttl   Seconds before the lock is stale.
	 * @param ExpiryWatch_Lock_Store|null $store Store (default: options table).
	 */
	public function __construct( private string $name, private int $ttl, ?ExpiryWatch_Lock_Store $store = null ) {
		$this->store = $store ?? new ExpiryWatch_Lock_Store_WPDB();
	}

	/**
	 * Try to take the lock. Never waits.
	 */
	public function acquire(): bool {
		$now   = ExpiryWatch_Clock::now();
		$token = ( $now + $this->ttl ) . '|' . bin2hex( random_bytes( 6 ) );

		if ( $this->store->insert( $this->name, $token ) ) {
			$this->token = $token;
			return true;
		}

		$current = $this->store->get( $this->name );
		if ( null === $current ) {
			// Released between our insert and our read: try once more.
			if ( $this->store->insert( $this->name, $token ) ) {
				$this->token = $token;
				return true;
			}
			return false;
		}

		if ( self::expiry_of( $current ) > $now ) {
			return false; // Held and fresh.
		}

		// Stale: compare-and-swap, so only one process takes it over.
		if ( $this->store->swap( $this->name, $current, $token ) ) {
			$this->token = $token;
			return true;
		}
		return false;
	}

	/**
	 * Release, if we still own it.
	 */
	public function release(): void {
		if ( '' !== $this->token ) {
			$this->store->delete_if( $this->name, $this->token );
			$this->token = '';
		}
	}

	/**
	 * Whether this instance holds the lock.
	 */
	public function held(): bool {
		return '' !== $this->token;
	}

	/**
	 * Expiry timestamp encoded in a stored value.
	 *
	 * @param string $value Stored value.
	 */
	public static function expiry_of( string $value ): int {
		return (int) explode( '|', $value, 2 )[0];
	}
}
