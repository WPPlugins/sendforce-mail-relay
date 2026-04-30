<?php
/**
 * Mailgun API mailer.
 *
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Mailgun
 */
class SendForce_API_Mailgun extends SendForce_API_Mailer {

	/** @inheritDoc */
	public function get_name() {
		return 'Mailgun';
	}

	/** @inheritDoc */
	public function send( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$parsed     = $this->parse_headers( $headers );
		$recipients = $this->normalize_to( $to );
		$domain     = $this->settings['mailgun_domain'] ?? '';
		$region     = $this->settings['mailgun_region'] ?? 'us';
		$base_url   = 'eu' === $region ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net';

		if ( empty( $domain ) ) {
			return false;
		}

		$body = array(
			'from'    => $this->get_from_name() . ' <' . $this->get_from_email() . '>',
			'to'      => implode( ', ', $recipients ),
			'subject' => $subject,
		);

		if ( 'text/html' === $parsed['content_type'] ) {
			$body['html'] = $message;
		} else {
			$body['text'] = $message;
		}

		if ( ! empty( $parsed['cc'] ) ) {
			$body['cc'] = implode( ', ', $parsed['cc'] );
		}
		if ( ! empty( $parsed['bcc'] ) ) {
			$body['bcc'] = implode( ', ', $parsed['bcc'] );
		}
		if ( ! empty( $parsed['reply_to'] ) ) {
			$body['h:Reply-To'] = $parsed['reply_to'];
		}

		$response = wp_remote_post(
			$base_url . '/v3/' . $domain . '/messages',
			array(
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( 'api:' . $this->get_api_key() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				),
				'body'    => $body,
				'timeout' => 30,
			)
		);

		return $this->is_success( $response );
	}
}
