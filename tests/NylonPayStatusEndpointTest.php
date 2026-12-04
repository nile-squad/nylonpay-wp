<?php
/**
 * Tests for Nylon_Pay_Status_Endpoint::handle() — the realtime status route
 * the checkout modal polls.
 */

final class NylonPayStatusEndpointTest extends Nylon_Pay_TestCase {

	private function seed_gateway_settings( array $overrides = array() ): void {
		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] = array_merge(
			array(
				'mode'               => 'sandbox',
				'sandbox_api_key'    => 'npk_sandbox_test',
				'sandbox_api_secret' => 'nps_sandbox_test',
				'live_api_key'       => 'npk_live_test',
				'live_api_secret'    => 'nps_live_test',
			),
			$overrides
		);
	}

	private function request( $order_id, $key ): WP_REST_Request {
		return new WP_REST_Request(
			array(
				'order_id' => $order_id,
				'key'      => $key,
			)
		);
	}

	public function test_returns_404_when_order_not_found(): void {
		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 999, 'anything' ) );

		$this->assertSame( 404, $response->get_status() );
	}

	public function test_returns_403_for_wrong_order_key(): void {
		$this->seed_gateway_settings();
		$order = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$this->register_order( $order );

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'wrong-key' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->remote_post_call_count() );
	}

	public function test_returns_400_for_non_nylon_pay_orders(): void {
		$order                 = new WC_Order( 1 );
		$order->order_key      = 'correct-key';
		$order->payment_method = 'other_gateway';
		$this->register_order( $order );

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );

		$this->assertSame( 400, $response->get_status() );
	}

	public function test_already_paid_order_short_circuits_without_calling_upstream(): void {
		$this->seed_gateway_settings();
		$order            = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$order->paid      = true;
		$this->register_order( $order );

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'success', $data['state'] );
		$this->assertSame( 0, $this->remote_post_call_count(), 'Already-resolved orders must not hit the upstream API.' );
	}

	public function test_missing_reference_reports_awaiting_pin_without_calling_upstream(): void {
		$this->seed_gateway_settings();
		$order            = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$this->register_order( $order );

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );
		$data     = $response->get_data();

		$this->assertSame( 'awaiting_pin', $data['state'] );
		$this->assertSame( 0, $this->remote_post_call_count() );
	}

	public function test_live_lookup_maps_successful_status_end_to_end(): void {
		$this->seed_gateway_settings();
		$order            = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$order->update_meta_data( '_nylon_pay_reference', 'ref-123456789' );
		$this->register_order( $order );

		$this->stub_remote_post( 200, array(
			'status' => true,
			'data'   => array( 'status' => 'successful', 'id' => 'txn_9' ),
		) );

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );
		$data     = $response->get_data();

		$this->assertSame( 'success', $data['state'] );
		$this->assertSame( 1, $this->remote_post_call_count() );

		// The endpoint applies the resolution to the order via the shared helper.
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( array( 'txn_9' ), $order->payment_complete_calls );
	}

	public function test_live_lookup_maps_failed_status_and_carries_reason(): void {
		$this->seed_gateway_settings();
		$order            = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$order->update_meta_data( '_nylon_pay_reference', 'ref-123456789' );
		$this->register_order( $order );

		$this->stub_remote_post(
			200,
			array(
				'status' => true,
				'data'   => array(
					'status'        => 'failed',
					'failureReason' => 'Insufficient balance',
				),
			)
		);

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );
		$data     = $response->get_data();

		$this->assertSame( 'failed', $data['state'] );
		$this->assertSame( 'Insufficient balance', $data['reason'] );
		$this->assertSame( 'failed', $order->get_status() );
	}

	public function test_status_is_cached_within_the_throttle_window(): void {
		$this->seed_gateway_settings();
		$order            = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$order->update_meta_data( '_nylon_pay_reference', 'ref-123456789' );
		$this->register_order( $order );

		$this->stub_remote_post( 200, array(
			'status' => true,
			'data'   => array( 'status' => 'processing' ),
		) );

		Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );
		Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );

		$this->assertSame(
			1,
			$this->remote_post_call_count(),
			'A second poll within the cache TTL must not re-hit the upstream API.'
		);
	}

	public function test_reports_sandbox_flag_from_gateway_mode(): void {
		$this->seed_gateway_settings( array( 'mode' => 'live' ) );
		$order            = new WC_Order( 1 );
		$order->order_key = 'correct-key';
		$order->paid      = true;
		$this->register_order( $order );

		$response = Nylon_Pay_Status_Endpoint::handle( $this->request( 1, 'correct-key' ) );
		$data     = $response->get_data();

		$this->assertFalse( $data['isSandbox'] );
	}
}
