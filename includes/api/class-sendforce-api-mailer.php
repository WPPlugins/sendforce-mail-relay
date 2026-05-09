<?php
/**
 * Base API mailer class.
 *
 * @package SendForce
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Mailer
 *
 * Abstract base class for all API-based email providers.
 * Intercepts wp_mail via pre_wp_mail filter and sends via HTTP API.
 */
abstract class SendForce_API_Mailer {

	/**
	 * Plugin settings.
	 *
	 * @var array
	 */
	protected $settings;

	/**
	 * Last HTTP request/response captured by make_request().
	 * Used by SendForce_Mailer::send_via_api() to forward debug data to the
	 * email log (when developer_debug is enabled).
	 *
	 * @var array
	 */
	protected $last_debug = array();

	/**
	 * Constructor.
	 *
	 * @param array $settings Plugin settings.
	 */
	public function __construct( $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Get the captured request/response payload from the most recent send.
	 *
	 * @return array
	 */
	public function get_last_debug() {
		return $this->last_debug;
	}

	/**
	 * Send an email via the provider API.
	 *
	 * @param string|array $to          Recipient(s).
	 * @param string       $subject     Subject.
	 * @param string       $message     Message body.
	 * @param string|array $headers     Headers.
	 * @param array        $attachments Attachments.
	 * @return bool True on success, false on failure.
	 */
	abstract public function send( $to, $subject, $message, $headers = '', $attachments = array() );

	/**
	 * Get the provider name.
	 *
	 * @return string
	 */
	abstract public function get_name();

	/**
	 * Get the decrypted API key.
	 *
	 * @return string
	 */
	protected function get_api_key() {
		// trim() catches the very common case where a user copy-pastes a key
		// from a provider dashboard and accidentally grabs trailing whitespace
		// or a stray newline. Some providers (e.g. SendGrid) reject auth
		// headers containing non-printable characters with a generic 401.
		return trim( (string) SendForce_Mailer::decrypt_password( $this->settings['api_key'] ?? '' ) );
	}

	/**
	 * Strip a leading auth-header prefix (e.g. "Bearer ", "Zoho-enczapikey ")
	 * if the user pasted the full Authorization header value from a provider's
	 * docs instead of the bare token. Without this, we'd send headers like
	 * "Authorization: Bearer Bearer SG.xxxxx" which every provider rejects.
	 *
	 * @param string $value  Raw token value (typically from get_api_key()).
	 * @param string $prefix Prefix to strip if present (case-insensitive),
	 *                       e.g. "Bearer " — include the trailing space if
	 *                       the prefix has one in the auth header.
	 * @return string Trimmed token without the prefix.
	 */
	protected function strip_auth_prefix( $value, $prefix ) {
		$value = trim( (string) $value );
		if ( '' !== $prefix && 0 === stripos( $value, $prefix ) ) {
			$value = trim( substr( $value, strlen( $prefix ) ) );
		}
		return $value;
	}

	/**
	 * Get the from email.
	 *
	 * @return string
	 */
	protected function get_from_email() {
		return ! empty( $this->settings['from_email'] ) ? $this->settings['from_email'] : get_option( 'admin_email' );
	}

	/**
	 * Get the from name.
	 *
	 * @return string
	 */
	protected function get_from_name() {
		return ! empty( $this->settings['from_name'] ) ? $this->settings['from_name'] : get_option( 'blogname' );
	}

	/**
	 * Normalize recipients to array.
	 *
	 * @param string|array $to Recipients.
	 * @return array
	 */
	protected function normalize_to( $to ) {
		if ( is_string( $to ) ) {
			$to = explode( ',', $to );
		}
		return array_map( 'trim', $to );
	}

	/**
	 * Parse headers into an associative array.
	 *
	 * @param string|array $headers Raw headers.
	 * @return array ['content_type' => '', 'cc' => [], 'bcc' => [], 'reply_to' => '']
	 */
	protected function parse_headers( $headers ) {
		$parsed = array(
			'content_type' => 'text/plain',
			'cc'           => array(),
			'bcc'          => array(),
			'reply_to'     => '',
		);

		if ( empty( $headers ) ) {
			return $parsed;
		}

		if ( is_string( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", $headers ) );
		}

		foreach ( $headers as $header ) {
			if ( false === strpos( $header, ':' ) ) {
				continue;
			}

			list( $name, $value ) = explode( ':', $header, 2 );
			$name  = strtolower( trim( $name ) );
			$value = trim( $value );

			switch ( $name ) {
				case 'content-type':
					if ( false !== strpos( $value, 'text/html' ) ) {
						$parsed['content_type'] = 'text/html';
					}
					break;
				case 'cc':
					$parsed['cc'] = array_merge( $parsed['cc'], array_map( 'trim', explode( ',', $value ) ) );
					break;
				case 'bcc':
					$parsed['bcc'] = array_merge( $parsed['bcc'], array_map( 'trim', explode( ',', $value ) ) );
					break;
				case 'reply-to':
					$parsed['reply_to'] = $value;
					break;
			}
		}

		return $parsed;
	}

	/**
	 * Make an HTTP POST request.
	 *
	 * @param string $url     API URL.
	 * @param array  $headers HTTP headers.
	 * @param mixed  $body    Request body (string or array).
	 * @return array|WP_Error Response or error.
	 */
	protected function make_request( $url, $headers, $body ) {
		$args = array(
			'method'  => 'POST',
			'headers' => $headers,
			'body'    => is_array( $body ) ? wp_json_encode( $body ) : $body,
			'timeout' => 30,
		);

		$provider = $this->get_name();

		/**
		 * Fires before any provider API request is sent.
		 *
		 * @param string $url      Endpoint URL.
		 * @param array  $args     wp_remote_post arguments (headers, body, timeout).
		 * @param string $provider Provider display name.
		 */
		do_action( 'sendforce_api_request', $url, $args, $provider );

		$response = wp_remote_post( $url, $args );

		/**
		 * Fires after a provider API response (success or WP_Error) is received.
		 *
		 * @param string         $url      Endpoint URL.
		 * @param array|WP_Error $response wp_remote_post response.
		 * @param string         $provider Provider display name.
		 */
		do_action( 'sendforce_api_response', $url, $response, $provider );

		// Capture for the email log + WP_DEBUG_LOG mirror, with secrets redacted.
		$safe_headers = $this->redact_headers( $headers );
		$resp_code    = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$resp_body    = is_wp_error( $response )
			? $response->get_error_message()
			: (string) wp_remote_retrieve_body( $response );

		$safe_req_body  = is_string( $args['body'] ) ? $this->redact_body( $args['body'] ) : '';
		// Some providers (Mandrill, Mailgun verbose errors, AWS SES debug responses)
		// echo the original request payload back in the error body, which would
		// re-leak the API key. Always redact the response body too.
		$safe_resp_body = $this->redact_body( $resp_body );

		$this->last_debug = array(
			'provider'    => $provider,
			'url'         => $url,
			'req_headers' => $safe_headers,
			'req_body'    => mb_strimwidth( $safe_req_body, 0, 4000, '…' ),
			'resp_code'   => $resp_code,
			'resp_body'   => mb_strimwidth( $safe_resp_body, 0, 4000, '…' ),
			'timestamp'   => current_time( 'mysql' ),
		);

		SendForce_Mailer::log_debug( "API {$provider} → {$resp_code}", $this->last_debug );

		return $response;
	}

	/**
	 * Redact secrets from request headers before logging.
	 *
	 * @param array $headers Request headers.
	 * @return array
	 */
	protected function redact_headers( $headers ) {
		$out = array();
		foreach ( (array) $headers as $name => $value ) {
			$lower = strtolower( (string) $name );
			if ( in_array( $lower, array( 'authorization', 'x-api-key', 'api-key', 'x-server-api-key', 'x-postmark-server-token' ), true ) ) {
				$out[ $name ] = '[REDACTED]';
			} else {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Redact common secret fields from a JSON-encoded request body.
	 * Some providers (Mandrill, MailerSend, SendGrid v2, etc.) embed the
	 * API key inside the JSON payload rather than the Authorization header,
	 * so header redaction alone is insufficient.
	 *
	 * @param string $body Raw body string.
	 * @return string Body with sensitive values replaced by [REDACTED].
	 */
	protected function redact_body( $body ) {
		if ( ! is_string( $body ) || '' === $body ) {
			return '';
		}

		$secret_keys     = array( 'key', 'api_key', 'apikey', 'api_token', 'token', 'password', 'secret', 'access_token', 'serverid', 'server_id', 'client_secret' );
		$secret_patterns = array(
			'/\b(' . implode( '|', $secret_keys ) . ')\s*[:=]\s*"[^"]+"/i',
			'/\b(' . implode( '|', $secret_keys ) . ')=([^&\s]+)/i',
		);

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			// Body wasn't valid JSON — fall back to a regex sweep so a malformed
			// or non-JSON payload still gets secrets stripped before it lands in the log.
			return preg_replace( $secret_patterns, '$1: "[REDACTED]"', $body );
		}

		array_walk_recursive(
			$decoded,
			function ( &$value, $field ) use ( $secret_keys ) {
				if ( in_array( strtolower( (string) $field ), $secret_keys, true ) && ! empty( $value ) ) {
					$value = '[REDACTED]';
				}
			}
		);
		return wp_json_encode( $decoded );
	}

	/**
	 * Check if an HTTP response indicates success.
	 *
	 * @param array|WP_Error $response  HTTP response.
	 * @param array          $ok_codes  Acceptable HTTP status codes.
	 * @return bool
	 */
	protected function is_success( $response, $ok_codes = array( 200, 201, 202 ) ) {
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$code = wp_remote_retrieve_response_code( $response );
		return in_array( $code, $ok_codes, true );
	}

	/**
	 * Get error message from response.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return string
	 */
	protected function get_error( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		$body = wp_remote_retrieve_body( $response );
		$code = wp_remote_retrieve_response_code( $response );
		return sprintf( 'HTTP %d: %s', $code, substr( $body, 0, 300 ) );
	}

	/**
	 * Get the API mailer instance for the current provider.
	 *
	 * @param string $provider Provider key.
	 * @param array  $settings Plugin settings.
	 * @return SendForce_API_Mailer|null
	 */
	public static function get_instance( $provider, $settings ) {
		$map = array(
			'sendgrid'     => 'SendForce_API_Sendgrid',
			'mailgun'      => 'SendForce_API_Mailgun',
			'brevo'        => 'SendForce_API_Brevo',
			'sparkpost'    => 'SendForce_API_Sparkpost',
			'postmark'     => 'SendForce_API_Postmark',
			'ses'          => 'SendForce_API_SES',
			'elasticemail' => 'SendForce_API_Elasticemail',
			'smtp2go'      => 'SendForce_API_SMTP2GO',
			'pepipost'     => 'SendForce_API_Pepipost',
			'smtpcom'      => 'SendForce_API_SMTPcom',
			'socketlabs'   => 'SendForce_API_Socketlabs',
			'moosend'      => 'SendForce_API_Moosend',
			'outlook'      => 'SendForce_API_Outlook',
			'gmail'        => 'SendForce_API_Gmail',
			'sendlayer'    => 'SendForce_API_Sendlayer',
			'mailjet'      => 'SendForce_API_Mailjet',
			'mailersend'   => 'SendForce_API_Mailersend',
			'mandrill'     => 'SendForce_API_Mandrill',
			'resend'       => 'SendForce_API_Resend',
			'zoho'         => 'SendForce_API_Zoho',
		);

		if ( ! isset( $map[ $provider ] ) ) {
			return null;
		}

		$class = $map[ $provider ];
		if ( class_exists( $class ) ) {
			return new $class( $settings );
		}

		return null;
	}
}
