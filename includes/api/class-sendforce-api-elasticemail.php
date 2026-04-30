<?php
/**
 * Elastic Email API mailer.
 *
 * @see https://elasticemail.com/developers/api-documentation/rest-api
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_API_Elasticemail
 */
class SendForce_API_Elasticemail extends SendForce_API_Mailer {

	/** @inheritDoc */
	public function get_name() {
		return 'Elastic Email';
	}

	/** @inheritDoc */
	public function send( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$parsed     = $this->parse_headers( $headers );
		$recipients = $this->normalize_to( $to );

		$body = array(
			'Recipients' => array(
				'To' => $recipients,
			),
			'Content'    => array(
				'From'    => $this->get_from_email(),
				'Subject' => $subject,
			),
		);

		if ( $this->get_from_name() ) {
			$body['Content']['From'] = $this->get_from_name() . ' <' . $this->get_from_email() . '>';
		}

		if ( 'text/html' === $parsed['content_type'] ) {
			$body['Content']['Body'] = array(
				array( 'ContentType' => 'HTML', 'Content' => $message ),
			);
		} else {
			$body['Content']['Body'] = array(
				array( 'ContentType' => 'PlainText', 'Content' => $message ),
			);
		}

		if ( ! empty( $parsed['cc'] ) ) {
			$body['Recipients']['CC'] = $parsed['cc'];
		}

		if ( ! empty( $parsed['bcc'] ) ) {
			$body['Recipients']['BCC'] = $parsed['bcc'];
		}

		if ( ! empty( $parsed['reply_to'] ) ) {
			$body['Content']['ReplyTo'] = $parsed['reply_to'];
		}

		$response = $this->make_request(
			'https://api.elasticemail.com/v4/emails/transactional',
			array(
				'X-ElasticEmail-ApiKey' => $this->get_api_key(),
				'Content-Type'          => 'application/json',
			),
			$body
		);

		return $this->is_success( $response );
	}
}
