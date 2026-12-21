<?php
/**
 * Nylon Pay API wrapper.
 *
 * Implements the Nile.js envelope protocol for making raw HTTP calls to the
 * Nylon Pay backend. No WooCommerce dependencies -- this class is pure PHP.
 *
 * @package NylonPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP client for the Nylon Pay API.
 *
 * Every request is a single POST to the /api/services endpoint wrapped in a
 * signed Nile.js envelope. The protocol spec lives in the public SDK spec:
 * https://github.com/nile-squad/specs/tree/main/nylonpay-sdk-spec
 */
class Nylon_Pay_API {

	/** Default production endpoint. */
	const DEFAULT_BASE_URL = 'https://api.nylonpay.com/api/services';

	/** Original production endpoint, still served for legacy integrations. */
	const LEGACY_BASE_URL = 'https://api.nylonpay.nilesquad.com/api/services';

	/** Maximum accepted response body size (10 MB). */
	const MAX_RESPONSE_BYTES = 10485760;

	/** Dial codes per supported payment currency. */
	const DIAL_BY_CURRENCY = array(
		'CDF' => '243',
		'KES' => '254',
		'RWF' => '250',
		'TZS' => '255',
		'UGX' => '256',
		'XAF' => '242',
		'ZMW' => '260',
	);

	/**
	 * @var string Merchant API key (npk_test_... or npk_live_...).
	 */
	private $api_key;

	/**
	 * @var string Merchant API secret (nps_...).
	 */
	private $api_secret;

	/**
	 * @var string Base URL for every API request.
	 */
	private $base_url;

	/**
	 * @var string|null Cached per-process server fingerprint.
	 */
	private static $cached_fingerprint = null;

	/**
	 * Constructor.
	 *
	 * @param string $api_key    Merchant API key.
	 * @param string $api_secret Merchant API secret.
	 * @param string $base_url   Optional endpoint override.
	 */
	public function __construct( string $api_key, string $api_secret, string $base_url = self::DEFAULT_BASE_URL ) {
		$this->api_key    = $api_key;
		$this->api_secret = $api_secret;
		$this->base_url   = '' !== trim( $base_url ) ? $base_url : self::DEFAULT_BASE_URL;
	}

	// -------------------------------------------------------------------------
	// Public API methods
	// -------------------------------------------------------------------------

	/**
	 * Normalize a phone number to international digits without a leading +.
	 *
	 * Strips whitespace and a leading +, then applies the payment currency's
	 * dial code to 10-digit local numbers starting with 0 and to 9-digit local
	 * numbers (Republic of Congo numbers keep their leading 0: 061234567 with
	 * XAF becomes 242061234567). Unknown currencies default to Uganda (256).
	 *
	 * @param string $phone    Raw phone input.
	 * @param string $currency ISO 4217 currency code.
	 * @return string Normalized digits.
	 */
	public static function normalize_phone( string $phone, string $currency = 'UGX' ): string {
		$normalized = preg_replace( '/\s+/', '', $phone );
		if ( null === $normalized ) {
			$normalized = $phone;
		}
		$normalized = ltrim( $normalized, '+' );

		$upper = strtoupper( $currency );
		$dial  = isset( self::DIAL_BY_CURRENCY[ $upper ] ) ? self::DIAL_BY_CURRENCY[ $upper ] : '256';

		if ( str_starts_with( $normalized, '0' ) && 10 === strlen( $normalized ) ) {
			$normalized = $dial . substr( $normalized, 1 );
		} elseif ( 1 === preg_match( '/^\d{9}$/', $normalized ) ) {
			$normalized = $dial . $normalized;
		}

		return $normalized;
	}

	/**
	 * Initiate a mobile money or bank transfer collection.
	 *
	 * @param array $args {
	 *   @type int    $amount        Amount in smallest currency unit.
	 *   @type string $currency      ISO currency code e.g. 'UGX'.
	 *   @type string $description   Human-readable payment description.
	 *   @type string $customer_name Customer full name.
	 *   @type string $phone_number  Phone number in any accepted local or international format.
	 *   @type string $email         (optional) Customer email.
	 *   @type string $reference     UUID (v4) unique reference.
	 *   @type string $method        (optional) 'mobileMoney' or 'bank'.
	 *   @type array  $metadata      (optional) Arbitrary key/value pairs.
	 * }
	 * @return array { success: bool, data?: array, message?: string, reason?: string, code?: string }
	 */
	public function collect_payment( array $args ): array {
		$currency   = sanitize_text_field( $args['currency'] );
		$normalized = self::normalize_phone( sanitize_text_field( $args['phone_number'] ), $currency );

		$payload = array(
			'amount'      => absint( $args['amount'] ),
			'currency'    => $currency,
			'description' => sanitize_text_field( $args['description'] ),
			'reference'   => sanitize_text_field( $args['reference'] ),
			'customer'    => array(
				'name'        => sanitize_text_field( $args['customer_name'] ),
				'phoneNumber' => $normalized,
			),
		);

		if ( ! empty( $args['email'] ) ) {
			$payload['customer']['email'] = sanitize_email( $args['email'] );
		}

		if ( ! empty( $args['method'] ) ) {
			$payload['method'] = sanitize_text_field( $args['method'] );
		}

		if ( ! empty( $args['metadata'] ) && is_array( $args['metadata'] ) ) {
			// Ensure metadata always encodes as a JSON object even for numeric keys.
			$payload['metadata'] = (object) $args['metadata'];
		}

		return $this->make_request( 'sdk-collect-payment-and-resolve', $payload );
	}

	/**
	 * Get the current status of a transaction by reference.
	 *
	 * @param string $reference The unique payment reference (UUID).
	 * @return array { success: bool, data?: array, message?: string, reason?: string, code?: string }
	 */
	public function get_status( string $reference ): array {
		$payload = array(
			'reference' => sanitize_text_field( $reference ),
		);

		return $this->make_request( 'sdk-get-status', $payload );
	}

	/**
	 * Verify a webhook signature from the Nylon Pay platform.
	 *
	 * The signature arrives in the `x-nylon-signature` HTTP header as canonical
	 * 64-character lowercase hex HMAC-SHA256 over the raw request body bytes.
	 *
	 * @param string $raw_body  Raw POST body string received from Nylon Pay.
	 * @param string $signature The x-nylon-signature header value.
	 * @param string $secret    Webhook secret from the Nylon Pay dashboard.
	 * @return bool True only when signature matches and payload is fresh (<= 300 s).
	 */
	public static function verify_webhook_signature( string $raw_body, string $signature, string $secret ): bool {
		if ( '' === $secret || '' === $signature || '' === $raw_body ) {
			return false;
		}

		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $signature ) ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $raw_body, $secret );

		if ( ! hash_equals( $expected, $signature ) ) {
			return false;
		}

		// Freshness check -- guard against replayed webhooks.
		$body = json_decode( $raw_body, true );
		if ( ! is_array( $body ) || ! isset( $body['timestamp'] ) || '' === $body['timestamp'] ) {
			return false;
		}

		$ts_raw = $body['timestamp'];

		if ( is_numeric( $ts_raw ) ) {
			$ts_ms = (float) $ts_raw;
			// Distinguish seconds from milliseconds.
			$ts_ms = $ts_ms < 1.0e12 ? $ts_ms * 1000.0 : $ts_ms;
		} else {
			$parsed = strtotime( (string) $ts_raw );
			if ( false === $parsed ) {
				return false;
			}
			$ts_ms = (float) $parsed * 1000.0;
		}

		$age_seconds = abs( ( microtime( true ) * 1000 - $ts_ms ) / 1000 );

		return $age_seconds <= 300;
	}

	/**
	 * Encode a value to RFC 8785 (JCS) canonical JSON.
	 *
	 * Object keys are recursively sorted by UTF-16 code unit order (big-endian
	 * UTF-16 byte order) so canonical strings match JavaScript's JSON.stringify
	 * and the Nylon Pay backend verifier across all Unicode keys (V1-V7).
	 *
	 * @param mixed $value Value to encode.
	 * @return string Canonical JSON with no extra whitespace.
	 */
	public static function canonical_json( $value ): string {
		$sorted = self::sort_value( $value );

		return json_encode(
			$sorted,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR
		);
	}

	/**
	 * Strip the backend's machine-readable suffix (`-- error-type:` and optional
	 * `-- error-code:`) from a server error message.
	 *
	 * @param string $message Raw server error message.
	 * @return array{message: string, reason: string, code: string|null}
	 */
	public static function parse_error_message( string $message ): array {
		$known = array(
			'auth'       => 'AUTH',
			'validation' => 'VALIDATION',
			'limit'      => 'LIMIT',
			'rate_limit' => 'RATE_LIMIT',
			'account'    => 'ACCOUNT',
			'provider'   => 'PROVIDER',
			'duplicate'  => 'DUPLICATE',
			'not_found'  => 'NOT_FOUND',
			'internal'   => 'INTERNAL',
			'network'    => 'NETWORK',
			'timeout'    => 'TIMEOUT',
		);

		if ( 1 === preg_match( '/^(.*?)\s*--\s*error-type:\s*([a-z_]+)(?:\s*--\s*error-code:\s*([a-z0-9_]+))?\s*$/is', $message, $matches ) ) {
			$category = strtolower( $matches[2] );
			if ( isset( $known[ $category ] ) ) {
				return array(
					'message' => trim( $matches[1] ),
					'reason'  => $known[ $category ],
					'code'    => isset( $matches[3] ) && '' !== $matches[3] ? $matches[3] : null,
				);
			}
		}

		return array(
			'message' => $message,
			'reason'  => 'INTERNAL',
			'code'    => null,
		);
	}

	// -------------------------------------------------------------------------
	// Private helpers -- Nile.js envelope + HMAC-SHA256 signing & verification
	// -------------------------------------------------------------------------

	/**
	 * Build the signed Nile.js envelope and POST it; retry on transient failures.
	 *
	 * The request body (including the idempotency reference) stays constant across
	 * retries, while each attempt gets a fresh nonce, timestamp, and signature so
	 * retries are never rejected as nonce replays (Spec D19).
	 *
	 * Every `status: true` response is verified fail-closed against
	 * `_responseSignature` and `_requestNonce` before data is returned (Spec D15/D21).
	 *
	 * @param string $action  SDK action name e.g. 'sdk-collect-payment-and-resolve'.
	 * @param array  $payload Action-specific fields (without _fingerprint).
	 * @return array { success: bool, data?: array, message?: string, reason?: string, code?: string }
	 */
	private function make_request( string $action, array $payload ): array {
		$fingerprint             = $this->generate_fingerprint();
		$payload['_fingerprint'] = $fingerprint;

		$envelope = array(
			'intent'  => 'execute',
			'service' => 'sdk',
			'action'  => $action,
			'payload' => $payload,
		);
		$encoded_body = self::canonical_json( $envelope );

		$retryable_codes = array( 408, 429, 500, 502, 503, 504 );
		$max_retries     = 3;

		for ( $attempt = 0; $attempt <= $max_retries; $attempt++ ) {
			if ( $attempt > 0 ) {
				// Exponential backoff: 2^(attempt-1) seconds + up to 0.5 s jitter.
				$delay_ms = (int) ( pow( 2, $attempt - 1 ) * 1000 + wp_rand( 0, 500 ) );
				usleep( $delay_ms * 1000 );
			}

			// Fresh nonce, timestamp, and signature on every attempt (Spec D19).
			$nonce        = $this->generate_nonce();
			$timestamp_ms = (string) (int) floor( microtime( true ) * 1000 );
			$signature    = $this->create_signature( $fingerprint, $nonce, $timestamp_ms, $payload );

			$headers = array(
				'Content-Type'      => 'application/json',
				'Accept'            => 'application/json',
				'x-nylon-features'  => 'error-code',
				'x-nylon-key'       => $this->api_key,
				'x-nylon-nonce'     => $nonce,
				'x-nylon-signature' => $signature,
				'x-nylon-timestamp' => $timestamp_ms,
			);

			$response = wp_remote_post(
				$this->base_url,
				array(
					'timeout' => 90,
					'headers' => $headers,
					'body'    => $encoded_body,
				)
			);

			if ( is_wp_error( $response ) ) {
				if ( $attempt === $max_retries ) {
					return array(
						'success' => false,
						'reason'  => 'SERVICES_DOWN',
						'message' => $response->get_error_message(),
					);
				}
				continue;
			}

			$status_code   = (int) wp_remote_retrieve_response_code( $response );
			$response_body = (string) wp_remote_retrieve_body( $response );

			if ( strlen( $response_body ) > self::MAX_RESPONSE_BYTES ) {
				return array(
					'success' => false,
					'reason'  => 'INTERNAL',
					'message' => 'Received an invalid response from the server',
				);
			}

			if ( in_array( $status_code, $retryable_codes, true ) && $attempt < $max_retries ) {
				continue;
			}

			$decoded = json_decode( $response_body, true );

			if ( $status_code >= 200 && $status_code < 300 ) {
				if ( ! is_array( $decoded ) || ! array_key_exists( 'status', $decoded ) ) {
					return array(
						'success' => false,
						'reason'  => 'INTERNAL',
						'message' => 'Received an invalid response from the server',
					);
				}

				if ( empty( $decoded['status'] ) ) {
					$raw_msg = isset( $decoded['message'] ) ? (string) $decoded['message'] : '';
					$parsed  = self::parse_error_message( $raw_msg );
					return array(
						'success' => false,
						'reason'  => $parsed['reason'],
						'code'    => $parsed['code'],
						'message' => $parsed['message'],
					);
				}

				$verified = $this->verify_success_response( $response_body, $decoded, $nonce );
				if ( null === $verified ) {
					return array(
						'success' => false,
						'reason'  => 'INTERNAL',
						'message' => 'Could not verify the server response',
					);
				}

				return array(
					'success' => true,
					'data'    => $verified,
					'message' => isset( $decoded['message'] ) ? (string) $decoded['message'] : '',
				);
			}

			if ( in_array( $status_code, array( 502, 503, 504 ), true ) ) {
				return array(
					'success' => false,
					'reason'  => 'SERVICES_DOWN',
					'message' => 'Nylon Pay services seem to be down',
				);
			}

			$raw_msg = is_array( $decoded ) && isset( $decoded['message'] )
				? (string) $decoded['message']
				: sprintf( 'HTTP %d', $status_code );
			$parsed  = self::parse_error_message( $raw_msg );

			return array(
				'success' => false,
				'reason'  => $parsed['reason'],
				'code'    => $parsed['code'],
				'message' => $parsed['message'],
				'data'    => is_array( $decoded ) ? $decoded : array(),
			);
		}

		return array(
			'success' => false,
			'reason'  => 'SERVICES_DOWN',
			'message' => 'Nylon Pay services seem to be down',
		);
	}

	/**
	 * Fail-closed verification of `_responseSignature` and `_requestNonce`
	 * on an authenticated success response (Spec D15 & D21).
	 *
	 * Decodes the body a second time with objects preserved as `stdClass` so
	 * empty JSON objects (`{}`) stay `{}` instead of becoming PHP `[]`.
	 *
	 * @param string $raw_body   Raw HTTP response body.
	 * @param array  $decoded    Associative-decoded envelope.
	 * @param string $sent_nonce Nonce sent in `x-nylon-nonce` for this attempt.
	 * @return array|null Verified `data` array with internal fields stripped, or null on failure.
	 */
	private function verify_success_response( string $raw_body, array $decoded, string $sent_nonce ): ?array {
		$data = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : null;
		if ( null === $data ) {
			return null;
		}

		$response_sig = isset( $data['_responseSignature'] ) && is_string( $data['_responseSignature'] )
			? $data['_responseSignature']
			: null;
		if ( null === $response_sig || 1 !== preg_match( '/^[0-9a-f]{64}$/', $response_sig ) ) {
			return null;
		}

		$obj_envelope = json_decode( $raw_body, false );
		if ( ! $obj_envelope instanceof \stdClass || ! isset( $obj_envelope->data ) || ! $obj_envelope->data instanceof \stdClass ) {
			return null;
		}

		$signed_obj = clone $obj_envelope->data;
		unset( $signed_obj->_responseSignature );

		$expected_sig = hash_hmac( 'sha256', self::canonical_json( $signed_obj ), $this->api_secret );
		if ( ! hash_equals( $expected_sig, $response_sig ) ) {
			return null;
		}

		$echoed_nonce = isset( $data['_requestNonce'] ) && is_string( $data['_requestNonce'] )
			? $data['_requestNonce']
			: null;
		if ( null === $echoed_nonce || ! hash_equals( $sent_nonce, $echoed_nonce ) ) {
			return null;
		}

		unset( $data['_responseSignature'], $data['_requestNonce'] );
		return $data;
	}

	/**
	 * Build the stable per-process server fingerprint (Spec D4).
	 *
	 * @return string 64-character lowercase hex SHA-256.
	 */
	private function generate_fingerprint(): string {
		if ( null === self::$cached_fingerprint ) {
			$host = gethostname();
			$info = sprintf(
				'type:%s|platform:%s|arch:%s|release:%s|hostname:%s',
				php_uname( 's' ),
				strtolower( php_uname( 's' ) ),
				php_uname( 'm' ),
				php_uname( 'r' ),
				false !== $host ? $host : 'unknown'
			);
			self::$cached_fingerprint = hash( 'sha256', $info );
		}

		return self::$cached_fingerprint;
	}

	/**
	 * Generate a cryptographically random nonce (16 random bytes = 32 hex chars).
	 *
	 * @return string 32-character lowercase hex string.
	 */
	private function generate_nonce(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Compute the HMAC-SHA256 request signature.
	 *
	 * Signature message: fingerprint + "." + nonce + "." + timestamp_ms + "." + canonicalJSON(payload)
	 *
	 * @param string $fingerprint  Server fingerprint hex.
	 * @param string $nonce        Random nonce hex.
	 * @param string $timestamp_ms Unix timestamp in milliseconds as a string.
	 * @param array  $payload      Request payload (will be canonical-JSON encoded).
	 * @return string Lowercase hex HMAC-SHA256.
	 */
	private function create_signature( string $fingerprint, string $nonce, string $timestamp_ms, array $payload ): string {
		$canonical = self::canonical_json( $payload );
		$message   = $fingerprint . '.' . $nonce . '.' . $timestamp_ms . '.' . $canonical;

		return hash_hmac( 'sha256', $message, $this->api_secret );
	}

	/**
	 * Compare two keys by UTF-16 code unit (RFC 8785 JCS ordering).
	 *
	 * @param string $first  First key.
	 * @param string $second Second key.
	 * @return int Comparison result.
	 */
	private static function compare_keys( string $first, string $second ): int {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$first_bytes  = mb_convert_encoding( $first, 'UTF-16BE', 'UTF-8' );
			$second_bytes = mb_convert_encoding( $second, 'UTF-16BE', 'UTF-8' );
			return $first_bytes <=> $second_bytes;
		}
		return strcmp( $first, $second );
	}

	/**
	 * Recursively sort object/map keys by UTF-16 code unit while preserving list order.
	 *
	 * @param mixed $value Value to sort.
	 * @return mixed Sorted value.
	 */
	private static function sort_value( $value ) {
		if ( is_object( $value ) ) {
			return (object) self::sort_associative( (array) $value );
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( array_is_list( $value ) ) {
			return array_map( array( self::class, 'sort_value' ), $value );
		}

		return self::sort_associative( $value );
	}

	/**
	 * Sort an associative array's keys by UTF-16 code unit.
	 *
	 * @param array $value Associative array.
	 * @return array Sorted array.
	 */
	private static function sort_associative( array $value ): array {
		$keys = array_keys( $value );
		usort(
			$keys,
			static function ( $a, $b ): int {
				return self::compare_keys( (string) $a, (string) $b );
			}
		);

		$sorted = array();
		foreach ( $keys as $key ) {
			$sorted[ $key ] = self::sort_value( $value[ $key ] );
		}

		return $sorted;
	}
}
