<?php
/**
 * Shared base test case — resets the fake WordPress state between tests.
 */

use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class Nylon_Pay_TestCase extends BaseTestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['npt_options']               = array();
		$GLOBALS['npt_transients']            = array();
		$GLOBALS['npt_orders']                = array();
		$GLOBALS['npt_remote_post_calls']     = array();
		$GLOBALS['npt_remote_post_responder'] = null;
		$GLOBALS['npt_logs']                  = array();
		$GLOBALS['npt_notices']               = array();
	}

	/**
	 * Log entries captured by the wc_get_logger() stub.
	 *
	 * @return array[] Each entry: ['level' => string, 'message' => string].
	 */
	protected function log_entries(): array {
		return $GLOBALS['npt_logs'];
	}

	/**
	 * Register a fake order so wc_get_order() can find it.
	 *
	 * @param WC_Order $order
	 */
	protected function register_order( WC_Order $order ) {
		$GLOBALS['npt_orders'][ $order->get_id() ] = $order;
	}

	/**
	 * Install a canned wp_remote_post() responder returning a signed Nile.js-style
	 * envelope response body (with _requestNonce and _responseSignature computed
	 * using the configured active API secret).
	 *
	 * @param int         $status_code HTTP status to report.
	 * @param array       $envelope    Envelope array (e.g. ['status' => true, 'data' => [...]]).
	 * @param string|null $secret      Optional API secret override for response signing.
	 */
	protected function stub_remote_post( int $status_code, array $envelope, ?string $secret = null ) {
		$GLOBALS['npt_remote_post_responder'] = function ( $url, $args ) use ( $status_code, $envelope, $secret ) {
			$body_envelope = $envelope;
			if ( ! empty( $body_envelope['status'] ) && isset( $body_envelope['data'] ) && is_array( $body_envelope['data'] ) ) {
				$settings = isset( $GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] )
					? $GLOBALS['npt_options']['woocommerce_nylon_pay_settings']
					: array();
				$mode = isset( $settings['mode'] ) ? $settings['mode'] : 'sandbox';
				$key  = 'live' === $mode ? 'live_api_secret' : 'sandbox_api_secret';
				$signing_secret = null !== $secret
					? $secret
					: ( isset( $settings[ $key ] ) ? (string) $settings[ $key ] : 'nps_test_secret' );

				$nonce = isset( $args['headers']['x-nylon-nonce'] ) ? (string) $args['headers']['x-nylon-nonce'] : '';
				$data  = $body_envelope['data'];
				$data['_requestNonce'] = $nonce;
				$data['_responseSignature'] = hash_hmac(
					'sha256',
					Nylon_Pay_API::canonical_json( (object) $data ),
					$signing_secret
				);
				$body_envelope['data'] = $data;
			}

			return array(
				'body'     => json_encode( $body_envelope ),
				'response' => array( 'code' => $status_code ),
			);
		};
	}

	protected function remote_post_call_count(): int {
		return count( $GLOBALS['npt_remote_post_calls'] );
	}
}
