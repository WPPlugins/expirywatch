<?php
/**
 * Email through wp_mail.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plain-text email to the global list (or per-item lists in Pro).
 */
final class ExpiryWatch_Channel_Email implements ExpiryWatch_Channel {

	/**
	 * True while ExpiryWatch itself is inside wp_mail().
	 *
	 * @var bool
	 */
	public static bool $sending = false;

	/** {@inheritDoc} */
	public function key(): string {
		return 'email';
	}

	/** {@inheritDoc} */
	public function label(): string {
		return __( 'Email', 'expirywatch' );
	}

	/** {@inheritDoc} */
	public function is_configured(): bool {
		return ! empty( ExpiryWatch_Settings::email_recipients() );
	}

	/** {@inheritDoc} */
	public function uses_site_email(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function recipients( array $message ): array {
		$list = isset( $message['to'] ) && is_array( $message['to'] ) ? $message['to'] : ExpiryWatch_Settings::email_recipients();
		/**
		 * Change who receives a message on a channel. Pro resolves per-item roles here.
		 *
		 * @param string[] $list    Recipients.
		 * @param array    $message Message.
		 * @param string   $channel Channel key.
		 */
		$list = apply_filters( 'expirywatch_resolve_recipients', $list, $message, $this->key() );
		return array_values( array_filter( array_map( 'strval', (array) $list ), 'is_email' ) );
	}

	/** {@inheritDoc} */
	public function send( string $recipient, array $message ) {
		$error   = '';
		$capture = static function ( $wp_error ) use ( &$error ) {
			if ( '' === $error && is_wp_error( $wp_error ) ) {
				$error = $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$body    = (string) $message['body'] . "\n\n-- \n" . self::footer();

		$was           = self::$sending;
		self::$sending = true;
		try {
			$ok = wp_mail( $recipient, (string) $message['subject'], $body, $headers );
		} finally {
			self::$sending = $was;
			remove_action( 'wp_mail_failed', $capture );
		}

		if ( $ok ) {
			return true;
		}
		return new WP_Error( 'expirywatch_mail', '' !== $error ? $error : __( 'wp_mail() returned false.', 'expirywatch' ) );
	}

	/** {@inheritDoc} */
	public function throttled(): bool {
		return true;
	}

	/**
	 * Plain footer.
	 */
	public static function footer(): string {
		/* translators: %s: admin URL */
		return sprintf( __( 'Sent by ExpiryWatch on %s', 'expirywatch' ), home_url( '/' ) ) . "\n" . admin_url( 'admin.php?page=expirywatch-settings' );
	}
}
