<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WOSS_CLI {
	protected $smoke_state = [];

	public static function register() {
		$command = new self();

		WP_CLI::add_command( 'wc-order-sheet-sync test-connection', [ $command, 'test_connection' ] );
		WP_CLI::add_command( 'wc-order-sheet-sync sync-order', [ $command, 'sync_order' ] );
		WP_CLI::add_command( 'wc-order-sheet-sync backfill', [ $command, 'backfill' ] );
		WP_CLI::add_command( 'wc-order-sheet-sync smoke-test', [ $command, 'smoke_test' ] );
	}

	public function test_connection( $args, $assoc_args ) {
		unset( $args, $assoc_args );

		$settings = WOSS_Plugin::get_settings();
		$client   = new WOSS_Google_Sheets_Client( $settings );
		$result   = $client->test_connection( $settings['sheet_tab'] );

		WP_CLI::success(
			sprintf(
				'Connected to "%s". Available tabs: %s',
				$result['title'],
				implode( ', ', $result['sheet_names'] )
			)
		);
	}

	public function sync_order( $args, $assoc_args ) {
		$order_id = absint( $args[0] ?? 0 );

		if ( ! $order_id ) {
			WP_CLI::error( 'Provide an order ID: wp wc-order-sheet-sync sync-order <order-id> [--force]' );
		}

		$exporter = new WOSS_Order_Exporter( WOSS_Plugin::get_settings() );
		$result   = $exporter->sync_order(
			$order_id,
			[
				'force'  => ! empty( $assoc_args['force'] ),
				'reason' => 'manual_cli',
				'throw'  => true,
			]
		);

		WP_CLI::success( wp_json_encode( $result ) );
	}

	public function backfill( $args, $assoc_args ) {
		unset( $args );

		$limit    = absint( $assoc_args['limit'] ?? 25 );
		$exporter = new WOSS_Order_Exporter( WOSS_Plugin::get_settings() );
		$count    = $exporter->queue_backfill( $limit );

		WP_CLI::success( 'Queued ' . $count . ' order sync job(s).' );
	}

	public function smoke_test( $args, $assoc_args ) {
		unset( $args, $assoc_args );

		if ( ! class_exists( 'WooCommerce' ) ) {
			WP_CLI::error( 'WooCommerce must be active to run the smoke test.' );
		}

		$previous_settings = WOSS_Plugin::get_settings();
		$order_id          = 0;
		$product_id        = 0;
		$event_id          = 0;
		$this->smoke_state = [
			'title' => 'Order Sheet Sync Smoke Test',
			'tabs'  => [],
		];

		$private_key = $this->generate_private_key();

		$test_settings = [
			'enabled'              => 0,
			'spreadsheet_url'      => 'https://docs.google.com/spreadsheets/d/woss-smoke-sheet/edit#gid=0',
			'sheet_tab'            => 'Orders',
			'sync_trigger'         => 'paid_only',
			'selected_statuses'    => [ 'processing', 'completed' ],
			'service_account_json' => wp_json_encode(
				[
					'type'           => 'service_account',
					'project_id'     => 'woss-smoke-project',
					'private_key_id' => 'smoke-key',
					'private_key'    => $private_key,
					'client_email'   => 'woss-smoke@example.iam.gserviceaccount.com',
					'token_uri'      => 'https://oauth2.googleapis.com/token',
				],
				JSON_UNESCAPED_SLASHES
			),
		];

		update_option( WOSS_Plugin::OPTION_NAME, $test_settings, false );
		add_filter( 'pre_http_request', [ $this, 'intercept_google_requests' ], 10, 3 );

		try {
			$product    = new WC_Product_Simple();
			$product->set_name( 'Smoke Test Ticket' );
			$product->set_regular_price( '1500' );
			$product->set_status( 'publish' );
			$product_id = $product->save();

			$event_id = wp_insert_post(
				[
					'post_type'   => 'qt_event',
					'post_status' => 'publish',
					'post_title'  => 'Smoke Test Event',
				]
			);

			update_post_meta( $event_id, 'qt_event_wc_product_id', $product_id );
			update_post_meta( $event_id, 'qt_event_date', '2026-08-12' );
			update_post_meta( $event_id, 'qt_event_venue', 'Smoke Test Venue' );
			update_post_meta( $event_id, 'qt_event_venue_short', 'Smoke Venue' );

			$order = wc_create_order();
			$order->add_product( wc_get_product( $product_id ), 2 );
			$order->set_address(
				[
					'first_name' => 'Smoke',
					'last_name'  => 'Tester',
					'email'      => 'smoke@example.com',
					'phone'      => '+254700000001',
					'city'       => 'Nairobi',
					'country'    => 'KE',
				],
				'billing'
			);
			$order->set_payment_method( 'cod' );
			$order->set_payment_method_title( 'Cash on Delivery' );
			$order->calculate_totals();
			$order->payment_complete( 'smoke-txn-1' );
			$order_id = $order->get_id();

			$test_settings['enabled'] = 1;
			update_option( WOSS_Plugin::OPTION_NAME, $test_settings, false );

			$first = WOSS_Plugin::process_scheduled_sync( $order_id, 'smoke_first', 1 );

			if ( 'success' !== $first['status'] || 'appended' !== $first['operation'] ) {
				throw new RuntimeException( 'First sync did not append a new row as expected. Result: ' . wp_json_encode( $first ) );
			}

			if ( 1 !== count( $this->smoke_state['tabs']['Orders']['rows'] ) ) {
				throw new RuntimeException( 'The smoke test expected exactly one synced data row after the first sync.' );
			}

			$order->set_billing_phone( '+254700000099' );
			$order->set_status( 'completed' );
			$order->save();

			$second = WOSS_Plugin::process_scheduled_sync( $order_id, 'smoke_second', 0 );

			if ( 'success' !== $second['status'] || 'updated' !== $second['operation'] ) {
				throw new RuntimeException( 'Second sync did not update the existing row as expected. Result: ' . wp_json_encode( $second ) );
			}

			if ( 1 !== count( $this->smoke_state['tabs']['Orders']['rows'] ) ) {
				throw new RuntimeException( 'The smoke test expected the second sync to update in place, not append a duplicate row.' );
			}

			$third = WOSS_Plugin::process_scheduled_sync( $order_id, 'smoke_third', 0 );

			if ( 'skipped' !== $third['status'] ) {
				throw new RuntimeException( 'Third sync should have been skipped because nothing changed.' );
			}

			$final_row = reset( $this->smoke_state['tabs']['Orders']['rows'] );

			if ( false === strpos( (string) $final_row[18], 'Smoke Test Event' ) ) {
				throw new RuntimeException( 'The synced row did not include the linked event name.' );
			}

			if ( '+254700000099' !== (string) $final_row[11] ) {
				throw new RuntimeException( 'The updated billing phone was not written back to the sheet row.' );
			}

			WP_CLI::success( 'Smoke test passed: append, update, dedupe, and event enrichment all behaved correctly.' );
		} finally {
			remove_filter( 'pre_http_request', [ $this, 'intercept_google_requests' ], 10 );
			update_option( WOSS_Plugin::OPTION_NAME, $previous_settings, false );

			if ( $order_id ) {
				wp_delete_post( $order_id, true );
			}

			if ( $event_id ) {
				wp_delete_post( $event_id, true );
			}

			if ( $product_id ) {
				wp_delete_post( $product_id, true );
			}
		}
	}

	public function intercept_google_requests( $preempt, $args, $url ) {
		unset( $preempt );

		if ( str_starts_with( $url, 'https://oauth2.googleapis.com/token' ) ) {
			return $this->mock_response(
				[
					'access_token' => 'smoke-access-token',
					'expires_in'   => 3600,
					'token_type'   => 'Bearer',
				]
			);
		}

		if ( ! str_starts_with( $url, 'https://sheets.googleapis.com/v4/spreadsheets/woss-smoke-sheet' ) ) {
			return null;
		}

		$path  = wp_parse_url( $url, PHP_URL_PATH ) ?: '';
		$query = [];
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		if ( str_ends_with( $path, '/woss-smoke-sheet' ) ) {
			$sheets = [];

			foreach ( $this->smoke_state['tabs'] as $title => $tab ) {
				unset( $tab );
				$sheets[] = [
					'properties' => [
						'title' => $title,
					],
				];
			}

			return $this->mock_response(
				[
					'properties' => [
						'title' => $this->smoke_state['title'],
					],
					'sheets'     => $sheets,
				]
			);
		}

		if ( str_ends_with( $path, ':batchUpdate' ) ) {
			$body  = json_decode( (string) ( $args['body'] ?? '' ), true );
			$title = $body['requests'][0]['addSheet']['properties']['title'] ?? '';

			if ( '' !== $title && empty( $this->smoke_state['tabs'][ $title ] ) ) {
				$this->smoke_state['tabs'][ $title ] = [
					'headers' => [],
					'rows'    => [],
				];
			}

			return $this->mock_response( [ 'replies' => [] ] );
		}

		if ( false !== strpos( $path, '/values/' ) ) {
			$range = rawurldecode( substr( $path, strpos( $path, '/values/' ) + 8 ) );
			return $this->handle_values_request( $range, $args, $query );
		}

		return null;
	}

	protected function handle_values_request( $range, $args, $query ) {
		$range = preg_replace( '/:append$/', '', $range );
		$tab   = '';
		$cells = '';

		if ( preg_match( "/'([^']+)'!(.+)$/", $range, $matches ) ) {
			$tab   = str_replace( "''", "'", $matches[1] );
			$cells = $matches[2];
		}

		if ( '' === $tab ) {
			return null;
		}

		if ( empty( $this->smoke_state['tabs'][ $tab ] ) ) {
			$this->smoke_state['tabs'][ $tab ] = [
				'headers' => [],
				'rows'    => [],
			];
		}

		$method = strtoupper( $args['method'] ?? 'GET' );
		$body   = json_decode( (string) ( $args['body'] ?? '' ), true );

		if ( 'GET' === $method && '1:1' === $cells ) {
			return $this->mock_response(
				[
					'values' => empty( $this->smoke_state['tabs'][ $tab ]['headers'] )
						? []
						: [ $this->smoke_state['tabs'][ $tab ]['headers'] ],
				]
			);
		}

		if ( 'PUT' === $method && '1:1' === $cells ) {
			$this->smoke_state['tabs'][ $tab ]['headers'] = (array) ( $body['values'][0] ?? [] );
			return $this->mock_response( [ 'updatedRange' => "'" . $tab . "'!1:1" ] );
		}

		if ( 'GET' === $method && 'A:A' === $cells ) {
			$rows = [];

			if ( ! empty( $this->smoke_state['tabs'][ $tab ]['headers'] ) ) {
				$rows[] = [ $this->smoke_state['tabs'][ $tab ]['headers'][0] ?? 'Order ID' ];
			}

			foreach ( $this->smoke_state['tabs'][ $tab ]['rows'] as $row ) {
				$rows[] = [ (string) ( $row[0] ?? '' ) ];
			}

			return $this->mock_response( [ 'values' => $rows ] );
		}

		if ( 'POST' === $method && isset( $query['insertDataOption'] ) ) {
			$row = (array) ( $body['values'][0] ?? [] );
			$this->smoke_state['tabs'][ $tab ]['rows'][] = $row;
			$row_number = count( $this->smoke_state['tabs'][ $tab ]['rows'] ) + 1;

			return $this->mock_response(
				[
					'updates' => [
						'updatedRange' => "'" . $tab . "'!A" . $row_number . ':X' . $row_number,
					],
				]
			);
		}

		if ( 'PUT' === $method && preg_match( '/A(\d+):[A-Z]+\d+$/', $cells, $matches ) ) {
			$row_index = max( 0, absint( $matches[1] ) - 2 );
			$this->smoke_state['tabs'][ $tab ]['rows'][ $row_index ] = (array) ( $body['values'][0] ?? [] );
			return $this->mock_response( [ 'updatedRange' => "'" . $tab . "'!" . $cells ] );
		}

		return null;
	}

	protected function mock_response( array $payload, $code = 200 ) {
		return [
			'headers'  => [],
			'body'     => wp_json_encode( $payload ),
			'response' => [
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	protected function generate_private_key() {
		$key = openssl_pkey_new(
			[
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			]
		);

		if ( ! $key ) {
			throw new RuntimeException( 'Unable to generate a smoke-test RSA key.' );
		}

		$private_key = '';
		openssl_pkey_export( $key, $private_key );
		openssl_pkey_free( $key );

		return $private_key;
	}
}
