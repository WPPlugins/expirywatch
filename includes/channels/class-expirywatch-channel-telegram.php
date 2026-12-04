<?php
/**
 * Telegram through the admin's own bot. A direct HTTPS call to
 * api.telegram.org, with no other server in between.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Telegram channel. Off until the admin enters a bot token and chat ID.
 */
final class ExpiryWatch_Channel_Telegram implements ExpiryWatch_Channel {

	/** {@inheritDoc} */
	public function key(): string {
		return 'telegram';
	}

	/** {@inheritDoc} */
	public function label(): string {
		return __( 'Telegram', 'expirywatch' );
	}

	/** {@inheritDoc} */
	public function is_configured(): bool {
		return (bool) ExpiryWatch_Settings::get( 'telegram_enabled' )
			&& '' !== ExpiryWatch_Settings::telegram_token()
			&& '' !== trim( (string) ExpiryWatch_Settings::get( 'telegram_chat_id' ) );
	}

	/** {@inheritDoc} */
	public function uses_site_email(): bool {
		return false;
	}

	/** {@inheritDoc} */
	public function recipients( array $message ): array {
		$chat = trim( (string) ExpiryWatch_Settings::get( 'telegram_chat_id' ) );
		$list = '' === $chat ? array() : array( $chat );
		return array_values( (array) apply_filters( 'expirywatch_resolve_recipients', $list, $message, $this->key() ) );
	}

	/** {@inheritDoc} */
	public function send( string $recipient, array $message ) {
		return self::send_with( ExpiryWatch_Settings::telegram_token(), $recipient, (string) $message['subject'] . "\n\n" . (string) $message['body'] );
	}

	/**
	 * Send text with an explicit token (used by "Send test").
	 *
	 * @param string $token   Bot token.
	 * @param string $chat_id Chat ID.
	 * @param string $text    Text.
	 * @return true|WP_Error
	 */
	public static function send_with( string $token, string $chat_id, string $text ) {
		if ( '' === $token || '' === $chat_id ) {
			return new WP_Error( 'expirywatch_telegram_config', __( 'Telegram needs a bot token and a chat ID.', 'expirywatch' ) );
		}
		if ( ! preg_match( '/^\d+:[A-Za-z0-9_-]{20,}$/', $token ) ) {
			return new WP_Error( 'expirywatch_telegram_token', __( 'That bot token does not look right. It should look like 123456789:AA…', 'expirywatch' ) );
		}
		if ( function_exists( 'mb_substr' ) ) {
			$text = mb_substr( $text, 0, 4000 );
		} else {
			$text = substr( $text, 0, 4000 );
		}

		$response = wp_remote_post(
			'https://api.telegram.org/bot' . $token . '/sendMessage',
			array(
				'timeout' => 10,
				'body'    => array(
					'chat_id'                  => $chat_id,
					'text'                     => $text,
					'disable_web_page_preview' => 'true',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'expirywatch_telegram_http', self::scrub( $response->get_error_message(), $token ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && is_array( $json ) && ! empty( $json['ok'] ) ) {
			return true;
		}
		$desc = is_array( $json ) && ! empty( $json['description'] ) ? (string) $json['description'] : 'HTTP ' . $code;
		/* translators: %s: error from Telegram */
		return new WP_Error( 'expirywatch_telegram_api', sprintf( __( 'Telegram said: %s', 'expirywatch' ), self::scrub( $desc, $token ) ) );
	}

	/**
	 * Never let the token appear in a stored error.
	 *
	 * @param string $text  Text.
	 * @param string $token Token.
	 */
	private static function scrub( string $text, string $token ): string {
		return '' === $token ? $text : str_replace( $token, '[token]', $text );
	}

	/** {@inheritDoc} */
	public function throttled(): bool {
		return false;
	}
}
