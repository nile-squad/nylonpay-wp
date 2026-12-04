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
	 * Install a canned wp_remote_post() responder returning a Nile.js-style
	 * envelope response body.
	 *
	 * @param int   $status_code HTTP status to report.
	 * @param array $data        Decoded 'data' payload the API should return.
	 */
	protected function stub_remote_post( int $status_code, array $data ) {
		$GLOBALS['npt_remote_post_responder'] = function ( $url, $args ) use ( $status_code, $data ) {
			return array(
				'body'     => json_encode( $data ),
				'response' => array( 'code' => $status_code ),
			);
		};
	}

	protected function remote_post_call_count(): int {
		return count( $GLOBALS['npt_remote_post_calls'] );
	}
}
