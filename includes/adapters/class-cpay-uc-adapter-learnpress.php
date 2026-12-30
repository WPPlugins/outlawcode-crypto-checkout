<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_LearnPress {

	public static function init() {
		add_filter( 'learn-press/payment-methods', array( __CLASS__, 'register_gateway' ) );
		add_filter( 'learn_press_payment_method', array( __CLASS__, 'register_gateway' ) );
		add_action( 'cpayment_process_webhook_learnpress', array( __CLASS__, 'handle_webhook' ), 10, 3 );
	}

	public static function register_gateway( $methods ) {
		if ( class_exists( 'CPay_UC_LP_Gateway' ) ) {
			$methods['cpayment'] = 'CPay_UC_LP_Gateway';
		}
		return $methods;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( 'invoice.paid' !== $event_type || ! function_exists( 'learn_press_get_order' ) ) {
			return;
		}

		$order_id = isset( $data['externalOrderId'] ) ? absint( $data['externalOrderId'] ) : 0;
		$order    = $order_id ? learn_press_get_order( $order_id ) : false;
		if ( ! $order ) {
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

		$tx_hash = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : $incoming_inv;
		update_post_meta( $order_id, '_cpayment_tx_hash', $tx_hash );
		if ( method_exists( $order, 'payment_complete' ) ) {
			$order->payment_complete( $tx_hash );
		} elseif ( method_exists( $order, 'update_status' ) ) {
			$order->update_status( 'completed' );
		}
	}
}

if ( class_exists( 'LP_Gateway_Abstract' ) ) {
	class CPay_UC_LP_Gateway extends LP_Gateway_Abstract {

		public function __construct() {
			$global                   = CPay_UC_Settings::get();
			$this->id                 = 'cpayment';
			$this->method_title       = 'CPayment (Non-Custodial Crypto)';
			$this->method_description = $global['gateway_description'];
			$this->title              = $global['gateway_title'];
			$this->description        = $global['gateway_description'];
			parent::__construct();
		}

		public function is_enabled() {
			return CPay_UC_Settings::is_configured();
		}

		public function get_payment_form() {
			return '<p>' . esc_html( $this->description ) . '</p>';
		}

		public function process_payment( $order_id ) {
			$order = function_exists( 'learn_press_get_order' ) ? learn_press_get_order( $order_id ) : false;
			if ( ! $order ) {
				return array( 'result' => 'fail' );
			}

			$currency   = function_exists( 'learn_press_get_currency' ) ? learn_press_get_currency() : 'USD';
			$total      = method_exists( $order, 'get_total' ) ? (float) $order->get_total() : 0.0;
			$email      = method_exists( $order, 'get_user_email' ) ? $order->get_user_email() : '';
			$return_url = $this->get_return_url( $order );

			$created = CPay_UC_API::create_invoice(
				array(
					'title'             => sprintf( '%s — Course Order #%d', get_bloginfo( 'name' ), $order_id ),
					'amount'            => $total,
					'currency'          => $currency,
					'external_order_id' => (string) $order_id,
					'customer_email'    => $email,
					'return_url'        => $return_url,
					'source'            => 'learnpress',
				)
			);

			if ( is_wp_error( $created ) ) {
				return array(
					'result'   => 'fail',
					'messages' => $created->get_error_message(),
				);
			}

			update_post_meta( $order_id, '_cpayment_invoice_id', $created['id'] );
			update_post_meta( $order_id, '_cpayment_expected_usd', (string) $created['net_usd'] );

			if ( class_exists( 'LearnPress' ) && isset( LearnPress::instance()->cart ) && LearnPress::instance()->cart ) {
				LearnPress::instance()->cart->empty_cart();
			}

			return array(
				'result'   => 'success',
				'redirect' => CPay_UC_Universal::build_adapter_redirect_target( $created, $return_url ),
			);
		}
	}
}
