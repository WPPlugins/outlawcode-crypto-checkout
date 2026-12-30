<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Adapter_WooCommerce {

	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_blocks_support' ) );
		add_action( 'cpayment_process_webhook_woocommerce', array( __CLASS__, 'handle_webhook' ), 10, 3 );
		add_action( 'woocommerce_scheduled_subscription_payment_cpayment', array( __CLASS__, 'handle_scheduled_subscription_renewal' ), 10, 2 );
	}

	public static function register_gateway( $gateways ) {
		$gateways[] = 'CPay_UC_WC_Gateway';
		return $gateways;
	}

	public static function register_blocks_support() {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $payment_method_registry ) {
				$payment_method_registry->register( new CPay_UC_WC_Blocks_Integration() );
			}
		);
	}

	public static function handle_scheduled_subscription_renewal( $amount_to_charge, $renewal_order ) {
		if ( ! is_object( $renewal_order ) || ! method_exists( $renewal_order, 'get_id' ) ) {
			return;
		}

		$created = CPay_UC_API::create_invoice(
			array(
				'title'             => sprintf( '%s — Subscription Renewal #%s', get_bloginfo( 'name' ), $renewal_order->get_order_number() ),
				'amount'            => (float) $amount_to_charge,
				'currency'          => $renewal_order->get_currency(),
				'external_order_id' => (string) $renewal_order->get_id(),
				'customer_email'    => $renewal_order->get_billing_email(),
				'return_url'        => $renewal_order->get_checkout_order_received_url(),
				'source'            => 'woocommerce',
				'metadata'          => array(
					'orderKey'  => $renewal_order->get_order_key(),
					'isRenewal' => true,
				),
			)
		);

		if ( is_wp_error( $created ) ) {
			$renewal_order->add_order_note( 'CPayment renewal invoice error: ' . $created->get_error_message() );
			return;
		}

		$renewal_order->update_meta_data( '_cpayment_invoice_id', $created['id'] );
		$renewal_order->update_meta_data( '_cpayment_expected_usd', (string) $created['net_usd'] );
		$renewal_order->update_meta_data( '_cpayment_checkout_url', $created['checkout_url'] );
		$renewal_order->update_meta_data( '_cpayment_embed_url', $created['embed_url'] );
		$renewal_order->update_status(
			'pending',
			sprintf( 'CPayment crypto renewal invoice ready (%s): %s', $created['id'], $created['checkout_url'] )
		);
		$renewal_order->save();

		$email = $renewal_order->get_billing_email();
		if ( is_email( $email ) ) {
			$subject = sprintf( '[%s] Crypto Renewal Invoice Ready — Order #%s', get_bloginfo( 'name' ), $renewal_order->get_order_number() );
			$message = sprintf(
				"Hello,\n\nYour subscription renewal (#%s) is ready for crypto settlement:\n%s\n\nOnce confirmed on-chain, your subscription renews automatically.\n",
				$renewal_order->get_order_number(),
				$created['checkout_url']
			);
			wp_mail( $email, $subject, $message );
		}
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order_id = isset( $data['externalOrderId'] ) ? absint( $data['externalOrderId'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return;
		}

		$expected_inv = (string) $order->get_meta( '_cpayment_invoice_id' );
		$incoming_inv = isset( $data['invoiceId'] ) ? sanitize_text_field( (string) $data['invoiceId'] ) : '';
		if ( empty( $expected_inv ) || empty( $incoming_inv ) || ! hash_equals( $expected_inv, $incoming_inv ) ) {
			return;
		}

		if ( 'invoice.paid' === $event_type && ! $order->is_paid() ) {
			$expected_usd = (float) $order->get_meta( '_cpayment_expected_usd' );
			if ( $expected_usd <= 0 && 'USD' === strtoupper( $order->get_currency() ) ) {
				$expected_usd = (float) $order->get_total();
			}
			if ( ! CPay_UC_Webhook::verify_paid_usd_cents( $data, $expected_usd ) ) {
				$order->update_status( 'on-hold', 'CPayment paid USD value is below order total — manual review required.' );
				return;
			}

			$tx_hash = isset( $data['txHash'] ) ? sanitize_text_field( (string) $data['txHash'] ) : '';
			$chain   = isset( $data['chainId'] ) ? strtoupper( sanitize_text_field( (string) $data['chainId'] ) ) : '';
			$token   = isset( $data['tokenSymbol'] ) ? sanitize_text_field( (string) $data['tokenSymbol'] ) : '';
			$amt     = isset( $data['receivedAmount'] ) ? sanitize_text_field( (string) $data['receivedAmount'] ) : '';

			$order->payment_complete( $tx_hash );
			$order->add_order_note(
				sprintf( 'CPayment verified on-chain: %s %s on %s. Tx: %s', $amt, $token, $chain, $tx_hash )
			);

			if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
				foreach ( wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
					$subscription->payment_complete();
				}
			}
		} elseif ( 'invoice.partially_paid' === $event_type && ! $order->is_paid() ) {
			$order->update_status( 'on-hold', 'CPayment partial transfer detected — buyer prompted to top up remainder.' );
		}
	}
}

if ( class_exists( 'WC_Payment_Gateway' ) ) {
	class CPay_UC_WC_Gateway extends WC_Payment_Gateway {

		public function __construct() {
			$global = CPay_UC_Settings::get();

			$this->id                 = 'cpayment';
			$this->method_title       = 'CPayment (Universal Non-Custodial Crypto)';
			$this->method_description = 'Accept USDT, USDC, BTC, Lightning, SOL, ETH, BNB & Custom Tokens directly to your wallets. Configured in WP Admin → CPayment.';
			$this->has_fields         = false;
			$this->supports           = array(
				'products',
				'subscriptions',
				'subscription_cancellation',
				'subscription_suspension',
				'subscription_reactivation',
				'subscription_amount_changes',
				'subscription_date_changes',
				'multiple_subscriptions',
			);

			$this->init_form_fields();
			$this->init_settings();

			$this->enabled     = $this->get_option( 'enabled', 'yes' );
			$this->title       = $this->get_option( 'title', $global['gateway_title'] );
			$this->description = $this->get_option( 'description', $global['gateway_description'] );

			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'render_receipt_modal' ) );
		}

		public function init_form_fields() {
			$global            = CPay_UC_Settings::get();
			$this->form_fields = array(
				'enabled'       => array(
					'title'   => __( 'Enable/Disable', 'outlawcode-crypto-checkout' ),
					'type'    => 'checkbox',
					'label'   => __( 'Enable CPayment Crypto Checkout in WooCommerce', 'outlawcode-crypto-checkout' ),
					'default' => 'yes',
				),
				'title'         => array(
					'title'   => __( 'Title', 'outlawcode-crypto-checkout' ),
					'type'    => 'text',
					'default' => $global['gateway_title'],
				),
				'description'   => array(
					'title'   => __( 'Description', 'outlawcode-crypto-checkout' ),
					'type'    => 'textarea',
					'default' => $global['gateway_description'],
				),
				'checkout_mode' => array(
					'title'       => __( 'Checkout Experience', 'outlawcode-crypto-checkout' ),
					'type'        => 'select',
					'default'     => 'global',
					'description' => sprintf(
						/* translators: %s: admin URL */
						__( 'API credentials & 1-Click Pairing are managed centrally in <a href="%s">WP Admin → CPayment</a>.', 'outlawcode-crypto-checkout' ),
						esc_url( admin_url( 'admin.php?page=outlawcode-crypto-checkout' ) )
					),
					'options'     => array(
						'global'   => __( 'Use CPayment Plugin Default Setting', 'outlawcode-crypto-checkout' ),
						'modal'    => __( 'In-Page Modal Overlay (stay on store)', 'outlawcode-crypto-checkout' ),
						'redirect' => __( 'Hosted Page Redirect (cpayment.app)', 'outlawcode-crypto-checkout' ),
					),
				),
			);
		}

		private function resolve_mode() {
			$local = $this->get_option( 'checkout_mode', 'global' );
			if ( in_array( $local, array( 'modal', 'redirect' ), true ) ) {
				return $local;
			}
			$global = CPay_UC_Settings::get();
			return $global['checkout_mode'];
		}

		public function process_payment( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return array( 'result' => 'fail' );
			}

			$total = (float) $order->get_total();
			if ( $total <= 0 ) {
				$order->payment_complete();
				if ( WC()->cart ) {
					WC()->cart->empty_cart();
				}
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			$return_url = $this->get_return_url( $order );
			$created    = CPay_UC_API::create_invoice(
				array(
					'title'             => sprintf( '%s — Order #%s', get_bloginfo( 'name' ), $order->get_order_number() ),
					'amount'            => $total,
					'currency'          => $order->get_currency(),
					'external_order_id' => (string) $order->get_id(),
					'customer_email'    => $order->get_billing_email(),
					'return_url'        => $return_url,
					'source'            => 'woocommerce',
					'metadata'          => array(
						'orderKey' => $order->get_order_key(),
					),
				)
			);

			if ( is_wp_error( $created ) ) {
				wc_add_notice( 'CPayment: ' . $created->get_error_message(), 'error' );
				return array( 'result' => 'fail' );
			}

			$order->update_meta_data( '_cpayment_invoice_id', $created['id'] );
			$order->update_meta_data( '_cpayment_expected_usd', (string) $created['net_usd'] );
			$order->update_meta_data( '_cpayment_checkout_url', $created['checkout_url'] );
			$order->update_meta_data( '_cpayment_embed_url', $created['embed_url'] );
			$order->update_status( 'pending', 'Awaiting non-custodial crypto payment via CPayment (' . $created['id'] . ').' );
			$order->save();

			if ( WC()->cart ) {
				WC()->cart->empty_cart();
			}

			if ( 'modal' === $this->resolve_mode() ) {
				return array(
					'result'   => 'success',
					'redirect' => $order->get_checkout_payment_url( true ),
				);
			}

			return array(
				'result'   => 'success',
				'redirect' => $created['checkout_url'],
			);
		}

		public function render_receipt_modal( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}
			$embed_url    = (string) $order->get_meta( '_cpayment_embed_url' );
			$checkout_url = (string) $order->get_meta( '_cpayment_checkout_url' );
			$return_url   = $this->get_return_url( $order );

			if ( empty( $embed_url ) || ! CPay_UC_Settings::verify_checkout_origin( $embed_url ) ) {
				return;
			}

			wp_enqueue_style( 'cpay-uc-public' );
			wp_enqueue_script( 'cpay-uc-modal' );

			printf(
				'<div class="cpay-uc-paywall-card"><div class="cpay-uc-paywall-badge">ORDER #%1$s</div><h3 class="cpay-uc-paywall-title">%2$s</h3><p class="cpay-uc-paywall-desc">%3$s</p><button type="button" class="cpay-uc-btn" onclick="window.CPaymentWPOpenModal && window.CPaymentWPOpenModal(%4$s, %5$s)">%6$s</button> <a href="%7$s" style="margin-left:12px;font-size:13px;">%8$s</a></div><div id="cpay-uc-auto-modal" data-embed-url="%9$s" data-return-url="%10$s" style="display:none;"></div>',
				esc_html( $order->get_order_number() ),
				esc_html__( 'Complete Your Crypto Payment', 'outlawcode-crypto-checkout' ),
				esc_html__( 'Your payment window has opened. Once confirmed on-chain, this page redirects automatically.', 'outlawcode-crypto-checkout' ),
				esc_attr( wp_json_encode( $embed_url ) ),
				esc_attr( wp_json_encode( $return_url ) ),
				esc_html__( 'Open Crypto Checkout Popup', 'outlawcode-crypto-checkout' ),
				esc_url( $checkout_url ),
				esc_html__( 'Or open full page ↗', 'outlawcode-crypto-checkout' ),
				esc_url( $embed_url ),
				esc_url( $return_url )
			);
		}
	}
}

if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
	class CPay_UC_WC_Blocks_Integration extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

		protected $name = 'cpayment';

		public function initialize() {
			$this->settings = get_option( 'woocommerce_cpayment_settings', array() );
		}

		public function is_active() {
			$enabled = isset( $this->settings['enabled'] ) ? $this->settings['enabled'] : 'yes';
			return 'yes' === $enabled && CPay_UC_Settings::is_configured();
		}

		public function get_payment_method_script_handles() {
			wp_register_script(
				'cpay-uc-wc-blocks',
				CPAY_UC_URL . 'assets/js/wc-blocks-checkout.js',
				array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
				CPAY_UC_VERSION,
				true
			);
			return array( 'cpay-uc-wc-blocks' );
		}

		public function get_payment_method_data() {
			$global = CPay_UC_Settings::get();
			return array(
				'title'       => ! empty( $this->settings['title'] ) ? $this->settings['title'] : $global['gateway_title'],
				'description' => ! empty( $this->settings['description'] ) ? $this->settings['description'] : $global['gateway_description'],
				'supports'    => array( 'products', 'subscriptions' ),
			);
		}
	}
}
