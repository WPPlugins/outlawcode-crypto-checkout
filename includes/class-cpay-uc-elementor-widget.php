<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	return;
}

class CPay_UC_Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'outlawcode_crypto_checkout_button';
	}

	public function get_title() {
		return __( 'Outlawcode Crypto Checkout', 'outlawcode-crypto-checkout' );
	}

	public function get_icon() {
		return 'eicon-lock-user';
	}

	public function get_categories() {
		return array( 'general' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'content_section',
			array(
				'label' => __( 'Crypto Checkout Settings', 'outlawcode-crypto-checkout' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'title',
			array(
				'label'   => __( 'Product / Plan Title', 'outlawcode-crypto-checkout' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => 'VIP Pass',
			)
		);

		$this->add_control(
			'amount',
			array(
				'label'   => __( 'Price', 'outlawcode-crypto-checkout' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => '29',
			)
		);

		$this->add_control(
			'currency',
			array(
				'label'   => __( 'Currency (USD, VND, EUR...)', 'outlawcode-crypto-checkout' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => 'USD',
			)
		);

		$this->add_control(
			'slug',
			array(
				'label'       => __( 'Or Payment Link Slug (optional)', 'outlawcode-crypto-checkout' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'placeholder' => 'e.g. pro-license',
			)
		);

		$this->add_control(
			'label',
			array(
				'label'   => __( 'Button Text', 'outlawcode-crypto-checkout' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => 'Pay with Crypto',
			)
		);

		$this->add_control(
			'mode',
			array(
				'label'   => __( 'Checkout Experience', 'outlawcode-crypto-checkout' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'default',
				'options' => array(
					'default'  => __( 'Use Plugin Default Setting', 'outlawcode-crypto-checkout' ),
					'modal'    => __( 'In-Page Modal Popup', 'outlawcode-crypto-checkout' ),
					'redirect' => __( 'Hosted Page Redirect', 'outlawcode-crypto-checkout' ),
				),
			)
		);

		$this->end_controls_section();
	}

	protected function render() {
		$s            = $this->get_settings_for_display();
		$allowed_html = array(
			'button' => array(
				'type'           => true,
				'class'          => true,
				'data-cpay-spec' => true,
				'data-cpay-mode' => true,
			),
			'a'      => array(
				'href'           => true,
				'class'          => true,
				'data-cpay-slug' => true,
				'data-cpay-mode' => true,
				'data-cpay-ref'  => true,
			),
		);

		if ( ! empty( $s['slug'] ) ) {
			echo wp_kses(
				CPay_UC_Universal::render_link_shortcode(
					array(
						'slug'  => sanitize_title( (string) $s['slug'] ),
						'label' => sanitize_text_field( (string) $s['label'] ),
						'mode'  => sanitize_key( (string) $s['mode'] ),
					)
				),
				$allowed_html
			);
			return;
		}

		echo wp_kses(
			CPay_UC_Universal::render_button_shortcode(
				array(
					'title'    => sanitize_text_field( (string) $s['title'] ),
					'amount'   => sanitize_text_field( (string) $s['amount'] ),
					'currency' => sanitize_text_field( (string) $s['currency'] ),
					'label'    => sanitize_text_field( (string) $s['label'] ),
					'mode'     => sanitize_key( (string) $s['mode'] ),
				)
			),
			$allowed_html
		);
	}
}
