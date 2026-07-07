<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WOSS_Google_Sheets_Client {
	protected $settings = [];
	protected $service_account = [];
	protected $spreadsheet_id = '';

	public function __construct( array $settings ) {
		$this->settings       = $settings;
		$this->spreadsheet_id = WOSS_Plugin::extract_spreadsheet_id( $settings['spreadsheet_url'] ?? '' );

		if ( '' === $this->spreadsheet_id ) {
			throw new RuntimeException( 'The Google Sheet URL is missing or invalid.' );
		}

		$this->service_account = $this->parse_service_account_json( WOSS_Plugin::get_service_account_json() );
	}

	public function test_connection( $sheet_tab = '' ) {
		$metadata = $this->get_spreadsheet_metadata();
		$tabs     = [];

		foreach ( (array) ( $metadata['sheets'] ?? [] ) as $sheet ) {
			$title = $sheet['properties']['title'] ?? '';

			if ( '' !== $title ) {
				$tabs[] = $title;
			}
		}

		return [
			'title'        => $metadata['properties']['title'] ?? '',
			'sheet_tab'    => (string) $sheet_tab,
			'sheet_names'  => $tabs,
			'sheet_exists' => '' === $sheet_tab ? true : in_array( $sheet_tab, $tabs, true ),
		];
	}

	public function get_spreadsheet_metadata() {
		return $this->request(
			'GET',
			'',
			[
				'query' => [
					'fields' => 'properties.title,sheets.properties.title',
				],
			]
		);
	}

	public function ensure_sheet_tab( $sheet_tab ) {
		$sheet_tab = trim( (string) $sheet_tab );
		$metadata  = $this->get_spreadsheet_metadata();

		foreach ( (array) ( $metadata['sheets'] ?? [] ) as $sheet ) {
			if ( $sheet_tab === ( $sheet['properties']['title'] ?? '' ) ) {
				return;
			}
		}

		$this->request(
			'POST',
			':batchUpdate',
			[
				'body' => [
					'requests' => [
						[
							'addSheet' => [
								'properties' => [
									'title' => $sheet_tab,
								],
							],
						],
					],
				],
			]
		);
	}

	public function ensure_headers( $sheet_tab, array $headers ) {
		$range    = $this->build_range( $sheet_tab, '1:1' );
		$response = $this->request( 'GET', '/values/' . rawurlencode( $range ) );
		$current  = $response['values'][0] ?? [];

		if ( $current === $headers ) {
			return;
		}

		$this->request(
			'PUT',
			'/values/' . rawurlencode( $range ),
			[
				'query' => [
					'valueInputOption' => 'RAW',
				],
				'body'  => [
					'values' => [ array_values( $headers ) ],
				],
			]
		);
	}

	public function upsert_order_row( $sheet_tab, array $headers, array $row_values, $order_id ) {
		$this->ensure_sheet_tab( $sheet_tab );
		$this->ensure_headers( $sheet_tab, $headers );

		$row_number = $this->find_order_row( $sheet_tab, $order_id );
		$last_col   = $this->column_letter( count( $headers ) );

		if ( $row_number > 0 ) {
			$range = $this->build_range( $sheet_tab, 'A' . $row_number . ':' . $last_col . $row_number );

			$this->request(
				'PUT',
				'/values/' . rawurlencode( $range ),
				[
					'query' => [
						'valueInputOption' => 'USER_ENTERED',
					],
					'body'  => [
						'values' => [ array_values( $row_values ) ],
					],
				]
			);

			return [
				'row_number' => $row_number,
				'operation'  => 'updated',
			];
		}

		$append_range = $this->build_range( $sheet_tab, 'A:' . $last_col );
		$response     = $this->request(
			'POST',
			'/values/' . rawurlencode( $append_range ) . ':append',
			[
				'query' => [
					'valueInputOption'        => 'USER_ENTERED',
					'insertDataOption'        => 'INSERT_ROWS',
					'includeValuesInResponse' => 'false',
				],
				'body'  => [
					'values' => [ array_values( $row_values ) ],
				],
			]
		);

		$updated_range = (string) ( $response['updates']['updatedRange'] ?? '' );
		$row_number    = 0;

		if ( preg_match( '/![A-Z]+(\d+)(?::[A-Z]+\d+)?$/', $updated_range, $matches ) ) {
			$row_number = absint( $matches[1] );
		}

		return [
			'row_number' => $row_number,
			'operation'  => 'appended',
		];
	}

	protected function find_order_row( $sheet_tab, $order_id ) {
		$range    = $this->build_range( $sheet_tab, 'A:A' );
		$response = $this->request( 'GET', '/values/' . rawurlencode( $range ) );
		$rows     = (array) ( $response['values'] ?? [] );

		foreach ( $rows as $index => $row ) {
			if ( 0 === $index ) {
				continue;
			}

			if ( (string) $order_id === (string) ( $row[0] ?? '' ) ) {
				return $index + 1;
			}
		}

		return 0;
	}

	protected function parse_service_account_json( $json ) {
		$json = trim( (string) $json );

		if ( '' === $json ) {
			throw new RuntimeException( 'Service account JSON is missing. Paste it in plugin settings or define WOSS_SERVICE_ACCOUNT_JSON.' );
		}

		$decoded = json_decode( $json, true );

		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( 'Service account JSON is invalid.' );
		}

		foreach ( [ 'client_email', 'private_key' ] as $required_key ) {
			if ( empty( $decoded[ $required_key ] ) ) {
				throw new RuntimeException( 'Service account JSON must include ' . $required_key . '.' );
			}
		}

		$decoded['token_uri'] = ! empty( $decoded['token_uri'] ) ? (string) $decoded['token_uri'] : 'https://oauth2.googleapis.com/token';
		return $decoded;
	}

	protected function get_access_token() {
		$cache_key = 'woss_token_' . md5( $this->service_account['client_email'] . '|' . $this->spreadsheet_id );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) && ! empty( $cached['access_token'] ) ) {
			return (string) $cached['access_token'];
		}

		$assertion = $this->build_signed_jwt();
		$response  = wp_remote_post(
			$this->service_account['token_uri'],
			[
				'timeout' => 20,
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded',
				],
				'body'    => [
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( $response->get_error_message() );
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$decoded = '' !== $body ? json_decode( $body, true ) : [];

		if ( $code < 200 || $code >= 300 || empty( $decoded['access_token'] ) ) {
			$message = is_array( $decoded ) && ! empty( $decoded['error_description'] )
				? $decoded['error_description']
				: 'Failed to fetch a Google access token.';

			throw new RuntimeException( $message );
		}

		$expires_in = max( 60, (int) ( $decoded['expires_in'] ?? HOUR_IN_SECONDS ) - 60 );

		set_transient(
			$cache_key,
			[
				'access_token' => $decoded['access_token'],
			],
			$expires_in
		);

		return (string) $decoded['access_token'];
	}

	protected function build_signed_jwt() {
		$issued_at = time();
		$expires   = $issued_at + HOUR_IN_SECONDS;
		$token_uri = $this->service_account['token_uri'];
		$scope     = 'https://www.googleapis.com/auth/spreadsheets';

		$header  = $this->base64url_encode( wp_json_encode( [ 'alg' => 'RS256', 'typ' => 'JWT' ] ) );
		$payload = $this->base64url_encode(
			wp_json_encode(
				[
					'iss'   => $this->service_account['client_email'],
					'scope' => $scope,
					'aud'   => $token_uri,
					'iat'   => $issued_at,
					'exp'   => $expires,
				]
			)
		);

		$unsigned_token = $header . '.' . $payload;
		$private_key    = openssl_pkey_get_private( $this->service_account['private_key'] );

		if ( ! $private_key ) {
			throw new RuntimeException( 'The service account private key is invalid.' );
		}

		$signature = '';
		$signed    = openssl_sign( $unsigned_token, $signature, $private_key, OPENSSL_ALGO_SHA256 );
		openssl_pkey_free( $private_key );

		if ( ! $signed ) {
			throw new RuntimeException( 'Failed to sign the Google JWT.' );
		}

		return $unsigned_token . '.' . $this->base64url_encode( $signature );
	}

	protected function request( $method, $path, array $args = [] ) {
		$url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $this->spreadsheet_id ) . $path;

		if ( ! empty( $args['query'] ) ) {
			$url = add_query_arg( $args['query'], $url );
		}

		$request_args = [
			'method'  => strtoupper( $method ),
			'timeout' => 20,
			'headers' => [
				'Authorization' => 'Bearer ' . $this->get_access_token(),
				'Content-Type'  => 'application/json; charset=utf-8',
			],
		];

		if ( array_key_exists( 'body', $args ) ) {
			$request_args['body'] = wp_json_encode( $args['body'] );
		}

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( $response->get_error_message() );
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$decoded = '' !== $body ? json_decode( $body, true ) : [];

		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $decoded ) && ! empty( $decoded['error']['message'] )
				? $decoded['error']['message']
				: 'Google Sheets API request failed with HTTP ' . $code . '.';

			throw new RuntimeException( $message );
		}

		return is_array( $decoded ) ? $decoded : [];
	}

	protected function build_range( $sheet_tab, $range ) {
		$sheet_tab = str_replace( "'", "''", trim( (string) $sheet_tab ) );
		return "'" . $sheet_tab . "'!" . $range;
	}

	protected function column_letter( $index ) {
		$index  = max( 1, (int) $index );
		$letter = '';

		while ( $index > 0 ) {
			$mod    = ( $index - 1 ) % 26;
			$letter = chr( 65 + $mod ) . $letter;
			$index  = (int) floor( ( $index - $mod ) / 26 );
		}

		return $letter;
	}

	protected function base64url_encode( $value ) {
		return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' );
	}
}
