<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'MeprBaseRealGateway' ) ) {
	return;
}

class MeprCPaymentGateway extends MeprBaseRealGateway {

	public function __construct() {
		$this->name         = 'CPayment (Non-Custodial Crypto)';
		$this->key          = 'cpayment';
		$this->has_spc_form = false;
		$this->set_defaults();

		$this->capabilities = array(
			'process-payments',
			'create-subscriptions',
			'cancel-subscriptions',
		);
		$this->notifiers = array();
	}

	public function load( $settings ) {
		$this->settings = (object) $settings;
		$this->set_defaults();
	}

	protected function set_defaults() {
		if ( ! isset( $this->settings ) ) {
			$this->settings = new stdClass();
		}
		$global = CPay_UC_Settings::get();
		$this->settings = (object) array_merge(
			array(
				'gateway' => 'MeprCPaymentGateway',
				'id'      => $this->generate_id(),
				'label'   => $global['gateway_title'],
				'use_label' => true,
				'use_icon'  => false,
				'use_desc'  => true,
				'desc'      => $global['gateway_description'],
			),
			(array) $this->settings
		);
		$this->id    = $this->settings->id;
		$this->label = $this->settings->label;
		$this->desc  = $this->settings->desc;
	}

	public function process_payment_form( $txn ) {
		$this->process_payment( $txn );
	}

	public function process_payment( $txn ) {
		if ( ! is_object( $txn ) || empty( $txn->id ) ) {
			return;
		}

		$mepr_options = class_exists( 'MeprOptions' ) ? MeprOptions::fetch() : null;
		$currency     = ( $mepr_options && ! empty( $mepr_options->currency_code ) ) ? $mepr_options->currency_code : 'USD';
		$prd          = $txn->product();
		$usr          = $txn->user();
		$return_url   = ( $mepr_options && $prd )
			? $mepr_options->thankyou_page_url( 'membership=' . rawurlencode( $prd->post_name ) . '&trans_num=' . rawurlencode( $txn->trans_num ) )
			: home_url( '/' );

		$created = CPay_UC_API::create_invoice(
			array(
				'title'             => sprintf( '%s — %s', get_bloginfo( 'name' ), $prd ? $prd->post_title : 'Membership' ),
				'amount'            => (float) $txn->total,
				'currency'          => $currency,
				'external_order_id' => (string) $txn->id,
				'customer_email'    => ( $usr && ! empty( $usr->user_email ) ) ? $usr->user_email : '',
				'return_url'        => $return_url,
				'source'            => 'memberpress',
			)
		);

		if ( is_wp_error( $created ) ) {
			MeprUtils::wp_redirect( home_url( '/' ) );
			return;
		}

		set_transient(
			'cpay_uc_mepr_' . $txn->id,
			array(
				'invoice_id'   => $created['id'],
				'expected_usd' => $created['net_usd'],
			),
			2 * DAY_IN_SECONDS
		);

		wp_redirect( CPay_UC_Universal::build_adapter_redirect_target( $created, $return_url ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public function record_payment() {}
	public function process_refund( MeprTransaction $txn ) {}
	public function record_refund() {}
	public function record_subscription_payment() {}
	public function record_payment_failure() {}
	public function process_trial_payment( $txn ) {}
	public function record_trial_payment( $txn ) {}
	public function process_create_subscription( $txn ) {
		$this->process_payment( $txn );
	}
	public function record_create_subscription() {}
	public function process_update_subscription( $subscription_id ) {}
	public function record_update_subscription() {}
	public function process_suspend_subscription( $subscription_id ) {}
	public function record_suspend_subscription() {}
	public function process_resume_subscription( $subscription_id ) {}
	public function record_resume_subscription() {}
	public function process_cancel_subscription( $subscription_id ) {
		if ( class_exists( 'MeprSubscription' ) ) {
			$sub = new MeprSubscription( $subscription_id );
			if ( ! empty( $sub->id ) ) {
				$sub->status = MeprSubscription::$cancelled_str;
				$sub->store();
			}
		}
	}
	public function record_cancel_subscription() {}
	public function display_payment_page( $txn ) {}
	public function enqueue_payment_form_scripts() {}
	public function display_payment_form( $amount, $user, $product_id, $transaction_id ) {
		echo '<p>' . esc_html( $this->desc ) . '</p>';
	}
	public function validate_payment_form( $errors ) {
		return $errors;
	}
	public function display_options_form() {
		printf(
			'<p>%s <a href="%s">%s</a></p>',
			esc_html__( 'API credentials & Modal/Redirect mode are managed centrally in', 'outlawcode-crypto-checkout' ),
			esc_url( admin_url( 'admin.php?page=outlawcode-crypto-checkout' ) ),
			esc_html__( 'WP Admin → CPayment', 'outlawcode-crypto-checkout' )
		);
	}
	public function validate_options_form( $errors ) {
		return $errors;
	}
	public function display_update_account_form( $subscription_id, $errors = array(), $message = '' ) {}
	public function validate_update_account_form( $errors = array() ) {
		return $errors;
	}
	public function process_update_account_form( $subscription_id ) {}
	public function is_test_mode() {
		$s = CPay_UC_Settings::get();
		return 'yes' === $s['allow_test_mode'];
	}
	public function force_ssl() {
		return false;
	}
}
