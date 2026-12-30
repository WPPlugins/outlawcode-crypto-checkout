<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Webhook {

	const LOG_OPTION_KEY = 'cpay_uc_webhook_logs';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// Legacy WooCommerce `/wc-api/cpayment_webhook` compatibility bridge
		add_action( 'woocommerce_api_cpayment_webhook', array( __CLASS__, 'handle_legacy_wc_endpoint' ) );
	}

	public static function register_routes() {
		$route_args = array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'handle_rest_webhook' ),
			'permission_callback' => '__return_true', // Authenticated via HMAC-SHA256 signature header
		);

		register_rest_route( 'outlawcode-crypto/v1', '/webhook', $route_args );
		register_rest_route( 'cpayment/v1', '/webhook', $route_args );
	}

	public static function handle_legacy_wc_endpoint() {
		$raw_body   = (string) file_get_contents( 'php://input' );
		$sig_header = isset( $_SERVER['HTTP_X_CPAYMENT_SIGNATURE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CPAYMENT_SIGNATURE'] ) )
			: '';

		$result = self::process_raw_webhook( $raw_body, $sig_header );
		status_header( $result['status'] );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( $result['body'] );
		exit;
	}

	public static function handle_rest_webhook( WP_REST_Request $request ) {
		$raw_body   = (string) $request->get_body();
		$sig_header = sanitize_text_field( (string) $request->get_header( 'x_cpayment_signature' ) );
		if ( empty( $sig_header ) ) {
			$sig_header = sanitize_text_field( (string) $request->get_header( 'x-cpayment-signature' ) );
		}

		$result = self::process_raw_webhook( $raw_body, $sig_header );
		return new WP_REST_Response( $result['body'], $result['status'] );
	}

	/**
	 * Sanitizes flat scalar metadata key/value pairs from verified webhook JSON before passing to callbacks.
	 *
	 * @param mixed $raw_meta Raw metadata field from JSON payload.
	 * @return array
	 */
	public static function sanitize_webhook_metadata( $raw_meta ) {
		if ( ! is_array( $raw_meta ) ) {
			return array();
		}

		$clean = array();
		foreach ( $raw_meta as $key => $value ) {
			$clean_key = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $key );
			if ( '' === $clean_key ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$clean[ $clean_key ] = (bool) $value;
			} elseif ( is_int( $value ) ) {
				$clean[ $clean_key ] = intval( $value );
			} elseif ( is_float( $value ) ) {
				$clean[ $clean_key ] = (float) $value;
			} elseif ( is_scalar( $value ) ) {
				$clean[ $clean_key ] = sanitize_text_field( (string) $value );
			}
		}

		return $clean;
	}

	/**
	 * Sanitizes every expected field of the decoded webhook `data` object before dispatching to adapters or hooks.
	 *
	 * @param array $raw_data Decoded `data` array from verified JSON payload.
	 * @return array
	 */
	public static function sanitize_webhook_data( array $raw_data ) {
		$clean_meta = isset( $raw_data['metadata'] ) ? self::sanitize_webhook_metadata( $raw_data['metadata'] ) : array();

		return array(
			'invoiceId'       => isset( $raw_data['invoiceId'] ) ? sanitize_text_field( (string) $raw_data['invoiceId'] ) : '',
			'externalOrderId' => isset( $raw_data['externalOrderId'] ) ? sanitize_text_field( (string) $raw_data['externalOrderId'] ) : '',
			'status'          => isset( $raw_data['status'] ) ? sanitize_key( (string) $raw_data['status'] ) : '',
			'chainId'         => isset( $raw_data['chainId'] ) ? sanitize_key( (string) $raw_data['chainId'] ) : '',
			'tokenSymbol'     => isset( $raw_data['tokenSymbol'] ) ? sanitize_text_field( (string) $raw_data['tokenSymbol'] ) : '',
			'receivedAmount'  => isset( $raw_data['receivedAmount'] ) ? sanitize_text_field( (string) $raw_data['receivedAmount'] ) : '',
			'expectedAmount'  => isset( $raw_data['expectedAmount'] ) ? sanitize_text_field( (string) $raw_data['expectedAmount'] ) : '',
			'txHash'          => isset( $raw_data['txHash'] ) ? sanitize_text_field( (string) $raw_data['txHash'] ) : '',
			'customerEmail'   => isset( $raw_data['customerEmail'] ) ? sanitize_email( (string) $raw_data['customerEmail'] ) : '',
			'currency'        => isset( $raw_data['currency'] ) ? sanitize_text_field( (string) $raw_data['currency'] ) : '',
			'title'           => isset( $raw_data['title'] ) ? sanitize_text_field( (string) $raw_data['title'] ) : '',
			'paidAt'          => isset( $raw_data['paidAt'] ) ? sanitize_text_field( (string) $raw_data['paidAt'] ) : '',
			'netUsdCents'     => isset( $raw_data['netUsdCents'] ) ? intval( $raw_data['netUsdCents'] ) : 0,
			'amountUsdCents'  => isset( $raw_data['amountUsdCents'] ) ? intval( $raw_data['amountUsdCents'] ) : 0,
			'isTestMode'      => ! empty( $raw_data['isTestMode'] ),
			'metadata'        => $clean_meta,
		);
	}

	public static function process_raw_webhook( $raw_body, $sig_header ) {
		$settings = CPay_UC_Settings::get();
		$secret   = $settings['webhook_secret'];

		if ( empty( $secret ) || ! self::verify_hmac_signature( $raw_body, $sig_header, $secret ) ) {
			self::append_log( 'AUTH_FAILED', 'unknown', '', 'Invalid or missing X-CPayment-Signature' );
			return array(
				'status' => 401,
				'body'   => array( 'error' => 'Invalid HMAC-SHA256 signature' ),
			);
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) || empty( $payload['event'] ) || ! isset( $payload['data'] ) || ! is_array( $payload['data'] ) ) {
			return array(
				'status' => 400,
				'body'   => array( 'error' => 'Malformed webhook JSON payload' ),
			);
		}

		$event_id   = ! empty( $payload['id'] ) ? sanitize_text_field( (string) $payload['id'] ) : '';
		$event_type = sanitize_text_field( (string) $payload['event'] );
		$data       = self::sanitize_webhook_data( $payload['data'] );
		$metadata   = $data['metadata'];
		$invoice_id = $data['invoiceId'];

		// Handle synthetic dashboard webhook ping cleanly
		if ( 'webhook.test' === $event_type ) {
			self::append_log( $event_type, 'test', $invoice_id, 'Verified test ping from CPayment Dashboard' );
			return array(
				'status' => 200,
				'body'   => array( 'ok' => true, 'test' => true ),
			);
		}

		// Block Test Mode / Sandbox events from mutating live store orders unless explicitly allowed
		if ( $data['isTestMode'] && 'yes' !== $settings['allow_test_mode'] ) {
			self::append_log( $event_type, 'sandbox_ignored', $invoice_id, 'Ignored Test Mode webhook (Sandbox disabled in WP settings)' );
			return array(
				'status' => 200,
				'body'   => array( 'ok' => true, 'ignored' => 'test_mode_disabled' ),
			);
		}

		// Idempotency lock per delivery ID + event type
		if ( ! empty( $event_id ) ) {
			$lock_key = 'cpay_uc_evt_' . md5( $event_id . ':' . $event_type );
			if ( get_transient( $lock_key ) ) {
				return array(
					'status' => 200,
					'body'   => array( 'ok' => true, 'duplicate' => true ),
				);
			}
			set_transient( $lock_key, 1, DAY_IN_SECONDS );
		}

		$source      = ! empty( $metadata['source'] ) ? sanitize_key( (string) $metadata['source'] ) : 'woocommerce';
		$external_id = $data['externalOrderId'];

		// Dispatch sanitized payload to targeted adapter ('woocommerce', 'edd', 'pmpro', 'memberpress', 'learnpress', 'lifterlms', 'givewp', 'wp_paywall', 'wp_button')
		do_action( 'cpayment_process_webhook_' . $source, $event_type, $data, $metadata );

		// Universal developer hooks (all arguments strictly sanitized)
		do_action( 'cpayment_webhook_received', $event_type, $data, $source, $external_id );

		if ( 'invoice.paid' === $event_type ) {
			do_action( 'cpayment_invoice_paid', $data, $source, $external_id );
		} elseif ( 'invoice.partially_paid' === $event_type ) {
			do_action( 'cpayment_invoice_partially_paid', $data, $source, $external_id );
		} elseif ( 'invoice.expired' === $event_type ) {
			do_action( 'cpayment_invoice_expired', $data, $source, $external_id );
		}

		self::append_log( $event_type, $source, $invoice_id, 'Processed order #' . $external_id );

		return array(
			'status' => 200,
			'body'   => array(
				'ok'     => true,
				'source' => $source,
			),
		);
	}

	/**
	 * Verifies `X-CPayment-Signature: t=1700000000,v1=abcdef...` with 5-minute replay protection.
	 */
	public static function verify_hmac_signature( $raw_body, $header, $secret ) {
		if ( empty( $header ) || empty( $secret ) ) {
			return false;
		}

		$parts = array();
		foreach ( explode( ',', (string) $header ) as $kv ) {
			$pair = explode( '=', trim( $kv ), 2 );
			if ( 2 === count( $pair ) ) {
				$parts[ trim( $pair[0] ) ] = trim( $pair[1] );
			}
		}

		if ( empty( $parts['t'] ) || empty( $parts['v1'] ) ) {
			return false;
		}

		$timestamp = (int) $parts['t'];
		if ( $timestamp <= 0 || abs( time() - $timestamp ) > 300 ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		return hash_equals( $expected, (string) $parts['v1'] );
	}

	/**
	 * Verifies paid amount (`netUsdCents`) against expected USD amount recorded at invoice creation.
	 */
	public static function verify_paid_usd_cents( array $data, $expected_usd_float ) {
		$expected_cents = (int) round( ( (float) $expected_usd_float ) * 100 );
		if ( $expected_cents <= 0 ) {
			return true;
		}
		$paid_cents = isset( $data['netUsdCents'] ) ? (int) $data['netUsdCents'] : 0;
		return $paid_cents > 0 && ( $paid_cents + 3 ) >= $expected_cents;
	}

	private static function append_log( $event_type, $source, $invoice_id, $note ) {
		$logs = get_option( self::LOG_OPTION_KEY, array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}
		array_unshift(
			$logs,
			array(
				'time'    => current_time( 'mysql' ),
				'event'   => sanitize_text_field( (string) $event_type ),
				'source'  => sanitize_text_field( (string) $source ),
				'invoice' => sanitize_text_field( (string) $invoice_id ),
				'note'    => sanitize_text_field( (string) $note ),
			)
		);
		if ( count( $logs ) > 25 ) {
			$logs = array_slice( $logs, 0, 25 );
		}
		update_option( self::LOG_OPTION_KEY, $logs, false );
	}
}
