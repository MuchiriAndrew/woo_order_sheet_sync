<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WOSS_Admin {
	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
		add_action( 'admin_post_woss_save_settings', [ __CLASS__, 'handle_save_settings' ] );
		add_action( 'admin_post_woss_test_connection', [ __CLASS__, 'handle_test_connection' ] );
		add_action( 'admin_post_woss_sync_order', [ __CLASS__, 'handle_sync_order' ] );
		add_action( 'admin_post_woss_backfill', [ __CLASS__, 'handle_backfill' ] );
	}

	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			'Google Sheets Sync',
			'Google Sheets Sync',
			'manage_woocommerce',
			'wc-order-sheet-sync',
			[ __CLASS__, 'render_page' ]
		);
	}

	public static function render_notice() {
		if ( ! is_admin() ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'woocommerce_page_wc-order-sheet-sync' !== $screen->id ) {
			return;
		}

		$notice = WOSS_Plugin::consume_admin_notice();

		if ( empty( $notice['message'] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $notice['type'] ),
			esc_html( $notice['message'] )
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings        = WOSS_Plugin::get_settings();
		$statuses        = WOSS_Plugin::get_allowed_statuses();
		$logs            = WOSS_Plugin::get_recent_logs( 15 );
		$service_json    = WOSS_Plugin::get_service_account_json();
		$service_account = json_decode( $service_json, true );
		$service_email   = is_array( $service_account ) ? ( $service_account['client_email'] ?? '' ) : '';
		$using_constant  = ( defined( 'WOSS_SERVICE_ACCOUNT_JSON' ) && WOSS_SERVICE_ACCOUNT_JSON ) || ( defined( 'QTOSS_SERVICE_ACCOUNT_JSON' ) && QTOSS_SERVICE_ACCOUNT_JSON );
		?>
		<div class="wrap">
			<h1>Google Sheets Sync</h1>
			<p>Paste a Google Sheet URL, share that sheet with the service account email, and WooCommerce orders will sync automatically in the background.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'woss_save_settings' ); ?>
				<input type="hidden" name="action" value="woss_save_settings">
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">Enable Sync</th>
							<td>
								<label>
									<input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>>
									Start syncing WooCommerce orders to Google Sheets
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="woss_spreadsheet_url">Google Sheet URL</label></th>
							<td>
								<input class="regular-text code" type="url" id="woss_spreadsheet_url" name="spreadsheet_url" value="<?php echo esc_attr( $settings['spreadsheet_url'] ); ?>" placeholder="https://docs.google.com/spreadsheets/d/.../edit">
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="woss_sheet_tab">Sheet Tab Name</label></th>
							<td>
								<input class="regular-text" type="text" id="woss_sheet_tab" name="sheet_tab" value="<?php echo esc_attr( $settings['sheet_tab'] ); ?>" placeholder="Orders">
								<p class="description">The plugin will create this tab automatically if it does not exist yet.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="woss_sync_trigger">Sync Trigger</label></th>
							<td>
								<select id="woss_sync_trigger" name="sync_trigger">
									<option value="paid_only" <?php selected( $settings['sync_trigger'], 'paid_only' ); ?>>Paid orders only</option>
									<option value="order_created_and_paid" <?php selected( $settings['sync_trigger'], 'order_created_and_paid' ); ?>>On creation and again when paid</option>
									<option value="selected_statuses" <?php selected( $settings['sync_trigger'], 'selected_statuses' ); ?>>Selected statuses</option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row">Selected Statuses</th>
							<td>
								<fieldset>
									<?php foreach ( $statuses as $status ) : ?>
										<label style="display:inline-block;min-width:140px;margin:0 18px 8px 0;">
											<input type="checkbox" name="selected_statuses[]" value="<?php echo esc_attr( $status ); ?>" <?php checked( in_array( $status, $settings['selected_statuses'], true ) ); ?>>
											<?php echo esc_html( ucwords( str_replace( '-', ' ', $status ) ) ); ?>
										</label>
									<?php endforeach; ?>
								</fieldset>
								<p class="description">These are only used when the trigger is set to selected statuses.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="woss_service_account_json">Service Account JSON</label></th>
							<td>
								<textarea id="woss_service_account_json" name="service_account_json" rows="12" class="large-text code" <?php disabled( $using_constant ); ?>><?php echo esc_textarea( $using_constant ? '' : $settings['service_account_json'] ); ?></textarea>
								<?php if ( $using_constant ) : ?>
									<p class="description">This site is using the <code>WOSS_SERVICE_ACCOUNT_JSON</code> constant, so the textarea is locked.</p>
								<?php else : ?>
									<p class="description">Paste the full Google service account key JSON here.</p>
								<?php endif; ?>
								<?php if ( $service_email ) : ?>
									<p class="description">Share the spreadsheet with <code><?php echo esc_html( $service_email ); ?></code> as an editor.</p>
								<?php endif; ?>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<hr>

			<h2>Tools</h2>
			<p>Use these actions to verify access, retry a single order, or backfill older paid orders.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:16px;">
				<?php wp_nonce_field( 'woss_test_connection' ); ?>
				<input type="hidden" name="action" value="woss_test_connection">
				<?php submit_button( 'Test Connection', 'secondary', 'submit', false ); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:16px;">
				<?php wp_nonce_field( 'woss_sync_order' ); ?>
				<input type="hidden" name="action" value="woss_sync_order">
				<label for="woss_order_id"><strong>Sync Order ID</strong></label>
				<input type="number" min="1" id="woss_order_id" name="order_id" required style="margin:0 8px;">
				<?php submit_button( 'Sync Now', 'secondary', 'submit', false ); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'woss_backfill' ); ?>
				<input type="hidden" name="action" value="woss_backfill">
				<label for="woss_backfill_limit"><strong>Backfill Recent Orders</strong></label>
				<input type="number" min="1" max="250" id="woss_backfill_limit" name="limit" value="25" required style="margin:0 8px;">
				<?php submit_button( 'Queue Backfill', 'secondary', 'submit', false ); ?>
			</form>

			<hr>

			<h2>Recent Sync Log</h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th>Time</th>
						<th>Order</th>
						<th>Status</th>
						<th>Reason</th>
						<th>Row</th>
						<th>Message</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $logs ) ) : ?>
						<tr><td colspan="6">No sync activity yet.</td></tr>
					<?php else : ?>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td><?php echo esc_html( $log->created_at ); ?></td>
								<td>
									<?php if ( $log->order_id ) : ?>
										<a href="<?php echo esc_url( admin_url( 'post.php?post=' . absint( $log->order_id ) . '&action=edit' ) ); ?>">#<?php echo esc_html( $log->order_id ); ?></a>
									<?php else : ?>
										—
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $log->sync_status ); ?></td>
								<td><?php echo esc_html( $log->reason ); ?></td>
								<td><?php echo ! empty( $log->sheet_row ) ? esc_html( $log->sheet_row ) : '—'; ?></td>
								<td><?php echo esc_html( $log->message ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_save_settings() {
		self::assert_admin_request( 'woss_save_settings' );

		$current       = WOSS_Plugin::get_settings();
		$sync_trigger  = sanitize_key( wp_unslash( $_POST['sync_trigger'] ?? 'paid_only' ) );
		$allowed_syncs = [ 'paid_only', 'order_created_and_paid', 'selected_statuses' ];
		$sheet_url     = trim( (string) wp_unslash( $_POST['spreadsheet_url'] ?? '' ) );

		if ( '' !== $sheet_url && '' === WOSS_Plugin::extract_spreadsheet_id( $sheet_url ) ) {
			WOSS_Plugin::set_admin_notice( 'The Google Sheet URL does not look valid.', 'error' );
			self::redirect_to_settings();
		}

		$settings = [
			'enabled'              => empty( $_POST['enabled'] ) ? 0 : 1,
			'spreadsheet_url'      => esc_url_raw( $sheet_url ),
			'sheet_tab'            => sanitize_text_field( wp_unslash( $_POST['sheet_tab'] ?? 'Orders' ) ),
			'sync_trigger'         => in_array( $sync_trigger, $allowed_syncs, true ) ? $sync_trigger : 'paid_only',
			'selected_statuses'    => array_values(
				array_intersect(
					array_map( 'sanitize_key', (array) wp_unslash( $_POST['selected_statuses'] ?? [] ) ),
					WOSS_Plugin::get_allowed_statuses()
				)
			),
			'service_account_json' => $current['service_account_json'],
		];

		if ( empty( $settings['selected_statuses'] ) ) {
			$settings['selected_statuses'] = [ 'processing', 'completed' ];
		}

		if ( '' === $settings['sheet_tab'] ) {
			$settings['sheet_tab'] = 'Orders';
		}

		if ( ! ( defined( 'WOSS_SERVICE_ACCOUNT_JSON' ) && WOSS_SERVICE_ACCOUNT_JSON ) && ! ( defined( 'QTOSS_SERVICE_ACCOUNT_JSON' ) && QTOSS_SERVICE_ACCOUNT_JSON ) ) {
			$json = trim( (string) wp_unslash( $_POST['service_account_json'] ?? '' ) );

			if ( '' !== $json ) {
				$decoded = json_decode( $json, true );

				if ( ! is_array( $decoded ) || empty( $decoded['client_email'] ) || empty( $decoded['private_key'] ) ) {
					WOSS_Plugin::set_admin_notice( 'Service account JSON must be valid and include client_email plus private_key.', 'error' );
					self::redirect_to_settings();
				}

				$settings['service_account_json'] = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES );
			} else {
				$settings['service_account_json'] = '';
			}
		}

		update_option( WOSS_Plugin::OPTION_NAME, $settings, false );
		WOSS_Plugin::set_admin_notice( 'Google Sheets sync settings saved.', 'success' );
		self::redirect_to_settings();
	}

	public static function handle_test_connection() {
		self::assert_admin_request( 'woss_test_connection' );

		try {
			$settings = WOSS_Plugin::get_settings();
			$client   = new WOSS_Google_Sheets_Client( $settings );
			$result   = $client->test_connection( $settings['sheet_tab'] );
			$message  = 'Connected to "' . $result['title'] . '".';

			if ( ! empty( $result['sheet_tab'] ) && ! $result['sheet_exists'] ) {
				$message .= ' The "' . $result['sheet_tab'] . '" tab does not exist yet, but it will be created on first sync.';
			}

			WOSS_Plugin::set_admin_notice( $message, 'success' );
		} catch ( Throwable $error ) {
			WOSS_Plugin::set_admin_notice( $error->getMessage(), 'error' );
		}

		self::redirect_to_settings();
	}

	public static function handle_sync_order() {
		self::assert_admin_request( 'woss_sync_order' );

		$order_id = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );

		if ( ! $order_id ) {
			WOSS_Plugin::set_admin_notice( 'Provide a valid order ID to sync.', 'error' );
			self::redirect_to_settings();
		}

		$exporter = new WOSS_Order_Exporter( WOSS_Plugin::get_settings() );
		$result   = $exporter->sync_order(
			$order_id,
			[
				'force'  => true,
				'reason' => 'manual_admin',
			]
		);

		WOSS_Plugin::set_admin_notice(
			'success' === $result['status']
				? 'Order #' . $order_id . ' synced successfully.'
				: 'Order #' . $order_id . ' failed to sync: ' . $result['message'],
			'success' === $result['status'] ? 'success' : 'error'
		);

		self::redirect_to_settings();
	}

	public static function handle_backfill() {
		self::assert_admin_request( 'woss_backfill' );

		$limit    = absint( wp_unslash( $_POST['limit'] ?? 25 ) );
		$exporter = new WOSS_Order_Exporter( WOSS_Plugin::get_settings() );
		$count    = $exporter->queue_backfill( $limit );

		WOSS_Plugin::set_admin_notice( 'Queued ' . $count . ' order sync job(s) for backfill.', 'success' );
		self::redirect_to_settings();
	}

	protected static function assert_admin_request( $nonce_action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'You do not have permission to manage this integration.' );
		}

		check_admin_referer( $nonce_action );
	}

	protected static function redirect_to_settings() {
		wp_safe_redirect( admin_url( 'admin.php?page=wc-order-sheet-sync' ) );
		exit;
	}
}
