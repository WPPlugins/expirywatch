<?php
/**
 * The reminder schedule and once-only sending.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Default: 30, 15, 7 and 2 days before, on the day, then every 3 days
 * after expiry until it's resolved. Each step is sent once, keyed by
 * (item, expiry date, step), so changing the date restarts the schedule.
 */
final class ExpiryWatch_Reminders {

	/** An item added or re-dated this close to expiry (or after it) gets one alert straight away. */
	public const CATCH_UP_DAYS = 7;

	/**
	 * Default schedule.
	 *
	 * @return array{before:int[],after:int[],repeat_after:int}
	 */
	public static function default_schedule(): array {
		return array(
			'before'       => array( 30, 15, 7, 2, 0 ),
			'after'        => array(),
			'repeat_after' => 3,
		);
	}

	/**
	 * The step due now, or null. Only the latest step that has been reached
	 * is returned, so an item added 10 days before expiry gets the 15-day
	 * reminder once, not the 30-day one as well.
	 *
	 * @param int   $days_left Days until expiry (negative after).
	 * @param array $schedule  Schedule.
	 */
	public static function current_step( int $days_left, array $schedule ): ?string {
		$offset = -$days_left; // Days relative to expiry: -30 = 30 days before, 3 = 3 days after.
		$best   = null;

		foreach ( (array) ( $schedule['before'] ?? array() ) as $n ) {
			$t = -absint( $n );
			if ( $t <= $offset && ( null === $best || $t > $best ) ) {
				$best = $t;
			}
		}
		foreach ( (array) ( $schedule['after'] ?? array() ) as $n ) {
			$t = absint( $n );
			if ( $t > 0 && $t <= $offset && ( null === $best || $t > $best ) ) {
				$best = $t;
			}
		}
		$repeat = absint( $schedule['repeat_after'] ?? 0 );
		if ( $repeat > 0 && $offset >= $repeat ) {
			$t = intdiv( $offset, $repeat ) * $repeat;
			if ( null === $best || $t > $best ) {
				$best = $t;
			}
		}

		if ( null === $best ) {
			return null;
		}
		if ( 0 === $best ) {
			return 'day_0';
		}
		return $best < 0 ? 'before_' . ( -$best ) : 'after_' . $best;
	}

	/**
	 * Send whatever reminders are due. Called from the tick.
	 *
	 * @return int Reminders sent.
	 */
	public static function process(): int {
		$sent = 0;
		foreach ( ExpiryWatch_Items::query(
			array(
				'status'     => array( 'active', 'expired' ),
				'has_expiry' => true,
			)
		) as $item ) {
			$expires = ExpiryWatch_Clock::from_mysql( $item->expires_at );
			if ( null === $expires ) {
				continue;
			}
			$days = ExpiryWatch_Clock::days_until( $expires );
			/**
			 * Change the reminder schedule. Pro sets custom schedules per item here.
			 *
			 * @param array  $schedule before (days), after (days), repeat_after (days, 0 = never).
			 * @param object $item     Item.
			 */
			$schedule = self::schedule_for( $item );
			$step     = self::current_step( $days, $schedule );
			if ( null === $step ) {
				continue;
			}
			if ( ! self::claim( (int) $item->id, (string) $item->expires_at, $step ) ) {
				continue; // Already sent (or deliberately skipped) for this date.
			}
			ExpiryWatch_Notifier::notify( self::message( $item, $days, $step ) );
			++$sent;
		}
		return $sent;
	}

	/**
	 * The item's schedule, after the `expirywatch_reminder_steps` filter.
	 *
	 * @param object $item Item.
	 */
	public static function schedule_for( object $item ): array {
		/**
		 * Change the reminder schedule. Pro sets custom schedules per item here.
		 *
		 * @param array  $schedule before (days), after (days), repeat_after (days, 0 = never).
		 * @param object $item     Item.
		 */
		return (array) apply_filters( 'expirywatch_reminder_steps', self::default_schedule(), $item );
	}

	/**
	 * Days relative to expiry at which a step fires: before_30 → -30,
	 * day_0 → 0, after_3 → 3. Null for anything else.
	 *
	 * @param string $step Step.
	 */
	public static function step_offset( string $step ): ?int {
		if ( 'day_0' === $step ) {
			return 0;
		}
		if ( preg_match( '/^(before|after)_(\d+)$/', $step, $m ) ) {
			return 'before' === $m[1] ? -(int) $m[2] : (int) $m[2];
		}
		return null;
	}

	/**
	 * What to do the moment an expiry date is set or changed (pure, tested).
	 *
	 * - A step due today is sent now: it is the normal reminder, not a late one.
	 * - A step whose day has already passed is recorded as skipped and never sent.
	 * - If the date is CATCH_UP_DAYS or fewer away, or already past, one
	 *   catch-up alert is sent now instead, with the exact days left.
	 * - Later steps are left for the tick.
	 *
	 * @param int   $days_left Days until expiry (negative after).
	 * @param array $schedule  Schedule.
	 * @return array{skip:?string,send:?string} Step to record as skipped, and step to send now ("catchup" or a step).
	 */
	public static function save_plan( int $days_left, array $schedule ): array {
		$plan = array(
			'skip' => null,
			'send' => null,
		);
		$step = self::current_step( $days_left, $schedule );
		if ( null === $step ) {
			return $plan; // Nothing reached yet: every step is in the future.
		}
		if ( self::step_offset( $step ) === -$days_left ) {
			$plan['send'] = $step; // Due today.
			return $plan;
		}
		$plan['skip'] = $step; // Passed before ExpiryWatch knew the date.
		if ( $days_left <= self::CATCH_UP_DAYS ) {
			$plan['send'] = 'catchup';
		}
		return $plan;
	}

	/**
	 * Apply save_plan() for an item whose expiry date was just set or changed.
	 * Called from ExpiryWatch_Items on insert, on a date change, on restore from the
	 * archive, and when an automatic check finds a new date.
	 *
	 * @param int $item_id Item.
	 * @return string|null "catchup", the step sent now, or null when nothing was sent.
	 */
	public static function on_expiry_set( int $item_id ): ?string {
		$item = ExpiryWatch_Items::get( $item_id );
		if ( ! $item || 'archived' === $item->status ) {
			return null;
		}
		$expires = ExpiryWatch_Clock::from_mysql( $item->expires_at );
		if ( null === $expires ) {
			return null;
		}
		$days = ExpiryWatch_Clock::days_until( $expires );
		$plan = self::save_plan( $days, self::schedule_for( $item ) );

		if ( null !== $plan['skip'] ) {
			self::claim( $item_id, (string) $item->expires_at, $plan['skip'], true );
		}
		if ( null === $plan['send'] ) {
			return null;
		}
		if ( ! self::claim( $item_id, (string) $item->expires_at, $plan['send'] ) ) {
			return null; // Already sent for this date (e.g. saved twice).
		}
		ExpiryWatch_Notifier::notify( self::message( $item, $days, $plan['send'] ) );
		return $plan['send'];
	}

	/**
	 * Record a step. The unique key makes this the once-only guarantee:
	 * only the process whose insert succeeds sends.
	 *
	 * @param int    $item_id  Item.
	 * @param string $snapshot Expiry datetime.
	 * @param string $step     Step.
	 * @param bool   $skipped  True when the step is recorded so it is never sent.
	 */
	public static function claim( int $item_id, string $snapshot, string $step, bool $skipped = false ): bool {
		global $wpdb;
		$t = esc_sql( ExpiryWatch_Install::table( 'reminders' ) );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO {$t} (item_id, expires_at_snapshot, step, sent_at, skipped) VALUES (%d, %s, %s, %s, %d)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$item_id,
				$snapshot,
				$step,
				ExpiryWatch_Clock::mysql(),
				$skipped ? 1 : 0
			)
		);
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Build the reminder message.
	 *
	 * @param object $item Item.
	 * @param int    $days Days left.
	 * @param string $step Step.
	 */
	public static function message( object $item, int $days, string $step ): array {
		$expires = (int) ExpiryWatch_Clock::from_mysql( $item->expires_at );
		$name    = (string) $item->name;

		if ( $days > 0 ) {
			/* translators: 1: item name, 2: "in 7 days" */
			$headline = sprintf( __( '%1$s expires %2$s', 'expirywatch' ), $name, ExpiryWatch_Clock::relative_days( $days ) );
		} elseif ( 0 === $days ) {
			/* translators: %s: item name */
			$headline = sprintf( __( '%s expires today', 'expirywatch' ), $name );
		} else {
			/* translators: 1: item name, 2: "3 days ago" */
			$headline = sprintf( __( '%1$s expired %2$s', 'expirywatch' ), $name, ExpiryWatch_Clock::relative_days( $days ) );
		}

		$lines = array( $headline, '' );
		if ( 'catchup' === $step ) {
			$lines[] = $days < 0
				? __( 'This was added to ExpiryWatch (or its date was changed) after it had already expired, so this alert is sent straight away.', 'expirywatch' )
				: __( 'This was added to ExpiryWatch (or its date was changed) close to its expiry date, so this alert is sent straight away. Earlier reminders that were already past have been skipped; the remaining ones will follow on schedule.', 'expirywatch' );
			$lines[] = '';
		}
		$lines[] = __( 'Item:', 'expirywatch' ) . ' ' . $name;
		$lines[] = __( 'Category:', 'expirywatch' ) . ' ' . ExpiryWatch_Items::category_label( (string) $item->category );
		if ( '' !== (string) $item->provider ) {
			$lines[] = __( 'Provider:', 'expirywatch' ) . ' ' . $item->provider;
		}
		if ( '' !== (string) $item->target_host ) {
			$lines[] = __( 'Host:', 'expirywatch' ) . ' ' . $item->target_host;
		}
		if ( '' !== (string) $item->used_on ) {
			$lines[] = __( 'Used on:', 'expirywatch' ) . ' ' . $item->used_on;
		}
		$lines[] = __( 'Expiry date:', 'expirywatch' ) . ' ' . ExpiryWatch_Clock::format_date( $expires );
		if ( '' !== (string) $item->responsible ) {
			$lines[] = __( 'Responsible:', 'expirywatch' ) . ' ' . $item->responsible;
		}
		if ( '' !== trim( (string) $item->notes ) ) {
			$lines[] = '';
			$lines[] = __( 'Renewal notes:', 'expirywatch' );
			$lines[] = trim( (string) $item->notes );
		}
		$lines[] = '';
		if ( 'manual' === $item->source ) {
			$lines[] = __( 'When it is renewed, mark it renewed with the new date to stop these reminders:', 'expirywatch' );
		} else {
			$lines[] = __( 'ExpiryWatch reads this date automatically and will notice the renewal. To check now:', 'expirywatch' );
		}
		$lines[] = admin_url( 'admin.php?page=expirywatch-register' );

		return array(
			'key'      => 'reminder:' . $item->id . ':' . $item->expires_at . ':' . $step,
			'type'     => 'reminder',
			'severity' => ExpiryWatch_Result::severity_for_days( $days ) === ExpiryWatch_Result::OK ? ExpiryWatch_Result::WARNING : ExpiryWatch_Result::severity_for_days( $days ),
			'subject'  => ExpiryWatch_Notifier::subject( $headline ),
			'body'     => implode( "\n", $lines ),
			'item_id'  => (int) $item->id,
		);
	}
}
