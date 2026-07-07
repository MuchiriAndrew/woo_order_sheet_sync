<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WOSS_Plugin {
	const OPTION_NAME                 = 'woss_settings';
	const LEGACY_OPTION_NAME          = 'qtoss_settings';
	const VERSION_OPTION_NAME         = 'woss_version';
	const LEGACY_VERSION_OPTION_NAME  = 'qtoss_version';
	const LOG_TABLE_SUFFIX            = 'wc_order_sheet_sync_logs';
	const LEGACY_LOG_TABLE_SUFFIX     = 'qt_order_sheet_sync_logs';
	const ACTION_HOOK                 = 'woss_process_order_sync';
	const LEGACY_ACTION_HOOK          = 'qtoss_process_order_sync';
	const ACTION_GROUP                = 'woss';
	const ADMIN_NOTICE_TRANSIENT      = 'woss_admin_notice';
	const LEGACY_ADMIN_NOTICE_TRANSIENT = 'qtoss_admin_notice';

	public static function init() {
		self::maybe_upgrade();

		if ( ! class_exists( 'WooCommerce' ) ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', [ __CLASS__, 'render_missing_woocommerce_notice' ] );
			}

			return;
		}

		add_action( 'woocommerce_new_order', [ __CLASS__, 'handle_new_order' ] );
		add_action( 'woocommerce_payment_complete', [ __CLASS__, 'handle_payment_complete' ] );
		add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'handle_status_changed' ], 10, 4 );
		add_action( self::ACTION_HOOK, [ __CLASS__, 'process_scheduled_sync' ], 10, 3 );
		add_action( self::LEGACY_ACTION_HOOK, [ __CLASS__, 'process_scheduled_sync' ], 10, 3 );

		if ( is_admin() ) {
			WOSS_Admin::init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WOSS_CLI::register();
		}
	}

	public static function activate() {
		self::ensure_default_option();
		self::install();
		update_option( self::VERSION_OPTION_NAME, WOSS_VERSION, false );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::ACTION_HOOK );
		wp_clear_scheduled_hook( self::LEGACY_ACTION_HOOK );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ACTION_HOOK, [], self::ACTION_GROUP );
			as_unschedule_all_actions( self::LEGACY_ACTION_HOOK );
		}
	}

	public static function maybe_upgrade() {
		self::ensure_default_option();

		if ( get_option( self::VERSION_OPTION_NAME ) !== WOSS_VERSION ) {
			self::install();
			update_option( self::VERSION_OPTION_NAME, WOSS_VERSION, false );
		}
	}

	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name        = self::get_log_table_name();
		$legacy_table_name = self::get_legacy_log_table_name();
		$charset_collate   = $wpdb->get_charset_collate();

		if ( $legacy_table_name !== $table_name ) {
			$legacy_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy_table_name ) );
			$table_exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );

			if ( $legacy_exists && ! $table_exists ) {
				$wpdb->query( "RENAME TABLE {$legacy_table_name} TO {$table_name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sync_status varchar(40) NOT NULL DEFAULT '',
			reason varchar(80) NOT NULL DEFAULT '',
			sheet_row bigint(20) unsigned NOT NULL DEFAULT 0,
			payload_hash varchar(64) NOT NULL DEFAULT '',
			message text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY sync_status (sync_status),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );

		$has_legacy_row_number = $wpdb->get_var( "SHOW COLUMNS FROM {$table_name} LIKE 'row_number'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$has_sheet_row         = $wpdb->get_var( "SHOW COLUMNS FROM {$table_name} LIKE 'sheet_row'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( $has_legacy_row_number && ! $has_sheet_row ) {
			$wpdb->query( "ALTER TABLE {$table_name} CHANGE `row_number` sheet_row bigint(20) unsigned NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} elseif ( $has_legacy_row_number && $has_sheet_row ) {
			$wpdb->query( "ALTER TABLE {$table_name} DROP COLUMN `row_number`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	public static function render_missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>WooCommerce Order Sheet Sync needs WooCommerce to be active.</p></div>';
	}

	public static function ensure_default_option() {
		if ( false === get_option( self::OPTION_NAME, false ) ) {
			$legacy_settings = get_option( self::LEGACY_OPTION_NAME, false );
			$settings        = is_array( $legacy_settings )
				? wp_parse_args( $legacy_settings, self::get_default_settings() )
				: self::get_default_settings();

			add_option( self::OPTION_NAME, $settings, '', 'no' );
		}
	}

	public static function get_default_settings() {
		return [
			'enabled'              => 0,
			'spreadsheet_url'      => '',
			'sheet_tab'            => 'Orders',
			'sync_trigger'         => 'paid_only',
			'selected_statuses'    => [ 'processing', 'completed' ],
			'service_account_json' => '',
		];
	}

	public static function get_settings() {
		$settings = wp_parse_args(
			get_option( self::OPTION_NAME, get_option( self::LEGACY_OPTION_NAME, [] ) ),
			self::get_default_settings()
		);

		$settings['enabled']              = empty( $settings['enabled'] ) ? 0 : 1;
		$settings['spreadsheet_url']      = trim( (string) $settings['spreadsheet_url'] );
		$settings['sheet_tab']            = trim( (string) $settings['sheet_tab'] );
		$settings['sync_trigger']         = in_array( $settings['sync_trigger'], [ 'paid_only', 'order_created_and_paid', 'selected_statuses' ], true ) ? $settings['sync_trigger'] : 'paid_only';
		$settings['selected_statuses']    = array_values(
			array_intersect(
				array_map( 'sanitize_key', (array) $settings['selected_statuses'] ),
				self::get_allowed_statuses()
			)
		);
		$settings['service_account_json'] = trim( (string) $settings['service_account_json'] );

		if ( '' === $settings['sheet_tab'] ) {
			$settings['sheet_tab'] = 'Orders';
		}

		if ( empty( $settings['selected_statuses'] ) ) {
			$settings['selected_statuses'] = [ 'processing', 'completed' ];
		}

		return $settings;
	}

	public static function get_allowed_statuses() {
		$statuses = [];

		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( wc_get_order_statuses() as $status_key => $label ) {
				$statuses[] = str_replace( 'wc-', '', $status_key );
			}
		}

		if ( empty( $statuses ) ) {
			$statuses = [ 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ];
		}

		return array_values( array_unique( $statuses ) );
	}

	public static function get_service_account_json() {
		if ( defined( 'WOSS_SERVICE_ACCOUNT_JSON' ) && WOSS_SERVICE_ACCOUNT_JSON ) {
			return (string) WOSS_SERVICE_ACCOUNT_JSON;
		}

		if ( defined( 'QTOSS_SERVICE_ACCOUNT_JSON' ) && QTOSS_SERVICE_ACCOUNT_JSON ) {
			return (string) QTOSS_SERVICE_ACCOUNT_JSON;
		}

		$settings = self::get_settings();
		return (string) $settings['service_account_json'];
	}

	public static function handle_new_order( $order_id ) {
		$settings = self::get_settings();

		if ( 'order_created_and_paid' !== $settings['sync_trigger'] ) {
			return;
		}

		self::schedule_order_sync( $order_id, 'new_order' );
	}

	public static function handle_payment_complete( $order_id ) {
		$settings = self::get_settings();

		if ( ! in_array( $settings['sync_trigger'], [ 'paid_only', 'order_created_and_paid' ], true ) ) {
			return;
		}

		self::schedule_order_sync( $order_id, 'payment_complete' );
	}

	public static function handle_status_changed( $order_id, $old_status, $new_status, $order ) {
		unset( $old_status, $order );

		$settings = self::get_settings();

		if ( 'selected_statuses' === $settings['sync_trigger'] ) {
			if ( in_array( $new_status, $settings['selected_statuses'], true ) ) {
				self::schedule_order_sync( $order_id, 'status:' . $new_status );
			}

			return;
		}

		if ( in_array( $new_status, [ 'processing', 'completed' ], true ) ) {
			self::schedule_order_sync( $order_id, 'status:' . $new_status );
		}
	}

	public static function schedule_order_sync( $order_id, $reason = 'scheduled', $force = false ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return false;
		}

		if ( ! $force && ! self::is_enabled() ) {
			return false;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				self::ACTION_HOOK,
				[
					'order_id' => $order_id,
					'reason'   => (string) $reason,
					'force'    => $force ? 1 : 0,
				],
				self::ACTION_GROUP
			);

			return true;
		}

		$args = [ $order_id, (string) $reason, $force ? 1 : 0 ];

		if ( ! wp_next_scheduled( self::ACTION_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 5, self::ACTION_HOOK, $args );
		}

		return true;
	}

	public static function process_scheduled_sync( $order_id, $reason = 'scheduled', $force = 0 ) {
		$exporter = new WOSS_Order_Exporter( self::get_settings() );

		return $exporter->sync_order(
			$order_id,
			[
				'reason' => (string) $reason,
				'force'  => ! empty( $force ),
			]
		);
	}

	public static function is_enabled() {
		$settings = self::get_settings();
		return ! empty( $settings['enabled'] );
	}

	public static function get_log_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::LOG_TABLE_SUFFIX;
	}

	public static function get_legacy_log_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::LEGACY_LOG_TABLE_SUFFIX;
	}

	public static function log( $order_id, $sync_status, $message, array $context = [] ) {
		global $wpdb;

		$wpdb->insert(
			self::get_log_table_name(),
			[
				'order_id'     => absint( $order_id ),
				'sync_status'  => sanitize_key( $sync_status ),
				'reason'       => sanitize_text_field( (string) ( $context['reason'] ?? '' ) ),
				'sheet_row'    => absint( $context['sheet_row'] ?? $context['row_number'] ?? 0 ),
				'payload_hash' => sanitize_text_field( (string) ( $context['payload_hash'] ?? '' ) ),
				'message'      => wp_strip_all_tags( (string) $message ),
				'created_at'   => current_time( 'mysql' ),
				'updated_at'   => current_time( 'mysql' ),
			],
			[
				'%d',
				'%s',
				'%s',
				'%d',
				'%s',
				'%s',
				'%s',
				'%s',
			]
		);
	}

	public static function get_recent_logs( $limit = 20 ) {
		global $wpdb;

		$limit = max( 1, absint( $limit ) );
		$table = self::get_log_table_name();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d",
				$limit
			)
		);
	}

	public static function set_admin_notice( $message, $type = 'success' ) {
		set_transient(
			self::ADMIN_NOTICE_TRANSIENT,
			[
				'message' => (string) $message,
				'type'    => in_array( $type, [ 'success', 'error', 'warning', 'info' ], true ) ? $type : 'info',
			],
			60
		);
	}

	public static function consume_admin_notice() {
		$notice = get_transient( self::ADMIN_NOTICE_TRANSIENT );

		if ( null === $notice || false === $notice ) {
			$notice = get_transient( self::LEGACY_ADMIN_NOTICE_TRANSIENT );
			delete_transient( self::LEGACY_ADMIN_NOTICE_TRANSIENT );
		}

		delete_transient( self::ADMIN_NOTICE_TRANSIENT );

		return is_array( $notice ) ? $notice : null;
	}

	public static function extract_spreadsheet_id( $spreadsheet_url ) {
		$spreadsheet_url = trim( (string) $spreadsheet_url );

		if ( preg_match( '#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $spreadsheet_url, $matches ) ) {
			return $matches[1];
		}

		return '';
	}
}
