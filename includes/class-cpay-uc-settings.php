<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Settings {

	const OPTION_KEY = 'cpay_uc_settings';

	public static function defaults() {
		return array(
			'api_url'             => CPAY_UC_DEFAULT_API_URL,
			'api_key'             => '',
			'webhook_secret'      => '',
			'checkout_mode'       => 'modal', // 'modal' (In-Page Overlay) or 'redirect' (Hosted Page)
			'allow_test_mode'     => 'no',
			'gateway_title'       => 'Pay with Crypto (USDC, USDT, BTC, SOL & Custom Tokens)',
			'gateway_description' => 'Fast direct-to-wallet payment across EVM, Tron, Solana, Bitcoin & Lightning. 0% extra fee.',
			'button_label'        => 'Pay with Crypto',
			'store_handle'        => '',
			'enable_woocommerce'  => 'yes',
			'enable_edd'          => 'yes',
			'enable_pmpro'        => 'yes',
			'enable_memberpress'  => 'yes',
			'enable_learnpress'   => 'yes',
			'enable_lifterlms'    => 'yes',
			'enable_givewp'       => 'yes',
			'enable_paywall'      => 'yes',
			'delete_on_uninstall' => 'no',
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$merged            = wp_parse_args( $saved, self::defaults() );
		$merged['api_url'] = rtrim( trim( (string) $merged['api_url'] ), '/' );
		if ( empty( $merged['api_url'] ) ) {
			$merged['api_url'] = CPAY_UC_DEFAULT_API_URL;
		}
		if ( ! in_array( $merged['checkout_mode'], array( 'modal', 'redirect' ), true ) ) {
			$merged['checkout_mode'] = 'modal';
		}
		return $merged;
	}

	public static function update( array $partial ) {
		$current = self::get();
		$next    = array_merge( $current, $partial );
		$clean   = self::sanitize( $next );
		update_option( self::OPTION_KEY, $clean );
		return $clean;
	}

	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$input    = is_array( $input ) ? $input : array();
		$out      = array();

		$raw_url        = isset( $input['api_url'] ) ? esc_url_raw( trim( (string) $input['api_url'] ) ) : $defaults['api_url'];
		$out['api_url'] = ! empty( $raw_url ) ? rtrim( $raw_url, '/' ) : $defaults['api_url'];

		$out['api_key']        = isset( $input['api_key'] ) ? sanitize_text_field( trim( (string) $input['api_key'] ) ) : '';
		$out['webhook_secret'] = isset( $input['webhook_secret'] ) ? sanitize_text_field( trim( (string) $input['webhook_secret'] ) ) : '';

		$mode                 = isset( $input['checkout_mode'] ) ? sanitize_key( $input['checkout_mode'] ) : 'modal';
		$out['checkout_mode'] = in_array( $mode, array( 'modal', 'redirect' ), true ) ? $mode : 'modal';

		$out['gateway_title']       = isset( $input['gateway_title'] ) ? sanitize_text_field( (string) $input['gateway_title'] ) : $defaults['gateway_title'];
		$out['gateway_description'] = isset( $input['gateway_description'] ) ? sanitize_textarea_field( (string) $input['gateway_description'] ) : $defaults['gateway_description'];
		$out['button_label']        = isset( $input['button_label'] ) ? sanitize_text_field( (string) $input['button_label'] ) : $defaults['button_label'];
		$out['store_handle']        = isset( $input['store_handle'] ) ? sanitize_title( (string) $input['store_handle'] ) : '';

		$toggles = array(
			'allow_test_mode',
			'enable_woocommerce',
			'enable_edd',
			'enable_pmpro',
			'enable_memberpress',
			'enable_learnpress',
			'enable_lifterlms',
			'enable_givewp',
			'enable_paywall',
			'delete_on_uninstall',
		);

		foreach ( $toggles as $key ) {
			$out[ $key ] = ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
		}

		return $out;
	}

	public static function is_configured() {
		$s = self::get();
		return ! empty( $s['api_url'] ) && ! empty( $s['api_key'] ) && ! empty( $s['webhook_secret'] );
	}

	public static function get_webhook_url() {
		return rest_url( 'outlawcode-crypto/v1/webhook' );
	}

	/**
	 * Checks whether a webhook URL uses HTTPS on a public internet hostname
	 * (skipping localhost / .local / .test dev environments so local test checkouts work smoothly).
	 */
	public static function is_public_https_webhook( $url ) {
		if ( empty( $url ) || ! is_string( $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1', '0.0.0.0' ), true ) ) {
			return false;
		}
		foreach ( array( '.local', '.localhost', '.test', '.internal', '.invalid' ) as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return false;
			}
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return false !== strpos( $host, '.' );
	}

	public static function verify_checkout_origin( $url ) {
		$s       = self::get();
		$api_url = $s['api_url'];
		if ( empty( $url ) || empty( $api_url ) ) {
			return false;
		}
		return 0 === strpos( $url, $api_url . '/' );
	}

	/**
	 * Returns detection matrix of supported WordPress commerce, membership & LMS plugins.
	 */
	public static function get_detected_integrations() {
		$s = self::get();
		return array(
			'woocommerce' => array(
				'label'     => 'WooCommerce (+ Blocks, HPOS & Subscriptions)',
				'category'  => 'E-Commerce',
				'installed' => class_exists( 'WooCommerce' ) || class_exists( 'WC_Payment_Gateway' ),
				'enabled'   => 'yes' === $s['enable_woocommerce'],
				'opt_key'   => 'enable_woocommerce',
			),
			'edd'         => array(
				'label'     => 'Easy Digital Downloads (EDD)',
				'category'  => 'Digital Goods',
				'installed' => class_exists( 'Easy_Digital_Downloads' ) || function_exists( 'EDD' ),
				'enabled'   => 'yes' === $s['enable_edd'],
				'opt_key'   => 'enable_edd',
			),
			'pmpro'       => array(
				'label'     => 'Paid Memberships Pro',
				'category'  => 'Memberships',
				'installed' => defined( 'PMPRO_VERSION' ) || class_exists( 'PMProGateway' ),
				'enabled'   => 'yes' === $s['enable_pmpro'],
				'opt_key'   => 'enable_pmpro',
			),
			'memberpress' => array(
				'label'     => 'MemberPress',
				'category'  => 'Memberships',
				'installed' => defined( 'MEPR_VERSION' ) || class_exists( 'MeprBaseRealGateway' ),
				'enabled'   => 'yes' === $s['enable_memberpress'],
				'opt_key'   => 'enable_memberpress',
			),
			'learnpress'  => array(
				'label'     => 'LearnPress LMS',
				'category'  => 'Courses / LMS',
				'installed' => class_exists( 'LearnPress' ) || class_exists( 'LP_Gateway_Abstract' ),
				'enabled'   => 'yes' === $s['enable_learnpress'],
				'opt_key'   => 'enable_learnpress',
			),
			'lifterlms'   => array(
				'label'     => 'LifterLMS',
				'category'  => 'Courses / LMS',
				'installed' => class_exists( 'LifterLMS' ) || class_exists( 'LLMS_Payment_Gateway' ),
				'enabled'   => 'yes' === $s['enable_lifterlms'],
				'opt_key'   => 'enable_lifterlms',
			),
			'givewp'      => array(
				'label'     => 'GiveWP Donations',
				'category'  => 'Fundraising',
				'installed' => class_exists( 'Give' ) || function_exists( 'give_register_gateway' ),
				'enabled'   => 'yes' === $s['enable_givewp'],
				'opt_key'   => 'enable_givewp',
			),
			'paywall'     => array(
				'label'     => 'Universal Shortcodes, Blocks, Elementor & VIP Role Paywall',
				'category'  => 'Built-In Universal',
				'installed' => true,
				'enabled'   => 'yes' === $s['enable_paywall'],
				'opt_key'   => 'enable_paywall',
			),
		);
	}
}
