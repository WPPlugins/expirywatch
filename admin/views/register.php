<?php
/**
 * Expiry register list.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_view     = isset( $_GET['view'] ) && 'archived' === sanitize_key( wp_unslash( $_GET['view'] ) ) ? 'archived' : 'active'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
$expirywatch_rows     = ExpiryWatch_Items::query( array( 'status' => 'archived' === $expirywatch_view ? array( 'archived' ) : array( 'active', 'expired' ) ) );
$expirywatch_counts   = ExpiryWatch_Items::counts();
$expirywatch_base     = admin_url( 'admin.php?page=expirywatch-register' );
$expirywatch_sources  = array(
	'manual' => __( 'Entered by hand', 'expirywatch' ),
	'ssl'    => __( 'Read from certificate', 'expirywatch' ),
	'domain' => __( 'Looked up (RDAP)', 'expirywatch' ),
);
?>
<div class="expirywatch-toolbar">
	<a href="<?php echo esc_url( add_query_arg( 'action', 'new', $expirywatch_base ) ); ?>" class="button button-primary"><?php esc_html_e( 'Add item', 'expirywatch' ); ?></a>
	<ul class="subsubsub expirywatch-views">
		<li><a href="<?php echo esc_url( $expirywatch_base ); ?>"<?php echo 'active' === $expirywatch_view ? ' class="current" aria-current="page"' : ''; ?>><?php esc_html_e( 'Active', 'expirywatch' ); ?> <span class="count">(<?php echo (int) ( $expirywatch_counts['active'] + $expirywatch_counts['expired'] ); ?>)</span></a> |</li>
		<li><a href="<?php echo esc_url( add_query_arg( 'view', 'archived', $expirywatch_base ) ); ?>"<?php echo 'archived' === $expirywatch_view ? ' class="current" aria-current="page"' : ''; ?>><?php esc_html_e( 'Archived', 'expirywatch' ); ?> <span class="count">(<?php echo (int) $expirywatch_counts['archived']; ?>)</span></a></li>
	</ul>
</div>

<p class="expirywatch-muted expirywatch-intro"><?php esc_html_e( 'Everything that expires: certificates, domains, licences, API keys, app secrets. ExpiryWatch stores dates and notes only, never the secret itself.', 'expirywatch' ); ?></p>

<?php if ( 'active' === $expirywatch_view && ExpiryWatch_Items::site_items_missing() ) : ?>
	<div class="expirywatch-card expirywatch-optin">
		<h2><?php esc_html_e( 'Watch this site\'s own SSL certificate and domain?', 'expirywatch' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: %s: this site's host name */
				esc_html__( 'ExpiryWatch can read the expiry dates for %s automatically. Nothing is checked until you choose to.', 'expirywatch' ),
				'<code>' . esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</code>'
			);
			?>
		</p>
		<ul class="expirywatch-muted">
			<li><?php esc_html_e( 'SSL: connects to this site\'s own web server to read its certificate, twice a day.', 'expirywatch' ); ?></li>
			<li><?php esc_html_e( 'Domain: sends the domain name to its registry\'s public RDAP service (found through IANA\'s list of registries), once a day.', 'expirywatch' ); ?></li>
		</ul>
		<?php ExpiryWatch_Admin::post_button( 'add_site_items', __( 'Yes, add this site\'s SSL and domain', 'expirywatch' ) ); ?>
	</div>
<?php endif; ?>

<?php if ( empty( $expirywatch_rows ) ) : ?>
	<div class="expirywatch-empty">
		<?php if ( 'archived' === $expirywatch_view ) : ?>
			<p><?php esc_html_e( 'No archived items.', 'expirywatch' ); ?></p>
		<?php else : ?>
			<p><strong><?php esc_html_e( 'Nothing in the register yet.', 'expirywatch' ); ?></strong></p>
			<p><?php esc_html_e( 'Add the things that would break this site if they expired: the SSL certificate, the domain, premium plugin licences, the SMTP or payment gateway API key, an Outlook or Google app secret.', 'expirywatch' ); ?></p>
			<p><a href="<?php echo esc_url( add_query_arg( 'action', 'new', $expirywatch_base ) ); ?>" class="button button-primary"><?php esc_html_e( 'Add the first item', 'expirywatch' ); ?></a></p>
		<?php endif; ?>
	</div>
<?php else : ?>
	<table class="widefat striped expirywatch-table expirywatch-register">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Item', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Expires', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Date source', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Responsible', 'expirywatch' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Actions', 'expirywatch' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $expirywatch_rows as $expirywatch_item ) : ?>
			<?php
			$expirywatch_id      = (int) $expirywatch_item->id;
			$expirywatch_days    = ExpiryWatch_Items::days_left( $expirywatch_item );
			$expirywatch_expires = ExpiryWatch_Clock::from_mysql( $expirywatch_item->expires_at );
			$expirywatch_status  = ExpiryWatch_Items::display_status( $expirywatch_item );
			?>
			<tr>
				<td>
					<strong><a href="<?php echo esc_url( add_query_arg( array( 'action' => 'edit', 'id' => $expirywatch_id ), $expirywatch_base ) ); ?>"><?php echo esc_html( $expirywatch_item->name ); ?></a></strong>
					<div class="expirywatch-muted">
						<?php
						echo esc_html( ExpiryWatch_Items::category_label( (string) $expirywatch_item->category ) );
						if ( '' !== (string) $expirywatch_item->provider ) {
							echo ' · ' . esc_html( $expirywatch_item->provider );
						}
						if ( '' !== (string) $expirywatch_item->used_on ) {
							echo ' · ' . esc_html( $expirywatch_item->used_on );
						}
						?>
					</div>
				</td>
				<td>
					<?php if ( null === $expirywatch_days ) : ?>
						<?php echo ExpiryWatch_Admin::badge( ExpiryWatch_Result::NOT_CHECKED ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php else : ?>
						<?php echo ExpiryWatch_Admin::badge( $expirywatch_status, ExpiryWatch_Clock::relative_days( $expirywatch_days ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<div class="expirywatch-muted"><?php echo esc_html( ExpiryWatch_Clock::format_date( $expirywatch_expires ) ); ?></div>
					<?php endif; ?>
					<?php if ( $expirywatch_item->last_renewed_at ) : ?>
						<div class="expirywatch-muted">
							<?php
							/* translators: %s: date */
							printf( esc_html__( 'Last renewed %s', 'expirywatch' ), esc_html( ExpiryWatch_Clock::format_date( ExpiryWatch_Clock::from_mysql( $expirywatch_item->last_renewed_at ) ) ) );
							?>
						</div>
					<?php endif; ?>
				</td>
				<td>
					<?php echo esc_html( $expirywatch_sources[ $expirywatch_item->source ] ?? $expirywatch_item->source ); ?>
					<?php if ( '' !== (string) $expirywatch_item->target_host ) : ?>
						<div><code><?php echo esc_html( $expirywatch_item->target_host ); ?></code></div>
					<?php endif; ?>
					<?php if ( 'manual' !== $expirywatch_item->source ) : ?>
						<div class="expirywatch-muted">
							<?php
							if ( $expirywatch_item->last_checked_at ) {
								/* translators: %s: "2 hours ago" */
								printf( esc_html__( 'Checked %s', 'expirywatch' ), esc_html( ExpiryWatch_Clock::ago( ExpiryWatch_Clock::from_mysql( $expirywatch_item->last_checked_at ) ) ) );
							} else {
								esc_html_e( 'Not checked yet', 'expirywatch' );
							}
							?>
						</div>
						<?php if ( in_array( $expirywatch_item->last_result, array( ExpiryWatch_Result::NOT_CHECKED, ExpiryWatch_Result::CRITICAL ), true ) && '' !== (string) $expirywatch_item->last_message ) : ?>
							<div class="expirywatch-error"><?php echo esc_html( $expirywatch_item->last_message ); ?></div>
						<?php endif; ?>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( '' !== (string) $expirywatch_item->responsible ? $expirywatch_item->responsible : '—' ); ?></td>
				<td class="expirywatch-row-actions">
					<?php if ( 'archived' === $expirywatch_item->status ) : ?>
						<a href="<?php echo esc_url( ExpiryWatch_Admin::item_action_url( 'restore', $expirywatch_id ) ); ?>"><?php esc_html_e( 'Restore', 'expirywatch' ); ?></a>
					<?php else : ?>
						<?php if ( 'manual' === $expirywatch_item->source ) : ?>
							<a href="<?php echo esc_url( add_query_arg( array( 'action' => 'renew', 'id' => $expirywatch_id ), $expirywatch_base ) ); ?>"><?php esc_html_e( 'Mark renewed', 'expirywatch' ); ?></a>
						<?php else : ?>
							<a href="<?php echo esc_url( ExpiryWatch_Admin::item_action_url( 'check', $expirywatch_id ) ); ?>"><?php esc_html_e( 'Check now', 'expirywatch' ); ?></a>
						<?php endif; ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'action' => 'edit', 'id' => $expirywatch_id ), $expirywatch_base ) ); ?>"><?php esc_html_e( 'Edit', 'expirywatch' ); ?></a>
						<a href="<?php echo esc_url( ExpiryWatch_Admin::item_action_url( 'archive', $expirywatch_id ) ); ?>"><?php esc_html_e( 'Archive', 'expirywatch' ); ?></a>
					<?php endif; ?>
					<a href="<?php echo esc_url( ExpiryWatch_Admin::item_action_url( 'delete', $expirywatch_id ) ); ?>" class="expirywatch-delete" data-expirywatch-confirm="delete"><?php esc_html_e( 'Delete', 'expirywatch' ); ?></a>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>
