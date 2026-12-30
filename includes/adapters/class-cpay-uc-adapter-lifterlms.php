<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_LifterLMS {

	public static function init() {
		add_filter( 'lifterlms_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'cpayment_process_webhook_lifterlms', array( __CLASS__, 'handle_webhook' ), 10, 3 );
	}

	public static function register_gateway( $gateways ) {
		if ( class_exists( 'CPay_UC_LLMS_Gateway' ) ) {
			$gateways[] = 'CPay_UC_LLMS_Gateway';
		}
		return $gateways;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( 'invoice.paid' !== $event_type || ! class_exists( 'LLMS_Order' ) ) {
			return;
		}

		$order_id = isset( $data['externalOrderId'] ) ? absint( $data['externalOrderId'] ) : 0;
		if ( ! $order_id ) {
			return;
		}

		$expected_inv = (string) get_post_meta( $order_id, '_cpayment_invoice_id', true );
		$incoming_inv = isset( $data['invoiceId'] ) ? sanitize_text_field( (string) $data['invoiceId'] ) : '';
		if ( empty( $expected_inv ) || ! hash_equals( $expected_inv, $incoming_inv ) ) {
			return;
		}

		$expected_usd = (float) get_post_meta( $order_id, '_cpayment_expected_usd', true );
		if ( ! CPay_UC_Webhook::verify_paid_usd_cents( $data, $expected_usd ) ) {
			return;
		}

		$order   = new LLMS_Order( $order_id );
		$tx_hash = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : $incoming_inv;

		if ( method_exists( $order, 'record_transaction' ) ) {
			$order->record_transaction(
				array(
					'amount'             => $order->get_price( 'total', array(), 'float' ),
					'source_description' => 'CPayment On-Chain Crypto',
					'transaction_id'     => $tx_hash,
					'status'             => 'llms-txn-succeeded',
					'payment_gateway'    => 'cpayment',
					'payment_type'       => 'single',
				)
			);
		}
	}
}

if ( class_exists( 'LLMS_Payment_Gateway' ) ) {
	class CPay_UC_LLMS_Gateway extends LLMS_Payment_Gateway {

		public function __construct() {
			$global                  = CPay_UC_Settings::get();
			$this->id                = 'cpayment';
			$this->admin_title       = 'CPayment (Non-Custodial Crypto)';
			$this->admin_description = $global['gateway_description'];
			$this->title             = $global['gateway_title'];
			$this->description       = $global['gateway_description'];

			$this->supports = array(
				'checkout_fields'    => false,
				'refunds'            => false,
				'single_payments'    => true,
				'recurring_payments' => false,
				'test_mode'          => true,
			);
		}

		public function is_enabled() {
			return CPay_UC_Settings::is_configured();
		}

		public function handle_pending_order( $order, $plan, $person, $coupon = false ) {
			$order_id   = $order->get( 'id' );
			$amount     = (float) $order->get_initial_price( array(), 'float' );
			$currency   = function_exists( 'get_lifterlms_currency' ) ? get_lifterlms_currency() : 'USD';
			$email      = method_exists( $person, 'get' ) ? $person->get( 'user_email' ) : '';
			$return_url = method_exists( $order, 'get_view_link' ) ? $order->get_view_link() : home_url( '/' );

			if ( $amount <= 0 ) {
				$order->set( 'status', 'llms-completed' );
				llms_redirect_and_exit( $return_url );
				return;
			}

			$created = CPay_UC_API::create_invoice(
				array(
					'title'             => sprintf( '%s — LMS Order #%d', get_bloginfo( 'name' ), $order_id ),
					'amount'            => $amount,
					'currency'          => $currency,
					'external_order_id' => (string) $order_id,
					'customer_email'    => $email,
					'return_url'        => $return_url,
					'source'            => 'lifterlms',
				)
			);

			if ( is_wp_error( $created ) ) {
				llms_add_notice( $created->get_error_message(), 'error' );
				return;
			}

			update_post_meta( $order_id, '_cpayment_invoice_id', $created['id'] );
			update_post_meta( $order_id, '_cpayment_expected_usd', (string) $created['net_usd'] );

			llms_redirect_and_exit( CPay_UC_Universal::build_adapter_redirect_target( $created, $return_url ) );
		}
	}
}
