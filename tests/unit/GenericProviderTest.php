<?php
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		return $GLOBALS['swps_test_options'][ $option ] ?? $default;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['swps_test_last_post'] = array( 'url' => $url, 'args' => $args );
		return $GLOBALS['swps_test_http_response'];
	}
}
if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	function wp_safe_remote_post( $url, $args = array() ) {
		return wp_remote_post( $url, $args );
	}
}
if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) {
		$GLOBALS['swps_test_last_get'] = array( 'url' => $url, 'args' => $args );
		return $GLOBALS['swps_test_http_response'];
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		if ( is_array( $protocols ) && ! in_array( strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ), array_map( 'strtolower', $protocols ), true ) ) {
			return '';
		}
		return $url;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return $response['response']['code'] ?? 0;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return $response['body'] ?? '';
	}
}

require_once __DIR__ . '/../../includes/class-ai-provider.php';
require_once __DIR__ . '/../../includes/providers/ai/class-anthropic-provider.php';
require_once __DIR__ . '/../../includes/providers/ai/class-generic-provider.php';

final class GenericProviderTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['swps_test_options']       = array();
		$GLOBALS['swps_test_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}',
		);
	}

	public function test_identity_and_manual_model(): void {
		$provider = new SWPS_Generic_Provider();
		$this->assertSame( 'generic', $provider->get_slug() );
		$this->assertSame( 'swps_generic_api_key', $provider->get_api_key_option() );

		$provider->set_connection( 'https://openrouter.ai/api/v1', 'openai/gpt-4.1-mini', 'openai' );
		$this->assertSame( 'openai/gpt-4.1-mini', $provider->get_validated_model() );
		$this->assertSame( array( 'openai/gpt-4.1-mini' => 'openai/gpt-4.1-mini' ), $provider->get_available_models() );
	}

	public function test_builds_openai_urls_from_base_and_full_endpoints(): void {
		$this->assertSame(
			'https://openrouter.ai/api/v1/chat/completions',
			SWPS_Generic_Provider::build_url( 'https://openrouter.ai/api/v1/', 'openai' )
		);
		$this->assertSame(
			'https://openrouter.ai/api/v1/models',
			SWPS_Generic_Provider::build_url( 'https://openrouter.ai/api/v1/chat/completions', 'openai', 'models' )
		);
		$this->assertSame(
			'https://openrouter.ai/api/v1/chat/completions',
			SWPS_Generic_Provider::build_url( 'https://openrouter.ai/api/v1/chat/completions', 'openai' )
		);
	}

	public function test_builds_anthropic_urls_and_rejects_ambiguous_urls(): void {
		$this->assertSame(
			'https://anthropic.example/v1/messages',
			SWPS_Generic_Provider::build_url( 'https://anthropic.example/v1', 'anthropic' )
		);
		$this->assertSame(
			'https://anthropic.example/v1/models',
			SWPS_Generic_Provider::build_url( 'https://anthropic.example/v1/messages', 'anthropic', 'models' )
		);
		$this->assertSame( '', SWPS_Generic_Provider::build_url( 'ftp://example.com/v1', 'openai' ) );
		$this->assertSame( '', SWPS_Generic_Provider::build_url( 'https://key@example.com/v1', 'openai' ) );
		$this->assertSame( '', SWPS_Generic_Provider::build_url( 'https://example.com/v1?key=secret', 'openai' ) );
	}

	public function test_openai_test_key_uses_bearer_auth_and_chat_completions_body(): void {
		$provider = new SWPS_Generic_Provider();
		$provider->set_connection( 'https://openrouter.ai/api/v1', 'openai/gpt-4.1-mini', 'openai' );

		$this->assertTrue( $provider->test_key( 'router-secret' ) );
		$request = $GLOBALS['swps_test_last_post'];
		$this->assertSame( 'https://openrouter.ai/api/v1/chat/completions', $request['url'] );
		$this->assertSame( 'Bearer router-secret', $request['args']['headers']['Authorization'] );
		$body = json_decode( $request['args']['body'], true );
		$this->assertSame( 'openai/gpt-4.1-mini', $body['model'] );
		$this->assertSame( 10, $body['max_tokens'] );
		$this->assertSame( 'user', $body['messages'][0]['role'] );
	}

	public function test_anthropic_test_key_uses_x_api_key_and_messages_body(): void {
		$GLOBALS['swps_test_http_response']['body'] = '{"content":[{"type":"text","text":"ok"}],"stop_reason":"end_turn"}';
		$provider = new SWPS_Generic_Provider();
		$provider->set_connection( 'https://anthropic.example/v1/messages', 'claude-sonnet-4-6', 'anthropic' );

		$this->assertTrue( $provider->test_key( 'anthropic-secret' ) );
		$request = $GLOBALS['swps_test_last_post'];
		$this->assertSame( 'https://anthropic.example/v1/messages', $request['url'] );
		$this->assertSame( 'anthropic-secret', $request['args']['headers']['x-api-key'] );
		$this->assertSame( '2023-06-01', $request['args']['headers']['anthropic-version'] );
		$this->assertArrayNotHasKey( 'Authorization', $request['args']['headers'] );
		$body = json_decode( $request['args']['body'], true );
		$this->assertSame( 'claude-sonnet-4-6', $body['model'] );
		$this->assertSame( 10, $body['max_tokens'] );
	}

	public function test_api_errors_keep_http_status_for_budget_guardian(): void {
		$GLOBALS['swps_test_http_response'] = array(
			'response' => array( 'code' => 429 ),
			'body'     => '{"error":{"message":"Rate limited"}}',
		);
		$provider = new SWPS_Generic_Provider();
		$provider->set_connection( 'https://openrouter.ai/api/v1', 'model', 'openai' );

		$result = $provider->test_key( 'secret' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 429, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'Rate limited', $result->get_error_message() );
	}

	public function test_rejects_cleartext_private_and_ambiguous_endpoints(): void {
		// Cleartext HTTP would send the API key unencrypted.
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'http://api.example.com/v1' ) );
		$this->assertSame( '', SWPS_Generic_Provider::build_url( 'http://api.example.com/v1', 'openai' ) );

		// Loopback / private / reserved literals.
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'https://127.0.0.1/v1' ) );
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'https://localhost/v1' ) );
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'https://192.168.1.10/v1' ) );
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'https://169.254.169.254/latest/meta-data' ) );

		// Query strings and embedded credentials are never accepted.
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'https://api.example.com/v1?key=secret' ) );
		$this->assertSame( '', SWPS_Generic_Provider::validate_endpoint( 'https://key@api.example.com/v1' ) );
	}

	public function test_requests_disable_redirects_and_verify_tls(): void {
		$provider = new SWPS_Generic_Provider();
		$provider->set_connection( 'https://openrouter.ai/api/v1', 'model', 'openai' );

		$this->assertTrue( $provider->test_key( 'secret' ) );
		$request = $GLOBALS['swps_test_last_post'];
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertTrue( $request['args']['sslverify'] );
		$this->assertSame( 2097152, $request['args']['limit_response_size'] );
	}

	public function test_saved_key_is_not_sent_to_a_different_endpoint(): void {
		$GLOBALS['swps_test_options']['swps_generic_endpoint']      = 'https://api.example.com/v1';
		$GLOBALS['swps_test_options']['swps_generic_api_key']         = 'saved-secret';
		$GLOBALS['swps_test_options']['swps_generic_model']           = 'model';
		$GLOBALS['swps_test_options']['swps_generic_api_format']      = 'openai';
		// No endpoint fingerprint: the key must not be used until it is re-entered.
		unset( $GLOBALS['swps_test_options']['swps_generic_endpoint_hash'] );

		$provider = new SWPS_Generic_Provider();
		$this->assertFalse( $provider->is_key_bound_to_endpoint() );
	}

	public function test_provider_errors_redact_the_api_key(): void {
		$GLOBALS['swps_test_http_response'] = array(
			'response' => array( 'code' => 401 ),
			'body'     => '{"error":{"message":"invalid key super-secret-key"}}',
		);
		$provider = new SWPS_Generic_Provider();
		$provider->set_connection( 'https://openrouter.ai/api/v1', 'model', 'openai' );

		$result = $provider->test_key( 'super-secret-key' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringNotContainsString( 'super-secret-key', $result->get_error_message() );
	}

	public function test_model_and_content_parsers_accept_compatible_shapes(): void {
		$models = SWPS_Generic_Provider::parse_models_response(
			array(
				'data' => array(
					array( 'id' => 'openai/gpt-4.1-mini', 'name' => 'GPT-4.1 Mini' ),
					array( 'id' => 'claude-sonnet-4-6', 'display_name' => 'Claude Sonnet' ),
					array( 'name' => 'missing-id' ),
				),
			)
		);
		$this->assertSame( 'GPT-4.1 Mini', $models['openai/gpt-4.1-mini'] );
		$this->assertSame( 'Claude Sonnet', $models['claude-sonnet-4-6'] );
		$this->assertCount( 2, $models );
		$this->assertSame( array(), SWPS_Generic_Provider::parse_models_response( array( 'data' => 'bad' ) ) );
		$this->assertSame(
			'first second',
			SWPS_Generic_Provider::extract_openai_text(
				array(
					array( 'type' => 'text', 'text' => 'first ' ),
					array( 'type' => 'text', 'text' => 'second' ),
				)
			)
		);
	}
}
