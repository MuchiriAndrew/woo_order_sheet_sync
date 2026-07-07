<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WOSS_Order_Exporter {
	protected $settings = [];

	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	public static function get_headers() {
		return [
			'Order ID',
			'Order Number',
			'Status',
			'Payment State',
			'Order Date',
			'Paid Date',
			'Currency',
			'Total',
			'Payment Method',
			'Customer Name',
			'Customer Email',
			'Customer Phone',
			'Billing Country',
			'Billing City',
			'Line Items',
			'Item Count',
			'Product IDs',
			'Event IDs',
			'Event Names',
			'Event Dates',
			'Event Venues',
			'Order Key',
			'Order Admin URL',
			'Synced At',
		];
	}

	public function sync_order( $order_id, array $args = [] ) {
		$args = wp_parse_args(
			$args,
			[
				'reason' => 'manual',
				'force'  => false,
				'throw'  => false,
			]
		);

		try {
			if ( ! $args['force'] && empty( $this->settings['enabled'] ) ) {
				throw new RuntimeException( 'Order sync is disabled.' );
			}

			$order = wc_get_order( $order_id );

			if ( ! $order instanceof WC_Order ) {
				throw new RuntimeException( 'Order not found.' );
			}

			$payload = $this->build_order_payload( $order );
			$hash    = hash( 'sha256', wp_json_encode( $payload['fingerprint'] ) );
			$last    = $this->get_last_synced_hash( $order );

			if ( ! $args['force'] && '' !== $last && hash_equals( $last, $hash ) ) {
				WOSS_Plugin::log(
					$order->get_id(),
					'skipped',
					'No order changes detected since the last successful sync.',
					[
						'reason'       => $args['reason'],
						'payload_hash' => $hash,
						'row_number'   => $this->get_last_synced_row( $order ),
					]
				);

				return [
					'status'     => 'skipped',
					'message'    => 'No order changes detected since the last successful sync.',
					'row_number' => $this->get_last_synced_row( $order ),
					'operation'  => 'skipped',
				];
			}

			$client = new WOSS_Google_Sheets_Client( $this->settings );
			$result = $client->upsert_order_row(
				$this->settings['sheet_tab'],
				self::get_headers(),
				$payload['row'],
				$order->get_id()
			);

			$order->update_meta_data( '_woss_last_synced_hash', $hash );
			$order->update_meta_data( '_woss_last_synced_at', current_time( 'mysql' ) );
			$order->update_meta_data( '_woss_last_synced_row', absint( $result['row_number'] ) );
			$order->delete_meta_data( '_woss_last_sync_error' );
			$this->clear_legacy_sync_meta( $order );
			$order->save();

			WOSS_Plugin::log(
				$order->get_id(),
				'success',
				ucfirst( $result['operation'] ) . ' order row in Google Sheets.',
				[
					'reason'       => $args['reason'],
					'payload_hash' => $hash,
					'row_number'   => absint( $result['row_number'] ),
				]
			);

			return [
				'status'     => 'success',
				'message'    => ucfirst( $result['operation'] ) . ' order row in Google Sheets.',
				'row_number' => absint( $result['row_number'] ),
				'operation'  => $result['operation'],
				'payload'    => $payload,
			];
		} catch ( Throwable $error ) {
			$order = wc_get_order( $order_id );

			if ( $order instanceof WC_Order ) {
				$order->update_meta_data( '_woss_last_sync_error', $error->getMessage() );
				$order->save();
			}

			WOSS_Plugin::log(
				$order_id,
				'error',
				$error->getMessage(),
				[
					'reason' => $args['reason'],
				]
			);

			if ( ! empty( $args['throw'] ) ) {
				throw $error;
			}

			return [
				'status'  => 'error',
				'message' => $error->getMessage(),
			];
		}
	}

	public function queue_backfill( $limit = 25 ) {
		$limit = max( 1, min( 250, absint( $limit ) ) );
		$ids   = wc_get_orders(
			[
				'limit'   => $limit,
				'return'  => 'ids',
				'orderby' => 'date',
				'order'   => 'DESC',
				'status'  => $this->get_backfill_statuses(),
			]
		);

		foreach ( $ids as $order_id ) {
			WOSS_Plugin::schedule_order_sync( $order_id, 'backfill', false );
		}

		return count( $ids );
	}

	protected function get_backfill_statuses() {
		if ( 'selected_statuses' === $this->settings['sync_trigger'] ) {
			return $this->settings['selected_statuses'];
		}

		return [ 'processing', 'completed' ];
	}

	protected function build_order_payload( WC_Order $order ) {
		$product_ids    = [];
		$item_labels    = [];
		$total_items    = 0;
		$items          = $order->get_items( 'line_item' );

		foreach ( $items as $item ) {
			$product_id    = $item->get_product_id();
			$quantity      = (int) $item->get_quantity();
			$product_ids[] = $product_id;
			$total_items  += $quantity;
			$item_labels[] = sprintf( '%s x%d', $item->get_name(), $quantity );
		}

		$product_ids     = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		$events          = $this->find_related_events( $product_ids );
		$event_ids       = array_map( static fn( $event ) => (string) $event['id'], $events );
		$event_titles    = array_map( static fn( $event ) => $event['title'], $events );
		$event_dates     = array_map( static fn( $event ) => $event['date'], $events );
		$event_venues    = array_map( static fn( $event ) => $event['venue'], $events );
		$billing_name    = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$billing_country = $order->get_billing_country();

		if ( function_exists( 'WC' ) && WC()->countries ) {
			$billing_country = WC()->countries->countries[ $billing_country ] ?? $billing_country;
		}

		$fingerprint = [
			'order_id'        => (string) $order->get_id(),
			'order_number'    => (string) $order->get_order_number(),
			'status'          => (string) $order->get_status(),
			'payment_state'   => $order->is_paid() ? 'paid' : 'unpaid',
			'order_date'      => $this->format_datetime( $order->get_date_created() ),
			'paid_date'       => $this->format_datetime( $order->get_date_paid() ),
			'currency'        => (string) $order->get_currency(),
			'total'           => (string) $order->get_total(),
			'payment_method'  => (string) $order->get_payment_method_title(),
			'customer_name'   => $billing_name,
			'customer_email'  => (string) $order->get_billing_email(),
			'customer_phone'  => (string) $order->get_billing_phone(),
			'billing_country' => (string) $billing_country,
			'billing_city'    => (string) $order->get_billing_city(),
			'line_items'      => implode( ' | ', $item_labels ),
			'item_count'      => (string) $total_items,
			'product_ids'     => implode( ', ', $product_ids ),
			'event_ids'       => implode( ', ', $event_ids ),
			'event_names'     => implode( ' | ', $event_titles ),
			'event_dates'     => implode( ' | ', $event_dates ),
			'event_venues'    => implode( ' | ', $event_venues ),
			'order_key'       => (string) $order->get_order_key(),
			'admin_url'       => admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' ),
		];

		$row = array_values(
			array_merge(
				$fingerprint,
				[
					'synced_at' => current_time( 'mysql' ),
				]
			)
		);

		return [
			'row'         => $row,
			'fingerprint' => $fingerprint,
			'events'      => $events,
		];
	}

	protected function find_related_events( array $product_ids ) {
		if ( empty( $product_ids ) ) {
			return [];
		}

		$event_ids = get_posts(
			[
				'post_type'              => 'qt_event',
				'post_status'            => [ 'publish', 'future', 'draft', 'pending', 'private' ],
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		$events = [];

		foreach ( $event_ids as $event_id ) {
			$linked_product_id = absint( get_post_meta( $event_id, 'qt_event_wc_product_id', true ) );

			if ( ! $linked_product_id && function_exists( 'qt_get_event_ticket_target' ) ) {
				$linked_target     = qt_get_event_ticket_target( $event_id );
				$linked_product_id = absint( $linked_target['product_id'] ?? 0 );
			}

			if ( ! $linked_product_id || ! in_array( $linked_product_id, $product_ids, true ) ) {
				continue;
			}

			$events[] = [
				'id'    => $event_id,
				'title' => get_the_title( $event_id ),
				'date'  => (string) get_post_meta( $event_id, 'qt_event_date', true ),
				'venue' => (string) ( get_post_meta( $event_id, 'qt_event_venue_short', true ) ?: get_post_meta( $event_id, 'qt_event_venue', true ) ),
			];
		}

		return $events;
	}

	protected function format_datetime( $datetime ) {
		if ( ! $datetime ) {
			return '';
		}

		if ( is_a( $datetime, 'WC_DateTime' ) ) {
			return $datetime->date_i18n( 'Y-m-d H:i:s' );
		}

		if ( is_a( $datetime, 'DateTimeInterface' ) ) {
			return wp_date( 'Y-m-d H:i:s', $datetime->getTimestamp() );
		}

		return '';
	}

	protected function get_last_synced_hash( WC_Order $order ) {
		$hash = (string) $order->get_meta( '_woss_last_synced_hash', true );

		if ( '' === $hash ) {
			$hash = (string) $order->get_meta( '_qtoss_last_synced_hash', true );
		}

		return $hash;
	}

	protected function get_last_synced_row( WC_Order $order ) {
		$row = absint( $order->get_meta( '_woss_last_synced_row', true ) );

		if ( ! $row ) {
			$row = absint( $order->get_meta( '_qtoss_last_synced_row', true ) );
		}

		return $row;
	}

	protected function clear_legacy_sync_meta( WC_Order $order ) {
		$order->delete_meta_data( '_qtoss_last_synced_hash' );
		$order->delete_meta_data( '_qtoss_last_synced_at' );
		$order->delete_meta_data( '_qtoss_last_synced_row' );
		$order->delete_meta_data( '_qtoss_last_sync_error' );
	}
}
