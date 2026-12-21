# Nylon Pay for WooCommerce

Accept Mobile Money payments (MTN and Airtel) and Bank Transfers at WooCommerce
checkout via the [Nylon Pay](https://nylonpay.com) payment platform.

## Description

Nylon Pay for WooCommerce integrates Nylon Pay into your WooCommerce store across
all live Nylon Pay markets (Uganda, Kenya, Tanzania, Rwanda, DR Congo, and
Republic of Congo).

Payments are initiated at checkout. The customer enters their local or
international mobile money phone number and approves the prompt with their PIN.
Your WooCommerce order status is updated automatically when the payment succeeds,
fails, or is cancelled via a signed webhook, backed by the checkout status
endpoint and an hourly cron fallback.

**Requirements:**

- WordPress 6.0 or higher
- WooCommerce 7.0 or higher
- PHP 8.3.36+, 8.4.27+, or 8.5.12+ (with `mbstring` and `json`)
- HTTPS enabled on your site for Live mode
- A Nylon Pay merchant account

## Installation

1. Upload the `nylon-pay-woocommerce` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **WooCommerce > Settings > Payments** and click **Nylon Pay**.
4. Enter your **API Key** (`npk_test_...` or `npk_live_...`), **API Secret**
   (`nps_...`), and **Webhook Secret** from your Nylon Pay dashboard.
5. Set your webhook URL in the Nylon Pay dashboard under **Settings > Webhooks**:
   `https://yoursite.com/wp-json/nylon-pay/v1/webhook`
6. Choose **Sandbox** mode for testing or **Live** mode for production, then save.

## Frequently Asked Questions

**Where do I get my API keys?**

Log in to your Nylon Pay merchant dashboard and navigate to **Settings > API
Keys**, then click **Create Key**. The API Secret is shown only once; copy it
immediately and store it securely.

**How do I test the plugin before going live?**

Set the plugin to **Sandbox** mode and enter your sandbox API key (`npk_test_...`)
and API secret (`nps_...`). To receive sandbox webhooks locally, expose your site
over HTTPS with a tunnel tool.

**What currencies are supported?**

Live mobile money markets: `UGX`, `KES`, `TZS`, `RWF`, `CDF`, and `XAF` (whole
units, no subunits), plus `USD`, `EUR`, and `GBP` (minor units). Local checkout
phone numbers are normalized automatically using the order currency's dial code.

**Is HTTPS required?**

Yes. Live mode refuses to initiate payments on non-HTTPS sites. Sandbox testing
over local HTTP remains allowed.

## Changelog

### Unreleased

- Verify `_responseSignature` and `_requestNonce` fail-closed on every API response (Spec D15/D21).
- Re-sign every retry attempt with a fresh nonce, timestamp, and signature (Spec D19) and enforce a 10 MB response cap.
- Upgrade canonical JSON signing to RFC 8785 (JCS) UTF-16 code-unit sorting (conformance vectors V1-V7).
- Add currency-aware phone normalization (`UGX`, `KES`, `TZS`, `RWF`, `CDF`, `XAF`).
- Send `x-nylon-features: error-code` and strip `-- error-type:` / `-- error-code:` suffixes from errors.
- Align webhook handler with the platform contract (`x-nylon-signature` header, `transaction.*` events, mode/amount/currency checks), raise PHP floor to 8.3.36, wipe stored credentials on uninstall, and add GitHub Actions CI.

### 1.0.0

- Initial release.

## License

GPLv2 or later: [https://www.gnu.org/licenses/gpl-2.0.html](https://www.gnu.org/licenses/gpl-2.0.html)
