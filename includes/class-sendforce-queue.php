<?php
/**
 * Email queue and retry handler.
 *
 * @package SendForce
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_Queue
 *
 * Handles email queuing and retry logic.
 */
class SendForce_Queue {

	/**
	 * Whether we are currently processing the queue (prevents recursion).
	 *
	 * @var bool
	 */
	private static $processing = false;

	/**
	 * One-shot bypass flag. Set to true to make the next intercepted
	 * wp_mail() call skip the queue and send synchronously. Used by the
	 * "Send Test" handler (which needs immediate delivery for UX) and any
	 * other admin tool that wants to bypass queuing. The flag is consumed
	 * (auto-reset to false) on first use, so callers don't have to remember
	 * to clear it after their wp_mail() call.
	 *
	 * @var bool
	 */
	public static $bypass_once = false;

	/**
	 * Initialize queue hooks.
	 */
	public function init() {
		$settings = get_option( 'sendforce_settings', array() );

		if ( ! empty( $settings['queue_enabled'] ) ) {
			add_filter( 'pre_wp_mail', array( $this, 'intercept_mail' ), 10, 2 );
		}

		// Process queue on cron.
		add_action( 'sendforce_process_queue', array( $this, 'process_queue' ) );
	}

	/**
	 * Intercept wp_mail calls and queue them instead of sending immediately.
	 *
	 * @param null|bool $return Short-circuit return value.
	 * @param array     $atts   The wp_mail arguments.
	 * @return bool|null Null to proceed normally, or true to short-circuit.
	 */
	public function intercept_mail( $return, $atts ) {
		// Don't intercept if we're processing the queue.
		if ( self::$processing ) {
			return null;
		}

		// Consume the one-shot bypass flag up front so it can never leak to a
		// later send in the same request. (Used by the "Send Test" handler and
		// similar admin tools that need synchronous delivery.)
		$bypass            = self::$bypass_once;
		self::$bypass_once = false;

		// If another pre_wp_mail filter already handled this send — the API
		// mailer delivered it (returns true), or Simulation Mode short-circuited
		// it — honor that result. This MUST be checked before the bypass branch:
		// discarding a non-null $return would make WordPress core fall through to
		// PHPMailer and send a duplicate, and during a test send it would also
		// slip past Simulation Mode.
		if ( null !== $return ) {
			return $return;
		}

		// Bypass: don't queue — let core deliver this send synchronously.
		if ( $bypass ) {
			return null;
		}

		// If the row can't be queued (DB error, missing table, oversized row),
		// do NOT claim success — returning true here would make wp_mail() report
		// delivery to the caller (WooCommerce, forms, password resets) while the
		// email vanished. Returning null lets WordPress core fall through and
		// deliver it synchronously this request, so the mail is never silently
		// lost; the only cost is that one message skips the queue.
		if ( false === $this->add_to_queue( $atts ) ) {
			return null;
		}

		return true; // Short-circuit wp_mail (queued).
	}

	/**
	 * Add an email to the queue.
	 *
	 * @param array $atts The wp_mail arguments.
	 * @return int|false Insert ID or false on failure.
	 */
	public function add_to_queue( $atts ) {
		global $wpdb;

		$settings     = get_option( 'sendforce_settings', array() );
		$max_attempts = isset( $settings['max_attempts'] ) ? absint( $settings['max_attempts'] ) : 3;

		$to = isset( $atts['to'] ) ? $atts['to'] : '';
		if ( is_array( $to ) ) {
			$to = implode( ', ', $to );
		}

		$headers = isset( $atts['headers'] ) ? $atts['headers'] : '';
		if ( is_array( $headers ) ) {
			$headers = implode( "\n", $headers );
		}

		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
		if ( is_array( $attachments ) ) {
			$attachments = wp_json_encode( $attachments );
		}

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'sendforce_queue',
			array(
				'to_email'      => $to,
				'subject'       => isset( $atts['subject'] ) ? $atts['subject'] : '',
				'message'       => isset( $atts['message'] ) ? $atts['message'] : '',
				'headers'       => $headers,
				'attachments'   => $attachments,
				'status'        => 'queued',
				'attempts'      => 0,
				'max_attempts'  => $max_attempts,
				'error'         => '',
				'created_at'    => current_time( 'mysql' ),
				'next_retry_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		return $result ? $wpdb->insert_id : false;
	}

	/**
	 * Process the email queue.
	 */
	public function process_queue() {
		global $wpdb;

		if ( self::$processing ) {
			return;
		}

		self::$processing = true;

		$settings   = get_option( 'sendforce_settings', array() );
		$batch_size = isset( $settings['batch_size'] ) ? absint( $settings['batch_size'] ) : 50;
		$now        = current_time( 'mysql' );

		// Recover orphaned rows. When we mark a row 'processing' below, we also
		// set next_retry_at to NOW+10min as a self-expiring lease. If the
		// previous batch crashed before flipping the row to 'sent'/'failed',
		// the lease eventually expires and we flip the row back to 'queued'
		// so it gets retried on a future cron run.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is from $wpdb->prefix + literal; $now is parameterized.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}sendforce_queue SET status = 'queued' WHERE status = 'processing' AND next_retry_at < %s",
				$now
			)
		);

		$emails = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}sendforce_queue
				WHERE status IN ('queued', 'failed')
				AND attempts < max_attempts
				AND next_retry_at <= %s
				ORDER BY created_at ASC
				LIMIT %d",
				$now,
				$batch_size
			)
		);

		if ( empty( $emails ) ) {
			self::$processing = false;
			return;
		}

		// Compute the lease expiry once per batch — every row claimed below gets
		// the same lease time. If the batch crashes, orphan recovery (above) will
		// reclaim these rows on the next cron run after the lease expires.
		//
		// This MUST be in the same timezone frame as $now (current_time('mysql'),
		// i.e. site-local), because orphan recovery compares next_retry_at < $now.
		// Using a UTC timestamp here made the lease land ~offset hours away from
		// $now: on a positive-offset site (e.g. UTC+6) the lease was already in
		// the past, so a concurrent run reclaimed an in-flight row and re-sent the
		// email; on a negative offset it sat hours in the future, stranding
		// genuinely crashed rows. current_time('timestamp') is the local-adjusted
		// epoch, so gmdate() formats it as the local wall clock — matching $now.
		// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- deliberately pairing local-epoch with gmdate() to match current_time('mysql').
		$lease_expires = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) + ( 10 * MINUTE_IN_SECONDS ) );

		foreach ( $emails as $email ) {
			// Mark as processing AND extend the lease.
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'sendforce_queue',
				array(
					'status'        => 'processing',
					'next_retry_at' => $lease_expires,
				),
				array( 'id' => $email->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			// Decode attachments.
			$attachments = json_decode( $email->attachments, true );
			if ( ! is_array( $attachments ) ) {
				$attachments = array();
			}

			// Parse headers back into array.
			$headers = ! empty( $email->headers ) ? explode( "\n", $email->headers ) : array();

			// Capture the real failure reason from wp_mail_failed so we can
			// store the provider's actual error (e.g. "AADSTS… token expired",
			// "MailFromDomainNotVerified", "Domain not found") in the queue
			// row instead of a generic "Failed to send email" message. Without
			// this, users on the Queue tab see only the generic string and
			// can't tell whether retrying will help.
			$captured_error = '';
			$capture_cb     = function ( $wp_error ) use ( &$captured_error ) {
				if ( is_wp_error( $wp_error ) ) {
					$captured_error = $wp_error->get_error_message();
				}
			};
			add_action( 'wp_mail_failed', $capture_cb );

			// Reset the cross-request fallback signal before the send so a stale
			// value from an earlier iteration can't mislead us. attempt_fallback()
			// sets it true when a fallback connection recovers a failed primary.
			if ( class_exists( 'SendForce_Mailer' ) ) {
				SendForce_Mailer::$last_send_used_fallback = false;
			}

			// Send the email.
			$sent = wp_mail(
				$email->to_email,
				$email->subject,
				$email->message,
				$headers,
				$attachments
			);

			remove_action( 'wp_mail_failed', $capture_cb );

			// For an SMTP-primary connection, core's wp_mail() returns false even
			// when the fallback connection actually delivered the email (it reports
			// the primary's failure). Treat that recovery as success — otherwise
			// this row would be re-queued and the fallback would send the same
			// email again on the next cron run.
			if ( ! $sent && class_exists( 'SendForce_Mailer' ) && SendForce_Mailer::$last_send_used_fallback ) {
				$sent = true;
			}

			$attempts = absint( $email->attempts ) + 1;

			if ( $sent ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prefix . 'sendforce_queue',
					array(
						'status'   => 'sent',
						'attempts' => $attempts,
						'error'    => '', // Clear any previous-attempt error.
					),
					array( 'id' => $email->id ),
					array( '%s', '%d', '%s' ),
					array( '%d' )
				);
			} else {
				// Calculate next retry with exponential backoff.
				$delay         = pow( 3, $attempts ) * 5 * MINUTE_IN_SECONDS; // 5min, 15min, 45min.
				$next_retry_at = wp_date( 'Y-m-d H:i:s', time() + $delay );

				$new_status = $attempts >= absint( $email->max_attempts ) ? 'failed' : 'queued';

				// Use the captured error when available, otherwise the previous
				// generic message — so callers always see SOMETHING actionable.
				$error_msg = '' !== $captured_error
					? wp_strip_all_tags( $captured_error )
					: __( 'Failed to send email (no provider error captured).', 'sendforce-mail-relay' );

				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prefix . 'sendforce_queue',
					array(
						'status'        => $new_status,
						'attempts'      => $attempts,
						'next_retry_at' => $next_retry_at,
						'error'         => mb_strimwidth( $error_msg, 0, 2000, '…' ),
					),
					array( 'id' => $email->id ),
					array( '%s', '%d', '%s', '%s' ),
					array( '%d' )
				);
			}
		}

		self::$processing = false;
	}

	/**
	 * Get queue entries with pagination.
	 *
	 * @param array $args Query arguments.
	 * @return array Array with 'items' and 'total'.
	 */
	public static function get_queue( $args = array() ) {
		global $wpdb;

		$defaults = array(
			'per_page' => 20,
			'page'     => 1,
			'status'   => '',
			'orderby'  => 'created_at',
			'order'    => 'DESC',
		);

		$args   = wp_parse_args( $args, $defaults );
		$where  = 'WHERE 1=1';
		$values = array();

		if ( ! empty( $args['status'] ) ) {
			$where   .= ' AND status = %s';
			$values[] = $args['status'];
		}

		$allowed_orderby = array( 'created_at', 'status', 'to_email', 'attempts', 'next_retry_at' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		$offset = ( absint( $args['page'] ) - 1 ) * absint( $args['per_page'] );

		if ( ! empty( $values ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built from safe %s placeholders; values passed to prepare().
			$total = $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is built from safe %s placeholders above.
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sendforce_queue {$where}", $values )
			);
		} else {
			$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sendforce_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where uses only %s placeholders; $orderby and $order are whitelisted above.
		$query        = "SELECT * FROM {$wpdb->prefix}sendforce_queue {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$query_values = array_merge( $values, array( absint( $args['per_page'] ), $offset ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$items        = $wpdb->get_results( $wpdb->prepare( $query, $query_values ) );

		return array(
			'items' => $items ? $items : array(),
			'total' => absint( $total ),
		);
	}

	/**
	 * Delete a queue entry.
	 *
	 * @param int $queue_id Queue ID.
	 * @return bool
	 */
	public static function delete_queue_item( $queue_id ) {
		global $wpdb;
		return (bool) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'sendforce_queue',
			array( 'id' => absint( $queue_id ) ),
			array( '%d' )
		);
	}

	/**
	 * Retry a failed queue entry.
	 *
	 * @param int $queue_id Queue ID.
	 * @return bool
	 */
	public static function retry_queue_item( $queue_id ) {
		global $wpdb;
		return (bool) $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'sendforce_queue',
			array(
				'status'        => 'queued',
				'attempts'      => 0,
				'next_retry_at' => current_time( 'mysql' ),
			),
			array( 'id' => absint( $queue_id ) ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Get queue statistics.
	 *
	 * @return array
	 */
	public static function get_stats() {
		global $wpdb;

		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT status, COUNT(*) as count FROM {$wpdb->prefix}sendforce_queue GROUP BY status"
		);

		$stats = array(
			'queued'     => 0,
			'processing' => 0,
			'sent'       => 0,
			'failed'     => 0,
			'total'      => 0,
		);

		if ( $results ) {
			foreach ( $results as $row ) {
				$stats[ $row->status ] = absint( $row->count );
				$stats['total']       += absint( $row->count );
			}
		}

		return $stats;
	}
}
