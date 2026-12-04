<?php
/**
 * Nylon Pay realtime status endpoint.
 *
 * Exposes a browser-facing REST route the Checkout block polls to render live
 * payment status. This is a deliberate addition beyond the original file
 * manifest: the SDK's payment.on()/wait() events only run server-side, so the
 * only safe way to surface them to a shopper's browser (without shipping the
 * private nps_ secret) is to poll a short server endpoint that reads status via
 * the existing Nylon_Pay_API::get_status(). The secret never leaves the server.
 *
 * @package NylonPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and handles GET /wp-json/nylon-pay/v1/status.
 *
 * All methods are static — this class holds no state.
 */
class Nylon_Pay_Status_Endpoint {

	/**
	 * Seconds to cache an upstream status lookup per reference.
	 *
	 * Throttles NylonPay calls so many polling tabs/shoppers cannot amplify
	 * into a request storm. Kept just under the ~3s client poll interval.
	 *
	 * @var int
	 */
	const CACHE_TTL = 5;

	/**
	 * Register the REST route on rest_api_init.
	 */
	public static function register_routes() {
		add_action( 'rest_api_init', function () {
			register_rest_route(
				'nylon-pay/v1',
				'/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( 'Nylon_Pay_Status_Endpoint', 'handle' ),
					// Authorised per-request by matching the order key (see handle()).
					'permission_callback' => '__return_true',
					'args'                => array(
						'order_id' => array(
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'key'      => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				)
			);
		} );
	}

	/**
	 * Return the current payment state for an order.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$order_id = absint( $request->get_param( 'order_id' ) );
		$key      = (string) $request->get_param( 'key' );

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return new WP_REST_Response( array( 'error' => 'Order not found' ), 404 );
		}

		// Authorise via the order key — the same trust model WooCommerce uses for
		// guest order-received pages. No login required, no PII beyond state leaks.
		if ( ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return new WP_REST_Response( array( 'error' => 'Forbidden' ), 403 );
		}

		if ( 'nylon_pay' !== $order->get_payment_method() ) {
			return new WP_REST_Response( array( 'error' => 'Not a Nylon Pay order' ), 400 );
		}

		$settings   = get_option( 'woocommerce_nylon_pay_settings', array() );
		$is_sandbox = 'live' !== ( isset( $settings['mode'] ) ? $settings['mode'] : 'sandbox' );

		// Fast path: order already settled by a webhook or an earlier poll.
		$settled_state = Nylon_Pay_Order::state_from_order( $order );
		if ( null !== $settled_state ) {
			return self::respond( $settled_state, '', $is_sandbox );
		}

		$reference = (string) $order->get_meta( '_nylon_pay_reference' );
		if ( '' === $reference ) {
			// Payment was never initiated — treat as still awaiting.
			return self::respond( 'awaiting_pin', '', $is_sandbox );
		}

		$cache_key = 'nylon_pay_status_' . md5( $reference );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return self::respond( $cached['state'], $cached['reason'], $is_sandbox );
		}

		// Live lookup — reuse the raw-HTTP API client; the secret stays server-side.
		$api    = new Nylon_Pay_API(
			self::get_setting_key( $settings, 'api_key' ),
			self::get_setting_key( $settings, 'api_secret' )
		);
		$result = $api->get_status( $reference );

		if ( ! $result['success'] ) {
			// A failing upstream lookup is the one thing a person needs to see:
			// the shopper just sees "processing" while this logs why.
			wc_get_logger()->log(
				'error',
				'Status lookup failed for reference ' . $reference . ': ' . ( isset( $result['message'] ) ? $result['message'] : 'unknown error' ),
				array( 'source' => 'nylon-pay' )
			);
		}

		$raw    = ( $result['success'] && ! empty( $result['data']['status'] ) )
			? sanitize_text_field( $result['data']['status'] )
			: 'pending';
		$data   = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		$reason = isset( $data['failureReason'] ) ? sanitize_text_field( $data['failureReason'] ) : '';

		// Keep the order consistent with what the webhook would do.
		Nylon_Pay_Order::apply_status( $order, $raw, $data );

		$state = Nylon_Pay_Order::state_from_status( $raw );

		set_transient( $cache_key, array( 'state' => $state, 'reason' => $reason ), self::CACHE_TTL );

		return self::respond( $state, $reason, $is_sandbox );
	}

	/**
	 * Resolve the active API key or secret from stored settings by mode.
	 *
	 * Mirrors Nylon_Pay_Gateway::get_api_key()/get_api_secret() without
	 * instantiating the gateway (which would register hooks as a side effect).
	 *
	 * @param array  $settings Gateway settings array.
	 * @param string $which    'api_key' or 'api_secret'.
	 * @return string
	 */
	private static function get_setting_key( array $settings, string $which ): string {
		$mode   = isset( $settings['mode'] ) ? $settings['mode'] : 'sandbox';
		$prefix = 'live' === $mode ? 'live_' : 'sandbox_';
		return isset( $settings[ $prefix . $which ] ) ? (string) $settings[ $prefix . $which ] : '';
	}

	/**
	 * Build the JSON response. Copy is rendered client-side from `state`.
	 *
	 * @param string $state      Modal state.
	 * @param string $reason     Raw failure reason (may be empty).
	 * @param bool   $is_sandbox Whether the gateway is in sandbox mode.
	 * @return WP_REST_Response
	 */
	private static function respond( string $state, string $reason, bool $is_sandbox ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'state'     => $state,
				'reason'    => $reason,
				'isSandbox' => $is_sandbox,
			),
			200
		);
	}
}
