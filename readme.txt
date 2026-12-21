=== Nylon Pay for WooCommerce ===
Contributors: ocenchris
Tags: woocommerce, payment gateway, mobile money, africa, uganda
Requires at least: 6.0
Tested up to: 7.0
Stable tag: 1.0.0
Requires PHP: 8.3.36
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Mobile Money payments (MTN and Airtel) and Bank Transfers at WooCommerce checkout via the Nylon Pay payment platform.

== Description ==

Nylon Pay for WooCommerce integrates the Nylon Pay payment platform into your WooCommerce store across Uganda, Kenya, Tanzania, Rwanda, DR Congo, and Republic of Congo.

Payments are initiated at checkout. The customer enters their local or international mobile money phone number and approves the payment on their phone. Your WooCommerce order status is updated automatically via a signed webhook, backed by the checkout status endpoint and an hourly cron fallback.

**Requirements:**

* WordPress 6.0 or higher
* WooCommerce 7.0 or higher
* PHP 8.3.36 or higher
* HTTPS enabled on your site for Live mode
* A Nylon Pay merchant account

== Installation ==

1. Upload the `nylon-pay-woocommerce` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **WooCommerce > Settings > Payments** and click on **Nylon Pay**.
4. Enter your **API Key** (`npk_test_...` or `npk_live_...`), **API Secret** (`nps_...`), and **Webhook Secret** from your Nylon Pay dashboard.
5. Set your webhook URL in the Nylon Pay dashboard under **Settings > Webhooks**:
   `https://yoursite.com/wp-json/nylon-pay/v1/webhook`
6. Choose **Sandbox** mode for testing or **Live** mode for production, then save.

== Frequently Asked Questions ==

= Where do I get my API keys? =

Log in to your Nylon Pay merchant dashboard and navigate to **Settings > API Keys**, then click **Create Key**. The API Secret is shown only once; copy it immediately and store it securely.

= What is the webhook URL I should enter in the Nylon Pay dashboard? =

`https://yoursite.com/wp-json/nylon-pay/v1/webhook`

Replace `yoursite.com` with your actual domain. The full URL is also displayed on the gateway settings page inside WooCommerce.

= How do I test the plugin before going live? =

Set the plugin to **Sandbox** mode and enter your sandbox API keys (`npk_test_...` and `nps_...`). To receive sandbox webhooks on a local development environment, use a tunnelling tool over HTTPS.

= What currencies are supported? =

Live mobile money currencies: UGX, KES, TZS, RWF, CDF, and XAF (whole units), plus USD, EUR, and GBP (minor units). Local phone numbers are normalized automatically using the order currency's dial code.

= Where can I find the payment logs? =

Enable **Debug Log** in the gateway settings, then go to **WooCommerce > Status > Logs** and select the `nylon-pay` source. Error-level entries are always written regardless of the debug setting.

= Is HTTPS required? =

Yes. Live mode refuses payments on non-HTTPS sites. Sandbox testing over HTTP remains allowed.

== Changelog ==

= Unreleased =
* Verify _responseSignature and _requestNonce fail-closed on every API response.
* Sign every retry attempt fresh with a new nonce, timestamp, and signature, and enforce a 10 MB response cap.
* Upgrade canonical JSON signing to RFC 8785 (JCS) UTF-16 code-unit sorting (V1-V7).
* Add multi-market currency-aware phone normalization (UGX, KES, TZS, RWF, CDF, XAF).
* Send x-nylon-features: error-code and parse -- error-type / -- error-code suffixes.
* Raise minimum PHP requirement to 8.3.36, align webhook handler with platform contract, wipe stored keys on uninstall, and add CI workflow.

= 1.0.0 =
* Initial release.

== License ==

GPLv2 or later - https://www.gnu.org/licenses/gpl-2.0.html
