<?php
/**
 * Reads a host's TLS certificate and its expiry date.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * SSL check. Proves the certificate's expiry date and issuer at check time.
 * It does not prove that every visitor sees a valid chain.
 */
final class ExpiryWatch_Check_SSL extends ExpiryWatch_Check {

	public const TIMEOUT = 10;

	/** {@inheritDoc} */
	public function key(): string {
		return 'ssl';
	}

	/** {@inheritDoc} */
	public function label(): string {
		return __( 'SSL certificate', 'expirywatch' );
	}

	/** {@inheritDoc} */
	public function interval(): int {
		return 12 * HOUR_IN_SECONDS;
	}

	/** {@inheritDoc} */
	public function targets(): array {
		$out = array();
		foreach ( ExpiryWatch_Items::query(
			array(
				'status' => array( 'active', 'expired' ),
				'source' => 'ssl',
			)
		) as $item ) {
			$out[ (string) $item->id ] = (string) $item->name;
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function run( string $target ): ExpiryWatch_Result {
		$item = ExpiryWatch_Items::get( (int) $target );
		if ( ! $item ) {
			return ExpiryWatch_Result::not_checked( __( 'Item no longer exists.', 'expirywatch' ) );
		}
		return self::check_host( (string) $item->target_host );
	}

	/** {@inheritDoc} */
	public function after_run( string $target, ExpiryWatch_Result $result ): void {
		ExpiryWatch_Items::record_check( (int) $target, $result );
	}

	/**
	 * Check "host" or "host:port".
	 *
	 * @param string $target Host, optionally with port.
	 */
	public static function check_host( string $target ): ExpiryWatch_Result {
		$parsed = ExpiryWatch_URL_Guard::parse_target( $target, array( 443, 8443 ), 443 );
		if ( is_wp_error( $parsed ) ) {
			return ExpiryWatch_Result::not_checked( $parsed->get_error_message() );
		}
		$ips = ExpiryWatch_URL_Guard::resolve( $parsed['host'] );
		if ( is_wp_error( $ips ) ) {
			return ExpiryWatch_Result::not_checked( $ips->get_error_message() );
		}
		$cert = self::fetch( $parsed['host'], $parsed['port'], $ips[0] );
		if ( is_wp_error( $cert ) ) {
			return ExpiryWatch_Result::not_checked( $cert->get_error_message() );
		}
		return self::evaluate( $cert, $parsed['host'] );
	}

	/**
	 * Connect to the resolved IP (so DNS can't change between the guard
	 * and the connection) with SNI set to the host, and read the certificate.
	 * Verification is off on purpose: an expired certificate must still be read.
	 *
	 * @param string $host Host (for SNI).
	 * @param int    $port Port.
	 * @param string $ip   IP checked by the guard.
	 * @return array|WP_Error Parsed certificate.
	 */
	public static function fetch( string $host, int $port, string $ip ) {
		if ( ! function_exists( 'openssl_x509_parse' ) ) {
			return new WP_Error( 'expirywatch_no_openssl', __( 'PHP on this server has no OpenSSL extension, so certificates cannot be read.', 'expirywatch' ) );
		}
		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'allow_self_signed' => true,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		$address = str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip;
		$errno   = 0;
		$errstr  = '';
		$client  = @stream_socket_client( 'ssl://' . $address . ':' . $port, $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $client ) {
			$reason = '' !== $errstr ? $errstr : __( 'no answer', 'expirywatch' );
			if ( 0 === $errno && '' === $errstr ) {
				$reason = __( 'timed out or TLS handshake failed', 'expirywatch' );
			}
			/* translators: 1: host:port, 2: reason */
			return new WP_Error( 'expirywatch_ssl_connect', sprintf( __( 'Could not connect to %1$s: %2$s', 'expirywatch' ), $host . ':' . $port, $reason ) );
		}
		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$cert = $params['options']['ssl']['peer_certificate'] ?? null;
		$info = $cert ? openssl_x509_parse( $cert ) : false;
		if ( ! is_array( $info ) || empty( $info['validTo_time_t'] ) ) {
			return new WP_Error( 'expirywatch_ssl_parse', __( 'The server answered but its certificate could not be read.', 'expirywatch' ) );
		}
		return $info;
	}

	/**
	 * Judge a parsed certificate for a host.
	 *
	 * @param array    $cert openssl_x509_parse() output.
	 * @param string   $host Host the admin entered.
	 * @param int|null $now  Reference time.
	 */
	public static function evaluate( array $cert, string $host, ?int $now = null ): ExpiryWatch_Result {
		$expires = (int) ( $cert['validTo_time_t'] ?? 0 );
		if ( $expires <= 0 ) {
			return ExpiryWatch_Result::not_checked( __( 'The certificate has no expiry date.', 'expirywatch' ) );
		}
		$names  = self::names( $cert );
		$issuer = $cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? '';
		$issuer = is_array( $issuer ) ? (string) reset( $issuer ) : (string) $issuer;
		$data = array(
			'issuer'     => $issuer,
			'names'      => array_slice( $names, 0, 20 ),
			'valid_from' => (int) ( $cert['validFrom_time_t'] ?? 0 ),
		);

		if ( ! self::host_matches( $host, $names ) ) {
			return new ExpiryWatch_Result(
				ExpiryWatch_Result::CRITICAL,
				/* translators: 1: host, 2: names on the certificate */
				sprintf( __( 'The certificate does not cover %1$s (it covers %2$s). Visitors will see a security warning.', 'expirywatch' ), $host, implode( ', ', array_slice( $names, 0, 5 ) ) ),
				$data,
				$expires,
				true
			);
		}

		$result = ExpiryWatch_Result::for_expiry( $expires, __( 'Certificate', 'expirywatch' ), $data, $now );
		if ( '' !== $issuer ) {
			/* translators: %s: certificate issuer */
			$result->message .= ' · ' . sprintf( __( 'issued by %s', 'expirywatch' ), $issuer );
		}
		return $result;
	}

	/**
	 * DNS and IP names on a certificate: subject CN plus subjectAltName.
	 *
	 * @param array $cert Parsed certificate.
	 * @return string[]
	 */
	public static function names( array $cert ): array {
		$names = array();
		$cn    = $cert['subject']['CN'] ?? '';
		foreach ( (array) $cn as $n ) {
			$names[] = strtolower( (string) $n );
		}
		$san = (string) ( $cert['extensions']['subjectAltName'] ?? '' );
		foreach ( explode( ',', $san ) as $part ) {
			$part = trim( $part );
			if ( str_starts_with( $part, 'DNS:' ) ) {
				$names[] = strtolower( trim( substr( $part, 4 ) ) );
			} elseif ( str_starts_with( $part, 'IP Address:' ) ) {
				$names[] = strtolower( trim( substr( $part, 11 ) ) );
			}
		}
		return array_values( array_unique( array_filter( $names ) ) );
	}

	/**
	 * Whether a host matches a certificate name list. A wildcard covers
	 * exactly one label: *.example.com covers www.example.com, not example.com
	 * and not a.b.example.com.
	 *
	 * @param string   $host  Host.
	 * @param string[] $names Names.
	 */
	public static function host_matches( string $host, array $names ): bool {
		$host = strtolower( rtrim( $host, '.' ) );
		foreach ( $names as $name ) {
			$name = strtolower( rtrim( $name, '.' ) );
			if ( $name === $host ) {
				return true;
			}
			if ( str_starts_with( $name, '*.' ) ) {
				$suffix = substr( $name, 1 ); // ".example.com".
				if ( str_ends_with( $host, $suffix ) ) {
					$label = substr( $host, 0, -strlen( $suffix ) );
					if ( '' !== $label && ! str_contains( $label, '.' ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}
}
