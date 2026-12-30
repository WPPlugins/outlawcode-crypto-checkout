=== Outlawcode Crypto Checkout ===
Contributors: outlawcode
Tags: cryptocurrency, woocommerce, membership, bitcoin, usdt
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Non-custodial crypto checkout (0% fee) for WooCommerce, LMS, memberships & VIP role paywalls with in-page modal & exchange-fee shortfall recovery.

== Description ==

**Outlawcode Crypto Checkout** connects WordPress stores, membership communities, online courses, donation forms, and standalone content paywalls directly to your own EVM, Tron, Solana, Bitcoin, and Lightning wallets with **0% transaction commission** — powered by the CPayment non-custodial verification engine (`https://cpayment.app`).

Unlike single-cart crypto gateways that only redirect WooCommerce orders or fail when centralized exchanges deduct withdrawal fees, **Outlawcode Crypto Checkout** sets itself apart in four practical ways:

1. **7 Auto-Detected WordPress Ecosystems + Standalone VIP Role Paywall**: Works out-of-the-box with WooCommerce (Classic + Gutenberg Blocks + HPOS + Subscriptions), Easy Digital Downloads, Paid Memberships Pro, MemberPress, LearnPress, LifterLMS, and GiveWP — or without any cart plugin at all via `[outlawcode_crypto_button]`, `[outlawcode_crypto_paywall]`, Gutenberg Blocks, and Elementor Widgets.
2. **In-Page Modal Overlay or Hosted Redirect**: Customers can scan QR codes and pay USDT, USDC, BTC, Lightning, SOL, ETH, BNB, or custom ERC-20/SPL tokens inside a modal popup without leaving your page.
3. **15-Minute Exchange Shortfall Top-Up Recovery**: When a buyer withdraws 100 USDT from Binance or OKX and 99 USDT lands after a $1 network withdrawal fee, the order moves cleanly to on-hold with a 15-minute delta top-up window instead of failing.
4. **1-Click Multi-Site Pairing & 38+ Store Fiat Currencies**: Pair multiple WordPress sites to one workspace with isolated per-site tokens and automatic VND, EUR, GBP, JPY, KRW, IDR, BRL, or TRY to USD quote locking.

= Supported Integrations (Auto-Detected) =

* **WooCommerce**: Classic Checkout, **Gutenberg Checkout Blocks**, **High-Performance Order Storage (HPOS)**, and **WooCommerce Subscriptions** scheduled renewals.
* **Easy Digital Downloads (EDD v2 & v3)**: Instant digital file & software license fulfillment upon on-chain finality.
* **Paid Memberships Pro (PMPro)**: One-time and recurring membership level unlocks.
* **MemberPress**: Native payment method integration for memberships & gated content.
* **LearnPress & LifterLMS**: Automatic student course enrollment on confirmed payment.
* **GiveWP**: Direct-to-wallet 0%-cut crypto donations.
* **Universal Standalone Mode**: `[outlawcode_crypto_button]`, `[outlawcode_crypto_paywall]` (auto-assigns & auto-expires safe custom VIP WordPress User Roles), `[outlawcode_crypto_link]`, `[outlawcode_crypto_store]` (legacy `[cpayment_*]` shortcodes also supported), Gutenberg Block, and Elementor Widget.

== External Services ==

This plugin connects to the CPayment non-custodial checkout API (`https://cpayment.app` by default, or your own self-hosted CPayment instance URL configured in `WP Admin -> Outlawcode Crypto`) in order to generate locked-rate cryptocurrency payment quotes, verify blockchain transaction finality, and render the checkout interface.

* **Data sent during checkout creation / pairing**: Order title, fiat amount and currency, local order reference ID, return URL, site webhook callback URL, and buyer email address (when provided at checkout for payment receipts).
* **Service provider**: Outlawcode / CPayment (`https://cpayment.app`)
* **Terms of Service & Privacy Policy**: `https://cpayment.app/legal/terms-of-service` and `https://cpayment.app/legal/privacy-policy`.

== Installation ==

1. Upload `outlawcode-crypto-checkout.zip` via **WordPress Admin → Plugins → Add New → Upload Plugin**, then click **Activate**.
2. Open **WordPress Admin → Outlawcode Crypto**.
3. In your CPayment Dashboard (**API & Webhooks**), click **Generate WordPress Pairing Code**, paste the `cpay_pair_...` code into WordPress, and click **Pair WordPress Site** (or enter your API Key & Webhook Secret manually).
4. Choose your preferred default **Checkout Display Mode** (*In-Page Modal Popup* or *Hosted Page Redirect*) and save.

== Frequently Asked Questions ==

= Does this plugin hold my funds or private keys? =
Never. Every buyer transfer settles directly on-chain from the buyer's wallet or exchange straight to your own wallet address.

= Can I connect multiple WordPress websites to one account? =
Yes. Each paired WordPress site receives its own isolated site token and passes its own REST webhook callback URL automatically per invoice.

= Does CPayment charge a percentage fee per order? =
No. CPayment takes 0% per transaction across Free ($0/mo), Pro, and Business plans.

= Do I need WooCommerce installed to use this plugin? =
No. It automatically integrates with WooCommerce, Easy Digital Downloads, Paid Memberships Pro, MemberPress, LearnPress, LifterLMS, and GiveWP when present — and also works standalone on any WordPress blog or landing page via shortcodes, Gutenberg Blocks, and Elementor Widgets.

== Screenshots ==

1. 1-Click WordPress Site Pairing, In-Page Modal vs. Hosted Redirect selector, and auto-detected integrations in WP Admin.
2. In-Page Direct-to-Wallet Crypto Checkout Modal — customers pay USDT, USDC, BTC, Lightning, SOL, or custom tokens without leaving your store.
3. Instant on-chain verification, exchange withdrawal shortfall top-up recovery, and automatic order/course/membership fulfillment.

== Changelog ==

= 2.0.1 =
* Renamed plugin display name and slug to Outlawcode Crypto Checkout (`outlawcode-crypto-checkout`) for distinct directory identification.
* Hardened sanitization on decoded webhook payloads, external API ping/pairing responses before option storage, and shortcode output escaping.

= 2.0.0 =
* Initial Universal Crypto Checkout release supporting WooCommerce Blocks + HPOS + Subscriptions, Easy Digital Downloads, Paid Memberships Pro, MemberPress, LearnPress, LifterLMS, GiveWP, In-Page Modal Overlay, 1-Click Pairing, Multi-Fiat conversion, and VIP Content/Role Paywall.
