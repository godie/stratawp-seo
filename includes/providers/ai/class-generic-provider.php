<?php
/**
 * Generic OpenAI-compatible and Anthropic-compatible AI provider.
 *
 * @package StrataWP_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SWPS_Generic_Provider extends SWPS_AI_Provider {

	/** Option holding the endpoint fingerprint the saved API key is bound to. */
	public const ENDPOINT_HASH_OPTION = 'swps_generic_endpoint_hash';

	/** Maximum accepted provider response size (bytes). */
	private const MAX_RESPONSE_BYTES = 2097152;

	/** Temporary endpoint used by the onboarding connection test. */
	private ?string $endpoint_override = null;

	/** Temporary model used by the onboarding connection test. */
	private ?string $model_override = null;

	/** Temporary API format used by the onboarding connection test. */
	private ?string $format_override = null;

	public function get_slug(): string {
		return 'generic';
	}

	public function get_name(): string {
		return 'Generic Endpoint (OpenAI / Anthropic)';
	}

	public function get_api_key_url(): string {
		return 'https://openrouter.ai/keys';
	}

	/**
	 * Set connection values without persisting them.
	 *
	 * Used to test a new generic connection before the onboarding wizard saves it.
	 */
	public function set_connection( string $endpoint, string $model, string $api_format ): void {
		$this->endpoint_override = trim( $endpoint );
		$this->model_override    = trim( $model );
		$this->format_override   = $this->normalize_api_format( $api_format );
	}

	/**
	 * Get the configured base URL or full chat endpoint.
	 */
	public function get_endpoint(): string {
		if ( null !== $this->endpoint_override ) {
			return $this->endpoint_override;
		}
		return trim( (string) get_option( 'swps_generic_endpoint', '' ) );
	}

	/**
	 * Get the configured API wire format.
	 */
	public function get_api_format(): string {
		if ( null !== $this->format_override ) {
			return $this->format_override;
		}
		return $this->normalize_api_format( (string) get_option( 'swps_generic_api_format', 'openai' ) );
	}

	/**
	 * Generic providers use an exact, user-supplied model ID rather than a curated list.
	 */
	public function get_validated_model(): string {
		if ( null !== $this->model_override ) {
			return $this->model_override;
		}
		return trim( (string) get_option( 'swps_generic_model', '' ) );
	}

	public function get_available_models(): array {
		$model = $this->get_validated_model();
		return '' === $model ? array() : array( $model => $model );
	}

	/**
	 * Validate a user-supplied generic endpoint.
	 *
	 * Only public HTTPS endpoints are accepted. Plain HTTP is rejected because it
	 * would transmit the API key in clear text, and literal loopback/private
	 * addresses are rejected to reduce server-side request forgery risk.
	 *
	 * @param string $endpoint Raw endpoint.
	 * @return string Sanitised endpoint, or an empty string when it is not acceptable.
	 */
	public static function validate_endpoint( string $endpoint ): string {
		$endpoint = trim( $endpoint );
		if ( '' === $endpoint ) {
			return '';
		}

		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return '';
		}
		// Query strings, fragments and embedded credentials are never accepted:
		// they either leak secrets or make URL construction ambiguous.
		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		$host = strtolower( (string) $parts['host'] );
		if ( '' === $host || 'localhost' === $host || '.localhost' === substr( $host, -10 ) ) {
			return '';
		}
		// Reject literal loopback/private/reserved addresses (including IPv6).
		// Hostnames that resolve to private ranges are additionally rejected at
		// request time by the WordPress safe HTTP helpers (wp_safe_remote_*).
		$ip_candidate = trim( $host, '[]' );
		if ( filter_var( $ip_candidate, FILTER_VALIDATE_IP ) ) {
			if ( ! filter_var( $ip_candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return '';
			}
		}

		return esc_url_raw( $endpoint, array( 'https' ) );
	}

	/**
	 * Fingerprint of the endpoint an API key is bound to.
	 */
	public static function endpoint_hash( string $endpoint ): string {
		return hash( 'sha256', (string) self::validate_endpoint( $endpoint ) );
	}

	/**
	 * Whether the saved API key is bound to the currently configured endpoint.
	 *
	 * The binding prevents a saved key from being replayed to a different host
	 * after the endpoint option is changed (key exfiltration via re-pointing).
	 */
	public function is_key_bound_to_endpoint(): bool {
		$stored = (string) get_option( self::ENDPOINT_HASH_OPTION, '' );
		if ( '' === $stored ) {
			return false;
		}
		return hash_equals( $stored, self::endpoint_hash( $this->get_endpoint() ) );
	}

	/**
	 * Build a chat or models URL from either a base URL or a full endpoint.
	 *
	 * Examples for the OpenAI format:
	 *   https://openrouter.ai/api/v1 -> /chat/completions and /models
	 *   https://host/v1/chat/completions -> used unchanged for chat
	 *
	 * @param string $endpoint Base URL or full endpoint.
	 * @param string $format   API format: openai or anthropic.
	 * @param string $purpose  URL purpose: chat or models.
	 * @return string URL, or an empty string when the input is not a valid HTTPS URL.
	 */
	public static function build_url( string $endpoint, string $format = 'openai', string $purpose = 'chat' ): string {
		$endpoint = self::validate_endpoint( $endpoint );
		if ( '' === $endpoint ) {
			return '';
		}
		$endpoint = rtrim( $endpoint, '/' );
		$parts    = wp_parse_url( $endpoint );

		$format      = 'anthropic' === $format ? 'anthropic' : 'openai';
		$purpose     = 'models' === $purpose ? 'models' : 'chat';
		$chat_suffix = 'anthropic' === $format ? 'messages' : 'chat/completions';
		$suffix      = 'models' === $purpose ? 'models' : $chat_suffix;
		$path        = (string) ( $parts['path'] ?? '' );

		if ( 'chat' === $purpose && preg_match( '~/(?:chat/completions|messages|models)$~', $path ) ) {
			return (string) preg_replace( '~/(?:chat/completions|messages|models)$~', '/' . $chat_suffix, $endpoint );
		}
		if ( 'models' === $purpose && preg_match( '~/(?:chat/completions|messages|models)$~', $path ) ) {
			return (string) preg_replace( '~/(?:chat/completions|messages|models)$~', '/models', $endpoint );
		}

		return $endpoint . '/' . $suffix;
	}

	/**
	 * Build standard authentication headers for the selected wire format.
	 *
	 * @return array<string, string>
	 */
	public function get_request_headers( string $api_key ): array {
		$headers = array( 'Content-Type' => 'application/json' );
		if ( 'anthropic' === $this->get_api_format() ) {
			$headers['x-api-key']         = $api_key;
			$headers['anthropic-version'] = '2023-06-01';
		} else {
			$headers['Authorization'] = 'Bearer ' . $api_key;
		}
		return $headers;
	}

	public function chat( string $system_prompt, string $user_message, int $max_tokens = 4096 ): string|WP_Error {
		$api_key = $this->get_api_key();
		if ( '' === $api_key ) {
			return new WP_Error( 'swps_no_api_key', __( 'Please enter your generic provider API key in StrataWP SEO settings.', 'stratawp-seo' ) );
		}
		// A saved key is bound to the endpoint it was entered for. If the
		// endpoint changed, the key must be re-entered so it can never be sent
		// to a different host.
		if ( null === $this->endpoint_override && ! $this->is_key_bound_to_endpoint() ) {
			return new WP_Error(
				'swps_generic_key_rebind_required',
				__( 'The generic provider endpoint changed. Please re-enter the API key for this endpoint before making requests.', 'stratawp-seo' )
			);
		}
		return $this->request_chat( $api_key, $system_prompt, $user_message, $max_tokens );
	}

	/**
	 * Send a Chat Completions or Messages request.
	 *
	 * @return string|WP_Error
	 */
	private function request_chat( string $api_key, string $system_prompt, string $user_message, int $max_tokens ): string|WP_Error {
		$this->last_usage       = null;
		$this->last_stop_reason = null;

		$format   = $this->get_api_format();
		$model    = $this->get_validated_model();
		$endpoint = self::build_url( $this->get_endpoint(), $format );

		if ( '' === $endpoint ) {
			return new WP_Error( 'swps_invalid_endpoint', __( 'Enter a valid public HTTPS endpoint without query parameters or embedded credentials.', 'stratawp-seo' ) );
		}
		if ( '' === $model ) {
			return new WP_Error( 'swps_missing_model', __( 'Enter the exact model ID supplied by your generic AI provider.', 'stratawp-seo' ) );
		}

		if ( 'anthropic' === $format ) {
			$body = $this->build_anthropic_body( $model, $system_prompt, $user_message, $max_tokens );
		} else {
			$body = $this->build_openai_body( $model, $system_prompt, $user_message, $max_tokens );
		}

		$response = wp_safe_remote_post(
			$endpoint,
			array(
				'timeout'             => 180,
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'headers'             => $this->get_request_headers( $api_key ),
				'body'                => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'swps_api_request_failed',
				/* translators: %s: HTTP transport error message. */
				sprintf( __( 'API request failed: %s', 'stratawp-seo' ), str_replace( $api_key, '[redacted]', $this->redact_secrets( $response->get_error_message() ) ) )
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body    = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $raw_body ) > self::MAX_RESPONSE_BYTES ) {
			return new WP_Error(
				'swps_api_response_too_large',
				__( 'The generic provider returned a response that is too large to process.', 'stratawp-seo' ),
				array( 'status' => $status_code )
			);
		}
		$decoded = json_decode( $raw_body, true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( $status_code < 200 || $status_code >= 300 ) {
			return new WP_Error(
				'swps_api_error',
				/* translators: 1: HTTP status code, 2: provider error message. */
				sprintf( __( 'Generic provider API error (%1$d): %2$s', 'stratawp-seo' ), $status_code, self::extract_error_message( $decoded, $api_key ) ),
				array( 'status' => $status_code )
			);
		}

		if ( 'anthropic' === $format ) {
			return $this->parse_anthropic_response( $decoded, $model, $max_tokens );
		}
		return $this->parse_openai_response( $decoded );
	}

	/**
	 * Build an OpenAI Chat Completions request body.
	 *
	 * @return array<string, mixed>
	 */
	private function build_openai_body( string $model, string $system_prompt, string $user_message, int $max_tokens ): array {
		$messages = array();
		if ( '' !== $system_prompt ) {
			$messages[] = array(
				'role'    => 'system',
				'content' => $system_prompt,
			);
		}
		$messages[] = array(
			'role'    => 'user',
			'content' => $user_message,
		);

		$body = array(
			'model'      => $model,
			'max_tokens' => $max_tokens,
			'messages'   => $messages,
		);
		if ( $this->requesting_json ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}
		return $body;
	}

	/**
	 * Build an Anthropic Messages request body.
	 *
	 * @return array<string, mixed>
	 */
	private function build_anthropic_body( string $model, string $system_prompt, string $user_message, int $max_tokens ): array {
		$messages         = array(
			array(
				'role'    => 'user',
				'content' => $user_message,
			),
		);
		$supports_prefill = SWPS_Anthropic_Provider::model_supports_prefill( $model );
		if ( $this->requesting_json && $supports_prefill ) {
			$messages[] = array(
				'role'    => 'assistant',
				'content' => '{',
			);
		}

		$body = array(
			'model'      => $model,
			'max_tokens' => $max_tokens,
			'messages'   => $messages,
		);
		if ( '' !== $system_prompt ) {
			$body['system'] = $system_prompt;
		}
		return $body;
	}

	/**
	 * Parse an OpenAI-compatible response and record usage/stop metadata.
	 *
	 * @param array<string, mixed> $body Decoded response.
	 */
	private function parse_openai_response( array $body ): string|WP_Error {
		if ( ! empty( $body['usage'] ) && is_array( $body['usage'] ) ) {
			$this->last_usage = array(
				'input_tokens'  => (int) ( $body['usage']['prompt_tokens'] ?? 0 ),
				'output_tokens' => (int) ( $body['usage']['completion_tokens'] ?? 0 ),
			);
		}

		$finish_reason          = $body['choices'][0]['finish_reason'] ?? null;
		$finish_reason          = is_string( $finish_reason ) ? $finish_reason : null;
		$this->last_stop_reason = 'length' === $finish_reason ? 'max_tokens' : $finish_reason;
		$content                = $body['choices'][0]['message']['content'] ?? '';
		$text                   = self::extract_openai_text( $content );
		if ( '' === $text ) {
			return new WP_Error( 'swps_empty_response', __( 'Received empty response from the generic provider.', 'stratawp-seo' ) );
		}
		return $text;
	}

	/**
	 * Parse an Anthropic-compatible response and record usage/stop metadata.
	 *
	 * @param array<string, mixed> $body Decoded response.
	 */
	private function parse_anthropic_response( array $body, string $model, int $max_tokens ): string|WP_Error {
		if ( ! empty( $body['usage'] ) && is_array( $body['usage'] ) ) {
			$this->last_usage = array(
				'input_tokens'  => (int) ( $body['usage']['input_tokens'] ?? 0 ),
				'output_tokens' => (int) ( $body['usage']['output_tokens'] ?? 0 ),
			);
		}
		$stop_reason            = $body['stop_reason'] ?? null;
		$this->last_stop_reason = is_string( $stop_reason ) ? $stop_reason : null;

		$text = SWPS_Anthropic_Provider::extract_text( (array) ( $body['content'] ?? array() ) );
		if ( '' === $text ) {
			if ( 'max_tokens' === $this->last_stop_reason ) {
				return new WP_Error(
					'swps_response_truncated',
					/* translators: %d: maximum response token budget. */
					sprintf( __( 'The provider used the entire %d-token response budget before producing text. Try again or increase the token budget.', 'stratawp-seo' ), $max_tokens )
				);
			}
			return new WP_Error( 'swps_empty_response', __( 'Received empty response from the generic provider.', 'stratawp-seo' ) );
		}

		if ( $this->requesting_json && SWPS_Anthropic_Provider::model_supports_prefill( $model ) ) {
			$text = '{' . $text;
		}
		return $text;
	}

	/**
	 * Extract text from string content or OpenAI-compatible content blocks.
	 *
	 * @param mixed $content Message content.
	 */
	public static function extract_openai_text( $content ): string {
		if ( is_string( $content ) ) {
			return $content;
		}
		if ( ! is_array( $content ) ) {
			return '';
		}
		$parts = array();
		foreach ( $content as $block ) {
			if ( is_array( $block ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
				$parts[] = $block['text'];
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Read an API error without assuming a particular error schema.
	 *
	 * Provider error bodies are untrusted: the message is stripped of control
	 * characters, truncated, and the API key is redacted before it is shown
	 * to an administrator or written to a log.
	 *
	 * @param array<string, mixed> $body Decoded response.
	 * @param string               $api_key API key to redact.
	 */
	private static function extract_error_message( array $body, string $api_key = '' ): string {
		$error = $body['error']['message'] ?? $body['message'] ?? null;
		if ( ! is_string( $error ) || '' === trim( $error ) ) {
			return __( 'Unknown API error.', 'stratawp-seo' );
		}
		$error = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $error );
		$error = trim( (string) $error );
		if ( '' !== $api_key ) {
			$error = str_replace( $api_key, '[redacted]', $error );
		}
		if ( strlen( $error ) > 200 ) {
			$error = substr( $error, 0, 197 ) . '...';
		}
		return $error;
	}

	public function fetch_remote_models(): array {
		// Only query the configured endpoint while the generic provider is the
		// active provider — this keeps background discovery from repeatedly
		// calling a user-supplied host.
		if ( 'generic' !== (string) get_option( 'swps_ai_provider', 'anthropic' ) ) {
			return array();
		}
		$api_key = $this->get_api_key();
		$format  = $this->get_api_format();
		if ( '' === $api_key || ! $this->is_key_bound_to_endpoint() ) {
			return array();
		}
		$url = self::build_url( $this->get_endpoint(), $format, 'models' );
		if ( '' === $url ) {
			return array();
		}

		$headers = $this->get_request_headers( $api_key );
		unset( $headers['Content-Type'] );
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'headers'             => $headers,
			)
		);
		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			return array();
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return self::parse_models_response( is_array( $body ) ? $body : array() );
	}

	/**
	 * Map either compatible /models response to model IDs and labels.
	 *
	 * @param array<string, mixed> $body Decoded response.
	 * @return array<string, string>
	 */
	public static function parse_models_response( array $body ): array {
		$models = array();
		$items  = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
		foreach ( $items as $model ) {
			if ( ! is_array( $model ) || empty( $model['id'] ) || ! is_string( $model['id'] ) ) {
				continue;
			}
			$id            = $model['id'];
			$label         = $model['display_name'] ?? $model['name'] ?? $id;
			$models[ $id ] = is_string( $label ) && '' !== $label ? $label : $id;
		}
		return $models;
	}

	public function test_key( string $api_key ): bool|WP_Error {
		$result = $this->request_chat( $api_key, '', 'Say "ok"', 10 );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'swps_invalid_key', $result->get_error_message(), $result->get_error_data() );
		}
		return true;
	}

	private function normalize_api_format( string $format ): string {
		return 'anthropic' === $format ? 'anthropic' : 'openai';
	}
}
