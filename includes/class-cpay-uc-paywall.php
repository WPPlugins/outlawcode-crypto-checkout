<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Paywall {

	const BLOCKED_PRIVILEGED_ROLES = array(
		'administrator',
		'editor',
		'author',
		'shop_manager',
		'super_admin',
	);

	public static function init() {
		add_action( 'cpayment_process_webhook_wp_paywall', array( __CLASS__, 'handle_webhook' ), 10, 3 );
		add_action( 'cpayment_process_webhook_wp_button', array( __CLASS__, 'handle_webhook' ), 10, 3 );
		add_action( 'cpay_uc_daily_role_cleanup', array( __CLASS__, 'cleanup_expired_roles' ) );
	}

	public static function ensure_vip_role() {
		if ( ! get_role( 'cpay_vip' ) ) {
			add_role(
				'cpay_vip',
				__( 'CPayment VIP Member', 'outlawcode-crypto-checkout' ),
				array( 'read' => true )
			);
		}
	}

	public static function is_safe_assignable_role( $role ) {
		$role = sanitize_key( (string) $role );
		if ( empty( $role ) ) {
			return false;
		}
		if ( in_array( $role, self::BLOCKED_PRIVILEGED_ROLES, true ) ) {
			return false;
		}
		$role_obj = get_role( $role );
		if ( ! $role_obj ) {
			return 'cpay_vip' === $role;
		}
		if ( $role_obj->has_cap( 'manage_options' ) || $role_obj->has_cap( 'edit_others_posts' ) || $role_obj->has_cap( 'manage_woocommerce' ) ) {
			return false;
		}
		return true;
	}

	public static function user_has_access( $user_id, $post_id = 0, $scope = 'post', $required_role = 'cpay_vip' ) {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$now = time();

		// 1. Check active site-wide VIP expiry timestamp
		$site_exp = (int) get_user_meta( $user_id, '_cpay_uc_vip_expires_at', true );
		if ( $site_exp > $now ) {
			return true;
		}

		// 2. Check per-post unlock map
		if ( 'post' === $scope && $post_id > 0 ) {
			$unlocked = get_user_meta( $user_id, '_cpay_uc_unlocked_posts', true );
			if ( is_array( $unlocked ) && isset( $unlocked[ $post_id ] ) ) {
				$exp = (int) $unlocked[ $post_id ];
				if ( 0 === $exp || $exp > $now ) {
					return true;
				}
			}
		}

		// 3. Check custom role if not expired
		if ( ! empty( $required_role ) && 'site' === $scope ) {
			$user = get_userdata( $user_id );
			if ( $user && in_array( $required_role, (array) $user->roles, true ) && ( 0 === $site_exp || $site_exp > $now ) ) {
				return true;
			}
		}

		return false;
	}

	public static function handle_webhook( $event_type, array $data, array $metadata ) {
		if ( 'invoice.paid' !== $event_type ) {
			return;
		}

		$session_key = isset( $metadata['wpSessionKey'] ) ? sanitize_text_field( (string) $metadata['wpSessionKey'] ) : '';
		if ( empty( $session_key ) ) {
			return;
		}

		$pending = get_transient( 'cpay_uc_sess_' . $session_key );
		if ( ! is_array( $pending ) ) {
			return;
		}

		$expected_inv = isset( $pending['invoice_id'] ) ? (string) $pending['invoice_id'] : '';
		$incoming_inv = isset( $data['invoiceId'] ) ? (string) $data['invoiceId'] : '';
		if ( empty( $expected_inv ) || ! hash_equals( $expected_inv, $incoming_inv ) ) {
			return;
		}

		$expected_usd = isset( $pending['expected_usd'] ) ? (float) $pending['expected_usd'] : 0.0;
		if ( ! CPay_UC_Webhook::verify_paid_usd_cents( $data, $expected_usd ) ) {
			return;
		}

		$user_id       = isset( $pending['user_id'] ) ? absint( $pending['user_id'] ) : 0;
		$post_id       = isset( $pending['post_id'] ) ? absint( $pending['post_id'] ) : 0;
		$duration_days = isset( $pending['duration_days'] ) ? absint( $pending['duration_days'] ) : 30;
		$scope         = isset( $pending['scope'] ) ? sanitize_key( (string) $pending['scope'] ) : 'post';
		$assign_role   = isset( $pending['role'] ) ? sanitize_key( (string) $pending['role'] ) : '';

		if ( $user_id > 0 ) {
			$expires_at = $duration_days > 0 ? ( time() + ( $duration_days * DAY_IN_SECONDS ) ) : 0;

			if ( $post_id > 0 && 'post' === $scope ) {
				$unlocked = get_user_meta( $user_id, '_cpay_uc_unlocked_posts', true );
				if ( ! is_array( $unlocked ) ) {
					$unlocked = array();
				}
				$unlocked[ $post_id ] = $expires_at;
				update_user_meta( $user_id, '_cpay_uc_unlocked_posts', $unlocked );
			}

			if ( 'site' === $scope || ! empty( $assign_role ) ) {
				$current_exp = (int) get_user_meta( $user_id, '_cpay_uc_vip_expires_at', true );
				$base_time   = max( time(), $current_exp );
				$next_exp    = $duration_days > 0 ? ( $base_time + ( $duration_days * DAY_IN_SECONDS ) ) : ( time() + ( 3650 * DAY_IN_SECONDS ) );
				update_user_meta( $user_id, '_cpay_uc_vip_expires_at', $next_exp );

				if ( ! empty( $assign_role ) && self::is_safe_assignable_role( $assign_role ) ) {
					self::ensure_vip_role();
					$user = get_userdata( $user_id );
					if ( $user ) {
						$user->add_role( $assign_role );
						update_user_meta( $user_id, '_cpay_uc_vip_role', $assign_role );
					}
				}
			}
		}

		delete_transient( 'cpay_uc_sess_' . $session_key );
	}

	public static function cleanup_expired_roles() {
		$now   = time();
		$users = get_users(
			array(
				'meta_key'     => '_cpay_uc_vip_expires_at',
				'meta_value'   => $now,
				'meta_compare' => '<=',
				'meta_type'    => 'NUMERIC',
				'number'       => 200,
			)
		);

		foreach ( $users as $user ) {
			$exp = (int) get_user_meta( $user->ID, '_cpay_uc_vip_expires_at', true );
			if ( $exp > 0 && $exp <= $now ) {
				$assigned_role = sanitize_key( (string) get_user_meta( $user->ID, '_cpay_uc_vip_role', true ) );
				if ( ! empty( $assigned_role ) && self::is_safe_assignable_role( $assigned_role ) ) {
					$user->remove_role( $assigned_role );
				}
				delete_user_meta( $user->ID, '_cpay_uc_vip_expires_at' );
				delete_user_meta( $user->ID, '_cpay_uc_vip_role' );
			}
		}
	}
}
