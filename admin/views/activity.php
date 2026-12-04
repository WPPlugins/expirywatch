<?php
/**
 * Activity: recent events with delivery status.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$expirywatch_per      = 50;
$expirywatch_data     = ExpiryWatch_Events::recent( $expirywatch_page, $expirywatch_per );
$expirywatch_statuses = ExpiryWatch_Notifier::statuses_for_keys( array_map( static fn( $r ) => (string) $r->notice_key, $expirywatch_data['rows'] ) );
$expirywatch_pages    = max( 1, (int) ceil( $expirywatch_data['total'] / $expirywatch_per ) );
$expirywatch_days     = (int) ExpiryWatch_Settings::get( 'activity_retention_days' );
?>
<p class="expirywatch-muted expirywatch-intro">
	<?php
	/* translators: %d: number of days */
	printf( esc_html__( 'Dangerous changes and site email alerts from the last %d days. This is not a full activity log: only the events switched on under Alerts are recorded.', 'expirywatch' ), (int) $expirywatch_days );
	?>
</p>

<?php if ( empty( $expirywatch_data['rows'] ) ) : ?>
	<div class="expirywatch-empty"><p><?php esc_html_e( 'Nothing recorded yet.', 'expirywatch' ); ?></p></div>
<?php else : ?>
	<table class="widefat striped expirywatch-table">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'When', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Event', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'What', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Who', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Alert', 'expirywatch' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $expirywatch_data['rows'] as $expirywatch_row ) : ?>
			<?php
			$expirywatch_sev    = ExpiryWatch_Events::types()[ $expirywatch_row->event_type ]['severity'] ?? ExpiryWatch_Result::WARNING;
			$expirywatch_status = '' !== (string) $expirywatch_row->notice_key ? ( $expirywatch_statuses[ $expirywatch_row->notice_key ] ?? '' ) : ( (int) $expirywatch_row->notified ? '' : 'pending' );
			$expirywatch_when   = ExpiryWatch_Clock::from_mysql( $expirywatch_row->created_at );
			?>
			<tr>
				<td title="<?php echo esc_attr( ExpiryWatch_Clock::format_datetime( $expirywatch_when ) ); ?>"><?php echo esc_html( ExpiryWatch_Clock::ago( $expirywatch_when ) ); ?></td>
				<td><?php echo ExpiryWatch_Admin::badge( $expirywatch_sev, ExpiryWatch_Events::label( $expirywatch_row->event_type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
				<td>
					<?php if ( '' !== (string) $expirywatch_row->object_url && 'system' !== $expirywatch_row->object_type ) : ?>
						<a href="<?php echo esc_url( $expirywatch_row->object_url ); ?>"><?php echo esc_html( $expirywatch_row->object_title ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $expirywatch_row->object_title ); ?>
					<?php endif; ?>
					<?php if ( (int) $expirywatch_row->object_id > 0 ) : ?>
						<span class="expirywatch-muted">(ID <?php echo (int) $expirywatch_row->object_id; ?>)</span>
					<?php endif; ?>
					<?php if ( '' !== (string) $expirywatch_row->detail ) : ?>
						<div class="expirywatch-muted"><?php echo esc_html( $expirywatch_row->detail ); ?></div>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( 'system' === $expirywatch_row->object_type ? '—' : ExpiryWatch_Events::actor_label( $expirywatch_row ) ); ?></td>
				<td>
					<?php
					if ( '' === $expirywatch_status ) {
						echo '<span class="expirywatch-muted">' . esc_html__( 'Not sent', 'expirywatch' ) . '</span>';
					} else {
						$expirywatch_class = 'sent' === $expirywatch_status ? ExpiryWatch_Result::OK : ( 'failed' === $expirywatch_status ? ExpiryWatch_Result::CRITICAL : ExpiryWatch_Result::WARNING );
						echo ExpiryWatch_Admin::badge( $expirywatch_class, ExpiryWatch_Notifier::status_label( $expirywatch_status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<?php if ( $expirywatch_pages > 1 ) : ?>
		<div class="tablenav"><div class="tablenav-pages">
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', admin_url( 'admin.php?page=expirywatch-activity' ) ),
						'format'  => '',
						'current' => $expirywatch_page,
						'total'   => $expirywatch_pages,
					)
				)
			);
			?>
		</div></div>
	<?php endif; ?>
<?php endif; ?>
