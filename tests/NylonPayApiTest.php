<?php
/**
 * Tests for Nylon_Pay_API: JCS conformance (V1-V7), response signature & nonce
 * verification (Spec D15/D21), fresh per-retry signing (Spec D19), currency-aware
 * phone normalization (Spec 2.9.0), and error-code parsing.
 */

final class NylonPayApiTest extends Nylon_Pay_TestCase {

	const API_KEY    = 'npk_test_api_123';
	const API_SECRET = 'nps_test_conformance_secret';

	public function test_canonical_json_matches_spec_conformance_vectors_v1_to_v7(): void {
		$fingerprint = str_repeat( 'a', 64 );
		$nonce       = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6';
		$timestamp   = '1718976000000';

		$vectors = array(
			array(
				'{"amount":5000,"currency":"UGX","customer":{"name":"John Doe","phoneNumber":"+256700000000"},"description":"Test payment","reference":"ORDER-2026-001","metadata":{"orderId":"12345","items":"3"}}',
				'{"amount":5000,"currency":"UGX","customer":{"name":"John Doe","phoneNumber":"+256700000000"},"description":"Test payment","metadata":{"items":"3","orderId":"12345"},"reference":"ORDER-2026-001"}',
				'dc6e1717d7c37d7a3b334087d9882c07663edb2dfc8f2f06cd77c0d2d8a58686',
			),
			array(
				'{"metadata":{"items":"3","orderId":"12345"},"reference":"ORDER-2026-001","description":"Test payment","customer":{"phoneNumber":"+256700000000","name":"John Doe"},"currency":"UGX","amount":5000}',
				'{"amount":5000,"currency":"UGX","customer":{"name":"John Doe","phoneNumber":"+256700000000"},"description":"Test payment","metadata":{"items":"3","orderId":"12345"},"reference":"ORDER-2026-001"}',
				'dc6e1717d7c37d7a3b334087d9882c07663edb2dfc8f2f06cd77c0d2d8a58686',
			),
			array(
				'{"items":[{"unitPrice":2000,"name":"Zeta","quantity":1},{"name":"Alpha","quantity":2,"unitPrice":500}],"tags":["b","a","c"],"amount":4500}',
				'{"amount":4500,"items":[{"name":"Zeta","quantity":1,"unitPrice":2000},{"name":"Alpha","quantity":2,"unitPrice":500}],"tags":["b","a","c"]}',
				'98478585cf5ce0193a9aa6a6e86ff7f5dfc025945d03547dd548b9356b797e4b',
			),
			array(
				'{"note":"café / 50% <b>&\"quoted\"</b>","path":"a/b/c","backslash":"x\\\\y","newline":"line1\nline2\ttab"}',
				'{"backslash":"x\\\\y","newline":"line1\nline2\ttab","note":"café / 50% <b>&\"quoted\"</b>","path":"a/b/c"}',
				'80eb3c6e35b8b3dcc67a57e056634b6f68f2f84b9454bea3aa5e86647eb47649',
			),
			array(
				'{"Z":1,"_x":2,"a":3,"A":4,"z":5,"0":6}',
				'{"0":6,"A":4,"Z":1,"_x":2,"a":3,"z":5}',
				'7b9da2fccf0140a7b721715b7b61f17ad3407bd40659b54d983c8e8379108adc',
			),
			array(
				'{"emptyObject":{},"emptyArray":[],"emptyString":"","zero":0}',
				'{"emptyArray":[],"emptyObject":{},"emptyString":"","zero":0}',
				'f1d8a628663cc9279c675b001e5142e10c6880c2713145f7ebb946c73af2e875',
			),
			array(
				'{"ÿ":1,"Ā":2,"a":3,"注文":4}',
				'{"a":3,"ÿ":1,"Ā":2,"注文":4}',
				'f43182515649622666b920ac1274d6be5ee395d7c295a4eab6e914a48b212a3a',
			),
		);

		foreach ( $vectors as $idx => $vector ) {
			$decoded   = json_decode( $vector[0], false );
			$canonical = Nylon_Pay_API::canonical_json( $decoded );
			$this->assertSame( $vector[1], $canonical, 'Vector V' . ( $idx + 1 ) . ' canonical mismatch' );

			$sig = hash_hmac( 'sha256', $fingerprint . '.' . $nonce . '.' . $timestamp . '.' . $canonical, self::API_SECRET );
			$this->assertSame( $vector[2], $sig, 'Vector V' . ( $idx + 1 ) . ' signature mismatch' );
		}
	}

	public function test_normalize_phone_supports_all_live_markets_and_9_digit_locals(): void {
		$this->assertSame( '256771234567', Nylon_Pay_API::normalize_phone( '0771234567', 'UGX' ) );
		$this->assertSame( '254710000000', Nylon_Pay_API::normalize_phone( '0710000000', 'KES' ) );
		$this->assertSame( '255712345678', Nylon_Pay_API::normalize_phone( '712345678', 'TZS' ) );
		$this->assertSame( '250723456789', Nylon_Pay_API::normalize_phone( '0723456789', 'RWF' ) );
		$this->assertSame( '243812345678', Nylon_Pay_API::normalize_phone( '0812345678', 'CDF' ) );
		$this->assertSame( '242061234567', Nylon_Pay_API::normalize_phone( '06 123 4567', 'XAF' ) );
		$this->assertSame( '254710000000', Nylon_Pay_API::normalize_phone( '+254 710 000 000', 'KES' ) );
	}

	public function test_rejects_missing_or_tampered_response_signature_and_nonce_mismatch(): void {
		$api = new Nylon_Pay_API( self::API_KEY, self::API_SECRET );

		// Missing _responseSignature -> fail closed.
		$GLOBALS['npt_remote_post_responder'] = function () {
			return array(
				'body'     => json_encode( array( 'status' => true, 'data' => array( 'status' => 'successful' ) ) ),
				'response' => array( 'code' => 200 ),
			);
		};
		$res = $api->get_status( '550e8400-e29b-41d4-a716-446655440000' );
		$this->assertFalse( $res['success'] );
		$this->assertSame( 'Could not verify the server response', $res['message'] );

		// Valid signature but replayed wrong _requestNonce -> fail closed.
		$GLOBALS['npt_remote_post_responder'] = function () {
			$data = array( 'status' => 'successful', '_requestNonce' => str_repeat( '0', 32 ) );
			$data['_responseSignature'] = hash_hmac( 'sha256', Nylon_Pay_API::canonical_json( (object) $data ), self::API_SECRET );
			return array(
				'body'     => json_encode( array( 'status' => true, 'data' => $data ) ),
				'response' => array( 'code' => 200 ),
			);
		};
		$res2 = $api->get_status( '550e8400-e29b-41d4-a716-446655440000' );
		$this->assertFalse( $res2['success'] );
		$this->assertSame( 'Could not verify the server response', $res2['message'] );
	}

	public function test_retries_sign_fresh_nonce_and_signature_with_identical_body(): void {
		$api      = new Nylon_Pay_API( self::API_KEY, self::API_SECRET );
		$attempts = 0;

		$GLOBALS['npt_remote_post_responder'] = function ( $url, $args ) use ( &$attempts ) {
			++$attempts;
			if ( $attempts < 2 ) {
				return array(
					'body'     => '{"message":"unavailable"}',
					'response' => array( 'code' => 503 ),
				);
			}
			$nonce = $args['headers']['x-nylon-nonce'];
			$data  = array( 'status' => 'pending', '_requestNonce' => $nonce );
			$data['_responseSignature'] = hash_hmac( 'sha256', Nylon_Pay_API::canonical_json( (object) $data ), self::API_SECRET );
			return array(
				'body'     => json_encode( array( 'status' => true, 'data' => $data ) ),
				'response' => array( 'code' => 200 ),
			);
		};

		$res = $api->get_status( '550e8400-e29b-41d4-a716-446655440000' );
		$this->assertTrue( $res['success'] );
		$this->assertSame( 2, $this->remote_post_call_count() );

		$first  = $GLOBALS['npt_remote_post_calls'][0]['args'];
		$second = $GLOBALS['npt_remote_post_calls'][1]['args'];
		$this->assertSame( 'error-code', $first['headers']['x-nylon-features'] );
		$this->assertSame( $first['body'], $second['body'] );
		$this->assertNotSame( $first['headers']['x-nylon-nonce'], $second['headers']['x-nylon-nonce'] );
		$this->assertNotSame( $first['headers']['x-nylon-signature'], $second['headers']['x-nylon-signature'] );
	}

	public function test_parse_error_message_reads_category_and_error_code(): void {
		$parsed = Nylon_Pay_API::parse_error_message( 'Payer declined -- error-type: provider -- error-code: pin_invalid' );
		$this->assertSame( 'Payer declined', $parsed['message'] );
		$this->assertSame( 'PROVIDER', $parsed['reason'] );
		$this->assertSame( 'pin_invalid', $parsed['code'] );
	}

	public function test_verify_webhook_signature_rejects_uppercase_hex(): void {
		$raw = wp_json_encode( array( 'delivery_id' => 'd1', 'timestamp' => gmdate( 'c' ) ) );
		$sig = hash_hmac( 'sha256', $raw, 'whsec_test' );
		$this->assertTrue( Nylon_Pay_API::verify_webhook_signature( $raw, $sig, 'whsec_test' ) );
		$this->assertFalse( Nylon_Pay_API::verify_webhook_signature( $raw, strtoupper( $sig ), 'whsec_test' ) );
	}
}
