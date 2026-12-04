<?php
/**
 * "Now", replaceable in tests, plus the date helpers every module shares.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every module asks this class for the time, so tests can stand at
 * "29 days before" or "3 days after" without waiting.
 */
final class ExpiryWatch_Clock {

	/**
	 * Fixed time for tests, or null for the real clock.
	 *
	 * @var int|null
	 */
	private static ?int $now = null;

	/**
	 * Current Unix timestamp.
	 */
	public static function now(): int {
		return self::$now ?? time();
	}

	/**
	 * Freeze the clock (tests only). Pass null to unfreeze.
	 *
	 * @param int|null $timestamp Timestamp or null.
	 */
	public static function set( ?int $timestamp ): void {
		self::$now = $timestamp;
	}

	/**
	 * UTC MySQL datetime for a timestamp (default: now).
	 *
	 * @param int|null $timestamp Timestamp.
	 */
	public static function mysql( ?int $timestamp = null ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp ?? self::now() );
	}

	/**
	 * Timestamp from a UTC MySQL datetime, or null when empty.
	 *
	 * @param string|null $value MySQL datetime.
	 */
	public static function from_mysql( ?string $value ): ?int {
		if ( null === $value || '' === $value || str_starts_with( $value, '0000' ) ) {
			return null;
		}
		$ts = strtotime( $value . ' UTC' );
		return false === $ts ? null : $ts;
	}

	/**
	 * The site's time zone.
	 */
	public static function tz(): DateTimeZone {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}

	/**
	 * Whole calendar days from today to the date of $timestamp, in the site's
	 * time zone. 0 = today, 1 = tomorrow, -3 = three days ago.
	 *
	 * @param int      $timestamp Target time.
	 * @param int|null $now       Reference time (default: now).
	 */
	public static function days_until( int $timestamp, ?int $now = null ): int {
		$tz    = self::tz();
		$today = ( new DateTimeImmutable( '@' . ( $now ?? self::now() ) ) )->setTimezone( $tz );
		$then  = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $tz );
		$a     = new DateTimeImmutable( $today->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );
		$b     = new DateTimeImmutable( $then->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );
		return (int) round( ( $b->getTimestamp() - $a->getTimestamp() ) / 86400 );
	}

	/**
	 * Timestamp for midnight of a Y-m-d date in the site's time zone.
	 *
	 * @param string $ymd Date as Y-m-d.
	 */
	public static function local_date_to_ts( string $ymd ): ?int {
		$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, self::tz() );
		if ( false === $d || $d->format( 'Y-m-d' ) !== $ymd ) {
			return null;
		}
		return $d->getTimestamp();
	}

	/**
	 * Y-m-d in the site's time zone, for date inputs.
	 *
	 * @param int|null $timestamp Timestamp.
	 */
	public static function local_ymd( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return '';
		}
		return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( self::tz() )->format( 'Y-m-d' );
	}

	/**
	 * Human date in the site's format.
	 *
	 * @param int|null $timestamp Timestamp.
	 */
	public static function format_date( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return '—';
		}
		return function_exists( 'wp_date' ) ? (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $timestamp ) : gmdate( 'j F Y', $timestamp );
	}

	/**
	 * Human date and time in the site's format.
	 *
	 * @param int|null $timestamp Timestamp.
	 */
	public static function format_datetime( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return '—';
		}
		$format = get_option( 'date_format', 'j F Y' ) . ' ' . get_option( 'time_format', 'H:i' );
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $timestamp ) : gmdate( 'j F Y H:i', $timestamp );
	}

	/**
	 * "in 12 days", "today", "tomorrow", "3 days ago".
	 *
	 * @param int $days Result of days_until().
	 */
	public static function relative_days( int $days ): string {
		if ( 0 === $days ) {
			return __( 'today', 'expirywatch' );
		}
		if ( 1 === $days ) {
			return __( 'tomorrow', 'expirywatch' );
		}
		if ( -1 === $days ) {
			return __( 'yesterday', 'expirywatch' );
		}
		if ( $days > 0 ) {
			/* translators: %d: number of days */
			return sprintf( _n( 'in %d day', 'in %d days', $days, 'expirywatch' ), $days );
		}
		/* translators: %d: number of days */
		return sprintf( _n( '%d day ago', '%d days ago', -$days, 'expirywatch' ), -$days );
	}

	/**
	 * "5 minutes ago" style text.
	 *
	 * @param int|null $timestamp Timestamp.
	 */
	public static function ago( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return __( 'never', 'expirywatch' );
		}
		$diff = self::now() - $timestamp;
		if ( $diff < 60 ) {
			return __( 'just now', 'expirywatch' );
		}
		/* translators: %s: human time difference such as "5 mins" */
		return sprintf( __( '%s ago', 'expirywatch' ), human_time_diff( $timestamp, self::now() ) );
	}
}
