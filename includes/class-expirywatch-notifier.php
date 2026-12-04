<?php
/**
 * Events → recipients → channels, with dedupe, retry and throttle.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * The notification engine (plan section 8.2).
 *
 * Every send is a row in expirywatch_notifications: pending, sent, retry, held
 * (over the hourly limit, waiting for a digest) or failed.
 */
final class ExpiryWatch_Notifier {

	/** Seconds before the 1st, 2nd and 3rd retry. After that: Failed. */
	public const RETRY_DELAYS = array( 300, 1800, 7200 );

	/** Emails per recipient per hour before the rest go into a digest. */
	public const THROTTLE_PER_HOUR = 10;

	/** How long held messages wait to be gathered into one digest. */
	public const DIGEST_GATHER = 900;

	/**
	 * Cached channels.
	 *
	 * @var ExpiryWatch_Channel[]|null
	 */
	private static ?array $channels = null;

	/**
	 * All registered channels, keyed by key.
	 *
	 * @return ExpiryWatch_Channel[]
	 */
	public static function channels(): array {
		if ( null === self::$channels ) {
			$channels = array(
				'email'    => new ExpiryWatch_Channel_Email(),
				'telegram' => new ExpiryWatch_Channel_Telegram(),
			);
			/**
			 * Register delivery channels. Each must implement ExpiryWatch_Channel.
			 *
			 * @param ExpiryWatch_Channel[] $channels Channels keyed by key.
			 */
			$channels = apply_filters( 'expirywatch_channels', $channels );
			$out      = array();
			foreach ( (array) $channels as $channel ) {
				if ( $channel instanceof ExpiryWatch_Channel ) {
					$out[ $channel->key() ] = $channel;
				}
			}
			self::$channels = $out;
		}
		return self::$channels;
	}

	/**
	 * Forget cached channels (after settings change, and in tests).
	 */
	public static function reset(): void {
		self::$channels = null;
	}

	/**
	 * Channels the admin has set up.
	 *
	 * @return ExpiryWatch_Channel[]
	 */
	public static function configured_channels(): array {
		return array_filter( self::channels(), static fn( ExpiryWatch_Channel $c ) => $c->is_configured() );
	}

	/**
	 * Whether any configured channel works without the site's email.
	 */
	public static function has_non_email_channel(): bool {
		foreach ( self::configured_channels() as $c ) {
			if ( ! $c->uses_site_email() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * "[Site name] text".
	 *
	 * @param string $text Subject text.
	 */
	public static function subject( string $text ): string {
		return '[' . self::site_name() . '] ' . $text;
	}

	/**
	 * Site name, decoded.
	 */
	public static function site_name(): string {
		$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Send a message to every configured channel, once per key.
	 *
	 * @param array $message key, type, severity, subject, body; optional item_id, url, to, channels.
	 * @return array Summary: status, sent, failed, queued.
	 */
	public static function notify( array $message ): array {
		$message = array_merge(
			array(
				'key'      => '',
				'type'     => 'info',
				'severity' => ExpiryWatch_Result::WARNING,
				'subject'  => '',
				'body'     => '',
				'item_id'  => 0,
				'channels' => null,
			),
			$message
		);

		/**
		 * Change or suppress (return empty) a message before it is sent.
		 *
		 * @param array $message Message.
		 */
		$message = apply_filters( 'expirywatch_notification', $message );
		if ( empty( $message ) || '' === (string) $message['key'] ) {
			return array( 'status' => 'suppressed' );
		}
		if ( self::key_exists( (string) $message['key'] ) ) {
			return array( 'status' => 'duplicate' );
		}

		$summary = array(
			'status' => 'done',
			'sent'   => 0,
			'failed' => 0,
			'queued' => 0,
		);
		$any     = false;

		foreach ( self::configured_channels() as $key => $channel ) {
			if ( is_array( $message['channels'] ) && ! in_array( $key, $message['channels'], true ) ) {
				continue;
			}
			foreach ( $channel->recipients( $message ) as $recipient ) {
				$any = true;
				$id  = self::insert_row( $message, $key, $recipient );
				if ( $channel->throttled() && self::over_limit( $key, $recipient, $id ) ) {
					self::update_row( $id, array( 'status' => 'held' ) );
					++$summary['queued'];
					continue;
				}
				if ( self::attempt( $id, $channel, $recipient, $message, 0 ) ) {
					++$summary['sent'];
				} else {
					++$summary['failed'];
				}
			}
		}

		if ( ! $any ) {
			// Record it anyway: dedupe still holds, and the dashboard shows it went nowhere.
			$id = self::insert_row( $message, 'none', '' );
			self::update_row(
				$id,
				array(
					'status'     => 'failed',
					'last_error' => __( 'No alert channel is set up.', 'expirywatch' ),
				)
			);
			$summary['status'] = 'no_channel';
		}

		do_action( 'expirywatch_notified', $message, $summary );
		return $summary;
	}

	/**
	 * Delay before the next retry after $attempts failed attempts, or null when it's time to give up.
	 *
	 * @param int $attempts Failed attempts so far (1 = the first send failed).
	 */
	public static function retry_delay( int $attempts ): ?int {
		return self::RETRY_DELAYS[ $attempts - 1 ] ?? null;
	}

	/**
	 * Whether a recipient already had THROTTLE_PER_HOUR messages on a channel this hour.
	 *
	 * @param string $channel    Channel key.
	 * @param string $recipient  Recipient.
	 * @param int    $exclude_id The row being decided.
	 */
	public static function over_limit( string $channel, string $recipient, int $exclude_id = 0 ): bool {
		global $wpdb;
		$t     = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t} WHERE channel = %s AND recipient = %s AND status <> 'held' AND id <> %d AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$channel,
				$recipient,
				$exclude_id,
				ExpiryWatch_Clock::mysql( ExpiryWatch_Clock::now() - HOUR_IN_SECONDS )
			)
		);
		return self::is_over_limit( $count );
	}

	/**
	 * Pure throttle rule.
	 *
	 * @param int $sent_this_hour Messages already sent this hour.
	 */
	public static function is_over_limit( int $sent_this_hour ): bool {
		return $sent_this_hour >= self::throttle_limit();
	}

	/**
	 * Messages per recipient per hour before the rest wait for a digest.
	 */
	public static function throttle_limit(): int {
		/**
		 * Change the hourly per-recipient limit (default 10).
		 *
		 * @param int $limit Limit.
		 */
		return max( 1, (int) apply_filters( 'expirywatch_throttle_per_hour', self::THROTTLE_PER_HOUR ) );
	}

	/**
	 * Send one row, and record the outcome.
	 *
	 * @param int         $id              Row id.
	 * @param ExpiryWatch_Channel $channel         Channel.
	 * @param string      $recipient       Recipient.
	 * @param array       $message         Message.
	 * @param int         $attempts_before Attempts before this one.
	 */
	private static function attempt( int $id, ExpiryWatch_Channel $channel, string $recipient, array $message, int $attempts_before ): bool {
		try {
			$res = $channel->send( $recipient, $message );
		} catch ( Throwable $e ) {
			$res = new WP_Error( 'expirywatch_channel', $e->getMessage() );
		}
		$attempts = $attempts_before + 1;

		if ( true === $res ) {
			self::update_row(
				$id,
				array(
					'status'          => 'sent',
					'attempts'        => $attempts,
					'last_error'      => '',
					'sent_at'         => ExpiryWatch_Clock::mysql(),
					'next_attempt_at' => null,
				)
			);
			return true;
		}

		$delay = self::retry_delay( $attempts );
		self::update_row(
			$id,
			array(
				'status'          => null === $delay ? 'failed' : 'retry',
				'attempts'        => $attempts,
				'last_error'      => self::short( is_wp_error( $res ) ? $res->get_error_message() : __( 'Unknown error', 'expirywatch' ) ),
				'next_attempt_at' => null === $delay ? null : ExpiryWatch_Clock::mysql( ExpiryWatch_Clock::now() + $delay ),
			)
		);
		return false;
	}

	/**
	 * Run due retries and send digests. Called from the tick.
	 *
	 * @return array Counts.
	 */
	public static function process_queue(): array {
		global $wpdb;
		$t      = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		$report = array(
			'retried' => 0,
			'digests' => 0,
		);

		// Retries.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE status = 'retry' AND next_attempt_at <= %s ORDER BY id ASC LIMIT 20", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ExpiryWatch_Clock::mysql()
			)
		);
		$channels = self::channels();
		foreach ( (array) $rows as $row ) {
			$channel = $channels[ $row->channel ] ?? null;
			if ( ! $channel || ! $channel->is_configured() ) {
				self::update_row(
					(int) $row->id,
					array(
						'status'     => 'failed',
						'last_error' => __( 'This channel is no longer set up.', 'expirywatch' ),
					)
				);
				continue;
			}
			self::attempt(
				(int) $row->id,
				$channel,
				(string) $row->recipient,
				array(
					'key'      => $row->event_key,
					'subject'  => $row->subject,
					'body'     => (string) $row->body,
					'severity' => $row->severity,
				),
				(int) $row->attempts
			);
			++$report['retried'];
		}

		// Digests: one message per recipient for everything held back.
		$held = $wpdb->get_results( "SELECT * FROM {$t} WHERE status = 'held' ORDER BY id ASC LIMIT 500" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$groups = array();
		foreach ( (array) $held as $row ) {
			$groups[ $row->channel . '|' . $row->recipient ][] = $row;
		}
		foreach ( $groups as $group ) {
			$first = $group[0];
			if ( ExpiryWatch_Clock::from_mysql( $first->created_at ) > ExpiryWatch_Clock::now() - self::DIGEST_GATHER ) {
				continue; // Still gathering.
			}
			$channel = $channels[ $first->channel ] ?? null;
			$ids     = array_map( static fn( $r ) => (int) $r->id, $group );
			if ( ! $channel || ! $channel->is_configured() ) {
				self::update_rows( $ids, array( 'status' => 'failed', 'last_error' => __( 'This channel is no longer set up.', 'expirywatch' ) ) );
				continue;
			}
			$res = $channel->send( (string) $first->recipient, self::digest_message( $group ) );
			if ( true === $res ) {
				self::update_rows(
					$ids,
					array(
						'status'     => 'sent',
						'last_error' => __( 'Sent in a digest', 'expirywatch' ),
						'sent_at'    => ExpiryWatch_Clock::mysql(),
					)
				);
				++$report['digests'];
			} else {
				$attempts = (int) $first->attempts + 1;
				self::update_rows(
					$ids,
					array(
						'status'     => $attempts > count( self::RETRY_DELAYS ) ? 'failed' : 'held',
						'attempts'   => $attempts,
						'last_error' => self::short( is_wp_error( $res ) ? $res->get_error_message() : '' ),
					)
				);
			}
		}

		return $report;
	}

	/**
	 * Build a digest from held rows.
	 *
	 * @param object[] $rows Rows.
	 */
	public static function digest_message( array $rows ): array {
		$count = count( $rows );
		$lines = array(
			sprintf(
				/* translators: 1: number of alerts, 2: hourly limit */
				_n( 'ExpiryWatch held back %1$d alert because more than %2$d were sent to you within an hour. Here it is.', 'ExpiryWatch held back %1$d alerts because more than %2$d were sent to you within an hour. Here they are.', $count, 'expirywatch' ),
				$count,
				self::throttle_limit()
			),
			'',
		);
		foreach ( $rows as $i => $row ) {
			$lines[] = '=== ' . ( $i + 1 ) . '. ' . $row->subject . ' ===';
			$lines[] = trim( (string) $row->body );
			$lines[] = '';
		}
		return array(
			'key'      => 'digest',
			'severity' => ExpiryWatch_Result::WARNING,
			/* translators: %d: number of alerts */
			'subject'  => self::subject( sprintf( _n( '%d alert held back (digest)', '%d alerts held back (digest)', $count, 'expirywatch' ), $count ) ),
			'body'     => implode( "\n", $lines ),
		);
	}

	/**
	 * Whether a key was already notified.
	 *
	 * @param string $key Event key.
	 */
	public static function key_exists( string $key ): bool {
		global $wpdb;
		$t = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE event_key = %s LIMIT 1", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Overall delivery status for each key: sent, partial, pending, failed.
	 *
	 * @param string[] $keys Event keys.
	 * @return array<string,string>
	 */
	public static function statuses_for_keys( array $keys ): array {
		global $wpdb;
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
		if ( empty( $keys ) ) {
			return array();
		}
		$t     = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		$place = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT event_key, status FROM {$t} WHERE event_key IN ({$place})", $keys ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $place holds one %s per key.
		$by    = array();
		foreach ( (array) $rows as $r ) {
			$by[ $r->event_key ][] = $r->status;
		}
		$out = array();
		foreach ( $by as $key => $statuses ) {
			$out[ $key ] = self::combine_statuses( $statuses );
		}
		return $out;
	}

	/**
	 * Combine per-recipient statuses into one.
	 *
	 * @param string[] $statuses Statuses.
	 */
	public static function combine_statuses( array $statuses ): string {
		$sent    = count( array_filter( $statuses, static fn( $s ) => 'sent' === $s ) );
		$pending = count( array_filter( $statuses, static fn( $s ) => in_array( $s, array( 'pending', 'retry', 'held' ), true ) ) );
		if ( $sent === count( $statuses ) ) {
			return 'sent';
		}
		if ( $sent > 0 ) {
			return 'partial';
		}
		if ( $pending > 0 ) {
			return 'pending';
		}
		return 'failed';
	}

	/**
	 * Label for a combined status.
	 *
	 * @param string $status Status.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			'sent'    => __( 'Sent', 'expirywatch' ),
			'partial' => __( 'Partly sent', 'expirywatch' ),
			'pending' => __( 'Retrying', 'expirywatch' ),
			'failed'  => __( 'Failed', 'expirywatch' ),
			default   => __( 'Not sent', 'expirywatch' ),
		};
	}

	/**
	 * Latest alerts, one entry per key.
	 *
	 * @param int $limit How many.
	 * @return array[] Each: key, subject, severity, created_at, status, channels (channel => status).
	 */
	public static function recent( int $limit = 10 ): array {
		global $wpdb;
		$t    = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT event_key, channel, status, subject, severity, created_at, last_error FROM {$t} ORDER BY id DESC LIMIT %d", $limit * 6 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $out[ $r->event_key ] ) ) {
				if ( count( $out ) >= $limit ) {
					continue;
				}
				$out[ $r->event_key ] = array(
					'key'        => $r->event_key,
					'subject'    => $r->subject,
					'severity'   => $r->severity,
					'created_at' => ExpiryWatch_Clock::from_mysql( $r->created_at ),
					'statuses'   => array(),
					'channels'   => array(),
					'error'      => '',
				);
			}
			$out[ $r->event_key ]['statuses'][]           = $r->status;
			$out[ $r->event_key ]['channels'][ $r->channel ] = $r->status;
			if ( '' !== $r->last_error && 'sent' !== $r->status ) {
				$out[ $r->event_key ]['error'] = $r->last_error;
			}
		}
		foreach ( $out as &$entry ) {
			$entry['status'] = self::combine_statuses( $entry['statuses'] );
		}
		return array_values( $out );
	}

	/**
	 * Failed sends since a time.
	 *
	 * @param int $since Timestamp.
	 */
	public static function failed_count( int $since ): int {
		global $wpdb;
		$t = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT event_key) FROM {$t} WHERE status = 'failed' AND created_at >= %s", ExpiryWatch_Clock::mysql( $since ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Alerts (distinct keys) since a time.
	 *
	 * @param int $since Timestamp.
	 */
	public static function count_since( int $since ): int {
		global $wpdb;
		$t = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT event_key) FROM {$t} WHERE created_at >= %s AND event_key NOT LIKE %s AND event_key NOT LIKE %s", ExpiryWatch_Clock::mysql( $since ), 'summary:%', 'test:%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete rows older than $days.
	 *
	 * @param int $days Days.
	 */
	public static function cleanup( int $days = 90 ): void {
		global $wpdb;
		$t = esc_sql( ExpiryWatch_Install::table( 'notifications' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s AND status IN ('sent','failed')", ExpiryWatch_Clock::mysql( ExpiryWatch_Clock::now() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Insert a pending row.
	 *
	 * @param array  $message   Message.
	 * @param string $channel   Channel key.
	 * @param string $recipient Recipient.
	 */
	private static function insert_row( array $message, string $channel, string $recipient ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			ExpiryWatch_Install::table( 'notifications' ),
			array(
				'event_key'  => substr( (string) $message['key'], 0, 191 ),
				'channel'    => $channel,
				'recipient'  => substr( $recipient, 0, 191 ),
				'subject'    => self::short( (string) $message['subject'] ),
				'body'       => (string) $message['body'],
				'severity'   => (string) $message['severity'],
				'status'     => 'pending',
				'attempts'   => 0,
				'created_at' => ExpiryWatch_Clock::mysql(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update one row.
	 *
	 * @param int   $id     Id.
	 * @param array $values Values.
	 */
	private static function update_row( int $id, array $values ): void {
		global $wpdb;
		$wpdb->update( ExpiryWatch_Install::table( 'notifications' ), $values, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Update several rows.
	 *
	 * @param int[] $ids    Ids.
	 * @param array $values Values.
	 */
	private static function update_rows( array $ids, array $values ): void {
		foreach ( $ids as $id ) {
			self::update_row( $id, $values );
		}
	}

	/**
	 * Trim text to 255 characters.
	 *
	 * @param string $text Text.
	 */
	private static function short( string $text ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 255 ) : substr( $text, 0, 255 );
	}
}
