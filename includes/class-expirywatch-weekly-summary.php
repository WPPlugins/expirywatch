<?php
/**
 * Weekly summary email to the site admin. Plain and unbranded.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * What expires next, what alerted, and what was not checked.
 */
final class ExpiryWatch_Weekly_Summary {

	public const OPTION = 'expirywatch_weekly_next';

	/**
	 * Send if due, then schedule the next one for the same time next week.
	 */
	public static function maybe_send(): bool {
		if ( ! ExpiryWatch_Settings::get( 'weekly_summary' ) ) {
			return false;
		}
		$next = (int) get_option( self::OPTION, 0 );
		if ( 0 === $next ) {
			update_option( self::OPTION, self::next_monday_morning(), false );
			return false;
		}
		if ( ExpiryWatch_Clock::now() < $next ) {
			return false;
		}
		update_option( self::OPTION, self::next_monday_morning(), false );
		self::send();
		return true;
	}

	/**
	 * Next Monday 08:00 in the site's time zone.
	 */
	public static function next_monday_morning(): int {
		$now  = ( new DateTimeImmutable( '@' . ExpiryWatch_Clock::now() ) )->setTimezone( ExpiryWatch_Clock::tz() );
		$next = $now->modify( 'next monday' )->setTime( 8, 0 );
		return $next->getTimestamp();
	}

	/**
	 * The report sections. Pro adds its own through `expirywatch_report_sections`.
	 *
	 * @return array[] Each: title, lines.
	 */
	public static function sections(): array {
		$now      = ExpiryWatch_Clock::now();
		$items    = ExpiryWatch_Items::query( array( 'status' => array( 'active', 'expired' ) ) );
		$soon     = array();
		$expired  = array();
		$unknown  = array();
		foreach ( $items as $item ) {
			$days = ExpiryWatch_Items::days_left( $item );
			if ( null === $days || ExpiryWatch_Result::NOT_CHECKED === $item->last_result ) {
				$why       = '' !== (string) $item->last_message ? $item->last_message : __( 'no expiry date yet', 'expirywatch' );
				$unknown[] = '- ' . $item->name . ': ' . $why;
			}
			if ( null === $days ) {
				continue;
			}
			$line = '- ' . $item->name . ' — ' . ExpiryWatch_Clock::format_date( ExpiryWatch_Clock::from_mysql( $item->expires_at ) ) . ' (' . ExpiryWatch_Clock::relative_days( $days ) . ')';
			if ( $days < 0 ) {
				$expired[] = $line;
			} elseif ( $days <= 30 ) {
				$soon[] = $line;
			}
		}

		$sections = array(
			array(
				/* translators: %d: count */
				'title' => sprintf( __( 'Expiring in the next 30 days (%d)', 'expirywatch' ), count( $soon ) ),
				'lines' => $soon ? $soon : array( __( 'Nothing.', 'expirywatch' ) ),
			),
			array(
				/* translators: %d: count */
				'title' => sprintf( __( 'Expired and not renewed (%d)', 'expirywatch' ), count( $expired ) ),
				'lines' => $expired ? $expired : array( __( 'Nothing.', 'expirywatch' ) ),
			),
			array(
				/* translators: %d: count */
				'title' => sprintf( __( 'Not checked (%d)', 'expirywatch' ), count( $unknown ) ),
				'lines' => $unknown ? $unknown : array( __( 'Everything was checked.', 'expirywatch' ) ),
			),
		);

		$alerts   = ExpiryWatch_Notifier::count_since( $now - WEEK_IN_SECONDS );
		$failed   = ExpiryWatch_Notifier::failed_count( $now - WEEK_IN_SECONDS );
		$activity = array(
			/* translators: %d: count */
			sprintf( __( 'Alerts sent: %d', 'expirywatch' ), $alerts ),
		);
		if ( $failed > 0 ) {
			/* translators: %d: count */
			$activity[] = sprintf( __( 'Alerts that could not be delivered: %d', 'expirywatch' ), $failed );
		}
		if ( ExpiryWatch_Mail_Failures::is_failing() ) {
			$activity[] = __( 'Site email is failing right now.', 'expirywatch' );
		}
		$sections[] = array(
			'title' => __( 'Last 7 days', 'expirywatch' ),
			'lines' => $activity,
		);

		$last       = ExpiryWatch_Scheduler::last_tick();
		$sections[] = array(
			'title' => __( 'Scheduled checks', 'expirywatch' ),
			'lines' => array(
				ExpiryWatch_Scheduler::is_overdue()
					/* translators: %s: "2 hours ago" */
					? sprintf( __( 'OVERDUE: last ran %s. Set up a server cron job (see Settings).', 'expirywatch' ), ExpiryWatch_Clock::ago( $last ) )
					/* translators: %s: "5 mins ago" */
					: sprintf( __( 'Running: last ran %s.', 'expirywatch' ), ExpiryWatch_Clock::ago( $last ) ),
			),
		);

		/**
		 * Add or change report sections.
		 *
		 * @param array[] $sections Each: title, lines.
		 * @param string  $report   Report name ("weekly").
		 */
		return (array) apply_filters( 'expirywatch_report_sections', $sections, 'weekly' );
	}

	/**
	 * Send the summary to the site admin email.
	 */
	public static function send(): array {
		$sections = self::sections();
		$lines    = array(
			/* translators: %s: site name */
			sprintf( __( 'Weekly ExpiryWatch summary for %s', 'expirywatch' ), ExpiryWatch_Notifier::site_name() ),
			'',
		);
		foreach ( $sections as $section ) {
			$lines[] = (string) ( $section['title'] ?? '' );
			foreach ( (array) ( $section['lines'] ?? array() ) as $line ) {
				$lines[] = (string) $line;
			}
			$lines[] = '';
		}
		$lines[] = __( 'Open ExpiryWatch:', 'expirywatch' ) . ' ' . admin_url( 'admin.php?page=expirywatch' );

		$soon    = count( array_filter( ExpiryWatch_Items::query( array( 'status' => array( 'active' ), 'expires_before' => ExpiryWatch_Clock::now() + 31 * DAY_IN_SECONDS ) ) ) );
		$expired = ExpiryWatch_Items::counts()['expired'];

		return ExpiryWatch_Notifier::notify(
			array(
				'key'      => 'summary:' . gmdate( 'o-W', ExpiryWatch_Clock::now() ) . ':' . ExpiryWatch_Clock::now(),
				'type'     => 'summary',
				'severity' => ExpiryWatch_Result::OK,
				/* translators: 1: expiring soon count, 2: expired count */
				'subject'  => ExpiryWatch_Notifier::subject( sprintf( __( 'Weekly summary: %1$d expiring soon, %2$d expired', 'expirywatch' ), $soon, $expired ) ),
				'body'     => implode( "\n", $lines ),
				'channels' => array( 'email' ),
				'to'       => array( (string) get_option( 'admin_email' ) ),
			)
		);
	}
}
