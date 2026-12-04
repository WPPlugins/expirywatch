<?php
/**
 * Alerts for dangerous changes: deleted pages, new administrators,
 * deactivated plugins and so on (plan section 4.2).
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Each event is stored once (dedupe key: event + object + 60-second window).
 * Events of one type in one request are sent as one alert, so a bulk delete
 * of 20 pages sends one email listing all 20.
 */
final class ExpiryWatch_Events {

	/** Seconds in one dedupe window. */
	public const WINDOW = 60;

	/** Most items listed in one alert. */
	public const MAX_LISTED = 50;

	/**
	 * Event ids recorded in this request, by type.
	 *
	 * @var array<string,int[]>
	 */
	private static array $pending = array();

	/**
	 * Whether flush() is hooked to shutdown.
	 *
	 * @var bool
	 */
	private static bool $flush_hooked = false;

	/**
	 * Login of a user being created in this request, between
	 * wp_pre_insert_user_data and user_register.
	 *
	 * @var string
	 */
	private static string $creating_login = '';

	/**
	 * Event types: type => toggle key and severity.
	 */
	public static function types(): array {
		return array(
			'page_trashed'       => array( 'toggle' => 'page_trashed', 'severity' => ExpiryWatch_Result::WARNING ),
			'page_deleted'       => array( 'toggle' => 'page_deleted', 'severity' => ExpiryWatch_Result::CRITICAL ),
			'post_trashed'       => array( 'toggle' => 'post_trashed', 'severity' => ExpiryWatch_Result::WARNING ),
			'post_deleted'       => array( 'toggle' => 'post_deleted', 'severity' => ExpiryWatch_Result::WARNING ),
			'admin_created'      => array( 'toggle' => 'admin_created', 'severity' => ExpiryWatch_Result::CRITICAL ),
			'admin_granted'      => array( 'toggle' => 'admin_role_changed', 'severity' => ExpiryWatch_Result::CRITICAL ),
			'admin_revoked'      => array( 'toggle' => 'admin_role_changed', 'severity' => ExpiryWatch_Result::WARNING ),
			'admin_deleted'      => array( 'toggle' => 'admin_deleted', 'severity' => ExpiryWatch_Result::CRITICAL ),
			'plugin_deactivated' => array( 'toggle' => 'plugin_deactivated', 'severity' => ExpiryWatch_Result::WARNING ),
			'plugin_activated'   => array( 'toggle' => 'plugin_activated', 'severity' => ExpiryWatch_Result::WARNING ),
			'theme_switched'     => array( 'toggle' => 'theme_switched', 'severity' => ExpiryWatch_Result::WARNING ),
			'core_updated'       => array( 'toggle' => 'core_updated', 'severity' => ExpiryWatch_Result::WARNING ),
			'mail_failed'        => array( 'toggle' => '', 'severity' => ExpiryWatch_Result::CRITICAL ),
			'mail_failing'       => array( 'toggle' => '', 'severity' => ExpiryWatch_Result::CRITICAL ),
			'mail_recovered'     => array( 'toggle' => '', 'severity' => ExpiryWatch_Result::OK ),
		);
	}

	/**
	 * Label for a type and count.
	 *
	 * @param string $type  Type.
	 * @param int    $count How many.
	 */
	public static function label( string $type, int $count = 1 ): string {
		// One item gets its own wording; several use _n() with %d in both forms,
		// because some languages use the "singular" form for 21, 31 and so on.
		if ( 1 === $count ) {
			$single = match ( $type ) {
				'page_trashed'       => __( 'Page moved to Trash', 'expirywatch' ),
				'page_deleted'       => __( 'Page permanently deleted', 'expirywatch' ),
				'post_trashed'       => __( 'Post moved to Trash', 'expirywatch' ),
				'post_deleted'       => __( 'Post permanently deleted', 'expirywatch' ),
				'admin_created'      => __( 'New administrator created', 'expirywatch' ),
				'admin_granted'      => __( 'User made an administrator', 'expirywatch' ),
				'admin_revoked'      => __( 'Administrator role removed', 'expirywatch' ),
				'admin_deleted'      => __( 'Administrator deleted', 'expirywatch' ),
				'plugin_deactivated' => __( 'Plugin deactivated', 'expirywatch' ),
				'plugin_activated'   => __( 'Plugin activated', 'expirywatch' ),
				default              => null,
			};
			if ( null !== $single ) {
				return $single;
			}
		}
		$text = match ( $type ) {
			/* translators: %d: number of pages */
			'page_trashed'       => _n( '%d page moved to Trash', '%d pages moved to Trash', $count, 'expirywatch' ),
			/* translators: %d: number of pages */
			'page_deleted'       => _n( '%d page permanently deleted', '%d pages permanently deleted', $count, 'expirywatch' ),
			/* translators: %d: number of posts */
			'post_trashed'       => _n( '%d post moved to Trash', '%d posts moved to Trash', $count, 'expirywatch' ),
			/* translators: %d: number of posts */
			'post_deleted'       => _n( '%d post permanently deleted', '%d posts permanently deleted', $count, 'expirywatch' ),
			/* translators: %d: number of users */
			'admin_created'      => _n( '%d new administrator created', '%d new administrators created', $count, 'expirywatch' ),
			/* translators: %d: number of users */
			'admin_granted'      => _n( '%d user made an administrator', '%d users made administrators', $count, 'expirywatch' ),
			/* translators: %d: number of users */
			'admin_revoked'      => _n( 'Administrator role removed from %d user', 'Administrator role removed from %d users', $count, 'expirywatch' ),
			/* translators: %d: number of users */
			'admin_deleted'      => _n( '%d administrator deleted', '%d administrators deleted', $count, 'expirywatch' ),
			/* translators: %d: number of plugins */
			'plugin_deactivated' => _n( '%d plugin deactivated', '%d plugins deactivated', $count, 'expirywatch' ),
			/* translators: %d: number of plugins */
			'plugin_activated'   => _n( '%d plugin activated', '%d plugins activated', $count, 'expirywatch' ),
			'theme_switched'     => __( 'Theme switched', 'expirywatch' ),
			'core_updated'       => __( 'WordPress updated', 'expirywatch' ),
			'mail_failed'        => __( 'Site email failed', 'expirywatch' ),
			'mail_failing'       => __( 'Site email still failing', 'expirywatch' ),
			'mail_recovered'     => __( 'Site email working again', 'expirywatch' ),
			default              => $type,
		};
		return str_contains( $text, '%d' ) ? sprintf( $text, $count ) : $text;
	}

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'wp_trash_post', array( __CLASS__, 'on_trash_post' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete_post' ), 10, 2 );
		add_filter( 'wp_pre_insert_user_data', array( __CLASS__, 'on_pre_insert_user' ), 10, 2 );
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
		add_action( 'set_user_role', array( __CLASS__, 'on_set_user_role' ), 10, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'on_add_user_role' ), 10, 2 );
		add_action( 'remove_user_role', array( __CLASS__, 'on_remove_user_role' ), 10, 2 );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ), 10, 3 );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'on_wpmu_delete_user' ), 10, 2 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated_plugin' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_deactivated_plugin' ), 10, 1 );
		add_action( 'switch_theme', array( __CLASS__, 'on_switch_theme' ), 10, 3 );
		add_action( '_core_updated_successfully', array( __CLASS__, 'on_core_updated' ), 10, 1 );
	}

	/* ---------------------------------------------------------------- hooks */

	/**
	 * Moved to Trash. Fires before the status changes, so the URL is still the real one.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_trash_post( $post_id ): void {
		$post = get_post( (int) $post_id );
		$kind = $post ? self::post_kind( $post ) : null;
		if ( null === $kind ) {
			return;
		}
		self::record(
			$kind . '_trashed',
			$post->post_type,
			(int) $post->ID,
			self::post_title( $post ),
			(string) get_permalink( $post ),
			/* translators: %s: post status such as "Published" */
			sprintf( __( 'Was: %s', 'expirywatch' ), self::status_label( $post->post_status ) )
		);
	}

	/**
	 * Permanently deleted. The title is captured here, before it's gone.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    Post (WP 5.5+).
	 */
	public static function on_before_delete_post( $post_id, $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( (int) $post_id );
		$kind = $post ? self::post_kind( $post ) : null;
		if ( null === $kind ) {
			return;
		}
		$detail = 'trash' === $post->post_status
			? __( 'Deleted from the Trash.', 'expirywatch' )
			/* translators: %s: post status */
			: sprintf( __( 'Skipped the Trash (was: %s).', 'expirywatch' ), self::status_label( $post->post_status ) );
		self::record( $kind . '_deleted', $post->post_type, (int) $post->ID, self::post_title( $post ), (string) get_permalink( $post ), $detail );
	}

	/**
	 * A new user is about to be inserted. wp_insert_user() then calls
	 * set_role(), which fires add_user_role and set_user_role before
	 * user_register: those must not read as "made an administrator".
	 *
	 * @param array $data   User data.
	 * @param bool  $update Whether this is an update.
	 * @return array Unchanged data.
	 */
	public static function on_pre_insert_user( $data, $update = false ) {
		if ( ! $update && is_array( $data ) ) {
			self::$creating_login = (string) ( $data['user_login'] ?? '' );
		}
		return $data;
	}

	/**
	 * Whether a user is the one being created in this request.
	 *
	 * @param WP_User $user User.
	 */
	private static function is_being_created( WP_User $user ): bool {
		return '' !== self::$creating_login && $user->user_login === self::$creating_login;
	}

	/**
	 * New user: alert when they are an administrator.
	 *
	 * @param int $user_id User id.
	 */
	public static function on_user_register( $user_id ): void {
		self::$creating_login = '';
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! in_array( 'administrator', (array) $user->roles, true ) ) {
			return;
		}
		self::record_user( 'admin_created', $user );
	}

	/**
	 * Role set. An empty $old_roles means a brand-new user, handled by user_register.
	 *
	 * @param int      $user_id   User id.
	 * @param string   $role      New role.
	 * @param string[] $old_roles Old roles.
	 */
	public static function on_set_user_role( $user_id, $role, $old_roles = array() ): void {
		$old_roles = (array) $old_roles;
		if ( empty( $old_roles ) ) {
			return;
		}
		$was = in_array( 'administrator', $old_roles, true );
		$now = 'administrator' === $role;
		$user = get_userdata( (int) $user_id );
		if ( ! $user || self::is_being_created( $user ) ) {
			return;
		}
		if ( $now && ! $was ) {
			/* translators: %s: previous roles */
			self::record_user( 'admin_granted', $user, sprintf( __( 'Was: %s', 'expirywatch' ), implode( ', ', $old_roles ) ) );
		} elseif ( $was && ! $now ) {
			/* translators: %s: new role */
			self::record_user( 'admin_revoked', $user, sprintf( __( 'Now: %s', 'expirywatch' ), '' !== (string) $role ? $role : __( 'no role', 'expirywatch' ) ) );
		}
	}

	/**
	 * Role added (used by role-manager plugins).
	 *
	 * @param int    $user_id User id.
	 * @param string $role    Role.
	 */
	public static function on_add_user_role( $user_id, $role ): void {
		if ( 'administrator' !== $role ) {
			return;
		}
		$user = get_userdata( (int) $user_id );
		if ( $user && ! self::is_being_created( $user ) ) {
			self::record_user( 'admin_granted', $user );
		}
	}

	/**
	 * Role removed.
	 *
	 * @param int    $user_id User id.
	 * @param string $role    Role.
	 */
	public static function on_remove_user_role( $user_id, $role ): void {
		if ( 'administrator' !== $role ) {
			return;
		}
		$user = get_userdata( (int) $user_id );
		if ( $user ) {
			self::record_user( 'admin_revoked', $user );
		}
	}

	/**
	 * User deleted.
	 *
	 * @param int          $user_id  User id.
	 * @param int|null     $reassign Reassign posts to.
	 * @param WP_User|null $user     User (WP 5.5+).
	 */
	public static function on_delete_user( $user_id, $reassign = null, $user = null ): void {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user_id );
		if ( ! $user || ! in_array( 'administrator', (array) $user->roles, true ) ) {
			return;
		}
		$detail = $reassign
			/* translators: %d: user id */
			? sprintf( __( 'Their content was given to user ID %d.', 'expirywatch' ), (int) $reassign )
			: __( 'Their content was deleted with them.', 'expirywatch' );
		self::record_user( 'admin_deleted', $user, $detail );
	}

	/**
	 * Network user deleted (multisite).
	 *
	 * @param int          $user_id User id.
	 * @param WP_User|null $user    User.
	 */
	public static function on_wpmu_delete_user( $user_id, $user = null ): void {
		self::on_delete_user( $user_id, null, $user );
	}

	/**
	 * Plugin activated.
	 *
	 * @param string $plugin Plugin file.
	 */
	public static function on_activated_plugin( $plugin ): void {
		self::record( 'plugin_activated', 'plugin', 0, self::plugin_name( (string) $plugin ), '', (string) $plugin, (string) $plugin );
	}

	/**
	 * Plugin deactivated. This includes ExpiryWatch itself: its code is
	 * still loaded in this request, so the alert still goes out.
	 *
	 * @param string $plugin Plugin file.
	 */
	public static function on_deactivated_plugin( $plugin ): void {
		self::record( 'plugin_deactivated', 'plugin', 0, self::plugin_name( (string) $plugin ), '', (string) $plugin, (string) $plugin );
	}

	/**
	 * Theme switched.
	 *
	 * @param string        $new_name  New theme name.
	 * @param WP_Theme|null $new_theme New theme.
	 * @param WP_Theme|null $old_theme Old theme.
	 */
	public static function on_switch_theme( $new_name, $new_theme = null, $old_theme = null ): void {
		$old = $old_theme instanceof WP_Theme ? $old_theme->get( 'Name' ) : '';
		/* translators: %s: previous theme name */
		$detail = '' !== $old ? sprintf( __( 'Previous theme: %s', 'expirywatch' ), $old ) : '';
		self::record( 'theme_switched', 'theme', 0, (string) $new_name, '', $detail, (string) $new_name );
	}

	/**
	 * Core updated.
	 *
	 * @param string $wp_version New version.
	 */
	public static function on_core_updated( $wp_version ): void {
		/* translators: %s: version */
		self::record( 'core_updated', 'core', 0, sprintf( __( 'WordPress %s', 'expirywatch' ), (string) $wp_version ), '', '', (string) $wp_version );
	}

	/* ------------------------------------------------------------- recording */

	/**
	 * Record a user event.
	 *
	 * @param string  $type   Type.
	 * @param WP_User $user   User.
	 * @param string  $detail Detail.
	 */
	private static function record_user( string $type, WP_User $user, string $detail = '' ): void {
		$about = $user->user_email;
		if ( '' !== $detail ) {
			$about .= ' · ' . $detail;
		}
		self::record( $type, 'user', (int) $user->ID, $user->user_login, admin_url( 'user-edit.php?user_id=' . (int) $user->ID ), $about );
	}

	/**
	 * Store an event once and queue it for the alert sent at the end of the request.
	 *
	 * @param string $type        Type.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @param string $title       Title.
	 * @param string $url         URL.
	 * @param string $detail      Detail.
	 * @param string $object_ref  Identifier for dedupe when there is no id.
	 */
	private static function record( string $type, string $object_type, int $object_id, string $title, string $url, string $detail, string $object_ref = '' ): void {
		$def = self::types()[ $type ] ?? null;
		if ( null === $def || ! ExpiryWatch_Settings::event_enabled( $def['toggle'] ) ) {
			return;
		}
		global $wpdb;
		$actor = self::actor();
		$now   = ExpiryWatch_Clock::now();
		$t     = esc_sql( ExpiryWatch_Install::table( 'events' ) );
		$ref   = '' !== $object_ref ? $object_ref : (string) $object_id;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO {$t} (event_type, object_type, object_id, object_title, object_url, detail, user_id, user_login, user_email, dedupe_key, created_at, notified, notice_key) VALUES (%s, %s, %d, %s, %s, %s, %d, %s, %s, %s, %s, 0, '')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$type,
				$object_type,
				$object_id,
				self::cut( $title, 255 ),
				$url,
				$detail,
				$actor['id'],
				self::cut( $actor['login'], 60 ),
				self::cut( $actor['email'], 100 ),
				self::dedupe_key( $type, $ref, $now ),
				ExpiryWatch_Clock::mysql( $now )
			)
		);
		if ( 1 !== (int) $wpdb->rows_affected ) {
			// Same event already recorded in this window. A later hook may know
			// more (set_user_role knows the old and new roles; add_user_role,
			// which fires first, doesn't), so keep the longer detail if unsent.
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$t} SET detail = %s WHERE dedupe_key = %s AND notified = 0 AND CHAR_LENGTH(detail) < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$detail,
					self::dedupe_key( $type, $ref, $now ),
					function_exists( 'mb_strlen' ) ? mb_strlen( $detail ) : strlen( $detail )
				)
			);
			return;
		}
		self::$pending[ $type ][] = (int) $wpdb->insert_id;
		if ( ! self::$flush_hooked ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 0 );
			self::$flush_hooked = true;
		}
	}

	/**
	 * Dedupe key: event + object + 60-second window.
	 *
	 * @param string $type Type.
	 * @param string $ref  Object reference.
	 * @param int    $now  Timestamp.
	 */
	public static function dedupe_key( string $type, string $ref, int $now ): string {
		$key = $type . ':' . $ref . ':' . intdiv( $now, self::WINDOW );
		return strlen( $key ) > 191 ? $type . ':' . md5( $ref ) . ':' . intdiv( $now, self::WINDOW ) : $key;
	}

	/**
	 * Log a system alert (mail failures) that the caller already sent.
	 *
	 * @param string $type       Type.
	 * @param string $title      Title.
	 * @param string $detail     Detail.
	 * @param string $notice_key Notification key.
	 */
	public static function log_system( string $type, string $title, string $detail, string $notice_key ): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}expirywatch_events (event_type, object_type, object_id, object_title, object_url, detail, user_id, user_login, user_email, dedupe_key, created_at, notified, notice_key) VALUES (%s, 'system', 0, %s, '', %s, 0, '', '', %s, %s, 1, %s)",
				$type,
				self::cut( $title, 255 ),
				$detail,
				self::cut( $notice_key, 191 ),
				ExpiryWatch_Clock::mysql(),
				self::cut( $notice_key, 191 )
			)
		);
	}

	/**
	 * Who did it.
	 *
	 * @return array{id:int,login:string,email:string}
	 */
	private static function actor(): array {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( $user && $user->exists() ) {
			return array(
				'id'    => (int) $user->ID,
				'login' => (string) $user->user_login,
				'email' => (string) $user->user_email,
			);
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return array( 'id' => 0, 'login' => 'WP-CLI', 'email' => '' );
		}
		if ( wp_doing_cron() ) {
			return array( 'id' => 0, 'login' => 'WP-Cron', 'email' => '' );
		}
		return array( 'id' => 0, 'login' => '', 'email' => '' );
	}

	/* -------------------------------------------------------------- sending */

	/**
	 * Send everything recorded in this request: one alert per type.
	 */
	public static function flush(): void {
		$pending       = self::$pending;
		self::$pending = array();
		foreach ( $pending as $type => $ids ) {
			$rows = self::rows_by_ids( $ids );
			if ( ! empty( $rows ) ) {
				self::send_group( $type, $rows );
			}
		}
	}

	/**
	 * Safety net from the tick: events whose request died before shutdown.
	 */
	public static function flush_stale(): void {
		global $wpdb;
		$t    = esc_sql( ExpiryWatch_Install::table( 'events' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE notified = 0 AND created_at < %s ORDER BY id ASC LIMIT 200", ExpiryWatch_Clock::mysql( ExpiryWatch_Clock::now() - 120 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by   = array();
		foreach ( (array) $rows as $row ) {
			$by[ $row->event_type ][] = $row;
		}
		foreach ( $by as $type => $group ) {
			self::send_group( $type, $group );
		}
	}

	/**
	 * Send one alert for a group of events of one type.
	 *
	 * @param string   $type Type.
	 * @param object[] $rows Event rows.
	 */
	private static function send_group( string $type, array $rows ): void {
		global $wpdb;
		$message = self::build_message( $type, $rows );
		$ids     = array_map( static fn( $r ) => (int) $r->id, $rows );
		$t       = esc_sql( ExpiryWatch_Install::table( 'events' ) );
		// Mark first, so a concurrent tick doesn't send the same group.
		$place   = implode( ',', array_fill( 0, count( $ids ), '%d' ) ); // One %d per id.
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET notified = 1, notice_key = %s WHERE id IN ({$place})", array_merge( array( $message['key'] ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $place holds one %d per id.
		ExpiryWatch_Notifier::notify( $message );
	}

	/**
	 * Build the alert for a group.
	 *
	 * @param string   $type Type.
	 * @param object[] $rows Rows.
	 */
	public static function build_message( string $type, array $rows ): array {
		$count = count( $rows );
		$label = self::label( $type, $count );
		$site  = ExpiryWatch_Notifier::site_name();
		$lines = array(
			/* translators: 1: what happened, 2: site name */
			sprintf( __( '%1$s on %2$s', 'expirywatch' ), $label, $site ),
			'',
		);

		foreach ( array_slice( $rows, 0, self::MAX_LISTED ) as $row ) {
			$title = '' !== (string) $row->object_title ? (string) $row->object_title : __( '(no title)', 'expirywatch' );
			$line  = '• ' . ( 'post' === self::object_family( $row->object_type ) ? '"' . $title . '"' : $title );
			if ( (int) $row->object_id > 0 ) {
				$line .= ' (ID ' . (int) $row->object_id . ')';
			}
			$lines[] = $line;
			if ( '' !== (string) $row->object_url ) {
				$lines[] = '  ' . $row->object_url;
			}
			if ( '' !== (string) $row->detail ) {
				$lines[] = '  ' . $row->detail;
			}
			$lines[] = '  ' . __( 'By:', 'expirywatch' ) . ' ' . self::actor_label( $row ) . ' · ' . ExpiryWatch_Clock::format_datetime( ExpiryWatch_Clock::from_mysql( $row->created_at ) );
		}
		if ( $count > self::MAX_LISTED ) {
			/* translators: %d: number of further items */
			$lines[] = sprintf( __( '…and %d more. See the Activity list.', 'expirywatch' ), $count - self::MAX_LISTED );
		}

		$lines[] = '';
		$hint    = self::hint( $type );
		if ( '' !== $hint ) {
			$lines[] = $hint;
		}
		/* translators: %s: site URL */
		$lines[] = sprintf( __( 'Site: %s', 'expirywatch' ), home_url( '/' ) );
		$lines[] = __( 'Activity:', 'expirywatch' ) . ' ' . admin_url( 'admin.php?page=expirywatch-activity' );

		$subject = 1 === $count && '' !== (string) $rows[0]->object_title
			? $label . ': ' . $rows[0]->object_title
			: $label;

		$min_id = min( array_map( static fn( $r ) => (int) $r->id, $rows ) );
		return array(
			'key'      => 'event:' . $type . ':' . $min_id,
			'type'     => 'event',
			'severity' => self::types()[ $type ]['severity'] ?? ExpiryWatch_Result::WARNING,
			'subject'  => ExpiryWatch_Notifier::subject( $subject ),
			'body'     => implode( "\n", $lines ),
		);
	}

	/**
	 * What to do next, per type.
	 *
	 * @param string $type Type.
	 */
	private static function hint( string $type ): string {
		switch ( $type ) {
			case 'page_trashed':
				return __( 'To undo, restore it from Pages → Trash:', 'expirywatch' ) . ' ' . admin_url( 'edit.php?post_status=trash&post_type=page' );
			case 'post_trashed':
				return __( 'To undo, restore it from Posts → Trash:', 'expirywatch' ) . ' ' . admin_url( 'edit.php?post_status=trash&post_type=post' );
			case 'page_deleted':
			case 'post_deleted':
				return __( 'Permanently deleted content can only come back from a backup.', 'expirywatch' );
			case 'admin_created':
			case 'admin_granted':
				return __( "If you don't recognise this, check your administrators now:", 'expirywatch' ) . ' ' . admin_url( 'users.php?role=administrator' );
			case 'plugin_deactivated':
				return __( 'If nobody meant to do this, reactivate it from Plugins:', 'expirywatch' ) . ' ' . admin_url( 'plugins.php' );
		}
		return '';
	}

	/**
	 * "jane (jane@example.com)", "WP-Cron", or "Unknown".
	 *
	 * @param object $row Event row.
	 */
	public static function actor_label( object $row ): string {
		if ( '' === (string) $row->user_login ) {
			return __( 'Unknown (no logged-in user)', 'expirywatch' );
		}
		return '' !== (string) $row->user_email ? $row->user_login . ' (' . $row->user_email . ')' : (string) $row->user_login;
	}

	/* ------------------------------------------------------------- queries */

	/**
	 * Rows by id.
	 *
	 * @param int[] $ids Ids.
	 * @return object[]
	 */
	private static function rows_by_ids( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$t     = esc_sql( ExpiryWatch_Install::table( 'events' ) );
		$place = implode( ',', array_fill( 0, count( $ids ), '%d' ) ); // One %d per id.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id IN ({$place}) ORDER BY id ASC", $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $place holds one %d per id.
	}

	/**
	 * A page of recent events.
	 *
	 * @param int $page     Page (1-based).
	 * @param int $per_page Per page.
	 * @return array{rows:object[],total:int}
	 */
	public static function recent( int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$t     = esc_sql( ExpiryWatch_Install::table( 'events' ) );
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Delete events older than the retention setting.
	 */
	public static function cleanup(): void {
		global $wpdb;
		$days = max( 7, min( 365, (int) ExpiryWatch_Settings::get( 'activity_retention_days' ) ) );
		$t    = esc_sql( ExpiryWatch_Install::table( 'events' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s", ExpiryWatch_Clock::mysql( ExpiryWatch_Clock::now() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* -------------------------------------------------------------- helpers */

	/**
	 * "page" or "post" for the types ExpiryWatch watches, else null.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function post_kind( WP_Post $post ): ?string {
		if ( 'auto-draft' === $post->post_status || 'inherit' === $post->post_status ) {
			return null;
		}
		if ( 'page' === $post->post_type ) {
			return 'page';
		}
		if ( 'post' === $post->post_type ) {
			return 'post';
		}
		return null;
	}

	/**
	 * "post" for post-like object types, else the type.
	 *
	 * @param string $object_type Object type.
	 */
	private static function object_family( string $object_type ): string {
		return in_array( $object_type, array( 'page', 'post' ), true ) ? 'post' : $object_type;
	}

	/**
	 * Raw post title.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function post_title( WP_Post $post ): string {
		return '' !== trim( (string) $post->post_title ) ? wp_strip_all_tags( (string) $post->post_title ) : __( '(no title)', 'expirywatch' );
	}

	/**
	 * Status label.
	 *
	 * @param string $status Status.
	 */
	private static function status_label( string $status ): string {
		$obj = get_post_status_object( $status );
		return $obj && ! empty( $obj->label ) ? (string) $obj->label : $status;
	}

	/**
	 * Plugin name from its file.
	 *
	 * @param string $file Plugin file relative to the plugins folder.
	 */
	private static function plugin_name( string $file ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		if ( ! empty( $plugins[ $file ]['Name'] ) ) {
			return (string) $plugins[ $file ]['Name'];
		}
		return $file;
	}

	/**
	 * Cut text to a length.
	 *
	 * @param string $text Text.
	 * @param int    $len  Length.
	 */
	private static function cut( string $text, int $len ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $len ) : substr( $text, 0, $len );
	}
}
