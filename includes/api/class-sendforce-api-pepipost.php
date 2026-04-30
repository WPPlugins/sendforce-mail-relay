<?php
/**
 * Pepipost/Netcore API mailer.
 *
 * @see https://cpaasdocs.netcorecloud.com/docs/pepipost-api/
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Pepipost
 */
class SendForce_API_Pepipost extends SendForce_API_Mailer {

	/** @inheritDoc */
	public function get_name() {
		return 'Pepipost/Netcore';
	}

	/** @inheritDoc */
	public function send( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$parsed     = $this->parse_headers( $headers );
		$recipients = $this->normalize_to( $to );

		$personalizations = array(
			'to' => array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $recipients ),
		);

		if ( ! empty( $parsed['cc'] ) ) {
			$personalizations['cc'] = array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $parsed['cc'] );
		}

		if ( ! empty( $parsed['bcc'] ) ) {
			$personalizations['bcc'] = array_map( function ( $email ) {
				return array( 'email' => $email );
			}, $parsed['bcc'] );
		}

		$body = array(
			'from'    => array(
				'email' => $this->get_from_email(),
				'name'  => $this->get_from_name(),
			),
			'subject' => $subject,
			'personalizations' => array( $personalizations ),
			'content' => array(
				array(
					'type'  => 'text/html' === $parsed['content_type'] ? 'html' : 'text',
					'value' => $message,
				),
			),
		);

		if ( ! empty( $parsed['reply_to'] ) ) {
			$body['reply_to'] = array( 'email' => $parsed['reply_to'] );
		}

		$response = $this->make_request(
			'https://emailapi.netcorecloud.net/v5/mail/send',
			array(
				'api_key'      => $this->get_api_key(),
				'Content-Type' => 'application/json',
			),
			$body
		);

		return $this->is_success( $response, array( 200, 202 ) );
	}
}
