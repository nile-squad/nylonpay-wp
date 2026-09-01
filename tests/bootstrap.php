<?php
/**
 * PHPUnit bootstrap — pure-logic tests, no WordPress, no database.
 *
 * Defines just enough of the WordPress/WooCommerce surface for the real
 * plugin classes to load and run unmodified, then requires them. Every test
 * exercises actual production code; only WordPress itself is faked.
 *
 * Run with: php tools/phpunit.phar   (see phpunit.xml for config)
 */

define( 'ABSPATH', __DIR__ . '/' );

$plugin_dir = dirname( __DIR__ ) . '/';
define( 'NYLON_PAY_PLUGIN_DIR', $plugin_dir );
define( 'NYLON_PAY_PLUGIN_URL', 'https://example.test/wp-content/plugins/nylon-pay-woocommerce/' );
define( 'NYLON_PAY_VERSION', '1.0.0-test' );

// ---------------------------------------------------------------------------
// In-memory state the WP function stubs below read/write. Tests reset these
// directly between cases (see tests/TestCase.php).
// ---------------------------------------------------------------------------

$GLOBALS['npt_options']               = array();
$GLOBALS['npt_transients']            = array();
$GLOBALS['npt_orders']                = array();
$GLOBALS['npt_remote_post_calls']     = array();
$GLOBALS['npt_remote_post_responder'] = null;

// ---------------------------------------------------------------------------
// WordPress function stubs — only what the classes under test actually call.
// ---------------------------------------------------------------------------

function sanitize_text_field( $value ) {
	return is_string( $value ) ? trim( $value ) : $value;
}

function sanitize_email( $value ) {
	return is_string( $value ) ? trim( $value ) : $value;
}

function absint( $value ) {
	return abs( (int) $value );
}

function __( $text, $domain = null ) { // phpcs:ignore
	return $text;
}

function esc_html__( $text, $domain = null ) {
	return $text;
}

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

function wp_rand( $min = 0, $max = 0 ) {
	$max = $max ?: $min;
	return $min === $max ? $min : random_int( (int) $min, (int) $max );
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['npt_options'] ) ? $GLOBALS['npt_options'][ $name ] : $default;
}

function get_transient( $key ) {
	return array_key_exists( $key, $GLOBALS['npt_transients'] ) ? $GLOBALS['npt_transients'][ $key ] : false;
}

function set_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['npt_transients'][ $key ] = $value;
	return true;
}

function wc_get_order( $order_id ) {
	return isset( $GLOBALS['npt_orders'][ $order_id ] ) ? $GLOBALS['npt_orders'][ $order_id ] : false;
}

function rest_url( $path = '' ) {
	return 'https://example.test/wp-json/' . ltrim( $path, '/' );
}

function wp_create_nonce( $action = -1 ) {
	return 'test-nonce';
}

function wp_register_script( ...$args ) {
	return true;
}

function wp_set_script_translations( ...$args ) {
	return true;
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['npt_remote_post_calls'][] = array(
		'url'  => $url,
		'args' => $args,
	);

	$responder = $GLOBALS['npt_remote_post_responder'];
	if ( null === $responder ) {
		return new WP_Error( 'stub_no_responder', 'No wp_remote_post responder configured for this test.' );
	}

	return call_user_func( $responder, $url, $args );
}

function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
}

// ---------------------------------------------------------------------------
// Minimal WP_Error.
// ---------------------------------------------------------------------------

class WP_Error {
	private $message;

	public function __construct( $code = '', $message = '' ) {
		$this->message = $message;
	}

	public function get_error_message() {
		return $this->message;
	}
}

// ---------------------------------------------------------------------------
// Minimal REST classes.
// ---------------------------------------------------------------------------

class WP_REST_Server {
	const READABLE  = 'GET';
	const CREATABLE = 'POST';
}

class WP_REST_Response {
	private $data;
	private $status;

	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}

	public function get_data() {
		return $this->data;
	}

	public function get_status() {
		return $this->status;
	}
}

class WP_REST_Request {
	private $params;

	public function __construct( array $params = array() ) {
		$this->params = $params;
	}

	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
}

// ---------------------------------------------------------------------------
// A configurable WC_Order test double. Real production code only ever calls
// documented WC_Order methods, so this stub stands in without needing
// WooCommerce or a database. Call counts let tests assert idempotency.
// ---------------------------------------------------------------------------

class WC_Order {
	public $status          = 'pending';
	public $paid            = false;
	public $meta            = array();
	public $order_key       = 'wc_order_test_key';
	public $payment_method  = 'nylon_pay';
	public $payment_complete_calls = array();
	public $update_status_calls    = array();
	public $save_calls      = 0;

	private $id;

	public function __construct( $id = 1 ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function is_paid() {
		return $this->paid;
	}

	public function get_status() {
		return $this->status;
	}

	public function payment_complete( $transaction_id = '' ) {
		$this->paid                     = true;
		$this->status                   = 'processing';
		$this->payment_complete_calls[] = $transaction_id;
	}

	public function update_status( $status, $note = '' ) {
		$this->status                = $status;
		$this->update_status_calls[] = array( $status, $note );
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}

	public function add_order_note( $note ) {
		// Notes aren't asserted on directly; presence of the call is enough
		// (payment_complete_calls / update_status_calls already give assertion hooks).
		return true;
	}

	public function save() {
		++$this->save_calls;
	}

	public function get_order_key() {
		return $this->order_key;
	}

	public function get_payment_method() {
		return $this->payment_method;
	}
}

// ---------------------------------------------------------------------------
// Minimal WooCommerce Blocks payment-method-registration surface — kept in
// its own namespaced file (see tests/wc-blocks-stubs.php).
// ---------------------------------------------------------------------------

require_once __DIR__ . '/wc-blocks-stubs.php';

// ---------------------------------------------------------------------------
// Load the real plugin source under test.
// ---------------------------------------------------------------------------

require_once NYLON_PAY_PLUGIN_DIR . 'includes/class-nylon-pay-order.php';
require_once NYLON_PAY_PLUGIN_DIR . 'includes/class-nylon-pay-api.php';
require_once NYLON_PAY_PLUGIN_DIR . 'includes/class-nylon-pay-status-endpoint.php';
require_once NYLON_PAY_PLUGIN_DIR . 'includes/class-nylon-pay-blocks-support.php';

require_once __DIR__ . '/TestCase.php';
