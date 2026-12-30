<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_API {

	/**
	 * Creates a locked-rate multi-chain crypto invoice on CPayment.
	 * Automatically passes currency (USD, VND, EUR, JPY, etc.) and this site's webhook URL
	 * so multi-site setups work out-of-the-box on a single CPayment account.
	 *
	 * @param array $args Invoice creation parameters.
	 * @return array|WP_Error
	 */
	public static function create_invoice( array $args ) {
		$settings = CPay_UC_Settings::get();
		if ( empty( $settings['api_key'] ) ) {
			return new WP_Error( 'cpay_missing_key', __( 'API Key is not configured yet.', 'outlawcode-crypto-checkout' ) );
		}

		$currency = ! empty( $args['currency'] ) ? strtoupper( sanitize_text_field( (string) $args['currency'] ) ) : 'USD';
		$amount   = isset( $args['amount'] ) ? (float) $args['amount'] : 0.0;
		if ( $amount <= 0 ) {
			return new WP_Error( 'cpay_invalid_amount', __( 'Payment amount must be greater than zero.', 'outlawcode-crypto-checkout' ) );
		}

		$source       = ! empty( $args['source'] ) ? sanitize_key( $args['source'] ) : 'wordpress';
		$raw_metadata = isset( $args['metadata'] ) && is_array( $args['metadata'] ) ? $args['metadata'] : array();
		$metadata     = CPay_UC_Webhook::sanitize_webhook_metadata( $raw_metadata );

		$metadata['source']        = $source;
		$metadata['wpSiteUrl']     = esc_url_raw( home_url( '/' ) );
		$metadata['pluginVersion'] = sanitize_text_field( CPAY_UC_VERSION );

		$payload = array(
			'title'    => sanitize_text_field( isset( $args['title'] ) ? (string) $args['title'] : get_bloginfo( 'name' ) ),
			'amount'   => $amount,
			'currency' => $currency,
			'metadata' => $metadata,
		);

		$webhook_url = CPay_UC_Settings::get_webhook_url();
		if ( CPay_UC_Settings::is_public_https_webhook( $webhook_url ) ) {
			$payload['webhookUrl'] = esc_url_raw( $webhook_url );
		}

		if ( 'USD' === $currency ) {
			$payload['amountUsd'] = $amount;
		}
		if ( ! empty( $args['external_order_id'] ) ) {
			$payload['externalOrderId'] = sanitize_text_field( (string) $args['external_order_id'] );
		}
		if ( ! empty( $args['customer_email'] ) && is_email( $args['customer_email'] ) ) {
			$payload['customerEmail'] = sanitize_email( $args['customer_email'] );
		}
		if ( ! empty( $args['return_url'] ) ) {
			$payload['returnUrl'] = esc_url_raw( $args['return_url'] );
		}

		$response = wp_remote_post(
			$settings['api_url'] . '/api/v1/invoices',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $settings['api_key'],
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'User-Agent'    => 'Outlawcode-Crypto-Checkout/' . CPAY_UC_VERSION . '; ' . home_url( '/' ),
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || empty( $body['checkoutUrl'] ) || empty( $body['id'] ) ) {
			$msg = ( is_array( $body ) && ! empty( $body['error'] ) )
				? sanitize_text_field( (string) $body['error'] )
				: sprintf( 'Checkout API HTTP %d', $code );
			return new WP_Error( 'cpay_api_error', $msg );
		}

		$checkout_url = esc_url_raw( (string) $body['checkoutUrl'] );
		if ( ! CPay_UC_Settings::verify_checkout_origin( $checkout_url ) ) {
			return new WP_Error( 'cpay_origin_mismatch', __( 'Security error: Checkout redirect URL origin does not match configured server.', 'outlawcode-crypto-checkout' ) );
		}

		$embed_url = ! empty( $body['embedUrl'] )
			? esc_url_raw( (string) $body['embedUrl'] )
			: esc_url_raw( add_query_arg( 'embed', '1', $checkout_url ) );

		// Keep and return ONLY strictly sanitized values needed by adapters
		return array(
			'id'           => sanitize_text_field( (string) $body['id'] ),
			'checkout_url' => $checkout_url,
			'embed_url'    => $embed_url,
			'net_usd'      => isset( $body['netUsd'] ) ? (float) $body['netUsd'] : $amount,
		);
	}

	/**
	 * Verifies API key connectivity, sanitizes external response fields, and stores only sanitized status.
	 */
	public static function ping() {
		$settings = CPay_UC_Settings::get();
		if ( empty( $settings['api_key'] ) ) {
			return new WP_Error( 'cpay_missing_key', __( 'Enter an API Key or 1-Click Pairing Code first.', 'outlawcode-crypto-checkout' ) );
		}

		$response = wp_remote_get(
			$settings['api_url'] . '/api/v1/ping',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $settings['api_key'],
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['ok'] ) ) {
			$msg = ( is_array( $body ) && ! empty( $body['error'] ) )
				? sanitize_text_field( (string) $body['error'] )
				: sprintf( 'Connection failed (HTTP %d)', $code );
			return new WP_Error( 'cpay_ping_failed', $msg );
		}

		$clean_families = array();
		if ( isset( $body['activeWalletFamilies'] ) && is_array( $body['activeWalletFamilies'] ) ) {
			foreach ( $body['activeWalletFamilies'] as $fam ) {
				if ( is_scalar( $fam ) ) {
					$sanitized_fam = sanitize_key( (string) $fam );
					if ( '' !== $sanitized_fam ) {
						$clean_families[] = $sanitized_fam;
					}
				}
			}
		}

		$clean_status = array(
			'ok'                   => true,
			'businessName'         => isset( $body['businessName'] ) ? sanitize_text_field( (string) $body['businessName'] ) : 'Merchant',
			'plan'                 => isset( $body['plan'] ) ? sanitize_text_field( (string) $body['plan'] ) : 'FREE',
			'activeWalletFamilies' => $clean_families,
			'enabledTokensCount'   => isset( $body['enabledTokensCount'] ) ? absint( $body['enabledTokensCount'] ) : 0,
			'checkedAt'            => time(),
		);

		update_option( 'cpay_uc_connection_status', $clean_status, false );
		return $clean_status;
	}

	/**
	 * Exchanges a single-use `cpay_pair_...` code for site credentials via `POST /api/v1/connect`.
	 */
	public static function pair_with_token( $pairing_token, $api_url_override = '' ) {
		$settings = CPay_UC_Settings::get();
		$base_url = ! empty( $api_url_override ) ? rtrim( esc_url_raw( $api_url_override ), '/' ) : $settings['api_url'];

		$response = wp_remote_post(
			$base_url . '/api/v1/connect',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'pairingToken' => sanitize_text_field( trim( (string) $pairing_token ) ),
						'siteUrl'      => esc_url_raw( home_url( '/' ) ),
						'webhookUrl'   => esc_url_raw( CPay_UC_Settings::get_webhook_url() ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['apiKey'] ) || empty( $body['webhookSecret'] ) ) {
			$msg = ( is_array( $body ) && ! empty( $body['error'] ) )
				? sanitize_text_field( (string) $body['error'] )
				: sprintf( 'Pairing failed (HTTP %d)', $code );
			return new WP_Error( 'cpay_pair_failed', $msg );
		}

		$clean_api_url    = ! empty( $body['apiUrl'] ) ? rtrim( esc_url_raw( (string) $body['apiUrl'] ), '/' ) : $base_url;
		$clean_store_slug = ! empty( $body['storeSlug'] ) ? sanitize_title( (string) $body['storeSlug'] ) : '';
		$clean_business   = ! empty( $body['businessName'] ) ? sanitize_text_field( (string) $body['businessName'] ) : 'Workspace';

		$updates = array(
			'api_url'        => ! empty( $clean_api_url ) ? $clean_api_url : $base_url,
			'api_key'        => sanitize_text_field( (string) $body['apiKey'] ),
			'webhook_secret' => sanitize_text_field( (string) $body['webhookSecret'] ),
		);
		if ( ! empty( $clean_store_slug ) && empty( $settings['store_handle'] ) ) {
			$updates['store_handle'] = $clean_store_slug;
		}

		CPay_UC_Settings::update( $updates );
		self::ping();

		return array(
			'ok'           => true,
			'businessName' => $clean_business,
			'storeSlug'    => $clean_store_slug,
			'apiUrl'       => $updates['api_url'],
		);
	}
}
