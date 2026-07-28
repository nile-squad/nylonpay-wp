# Nylon Pay for WooCommerce — Testing Guide

This document summarizes the plugin's features and provides a manual QA checklist. It is not automated test code — use it as a script for hands-on testing.

## 1. Feature Summary

| Feature | Where implemented |
|---|---|
| Classic `WC_Payment_Gateway` registration (id `nylon_pay`) | `includes/class-nylon-pay-gateway.php`, registered via `woocommerce_payment_gateways` filter in `nylon-pay-woocommerce.php` |
| Classic checkout fields — phone input + method dropdown | `Nylon_Pay_Gateway::payment_fields()` |
| WooCommerce Blocks (Store API) checkout support | `includes/class-nylon-pay-blocks-support.php`, `assets/js/blocks/checkout.js`, hooked on `woocommerce_blocks_loaded` |
| Server-side field validation (phone regex, method allow-list, nonce) | `Nylon_Pay_Gateway::validate_fields()` |
| Payment initiation flow (reference generation, order meta, redirect) | `Nylon_Pay_Gateway::process_payment()` |
| HTTP API client — signed "Nile.js envelope" requests | `includes/class-nylon-pay-api.php` (`make_request()`, `create_signature()`, `canonical_json()`) |
| Automatic retry with exponential backoff on transient errors | `Nylon_Pay_API::make_request()` |
| Webhook endpoint for async payment confirmation | `includes/class-nylon-pay-webhook.php`, route `POST /wp-json/nylon-pay/v1/webhook` |
| Webhook signature verification + replay protection (300s window) | `Nylon_Pay_API::verify_webhook_signature()` |
| Webhook idempotency (duplicate delivery protection) | `Nylon_Pay_Webhook::handle()` (transient key per event+reference) |
| Webhook event handling: `collection.completed`, `collection.failed`, `refund.completed`, `chargeback.received` | `Nylon_Pay_Webhook::process_event()` |
| Hourly cron reconciliation for missed webhooks | `nylon_pay_check_pending_orders` cron hook, `Nylon_Pay_Gateway::check_pending_orders()` |
| Currency/amount conversion to smallest unit | `Nylon_Pay_Gateway::get_amount_in_smallest_unit()` (UGX/KES/TZS/RWF as whole units, others ×100) |
| Admin settings fields (mode, credentials, webhook secret, enabled methods, debug) | `Nylon_Pay_Gateway::init_form_fields()` |
| Mode-based credential resolution (sandbox vs live) | `Nylon_Pay_Gateway::get_api_key()` / `get_api_secret()` |
| Debug logging via `WC_Logger` (source `nylon-pay`) | `Nylon_Pay_Gateway::log()`, `Nylon_Pay_Webhook::log()` |
| WooCommerce-missing guard with admin notice | `nylon_pay_init()` / `nylon_pay_missing_wc_notice()` in `nylon-pay-woocommerce.php` |

### Known gaps (documented elsewhere but not present in shipped code — worth confirming during QA)
- No admin-triggered refunds — clicking "Refund" in WooCommerce does **not** call the Nylon Pay API; `refund.completed` webhook only adds an order note.
- No HTTPS/live-mode warning notice, despite readme claiming one exists.
- No `uninstall.php` — settings and order meta persist after plugin deletion.
- No card payment method, despite being mentioned in planning docs.
- No "Test Connection" admin button.
- No server-side currency/country restriction — gateway is offered regardless of cart currency.

## 2. Manual Test Checklist

### Admin settings (WooCommerce → Settings → Payments → Nylon Pay)
- [ ] Enable the gateway; confirm it appears at checkout.
- [ ] Disable the gateway; confirm it disappears from checkout (classic and Blocks).
- [ ] Edit Title and Description; confirm both render at checkout (classic and Blocks).
- [ ] Switch Mode between Sandbox and Live; confirm the corresponding key/secret pair is used for API calls (check debug logs).
- [ ] Enter/save Sandbox API Key and Secret.
- [ ] Enter/save Live API Key and Secret.
- [ ] Enter/save Webhook Secret; confirm the displayed webhook URL matches `https://<site>/wp-json/nylon-pay/v1/webhook`.
- [ ] Enable only Mobile Money → confirm checkout shows it as a hidden/single field (no dropdown).
- [ ] Enable only Bank Transfer → same check.
- [ ] Enable both → confirm a method dropdown appears with both options.
- [ ] Enable both, then disable both → confirm gateway behaves sanely (no fatal error) even with zero methods enabled.
- [ ] Toggle Debug Log on → trigger a payment → confirm entries appear under WooCommerce → Status → Logs (source `nylon-pay`).
- [ ] Toggle Debug Log off → confirm debug-level entries stop appearing, but error-level entries still log.
- [ ] Review debug logs for phone/email/name appearing in plaintext (privacy flag — confirm acceptable per policy).

### Classic checkout
- [ ] Valid phone number + valid method → order placed, redirected per `get_return_url()`.
- [ ] Empty phone number → validation error shown, order not placed.
- [ ] Phone with letters → validation error.
- [ ] Phone too short (< 9 digits) → validation error.
- [ ] Phone too long (> 15 digits) → validation error.
- [ ] Phone with `+` prefix → confirm it's stripped and accepted if otherwise valid.
- [ ] Phone with spaces → confirm stripped/accepted if otherwise valid.
- [ ] Phone with leading `0` → confirm accepted (or rejected, per intended country format) and behaves consistently.
- [ ] Tamper with the `method` POST field (browser dev tools) to an invalid value → server-side validation should reject it.
- [ ] Submit checkout twice in a row (e.g. double-click or resubmit) → confirm no duplicate orders/API calls.

### Blocks checkout (WooCommerce Checkout block)
- [ ] Repeat all classic-checkout phone/method validation scenarios using the block UI.
- [ ] Confirm client-side validation errors surface inline before submission.
- [ ] Use browser network inspector to submit a tampered/invalid `nylon_pay_phone` or `nylon_pay_method` directly to the Store API, bypassing the client UI → confirm server-side `validate_fields()` still rejects it.
- [ ] Confirm gateway title/description/enabled methods shown in the block match admin settings.

### Payment success/failure (gateway ↔ API)
- [ ] Successful API response → order status becomes `pending`, order note contains reference, cart is emptied, customer redirected.
- [ ] Simulated API failure (invalid credentials, or sandbox failure trigger if available) → error notice shown to customer, order not left in a broken state.
- [ ] Simulated network failure/timeout → error notice shown; confirm no duplicate order created if customer retries.
- [ ] Simulated slow response or 5xx/429 from server → confirm retry/backoff behavior (up to 2 retries) and note the added checkout latency.

### Webhook (`POST /wp-json/nylon-pay/v1/webhook`)
- [ ] Send a request missing `event`, `data`, or `signature` → expect `400`.
- [ ] Send a valid request while Webhook Secret is unset in settings → expect `400` ("Gateway misconfigured"), no order mutation.
- [ ] Send a request with an invalid/tampered signature → expect `401`, no order mutation.
- [ ] Send a request with a valid signature but a timestamp older than 300 seconds → expect rejection (replay protection).
- [ ] Send a valid `collection.completed` webhook for a known pending order's reference → order transitions to paid (`payment_complete()`), transaction ID meta stored, order note added.
- [ ] Re-send the exact same `collection.completed` payload a second time → expect `200` "already processed", and confirm `payment_complete()` is **not** triggered twice (no duplicate stock reduction/emails).
- [ ] Send `collection.failed` for a pending order → order status becomes `failed` with reason noted.
- [ ] Send `collection.failed` for an order already `completed`/`processing` → confirm order is **not** downgraded back to `failed`.
- [ ] Send `chargeback.received` for a paid order → order status becomes `on-hold` with a note; confirm no unexpected stock/email side effects.
- [ ] Send `refund.completed` → confirm only an order note is added; confirm no WooCommerce refund record is created, and that manually clicking "Refund" in WooCommerce admin does not call the Nylon Pay API.
- [ ] Send a webhook with a `reference` that doesn't match any order → expect `404`.
- [ ] Send an unrecognized event type (e.g. `payout.completed`) → expect it to be logged and still return `200` without mutating any order.

### Cron reconciliation
- [ ] Activate the plugin → confirm `nylon_pay_check_pending_orders` is scheduled hourly (verify via WP Crontrol or `wp cron event list`).
- [ ] Deactivate the plugin → confirm the cron event is cleared.
- [ ] Create a pending/on-hold order older than 10 minutes with `payment_method = nylon_pay` → manually trigger the cron event → confirm status syncs correctly for `successful`, `failed`, and `cancelled` API responses.
- [ ] Simulate a webhook arriving at nearly the same time as a cron run for the same order → confirm no duplicate `payment_complete()` calls or conflicting status updates.

### Currency handling
- [ ] Place an order in a currency from the whole-unit list (UGX, KES, TZS, or RWF) → confirm the amount sent to the API is not multiplied by 100.
- [ ] Place an order in a standard 2-decimal currency (e.g. USD) → confirm the amount sent is multiplied by 100.
- [ ] If the store supports a zero-decimal currency not in the whole-unit list (e.g. JPY) → confirm whether the amount is incorrectly multiplied by 100 (known gap).

### Deactivation / uninstall
- [ ] Deactivate the plugin → confirm cron event is removed but settings/order meta remain untouched.
- [ ] Delete the plugin → confirm settings (`woocommerce_nylon_pay_settings` option) and order meta (`_nylon_pay_reference`, etc.) are **not** cleaned up (expected, since there is no `uninstall.php`).
