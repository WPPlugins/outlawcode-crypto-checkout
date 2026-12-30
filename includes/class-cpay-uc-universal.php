<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Universal {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_session_route' ) );
		add_action( 'init', array( __CLASS__, 'register_shortcodes_and_blocks' ) );
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_elementor_widget' ) );
		add_action( 'wp_footer', array( __CLASS__, 'maybe_render_auto_modal_from_query' ) );
	}

	public static function register_assets() {
		$settings = CPay_UC_Settings::get();

		wp_register_style(
			'cpay-uc-public',
			CPAY_UC_URL . 'assets/css/cpayment-public.css',
			array(),
			CPAY_UC_VERSION
		);

		wp_register_script(
			'cpay-uc-modal',
			CPAY_UC_URL . 'assets/js/cpayment-modal.js',
			array(),
			CPAY_UC_VERSION,
			true
		);

		wp_localize_script(
			'cpay-uc-modal',
			'CPayUCConfig',
			array(
				'apiOrigin'   => esc_url_raw( $settings['api_url'] ),
				'sessionUrl'  => esc_url_raw( rest_url( 'outlawcode-crypto/v1/session' ) ),
				'restNonce'   => wp_create_nonce( 'wp_rest' ),
				'defaultMode' => sanitize_key( $settings['checkout_mode'] ),
				'i18nLoading' => __( 'Opening secure crypto checkout...', 'outlawcode-crypto-checkout' ),
				'i18nPaid'    => __( 'Payment confirmed! Redirecting...', 'outlawcode-crypto-checkout' ),
				'i18nClose'   => __( 'Close checkout', 'outlawcode-crypto-checkout' ),
			)
		);

		if ( 'yes' === $settings['enable_paywall'] || isset( $_GET['cpay_modal_url'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_enqueue_style( 'cpay-uc-public' );
			wp_enqueue_script( 'cpay-uc-modal' );
		}
	}

	public static function register_shortcodes_and_blocks() {
		$settings = CPay_UC_Settings::get();
		if ( 'yes' === $settings['enable_paywall'] ) {
			add_shortcode( 'outlawcode_crypto_button', array( __CLASS__, 'render_button_shortcode' ) );
			add_shortcode( 'outlawcode_crypto_link', array( __CLASS__, 'render_link_shortcode' ) );
			add_shortcode( 'outlawcode_crypto_paywall', array( __CLASS__, 'render_paywall_shortcode' ) );
			add_shortcode( 'outlawcode_crypto_store', array( __CLASS__, 'render_store_shortcode' ) );

			// Legacy shortcode aliases for backward compatibility
			add_shortcode( 'cpayment_button', array( __CLASS__, 'render_button_shortcode' ) );
			add_shortcode( 'cpayment_link', array( __CLASS__, 'render_link_shortcode' ) );
			add_shortcode( 'cpayment_paywall', array( __CLASS__, 'render_paywall_shortcode' ) );
			add_shortcode( 'cpayment_store', array( __CLASS__, 'render_store_shortcode' ) );
		}

		if ( function_exists( 'register_block_type' ) ) {
			wp_register_script(
				'cpay-uc-gutenberg-block',
				CPAY_UC_URL . 'assets/js/cpayment-gutenberg-block.js',
				array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components' ),
				CPAY_UC_VERSION,
				true
			);

			register_block_type(
				'outlawcode/crypto-checkout',
				array(
					'editor_script'   => 'cpay-uc-gutenberg-block',
					'render_callback' => array( __CLASS__, 'render_gutenberg_block' ),
					'attributes'      => array(
						'title'    => array( 'type' => 'string', 'default' => 'Digital Pass' ),
						'amount'   => array( 'type' => 'string', 'default' => '29' ),
						'currency' => array( 'type' => 'string', 'default' => 'USD' ),
						'label'    => array( 'type' => 'string', 'default' => 'Pay with Crypto' ),
						'mode'     => array( 'type' => 'string', 'default' => 'default' ),
						'slug'     => array( 'type' => 'string', 'default' => '' ),
					),
				)
			);
		}
	}

	public static function render_gutenberg_block( $attrs ) {
		$attrs = is_array( $attrs ) ? $attrs : array();
		if ( ! empty( $attrs['slug'] ) ) {
			return self::render_link_shortcode( $attrs );
		}
		return self::render_button_shortcode( $attrs );
	}

	/**
	 * Signs a server-side checkout spec with `wp_salt('auth')` so browser visitors cannot tamper with price, currency, post ID, or role.
	 */
	public static function sign_checkout_spec( array $spec ) {
		ksort( $spec );
		$json    = (string) wp_json_encode( $spec );
		$encoded = bin2hex( $json );
		$sig     = hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
		return $encoded . '.' . $sig;
	}

	public static function verify_checkout_spec( $token ) {
		$parts = explode( '.', sanitize_text_field( (string) $token ), 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return null;
		}
		if ( 0 !== strlen( $parts[0] ) % 2 || ! ctype_xdigit( $parts[0] ) ) {
			return null;
		}

		$expected = hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected, $parts[1] ) ) {
			return null;
		}

		$raw_json = hex2bin( $parts[0] );
		if ( false === $raw_json ) {
			return null;
		}

		$decoded = json_decode( $raw_json, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		return array(
			'source'        => isset( $decoded['source'] ) ? sanitize_key( (string) $decoded['source'] ) : 'wp_button',
			'amount'        => isset( $decoded['amount'] ) ? (float) $decoded['amount'] : 0.0,
			'currency'      => isset( $decoded['currency'] ) ? strtoupper( sanitize_text_field( (string) $decoded['currency'] ) ) : 'USD',
			'title'         => isset( $decoded['title'] ) ? sanitize_text_field( (string) $decoded['title'] ) : '',
			'role'          => isset( $decoded['role'] ) ? sanitize_key( (string) $decoded['role'] ) : '',
			'duration_days' => isset( $decoded['duration_days'] ) ? absint( $decoded['duration_days'] ) : 30,
			'post_id'       => isset( $decoded['post_id'] ) ? absint( $decoded['post_id'] ) : 0,
			'scope'         => ( isset( $decoded['scope'] ) && 'site' === $decoded['scope'] ) ? 'site' : 'post',
			'return_url'    => isset( $decoded['return_url'] ) ? esc_url_raw( (string) $decoded['return_url'] ) : home_url( '/' ),
			'mode'          => ( isset( $decoded['mode'] ) && in_array( $decoded['mode'], array( 'modal', 'redirect' ), true ) ) ? $decoded['mode'] : 'modal',
		);
	}

	public static function render_button_shortcode( $atts ) {
		$settings = CPay_UC_Settings::get();
		$atts     = shortcode_atts(
			array(
				'amount'        => '19',
				'currency'      => 'USD',
				'title'         => get_the_title() ? get_the_title() : get_bloginfo( 'name' ),
				'label'         => $settings['button_label'],
				'mode'          => 'default',
				'role'          => '',
				'duration_days' => '30',
				'return_url'    => '',
			),
			$atts,
			'outlawcode_crypto_button'
		);

		$amount = (float) $atts['amount'];
		if ( $amount <= 0 ) {
			return '';
		}

		$role = sanitize_key( (string) $atts['role'] );
		if ( ! empty( $role ) && ! CPay_UC_Paywall::is_safe_assignable_role( $role ) ) {
			$role = '';
		}

		$mode = in_array( $atts['mode'], array( 'modal', 'redirect' ), true ) ? $atts['mode'] : $settings['checkout_mode'];
		$spec = array(
			'source'        => 'wp_button',
			'amount'        => $amount,
			'currency'      => strtoupper( sanitize_text_field( (string) $atts['currency'] ) ),
			'title'         => sanitize_text_field( (string) $atts['title'] ),
			'role'          => $role,
			'duration_days' => absint( $atts['duration_days'] ),
			'post_id'       => get_the_ID() ? absint( get_the_ID() ) : 0,
			'scope'         => ! empty( $role ) ? 'site' : 'post',
			'return_url'    => ! empty( $atts['return_url'] ) ? esc_url_raw( (string) $atts['return_url'] ) : get_permalink(),
			'mode'          => $mode,
		);

		$signed_token = self::sign_checkout_spec( $spec );

		wp_enqueue_style( 'cpay-uc-public' );
		wp_enqueue_script( 'cpay-uc-modal' );

		return sprintf(
			'<button type="button" class="cpay-uc-btn cpay-uc-session-trigger" data-cpay-spec="%s" data-cpay-mode="%s">%s</button>',
			esc_attr( $signed_token ),
			esc_attr( $mode ),
			esc_html( (string) $atts['label'] )
		);
	}

	public static function render_link_shortcode( $atts ) {
		$settings = CPay_UC_Settings::get();
		$atts     = shortcode_atts(
			array(
				'slug'  => '',
				'label' => $settings['button_label'],
				'mode'  => 'default',
				'ref'   => '',
			),
			$atts,
			'outlawcode_crypto_link'
		);

		$slug = sanitize_title( (string) $atts['slug'] );
		if ( empty( $slug ) ) {
			return '';
		}

		$mode = in_array( $atts['mode'], array( 'modal', 'redirect' ), true ) ? $atts['mode'] : $settings['checkout_mode'];
		$url  = $settings['api_url'] . '/p/' . rawurlencode( $slug );
		if ( ! empty( $atts['ref'] ) ) {
			$url = add_query_arg( 'ref', sanitize_text_field( (string) $atts['ref'] ), $url );
		}

		wp_enqueue_style( 'cpay-uc-public' );
		wp_enqueue_script( 'cpay-uc-modal' );

		return sprintf(
			'<a href="%s" class="cpay-uc-btn cpayment-trigger" data-cpay-slug="%s" data-cpay-mode="%s" data-cpay-ref="%s">%s</a>',
			esc_url( $url ),
			esc_attr( $slug ),
			esc_attr( $mode ),
			esc_attr( (string) $atts['ref'] ),
			esc_html( (string) $atts['label'] )
		);
	}

	public static function render_paywall_shortcode( $atts, $content = null ) {
		$settings = CPay_UC_Settings::get();
		$atts     = shortcode_atts(
			array(
				'amount'        => '19',
				'currency'      => 'USD',
				'title'         => __( 'VIP Member Access', 'outlawcode-crypto-checkout' ),
				'description'   => __( 'Unlock instant access with non-custodial crypto checkout (USDC, USDT, BTC, SOL & more).', 'outlawcode-crypto-checkout' ),
				'label'         => __( 'Unlock with Crypto', 'outlawcode-crypto-checkout' ),
				'duration_days' => '30',
				'scope'         => 'post',
				'role'          => 'cpay_vip',
				'mode'          => 'default',
			),
			$atts,
			'outlawcode_crypto_paywall'
		);

		$post_id = get_the_ID() ? absint( get_the_ID() ) : 0;
		$user_id = get_current_user_id();
		$scope   = 'site' === $atts['scope'] ? 'site' : 'post';
		$role    = sanitize_key( (string) $atts['role'] );
		if ( ! CPay_UC_Paywall::is_safe_assignable_role( $role ) ) {
			$role = 'cpay_vip';
		}

		if ( $user_id > 0 && CPay_UC_Paywall::user_has_access( $user_id, $post_id, $scope, $role ) ) {
			return wp_kses_post( do_shortcode( (string) $content ) );
		}

		wp_enqueue_style( 'cpay-uc-public' );
		wp_enqueue_script( 'cpay-uc-modal' );

		if ( $user_id <= 0 ) {
			$login_url = wp_login_url( get_permalink() );
			return sprintf(
				'<div class="cpay-uc-paywall-card"><div class="cpay-uc-paywall-badge">%s</div><h3 class="cpay-uc-paywall-title">%s</h3><p class="cpay-uc-paywall-desc">%s</p><a class="cpay-uc-btn" href="%s">%s</a></div>',
				esc_html__( 'VIP CRYPTO ACCESS', 'outlawcode-crypto-checkout' ),
				esc_html( (string) $atts['title'] ),
				esc_html__( 'Please sign in to your account first so your unlocked access is saved permanently.', 'outlawcode-crypto-checkout' ),
				esc_url( $login_url ),
				esc_html__( 'Sign In to Unlock', 'outlawcode-crypto-checkout' )
			);
		}

		$mode     = in_array( $atts['mode'], array( 'modal', 'redirect' ), true ) ? $atts['mode'] : $settings['checkout_mode'];
		$currency = strtoupper( sanitize_text_field( (string) $atts['currency'] ) );
		$spec     = array(
			'source'        => 'wp_paywall',
			'amount'        => max( 0.5, (float) $atts['amount'] ),
			'currency'      => $currency,
			'title'         => sanitize_text_field( (string) $atts['title'] ),
			'role'          => 'site' === $scope ? $role : '',
			'duration_days' => absint( $atts['duration_days'] ),
			'post_id'       => $post_id,
			'scope'         => $scope,
			'return_url'    => get_permalink( $post_id ),
			'mode'          => $mode,
		);

		$signed_token = self::sign_checkout_spec( $spec );
		$price_text   = number_format_i18n( (float) $atts['amount'], 2 ) . ' ' . $currency;
		$days         = absint( $atts['duration_days'] );
		$period_text  = $days > 0
			? sprintf( /* translators: %d: days */ __( '%d days access', 'outlawcode-crypto-checkout' ), $days )
			: __( 'Lifetime access', 'outlawcode-crypto-checkout' );

		return sprintf(
			'<div class="cpay-uc-paywall-card"><div class="cpay-uc-paywall-badge">%s · %s</div><h3 class="cpay-uc-paywall-title">%s</h3><p class="cpay-uc-paywall-desc">%s</p><button type="button" class="cpay-uc-btn cpay-uc-session-trigger" data-cpay-spec="%s" data-cpay-mode="%s">%s</button></div>',
			esc_html( $price_text ),
			esc_html( $period_text ),
			esc_html( (string) $atts['title'] ),
			esc_html( (string) $atts['description'] ),
			esc_attr( $signed_token ),
			esc_attr( $mode ),
			esc_html( (string) $atts['label'] )
		);
	}

	public static function render_store_shortcode( $atts ) {
		$settings = CPay_UC_Settings::get();
		$atts     = shortcode_atts(
			array(
				'handle' => $settings['store_handle'],
				'height' => '860',
			),
			$atts,
			'outlawcode_crypto_store'
		);

		$handle = sanitize_title( (string) $atts['handle'] );
		if ( empty( $handle ) ) {
			return '';
		}

		$height    = max( 420, min( 2400, absint( $atts['height'] ) ) );
		$store_url = $settings['api_url'] . '/store/' . rawurlencode( $handle ) . '?embed=1';

		return sprintf(
			'<div class="cpay-uc-store-embed"><iframe src="%s" style="width:100%%;height:%dpx;border:1px solid #E4E0D6;border-radius:24px;background:#F5F3EE;" loading="lazy" allow="clipboard-write; payment"></iframe></div>',
			esc_url( $store_url ),
			absint( $height )
		);
	}

	public static function register_session_route() {
		$route_args = array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'handle_create_session' ),
			'permission_callback' => '__return_true', // Protected via HMAC-signed spec token
		);

		register_rest_route( 'outlawcode-crypto/v1', '/session', $route_args );
		register_rest_route( 'cpayment/v1', '/session', $route_args );
	}

	public static function handle_create_session( WP_REST_Request $request ) {
		$params     = $request->get_json_params();
		$spec_token = ( is_array( $params ) && ! empty( $params['spec'] ) )
			? sanitize_text_field( (string) $params['spec'] )
			: '';
		$spec       = self::verify_checkout_spec( $spec_token );

		if ( ! $spec ) {
			return new WP_REST_Response( array( 'error' => 'Invalid or expired checkout specification.' ), 403 );
		}

		$user_id = get_current_user_id();
		if ( 'wp_paywall' === $spec['source'] && $user_id <= 0 ) {
			return new WP_REST_Response( array( 'error' => 'Please sign in before unlocking VIP content.' ), 401 );
		}

		$user        = $user_id > 0 ? get_userdata( $user_id ) : null;
		$email       = ( $user && is_email( $user->user_email ) ) ? sanitize_email( $user->user_email ) : '';
		$session_key = wp_generate_password( 20, false, false );

		$created = CPay_UC_API::create_invoice(
			array(
				'title'             => $spec['title'],
				'amount'            => (float) $spec['amount'],
				'currency'          => $spec['currency'],
				'external_order_id' => 'wp_' . $session_key,
				'customer_email'    => $email,
				'return_url'        => $spec['return_url'],
				'source'            => $spec['source'],
				'metadata'          => array(
					'wpSessionKey' => $session_key,
					'wpUserId'     => $user_id,
					'wpPostId'     => absint( $spec['post_id'] ),
				),
			)
		);

		if ( is_wp_error( $created ) ) {
			return new WP_REST_Response( array( 'error' => sanitize_text_field( $created->get_error_message() ) ), 400 );
		}

		set_transient(
			'cpay_uc_sess_' . $session_key,
			array(
				'invoice_id'    => sanitize_text_field( $created['id'] ),
				'expected_usd'  => (float) $created['net_usd'],
				'user_id'       => absint( $user_id ),
				'post_id'       => absint( $spec['post_id'] ),
				'duration_days' => absint( $spec['duration_days'] ),
				'scope'         => sanitize_key( $spec['scope'] ),
				'role'          => sanitize_key( $spec['role'] ),
			),
			2 * DAY_IN_SECONDS
		);

		return new WP_REST_Response(
			array(
				'ok'          => true,
				'invoiceId'   => $created['id'],
				'checkoutUrl' => $created['checkout_url'],
				'embedUrl'    => $created['embed_url'],
				'returnUrl'   => $spec['return_url'],
				'mode'        => $spec['mode'],
			),
			200
		);
	}

	public static function maybe_render_auto_modal_from_query() {
		if ( empty( $_GET['cpay_modal_url'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$embed_url  = esc_url_raw( wp_unslash( $_GET['cpay_modal_url'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$return_url = ! empty( $_GET['cpay_return'] ) ? esc_url_raw( wp_unslash( $_GET['cpay_return'] ) ) : home_url( '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! CPay_UC_Settings::verify_checkout_origin( $embed_url ) ) {
			return;
		}

		printf(
			'<div id="cpay-uc-auto-modal" data-embed-url="%s" data-return-url="%s" style="display:none;"></div>',
			esc_url( $embed_url ),
			esc_url( $return_url )
		);
	}

	public static function build_adapter_redirect_target( array $created, $return_url ) {
		$settings = CPay_UC_Settings::get();
		if ( 'modal' === $settings['checkout_mode'] ) {
			return add_query_arg(
				array(
					'cpay_modal_url' => $created['embed_url'],
					'cpay_return'    => $return_url,
				),
				home_url( '/' )
			);
		}
		return $created['checkout_url'];
	}

	public static function register_elementor_widget( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		require_once CPAY_UC_DIR . 'includes/class-cpay-uc-elementor-widget.php';
		if ( class_exists( 'CPay_UC_Elementor_Widget' ) ) {
			$widgets_manager->register( new CPay_UC_Elementor_Widget() );
		}
	}
}
