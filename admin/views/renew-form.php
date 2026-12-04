<?php
/**
 * Mark renewed: asks for the new expiry date.
 *
 * Variables: $item (object).
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_current = ExpiryWatch_Clock::from_mysql( $item->expires_at );
$expirywatch_suggest = $expirywatch_current ? ExpiryWatch_Clock::local_ymd( (int) strtotime( '+1 year', $expirywatch_current ) ) : '';
?>
<h2>
	<?php
	/* translators: %s: item name */
	printf( esc_html__( 'Mark "%s" renewed', 'expirywatch' ), esc_html( $item->name ) );
	?>
</h2>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="expirywatch-form">
	<input type="hidden" name="action" value="expirywatch_renew_item">
	<input type="hidden" name="id" value="<?php echo (int) $item->id; ?>">
	<?php wp_nonce_field( 'expirywatch_renew_item' ); ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Current expiry date', 'expirywatch' ); ?></th>
			<td><?php echo esc_html( ExpiryWatch_Clock::format_date( $expirywatch_current ) ); ?></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-new-date"><?php esc_html_e( 'New expiry date', 'expirywatch' ); ?></label></th>
			<td>
				<input type="date" id="expirywatch-new-date" name="expires_at" required value="<?php echo esc_attr( $expirywatch_suggest ); ?>">
				<p class="description"><?php esc_html_e( 'Reminders restart from the new date. Check the date in the provider\'s dashboard rather than guessing.', 'expirywatch' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-note"><?php esc_html_e( 'Note (optional)', 'expirywatch' ); ?></label></th>
			<td><textarea id="expirywatch-note" name="note" rows="2" class="large-text"></textarea></td>
		</tr>
	</table>
	<p class="submit">
		<button type="submit" class="button button-primary"><?php esc_html_e( 'Mark renewed', 'expirywatch' ); ?></button>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=expirywatch-register' ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'expirywatch' ); ?></a>
	</p>
</form>
