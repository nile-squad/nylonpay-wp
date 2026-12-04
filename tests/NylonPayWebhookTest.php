<?php
/**
 * Tests for Nylon_Pay_Webhook — the platform's real wire contract.
 *
 * The platform POSTs {"delivery_id", "event", "payload", "timestamp"} and the
 * HMAC-SHA256 of the raw body in the x-nylon-signature header, with
 * transaction.* event names. Every case here fails against the pre-contract
 * handler, which read the signature from the body and listened for
 * collection.* events.
 */

final class NylonPayWebhookTest extends Nylon_Pay_TestCase {

	const SECRET = 'whsec_test_123';

	private $reference = '550e8400-e29b-41d4-a716-446655440000';

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings'] = array(
			'mode'           => 'sandbox',
			'webhook_secret' => self::SECRET,
		);
	}

	/**
	 * Build a signed webhook request the way the platform sends it.
	 *
	 * @param array  $body          Full delivery body (delivery_id, event, payload, timestamp).
	 * @param string $signature_key HMAC key; defaults to the configured secret.
	 * @param bool   $with_header   Whether to send the x-nylon-signature header.
	 * @return WP_REST_Request
	 */
	private function request( array $body, string $signature_key = self::SECRET, bool $with_header = true ): WP_REST_Request {
		$raw  = wp_json_encode( $body );
		$headers = array();
		if ( $with_header ) {
			$headers['X-Nylon-Signature'] = hash_hmac( 'sha256', $raw, $signature_key );
		}
		return new WP_REST_Request( array(
			'__body'    => $raw,
			'__headers' => $headers,
		) );
	}

	/**
	 * A delivery body for the order this test registers, with a fresh timestamp.
	 *
	 * @param string $event Event name.
	 * @param array  $overrides Extra payload fields.
	 * @return array
	 */
	private function body( string $event = 'transaction.successful', array $overrides = array() ): array {
		$payload = array_merge( array(
			'id'            => 'txn_1',
			'reference'     => $this->reference,
			'amount'        => '500000',
			'currency'      => 'UGX',
			'mode'          => 'test',
			'status'        => 'successful',
			'failureReason' => null,
			'operatorTid'   => 'MP240101.1234',
		), $overrides );

		return array(
			'delivery_id' => 'dlv_1',
			'event'       => $event,
			'payload'     => $payload,
			'timestamp'   => gmdate( 'c' ),
		);
	}

	private function register_matching_order(): WC_Order {
		$order = new WC_Order( 7 );
		$order->update_meta_data( '_nylon_pay_reference', $this->reference );
		$this->register_order( $order );
		return $order;
	}

	public function test_successful_delivery_marks_the_order_paid(): void {
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( array( 'txn_1' ), $order->payment_complete_calls );
		$this->assertSame( 'txn_1', $order->get_meta( '_nylon_pay_transaction_id' ) );
		$this->assertSame( 'MP240101.1234', $order->get_meta( '_nylon_pay_operator_tid' ) );
	}

	public function test_a_signature_in_the_body_is_not_trusted_without_the_header(): void {
		$order = $this->register_matching_order();

		// The old plugin contract: signature inside the body, no header.
		$body       = $this->body();
		$raw        = wp_json_encode( $body );
		$body['signature'] = hash_hmac( 'sha256', $raw, self::SECRET );

		$response = Nylon_Pay_Webhook::handle( $this->request( $body, self::SECRET, false ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $order->is_paid() );
	}

	public function test_a_wrong_signature_is_refused_without_touching_the_order(): void {
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body(), 'whsec_wrong' ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 0, $order->save_calls );
	}

	public function test_an_old_collection_event_name_never_mutates_the_order(): void {
		// The shipped 1.0.0 plugin marked orders paid on 'collection.completed',
		// an event the platform never sends. It must be treated as unknown.
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body( 'collection.completed' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'pending', $order->get_status() );
	}

	public function test_an_amount_mismatch_holds_the_order_for_review(): void {
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body( 'transaction.successful', array( 'amount' => '250000' ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertCount( 1, $order->update_status_calls );
		$this->assertStringContainsString( '500000', $order->update_status_calls[0][1] );
		$this->assertStringContainsString( '250000', $order->update_status_calls[0][1] );
	}

	public function test_a_currency_mismatch_holds_the_order_for_review(): void {
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body( 'transaction.successful', array( 'currency' => 'KES' ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'on-hold', $order->get_status() );
	}

	public function test_a_delivery_from_the_other_mode_is_ignored(): void {
		// Sandbox delivery against a live store: acknowledge, never mutate.
		$GLOBALS['npt_options']['woocommerce_nylon_pay_settings']['mode'] = 'live';
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 0, $order->save_calls );
	}

	public function test_a_delivery_for_an_unknown_reference_is_acknowledged_and_logged(): void {
		// Answering 404 made the platform redeliver forever; nothing will ever
		// match this reference, so it is answered 200 and left in the log.
		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body() ) );

		$this->assertSame( 200, $response->get_status() );
		$messages = array_map( 'strval', array_column( $this->log_entries(), 'message' ) );
		$this->assertNotEmpty( preg_grep( '/' . $this->reference . '/', $messages ) );
	}

	public function test_a_redelivered_event_answers_without_reprocessing(): void {
		$order = $this->register_matching_order();

		$first  = Nylon_Pay_Webhook::handle( $this->request( $this->body() ) );
		$second = Nylon_Pay_Webhook::handle( $this->request( $this->body() ) );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( array( 'status' => 'already processed' ), $second->get_data() );
		$this->assertCount( 1, $order->payment_complete_calls );
	}

	public function test_a_processing_delivery_leaves_the_order_pending(): void {
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body( 'transaction.processing' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 0, $order->save_calls );
	}

	public function test_a_failed_delivery_moves_the_order_to_failed_with_reason_and_reference(): void {
		$order = $this->register_matching_order();

		$response = Nylon_Pay_Webhook::handle( $this->request( $this->body( 'transaction.failed', array(
			'status'        => 'failed',
			'failureReason' => 'Payer declined the prompt',
		) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertStringContainsString( 'Payer declined the prompt', $order->update_status_calls[0][1] );
		$this->assertStringContainsString( $this->reference, $order->update_status_calls[0][1] );
	}
}
