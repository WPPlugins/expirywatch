<?php
/**
 * Add or edit an item.
 *
 * Variables: $item (object|null), $draft (array of input kept after a validation error).
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_v = array(
	'name'        => $item->name ?? '',
	'category'    => $item->category ?? 'other',
	'provider'    => $item->provider ?? '',
	'used_on'     => $item->used_on ?? '',
	'source'      => $item->source ?? 'manual',
	'target_host' => $item->target_host ?? '',
	'expires_at'  => isset( $item->expires_at ) ? ExpiryWatch_Clock::local_ymd( ExpiryWatch_Clock::from_mysql( $item->expires_at ) ) : '',
	'responsible' => $item->responsible ?? '',
	'notes'       => $item->notes ?? '',
);
if ( ! empty( $draft ) ) {
	$expirywatch_v = array_merge( $expirywatch_v, array_intersect_key( $draft, $expirywatch_v ) );
}
$expirywatch_id = $item ? (int) $item->id : 0;
?>
<h2><?php echo $expirywatch_id ? esc_html__( 'Edit item', 'expirywatch' ) : esc_html__( 'Add item', 'expirywatch' ); ?></h2>

<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="expirywatch-form" id="expirywatch-item-form">
	<input type="hidden" name="action" value="expirywatch_save_item">
	<input type="hidden" name="id" value="<?php echo (int) $expirywatch_id; ?>">
	<?php wp_nonce_field( 'expirywatch_save_item' ); ?>

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="expirywatch-name"><?php esc_html_e( 'Name', 'expirywatch' ); ?></label></th>
			<td><input type="text" id="expirywatch-name" name="item[name]" class="regular-text" required value="<?php echo esc_attr( $expirywatch_v['name'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Outlook SMTP app secret', 'expirywatch' ); ?>"></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-category"><?php esc_html_e( 'Category', 'expirywatch' ); ?></label></th>
			<td>
				<select id="expirywatch-category" name="item[category]">
					<?php foreach ( ExpiryWatch_Items::categories() as $expirywatch_key => $expirywatch_label ) : ?>
						<option value="<?php echo esc_attr( $expirywatch_key ); ?>" <?php selected( $expirywatch_v['category'], $expirywatch_key ); ?>><?php echo esc_html( $expirywatch_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'How is the expiry date found?', 'expirywatch' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'How is the expiry date found?', 'expirywatch' ); ?></legend>
					<label><input type="radio" name="item[source]" value="manual" <?php checked( $expirywatch_v['source'], 'manual' ); ?>> <?php esc_html_e( 'I\'ll enter it', 'expirywatch' ); ?></label><br>
					<label><input type="radio" name="item[source]" value="ssl" <?php checked( $expirywatch_v['source'], 'ssl' ); ?>> <?php esc_html_e( 'Read it from the SSL certificate of a host', 'expirywatch' ); ?></label><br>
					<label><input type="radio" name="item[source]" value="domain" <?php checked( $expirywatch_v['source'], 'domain' ); ?>> <?php esc_html_e( 'Look up the domain registration (RDAP)', 'expirywatch' ); ?></label>
				</fieldset>
			</td>
		</tr>
		<tr class="expirywatch-when-auto">
			<th scope="row"><label for="expirywatch-host"><?php esc_html_e( 'Host or domain', 'expirywatch' ); ?></label></th>
			<td>
				<input type="text" id="expirywatch-host" name="item[target_host]" class="regular-text" value="<?php echo esc_attr( $expirywatch_v['target_host'] ); ?>" placeholder="example.com">
				<p class="description expirywatch-when-ssl"><?php esc_html_e( 'For a non-standard port, add it: example.com:8443. ExpiryWatch connects only to the host you enter, and never to private or local addresses.', 'expirywatch' ); ?></p>
				<p class="description expirywatch-when-domain"><?php esc_html_e( 'ExpiryWatch asks the domain\'s registry, using IANA\'s list of registries. Some endings (for example many country domains) do not publish expiry dates: those show Not checked, and you enter the date by hand.', 'expirywatch' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-expires"><?php esc_html_e( 'Expiry date', 'expirywatch' ); ?></label></th>
			<td>
				<input type="date" id="expirywatch-expires" name="item[expires_at]" value="<?php echo esc_attr( $expirywatch_v['expires_at'] ); ?>">
				<p class="description expirywatch-when-auto"><?php esc_html_e( 'Leave empty: the check fills it in. If the check can\'t, enter it here.', 'expirywatch' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-provider"><?php esc_html_e( 'Provider', 'expirywatch' ); ?></label></th>
			<td><input type="text" id="expirywatch-provider" name="item[provider]" class="regular-text" value="<?php echo esc_attr( $expirywatch_v['provider'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Microsoft Entra, Stripe, Gravity Forms', 'expirywatch' ); ?>"></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-used-on"><?php esc_html_e( 'Where it is used', 'expirywatch' ); ?></label></th>
			<td><input type="text" id="expirywatch-used-on" name="item[used_on]" class="regular-text" value="<?php echo esc_attr( $expirywatch_v['used_on'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Contact form email, WooCommerce checkout', 'expirywatch' ); ?>"></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-responsible"><?php esc_html_e( 'Responsible person', 'expirywatch' ); ?></label></th>
			<td><input type="text" id="expirywatch-responsible" name="item[responsible]" class="regular-text" value="<?php echo esc_attr( $expirywatch_v['responsible'] ); ?>"></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-notes"><?php esc_html_e( 'Renewal notes', 'expirywatch' ); ?></label></th>
			<td>
				<textarea id="expirywatch-notes" name="item[notes]" rows="4" class="large-text"><?php echo esc_textarea( $expirywatch_v['notes'] ); ?></textarea>
				<p class="description"><?php esc_html_e( 'How to renew it, and where. These go into every reminder. Never paste the secret itself here.', 'expirywatch' ); ?></p>
			</td>
		</tr>
	</table>

	<p class="submit">
		<button type="submit" class="button button-primary"><?php esc_html_e( 'Save item', 'expirywatch' ); ?></button>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=expirywatch-register' ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'expirywatch' ); ?></a>
	</p>
</form>
