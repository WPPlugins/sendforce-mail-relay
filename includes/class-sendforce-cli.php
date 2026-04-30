<?php
/**
 * WP-CLI commands.
 *
 * @package SendForce
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Manage SendForce Mail Relay from the command line.
 */
class SendForce_CLI {

	/**
	 * Send a test email.
	 *
	 * ## OPTIONS
	 *
	 * <email>
	 * : Recipient email address.
	 *
	 * [--subject=<subject>]
	 * : Subject line. Defaults to "SendForce CLI Test".
	 *
	 * [--message=<message>]
	 * : Body. Defaults to a short timestamped message.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sendforce test you@example.com
	 *     wp sendforce test you@example.com --subject="Hello" --message="Body text"
	 */
	public function test( $args, $assoc_args ) {
		list( $email ) = $args;

		if ( ! is_email( $email ) ) {
			\WP_CLI::error( "Invalid email address: {$email}" );
		}

		$subject = $assoc_args['subject'] ?? 'SendForce CLI Test';
		$message = $assoc_args['message'] ?? sprintf( "Sent at %s via WP-CLI.\n", current_time( 'mysql' ) );

		$mail_error = '';
		$capture    = function ( $err ) use ( &$mail_error ) {
			$mail_error = $err->get_error_message();
		};
		add_action( 'wp_mail_failed', $capture );

		$sent = wp_mail( $email, $subject, $message );

		remove_action( 'wp_mail_failed', $capture );

		if ( $sent ) {
			\WP_CLI::success( "Test email dispatched to {$email}." );
		} else {
			\WP_CLI::error( $mail_error ?: 'wp_mail() returned false.' );
		}
	}

	/**
	 * Manage the email queue.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : One of: process, stats, clear.
	 *
	 * [--status=<status>]
	 * : When clearing, restrict to status: queued, processing, sent, failed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sendforce queue process
	 *     wp sendforce queue stats
	 *     wp sendforce queue clear --status=failed
	 */
	public function queue( $args, $assoc_args ) {
		list( $action ) = $args;

		if ( 'process' === $action ) {
			$q = new SendForce_Queue();
			$q->process_queue();
			\WP_CLI::success( 'Queue processed.' );
			return;
		}

		if ( 'stats' === $action ) {
			$stats = SendForce_Queue::get_stats();
			$rows  = array();
			foreach ( $stats as $key => $value ) {
				$rows[] = array(
					'status' => $key,
					'count'  => $value,
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'status', 'count' ) );
			return;
		}

		if ( 'clear' === $action ) {
			global $wpdb;
			$status = isset( $assoc_args['status'] ) ? sanitize_key( $assoc_args['status'] ) : '';
			$table  = $wpdb->prefix . 'sendforce_queue';

			\WP_CLI::confirm( $status ? "Delete all queue rows with status={$status}?" : 'Delete ALL queue rows?', $assoc_args );

			if ( $status ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table built from $wpdb->prefix + hardcoded literal; not user-controlled.
				$deleted = $wpdb->delete( $table, array( 'status' => $status ), array( '%s' ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table built from $wpdb->prefix + hardcoded literal; safe to interpolate.
				$deleted = $wpdb->query( "DELETE FROM {$table}" );
			}
			\WP_CLI::success( sprintf( 'Deleted %d queue rows.', absint( $deleted ) ) );
			return;
		}

		\WP_CLI::error( "Unknown queue action: {$action}. Use process, stats, or clear." );
	}

	/**
	 * Manage the email log.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : One of: list, tail, delete, count.
	 *
	 * [--status=<status>]
	 * : Filter by status (sent|failed). For list/tail/count.
	 *
	 * [--limit=<limit>]
	 * : Number of rows for list/tail. Default 20.
	 *
	 * [--before=<date>]
	 * : When deleting, remove logs created before YYYY-MM-DD.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sendforce log list --limit=50
	 *     wp sendforce log tail --status=failed
	 *     wp sendforce log delete --before=2026-01-01
	 *     wp sendforce log count
	 */
	public function log( $args, $assoc_args ) {
		list( $action ) = $args;
		global $wpdb;
		$table = $wpdb->prefix . 'sendforce_logs';

		if ( in_array( $action, array( 'list', 'tail' ), true ) ) {
			$limit  = isset( $assoc_args['limit'] ) ? absint( $assoc_args['limit'] ) : 20;
			$status = isset( $assoc_args['status'] ) ? sanitize_key( $assoc_args['status'] ) : '';
			$rows   = SendForce_Logger::get_logs(
				array(
					'per_page' => $limit,
					'page'     => 1,
					'status'   => $status,
					'orderby'  => 'created_at',
					'order'    => 'DESC',
				)
			);
			$out = array();
			foreach ( $rows['items'] as $r ) {
				$out[] = array(
					'id'         => $r->id,
					'to'         => $r->to_email,
					'subject'    => mb_strimwidth( $r->subject, 0, 40, '…' ),
					'status'     => $r->status,
					'created_at' => $r->created_at,
				);
			}
			\WP_CLI\Utils\format_items( 'table', $out, array( 'id', 'to', 'subject', 'status', 'created_at' ) );
			return;
		}

		if ( 'count' === $action ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table built from $wpdb->prefix + hardcoded literal; no user input.
			$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			\WP_CLI::log( sprintf( 'Total logs: %d', absint( $total ) ) );
			return;
		}

		if ( 'delete' === $action ) {
			$before = isset( $assoc_args['before'] ) ? sanitize_text_field( $assoc_args['before'] ) : '';
			if ( ! $before || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $before ) ) {
				\WP_CLI::error( 'Provide --before=YYYY-MM-DD.' );
			}
			\WP_CLI::confirm( "Delete all log rows created before {$before}?", $assoc_args );
			$cutoff = $before . ' 00:00:00';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table built from $wpdb->prefix + hardcoded literal; $cutoff is parameterized via prepare().
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
			\WP_CLI::success( sprintf( 'Deleted %d log rows before %s.', absint( $deleted ), $before ) );
			return;
		}

		\WP_CLI::error( "Unknown log action: {$action}. Use list, tail, delete, or count." );
	}

	/**
	 * Print system / debug info as JSON.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sendforce sysinfo
	 *     wp sendforce sysinfo > sendforce-debug.json
	 */
	public function sysinfo( $args, $assoc_args ) {
		\WP_CLI::log( wp_json_encode( SendForce_Sysinfo::collect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}
}

\WP_CLI::add_command( 'sendforce', 'SendForce_CLI' );
