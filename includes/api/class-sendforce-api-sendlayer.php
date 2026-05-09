<?php
/**
 * SendLayer API mailer.
 *
 * @see https://developers.sendlayer.com/api-reference/endpoint/email
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Sendlayer
 */
class SendForce_API_Sendlayer extends SendForce_API_Mailer {

	/** @inheritDoc */
	public function get_name() {
		return 'SendLayer';
	}

	/** @inheritDoc */
	public function send( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$parsed     = $this->parse_headers( $headers );
		$recipients = $this->normalize_to( $to );

		$content_type = 'text/html' === $parsed['content_type'] ? 'text/html' : 'text/plain';

		$body = array(
			'From' => array(
				'email' => $this->get_from_email(),
				'name'  => $this->get_from_name(),
			),
			'To'      => array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $recipients ),
			'Subject' => $subject,
		);

		if ( 'text/html' === $content_type ) {
			$body['ContentType']  = 'HTML';
			$body['HTMLContent']  = $message;
		} else {
			$body['ContentType']  = 'Text';
			$body['PlainContent'] = $message;
		}

		if ( ! empty( $parsed['cc'] ) ) {
			$body['CC'] = array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $parsed['cc'] );
		}

		if ( ! empty( $parsed['bcc'] ) ) {
			$body['BCC'] = array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $parsed['bcc'] );
		}

		if ( ! empty( $parsed['reply_to'] ) ) {
			$body['ReplyTo'] = array( 'email' => $parsed['reply_to'] );
		}

		$response = $this->make_request(
			'https://console.sendlayer.com/api/v1/email',
			array(
				'Authorization' => 'Bearer ' . $this->strip_auth_prefix( $this->get_api_key(), 'Bearer ' ),
				'Content-Type'  => 'application/json',
			),
			$body
		);

		return $this->is_success( $response );
	}
}
