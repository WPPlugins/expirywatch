<?php
/**
 * One cron tick every 15 minutes, with a lock and catch-up.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * The tick asks each check whether it's due. At most N network checks run
 * per tick, so a shared host is never hammered.
 */
final class ExpiryWatch_Scheduler {

	public const HOOK     = 'expirywatch_tick';
	public const INTERVAL = 'expirywatch_15min';
	public const LOCK     = 'expirywatch_lock';
	public const LOCK_TTL = 600;
	public const OVERDUE  = 7200;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( __CLASS__, 'run_tick' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_catch_up' ) );
		add_action( 'wp_ajax_expirywatch_catch_up', array( __CLASS__, 'ajax_catch_up' ) );
		add_action( 'wp_ajax_nopriv_expirywatch_catch_up', array( __CLASS__, 'ajax_catch_up' ) );
	}

	/**
	 * Add the 15-minute interval.
	 *
	 * @param array $schedules Schedules.
	 */
	public static function cron_schedules( $schedules ): array {
		$schedules                   = (array) $schedules;
		$schedules[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (ExpiryWatch)', 'expirywatch' ),
		);
		return $schedules;
	}

	/**
	 * Make sure the tick is scheduled.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
			wp_schedule_event( ExpiryWatch_Clock::now() + 60, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Remove the tick.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Cron callback.
	 */
	public static function run_tick(): void {
		self::tick();
	}

	/**
	 * One tick. Returns a report, or null when another tick holds the lock.
	 *
	 * @param bool $force Run every check now, ignoring intervals ("Run all checks now").
	 */
	public static function tick( bool $force = false ): ?array {
		$lock = new ExpiryWatch_Lock( self::LOCK, self::LOCK_TTL );
		if ( ! $lock->acquire() ) {
			return null;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- "Run all checks now" can make up to 25 network checks of 10 seconds each; some hosts disable this function, hence @.
		}

		$report = array(
			'checks'    => 0,
			'deferred'  => 0,
			'reminders' => 0,
		);
		try {
			ExpiryWatch_Install::maybe_upgrade();

			$limit = max( 1, min( 50, (int) ExpiryWatch_Settings::get( 'checks_per_tick' ) ) );
			if ( $force ) {
				$limit = max( $limit, 25 );
			}
			$network = 0;
			foreach ( self::due( $force ) as [ $check, $target ] ) {
				if ( $check->uses_network() ) {
					if ( $network >= $limit ) {
						++$report['deferred'];
						continue;
					}
					++$network;
				}
				self::run_check( $check, $target );
				++$report['checks'];
			}

			ExpiryWatch_Items::refresh_statuses();
			$report['reminders'] = ExpiryWatch_Reminders::process();
			ExpiryWatch_Events::flush_stale();
			ExpiryWatch_Mail_Failures::tick();
			ExpiryWatch_Notifier::process_queue();
			ExpiryWatch_Weekly_Summary::maybe_send();
			self::maybe_cleanup();

			/**
			 * After each tick. Pro runs its heartbeat ping here.
			 *
			 * @param array $report What the tick did.
			 */
			do_action( 'expirywatch_after_tick', $report );

			update_option( 'expirywatch_last_tick', ExpiryWatch_Clock::now(), false );
		} finally {
			$lock->release();
		}
		return $report;
	}

	/**
	 * Due (check, target) pairs, least recently checked first.
	 *
	 * @param bool $force Ignore intervals.
	 * @return array<int,array{0:ExpiryWatch_Check,1:string}>
	 */
	public static function due( bool $force = false ): array {
		$latest = self::latest_results();
		$now    = ExpiryWatch_Clock::now();
		$due    = array();
		foreach ( ExpiryWatch_Checks::all() as $key => $check ) {
			foreach ( array_keys( $check->targets() ) as $target ) {
				$target = (string) $target;
				$last   = $latest[ $key . '|' . $target ] ?? null;
				$when   = $last ? (int) $last['at'] : 0;
				if ( ! $force && $last ) {
					$wait = ExpiryWatch_Result::NOT_CHECKED === $last['status'] ? min( $check->interval(), $check->retry_interval() ) : $check->interval();
					if ( $now - $when < $wait ) {
						continue;
					}
				}
				$due[] = array( $check, $target, $when );
			}
		}
		usort( $due, static fn( $a, $b ) => $a[2] <=> $b[2] );
		return array_map( static fn( $d ) => array( $d[0], $d[1] ), $due );
	}

	/**
	 * Latest result per (check, target).
	 *
	 * @return array<string,array{status:string,at:int}>
	 */
	private static function latest_results(): array {
		global $wpdb;
		$t    = esc_sql( ExpiryWatch_Install::table( 'results' ) );
		$rows = $wpdb->get_results( "SELECT r.check_key, r.target, r.status, r.checked_at FROM {$t} r INNER JOIN (SELECT MAX(id) AS id FROM {$t} GROUP BY check_key, target) m ON m.id = r.id" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->check_key . '|' . $r->target ] = array(
				'status' => (string) $r->status,
				'at'     => (int) ExpiryWatch_Clock::from_mysql( $r->checked_at ),
			);
		}
		return $out;
	}

	/**
	 * Run one check now, store the result and send problem/recovery alerts.
	 *
	 * @param ExpiryWatch_Check $check  Check.
	 * @param string    $target Target.
	 */
	public static function run_check( ExpiryWatch_Check $check, string $target ): ExpiryWatch_Result {
		try {
			$result = $check->run( $target );
		} catch ( Throwable $e ) {
			/* translators: %s: error */
			$result = ExpiryWatch_Result::not_checked( sprintf( __( 'The check failed: %s', 'expirywatch' ), $e->getMessage() ) );
		}

		$previous = self::previous_answer( $check->key(), $target );

		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			ExpiryWatch_Install::table( 'results' ),
			array(
				'check_key'  => $check->key(),
				'target'     => substr( $target, 0, 191 ),
				'status'     => $result->status,
				'message'    => function_exists( 'mb_substr' ) ? mb_substr( $result->message, 0, 255 ) : substr( $result->message, 0, 255 ),
				'data'       => wp_json_encode( $result->to_storage() ),
				'checked_at' => ExpiryWatch_Clock::mysql(),
			)
		);

		$check->after_run( $target, $result );
		self::maybe_alert( $check, $target, $result, $previous );

		/**
		 * A check produced a result.
		 *
		 * @param string      $check_key Check.
		 * @param string      $target    Target.
		 * @param ExpiryWatch_Result  $result    Result.
		 * @param array|null  $previous  Previous real answer (status, alert) or null.
		 */
		do_action( 'expirywatch_check_result', $check->key(), $target, $result, $previous );
		return $result;
	}

	/**
	 * The last result that was a real answer (not Not checked), so a timeout
	 * between a problem and its fix doesn't hide the recovery.
	 *
	 * @param string $check_key Check.
	 * @param string $target    Target.
	 * @return array{status:string,alert:bool}|null
	 */
	private static function previous_answer( string $check_key, string $target ): ?array {
		global $wpdb;
		$t   = esc_sql( ExpiryWatch_Install::table( 'results' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, data FROM {$t} WHERE check_key = %s AND target = %s AND status <> %s ORDER BY id DESC LIMIT 1", $check_key, $target, ExpiryWatch_Result::NOT_CHECKED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$data = json_decode( (string) $row->data, true );
		return array(
			'status' => (string) $row->status,
			'alert'  => is_array( $data ) && ! empty( $data['alert'] ),
		);
	}

	/**
	 * Alert on a new problem, and once on recovery. Expiry dates are left
	 * to the reminder schedule, so they don't alert here.
	 *
	 * @param ExpiryWatch_Check  $check    Check.
	 * @param string     $target   Target.
	 * @param ExpiryWatch_Result $result   New result.
	 * @param array|null $previous Previous real answer.
	 */
	private static function maybe_alert( ExpiryWatch_Check $check, string $target, ExpiryWatch_Result $result, ?array $previous ): void {
		$decision = self::alert_decision( $result, $previous );
		if ( null === $decision ) {
			return;
		}
		$label = $check->targets()[ $target ] ?? $target;
		$now   = ExpiryWatch_Clock::now();
		if ( 'problem' === $decision ) {
			/* translators: 1: check name, 2: target name */
			$subject = sprintf( __( 'Problem: %1$s for %2$s', 'expirywatch' ), $check->label(), $label );
			$body    = $result->message;
		} else {
			/* translators: 1: check name, 2: target name */
			$subject = sprintf( __( 'Recovered: %1$s for %2$s', 'expirywatch' ), $check->label(), $label );
			$body    = __( 'The problem reported earlier is fixed.', 'expirywatch' ) . "\n\n" . $result->message;
		}
		$body .= "\n\n" . admin_url( 'admin.php?page=expirywatch' );
		ExpiryWatch_Notifier::notify(
			array(
				'key'      => 'check:' . $check->key() . ':' . $target . ':' . $decision . ':' . $now,
				'type'     => 'check',
				'severity' => 'problem' === $decision ? ExpiryWatch_Result::CRITICAL : ExpiryWatch_Result::OK,
				'subject'  => ExpiryWatch_Notifier::subject( $subject ),
				'body'     => $body,
				'item_id'  => ctype_digit( $target ) ? (int) $target : 0,
			)
		);
	}

	/**
	 * Pure rule: "problem", "recovered" or null.
	 *
	 * @param ExpiryWatch_Result $result   New result.
	 * @param array|null $previous Previous real answer.
	 */
	public static function alert_decision( ExpiryWatch_Result $result, ?array $previous ): ?string {
		if ( $result->alert && ExpiryWatch_Result::CRITICAL === $result->status ) {
			$was_problem = $previous && ! empty( $previous['alert'] ) && ExpiryWatch_Result::CRITICAL === $previous['status'];
			return $was_problem ? null : 'problem';
		}
		if ( ExpiryWatch_Result::NOT_CHECKED === $result->status ) {
			return null;
		}
		if ( ! $result->alert && $previous && ! empty( $previous['alert'] ) && ExpiryWatch_Result::OK !== $previous['status'] ) {
			return 'recovered';
		}
		return null;
	}

	/**
	 * Daily clean-up inside the tick.
	 */
	private static function maybe_cleanup(): void {
		$last = (int) get_option( 'expirywatch_last_cleanup', 0 );
		if ( ExpiryWatch_Clock::now() - $last < DAY_IN_SECONDS ) {
			return;
		}
		update_option( 'expirywatch_last_cleanup', ExpiryWatch_Clock::now(), false );

		global $wpdb;
		ExpiryWatch_Events::cleanup();
		ExpiryWatch_Notifier::cleanup( 90 );

		// Results: 30 days, but always keep the latest per check and target.
		$t = esc_sql( ExpiryWatch_Install::table( 'results' ) );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE r FROM {$t} r LEFT JOIN (SELECT MAX(id) AS id FROM {$t} GROUP BY check_key, target) keep ON keep.id = r.id WHERE keep.id IS NULL AND r.checked_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ExpiryWatch_Clock::mysql( ExpiryWatch_Clock::now() - 30 * DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * Time of the last completed tick.
	 */
	public static function last_tick(): ?int {
		$v = (int) get_option( 'expirywatch_last_tick', 0 );
		return $v > 0 ? $v : null;
	}

	/**
	 * Next scheduled tick.
	 */
	public static function next_tick(): ?int {
		$n = wp_next_scheduled( self::HOOK );
		return $n ? (int) $n : null;
	}

	/**
	 * Whether the last tick is over 2 hours old (or never ran, 2 hours after install).
	 */
	public static function is_overdue(): bool {
		$ref = self::last_tick() ?? (int) get_option( 'expirywatch_installed_at', ExpiryWatch_Clock::now() );
		return ExpiryWatch_Clock::now() - $ref > self::OVERDUE;
	}

	/**
	 * Catch-up: when an admin loads wp-admin and the tick is overdue, start
	 * one in the background with a non-blocking loopback request.
	 */
	public static function maybe_catch_up(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) || ! self::is_overdue() ) {
			return;
		}
		if ( get_transient( 'expirywatch_catchup_sent' ) ) {
			return;
		}
		set_transient( 'expirywatch_catchup_sent', 1, 10 * MINUTE_IN_SECONDS );
		$token = wp_generate_password( 32, false );
		set_transient( 'expirywatch_catchup_token', $token, 5 * MINUTE_IN_SECONDS );
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				'body'      => array(
					'action' => 'expirywatch_catch_up',
					'token'  => $token,
				),
			)
		);
	}

	/**
	 * The loopback request. Guarded by a one-time token, not a nonce: the
	 * request has no logged-in session.
	 */
	public static function ajax_catch_up(): void {
		$token    = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$expected = (string) get_transient( 'expirywatch_catchup_token' );
		if ( '' === $expected || '' === $token || ! hash_equals( $expected, $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		delete_transient( 'expirywatch_catchup_token' );
		ignore_user_abort( true );
		self::tick();
		wp_die( '', '', array( 'response' => 200 ) );
	}
}
