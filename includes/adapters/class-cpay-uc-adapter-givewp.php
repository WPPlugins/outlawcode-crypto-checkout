<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_GiveWP {

	public static function init() {
		add_filter( 'give_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'give_cpayment_cc_form', '__return_false' );
		add_action( 'give_gateway_cpayment', array( __CLASS__, 'process_donation' ) );
		add_action( 'cpayment_process_webhook_givewp', array( __CLASS__, 'handle_webhook' ), 10, 3 );
	}

	public static function register_gateway( $gateways ) {
		$s                    = CPay_UC_Settings::get();
		$gateways['cpayment'] = array(
			'admin_label'    => 'CPayment (Non-Custodial Crypto)',
			'checkout_label' => $s['gateway_title'],
		);
		return $gateways;
	}

	public static function process_donation( $purchase_data ) {
		if ( ! function_exists( 'give_insert_payment' ) ) {
			return;
		}

		$form_id      = isset( $purchase_data['post_data']['give-form-id'] ) ? absint( $purchase_data['post_data']['give-form-id'] ) : 0;
		$form_title   = isset( $purchase_data['post_data']['give-form-title'] ) ? sanitize_text_field( (string) $purchase_data['post_data']['give-form-title'] ) : '';
		$price        = isset( $purchase_data['price'] ) ? (float) $purchase_data['price'] : 0.0;
		$user_email   = isset( $purchase_data['user_email'] ) ? sanitize_email( (string) $purchase_data['user_email'] ) : '';
		$purchase_key = isset( $purchase_data['purchase_key'] ) ? sanitize_text_field( (string) $purchase_data['purchase_key'] ) : '';
		$currency     = function_exists( 'give_get_currency' ) ? give_get_currency( $form_id ) : 'USD';

		$payment_data = array(
			'price'           => $price,
			'give_form_title' => $form_title,
			'give_form_id'    => $form_id,
			'date'            => isset( $purchase_data['date'] ) ? sanitize_text_field( (string) $purchase_data['date'] ) : gmdate( 'Y-m-d H:i:s' ),
			'user_email'      => $user_email,
			'purchase_key'    => $purchase_key,
			'currency'        => $currency,
			'user_info'       => isset( $purchase_data['user_info'] ) ? $purchase_data['user_info'] : array(),
			'status'          => 'pending',
			'gateway'         => 'cpayment',
		);

		$payment_id = give_insert_payment( $payment_data );
		if ( ! $payment_id ) {
			give_send_back_to_checkout( '?payment-mode=cpayment' );
			return;
		}

		$return_url = function_exists( 'give_get_success_page_uri' ) ? give_get_success_page_uri() : home_url( '/' );

		$created = CPay_UC_API::create_invoice(
			array(
				'title'             => sprintf( '%s — Donation #%d', get_bloginfo( 'name' ), $payment_id ),
				'amount'            => $price,
				'currency'          => $currency,
				'external_order_id' => (string) $payment_id,
				'customer_email'    => $user_email,
				'return_url'        => $return_url,
				'source'            => 'givewp',
			)
		);

		if ( is_wp_error( $created ) ) {
			give_set_error( 'cpayment_error', $created->get_error_message() );
			give_send_back_to_checkout( '?payment-mode=cpayment' );
			return;
		}

		give_update_payment_meta( $payment_id, '_cpayment_invoice_id', $created['id'] );
		give_update_payment_meta( $payment_id, '_cpayment_expected_usd', (string) $created['net_usd'] );

		wp_redirect( CPay_UC_Universal::build_adapter_redirect_target( $created, $return_url ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( 'invoice.paid' !== $event_type || ! function_exists( 'give_get_payment_meta' ) ) {
			return;
		}

		$payment_id = isset( $data['externalOrderId'] ) ? absint( $data['externalOrderId'] ) : 0;
		if ( ! $payment_id ) {
			return;
		}

		$expected_inv = (string) give_get_payment_meta( $payment_id, '_cpayment_invoice_id', true );
		$incoming_inv = isset( $data['invoiceId'] ) ? sanitize_text_field( (string) $data['invoiceId'] ) : '';
		if ( empty( $expected_inv ) || ! hash_equals( $expected_inv, $incoming_inv ) ) {
			return;
		}

		$expected_usd = (float) give_get_payment_meta( $payment_id, '_cpayment_expected_usd', true );
		if ( ! CPay_UC_Webhook::verify_paid_usd_cents( $data, $expected_usd ) ) {
			return;
		}

		$tx_hash = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : $incoming_inv;
		give_update_payment_status( $payment_id, 'publish' );
		if ( function_exists( 'give_set_payment_transaction_id' ) ) {
			give_set_payment_transaction_id( $payment_id, $tx_hash );
		}
		if ( function_exists( 'give_insert_payment_note' ) ) {
			give_insert_payment_note( $payment_id, 'CPayment confirmed on-chain. Tx: ' . $tx_hash );
		}
	}
}
