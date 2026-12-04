<?php
/**
 * Site email failure alerts, from WordPress's own wp_mail_failed signal.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Works with FluentSMTP, WP Mail SMTP, Post SMTP or none, because it
 * listens to WordPress rather than to a mailer.
 *
 * - The first failure alerts straight away.
 * - Repeats within an hour are grouped into one alert.
 * - A "recovered" alert goes out after the next success.
 *
 * It proves only that WordPress reported a failure. It can't prove that
 * mail which "succeeded" arrived.
 */
final class ExpiryWatch_Mail_Failures {

	public const OPTION = 'expirywatch_mail_state';
	public const WINDOW = 3600;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_failed' ), 10, 1 );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_succeeded' ), 10, 0 );
	}

	/**
	 * Fresh state.
	 */
	public static function default_state(): array {
		return array(
			'status'          => 'ok',
			'first_failed_at' => 0,
			'last_failed_at'  => 0,
			'last_alert_at'   => 0,
			'total'           => 0,
			'since_alert'     => 0,
			'last_error'      => '',
			'recovered_at'    => 0,
		);
	}

	/**
	 * The state machine, with no side effects (tested directly).
	 *
	 * @param array  $state Current state.
	 * @param string $event "fail", "success" or "tick".
	 * @param int    $now   Timestamp.
	 * @param string $error Error message for "fail".
	 * @return array{0:array,1:array|null} New state, and the alert to send (kind: first, repeat, recovered) or null.
	 */
	public static function transition( array $state, string $event, int $now, string $error = '' ): array {
		$state = array_merge( self::default_state(), $state );
		$alert = null;

		if ( 'fail' === $event ) {
			if ( 'ok' === $state['status'] ) {
				$state = array_merge(
					$state,
					array(
						'status'          => 'failing',
						'first_failed_at' => $now,
						'last_failed_at'  => $now,
						'last_alert_at'   => $now,
						'total'           => 1,
						'since_alert'     => 0,
						'last_error'      => $error,
					)
				);
				$alert = array(
					'kind'  => 'first',
					'error' => $error,
				);
			} else {
				++$state['total'];
				$state['last_failed_at'] = $now;
				$state['last_error']     = $error;
				if ( $now - (int) $state['last_alert_at'] >= self::WINDOW ) {
					$alert                  = array(
						'kind'  => 'repeat',
						'count' => (int) $state['since_alert'] + 1,
						'error' => $error,
					);
					$state['since_alert']   = 0;
					$state['last_alert_at'] = $now;
				} else {
					++$state['since_alert'];
				}
			}
		} elseif ( 'tick' === $event ) {
			if ( 'failing' === $state['status'] && (int) $state['since_alert'] > 0 && $now - (int) $state['last_alert_at'] >= self::WINDOW ) {
				$alert                  = array(
					'kind'  => 'repeat',
					'count' => (int) $state['since_alert'],
					'error' => (string) $state['last_error'],
				);
				$state['since_alert']   = 0;
				$state['last_alert_at'] = $now;
			}
		} elseif ( 'success' === $event ) {
			if ( 'failing' === $state['status'] ) {
				$alert                 = array(
					'kind'  => 'recovered',
					'total' => (int) $state['total'],
					'since' => (int) $state['first_failed_at'],
				);
				$state                 = self::default_state();
				$state['recovered_at'] = $now;
			}
		}

		return array( $state, $alert );
	}

	/**
	 * Current state.
	 */
	public static function state(): array {
		$s = get_option( self::OPTION, array() );
		return array_merge( self::default_state(), is_array( $s ) ? $s : array() );
	}

	/**
	 * Whether site email is failing right now.
	 */
	public static function is_failing(): bool {
		return 'failing' === self::state()['status'];
	}

	/**
	 * Hook: wp_mail_failed.
	 *
	 * @param WP_Error|mixed $error Error.
	 */
	public static function on_failed( $error ): void {
		if ( ! ExpiryWatch_Settings::get( 'mail_failure_alerts' ) ) {
			return;
		}
		$message = is_wp_error( $error ) ? $error->get_error_message() : __( 'Unknown error', 'expirywatch' );
		self::apply( 'fail', function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 ) );
	}

	/**
	 * Hook: wp_mail_succeeded. Cheap when all is well: one autoloaded option read.
	 */
	public static function on_succeeded(): void {
		if ( 'failing' !== self::state()['status'] ) {
			return;
		}
		self::apply( 'success' );
	}

	/**
	 * Tick: send the grouped alert once an hour while failing.
	 */
	public static function tick(): void {
		if ( ExpiryWatch_Settings::get( 'mail_failure_alerts' ) && self::is_failing() ) {
			self::apply( 'tick' );
		}
	}

	/**
	 * Run a transition, save, then alert. The state is saved before the
	 * alert is sent, so if the alert's own email fails, that failure is
	 * grouped instead of starting a loop.
	 *
	 * @param string $event Event.
	 * @param string $error Error.
	 */
	private static function apply( string $event, string $error = '' ): void {
		[ $state, $alert ] = self::transition( self::state(), $event, ExpiryWatch_Clock::now(), $error );
		update_option( self::OPTION, $state, true );
		if ( null !== $alert ) {
			self::send( $alert, $state );
		}
	}

	/**
	 * Send an alert to all channels.
	 *
	 * @param array $alert Alert.
	 * @param array $state State after the transition.
	 */
	private static function send( array $alert, array $state ): void {
		$now   = ExpiryWatch_Clock::now();
		$lines = array();
		switch ( $alert['kind'] ) {
			case 'first':
				$type     = 'mail_failed';
				$severity = ExpiryWatch_Result::CRITICAL;
				$subject  = __( 'Site email is failing', 'expirywatch' );
				$lines[]  = __( 'WordPress reported that an email from this site could not be sent.', 'expirywatch' );
				$lines[]  = '';
				$lines[]  = __( 'Error:', 'expirywatch' ) . ' ' . $alert['error'];
				$lines[]  = __( 'Time:', 'expirywatch' ) . ' ' . ExpiryWatch_Clock::format_datetime( $now );
				$lines[]  = '';
				$lines[]  = __( 'Contact forms, password resets and order emails may not be reaching anyone. Check your SMTP plugin (FluentSMTP, WP Mail SMTP, Post SMTP) or your host\'s mail service.', 'expirywatch' );
				$lines[]  = __( 'Further failures are grouped into one alert per hour. You will hear when email works again.', 'expirywatch' );
				$key      = 'mail:failed:' . $state['first_failed_at'];
				break;
			case 'repeat':
				$type     = 'mail_failing';
				$severity = ExpiryWatch_Result::CRITICAL;
				/* translators: %d: number of failures */
				$subject  = sprintf( _n( 'Site email is still failing (%d more failure)', 'Site email is still failing (%d more failures)', (int) $alert['count'], 'expirywatch' ), (int) $alert['count'] );
				/* translators: %s: date and time */
				$lines[]  = sprintf( __( 'Email from this site has been failing since %s.', 'expirywatch' ), ExpiryWatch_Clock::format_datetime( (int) $state['first_failed_at'] ) );
				/* translators: %d: number of failures */
				$lines[]  = sprintf( __( 'Failures so far: %d', 'expirywatch' ), (int) $state['total'] );
				$lines[]  = __( 'Latest error:', 'expirywatch' ) . ' ' . $alert['error'];
				$key      = 'mail:failing:' . $state['first_failed_at'] . ':' . $now;
				break;
			default:
				$type     = 'mail_recovered';
				$severity = ExpiryWatch_Result::OK;
				$subject  = __( 'Site email is working again', 'expirywatch' );
				/* translators: 1: date and time, 2: number of failures */
				$lines[]  = sprintf( __( 'Email from this site failed from %1$s, %2$d times in all, and has just been sent successfully.', 'expirywatch' ), ExpiryWatch_Clock::format_datetime( (int) $alert['since'] ), (int) $alert['total'] );
				$lines[]  = __( 'Emails that failed meanwhile were not re-sent. Check for missed contact-form entries or orders.', 'expirywatch' );
				$key      = 'mail:recovered:' . $alert['since'];
				break;
		}
		$lines[] = '';
		/* translators: %s: site URL */
		$lines[] = sprintf( __( 'Site: %s', 'expirywatch' ), home_url( '/' ) );

		ExpiryWatch_Events::log_system( $type, $subject, (string) ( $alert['error'] ?? '' ), $key );
		ExpiryWatch_Notifier::notify(
			array(
				'key'      => $key,
				'type'     => 'mail',
				'severity' => $severity,
				'subject'  => ExpiryWatch_Notifier::subject( $subject ),
				'body'     => implode( "\n", $lines ),
			)
		);
	}
}
