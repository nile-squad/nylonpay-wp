<?php
/**
 * Tests for Nylon_Pay_Order — the shared status-mapping/order-mutation helper.
 */

final class NylonPayOrderTest extends Nylon_Pay_TestCase {

	public function test_state_from_status_maps_every_known_status(): void {
		$this->assertSame( 'awaiting_pin', Nylon_Pay_Order::state_from_status( 'pending' ) );
		$this->assertSame( 'awaiting_pin', Nylon_Pay_Order::state_from_status( '' ) );
		$this->assertSame( 'processing', Nylon_Pay_Order::state_from_status( 'processing' ) );
		$this->assertSame( 'success', Nylon_Pay_Order::state_from_status( 'successful' ) );
		$this->assertSame( 'failed', Nylon_Pay_Order::state_from_status( 'failed' ) );
		$this->assertSame( 'cancelled', Nylon_Pay_Order::state_from_status( 'cancelled' ) );
	}

	public function test_state_from_status_falls_back_to_processing_for_unknown_status(): void {
		$this->assertSame( 'processing', Nylon_Pay_Order::state_from_status( 'some_future_status' ) );
	}

	public function test_state_from_order_reports_success_when_paid(): void {
		$order       = new WC_Order( 1 );
		$order->paid = true;

		$this->assertSame( 'success', Nylon_Pay_Order::state_from_order( $order ) );
	}

	public function test_state_from_order_reports_failed_and_cancelled(): void {
		$failed = new WC_Order( 1 );
		$failed->update_status( 'failed' );
		$this->assertSame( 'failed', Nylon_Pay_Order::state_from_order( $failed ) );

		$cancelled = new WC_Order( 2 );
		$cancelled->update_status( 'cancelled' );
		$this->assertSame( 'cancelled', Nylon_Pay_Order::state_from_order( $cancelled ) );
	}

	public function test_state_from_order_returns_null_when_unresolved(): void {
		$order = new WC_Order( 1 );
		$this->assertNull( Nylon_Pay_Order::state_from_order( $order ) );
	}

	public function test_apply_status_successful_completes_payment_once(): void {
		$order = new WC_Order( 1 );

		Nylon_Pay_Order::apply_status( $order, 'successful', array( 'id' => 'txn_1' ) );

		$this->assertTrue( $order->is_paid() );
		$this->assertSame( array( 'txn_1' ), $order->payment_complete_calls );
		$this->assertSame( 'txn_1', $order->get_meta( '_nylon_pay_transaction_id' ) );

		// Idempotency — calling again with the same/other transaction must not
		// re-trigger payment_complete().
		Nylon_Pay_Order::apply_status( $order, 'successful', array( 'id' => 'txn_2' ) );
		$this->assertCount( 1, $order->payment_complete_calls );
	}

	public function test_apply_status_failed_updates_order_once(): void {
		$order = new WC_Order( 1 );

		Nylon_Pay_Order::apply_status( $order, 'failed', array( 'failureReason' => 'Insufficient balance' ) );

		$this->assertSame( 'failed', $order->get_status() );
		$this->assertCount( 1, $order->update_status_calls );
		$this->assertStringContainsString( 'Insufficient balance', $order->update_status_calls[0][1] );
		$this->assertSame( 'yes', $order->get_meta( '_nylon_pay_processed' ) );

		// A second failed report on an already-failed order must not mutate again.
		Nylon_Pay_Order::apply_status( $order, 'failed', array( 'failureReason' => 'Different reason' ) );
		$this->assertCount( 1, $order->update_status_calls );
	}

	public function test_apply_status_never_overwrites_a_terminal_order(): void {
		$order = new WC_Order( 1 );
		$order->payment_complete( 'txn_1' ); // already paid/processing.

		Nylon_Pay_Order::apply_status( $order, 'failed', array() );

		$this->assertCount( 0, $order->update_status_calls );
		$this->assertSame( 'processing', $order->get_status() );
	}

	public function test_apply_status_cancelled_updates_order_once(): void {
		$order = new WC_Order( 1 );

		Nylon_Pay_Order::apply_status( $order, 'cancelled', array() );

		$this->assertSame( 'cancelled', $order->get_status() );
		$this->assertCount( 1, $order->update_status_calls );

		Nylon_Pay_Order::apply_status( $order, 'cancelled', array() );
		$this->assertCount( 1, $order->update_status_calls );
	}

	public function test_apply_status_is_a_noop_for_non_terminal_statuses(): void {
		$order = new WC_Order( 1 );

		Nylon_Pay_Order::apply_status( $order, 'pending', array() );
		Nylon_Pay_Order::apply_status( $order, 'processing', array() );

		$this->assertFalse( $order->is_paid() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 0, $order->save_calls );
	}
}
