<?php
/**
 * Uninstall cleanup for Nylon Pay for WooCommerce.
 *
 * Runs when the plugin is deleted from the WordPress admin. Removes the
 * gateway settings, which hold the API key, the API secret and the webhook
 * secret, plus every transient the plugin created. Order meta (references,
 * transaction ids) stays: it is the store's own transaction history.
 *
 * @package NylonPay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_nylon_pay_settings' );

// The idempotency and status-cache transients: keyed on event+reference and
// on the payment reference respectively.
global $wpdb;

$transient_names = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_nylon_pay_wh_' ) . '%',
		$wpdb->esc_like( '_transient_nylon_pay_status_' ) . '%'
	)
);

foreach ( (array) $transient_names as $option_name ) {
	delete_option( $option_name );
	delete_option( str_replace( '_transient_', '_transient_timeout_', $option_name ) );
}
