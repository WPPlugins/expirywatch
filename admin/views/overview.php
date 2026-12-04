<?php
/**
 * Overview: expiring soon, expired, not checked, latest alerts, cron health.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_items     = ExpiryWatch_Items::query( array( 'status' => array( 'active', 'expired' ) ) );
$expirywatch_soon      = array();
$expirywatch_expired   = array();
$expirywatch_unchecked = array();
foreach ( $expirywatch_items as $expirywatch_item ) {
	$expirywatch_days = ExpiryWatch_Items::days_left( $expirywatch_item );
	if ( null === $expirywatch_days || ExpiryWatch_Result::NOT_CHECKED === $expirywatch_item->last_result ) {
		$expirywatch_unchecked[] = $expirywatch_item;
	}
	if ( null === $expirywatch_days ) {
		continue;
	}
	if ( $expirywatch_days < 0 ) {
		$expirywatch_expired[] = $expirywatch_item;
	} elseif ( $expirywatch_days <= 30 ) {
		$expirywatch_soon[] = $expirywatch_item;
	}
}
$expirywatch_alerts       = ExpiryWatch_Notifier::recent( 8 );
$expirywatch_last_tick    = ExpiryWatch_Scheduler::last_tick();
$expirywatch_next_tick    = ExpiryWatch_Scheduler::next_tick();
$expirywatch_overdue      = ExpiryWatch_Scheduler::is_overdue();
$expirywatch_channels     = ExpiryWatch_Notifier::configured_channels();
$expirywatch_mail_failing = ExpiryWatch_Mail_Failures::is_failing();

/**
 * One list of items.
 *
 * @param object[] $list  Items.
 * @param string   $empty Text when empty.
 * @param bool     $why   Show the last check message instead of the date.
 */
$expirywatch_list = static function ( array $list, string $empty, bool $why = false ): void {
	if ( empty( $list ) ) {
		echo '<p class="expirywatch-muted">' . esc_html( $empty ) . '</p>';
		return;
	}
	echo '<ul class="expirywatch-list">';
	foreach ( array_slice( $list, 0, 10 ) as $it ) {
		$days = ExpiryWatch_Items::days_left( $it );
		echo '<li>';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=expirywatch-register&action=edit&id=' . (int) $it->id ) ) . '">' . esc_html( $it->name ) . '</a>';
		if ( $why ) {
			$text = '' !== (string) $it->last_message ? $it->last_message : __( 'No expiry date yet.', 'expirywatch' );
			echo '<span class="expirywatch-muted"> — ' . esc_html( $text ) . '</span>';
		} elseif ( null !== $days ) {
			echo ' ' . ExpiryWatch_Admin::badge( ExpiryWatch_Result::severity_for_days( $days ), ExpiryWatch_Clock::relative_days( $days ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge().
			echo '<span class="expirywatch-muted"> ' . esc_html( ExpiryWatch_Clock::format_date( ExpiryWatch_Clock::from_mysql( $it->expires_at ) ) ) . '</span>';
		}
		echo '</li>';
	}
	echo '</ul>';
	if ( count( $list ) > 10 ) {
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=expirywatch-register' ) ) . '">' . esc_html__( 'See all in the register', 'expirywatch' ) . '</a></p>';
	}
};
?>

<?php if ( $expirywatch_overdue ) : ?>
	<div class="notice notice-error inline expirywatch-notice">
		<p><strong><?php esc_html_e( 'Scheduled checks are not running.', 'expirywatch' ); ?></strong>
		<?php
		printf(
			/* translators: %s: "3 hours ago" */
			esc_html__( 'The last check ran %s. Reminders and checks are paused until WP-Cron runs again. Low-traffic sites need a server cron job.', 'expirywatch' ),
			esc_html( ExpiryWatch_Clock::ago( $expirywatch_last_tick ) )
		);
		?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=expirywatch-settings#expirywatch-cron' ) ); ?>"><?php esc_html_e( 'How to set up server cron', 'expirywatch' ); ?></a></p>
	</div>
<?php endif; ?>

<?php if ( $expirywatch_mail_failing ) : ?>
	<div class="notice notice-error inline expirywatch-notice">
		<p><strong><?php esc_html_e( 'Site email is failing.', 'expirywatch' ); ?></strong>
		<?php echo esc_html( ExpiryWatch_Mail_Failures::state()['last_error'] ); ?></p>
	</div>
<?php endif; ?>

<?php if ( empty( $expirywatch_channels ) ) : ?>
	<div class="notice notice-error inline expirywatch-notice">
		<p><strong><?php esc_html_e( 'No alert channel is set up, so nobody will be told anything.', 'expirywatch' ); ?></strong>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=expirywatch-settings' ) ); ?>"><?php esc_html_e( 'Add recipients', 'expirywatch' ); ?></a></p>
	</div>
<?php elseif ( ExpiryWatch_Settings::get( 'mail_failure_alerts' ) && ! ExpiryWatch_Notifier::has_non_email_channel() ) : ?>
	<div class="notice notice-warning inline expirywatch-notice">
		<p><strong><?php esc_html_e( 'Mail failure alerts need a second channel.', 'expirywatch' ); ?></strong>
		<?php esc_html_e( 'If the site\'s email breaks, an email alert cannot report it. Set up Telegram so you still hear about it.', 'expirywatch' ); ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=expirywatch-settings#expirywatch-telegram' ) ); ?>"><?php esc_html_e( 'Set up Telegram', 'expirywatch' ); ?></a></p>
	</div>
<?php endif; ?>

<?php if ( ExpiryWatch_Settings::telegram_token_unreadable() ) : ?>
	<div class="notice notice-warning inline expirywatch-notice">
		<p><?php esc_html_e( 'The saved Telegram bot token can no longer be read (the site\'s security keys changed). Enter it again in Settings.', 'expirywatch' ); ?></p>
	</div>
<?php endif; ?>

<div class="expirywatch-grid">
	<section class="expirywatch-card">
		<h2>
			<?php esc_html_e( 'Expiring in the next 30 days', 'expirywatch' ); ?>
			<span class="expirywatch-count"><?php echo (int) count( $expirywatch_soon ); ?></span>
		</h2>
		<?php $expirywatch_list( $expirywatch_soon, __( 'Nothing expires in the next 30 days.', 'expirywatch' ) ); ?>
	</section>

	<section class="expirywatch-card<?php echo $expirywatch_expired ? ' expirywatch-card--critical' : ''; ?>">
		<h2>
			<?php esc_html_e( 'Expired', 'expirywatch' ); ?>
			<span class="expirywatch-count"><?php echo (int) count( $expirywatch_expired ); ?></span>
		</h2>
		<?php $expirywatch_list( $expirywatch_expired, __( 'Nothing has expired.', 'expirywatch' ) ); ?>
	</section>

	<section class="expirywatch-card">
		<h2>
			<?php esc_html_e( 'Not checked', 'expirywatch' ); ?>
			<span class="expirywatch-count"><?php echo (int) count( $expirywatch_unchecked ); ?></span>
		</h2>
		<?php $expirywatch_list( $expirywatch_unchecked, __( 'Everything has a date and its last check worked.', 'expirywatch' ), true ); ?>
	</section>

	<section class="expirywatch-card">
		<h2><?php esc_html_e( 'Scheduled checks', 'expirywatch' ); ?></h2>
		<p>
			<?php echo $expirywatch_overdue ? ExpiryWatch_Admin::badge( ExpiryWatch_Result::CRITICAL, __( 'Overdue', 'expirywatch' ) ) : ExpiryWatch_Admin::badge( ExpiryWatch_Result::OK, __( 'Running', 'expirywatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</p>
		<table class="expirywatch-kv">
			<tr><th><?php esc_html_e( 'Last check ran', 'expirywatch' ); ?></th><td><?php echo esc_html( ExpiryWatch_Clock::ago( $expirywatch_last_tick ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Next check', 'expirywatch' ); ?></th><td><?php echo esc_html( $expirywatch_next_tick ? ExpiryWatch_Clock::format_datetime( $expirywatch_next_tick ) : __( 'not scheduled', 'expirywatch' ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Alert channels', 'expirywatch' ); ?></th><td><?php echo esc_html( $expirywatch_channels ? implode( ', ', array_map( static fn( $c ) => $c->label(), $expirywatch_channels ) ) : __( 'none', 'expirywatch' ) ); ?></td></tr>
		</table>
		<div class="expirywatch-actions">
			<?php ExpiryWatch_Admin::post_button( 'run_checks', __( 'Run all checks now', 'expirywatch' ), 'button button-primary' ); ?>
			<?php ExpiryWatch_Admin::post_button( 'send_test', __( 'Send test alert', 'expirywatch' ) ); ?>
		</div>
	</section>
</div>

<section class="expirywatch-card expirywatch-card--wide">
	<h2><?php esc_html_e( 'Latest alerts', 'expirywatch' ); ?></h2>
	<?php if ( empty( $expirywatch_alerts ) ) : ?>
		<p class="expirywatch-muted"><?php esc_html_e( 'No alerts yet.', 'expirywatch' ); ?></p>
	<?php else : ?>
		<table class="widefat striped expirywatch-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'expirywatch' ); ?></th>
					<th><?php esc_html_e( 'Alert', 'expirywatch' ); ?></th>
					<th><?php esc_html_e( 'Delivery', 'expirywatch' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $expirywatch_alerts as $expirywatch_alert ) : ?>
				<tr>
					<td><?php echo esc_html( ExpiryWatch_Clock::ago( $expirywatch_alert['created_at'] ) ); ?></td>
					<td><?php echo esc_html( $expirywatch_alert['subject'] ); ?></td>
					<td>
						<?php
						$expirywatch_status_class = 'sent' === $expirywatch_alert['status'] ? ExpiryWatch_Result::OK : ( 'failed' === $expirywatch_alert['status'] ? ExpiryWatch_Result::CRITICAL : ExpiryWatch_Result::WARNING );
						echo ExpiryWatch_Admin::badge( $expirywatch_status_class, ExpiryWatch_Notifier::status_label( $expirywatch_alert['status'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						echo ' <span class="expirywatch-muted">' . esc_html( implode( ', ', array_keys( $expirywatch_alert['channels'] ) ) ) . '</span>';
						if ( '' !== $expirywatch_alert['error'] ) {
							echo '<br><span class="expirywatch-error">' . esc_html( $expirywatch_alert['error'] ) . '</span>';
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</section>

<section class="expirywatch-card expirywatch-card--wide expirywatch-card--tip">
	<h2><?php esc_html_e( 'What a plugin cannot see', 'expirywatch' ); ?></h2>
	<p>
		<?php
		printf(
			/* translators: %s: site URL */
			esc_html__( 'If the whole server is down, WordPress cannot send anything. Add a free uptime check for %s at UptimeRobot (or any uptime service) so you hear about that too.', 'expirywatch' ),
			'<code>' . esc_html( home_url( '/' ) ) . '</code>'
		);
		?>
		<a href="https://uptimerobot.com/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open UptimeRobot', 'expirywatch' ); ?></a>
	</p>
</section>
