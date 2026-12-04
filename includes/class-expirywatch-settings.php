<?php
/**
 * Settings stored in one option, plus encryption for the Telegram token.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `expirywatch_settings`.
 */
final class ExpiryWatch_Settings {

	public const OPTION = 'expirywatch_settings';

	/**
	 * Default settings.
	 */
	public static function defaults(): array {
		return array(
			'include_admin_email'      => 1,
			'extra_recipients'         => '',
			'telegram_enabled'         => 0,
			'telegram_token'           => '',
			'telegram_chat_id'         => '',
			'events'                   => self::default_events(),
			'mail_failure_alerts'      => 1,
			'activity_retention_days'  => 30,
			'weekly_summary'           => 1,
			'checks_per_tick'          => 5,
			'delete_data_on_uninstall' => 0,
		);
	}

	/**
	 * Default on/off for each dangerous-change alert (plan section 4.2).
	 */
	public static function default_events(): array {
		return array(
			'page_trashed'       => 1,
			'page_deleted'       => 1,
			'post_trashed'       => 0,
			'post_deleted'       => 0,
			'admin_created'      => 1,
			'admin_role_changed' => 1,
			'admin_deleted'      => 1,
			'plugin_deactivated' => 1,
			'plugin_activated'   => 0,
			'theme_switched'     => 1,
			'core_updated'       => 0,
		);
	}

	/**
	 * All settings merged over the defaults.
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$defaults        = self::defaults();
		$out             = array_merge( $defaults, $saved );
		$out['events']   = array_merge( $defaults['events'], is_array( $saved['events'] ?? null ) ? $saved['events'] : array() );
		return $out;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Merge new values into the saved settings.
	 *
	 * @param array $values New values.
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, array_merge( self::all(), $values ) );
	}

	/**
	 * Create the option on activation if it doesn't exist.
	 */
	public static function ensure_defaults(): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::defaults() );
		}
	}

	/**
	 * Whether an alert toggle is on.
	 *
	 * @param string $toggle Toggle key from default_events().
	 */
	public static function event_enabled( string $toggle ): bool {
		$events = self::get( 'events' );
		return ! empty( $events[ $toggle ] );
	}

	/**
	 * Extra recipient emails, validated.
	 *
	 * @return string[]
	 */
	public static function extra_recipients(): array {
		return self::parse_emails( (string) self::get( 'extra_recipients' ) );
	}

	/**
	 * Valid emails from free text (commas, spaces or new lines).
	 *
	 * @param string $text Raw text.
	 * @return string[]
	 */
	public static function parse_emails( string $text ): array {
		$parts = preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$email = sanitize_email( $part );
			if ( '' !== $email && is_email( $email ) ) {
				$out[ strtolower( $email ) ] = $email;
			}
		}
		return array_values( $out );
	}

	/**
	 * The global email list: the site admin email plus extras.
	 *
	 * @return string[]
	 */
	public static function email_recipients(): array {
		$list = array();
		if ( self::get( 'include_admin_email' ) ) {
			$admin = (string) get_option( 'admin_email' );
			if ( is_email( $admin ) ) {
				$list[ strtolower( $admin ) ] = $admin;
			}
		}
		foreach ( self::extra_recipients() as $email ) {
			$list[ strtolower( $email ) ] = $email;
		}
		return array_values( $list );
	}

	/**
	 * The Telegram bot token, decrypted. Empty when unset or unreadable.
	 */
	public static function telegram_token(): string {
		return self::decrypt( (string) self::get( 'telegram_token' ) );
	}

	/**
	 * Whether a saved Telegram token can no longer be decrypted (salts changed).
	 */
	public static function telegram_token_unreadable(): bool {
		$stored = (string) self::get( 'telegram_token' );
		return '' !== $stored && '' === self::decrypt( $stored );
	}

	/**
	 * Key derived from the site's salts.
	 */
	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|expirywatch', true );
	}

	/**
	 * Encrypt a secret with the site's salts. WordPress ships sodium_compat,
	 * so secretbox is available even where ext-sodium isn't.
	 *
	 * @param string $plain Plain text.
	 */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( 24 );
			return 'sb1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return 'b64:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a value from encrypt(). Empty string on failure.
	 *
	 * @param string $stored Stored value.
	 */
	public static function decrypt( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}
		if ( str_starts_with( $stored, 'sb1:' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) < 25 ) {
				return '';
			}
			try {
				$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), self::key() );
			} catch ( Throwable $e ) {
				return '';
			}
			return false === $plain ? '' : $plain;
		}
		if ( str_starts_with( $stored, 'b64:' ) ) {
			$plain = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			return false === $plain ? '' : $plain;
		}
		return '';
	}

	/**
	 * Mask a secret for display: only the last 4 characters show.
	 *
	 * @param string $secret Secret.
	 */
	public static function mask( string $secret ): string {
		if ( '' === $secret ) {
			return '';
		}
		$len = strlen( $secret );
		return str_repeat( '•', 8 ) . ( $len > 8 ? substr( $secret, -4 ) : '' );
	}
}
