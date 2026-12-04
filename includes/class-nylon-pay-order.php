<?php
/**
 * Nylon Pay order-status helper.
 *
 * Single source of truth for translating a Nylon Pay transaction status into a
 * WooCommerce order mutation, and into the coarse "state" the frontend modal
 * renders. Shared by the webhook, the hourly cron poller, and the realtime
 * status REST endpoint so that whichever one observes a resolution first
 * produces an identical, idempotent result.
 *
 * @package NylonPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies Nylon Pay transaction statuses to WooCommerce orders.
 *
 * All methods are static — this class holds no state.
 */
class Nylon_Pay_Order {

	/**
	 * Order statuses we treat as already resolved — never overwrite them.
	 *
	 * @var string[]
	 */
	private static $terminal_statuses = array( 'failed', 'cancelled', 'completed', 'processing', 'refunded' );

	/**
	 * Apply a Nylon Pay transaction status to a WooCommerce order.
	 *
	 * Only terminal statuses (successful / failed / cancelled) mutate the order.
	 * Non-terminal statuses (pending / processing) are intentionally no-ops so
	 * the order stays in 'pending' until it truly resolves. Every branch guards
	 * against double-processing so repeated calls are safe.
	 *
	 * @param WC_Order $order  The WooCommerce order.
	 * @param string   $status Normalised Nylon Pay status ('successful'|'failed'|'cancelled'|...).
	 * @param array    $data   Optional transaction data (id, failureReason, operatorTid).
	 */
	public static function apply_status( WC_Order $order, string $status, array $data = array() ): void {
		$txn_id    = isset( $data['id'] ) ? sanitize_text_field( $data['id'] ) : '';
		$reference = isset( $data['reference'] ) ? sanitize_text_field( $data['reference'] ) : '';

		switch ( $status ) {

			case 'successful':
				if ( ! $order->is_paid() ) {
					$order->payment_complete( $txn_id );
					if ( $txn_id ) {
						$order->update_meta_data( '_nylon_pay_transaction_id', $txn_id );
					}
					$operator_tid = isset( $data['operatorTid'] ) ? sanitize_text_field( $data['operatorTid'] ) : '';
					if ( $operator_tid ) {
						$order->update_meta_data( '_nylon_pay_operator_tid', $operator_tid );
					}
					$order->add_order_note(
						sprintf(
							// translators: %s is the Nylon Pay reference of the payment.
							__( 'Nylon Pay: Payment confirmed (reference %s).', 'nylon-pay-woocommerce' ),
							$reference ? $reference : __( 'unknown', 'nylon-pay-woocommerce' )
						)
					);
					$order->save();
				}
				break;

			case 'failed':
				if ( ! in_array( $order->get_status(), self::$terminal_statuses, true ) ) {
					$reason = isset( $data['failureReason'] ) ? sanitize_text_field( $data['failureReason'] ) : '';
					$order->update_status(
						'failed',
						sprintf(
							// translators: 1: the Nylon Pay reference, 2: the failure reason reported by Nylon Pay.
							__( 'Nylon Pay: Payment failed (reference %1$s). Reason: %2$s', 'nylon-pay-woocommerce' ),
							$reference ? $reference : __( 'unknown', 'nylon-pay-woocommerce' ),
							$reason ? $reason : __( 'Unknown', 'nylon-pay-woocommerce' )
						)
					);
					$order->update_meta_data( '_nylon_pay_processed', 'yes' );
					$order->save();
				}
				break;

			case 'cancelled':
				if ( ! in_array( $order->get_status(), self::$terminal_statuses, true ) ) {
					$order->update_status(
						'cancelled',
						sprintf(
							// translators: %s is the Nylon Pay reference of the payment.
							__( 'Nylon Pay: Payment cancelled (reference %s).', 'nylon-pay-woocommerce' ),
							$reference ? $reference : __( 'unknown', 'nylon-pay-woocommerce' )
						)
					);
					$order->update_meta_data( '_nylon_pay_processed', 'yes' );
					$order->save();
				}
				break;
		}
	}

	/**
	 * Convert the order total to the smallest currency unit accepted by Nylon Pay.
	 *
	 * UGX, KES, TZS, RWF, CDF and XAF have no subunits — pass as whole integers.
	 * USD, EUR, and GBP are expressed in cents (× 100).
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return int
	 */
	public static function amount_in_smallest_unit( WC_Order $order ): int {
		$currency              = (string) $order->get_currency();
		$no_subunit_currencies = array( 'UGX', 'KES', 'TZS', 'RWF', 'CDF', 'XAF' );

		if ( in_array( $currency, $no_subunit_currencies, true ) ) {
			return (int) round( (float) $order->get_total() );
		}

		return (int) round( (float) $order->get_total() * 100 );
	}

	/**
	 * Map a raw Nylon Pay transaction status to the frontend modal state.
	 *
	 * "awaiting_pin" is surfaced from the pending status because the API does
	 * not emit a distinct awaiting-PIN event — that is when the customer is
	 * expected to approve the mobile-money prompt on their phone.
	 *
	 * @param string $status Raw Nylon Pay status.
	 * @return string One of: awaiting_pin|processing|success|failed|cancelled.
	 */
	public static function state_from_status( string $status ): string {
		switch ( $status ) {
			case 'successful':
				return 'success';
			case 'failed':
				return 'failed';
			case 'cancelled':
				return 'cancelled';
			case 'processing':
				return 'processing';
			case 'pending':
			case '':
				return 'awaiting_pin';
			default:
				// Unknown/intermediate — keep the shopper waiting rather than error.
				return 'processing';
		}
	}

	/**
	 * Derive the modal state from an already-resolved WooCommerce order status.
	 *
	 * Used as a fast path when the order has already been settled by a webhook
	 * or a previous poll, avoiding an unnecessary upstream status call.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return string|null Modal state, or null when the order is not yet resolved.
	 */
	public static function state_from_order( WC_Order $order ): ?string {
		if ( $order->is_paid() ) {
			return 'success';
		}

		switch ( $order->get_status() ) {
			case 'failed':
				return 'failed';
			case 'cancelled':
				return 'cancelled';
			default:
				return null;
		}
	}
}
