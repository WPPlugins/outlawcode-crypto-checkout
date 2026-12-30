<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_MemberPress {

	public static function init() {
		add_filter( 'mepr-gateway-paths', array( __CLASS__, 'register_gateway_path' ) );
		add_action( 'cpayment_process_webhook_memberpress', array( __CLASS__, 'handle_webhook' ), 10, 3 );
	}

	public static function register_gateway_path( $paths ) {
		$paths[] = CPAY_UC_DIR . 'includes/adapters/memberpress';
		return $paths;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( 'invoice.paid' !== $event_type || ! class_exists( 'MeprTransaction' ) ) {
			return;
		}

		$txn_id = isset( $data['externalOrderId'] ) ? absint( $data['externalOrderId'] ) : 0;
		if ( ! $txn_id ) {
			return;
		}

		$pending = get_transient( 'cpay_uc_mepr_' . $txn_id );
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

		$txn = new MeprTransaction( $txn_id );
		if ( empty( $txn->id ) || MeprTransaction::$complete_str === $txn->status ) {
			return;
		}

		$tx_hash        = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : $incoming_inv;
		$txn->trans_num = $tx_hash;
		$txn->status    = MeprTransaction::$complete_str;
		$txn->store();

		$sub = $txn->subscription();
		if ( $sub && class_exists( 'MeprSubscription' ) ) {
			$sub->status = MeprSubscription::$active_str;
			$sub->store();
		}

		if ( class_exists( 'MeprUtils' ) && method_exists( 'MeprUtils', 'send_transaction_receipt_notices' ) ) {
			MeprUtils::send_transaction_receipt_notices( $txn );
		}

		delete_transient( 'cpay_uc_mepr_' . $txn_id );
	}
}
