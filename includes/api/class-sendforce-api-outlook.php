<?php
/**
 * Microsoft 365 (Outlook) Graph API mailer.
 *
 * Uses OAuth 2.0 Client Credentials flow to send emails
 * via the Microsoft Graph API.
 *
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Outlook
 */
class SendForce_API_Outlook extends SendForce_API_Mailer {

	/**
	 * Get the provider display name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'Microsoft 365';
	}

	/**
	 * Send an email via Microsoft Graph API.
	 *
	 * @param string|array $to          Recipient(s).
	 * @param string       $subject     Email subject.
	 * @param string       $message     Email body.
	 * @param string|array $headers     Email headers.
	 * @param array        $attachments Attachments.
	 * @return bool
	 */
	public function send( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$tenant_id     = $this->settings['outlook_tenant_id'] ?? '';
		$client_id     = $this->settings['outlook_client_id'] ?? '';
		$client_secret = SendForce_Mailer::decrypt_password( $this->settings['api_key'] ?? '' );
		$refresh_token = SendForce_Mailer::decrypt_password( $this->settings['password'] ?? '' );
		$from_email    = $this->get_from_email();

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			return false;
		}

		// Two flows supported, picked automatically:
		//
		//  - When a refresh_token is present, use the user-delegated
		//    authorization_code flow (issued by the "Connect with Microsoft"
		//    button in Settings). Sends from the consenting user's mailbox.
		//  - Otherwise, fall back to the legacy client_credentials flow which
		//    requires a tenant_id and Application-permission `Mail.Send`.
		if ( ! empty( $refresh_token ) ) {
			$access_token = $this->get_access_token_via_refresh_token( $tenant_id, $client_id, $client_secret, $refresh_token );
		} elseif ( ! empty( $tenant_id ) ) {
			$access_token = $this->get_access_token_via_client_credentials( $tenant_id, $client_id, $client_secret );
		} else {
			return false;
		}
		if ( ! $access_token ) {
			return false;
		}

		// Parse headers and recipients.
		$parsed     = $this->parse_headers( $headers );
		$recipients = $this->normalize_to( $to );

		// Build the Graph API message payload.
		$content_type = 'text/html' === $parsed['content_type'] ? 'html' : 'text';

		$email_message = array(
			'subject' => $subject,
			'body'    => array(
				'contentType' => $content_type,
				'content'     => $message,
			),
			'from'    => array(
				'emailAddress' => array(
					'address' => $from_email,
					'name'    => $this->get_from_name(),
				),
			),
			'toRecipients' => array_map(
				function ( $email ) {
					return array( 'emailAddress' => array( 'address' => $email ) );
				},
				$recipients
			),
		);

		// CC recipients.
		if ( ! empty( $parsed['cc'] ) ) {
			$email_message['ccRecipients'] = array_map(
				function ( $email ) {
					return array( 'emailAddress' => array( 'address' => $email ) );
				},
				$parsed['cc']
			);
		}

		// BCC recipients.
		if ( ! empty( $parsed['bcc'] ) ) {
			$email_message['bccRecipients'] = array_map(
				function ( $email ) {
					return array( 'emailAddress' => array( 'address' => $email ) );
				},
				$parsed['bcc']
			);
		}

		// Reply-To.
		if ( ! empty( $parsed['reply_to'] ) ) {
			$email_message['replyTo'] = array(
				array(
					'emailAddress' => array( 'address' => $parsed['reply_to'] ),
				),
			);
		}

		$body = array(
			'message'         => $email_message,
			'saveToSentItems' => true,
		);

		// Send via Microsoft Graph API. The delegated flow (refresh_token)
		// uses /me/sendMail; the app-only flow (client_credentials) needs
		// /users/{email}/sendMail because there's no signed-in user.
		$url = ! empty( $refresh_token )
			? 'https://graph.microsoft.com/v1.0/me/sendMail'
			: 'https://graph.microsoft.com/v1.0/users/' . rawurlencode( $from_email ) . '/sendMail';

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		// Graph API returns 202 Accepted on success.
		return in_array( $code, array( 200, 201, 202 ), true );
	}

	/**
	 * App-only flow. Used when no refresh_token is stored (legacy / IT-managed
	 * tenant setup with admin-consented Application permissions).
	 *
	 * @param string $tenant_id    Azure AD Tenant ID.
	 * @param string $client_id    Application (Client) ID.
	 * @param string $client_secret Client Secret.
	 * @return string|false Access token or false on failure.
	 */
	private function get_access_token_via_client_credentials( $tenant_id, $client_id, $client_secret ) {
		$url = 'https://login.microsoftonline.com/' . rawurlencode( $tenant_id ) . '/oauth2/v2.0/token';

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type'    => 'client_credentials',
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'scope'         => 'https://graph.microsoft.com/.default',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return $body['access_token'] ?? false;
	}

	/**
	 * Delegated flow. Used after the user clicks "Connect with Microsoft" and
	 * grants consent — the resulting refresh_token is stored encrypted in the
	 * connection's password field.
	 *
	 * @param string $tenant_id    Azure AD Tenant ID (or "common" for multi-tenant).
	 * @param string $client_id    Application (Client) ID.
	 * @param string $client_secret Client Secret.
	 * @param string $refresh_token Long-lived refresh token issued via OAuth consent.
	 * @return string|false Short-lived access token, or false on failure.
	 */
	private function get_access_token_via_refresh_token( $tenant_id, $client_id, $client_secret, $refresh_token ) {
		$tenant = ! empty( $tenant_id ) ? $tenant_id : 'common';
		$url    = 'https://login.microsoftonline.com/' . rawurlencode( $tenant ) . '/oauth2/v2.0/token';

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'refresh_token' => $refresh_token,
					'scope'         => 'https://graph.microsoft.com/Mail.Send https://graph.microsoft.com/User.Read offline_access',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return $body['access_token'] ?? false;
	}
}
