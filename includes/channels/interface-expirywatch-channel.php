<?php
/**
 * A way to deliver an alert. Free: email and Telegram. Pro adds Slack,
 * Discord and webhooks through the `expirywatch_channels` filter.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Channel contract.
 *
 * A message is an array with: key, type, severity, subject, body (plain
 * text), and optionally item_id, url and to (email override).
 */
interface ExpiryWatch_Channel {

	/**
	 * Unique key, e.g. "email".
	 */
	public function key(): string;

	/**
	 * Human label.
	 */
	public function label(): string;

	/**
	 * Whether the admin has set this channel up.
	 */
	public function is_configured(): bool;

	/**
	 * Whether this channel uses the site's own email (so it can't report email failures).
	 */
	public function uses_site_email(): bool;

	/**
	 * Recipients for a message.
	 *
	 * @param array $message Message.
	 * @return string[]
	 */
	public function recipients( array $message ): array;

	/**
	 * Send to one recipient.
	 *
	 * @param string $recipient Recipient.
	 * @param array  $message   Message.
	 * @return true|WP_Error
	 */
	public function send( string $recipient, array $message );

	/**
	 * Whether the per-recipient hourly throttle applies.
	 */
	public function throttled(): bool;
}
