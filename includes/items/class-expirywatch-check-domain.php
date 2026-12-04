<?php
/**
 * Domain expiry through RDAP.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Asks the domain's registry for its expiry date. IANA's bootstrap list says
 * which registry serves each domain ending; it is cached for 7 days.
 * Endings without RDAP are Not checked: the plugin never guesses.
 */
final class ExpiryWatch_Check_Domain extends ExpiryWatch_Check {

	public const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
	public const OPTION        = 'expirywatch_rdap_bootstrap';
	public const CACHE_TTL     = 7 * 86400;
	public const TIMEOUT       = 10;

	/** {@inheritDoc} */
	public function key(): string {
		return 'domain';
	}

	/** {@inheritDoc} */
	public function label(): string {
		return __( 'Domain registration', 'expirywatch' );
	}

	/** {@inheritDoc} */
	public function interval(): int {
		return DAY_IN_SECONDS;
	}

	/** {@inheritDoc} */
	public function retry_interval(): int {
		return 3 * HOUR_IN_SECONDS;
	}

	/** {@inheritDoc} */
	public function targets(): array {
		$out = array();
		foreach ( ExpiryWatch_Items::query(
			array(
				'status' => array( 'active', 'expired' ),
				'source' => 'domain',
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
		return self::check_domain( (string) $item->target_host );
	}

	/** {@inheritDoc} */
	public function after_run( string $target, ExpiryWatch_Result $result ): void {
		ExpiryWatch_Items::record_check( (int) $target, $result );
	}

	/**
	 * Look a domain up.
	 *
	 * @param string $domain Domain (subdomains are tried, then stripped).
	 */
	public static function check_domain( string $domain ): ExpiryWatch_Result {
		$domain = strtolower( trim( $domain, ". \t\n\r" ) );
		$domain = ExpiryWatch_URL_Guard::to_ascii( $domain );
		if ( ! ExpiryWatch_URL_Guard::valid_host( $domain ) || filter_var( $domain, FILTER_VALIDATE_IP ) ) {
			return ExpiryWatch_Result::not_checked( __( 'That is not a domain name.', 'expirywatch' ) );
		}

		$bootstrap = self::bootstrap();
		if ( is_wp_error( $bootstrap ) ) {
			return ExpiryWatch_Result::not_checked( $bootstrap->get_error_message() );
		}

		$tld  = substr( (string) strrchr( '.' . $domain, '.' ), 1 );
		$last = null;
		foreach ( self::candidates( $domain ) as $name ) {
			$base = self::find_base( $bootstrap, $name );
			if ( null === $base ) {
				return ExpiryWatch_Result::not_checked(
					/* translators: %s: domain ending such as "io" */
					sprintf( __( 'The .%s registry does not publish expiry dates through RDAP. Enter the date by hand.', 'expirywatch' ), $tld ),
					array( 'manual_needed' => true )
				);
			}
			$res = self::query( $base, $name );
			if ( is_wp_error( $res ) ) {
				if ( 'expirywatch_rdap_not_found' === $res->get_error_code() ) {
					$last = $res;
					continue; // A subdomain isn't registered; try the parent.
				}
				return ExpiryWatch_Result::not_checked( $res->get_error_message() );
			}
			$expires = self::parse_expiry( $res );
			if ( null === $expires ) {
				return ExpiryWatch_Result::not_checked(
					/* translators: %s: domain */
					sprintf( __( 'The registry answered for %s but gave no expiry date. Enter the date by hand.', 'expirywatch' ), $name ),
					array( 'manual_needed' => true )
				);
			}
			$data = array(
				'domain'    => $name,
				'registrar' => self::registrar( $res ),
				'rdap'      => $base,
			);
			$result = ExpiryWatch_Result::for_expiry( $expires, __( 'Domain registration', 'expirywatch' ), $data );
			if ( '' !== $data['registrar'] ) {
				/* translators: %s: registrar */
				$result->message .= ' · ' . sprintf( __( 'registrar %s', 'expirywatch' ), $data['registrar'] );
			}
			return $result;
		}
		return ExpiryWatch_Result::not_checked( $last ? $last->get_error_message() : __( 'The registry does not know this domain.', 'expirywatch' ) );
	}

	/**
	 * Names to try, most specific first, never the bare ending:
	 * www.example.co.uk → www.example.co.uk, example.co.uk, co.uk.
	 *
	 * @param string $domain Domain.
	 * @return string[]
	 */
	public static function candidates( string $domain ): array {
		$labels = explode( '.', $domain );
		$out    = array();
		for ( $i = 0; $i < count( $labels ) - 1 && count( $out ) < 4; $i++ ) {
			$out[] = implode( '.', array_slice( $labels, $i ) );
		}
		return $out;
	}

	/**
	 * RDAP base URL serving a domain, by the longest matching ending in
	 * IANA's bootstrap list, or null when the ending has no RDAP service.
	 *
	 * @param array  $bootstrap Decoded dns.json.
	 * @param string $domain    Domain.
	 */
	public static function find_base( array $bootstrap, string $domain ): ?string {
		$domain  = strtolower( $domain );
		$best    = null;
		$bestlen = -1;
		foreach ( (array) ( $bootstrap['services'] ?? array() ) as $service ) {
			if ( ! is_array( $service ) || count( $service ) < 2 ) {
				continue;
			}
			foreach ( (array) $service[0] as $ending ) {
				$ending = strtolower( (string) $ending );
				if ( ( $domain === $ending || str_ends_with( $domain, '.' . $ending ) ) && strlen( $ending ) > $bestlen ) {
					$urls = (array) $service[1];
					$pick = null;
					foreach ( $urls as $url ) {
						if ( str_starts_with( (string) $url, 'https://' ) ) {
							$pick = (string) $url;
							break;
						}
					}
					if ( null !== $pick ) {
						$best    = rtrim( $pick, '/' ) . '/';
						$bestlen = strlen( $ending );
					}
				}
			}
		}
		return $best;
	}

	/**
	 * Expiry from an RDAP domain object: the "expiration" event.
	 *
	 * @param array $rdap Decoded RDAP response.
	 */
	public static function parse_expiry( array $rdap ): ?int {
		foreach ( (array) ( $rdap['events'] ?? array() ) as $event ) {
			if ( is_array( $event ) && 'expiration' === strtolower( (string) ( $event['eventAction'] ?? '' ) ) && ! empty( $event['eventDate'] ) ) {
				$ts = strtotime( (string) $event['eventDate'] );
				if ( false !== $ts ) {
					return $ts;
				}
			}
		}
		return null;
	}

	/**
	 * Registrar name from the entity with role "registrar".
	 *
	 * @param array $rdap RDAP response.
	 */
	public static function registrar( array $rdap ): string {
		foreach ( (array) ( $rdap['entities'] ?? array() ) as $entity ) {
			if ( ! is_array( $entity ) || ! in_array( 'registrar', (array) ( $entity['roles'] ?? array() ), true ) ) {
				continue;
			}
			foreach ( (array) ( $entity['vcardArray'][1] ?? array() ) as $prop ) {
				if ( is_array( $prop ) && 'fn' === ( $prop[0] ?? '' ) && is_string( $prop[3] ?? null ) ) {
					return $prop[3];
				}
			}
		}
		return '';
	}

	/**
	 * Query one registry.
	 *
	 * @param string $base   Base URL ending in "/".
	 * @param string $domain Domain.
	 * @return array|WP_Error Decoded response.
	 */
	private static function query( string $base, string $domain ) {
		$response = wp_safe_remote_get(
			$base . 'domain/' . rawurlencode( $domain ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 3,
				'user-agent'  => 'ExpiryWatch/' . EXPIRYWATCH_VERSION . ' (WordPress plugin)',
				'headers'     => array( 'Accept' => 'application/rdap+json, application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error */
			return new WP_Error( 'expirywatch_rdap_http', sprintf( __( 'The registry did not answer: %s', 'expirywatch' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 400, 404, 422 ), true ) ) {
			/* translators: %s: domain */
			return new WP_Error( 'expirywatch_rdap_not_found', sprintf( __( 'The registry does not know %s. Check the spelling.', 'expirywatch' ), $domain ) );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'expirywatch_rdap_rate', __( 'The registry asked ExpiryWatch to slow down. It will try again later.', 'expirywatch' ) );
		}
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'expirywatch_rdap_status', sprintf( __( 'The registry answered with HTTP %d.', 'expirywatch' ), $code ) );
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'expirywatch_rdap_json', __( 'The registry sent an answer ExpiryWatch could not read.', 'expirywatch' ) );
		}
		return $json;
	}

	/**
	 * IANA's bootstrap list, cached for 7 days. A stale copy is used if a refresh fails.
	 *
	 * @return array|WP_Error
	 */
	public static function bootstrap() {
		$cached = get_option( self::OPTION );
		$fresh  = is_array( $cached ) && ! empty( $cached['services'] ) && ( ExpiryWatch_Clock::now() - (int) ( $cached['fetched_at'] ?? 0 ) ) < self::CACHE_TTL;
		if ( $fresh ) {
			return $cached;
		}

		$response = wp_safe_remote_get(
			self::BOOTSTRAP_URL,
			array(
				'timeout'    => self::TIMEOUT,
				'user-agent' => 'ExpiryWatch/' . EXPIRYWATCH_VERSION . ' (WordPress plugin)',
			)
		);
		$json     = null;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		}
		if ( is_array( $json ) && ! empty( $json['services'] ) && is_array( $json['services'] ) ) {
			$store = array(
				'fetched_at' => ExpiryWatch_Clock::now(),
				'services'   => $json['services'],
			);
			update_option( self::OPTION, $store, false );
			return $store;
		}
		if ( is_array( $cached ) && ! empty( $cached['services'] ) ) {
			return $cached; // Stale but usable.
		}
		return new WP_Error( 'expirywatch_rdap_bootstrap', __( 'Could not download the list of domain registries from IANA. Will try again later.', 'expirywatch' ) );
	}
}
