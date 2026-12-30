<?php
/**
 * Plugin Name:       Outlawcode Crypto Checkout
 * Plugin URI:        https://cpayment.app/wordpress
 * Description:       Direct-to-wallet multi-chain crypto checkout (USDT, USDC, BTC, Lightning, SOL, ETH, BNB & custom tokens) with 0% fee. Auto-integrates with WooCommerce (Blocks + HPOS + Subscriptions), Easy Digital Downloads, Paid Memberships Pro, MemberPress, LearnPress, LifterLMS, GiveWP, plus standalone Shortcodes, Blocks & VIP Content Paywall.
 * Version:           2.0.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Outlawcode
 * Author URI:        https://cpayment.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       outlawcode-crypto-checkout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CPAY_UC_VERSION', '2.0.1' );
define( 'CPAY_UC_FILE', __FILE__ );
define( 'CPAY_UC_DIR', plugin_dir_path( __FILE__ ) );
define( 'CPAY_UC_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'CPAY_UC_DEFAULT_API_URL' ) ) {
	define( 'CPAY_UC_DEFAULT_API_URL', 'https://cpayment.app' );
}

require_once CPAY_UC_DIR . 'includes/class-cpay-uc-settings.php';
require_once CPAY_UC_DIR . 'includes/class-cpay-uc-api.php';
require_once CPAY_UC_DIR . 'includes/class-cpay-uc-webhook.php';
require_once CPAY_UC_DIR . 'includes/class-cpay-uc-paywall.php';
require_once CPAY_UC_DIR . 'includes/class-cpay-uc-universal.php';
require_once CPAY_UC_DIR . 'includes/class-cpay-uc-admin.php';

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) & Cart/Checkout Blocks compatibility.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CPAY_UC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CPAY_UC_FILE, true );
		}
	}
);

/**
 * Activation hook: ensure custom VIP role & daily expiry cron exist.
 */
register_activation_hook(
	CPAY_UC_FILE,
	function () {
		CPay_UC_Paywall::ensure_vip_role();
		if ( ! wp_next_scheduled( 'cpay_uc_daily_role_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cpay_uc_daily_role_cleanup' );
		}
	}
);

register_deactivation_hook(
	CPAY_UC_FILE,
	function () {
		$ts = wp_next_scheduled( 'cpay_uc_daily_role_cleanup' );
		if ( $ts ) {
			wp_unschedule_event( $ts, 'cpay_uc_daily_role_cleanup' );
		}
	}
);

/**
 * Bootstrap core services and auto-detect all installed commerce, membership, LMS & donation plugins.
 */
add_action(
	'plugins_loaded',
	function () {
		CPay_UC_Webhook::init();
		CPay_UC_Paywall::init();
		CPay_UC_Universal::init();
		CPay_UC_Admin::init();

		$settings = CPay_UC_Settings::get();

		// 1. WooCommerce (+ WooCommerce Subscriptions + Gutenberg Blocks)
		if ( 'yes' === $settings['enable_woocommerce'] && class_exists( 'WC_Payment_Gateway' ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-woocommerce.php';
			CPay_UC_Adapter_WooCommerce::init();
		}

		// 2. Easy Digital Downloads (EDD v2 & v3)
		if ( 'yes' === $settings['enable_edd'] && ( class_exists( 'Easy_Digital_Downloads' ) || function_exists( 'EDD' ) ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-edd.php';
			CPay_UC_Adapter_EDD::init();
		}

		// 3. Paid Memberships Pro (PMPro)
		if ( 'yes' === $settings['enable_pmpro'] && ( defined( 'PMPRO_VERSION' ) || class_exists( 'PMProGateway' ) ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-pmpro.php';
			CPay_UC_Adapter_PMPro::init();
		}

		// 4. MemberPress
		if ( 'yes' === $settings['enable_memberpress'] && ( defined( 'MEPR_VERSION' ) || class_exists( 'MeprBaseRealGateway' ) ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-memberpress.php';
			CPay_UC_Adapter_MemberPress::init();
		}

		// 5. LearnPress LMS
		if ( 'yes' === $settings['enable_learnpress'] && ( class_exists( 'LearnPress' ) || class_exists( 'LP_Gateway_Abstract' ) ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-learnpress.php';
			CPay_UC_Adapter_LearnPress::init();
		}

		// 6. LifterLMS
		if ( 'yes' === $settings['enable_lifterlms'] && class_exists( 'LLMS_Payment_Gateway' ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-lifterlms.php';
			CPay_UC_Adapter_LifterLMS::init();
		}

		// 7. GiveWP Donations
		if ( 'yes' === $settings['enable_givewp'] && ( class_exists( 'Give' ) || function_exists( 'give_register_gateway' ) ) ) {
			require_once CPAY_UC_DIR . 'includes/adapters/class-cpay-uc-adapter-givewp.php';
			CPay_UC_Adapter_GiveWP::init();
		}
	},
	12
);

/**
 * Add direct "Settings" link on the Plugins list row.
 */
add_filter(
	'plugin_action_links_' . plugin_basename( CPAY_UC_FILE ),
	function ( $links ) {
		$url     = admin_url( 'admin.php?page=outlawcode-crypto-checkout' );
		$setting = '<a href="' . esc_url( $url ) . '" style="font-weight:700;">' . esc_html__( 'Settings & Connect', 'outlawcode-crypto-checkout' ) . '</a>';
		array_unshift( $links, $setting );
		return $links;
	}
);
