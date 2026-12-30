<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPay_UC_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_admin_actions' ) );
	}

	public static function register_menu() {
		add_menu_page(
			__( 'Outlawcode Crypto Checkout', 'outlawcode-crypto-checkout' ),
			__( 'Outlawcode Crypto', 'outlawcode-crypto-checkout' ),
			'manage_options',
			'outlawcode-crypto-checkout',
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-money-alt',
			56
		);
	}

	public static function handle_admin_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 1. Save Settings
		if ( isset( $_POST['cpay_uc_save_settings'] ) ) {
			check_admin_referer( 'cpay_uc_save_settings_nonce' );
			$raw = isset( $_POST['cpay_uc'] ) && is_array( $_POST['cpay_uc'] )
				? map_deep( wp_unslash( $_POST['cpay_uc'] ), 'sanitize_textarea_field' )
				: array();
			CPay_UC_Settings::update( $raw );
			add_settings_error( 'cpay_uc_messages', 'cpay_saved', __( 'Settings saved.', 'outlawcode-crypto-checkout' ), 'updated' );
		}

		// 2. 1-Click Pairing Token Exchange
		if ( isset( $_POST['cpay_uc_pair_submit'] ) ) {
			check_admin_referer( 'cpay_uc_pair_nonce' );
			$token   = isset( $_POST['cpay_pairing_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cpay_pairing_token'] ) ) : '';
			$api_url = isset( $_POST['cpay_pairing_api_url'] ) ? esc_url_raw( wp_unslash( $_POST['cpay_pairing_api_url'] ) ) : '';
			$paired  = CPay_UC_API::pair_with_token( $token, $api_url );
			if ( is_wp_error( $paired ) ) {
				add_settings_error( 'cpay_uc_messages', 'cpay_pair_err', $paired->get_error_message(), 'error' );
			} else {
				$biz = isset( $paired['businessName'] ) ? sanitize_text_field( (string) $paired['businessName'] ) : 'Workspace';
				/* translators: %s: business name */
				add_settings_error( 'cpay_uc_messages', 'cpay_pair_ok', sprintf( __( 'Connected to CPayment workspace "%s"!', 'outlawcode-crypto-checkout' ), $biz ), 'updated' );
			}
		}

		// 3. Test Connection
		if ( isset( $_POST['cpay_uc_test_connection'] ) ) {
			check_admin_referer( 'cpay_uc_test_nonce' );
			$ping = CPay_UC_API::ping();
			if ( is_wp_error( $ping ) ) {
				add_settings_error( 'cpay_uc_messages', 'cpay_ping_err', $ping->get_error_message(), 'error' );
			} else {
				$msg = sprintf(
					/* translators: 1: business name, 2: plan, 3: wallet count, 4: token count */
					__( 'Connection verified: %1$s (%2$s plan · %3$d active wallet networks · %4$d enabled coins).', 'outlawcode-crypto-checkout' ),
					isset( $ping['businessName'] ) ? $ping['businessName'] : 'Merchant',
					isset( $ping['plan'] ) ? $ping['plan'] : 'PRO',
					isset( $ping['activeWalletFamilies'] ) && is_array( $ping['activeWalletFamilies'] ) ? count( $ping['activeWalletFamilies'] ) : 0,
					isset( $ping['enabledTokensCount'] ) ? (int) $ping['enabledTokensCount'] : 0
				);
				add_settings_error( 'cpay_uc_messages', 'cpay_ping_ok', $msg, 'updated' );
			}
		}
	}

	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s            = CPay_UC_Settings::get();
		$integrations = CPay_UC_Settings::get_detected_integrations();
		$conn_status  = get_option( 'cpay_uc_connection_status', array() );
		$logs         = get_option( CPay_UC_Webhook::LOG_OPTION_KEY, array() );
		$webhook_url  = CPay_UC_Settings::get_webhook_url();
		$configured   = CPay_UC_Settings::is_configured();
		?>
		<div class="wrap" style="max-width:1080px;">
			<h1 style="display:flex;align-items:center;gap:10px;font-weight:800;">
				<span>Outlawcode Crypto Checkout</span>
				<span style="font-size:12px;padding:3px 10px;border-radius:999px;background:#121211;color:#fff;font-weight:700;">v<?php echo esc_html( CPAY_UC_VERSION ); ?></span>
				<?php if ( $configured ) : ?>
					<span style="font-size:12px;padding:3px 10px;border-radius:999px;background:#e6f6ee;color:#057a55;border:1px solid #a7e3c5;font-weight:700;">Connected</span>
				<?php else : ?>
					<span style="font-size:12px;padding:3px 10px;border-radius:999px;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;font-weight:700;">Setup Required</span>
				<?php endif; ?>
			</h1>
			<p style="color:#5e5c56;margin-top:4px;">
				<?php esc_html_e( 'Accept USDT, USDC, BTC, Lightning, SOL, ETH, BNB & custom tokens directly to your own wallets — 0% percentage commission.', 'outlawcode-crypto-checkout' ); ?>
			</p>

			<?php settings_errors( 'cpay_uc_messages' ); ?>

			<!-- 1-Click Connect Card -->
			<div style="background:#fff;border:1px solid #e4e0d6;border-radius:16px;padding:20px 24px;margin-top:18px;">
				<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;">
					<div>
						<h2 style="margin:0;font-size:16px;font-weight:800;"><?php esc_html_e( 'Quick 1-Click Pairing (Recommended)', 'outlawcode-crypto-checkout' ); ?></h2>
						<p style="margin:4px 0 0;color:#5e5c56;font-size:13px;">
							<?php esc_html_e( 'Open CPayment Dashboard → API & Webhooks → click "Generate WordPress Pairing Code" and paste it below. Connects API Key & Webhook Secret automatically without breaking other sites.', 'outlawcode-crypto-checkout' ); ?>
						</p>
					</div>
					<a href="<?php echo esc_url( $s['api_url'] . '/dashboard/developers' ); ?>" target="_blank" rel="noopener noreferrer" class="button">
						<?php esc_html_e( 'Open CPayment Dashboard ↗', 'outlawcode-crypto-checkout' ); ?>
					</a>
				</div>
				<form method="post" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:14px;align-items:center;">
					<?php wp_nonce_field( 'cpay_uc_pair_nonce' ); ?>
					<input type="url" name="cpay_pairing_api_url" value="<?php echo esc_attr( $s['api_url'] ); ?>" placeholder="https://cpayment.app" style="width:220px;" required />
					<input type="text" name="cpay_pairing_token" placeholder="cpay_pair_..." style="flex:1;min-width:260px;font-family:monospace;" required />
					<button type="submit" name="cpay_uc_pair_submit" class="button button-primary">
						<?php esc_html_e( 'Pair WordPress Site', 'outlawcode-crypto-checkout' ); ?>
					</button>
				</form>
				<?php if ( is_array( $conn_status ) && ! empty( $conn_status['businessName'] ) ) : ?>
					<p style="margin:10px 0 0;font-size:12px;color:#057a55;font-family:monospace;">
						✓ <?php echo esc_html( $conn_status['businessName'] . ' · Plan: ' . ( isset( $conn_status['plan'] ) ? $conn_status['plan'] : 'PRO' ) . ' · Active coins: ' . ( isset( $conn_status['enabledTokensCount'] ) ? (int) $conn_status['enabledTokensCount'] : 0 ) ); ?>
					</p>
				<?php endif; ?>
			</div>

			<!-- Main Configuration Form -->
			<form method="post" style="margin-top:18px;">
				<?php wp_nonce_field( 'cpay_uc_save_settings_nonce' ); ?>

				<div style="background:#fff;border:1px solid #e4e0d6;border-radius:16px;padding:20px 24px;">
					<h2 style="margin-top:0;font-size:16px;font-weight:800;"><?php esc_html_e( 'Checkout Experience & Credentials', 'outlawcode-crypto-checkout' ); ?></h2>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label><?php esc_html_e( 'Checkout Display Mode', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<fieldset>
									<label style="display:block;margin-bottom:8px;font-weight:600;">
										<input type="radio" name="cpay_uc[checkout_mode]" value="modal" <?php checked( $s['checkout_mode'], 'modal' ); ?> />
										<?php esc_html_e( 'In-Page Modal Popup (Recommended — buyers pay inside an overlay right on your WordPress page)', 'outlawcode-crypto-checkout' ); ?>
									</label>
									<label style="display:block;font-weight:600;">
										<input type="radio" name="cpay_uc[checkout_mode]" value="redirect" <?php checked( $s['checkout_mode'], 'redirect' ); ?> />
										<?php esc_html_e( 'Hosted Page Redirect (Redirects buyer to full-page checkout on cpayment.app and returns after payment)', 'outlawcode-crypto-checkout' ); ?>
									</label>
									<p class="description"><?php esc_html_e( 'Applies as default across WooCommerce, EDD, Memberships, LMS & Shortcodes. Individual buttons/blocks can also override mode="modal" or mode="redirect".', 'outlawcode-crypto-checkout' ); ?></p>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cpay_api_url"><?php esc_html_e( 'CPayment Server URL', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<input id="cpay_api_url" type="url" name="cpay_uc[api_url]" value="<?php echo esc_attr( $s['api_url'] ); ?>" class="regular-text" required />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cpay_api_key"><?php esc_html_e( 'Secret API Key', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<input id="cpay_api_key" type="password" name="cpay_uc[api_key]" value="<?php echo esc_attr( $s['api_key'] ); ?>" class="regular-text" autocomplete="off" placeholder="cpay_live_... or cpay_wp1...." />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cpay_wh_sec"><?php esc_html_e( 'Webhook HMAC Secret', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<input id="cpay_wh_sec" type="password" name="cpay_uc[webhook_secret]" value="<?php echo esc_attr( $s['webhook_secret'] ); ?>" class="regular-text" autocomplete="off" placeholder="whsec_..." />
								<p class="description">
									<?php esc_html_e( 'Site Webhook Endpoint (auto-sent per invoice — supports multiple WordPress sites on 1 account):', 'outlawcode-crypto-checkout' ); ?>
									<code><?php echo esc_html( $webhook_url ); ?></code>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cpay_gw_title"><?php esc_html_e( 'Payment Method Title', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<input id="cpay_gw_title" type="text" name="cpay_uc[gateway_title]" value="<?php echo esc_attr( $s['gateway_title'] ); ?>" class="large-text" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cpay_gw_desc"><?php esc_html_e( 'Checkout Description', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<textarea id="cpay_gw_desc" name="cpay_uc[gateway_description]" rows="2" class="large-text"><?php echo esc_textarea( $s['gateway_description'] ); ?></textarea>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cpay_store_handle"><?php esc_html_e( 'Default Storefront Handle', 'outlawcode-crypto-checkout' ); ?></label></th>
							<td>
								<input id="cpay_store_handle" type="text" name="cpay_uc[store_handle]" value="<?php echo esc_attr( $s['store_handle'] ); ?>" class="regular-text" placeholder="your-store" />
								<p class="description"><?php esc_html_e( 'Used by [cpayment_store] when no handle attribute is passed.', 'outlawcode-crypto-checkout' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Sandbox / Uninstall', 'outlawcode-crypto-checkout' ); ?></th>
							<td>
								<label style="display:block;margin-bottom:6px;">
									<input type="checkbox" name="cpay_uc[allow_test_mode]" value="yes" <?php checked( $s['allow_test_mode'], 'yes' ); ?> />
									<?php esc_html_e( 'Accept CPayment Test Mode ($0 Sandbox Simulator) webhooks for staging tests', 'outlawcode-crypto-checkout' ); ?>
								</label>
								<label style="display:block;">
									<input type="checkbox" name="cpay_uc[delete_on_uninstall]" value="yes" <?php checked( $s['delete_on_uninstall'], 'yes' ); ?> />
									<?php esc_html_e( 'Remove saved API credentials when uninstalling this plugin', 'outlawcode-crypto-checkout' ); ?>
								</label>
							</td>
						</tr>
					</table>

					<h2 style="margin-top:24px;font-size:16px;font-weight:800;"><?php esc_html_e( 'Auto-Detected Commerce, Membership & LMS Integrations', 'outlawcode-crypto-checkout' ); ?></h2>
					<p style="color:#5e5c56;font-size:13px;margin-top:4px;">
						<?php esc_html_e( 'Installed plugins are automatically bridged with multi-fiat conversion (USD, VND, EUR, JPY, etc.) and signed HMAC webhooks.', 'outlawcode-crypto-checkout' ); ?>
					</p>

					<table class="widefat striped" style="margin-top:10px;border-radius:10px;overflow:hidden;">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Enable', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Integration', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Category', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Status on This Site', 'outlawcode-crypto-checkout' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $integrations as $slug => $info ) : ?>
								<tr>
									<td style="width:60px;">
										<input type="checkbox" name="cpay_uc[<?php echo esc_attr( $info['opt_key'] ); ?>]" value="yes" <?php checked( $info['enabled'], true ); ?> />
									</td>
									<td><strong><?php echo esc_html( $info['label'] ); ?></strong></td>
									<td><code><?php echo esc_html( $info['category'] ); ?></code></td>
									<td>
										<?php if ( $info['installed'] && $info['enabled'] ) : ?>
											<span style="color:#057a55;font-weight:700;">● <?php esc_html_e( 'Detected & Active', 'outlawcode-crypto-checkout' ); ?></span>
										<?php elseif ( $info['installed'] ) : ?>
											<span style="color:#92400e;font-weight:600;">○ <?php esc_html_e( 'Installed (Paused)', 'outlawcode-crypto-checkout' ); ?></span>
										<?php else : ?>
											<span style="color:#6b7280;"><?php esc_html_e( 'Auto-activates when installed', 'outlawcode-crypto-checkout' ); ?></span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<p class="submit" style="margin-bottom:0;">
						<button type="submit" name="cpay_uc_save_settings" class="button button-primary button-large">
							<?php esc_html_e( 'Save All Settings', 'outlawcode-crypto-checkout' ); ?>
						</button>
					</p>
				</div>
			</form>

			<!-- Connection Test Form -->
			<form method="post" style="margin-top:12px;">
				<?php wp_nonce_field( 'cpay_uc_test_nonce' ); ?>
				<button type="submit" name="cpay_uc_test_connection" class="button">
					<?php esc_html_e( 'Test API Connection Now', 'outlawcode-crypto-checkout' ); ?>
				</button>
			</form>

			<!-- Universal Shortcode & Block Quick Reference -->
			<div style="background:#fff;border:1px solid #e4e0d6;border-radius:16px;padding:20px 24px;margin-top:20px;">
				<h2 style="margin-top:0;font-size:16px;font-weight:800;"><?php esc_html_e( 'Universal Shortcodes, Blocks & Elementor Reference (Works Without Any Cart Plugin)', 'outlawcode-crypto-checkout' ); ?></h2>
				<ul style="line-height:1.8;font-size:13px;color:#121211;">
					<li><strong><?php esc_html_e( 'Instant Checkout Button (any currency + optional WP Role upgrade):', 'outlawcode-crypto-checkout' ); ?></strong><br/>
						<code>[outlawcode_crypto_button amount="29" currency="USD" title="Pro Ebook" mode="modal" label="Buy with Crypto"]</code></li>
					<li><strong><?php esc_html_e( 'VIP Content & Membership Role Paywall:', 'outlawcode-crypto-checkout' ); ?></strong><br/>
						<code>[outlawcode_crypto_paywall amount="19" currency="USD" duration_days="30" scope="site" role="cpay_vip"] Your VIP member content here [/outlawcode_crypto_paywall]</code></li>
					<li><strong><?php esc_html_e( 'Existing Payment Link:', 'outlawcode-crypto-checkout' ); ?></strong><br/>
						<code>[outlawcode_crypto_link slug="pro-plan" mode="modal" label="Subscribe with Crypto"]</code></li>
					<li><strong><?php esc_html_e( 'Embed Full Visual Storefront:', 'outlawcode-crypto-checkout' ); ?></strong><br/>
						<code>[outlawcode_crypto_store handle="your-store" height="860"]</code></li>
					<li><strong><?php esc_html_e( 'Flatsome / Divi / Bricks Any-Button Trigger:', 'outlawcode-crypto-checkout' ); ?></strong>
						<?php esc_html_e( 'Add class', 'outlawcode-crypto-checkout' ); ?> <code>cpayment-trigger</code> <?php esc_html_e( 'and attribute', 'outlawcode-crypto-checkout' ); ?> <code>data-cpay-slug="your-slug"</code>.</li>
				</ul>
			</div>

			<!-- Recent Webhook Logs -->
			<div style="background:#fff;border:1px solid #e4e0d6;border-radius:16px;padding:20px 24px;margin-top:20px;">
				<h2 style="margin-top:0;font-size:16px;font-weight:800;"><?php esc_html_e( 'Recent Signed Webhook Events', 'outlawcode-crypto-checkout' ); ?></h2>
				<?php if ( empty( $logs ) || ! is_array( $logs ) ) : ?>
					<p style="color:#5e5c56;font-size:13px;margin:0;"><?php esc_html_e( 'No webhook events received yet.', 'outlawcode-crypto-checkout' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Time', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Event', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Adapter', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Invoice ID', 'outlawcode-crypto-checkout' ); ?></th>
								<th><?php esc_html_e( 'Details', 'outlawcode-crypto-checkout' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( array_slice( $logs, 0, 10 ) as $row ) : ?>
								<tr>
									<td><code><?php echo esc_html( isset( $row['time'] ) ? $row['time'] : '' ); ?></code></td>
									<td><strong><?php echo esc_html( isset( $row['event'] ) ? $row['event'] : '' ); ?></strong></td>
									<td><code><?php echo esc_html( isset( $row['source'] ) ? $row['source'] : '' ); ?></code></td>
									<td><code><?php echo esc_html( isset( $row['invoice'] ) ? $row['invoice'] : '' ); ?></code></td>
									<td><?php echo esc_html( isset( $row['note'] ) ? $row['note'] : '' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
