<?php
/**
 * CRUD for the expiry register.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Items hold dates and notes only. ExpiryWatch never asks for the secret itself.
 */
final class ExpiryWatch_Items {

	public const SOURCES  = array( 'manual', 'ssl', 'domain' );
	public const STATUSES = array( 'active', 'expired', 'archived' );

	/**
	 * What the last save sent straight away: "catchup", a step, or null.
	 * Read by the admin screen to tell the user.
	 *
	 * @var string|null
	 */
	public static ?string $last_reminder = null;

	/**
	 * Categories: key => label.
	 */
	public static function categories(): array {
		return array(
			'ssl'             => __( 'SSL certificate', 'expirywatch' ),
			'domain'          => __( 'Domain', 'expirywatch' ),
			'plugin_licence'  => __( 'Plugin licence', 'expirywatch' ),
			'api_key'         => __( 'API key', 'expirywatch' ),
			'oauth_secret'    => __( 'OAuth or app secret', 'expirywatch' ),
			'smtp'            => __( 'SMTP', 'expirywatch' ),
			'payment_gateway' => __( 'Payment gateway', 'expirywatch' ),
			'hosting'         => __( 'Hosting', 'expirywatch' ),
			'other'           => __( 'Other', 'expirywatch' ),
		);
	}

	/**
	 * Category label.
	 *
	 * @param string $key Category.
	 */
	public static function category_label( string $key ): string {
		return self::categories()[ $key ] ?? self::categories()['other'];
	}

	/**
	 * One item.
	 *
	 * @param int $id Id.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$t   = esc_sql( ExpiryWatch_Install::table( 'items' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ?: null;
	}

	/**
	 * Find items.
	 *
	 * @param array $args status (string[]), source (string), has_expiry (bool), expires_before (int ts).
	 * @return object[]
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		$t      = esc_sql( ExpiryWatch_Install::table( 'items' ) );
		// Start with one placeholder so the query is always prepared.
		$where  = array( '1 = %d' );
		$params = array( 1 );

		if ( ! empty( $args['status'] ) ) {
			$statuses = array_values( array_intersect( (array) $args['status'], self::STATUSES ) );
			if ( empty( $statuses ) ) {
				return array();
			}
			$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}
		if ( ! empty( $args['source'] ) ) {
			$where[]  = 'source = %s';
			$params[] = (string) $args['source'];
		}
		if ( ! empty( $args['has_expiry'] ) ) {
			$where[] = 'expires_at IS NOT NULL';
		}
		if ( isset( $args['expires_before'] ) ) {
			$where[]  = 'expires_at IS NOT NULL AND expires_at < %s';
			$params[] = ExpiryWatch_Clock::mysql( (int) $args['expires_before'] );
		}
		if ( ! empty( $args['last_result'] ) ) {
			$where[]  = 'last_result = %s';
			$params[] = (string) $args['last_result'];
		}

		// $where holds only fixed SQL fragments written above (e.g. "source = %s");
		// every value is in $params and goes through prepare(). Not esc_sql():
		// that would also escape the % of the placeholders.
		$where_sql = implode( ' AND ', $where );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments only, values prepared.
			$wpdb->prepare( "SELECT * FROM {$t} WHERE {$where_sql} ORDER BY expires_at IS NULL, expires_at ASC, name ASC", $params ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		);
	}

	/**
	 * Counts by status.
	 *
	 * @return array<string,int>
	 */
	public static function counts(): array {
		global $wpdb;
		$t    = esc_sql( ExpiryWatch_Install::table( 'items' ) );
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array_fill_keys( self::STATUSES, 0 );
		foreach ( (array) $rows as $r ) {
			$out[ $r->status ] = (int) $r->n;
		}
		return $out;
	}

	/**
	 * Validate and clean form input.
	 *
	 * @param array $raw Unslashed input.
	 * @return array|WP_Error Clean column values.
	 */
	public static function sanitize( array $raw ) {
		$name = sanitize_text_field( (string) ( $raw['name'] ?? '' ) );
		if ( '' === $name ) {
			return new WP_Error( 'expirywatch_name', __( 'Give the item a name.', 'expirywatch' ) );
		}
		$category = sanitize_key( (string) ( $raw['category'] ?? 'other' ) );
		if ( ! isset( self::categories()[ $category ] ) ) {
			$category = 'other';
		}
		$source = sanitize_key( (string) ( $raw['source'] ?? 'manual' ) );
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			$source = 'manual';
		}

		$target = '';
		if ( 'manual' !== $source ) {
			$ports  = 'ssl' === $source ? array( 443, 8443 ) : array( 443, 80 );
			$parsed = ExpiryWatch_URL_Guard::parse_target( (string) ( $raw['target_host'] ?? '' ), $ports, 443 );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			$target = $parsed['host'] . ( 'ssl' === $source && 443 !== $parsed['port'] ? ':' . $parsed['port'] : '' );
		}

		$expires = null;
		$date    = trim( (string) ( $raw['expires_at'] ?? '' ) );
		if ( '' !== $date ) {
			$expires = ExpiryWatch_Clock::local_date_to_ts( $date );
			if ( null === $expires ) {
				return new WP_Error( 'expirywatch_date', __( 'The expiry date is not a valid date.', 'expirywatch' ) );
			}
		} elseif ( 'manual' === $source ) {
			return new WP_Error( 'expirywatch_date', __( 'Enter the expiry date.', 'expirywatch' ) );
		}

		return array(
			'name'        => $name,
			'category'    => $category,
			'provider'    => sanitize_text_field( (string) ( $raw['provider'] ?? '' ) ),
			'used_on'     => sanitize_text_field( (string) ( $raw['used_on'] ?? '' ) ),
			'source'      => $source,
			'target_host' => $target,
			'expires_at'  => null === $expires ? null : ExpiryWatch_Clock::mysql( $expires ),
			'responsible' => sanitize_text_field( (string) ( $raw['responsible'] ?? '' ) ),
			'notes'       => sanitize_textarea_field( (string) ( $raw['notes'] ?? '' ) ),
		);
	}

	/**
	 * Insert an item.
	 *
	 * @param array $data Clean values from sanitize().
	 */
	public static function insert( array $data ): int {
		global $wpdb;
		$now                = ExpiryWatch_Clock::mysql();
		$data['created_at'] = $now;
		$data['updated_at'] = $now;
		$data['status']     = $data['status'] ?? 'active';
		$wpdb->insert( ExpiryWatch_Install::table( 'items' ), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = (int) $wpdb->insert_id;
		if ( $id ) {
			self::refresh_status( $id );
			if ( ! empty( $data['expires_at'] ) ) {
				self::$last_reminder = ExpiryWatch_Reminders::on_expiry_set( $id );
			}
			do_action( 'expirywatch_item_saved', $id, true );
		}
		return $id;
	}

	/**
	 * Update an item.
	 *
	 * @param int   $id   Id.
	 * @param array $data Values.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;
		$before             = array_key_exists( 'expires_at', $data ) ? self::get( $id ) : null;
		$data['updated_at'] = ExpiryWatch_Clock::mysql();
		$ok                 = false !== $wpdb->update( ExpiryWatch_Install::table( 'items' ), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $ok ) {
			self::refresh_status( $id );
			// Only a new date restarts the schedule; editing other fields sends nothing.
			$date_changed = $before && null !== $data['expires_at'] && (string) $before->expires_at !== (string) $data['expires_at'];
			if ( $date_changed ) {
				self::$last_reminder = ExpiryWatch_Reminders::on_expiry_set( $id );
			}
			do_action( 'expirywatch_item_saved', $id, false );
		}
		return $ok;
	}

	/**
	 * Delete an item and its reminder records.
	 *
	 * @param int $id Id.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( ExpiryWatch_Install::table( 'items' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( ExpiryWatch_Install::table( 'reminders' ), array( 'item_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$results = esc_sql( ExpiryWatch_Install::table( 'results' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$results} WHERE target = %s AND check_key IN ('ssl','domain')", (string) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		do_action( 'expirywatch_item_deleted', $id );
	}

	/**
	 * Archive (stop reminders) or restore.
	 *
	 * @param int  $id      Id.
	 * @param bool $archive True to archive.
	 */
	public static function set_archived( int $id, bool $archive ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			ExpiryWatch_Install::table( 'items' ),
			array(
				'status'     => $archive ? 'archived' : 'active',
				'updated_at' => ExpiryWatch_Clock::mysql(),
			),
			array( 'id' => $id )
		);
		if ( ! $archive ) {
			self::refresh_status( $id );
			// Steps that passed while archived are skipped, not sent late.
			self::$last_reminder = ExpiryWatch_Reminders::on_expiry_set( $id );
		}
	}

	/**
	 * Mark renewed: new expiry date, "last renewed on" today. Changing the
	 * date gives a new reminder snapshot, so the schedule restarts.
	 *
	 * @param int    $id         Id.
	 * @param int    $new_expiry New expiry timestamp.
	 * @param string $note       Optional note (stored by Pro's history).
	 */
	public static function mark_renewed( int $id, int $new_expiry, string $note = '' ): bool {
		$item = self::get( $id );
		if ( ! $item ) {
			return false;
		}
		$old = ExpiryWatch_Clock::from_mysql( $item->expires_at );
		self::update(
			$id,
			array(
				'expires_at'      => ExpiryWatch_Clock::mysql( $new_expiry ),
				'last_renewed_at' => ExpiryWatch_Clock::mysql(),
				'status'          => 'archived' === $item->status ? 'archived' : 'active',
			)
		);
		/**
		 * An item was renewed. Pro writes renewal history here.
		 *
		 * @param int      $id      Item id.
		 * @param int|null $old     Old expiry.
		 * @param int      $new     New expiry.
		 * @param array    $context by (user id), note, source (manual|auto).
		 */
		do_action(
			'expirywatch_item_renewed',
			$id,
			$old,
			$new_expiry,
			array(
				'by'     => get_current_user_id(),
				'note'   => $note,
				'source' => 'manual',
			)
		);
		return true;
	}

	/**
	 * Store what an automatic check found. A later expiry date than before
	 * means the certificate or domain was renewed.
	 *
	 * @param int        $id     Item id.
	 * @param ExpiryWatch_Result $result Result.
	 */
	public static function record_check( int $id, ExpiryWatch_Result $result ): void {
		$item = self::get( $id );
		if ( ! $item ) {
			return;
		}
		$values = array(
			'last_checked_at' => ExpiryWatch_Clock::mysql(),
			'last_result'     => $result->status,
			'last_message'    => function_exists( 'mb_substr' ) ? mb_substr( $result->message, 0, 255 ) : substr( $result->message, 0, 255 ),
		);
		$old    = ExpiryWatch_Clock::from_mysql( $item->expires_at );
		$new    = $result->expires_at;
		if ( null !== $new && $new !== $old ) {
			$values['expires_at'] = ExpiryWatch_Clock::mysql( $new );
			if ( null !== $old && $new > $old + DAY_IN_SECONDS ) {
				$values['last_renewed_at'] = ExpiryWatch_Clock::mysql();
			}
		}
		self::update( $id, $values );

		if ( isset( $values['last_renewed_at'] ) ) {
			do_action(
				'expirywatch_item_renewed',
				$id,
				$old,
				$new,
				array(
					'by'     => 0,
					'note'   => __( 'New expiry date found by the automatic check.', 'expirywatch' ),
					'source' => 'auto',
				)
			);
		}
	}

	/**
	 * Set active/expired from the expiry date (archived stays archived).
	 *
	 * @param int $id Id.
	 */
	public static function refresh_status( int $id ): void {
		$item = self::get( $id );
		if ( ! $item || 'archived' === $item->status ) {
			return;
		}
		$status = self::status_for( $item );
		if ( $status !== $item->status ) {
			global $wpdb;
			$wpdb->update( ExpiryWatch_Install::table( 'items' ), array( 'status' => $status ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Refresh every non-archived item. Called from the tick.
	 */
	public static function refresh_statuses(): void {
		foreach ( self::query( array( 'status' => array( 'active', 'expired' ) ) ) as $item ) {
			$status = self::status_for( $item );
			if ( $status !== $item->status ) {
				global $wpdb;
				$wpdb->update( ExpiryWatch_Install::table( 'items' ), array( 'status' => $status ), array( 'id' => (int) $item->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Active or expired for an item.
	 *
	 * @param object $item Item.
	 */
	private static function status_for( object $item ): string {
		$exp = ExpiryWatch_Clock::from_mysql( $item->expires_at );
		return ( null !== $exp && ExpiryWatch_Clock::days_until( $exp ) < 0 ) ? 'expired' : 'active';
	}

	/**
	 * Days left for an item, or null when it has no date.
	 *
	 * @param object $item Item.
	 */
	public static function days_left( object $item ): ?int {
		$exp = ExpiryWatch_Clock::from_mysql( $item->expires_at );
		return null === $exp ? null : ExpiryWatch_Clock::days_until( $exp );
	}

	/**
	 * Status to display: the expiry severity, or Not checked when an
	 * automatic item has no date or its last check failed.
	 *
	 * @param object $item Item.
	 */
	public static function display_status( object $item ): string {
		$days = self::days_left( $item );
		if ( null === $days ) {
			return ExpiryWatch_Result::NOT_CHECKED;
		}
		$status = ExpiryWatch_Result::severity_for_days( $days );
		// A failed host check (e.g. certificate for the wrong host) is worse than its date.
		if ( ExpiryWatch_Result::CRITICAL === $item->last_result ) {
			return ExpiryWatch_Result::CRITICAL;
		}
		return $status;
	}

	/**
	 * Add this site's own SSL certificate and domain, if the site has a
	 * public host name and they aren't in the register yet.
	 *
	 * @return int Items added.
	 */
	public static function add_site_items(): int {
		$home   = home_url();
		$host   = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$scheme = strtolower( (string) wp_parse_url( $home, PHP_URL_SCHEME ) );
		if ( ! ExpiryWatch_URL_Guard::looks_public_hostname( $host ) ) {
			return 0;
		}
		$added = 0;
		if ( 'https' === $scheme && ! self::exists_for( 'ssl', $host ) ) {
			self::insert(
				array(
					/* translators: %s: host name */
					'name'        => sprintf( __( 'SSL certificate: %s', 'expirywatch' ), $host ),
					'category'    => 'ssl',
					'source'      => 'ssl',
					'target_host' => $host,
					'used_on'     => __( 'This site', 'expirywatch' ),
				)
			);
			++$added;
		}
		$domain = preg_replace( '/^www\./', '', $host );
		if ( ! self::exists_for( 'domain', $domain ) ) {
			self::insert(
				array(
					/* translators: %s: domain name */
					'name'        => sprintf( __( 'Domain: %s', 'expirywatch' ), $domain ),
					'category'    => 'domain',
					'source'      => 'domain',
					'target_host' => $domain,
					'used_on'     => __( 'This site', 'expirywatch' ),
				)
			);
			++$added;
		}
		return $added;
	}

	/**
	 * Whether an automatic item already exists for a host.
	 *
	 * @param string $source Source.
	 * @param string $host   Host.
	 */
	public static function exists_for( string $source, string $host ): bool {
		global $wpdb;
		$t = esc_sql( ExpiryWatch_Install::table( 'items' ) );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE source = %s AND target_host = %s LIMIT 1", $source, $host ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Whether this site's own items could be added (public host, not added yet).
	 */
	public static function site_items_missing(): bool {
		$home = home_url();
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		if ( ! ExpiryWatch_URL_Guard::looks_public_hostname( $host ) ) {
			return false;
		}
		$https = 'https' === strtolower( (string) wp_parse_url( $home, PHP_URL_SCHEME ) );
		return ( $https && ! self::exists_for( 'ssl', $host ) ) || ! self::exists_for( 'domain', (string) preg_replace( '/^www\./', '', $host ) );
	}
}
