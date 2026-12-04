<?php
/**
 * Admin screens: Overview, Expiry register, Alerts, Activity, Settings, Pro.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu, router and form handlers. Every screen and action needs
 * manage_options, and every form has a nonce.
 */
final class ExpiryWatch_Admin {

	public const CAP = 'manage_options';

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EXPIRYWATCH_FILE ), array( __CLASS__, 'action_links' ) );

		foreach ( array( 'save_item', 'item_action', 'renew_item', 'add_site_items', 'save_alerts', 'save_settings', 'test_telegram', 'run_checks', 'send_test' ) as $action ) {
			add_action( 'admin_post_expirywatch_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/**
	 * Tabs: slug => label and callback. Pro adds screens through `expirywatch_admin_tabs`.
	 *
	 * @return array<string,array{label:string,callback:callable}>
	 */
	public static function tabs(): array {
		$tabs = array(
			'expirywatch'          => array(
				'label'    => __( 'Overview', 'expirywatch' ),
				'callback' => array( __CLASS__, 'page_overview' ),
			),
			'expirywatch-register' => array(
				'label'    => __( 'Expiry register', 'expirywatch' ),
				'callback' => array( __CLASS__, 'page_register' ),
			),
			'expirywatch-alerts'   => array(
				'label'    => __( 'Alerts', 'expirywatch' ),
				'callback' => array( __CLASS__, 'page_alerts' ),
			),
			'expirywatch-activity' => array(
				'label'    => __( 'Activity', 'expirywatch' ),
				'callback' => array( __CLASS__, 'page_activity' ),
			),
			'expirywatch-settings' => array(
				'label'    => __( 'Settings', 'expirywatch' ),
				'callback' => array( __CLASS__, 'page_settings' ),
			),
			'expirywatch-pro'      => array(
				'label'    => __( 'Pro', 'expirywatch' ),
				'callback' => array( __CLASS__, 'page_pro' ),
			),
		);
		/**
		 * Add or replace admin screens.
		 *
		 * @param array $tabs slug => [label, callback].
		 */
		$tabs = (array) apply_filters( 'expirywatch_admin_tabs', $tabs );
		return array_filter( $tabs, static fn( $t ) => is_array( $t ) && isset( $t['label'], $t['callback'] ) && is_callable( $t['callback'] ) );
	}

	/**
	 * Menu.
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'ExpiryWatch', 'expirywatch' ),
			__( 'ExpiryWatch', 'expirywatch' ),
			self::CAP,
			'expirywatch',
			array( __CLASS__, 'render' ),
			'dashicons-clock',
			80
		);
		foreach ( self::tabs() as $slug => $tab ) {
			add_submenu_page( 'expirywatch', $tab['label'] . ' ‹ ExpiryWatch', $tab['label'], self::CAP, $slug, array( __CLASS__, 'render' ) );
		}
	}

	/**
	 * Assets on ExpiryWatch screens only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ): void {
		if ( ! str_contains( (string) $hook, 'expirywatch' ) ) {
			return;
		}
		wp_enqueue_style( 'expirywatch-admin', EXPIRYWATCH_URL . 'assets/admin.css', array(), EXPIRYWATCH_VERSION );
		wp_enqueue_script( 'expirywatch-admin', EXPIRYWATCH_URL . 'assets/admin.js', array(), EXPIRYWATCH_VERSION, true );
		wp_localize_script(
			'expirywatch-admin',
			'expirywatchAdmin',
			array(
				'confirmDelete' => __( 'Delete this item and its reminder history? This cannot be undone.', 'expirywatch' ),
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 */
	public static function action_links( $links ): array {
		$links = (array) $links;
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=expirywatch' ) ) . '">' . esc_html__( 'Overview', 'expirywatch' ) . '</a>' );
		return $links;
	}

	/**
	 * Current screen slug.
	 */
	private static function current(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'expirywatch'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( self::tabs()[ $page ] ) ? $page : 'expirywatch';
	}

	/**
	 * Render the current screen inside the shared frame.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'expirywatch' ) );
		}
		$current = self::current();
		$tabs    = self::tabs();
		echo '<div class="wrap expirywatch-wrap">';
		echo '<h1 class="expirywatch-title"><span class="dashicons dashicons-clock" aria-hidden="true"></span> ' . esc_html__( 'ExpiryWatch', 'expirywatch' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper expirywatch-tabs" aria-label="' . esc_attr__( 'ExpiryWatch screens', 'expirywatch' ) . '">';
		foreach ( $tabs as $slug => $tab ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$slug === $current ? ' nav-tab-active' : '',
				$slug === $current ? ' aria-current="page"' : '',
				esc_html( $tab['label'] )
			);
		}
		echo '</nav>';
		self::print_flash();
		call_user_func( $tabs[ $current ]['callback'] );
		echo '</div>';
	}

	/* -------------------------------------------------------------- screens */

	/**
	 * Overview.
	 */
	public static function page_overview(): void {
		require EXPIRYWATCH_DIR . 'admin/views/overview.php';
	}

	/**
	 * Expiry register: list, add/edit form, renew form.
	 */
	public static function page_register(): void {
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( in_array( $action, array( 'new', 'edit' ), true ) ) {
			$item = $id ? ExpiryWatch_Items::get( $id ) : null;
			if ( 'edit' === $action && ! $item ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'That item no longer exists.', 'expirywatch' ) . '</p></div>';
				return;
			}
			$draft = self::take_draft();
			require EXPIRYWATCH_DIR . 'admin/views/item-form.php';
			return;
		}
		if ( 'renew' === $action ) {
			$item = ExpiryWatch_Items::get( $id );
			if ( ! $item ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'That item no longer exists.', 'expirywatch' ) . '</p></div>';
				return;
			}
			require EXPIRYWATCH_DIR . 'admin/views/renew-form.php';
			return;
		}
		require EXPIRYWATCH_DIR . 'admin/views/register.php';
	}

	/**
	 * Alerts (on/off for each dangerous change).
	 */
	public static function page_alerts(): void {
		require EXPIRYWATCH_DIR . 'admin/views/alerts.php';
	}

	/**
	 * Activity list.
	 */
	public static function page_activity(): void {
		require EXPIRYWATCH_DIR . 'admin/views/activity.php';
	}

	/**
	 * Settings.
	 */
	public static function page_settings(): void {
		require EXPIRYWATCH_DIR . 'admin/views/settings.php';
	}

	/**
	 * Pro.
	 */
	public static function page_pro(): void {
		require EXPIRYWATCH_DIR . 'admin/views/pro.php';
	}

	/* ------------------------------------------------------------- handlers */

	/**
	 * Check capability, or stop. Each handler then calls check_admin_referer()
	 * itself, where code scanners can see it.
	 */
	private static function guard(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'expirywatch' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Save an item (add or edit).
	 */
	public static function handle_save_item(): void {
		self::guard();
		check_admin_referer( 'expirywatch_save_item' );
		$id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$raw   = self::posted_item();
		$clean = ExpiryWatch_Items::sanitize( $raw );

		if ( is_wp_error( $clean ) ) {
			self::flash( 'error', $clean->get_error_message() );
			self::keep_draft( $raw );
			self::redirect( 'expirywatch-register', array( 'action' => $id ? 'edit' : 'new', 'id' => $id ?: null ) );
		}

		$before = $id ? ExpiryWatch_Items::get( $id ) : null;
		if ( $id && ! $before ) {
			self::flash( 'error', __( 'That item no longer exists.', 'expirywatch' ) );
			self::redirect( 'expirywatch-register' );
		}

		// For automatic items an empty date means "let the check fill it in": keep what we have.
		if ( 'manual' !== $clean['source'] && null === $clean['expires_at'] && $before ) {
			unset( $clean['expires_at'] );
		}

		ExpiryWatch_Items::$last_reminder = null;
		if ( $id ) {
			ExpiryWatch_Items::update( $id, $clean );
		} else {
			$id = ExpiryWatch_Items::insert( $clean );
		}

		$message = __( 'Item saved.', 'expirywatch' );
		$changed = ! $before || $before->target_host !== $clean['target_host'] || $before->source !== $clean['source'];
		if ( 'manual' !== $clean['source'] && $changed ) {
			$check = ExpiryWatch_Checks::get( $clean['source'] );
			if ( $check ) {
				$result  = ExpiryWatch_Scheduler::run_check( $check, (string) $id );
				$message = sprintf(
					/* translators: 1: result label, 2: message */
					__( 'Item saved and checked: %1$s. %2$s', 'expirywatch' ),
					ExpiryWatch_Result::label( $result->status ),
					$result->message
				);
				self::flash( ExpiryWatch_Result::NOT_CHECKED === $result->status || ExpiryWatch_Result::CRITICAL === $result->status ? 'warning' : 'success', trim( $message . ' ' . self::reminder_note( $id ) ) );
				self::redirect( 'expirywatch-register' );
			}
		}
		self::flash( 'success', trim( $message . ' ' . self::reminder_note( $id ) ) );
		self::redirect( 'expirywatch-register' );
	}

	/**
	 * The item form's fields, each sanitised as it is read. Only known fields
	 * are taken; ExpiryWatch_Items::sanitize() then validates them.
	 *
	 * @return array<string,string>
	 */
	private static function posted_item(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller has run check_admin_referer().
		$item = array();
		foreach ( array( 'name', 'provider', 'used_on', 'target_host', 'expires_at', 'responsible' ) as $key ) {
			$item[ $key ] = isset( $_POST['item'][ $key ] ) && is_string( $_POST['item'][ $key ] ) ? sanitize_text_field( wp_unslash( $_POST['item'][ $key ] ) ) : '';
		}
		foreach ( array( 'category', 'source' ) as $key ) {
			$item[ $key ] = isset( $_POST['item'][ $key ] ) && is_string( $_POST['item'][ $key ] ) ? sanitize_key( wp_unslash( $_POST['item'][ $key ] ) ) : '';
		}
		$item['notes'] = isset( $_POST['item']['notes'] ) && is_string( $_POST['item']['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['item']['notes'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $item;
	}

	/**
	 * Sentence about an alert sent straight away by the last save, or ''.
	 *
	 * @param int $id Item id.
	 */
	private static function reminder_note( int $id ): string {
		$sent = ExpiryWatch_Items::$last_reminder;
		$item = $sent ? ExpiryWatch_Items::get( $id ) : null;
		$days = $item ? ExpiryWatch_Items::days_left( $item ) : null;
		if ( null === $days ) {
			return '';
		}
		if ( $days < 0 ) {
			/* translators: %s: "3 days ago" */
			return sprintf( __( 'It expired %s, so an alert was sent now.', 'expirywatch' ), ExpiryWatch_Clock::relative_days( $days ) );
		}
		/* translators: %s: "in 3 days" */
		return sprintf( __( 'It expires %s, so an alert was sent now. Earlier reminders that were already past are skipped; the rest follow on schedule.', 'expirywatch' ), ExpiryWatch_Clock::relative_days( $days ) );
	}

	/**
	 * Delete, archive, restore or check one item.
	 */
	public static function handle_item_action(): void {
		$id = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		self::guard();
		check_admin_referer( 'expirywatch_item_' . $do . '_' . $id );
		$item = ExpiryWatch_Items::get( $id );
		if ( ! $item ) {
			self::flash( 'error', __( 'That item no longer exists.', 'expirywatch' ) );
			self::redirect( 'expirywatch-register' );
		}
		switch ( $do ) {
			case 'delete':
				ExpiryWatch_Items::delete( $id );
				/* translators: %s: item name */
				self::flash( 'success', sprintf( __( 'Deleted "%s".', 'expirywatch' ), $item->name ) );
				break;
			case 'archive':
				ExpiryWatch_Items::set_archived( $id, true );
				/* translators: %s: item name */
				self::flash( 'success', sprintf( __( 'Archived "%s". It will not send reminders.', 'expirywatch' ), $item->name ) );
				break;
			case 'restore':
				ExpiryWatch_Items::$last_reminder = null;
				ExpiryWatch_Items::set_archived( $id, false );
				/* translators: %s: item name */
				self::flash( 'success', trim( sprintf( __( 'Restored "%s".', 'expirywatch' ), $item->name ) . ' ' . self::reminder_note( $id ) ) );
				break;
			case 'check':
				$check = ExpiryWatch_Checks::get( (string) $item->source );
				if ( $check ) {
					$result = ExpiryWatch_Scheduler::run_check( $check, (string) $id );
					self::flash(
						ExpiryWatch_Result::NOT_CHECKED === $result->status || ExpiryWatch_Result::CRITICAL === $result->status ? 'warning' : 'success',
						/* translators: 1: item name, 2: result label, 3: message */
						sprintf( __( '%1$s: %2$s. %3$s', 'expirywatch' ), $item->name, ExpiryWatch_Result::label( $result->status ), $result->message )
					);
				}
				break;
		}
		self::redirect( 'expirywatch-register', 'restore' === $do ? array() : array( 'view' => 'archive' === $do ? null : ( 'archived' === $item->status ? 'archived' : null ) ) );
	}

	/**
	 * Mark renewed with a new date.
	 */
	public static function handle_renew_item(): void {
		self::guard();
		check_admin_referer( 'expirywatch_renew_item' );
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$date = isset( $_POST['expires_at'] ) ? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) ) : '';
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$ts   = ExpiryWatch_Clock::local_date_to_ts( $date );
		$item = ExpiryWatch_Items::get( $id );
		if ( ! $item ) {
			self::flash( 'error', __( 'That item no longer exists.', 'expirywatch' ) );
			self::redirect( 'expirywatch-register' );
		}
		if ( null === $ts ) {
			self::flash( 'error', __( 'Enter the new expiry date.', 'expirywatch' ) );
			self::redirect( 'expirywatch-register', array( 'action' => 'renew', 'id' => $id ) );
		}
		$old = ExpiryWatch_Clock::from_mysql( $item->expires_at );
		if ( null !== $old && $ts <= $old ) {
			self::flash( 'error', __( 'The new expiry date must be later than the current one.', 'expirywatch' ) );
			self::redirect( 'expirywatch-register', array( 'action' => 'renew', 'id' => $id ) );
		}
		ExpiryWatch_Items::$last_reminder = null;
		ExpiryWatch_Items::mark_renewed( $id, $ts, $note );
		/* translators: 1: item name, 2: date */
		self::flash( 'success', sprintf( __( '"%1$s" marked renewed. New expiry date: %2$s.', 'expirywatch' ), $item->name, ExpiryWatch_Clock::format_date( $ts ) ) );
		self::redirect( 'expirywatch-register' );
	}

	/**
	 * Add this site's own SSL and domain items.
	 */
	public static function handle_add_site_items(): void {
		self::guard();
		check_admin_referer( 'expirywatch_add_site_items' );
		$n = ExpiryWatch_Items::add_site_items();
		if ( $n > 0 ) {
			ExpiryWatch_Scheduler::tick( true );
			/* translators: %d: count */
			self::flash( 'success', sprintf( _n( 'Added %d item for this site and checked it.', 'Added %d items for this site and checked them.', $n, 'expirywatch' ), $n ) );
		} else {
			self::flash( 'info', __( 'Nothing to add: this site\'s items are already in the register, or its address is not a public host name.', 'expirywatch' ) );
		}
		self::redirect( 'expirywatch-register' );
	}

	/**
	 * Save alert toggles.
	 */
	public static function handle_save_alerts(): void {
		self::guard();
		check_admin_referer( 'expirywatch_save_alerts' );
		$posted = isset( $_POST['events'] ) && is_array( $_POST['events'] ) ? array_map( 'sanitize_key', array_keys( wp_unslash( $_POST['events'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$events = array();
		foreach ( array_keys( ExpiryWatch_Settings::default_events() ) as $key ) {
			$events[ $key ] = in_array( $key, $posted, true ) ? 1 : 0;
		}
		ExpiryWatch_Settings::update(
			array(
				'events'              => $events,
				'mail_failure_alerts' => empty( $_POST['mail_failure_alerts'] ) ? 0 : 1,
			)
		);
		self::flash( 'success', __( 'Alert settings saved.', 'expirywatch' ) );
		self::redirect( 'expirywatch-alerts' );
	}

	/**
	 * Save settings.
	 */
	public static function handle_save_settings(): void {
		self::guard();
		check_admin_referer( 'expirywatch_save_settings' );
		$extra   = isset( $_POST['extra_recipients'] ) ? sanitize_textarea_field( wp_unslash( $_POST['extra_recipients'] ) ) : '';
		$emails  = ExpiryWatch_Settings::parse_emails( $extra );
		$values  = array(
			'include_admin_email'      => empty( $_POST['include_admin_email'] ) ? 0 : 1,
			'extra_recipients'         => implode( "\n", $emails ),
			'telegram_enabled'         => empty( $_POST['telegram_enabled'] ) ? 0 : 1,
			'telegram_chat_id'         => isset( $_POST['telegram_chat_id'] ) ? preg_replace( '/[^0-9@A-Za-z_-]/', '', sanitize_text_field( wp_unslash( $_POST['telegram_chat_id'] ) ) ) : '',
			'weekly_summary'           => empty( $_POST['weekly_summary'] ) ? 0 : 1,
			'activity_retention_days'  => max( 7, min( 365, isset( $_POST['activity_retention_days'] ) ? absint( $_POST['activity_retention_days'] ) : 30 ) ),
			'checks_per_tick'          => max( 1, min( 20, isset( $_POST['checks_per_tick'] ) ? absint( $_POST['checks_per_tick'] ) : 5 ) ),
			'delete_data_on_uninstall' => empty( $_POST['delete_data_on_uninstall'] ) ? 0 : 1,
		);

		$token = isset( $_POST['telegram_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['telegram_token'] ) ) ) : '';
		if ( ! empty( $_POST['telegram_token_remove'] ) ) {
			$values['telegram_token']   = '';
			$values['telegram_enabled'] = 0;
		} elseif ( '' !== $token ) {
			$values['telegram_token'] = ExpiryWatch_Settings::encrypt( $token );
		}

		ExpiryWatch_Settings::update( $values );
		ExpiryWatch_Notifier::reset();

		$raw_count = count( preg_split( '/[\s,;]+/', $extra, -1, PREG_SPLIT_NO_EMPTY ) );
		if ( $raw_count > count( $emails ) ) {
			self::flash( 'warning', __( 'Settings saved. Some extra recipients were not valid email addresses and were removed.', 'expirywatch' ) );
		} else {
			self::flash( 'success', __( 'Settings saved.', 'expirywatch' ) );
		}
		if ( $values['telegram_enabled'] && ( '' === ExpiryWatch_Settings::telegram_token() || '' === $values['telegram_chat_id'] ) ) {
			self::flash( 'warning', __( 'Telegram is switched on but needs both a bot token and a chat ID before it can send.', 'expirywatch' ) );
		}
		self::redirect( 'expirywatch-settings' );
	}

	/**
	 * Send a Telegram test with the saved settings.
	 */
	public static function handle_test_telegram(): void {
		self::guard();
		check_admin_referer( 'expirywatch_test_telegram' );
		$res = ExpiryWatch_Channel_Telegram::send_with(
			ExpiryWatch_Settings::telegram_token(),
			trim( (string) ExpiryWatch_Settings::get( 'telegram_chat_id' ) ),
			/* translators: %s: site name */
			sprintf( __( 'ExpiryWatch test from %s. Telegram alerts work.', 'expirywatch' ), ExpiryWatch_Notifier::site_name() )
		);
		if ( true === $res ) {
			self::flash( 'success', __( 'Test message sent to Telegram. Check the chat.', 'expirywatch' ) );
		} else {
			self::flash( 'error', $res->get_error_message() );
		}
		self::redirect( 'expirywatch-settings' );
	}

	/**
	 * Run all checks now.
	 */
	public static function handle_run_checks(): void {
		self::guard();
		check_admin_referer( 'expirywatch_run_checks' );
		$report = ExpiryWatch_Scheduler::tick( true );
		if ( null === $report ) {
			self::flash( 'warning', __( 'Checks are already running in the background. Try again in a minute.', 'expirywatch' ) );
		} else {
			$text = sprintf(
				/* translators: 1: checks run, 2: reminders sent */
				__( 'Ran %1$d checks and sent %2$d reminders.', 'expirywatch' ),
				$report['checks'],
				$report['reminders']
			);
			if ( $report['deferred'] > 0 ) {
				/* translators: %d: count */
				$text .= ' ' . sprintf( __( '%d more will run in the next scheduled checks.', 'expirywatch' ), $report['deferred'] );
			}
			self::flash( 'success', $text );
		}
		self::redirect( 'expirywatch' );
	}

	/**
	 * Send a test alert to every configured channel.
	 */
	public static function handle_send_test(): void {
		self::guard();
		check_admin_referer( 'expirywatch_send_test' );
		$summary = ExpiryWatch_Notifier::notify(
			array(
				'key'      => 'test:' . ExpiryWatch_Clock::now() . ':' . wp_generate_password( 6, false ),
				'type'     => 'test',
				'severity' => ExpiryWatch_Result::OK,
				'subject'  => ExpiryWatch_Notifier::subject( __( 'Test alert', 'expirywatch' ) ),
				'body'     => __( 'This is a test alert from ExpiryWatch. If you can read it, this channel works.', 'expirywatch' ),
			)
		);
		if ( 'no_channel' === ( $summary['status'] ?? '' ) ) {
			self::flash( 'error', __( 'No alert channel is set up. Add an email recipient or Telegram in Settings.', 'expirywatch' ) );
		} elseif ( ! empty( $summary['failed'] ) ) {
			/* translators: 1: sent count, 2: failed count */
			self::flash( 'warning', sprintf( __( 'Test alert: %1$d sent, %2$d failed. See "Latest alerts" for the error. Failed sends are retried.', 'expirywatch' ), (int) $summary['sent'], (int) $summary['failed'] ) );
		} else {
			/* translators: %d: count */
			self::flash( 'success', sprintf( _n( 'Test alert sent to %d recipient.', 'Test alert sent to %d recipients.', (int) $summary['sent'], 'expirywatch' ), (int) $summary['sent'] ) );
		}
		self::redirect( 'expirywatch' );
	}

	/* -------------------------------------------------------------- helpers */

	/**
	 * Redirect to a screen and stop.
	 *
	 * @param string $page Slug.
	 * @param array  $args Extra query args.
	 */
	private static function redirect( string $page, array $args = array() ): void {
		$args = array_filter( $args, static fn( $v ) => null !== $v && '' !== $v );
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Queue a notice for the next screen.
	 *
	 * @param string $type success, warning, error or info.
	 * @param string $text Text.
	 */
	public static function flash( string $type, string $text ): void {
		$key        = 'expirywatch_flash_' . get_current_user_id();
		$list       = get_transient( $key );
		$list       = is_array( $list ) ? $list : array();
		$list[]     = array( $type, $text );
		set_transient( $key, $list, 120 );
	}

	/**
	 * Print and clear queued notices.
	 */
	private static function print_flash(): void {
		$key  = 'expirywatch_flash_' . get_current_user_id();
		$list = get_transient( $key );
		if ( ! is_array( $list ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $list as [ $type, $text ] ) {
			$type = in_array( $type, array( 'success', 'warning', 'error', 'info' ), true ) ? $type : 'info';
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
		}
	}

	/**
	 * Keep form input after a validation error.
	 *
	 * @param array $raw Raw input.
	 */
	private static function keep_draft( array $raw ): void {
		set_transient( 'expirywatch_draft_' . get_current_user_id(), $raw, 300 );
	}

	/**
	 * Take kept form input.
	 */
	private static function take_draft(): array {
		$key   = 'expirywatch_draft_' . get_current_user_id();
		$draft = get_transient( $key );
		delete_transient( $key );
		return is_array( $draft ) ? $draft : array();
	}

	/**
	 * Link to a one-item action, with its own nonce.
	 *
	 * @param string $do Action.
	 * @param int    $id Item id.
	 */
	public static function item_action_url( string $do, int $id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'expirywatch_item_action',
					'do'     => $do,
					'id'     => $id,
				),
				admin_url( 'admin-post.php' )
			),
			'expirywatch_item_' . $do . '_' . $id
		);
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status.
	 * @param string $text   Optional text instead of the label.
	 */
	public static function badge( string $status, string $text = '' ): string {
		$status = in_array( $status, ExpiryWatch_Result::statuses(), true ) ? $status : ExpiryWatch_Result::NOT_CHECKED;
		return '<span class="expirywatch-badge expirywatch-badge--' . esc_attr( str_replace( '_', '-', $status ) ) . '">' . esc_html( '' !== $text ? $text : ExpiryWatch_Result::label( $status ) ) . '</span>';
	}

	/**
	 * A small POST button to admin-post.php.
	 *
	 * @param string $action  Action (without expirywatch_ prefix).
	 * @param string $label   Label.
	 * @param string $classes Button classes.
	 */
	public static function post_button( string $action, string $label, string $classes = 'button' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="expirywatch-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'expirywatch_' . $action ) . '">';
		wp_nonce_field( 'expirywatch_' . $action );
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}
}
