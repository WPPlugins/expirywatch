<?php
/**
 * Settings: recipients, Telegram, summary, retention, server cron, uninstall.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_s          = ExpiryWatch_Settings::all();
$expirywatch_token      = ExpiryWatch_Settings::telegram_token();
$expirywatch_admin_mail = (string) get_option( 'admin_email' );
$expirywatch_cron_url   = site_url( 'wp-cron.php?doing_wp_cron' );
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="expirywatch-form">
	<input type="hidden" name="action" value="expirywatch_save_settings">
	<?php wp_nonce_field( 'expirywatch_save_settings' ); ?>

	<h2><?php esc_html_e( 'Email recipients', 'expirywatch' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Site admin email', 'expirywatch' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="include_admin_email" value="1" <?php checked( (bool) $expirywatch_s['include_admin_email'] ); ?>>
					<?php
					/* translators: %s: email address */
					printf( esc_html__( 'Send alerts to %s', 'expirywatch' ), '<code>' . esc_html( $expirywatch_admin_mail ) . '</code>' );
					?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-extra"><?php esc_html_e( 'Extra recipients', 'expirywatch' ); ?></label></th>
			<td>
				<textarea id="expirywatch-extra" name="extra_recipients" rows="3" class="large-text" placeholder="dev@agency.com"><?php echo esc_textarea( (string) $expirywatch_s['extra_recipients'] ); ?></textarea>
				<p class="description"><?php esc_html_e( 'One email per line. Every alert and reminder goes to everyone on this list.', 'expirywatch' ); ?></p>
			</td>
		</tr>
	</table>

	<h2 id="expirywatch-telegram"><?php esc_html_e( 'Telegram', 'expirywatch' ); ?></h2>
	<p class="expirywatch-muted"><?php esc_html_e( 'A second channel that does not use the site\'s email, so you still hear about failures when email is what broke. Messages go straight from this site to api.telegram.org through your own bot.', 'expirywatch' ); ?></p>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Send alerts to Telegram', 'expirywatch' ); ?></th>
			<td><label><input type="checkbox" name="telegram_enabled" value="1" <?php checked( (bool) $expirywatch_s['telegram_enabled'] ); ?>> <?php esc_html_e( 'On', 'expirywatch' ); ?></label></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-tg-token"><?php esc_html_e( 'Bot token', 'expirywatch' ); ?></label></th>
			<td>
				<input type="password" id="expirywatch-tg-token" name="telegram_token" class="regular-text" autocomplete="off" value="" placeholder="<?php echo esc_attr( '' !== $expirywatch_token ? ExpiryWatch_Settings::mask( $expirywatch_token ) : '123456789:AA…' ); ?>">
				<?php if ( '' !== $expirywatch_token ) : ?>
					<label class="expirywatch-inline"><input type="checkbox" name="telegram_token_remove" value="1"> <?php esc_html_e( 'Remove saved token', 'expirywatch' ); ?></label>
					<p class="description"><?php esc_html_e( 'A token is saved (encrypted with this site\'s keys). Leave empty to keep it.', 'expirywatch' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-tg-chat"><?php esc_html_e( 'Chat ID', 'expirywatch' ); ?></label></th>
			<td>
				<input type="text" id="expirywatch-tg-chat" name="telegram_chat_id" class="regular-text" value="<?php echo esc_attr( (string) $expirywatch_s['telegram_chat_id'] ); ?>" placeholder="-1001234567890">
				<details class="expirywatch-details">
					<summary><?php esc_html_e( 'How to get a bot token and chat ID', 'expirywatch' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'In Telegram, message @BotFather, send /newbot and follow the steps. It replies with the bot token.', 'expirywatch' ); ?></li>
						<li><?php esc_html_e( 'Start a chat with your new bot (or add it to a group) and send it any message.', 'expirywatch' ); ?></li>
						<li><?php esc_html_e( 'Open https://api.telegram.org/bot<token>/getUpdates in your browser, with your token in place of <token>. The chat ID is the "id" inside "chat". Group IDs start with a minus sign.', 'expirywatch' ); ?></li>
					</ol>
				</details>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Reports and housekeeping', 'expirywatch' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Weekly summary', 'expirywatch' ); ?></th>
			<td>
				<label><input type="checkbox" name="weekly_summary" value="1" <?php checked( (bool) $expirywatch_s['weekly_summary'] ); ?>> <?php esc_html_e( 'Email the site admin a plain summary every Monday morning', 'expirywatch' ); ?></label>
				<p class="description"><?php esc_html_e( 'What expires next, what alerted, and what was not checked.', 'expirywatch' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-retention"><?php esc_html_e( 'Keep activity for', 'expirywatch' ); ?></label></th>
			<td><input type="number" id="expirywatch-retention" name="activity_retention_days" min="7" max="365" value="<?php echo (int) $expirywatch_s['activity_retention_days']; ?>" class="small-text"> <?php esc_html_e( 'days', 'expirywatch' ); ?></td>
		</tr>
		<tr>
			<th scope="row"><label for="expirywatch-per-tick"><?php esc_html_e( 'Network checks per run', 'expirywatch' ); ?></label></th>
			<td>
				<input type="number" id="expirywatch-per-tick" name="checks_per_tick" min="1" max="20" value="<?php echo (int) $expirywatch_s['checks_per_tick']; ?>" class="small-text">
				<p class="description"><?php esc_html_e( 'At most this many SSL and domain lookups run every 15 minutes, so a shared host is never hammered.', 'expirywatch' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Uninstall', 'expirywatch' ); ?></th>
			<td>
				<label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( (bool) $expirywatch_s['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all ExpiryWatch data when the plugin is deleted', 'expirywatch' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default, so deleting and reinstalling the plugin keeps your expiry register.', 'expirywatch' ); ?></p>
			</td>
		</tr>
	</table>

	<?php submit_button( __( 'Save settings', 'expirywatch' ) ); ?>
</form>

<?php if ( '' !== $expirywatch_token && '' !== trim( (string) $expirywatch_s['telegram_chat_id'] ) ) : ?>
	<div class="expirywatch-card">
		<h2><?php esc_html_e( 'Test Telegram', 'expirywatch' ); ?></h2>
		<p class="expirywatch-muted"><?php esc_html_e( 'Sends a test message with the saved token and chat ID.', 'expirywatch' ); ?></p>
		<?php ExpiryWatch_Admin::post_button( 'test_telegram', __( 'Send Telegram test', 'expirywatch' ) ); ?>
	</div>
<?php endif; ?>

<div class="expirywatch-card expirywatch-card--wide" id="expirywatch-cron">
	<h2><?php esc_html_e( 'Reliable scheduling (server cron)', 'expirywatch' ); ?></h2>
	<p><?php esc_html_e( 'WP-Cron only runs when someone visits the site. On a quiet site, checks and reminders can be late. ExpiryWatch catches up when an admin opens wp-admin, but a server cron job is better.', 'expirywatch' ); ?></p>
	<ol>
		<li>
			<?php esc_html_e( 'In wp-config.php, above the line "That\'s all, stop editing!", add:', 'expirywatch' ); ?>
			<pre class="expirywatch-code">define( 'DISABLE_WP_CRON', true );</pre>
		</li>
		<li>
			<?php esc_html_e( 'In your hosting control panel (cPanel → Cron Jobs, or crontab -e), add a job that runs every 5 minutes:', 'expirywatch' ); ?>
			<pre class="expirywatch-code">*/5 * * * * curl -s "<?php echo esc_html( $expirywatch_cron_url ); ?>" &gt; /dev/null 2&gt;&amp;1</pre>
			<?php esc_html_e( 'Or, if WP-CLI is installed, replace /path/to/wordpress with the folder that holds wp-config.php:', 'expirywatch' ); ?>
			<pre class="expirywatch-code">*/5 * * * * wp --path=/path/to/wordpress cron event run --due-now &gt; /dev/null 2&gt;&amp;1</pre>
		</li>
	</ol>
	<p class="expirywatch-muted">
		<?php
		/* translators: %s: "5 mins ago" */
		printf( esc_html__( 'Last check ran %s.', 'expirywatch' ), esc_html( ExpiryWatch_Clock::ago( ExpiryWatch_Scheduler::last_tick() ) ) );
		?>
	</p>
</div>
