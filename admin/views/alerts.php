<?php
/**
 * Alerts: switch each dangerous-change alert on or off.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_events = ExpiryWatch_Settings::get( 'events' );
$expirywatch_rows   = array(
	'page_trashed'       => array( __( 'Page moved to Trash', 'expirywatch' ), __( 'Includes a link to restore it.', 'expirywatch' ) ),
	'page_deleted'       => array( __( 'Page permanently deleted', 'expirywatch' ), __( 'The title is captured before it is gone. Says whether it came from the Trash or skipped it.', 'expirywatch' ) ),
	'post_trashed'       => array( __( 'Post moved to Trash', 'expirywatch' ), __( 'Off by default: posts change more often than pages.', 'expirywatch' ) ),
	'post_deleted'       => array( __( 'Post permanently deleted', 'expirywatch' ), '' ),
	'admin_created'      => array( __( 'Administrator created', 'expirywatch' ), __( 'A new user account with the Administrator role.', 'expirywatch' ) ),
	'admin_role_changed' => array( __( 'Role changed to or from Administrator', 'expirywatch' ), '' ),
	'admin_deleted'      => array( __( 'Administrator deleted', 'expirywatch' ), '' ),
	'plugin_deactivated' => array( __( 'Plugin deactivated', 'expirywatch' ), __( 'Including ExpiryWatch itself.', 'expirywatch' ) ),
	'plugin_activated'   => array( __( 'Plugin activated', 'expirywatch' ), '' ),
	'theme_switched'     => array( __( 'Theme switched', 'expirywatch' ), '' ),
	'core_updated'       => array( __( 'WordPress core updated', 'expirywatch' ), '' ),
);
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="expirywatch-form">
	<input type="hidden" name="action" value="expirywatch_save_alerts">
	<?php wp_nonce_field( 'expirywatch_save_alerts' ); ?>

	<h2><?php esc_html_e( 'Dangerous changes', 'expirywatch' ); ?></h2>
	<p class="expirywatch-muted"><?php esc_html_e( 'Each alert says what happened, to what, who did it and when. A bulk action sends one alert listing every item. ExpiryWatch does not store IP addresses.', 'expirywatch' ); ?></p>

	<table class="form-table" role="presentation">
		<?php foreach ( $expirywatch_rows as $expirywatch_key => [ $expirywatch_label, $expirywatch_help ] ) : ?>
			<tr>
				<th scope="row"><?php echo esc_html( $expirywatch_label ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="events[<?php echo esc_attr( $expirywatch_key ); ?>]" value="1" <?php checked( ! empty( $expirywatch_events[ $expirywatch_key ] ) ); ?>>
						<?php esc_html_e( 'Alert me', 'expirywatch' ); ?>
					</label>
					<?php if ( '' !== $expirywatch_help ) : ?>
						<p class="description"><?php echo esc_html( $expirywatch_help ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
	</table>

	<h2><?php esc_html_e( 'Site email', 'expirywatch' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Email failures', 'expirywatch' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="mail_failure_alerts" value="1" <?php checked( (bool) ExpiryWatch_Settings::get( 'mail_failure_alerts' ) ); ?>>
					<?php esc_html_e( 'Alert me when WordPress fails to send an email', 'expirywatch' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'Works with FluentSMTP, WP Mail SMTP, Post SMTP or none. The first failure alerts straight away, repeats are grouped into one alert per hour, and you hear when email works again. Because the site\'s email is what broke, set up Telegram as well.', 'expirywatch' ); ?></p>
			</td>
		</tr>
	</table>

	<?php submit_button( __( 'Save alert settings', 'expirywatch' ) ); ?>
</form>
