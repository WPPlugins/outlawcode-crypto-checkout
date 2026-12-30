<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_EDD {

	public static function init() {
		add_filter( 'edd_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'edd_cpayment_cc_form', '__return_false' );
		add_action( 'edd_gateway_cpayment', array( __CLASS__, 'process_purchase' ) );
		add_action( 'cpayment_process_webhook_edd', array( __CLASS__, 'handle_webhook' ), 10, 3 );
	}

	public static function register_gateway( $gateways ) {
		$s                    = CPay_UC_Settings::get();
		$gateways['cpayment'] = array(
			'admin_label'    => 'CPayment (Non-Custodial Crypto)',
			'checkout_label' => $s['gateway_title'],
		);
		return $gateways;
	}

	public static function process_purchase( $purchase_data ) {
		if ( ! function_exists( 'edd_insert_payment' ) ) {
			return;
		}

		$price        = isset( $purchase_data['price'] ) ? (float) $purchase_data['price'] : 0.0;
		$user_email   = isset( $purchase_data['user_email'] ) ? sanitize_email( (string) $purchase_data['user_email'] ) : '';
		$purchase_key = isset( $purchase_data['purchase_key'] ) ? sanitize_text_field( (string) $purchase_data['purchase_key'] ) : '';

		$payment_data = array(
			'price'        => $price,
			'date'         => isset( $purchase_data['date'] ) ? sanitize_text_field( (string) $purchase_data['date'] ) : gmdate( 'Y-m-d H:i:s' ),
			'user_email'   => $user_email,
			'purchase_key' => $purchase_key,
			'currency'     => function_exists( 'edd_get_currency' ) ? edd_get_currency() : 'USD',
			'downloads'    => isset( $purchase_data['downloads'] ) ? $purchase_data['downloads'] : array(),
			'user_info'    => isset( $purchase_data['user_info'] ) ? $purchase_data['user_info'] : array(),
			'cart_details' => isset( $purchase_data['cart_details'] ) ? $purchase_data['cart_details'] : array(),
			'gateway'      => 'cpayment',
			'status'       => 'pending',
		);

		$payment_id = edd_insert_payment( $payment_data );
		if ( ! $payment_id ) {
			edd_record_gateway_error( 'CPayment Error', 'Unable to record pending EDD payment.' );
			edd_send_back_to_checkout( '?payment-mode=cpayment' );
			return;
		}

		$return_url = function_exists( 'edd_get_success_page_uri' )
			? add_query_arg( 'payment_key', $purchase_key, edd_get_success_page_uri() )
			: home_url( '/' );

		$created = CPay_UC_API::create_invoice(
			array(
				'title'             => sprintf( '%s — Digital Order #%d', get_bloginfo( 'name' ), $payment_id ),
				'amount'            => $price,
				'currency'          => $payment_data['currency'],
				'external_order_id' => (string) $payment_id,
				'customer_email'    => $user_email,
				'return_url'        => $return_url,
				'source'            => 'edd',
			)
		);

		if ( is_wp_error( $created ) ) {
			edd_set_error( 'cpayment_error', $created->get_error_message() );
			edd_send_back_to_checkout( '?payment-mode=cpayment' );
			return;
		}

		edd_update_payment_meta( $payment_id, '_cpayment_invoice_id', $created['id'] );
		edd_update_payment_meta( $payment_id, '_cpayment_expected_usd', (string) $created['net_usd'] );

		if ( function_exists( 'edd_empty_cart' ) ) {
			edd_empty_cart();
		}

		wp_redirect( CPay_UC_Universal::build_adapter_redirect_target( $created, $return_url ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( ! function_exists( 'edd_get_payment_meta' ) ) {
			return;
		}

		$payment_id = isset( $data['externalOrderId'] ) ? absint( $data['externalOrderId'] ) : 0;
		if ( ! $payment_id ) {
			return;
		}

		$expected_inv = (string) edd_get_payment_meta( $payment_id, '_cpayment_invoice_id', true );
		$incoming_inv = isset( $data['invoiceId'] ) ? sanitize_text_field( (string) $data['invoiceId'] ) : '';
		if ( empty( $expected_inv ) || ! hash_equals( $expected_inv, $incoming_inv ) ) {
			return;
		}

		if ( 'invoice.paid' === $event_type ) {
			$expected_usd = (float) edd_get_payment_meta( $payment_id, '_cpayment_expected_usd', true );
			if ( ! CPay_UC_Webhook::verify_paid_usd_cents( $data, $expected_usd ) ) {
				edd_insert_payment_note( $payment_id, 'CPayment amount mismatch — manual review required.' );
				return;
			}

			$tx_hash = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : '';
			$status  = function_exists( 'edd_complete_order' ) ? 'complete' : 'publish';
			edd_update_payment_status( $payment_id, $status );
			if ( function_exists( 'edd_set_payment_transaction_id' ) && ! empty( $tx_hash ) ) {
				edd_set_payment_transaction_id( $payment_id, $tx_hash );
			}
			edd_insert_payment_note( $payment_id, 'CPayment confirmed on-chain. Tx: ' . $tx_hash );
		}
	}
}
