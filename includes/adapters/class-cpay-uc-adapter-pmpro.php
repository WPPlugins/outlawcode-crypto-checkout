<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_PMPro {

	public static function init() {
		add_filter( 'pmpro_gateways', array( __CLASS__, 'register_gateway' ) );
		add_filter( 'pmpro_valid_gateways', array( __CLASS__, 'add_valid_gateway' ) );
		add_filter( 'pmpro_include_billing_address_fields', array( __CLASS__, 'hide_card_fields_for_crypto' ) );
		add_filter( 'pmpro_include_payment_information_fields', array( __CLASS__, 'hide_card_fields_for_crypto' ) );
		add_filter( 'pmpro_required_billing_fields', array( __CLASS__, 'clear_required_billing_fields' ) );
		add_action( 'cpayment_process_webhook_pmpro', array( __CLASS__, 'handle_webhook' ), 10, 3 );
	}

	public static function register_gateway( $gateways ) {
		$gateways['cpayment'] = __( 'CPayment (Non-Custodial Crypto)', 'outlawcode-crypto-checkout' );
		return $gateways;
	}

	public static function add_valid_gateway( $gateways ) {
		$gateways[] = 'cpayment';
		return $gateways;
	}

	public static function hide_card_fields_for_crypto( $include ) {
		$gateway = function_exists( 'pmpro_getGateway' ) ? pmpro_getGateway() : '';
		if ( 'cpayment' === $gateway ) {
			return false;
		}
		return $include;
	}

	public static function clear_required_billing_fields( $fields ) {
		$gateway = function_exists( 'pmpro_getGateway' ) ? pmpro_getGateway() : '';
		if ( 'cpayment' === $gateway ) {
			return array();
		}
		return $fields;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( 'invoice.paid' !== $event_type || ! class_exists( 'MemberOrder' ) ) {
			return;
		}

		$order_code = isset( $data['externalOrderId'] ) ? sanitize_text_field( (string) $data['externalOrderId'] ) : '';
		if ( empty( $order_code ) ) {
			return;
		}

		$pending = get_transient( 'cpay_uc_pmpro_' . $order_code );
		if ( ! is_array( $pending ) ) {
			return;
		}

		$incoming_inv = isset( $data['invoiceId'] ) ? sanitize_text_field( (string) $data['invoiceId'] ) : '';
		if ( empty( $pending['invoice_id'] ) || ! hash_equals( (string) $pending['invoice_id'], $incoming_inv ) ) {
			return;
		}

		if ( ! CPay_UC_Webhook::verify_paid_usd_cents( $data, (float) $pending['expected_usd'] ) ) {
			return;
		}

		$morder = new MemberOrder( $order_code );
		if ( empty( $morder->id ) || 'success' === $morder->status ) {
			return;
		}

		$level_id = isset( $pending['level_id'] ) ? absint( $pending['level_id'] ) : absint( $morder->membership_id );
		$user_id  = absint( $morder->user_id );

		if ( $user_id > 0 && $level_id > 0 && function_exists( 'pmpro_changeMembershipLevel' ) ) {
			pmpro_changeMembershipLevel( $level_id, $user_id, 'changed', $morder->id );
		}

		$tx_hash                        = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : $incoming_inv;
		$morder->status                 = 'success';
		$morder->payment_transaction_id = $tx_hash;
		$morder->saveOrder();

		delete_transient( 'cpay_uc_pmpro_' . $order_code );
	}
}

if ( class_exists( 'PMProGateway' ) ) {
	class PMProGateway_cpayment extends PMProGateway {

		public function __construct( $gateway = null ) {
			$this->gateway = $gateway;
			return $this->gateway;
		}

		public function process( &$order ) {
			global $pmpro_currency;

			if ( empty( $order->code ) ) {
				$order->code = $order->getRandomCode();
			}

			$amount = (float) $order->InitialPayment;
			if ( $amount <= 0 ) {
				$order->status = 'success';
				$order->saveOrder();
				return true;
			}

			$order->payment_type = 'CPayment Crypto';
			$order->status       = 'token';
			$order->saveOrder();

			$level_id   = isset( $order->membership_level->id ) ? absint( $order->membership_level->id ) : absint( $order->membership_id );
			$level_name = isset( $order->membership_level->name ) ? $order->membership_level->name : 'Membership';
			$user       = get_userdata( $order->user_id );
			$email      = ( $user && is_email( $user->user_email ) ) ? $user->user_email : '';
			$return_url = function_exists( 'pmpro_url' )
				? pmpro_url( 'confirmation', '?level=' . $level_id )
				: home_url( '/' );

			$created = CPay_UC_API::create_invoice(
				array(
					'title'             => sprintf( '%s — %s', get_bloginfo( 'name' ), $level_name ),
					'amount'            => $amount,
					'currency'          => ! empty( $pmpro_currency ) ? $pmpro_currency : 'USD',
					'external_order_id' => (string) $order->code,
					'customer_email'    => $email,
					'return_url'        => $return_url,
					'source'            => 'pmpro',
					'metadata'          => array(
						'levelId' => $level_id,
						'userId'  => absint( $order->user_id ),
					),
				)
			);

			if ( is_wp_error( $created ) ) {
				$order->error = $created->get_error_message();
				return false;
			}

			set_transient(
				'cpay_uc_pmpro_' . $order->code,
				array(
					'invoice_id'   => $created['id'],
					'expected_usd' => $created['net_usd'],
					'level_id'     => $level_id,
				),
				2 * DAY_IN_SECONDS
			);

			wp_redirect( CPay_UC_Universal::build_adapter_redirect_target( $created, $return_url ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
	}
}
