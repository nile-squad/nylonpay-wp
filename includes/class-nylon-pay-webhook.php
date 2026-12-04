<?php
/**
 * Nylon Pay Webhook Handler.
 *
 * Registers a WP REST API endpoint and processes incoming webhook POSTs
 * from the Nylon Pay platform.
 *
 * Wire contract (matches the platform's sendMerchantWebhook):
 *   - POST body: {"delivery_id": "...", "event": "transaction.*", "payload": {...}, "timestamp": "..."}
 *   - "x-nylon-signature" header: lowercase hex HMAC-SHA256 of the raw body
 *     using the webhook secret.
 *   - Events sent today: transaction.successful, transaction.failed,
 *     transaction.cancelled, transaction.processing.
 *
 * @package NylonPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles webhook delivery from Nylon Pay.
 *
 * All methods are static — this class has no state of its own.
 */
class Nylon_Pay_Webhook {

	/**
	 * Register the REST API route.
	 *
	 * Called inside rest_api_init via Nylon_Pay_Webhook::register_routes()
	 * which is hooked in the main bootstrap file.
	 */
	public static function register_routes() {
		add_action( 'rest_api_init', function () {
			register_rest_route(
				'nylon-pay/v1',
				'/webhook',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( 'Nylon_Pay_Webhook', 'handle' ),
					// Nylon Pay does not use OAuth — signature verification is the auth mechanism.
					'permission_callback' => '__return_true',
				)
			);
		} );
	}

	/**
	 * Main webhook callback — verify, find order, dispatch event.
	 *
	 * A 200 answer tells the platform the delivery is handled and stops
	 * redelivery; only a broken state we genuinely want retried answers 5xx.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$raw_body = $request->get_body();
		$body     = json_decode( $raw_body, true );

		if ( ! is_array( $body ) || empty( $body ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid payload' ), 400 );
		}

		foreach ( array( 'event', 'payload' ) as $required_key ) {
			if ( ! isset( $body[ $required_key ] ) ) {
				return new WP_REST_Response( array( 'error' => 'Missing field: ' . $required_key ), 400 );
			}
		}

		$signature = (string) $request->get_header( 'x-nylon-signature' );
		if ( '' === $signature ) {
			return new WP_REST_Response( array( 'error' => 'Missing signature header' ), 400 );
		}

		// Load the webhook secret from WooCommerce gateway settings.
		$gateway_settings = get_option( 'woocommerce_nylon_pay_settings', array() );
		$webhook_secret   = isset( $gateway_settings['webhook_secret'] ) ? $gateway_settings['webhook_secret'] : '';

		if ( empty( $webhook_secret ) ) {
			self::log( 'Webhook received but webhook_secret is not configured.', 'warning' );
			return new WP_REST_Response( array( 'error' => 'Gateway misconfigured' ), 400 );
		}

		// Signature verification runs BEFORE any order mutation.
		if ( ! Nylon_Pay_API::verify_webhook_signature( $raw_body, $signature, $webhook_secret ) ) {
			self::log( 'Webhook signature verification failed.', 'error' );
			return new WP_REST_Response( array( 'error' => 'Invalid signature' ), 401 );
		}

		$event     = sanitize_text_field( $body['event'] );
		$data      = is_array( $body['payload'] ) ? $body['payload'] : array();
		$reference = isset( $data['reference'] ) ? sanitize_text_field( $data['reference'] ) : '';

		if ( empty( $reference ) ) {
			return new WP_REST_Response( array( 'error' => 'Missing reference' ), 400 );
		}

		// A sandbox delivery must never mutate a live order (and the reverse).
		$gateway_mode = isset( $gateway_settings['mode'] ) ? $gateway_settings['mode'] : 'sandbox';
		$payload_mode = isset( $data['mode'] ) ? sanitize_text_field( $data['mode'] ) : '';
		if ( ! self::mode_matches( $gateway_mode, $payload_mode ) ) {
			self::log( 'Webhook mode mismatch ignored: gateway ' . $gateway_mode . ', payload ' . $payload_mode . ', reference ' . $reference, 'warning' );
			return new WP_REST_Response( array( 'status' => 'mode mismatch ignored' ), 200 );
		}

		// Look up the WooCommerce order by the reference stored at checkout.
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- reference lookup via wc_get_orders(), no faster alternative without custom order data store changes.
		$orders = wc_get_orders( array(
			'meta_key'   => '_nylon_pay_reference',
			'meta_value' => $reference,
			'limit'      => 1,
		) );

		if ( empty( $orders ) ) {
			// Answer 200: no order will ever match this reference, so retrying
			// only burns redeliveries. Logged loudly for a human to investigate.
			self::log( 'No order found for reference: ' . $reference . ' (event ' . $event . ')', 'warning' );
			return new WP_REST_Response( array( 'status' => 'no matching order' ), 200 );
		}

		$order = $orders[0];

		// The order must have been charged the amount and currency the event
		// reports. A mismatch means the event does not belong to this order's
		// charge: park it for review instead of marking it paid or failed.
		$amount_check = self::assert_amount_and_currency( $order, $data );
		if ( is_wp_error( $amount_check ) ) {
			self::log( 'Webhook amount or currency mismatch for reference ' . $reference . ': ' . $amount_check->get_error_message(), 'error' );
			$order->update_status(
				'on-hold',
				sprintf(
					// translators: %s explains which figure disagreed.
					__( 'Nylon Pay event held for review: %s. Do not fulfil until confirmed in the Nylon Pay dashboard.', 'nylon-pay-woocommerce' ),
					$amount_check->get_error_message()
				)
			);
			$order->save();
			return new WP_REST_Response( array( 'status' => 'held for review' ), 200 );
		}

		// Idempotency — a transient keyed on event + reference guards against
		// duplicate order mutations if Nylon Pay re-delivers the same webhook.
		$transient_key = 'nylon_pay_wh_' . md5( $event . $reference );
		if ( get_transient( $transient_key ) ) {
			self::log( 'Duplicate webhook skipped: ' . $event . ' / ' . $reference, 'info' );
			return new WP_REST_Response( array( 'status' => 'already processed' ), 200 );
		}

		try {
			self::process_event( $event, $data, $order );
		} catch ( Exception $e ) {
			// The transient is only set after the order change commits, so a
			// failed mutation here leaves the delivery unanswered and the
			// platform can redeliver.
			self::log( 'Webhook processing failed for reference ' . $reference . ' (event ' . $event . '): ' . $e->getMessage(), 'error' );
			return new WP_REST_Response( array( 'error' => 'Processing failed' ), 500 );
		}

		set_transient( $transient_key, 1, DAY_IN_SECONDS );

		return new WP_REST_Response( array( 'status' => 'ok' ), 200 );
	}

	/**
	 * True when the webhook's mode belongs to this store's configured mode.
	 *
	 * The gateway setting reads sandbox|live; the platform's payload reads
	 * test|live (a sandbox key runs test mode).
	 *
	 * @param string $gateway_mode Gateway mode setting.
	 * @param string $payload_mode Mode stamped on the transaction.
	 * @return bool
	 */
	private static function mode_matches( string $gateway_mode, string $payload_mode ): bool {
		if ( '' === $payload_mode ) {
			// Older deliveries carry no mode: treat as matching rather than
			// dropping every event from a platform that omits it.
			return true;
		}
		$expected = 'live' === $gateway_mode ? 'live' : 'test';
		return $expected === $payload_mode;
	}

	/**
	 * Check the event's amount and currency against the WooCommerce order.
	 *
	 * @param WC_Order $order The matching WooCommerce order.
	 * @param array    $data  Transaction data from the webhook payload.
	 * @return true|WP_Error True when they agree, WP_Error naming the mismatch.
	 */
	private static function assert_amount_and_currency( WC_Order $order, array $data ) {
		$expected_amount   = (string) Nylon_Pay_Order::amount_in_smallest_unit( $order );
		$expected_currency = (string) $order->get_currency();

		$event_amount   = isset( $data['amount'] ) ? (string) $data['amount'] : '';
		$event_currency = isset( $data['currency'] ) ? sanitize_text_field( (string) $data['currency'] ) : '';

		// The platform sends whole-unit amounts for zero-decimal currencies and
		// minor units otherwise, the same figure the collection was created with.
		$normalise = static function ( string $value ): string {
			return ltrim( preg_replace( '/[^0-9]/', '', $value ), '0' );
		};

		if ( '' !== $event_currency && 0 !== strcasecmp( $event_currency, $expected_currency ) ) {
			return new WP_Error(
				'nylon_pay_currency_mismatch',
				sprintf(
					/* translators: 1: currency on the order, 2: currency on the event. */
					__( 'order is in %1$s but the event says %2$s', 'nylon-pay-woocommerce' ),
					$expected_currency,
					$event_currency
				)
			);
		}

		if ( '' !== $event_amount && $normalise( $event_amount ) !== $normalise( $expected_amount ) ) {
			return new WP_Error(
				'nylon_pay_amount_mismatch',
				sprintf(
					/* translators: 1: amount on the order, 2: amount on the event. */
					__( 'order total is %1$s but the event says %2$s', 'nylon-pay-woocommerce' ),
					$expected_amount,
					$event_amount
				)
			);
		}

		return true;
	}

	/**
	 * Update the WooCommerce order based on the Nylon Pay event.
	 *
	 * Mutation goes through Nylon_Pay_Order::apply_status() so the webhook, the
	 * cron poller and the realtime status endpoint behave identically.
	 *
	 * @param string   $event Webhook event name, e.g. 'transaction.successful'.
	 * @param array    $data  Transaction data object from the payload.
	 * @param WC_Order $order The matching WooCommerce order.
	 */
	private static function process_event( string $event, array $data, WC_Order $order ): void {
		switch ( $event ) {

			case 'transaction.successful':
				Nylon_Pay_Order::apply_status( $order, 'successful', $data );
				break;

			case 'transaction.failed':
				Nylon_Pay_Order::apply_status( $order, 'failed', $data );
				break;

			case 'transaction.cancelled':
				Nylon_Pay_Order::apply_status( $order, 'cancelled', $data );
				break;

			case 'transaction.processing':
				// In flight: the order stays pending until it resolves. No mutation.
				self::log( 'Transaction still processing, reference ' . ( isset( $data['reference'] ) ? $data['reference'] : '' ), 'info' );
				break;

			default:
				self::log( 'Unhandled webhook event: ' . $event, 'info' );
				break;
		}
	}

	/**
	 * Write to the WooCommerce log under the 'nylon-pay' source channel.
	 *
	 * @param string $message Log message.
	 * @param string $level   'debug'|'info'|'warning'|'error'.
	 */
	private static function log( string $message, string $level = 'info' ) {
		wc_get_logger()->log( $level, $message, array( 'source' => 'nylon-pay' ) );
	}
}
