<?php
/**
 * SendGrid API mailer.
 *
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Sendgrid
 */
class SendForce_API_Sendgrid extends SendForce_API_Mailer {

	/** @inheritDoc */
	public function get_name() {
		return 'SendGrid';
	}

	/** @inheritDoc */
	public function send( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$parsed = $this->parse_headers( $headers );
		$recipients = $this->normalize_to( $to );

		$personalizations = array(
			array(
				'to' => array_map( function ( $email ) {
					return array( 'email' => $email );
				}, $recipients ),
			),
		);

		if ( ! empty( $parsed['cc'] ) ) {
			$personalizations[0]['cc'] = array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $parsed['cc'] );
		}

		if ( ! empty( $parsed['bcc'] ) ) {
			$personalizations[0]['bcc'] = array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $parsed['bcc'] );
		}

		$content_type = 'text/html' === $parsed['content_type'] ? 'text/html' : 'text/plain';

		$body = array(
			'personalizations' => $personalizations,
			'from'             => array(
				'email' => $this->get_from_email(),
				'name'  => $this->get_from_name(),
			),
			'subject'          => $subject,
			'content'          => array(
				array(
					'type'  => $content_type,
					'value' => $message,
				),
			),
		);

		if ( ! empty( $parsed['reply_to'] ) ) {
			$body['reply_to'] = array( 'email' => $parsed['reply_to'] );
		}

		$response = $this->make_request(
			'https://api.sendgrid.com/v3/mail/send',
			array(
				'Authorization' => 'Bearer ' . $this->strip_auth_prefix( $this->get_api_key(), 'Bearer ' ),
				'Content-Type'  => 'application/json',
			),
			$body
		);

		return $this->is_success( $response, array( 200, 201, 202 ) );
	}
}
