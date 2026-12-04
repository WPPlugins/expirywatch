<?php
/**
 * SSRF rules for every host ExpiryWatch connects to.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Only http(s), only allowed ports, and never a private, loopback or
 * link-local address after DNS resolution.
 */
final class ExpiryWatch_URL_Guard {

	private const BLOCKED_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	private const BLOCKED_V6 = array(
		'::/128',
		'::1/128',
		'64:ff9b::/96',
		'100::/64',
		'2001:db8::/32',
		'fc00::/7',
		'fe80::/10',
		'ff00::/8',
	);

	/**
	 * Parse what an admin typed ("example.com", "https://example.com/x",
	 * "example.com:8443") into a host and port.
	 *
	 * @param string $input         Raw input.
	 * @param int[]  $allowed_ports Ports allowed.
	 * @param int    $default_port  Port when none given.
	 * @return array{host:string,port:int}|WP_Error
	 */
	public static function parse_target( string $input, array $allowed_ports, int $default_port ) {
		$input = trim( strtolower( $input ) );
		if ( '' === $input ) {
			return new WP_Error( 'expirywatch_empty_host', __( 'Enter a host name.', 'expirywatch' ) );
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#', $input ) ) {
			$input = 'https://' . $input;
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $input ) : parse_url( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'expirywatch_bad_host', __( 'That does not look like a host name.', 'expirywatch' ) );
		}
		$scheme = $parts['scheme'] ?? 'https';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'expirywatch_bad_scheme', __( 'Only http and https addresses are allowed.', 'expirywatch' ) );
		}
		$host = self::to_ascii( trim( $parts['host'], '[]' ) );
		if ( ! self::valid_host( $host ) ) {
			return new WP_Error( 'expirywatch_bad_host', __( 'That does not look like a host name.', 'expirywatch' ) );
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : $default_port;
		if ( ! in_array( $port, $allowed_ports, true ) ) {
			/* translators: %s: list of ports */
			return new WP_Error( 'expirywatch_bad_port', sprintf( __( 'Only these ports are allowed: %s.', 'expirywatch' ), implode( ', ', $allowed_ports ) ) );
		}
		return array(
			'host' => $host,
			'port' => $port,
		);
	}

	/**
	 * Check a full URL and return its public IPs.
	 *
	 * @param string $url   URL.
	 * @param int[]  $ports Allowed ports.
	 * @return string[]|WP_Error
	 */
	public static function check_url( string $url, array $ports = array( 80, 443 ) ) {
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'expirywatch_bad_url', __( 'That is not a valid address.', 'expirywatch' ) );
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'expirywatch_bad_scheme', __( 'Only http and https addresses are allowed.', 'expirywatch' ) );
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( ! in_array( $port, $ports, true ) ) {
			/* translators: %s: list of ports */
			return new WP_Error( 'expirywatch_bad_port', sprintf( __( 'Only these ports are allowed: %s.', 'expirywatch' ), implode( ', ', $ports ) ) );
		}
		return self::resolve( strtolower( trim( $parts['host'], '[]' ) ) );
	}

	/**
	 * Resolve a host and refuse it if any address is private or reserved.
	 *
	 * @param string $host Host name or IP.
	 * @return string[]|WP_Error Public IPs.
	 */
	public static function resolve( string $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = array( $host );
		} else {
			$ips = self::lookup( $host );
		}
		if ( empty( $ips ) ) {
			/* translators: %s: host name */
			return new WP_Error( 'expirywatch_dns', sprintf( __( '%s could not be found in DNS.', 'expirywatch' ), $host ) );
		}
		$allow_private = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'expirywatch_allow_private_hosts', false, $host ) : false;
		if ( ! $allow_private ) {
			foreach ( $ips as $ip ) {
				if ( self::is_blocked_ip( $ip ) ) {
					/* translators: 1: host name, 2: IP address */
					return new WP_Error( 'expirywatch_private', sprintf( __( '%1$s points to a private or local address (%2$s), which ExpiryWatch will not connect to.', 'expirywatch' ), $host, $ip ) );
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * DNS lookup, IPv4 then IPv6. Replaceable in tests via the filter.
	 *
	 * @param string $host Host.
	 * @return string[]
	 */
	private static function lookup( string $host ): array {
		if ( function_exists( 'apply_filters' ) ) {
			$pre = apply_filters( 'expirywatch_pre_dns_lookup', null, $host );
			if ( is_array( $pre ) ) {
				return $pre;
			}
		}
		$ips = gethostbynamel( $host );
		$ips = is_array( $ips ) ? $ips : array();
		if ( function_exists( 'dns_get_record' ) ) {
			$aaaa = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			foreach ( (array) $aaaa as $rec ) {
				if ( ! empty( $rec['ipv6'] ) ) {
					$ips[] = $rec['ipv6'];
				}
			}
		}
		return $ips;
	}

	/**
	 * Whether an IP is private, loopback, link-local or otherwise reserved.
	 *
	 * @param string $ip IP address.
	 */
	public static function is_blocked_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			foreach ( self::BLOCKED_V4 as $cidr ) {
				if ( self::in_cidr( $ip, $cidr ) ) {
					return true;
				}
			}
			return false;
		}
		// IPv4-mapped IPv6 (::ffff:10.0.0.1): judge the IPv4 part.
		if ( preg_match( '/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m ) ) {
			return self::is_blocked_ip( $m[1] );
		}
		foreach ( self::BLOCKED_V6 as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an IP is inside a CIDR range (IPv4 or IPv6).
	 *
	 * @param string $ip   IP.
	 * @param string $cidr Range.
	 */
	public static function in_cidr( string $ip, string $cidr ): bool {
		[ $net, $bits ] = explode( '/', $cidr );
		$ip_bin         = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$net_bin        = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask );
	}

	/**
	 * Valid public-style host name (at least one dot) or IP literal.
	 *
	 * @param string $host Host.
	 */
	public static function valid_host( string $host ): bool {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		return (bool) preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $host );
	}

	/**
	 * Whether a host name looks public enough to check (not localhost, not an IP,
	 * not a .local/.test name). Used before adding this site's own items.
	 *
	 * @param string $host Host.
	 */
	public static function looks_public_hostname( string $host ): bool {
		$host = strtolower( $host );
		if ( '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) || ! self::valid_host( $host ) ) {
			return false;
		}
		foreach ( array( '.local', '.localhost', '.test', '.example', '.invalid', '.lan', '.internal' ) as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Punycode a host if intl is available.
	 *
	 * @param string $host Host.
	 */
	public static function to_ascii( string $host ): string {
		if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x20-\x7e]/', $host ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			if ( is_string( $ascii ) ) {
				return strtolower( $ascii );
			}
		}
		return $host;
	}
}
