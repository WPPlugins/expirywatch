<?php
/**
 * The outcome of one check: OK, Warning, Critical or Not checked.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * A check that didn't run is Not checked, never OK.
 */
final class ExpiryWatch_Result {

	public const OK          = 'ok';
	public const WARNING     = 'warning';
	public const CRITICAL    = 'critical';
	public const NOT_CHECKED = 'not_checked';

	/** Days left at or below which an expiry is a Warning. */
	public const WARNING_DAYS = 30;

	/** Days left at or below which an expiry is Critical. */
	public const CRITICAL_DAYS = 7;

	/**
	 * Constructor.
	 *
	 * @param string   $status     One of the constants.
	 * @param string   $message    Short human message.
	 * @param array    $data       Extra data stored as JSON.
	 * @param int|null $expires_at Expiry found by the check, if any.
	 * @param bool     $alert      True when this result is a problem worth an alert by itself
	 *                             (expiry dates are handled by reminders, so they set false).
	 */
	public function __construct(
		public string $status,
		public string $message = '',
		public array $data = array(),
		public ?int $expires_at = null,
		public bool $alert = false
	) {
		if ( ! in_array( $status, self::statuses(), true ) ) {
			$this->status = self::NOT_CHECKED;
		}
	}

	/**
	 * All statuses, best first.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array( self::OK, self::WARNING, self::CRITICAL, self::NOT_CHECKED );
	}

	/**
	 * Not checked, with the reason.
	 *
	 * @param string $message Why the check couldn't run.
	 * @param array  $data    Extra data.
	 */
	public static function not_checked( string $message, array $data = array() ): self {
		return new self( self::NOT_CHECKED, $message, $data );
	}

	/**
	 * Severity for a number of days left.
	 *
	 * @param int $days_left Days until expiry (negative when expired).
	 */
	public static function severity_for_days( int $days_left ): string {
		if ( $days_left <= self::CRITICAL_DAYS ) {
			return self::CRITICAL;
		}
		if ( $days_left <= self::WARNING_DAYS ) {
			return self::WARNING;
		}
		return self::OK;
	}

	/**
	 * Result for something that expires at $expires_at.
	 *
	 * @param int      $expires_at Expiry timestamp.
	 * @param string   $what       What expires, e.g. "Certificate".
	 * @param array    $data       Extra data.
	 * @param int|null $now        Reference time.
	 */
	public static function for_expiry( int $expires_at, string $what, array $data = array(), ?int $now = null ): self {
		$days = ExpiryWatch_Clock::days_until( $expires_at, $now );
		if ( $days < 0 ) {
			/* translators: 1: what expires, 2: date */
			$message = sprintf( __( '%1$s expired on %2$s', 'expirywatch' ), $what, ExpiryWatch_Clock::format_date( $expires_at ) );
		} else {
			/* translators: 1: what expires, 2: date, 3: relative days such as "in 12 days" */
			$message = sprintf( __( '%1$s expires %2$s (%3$s)', 'expirywatch' ), $what, ExpiryWatch_Clock::format_date( $expires_at ), ExpiryWatch_Clock::relative_days( $days ) );
		}
		$data['days_left'] = $days;
		return new self( self::severity_for_days( $days ), $message, $data, $expires_at );
	}

	/**
	 * Label for a status.
	 *
	 * @param string $status Status.
	 */
	public static function label( string $status ): string {
		return match ( $status ) {
			self::OK          => __( 'OK', 'expirywatch' ),
			self::WARNING     => __( 'Warning', 'expirywatch' ),
			self::CRITICAL    => __( 'Critical', 'expirywatch' ),
			default           => __( 'Not checked', 'expirywatch' ),
		};
	}

	/**
	 * Rank for sorting: higher is worse. Not checked ranks between Warning
	 * and Critical because nobody knows what's behind it.
	 *
	 * @param string $status Status.
	 */
	public static function rank( string $status ): int {
		return match ( $status ) {
			self::OK          => 0,
			self::WARNING     => 1,
			self::NOT_CHECKED => 2,
			self::CRITICAL    => 3,
			default           => 2,
		};
	}

	/**
	 * Data for storage, including the alert flag.
	 */
	public function to_storage(): array {
		return $this->data + array(
			'alert'      => $this->alert,
			'expires_at' => $this->expires_at,
		);
	}
}
