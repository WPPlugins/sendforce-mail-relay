<?php
/**
 * SMTP mailer configuration.
 *
 * @package SendForce
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SendForce_Mailer
 *
 * Configures WordPress to send emails via SMTP using phpmailer_init.
 */
class SendForce_Mailer {

	/**
	 * Plugin settings.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Initialize the mailer hooks.
	 */
	public function init() {
		$this->settings = get_option( 'sendforce_settings', array() );

		// Load the active connection from sendforce_connections and merge into settings.
		$default_id = $this->settings['default_connection'] ?? '';

		if ( 'phpmail' === $default_id ) {
			// PHP Mail mode — WordPress default mail(), no SMTP config needed.
			$this->settings['provider'] = 'phpmail';
		} elseif ( ! empty( $default_id ) ) {
			$connections = get_option( 'sendforce_connections', array() );
			foreach ( $connections as $conn ) {
				if ( isset( $conn['id'] ) && $conn['id'] === $default_id ) {
					$merge_keys = array( 'provider', 'connection_type', 'host', 'port', 'encryption', 'auth', 'username', 'password', 'api_key', 'ses_region', 'ses_access_key', 'mailgun_domain', 'mailgun_region', 'smtpcom_channel', 'socketlabs_server_id', 'outlook_tenant_id', 'outlook_client_id', 'gmail_client_id' );
					foreach ( $merge_keys as $key ) {
						if ( isset( $conn[ $key ] ) ) {
							$this->settings[ $key ] = $conn[ $key ];
						}
					}
					break;
				}
			}
		}
		// If default_id is empty, fall back to sendforce_settings directly (legacy / backward compat).

		// Email Simulation Mode — intercept before sending.
		if ( ! empty( $this->settings['simulation_mode'] ) ) {
			add_filter( 'pre_wp_mail', array( $this, 'intercept_simulation' ), 1, 2 );

			// Override from email and name (both modes).
			if ( ! empty( $this->settings['from_email'] ) ) {
				add_filter( 'wp_mail_from', array( $this, 'set_from_email' ) );
			}
			if ( ! empty( $this->settings['from_name'] ) ) {
				add_filter( 'wp_mail_from_name', array( $this, 'set_from_name' ) );
			}

			// Register custom cron schedule.
			add_filter( 'cron_schedules', array( $this, 'add_cron_schedule' ) );
			return; // Don't configure SMTP or API hooks.
		}

		$connection_type = $this->settings['connection_type'] ?? 'smtp';
		$provider        = $this->settings['provider'] ?? 'other';

		if ( 'phpmail' === $provider ) {
			// PHP Mail — WordPress default mail(), nothing to configure.
		} elseif ( 'api' === $connection_type && 'other' !== $provider ) {
			// API mode — intercept wp_mail via pre_wp_mail filter.
			add_filter( 'pre_wp_mail', array( $this, 'send_via_api' ), 10, 2 );
		} else {
			// SMTP mode — configure PHPMailer.
			if ( ! empty( $this->settings['host'] ) ) {
				add_action( 'phpmailer_init', array( $this, 'configure_phpmailer' ), 10, 1 );
			}
		}

		// Multi-Part Plain Text — add AltBody to HTML emails.
		if ( ! empty( $this->settings['multipart_text'] ) ) {
			add_action( 'phpmailer_init', array( $this, 'add_plain_text_alt' ), 20, 1 );
		}

		// Override from email and name (both modes).
		if ( ! empty( $this->settings['from_email'] ) ) {
			add_filter( 'wp_mail_from', array( $this, 'set_from_email' ) );
		}
		if ( ! empty( $this->settings['from_name'] ) ) {
			add_filter( 'wp_mail_from_name', array( $this, 'set_from_name' ) );
		}

		// Register custom cron schedule.
		add_filter( 'cron_schedules', array( $this, 'add_cron_schedule' ) );

		// Mirror SMTP conversation to debug.log when developer_debug is enabled.
		if ( ! empty( $this->settings['developer_debug'] ) ) {
			add_action( 'phpmailer_init', array( $this, 'capture_smtp_debug' ), 9999 );
		}
	}

	/**
	 * Hook PHPMailer to mirror SMTP debug output to error_log (when WP_DEBUG_LOG is on).
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer The PHPMailer instance.
	 */
	public function capture_smtp_debug( $phpmailer ) {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->SMTPDebug = max( 2, (int) $phpmailer->SMTPDebug );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Debugoutput = function ( $str ) {
			self::log_debug( 'SMTP', trim( $str ) );
		};
	}

	/**
	 * Write a SendForce debug entry to the WordPress debug log.
	 *
	 * Only writes when both WP_DEBUG and WP_DEBUG_LOG are enabled, AND the
	 * "Developer debug" setting is on. Secrets are redacted upstream — this
	 * helper does not sanitize.
	 *
	 * @param string $context Short context label (e.g. "SMTP", "API sendgrid").
	 * @param mixed  $payload String or array.
	 */
	public static function log_debug( $context, $payload ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}
		$settings = get_option( 'sendforce_settings', array() );
		if ( empty( $settings['developer_debug'] ) ) {
			return;
		}

		$line = '[SendForce ' . $context . '] ' . ( is_string( $payload ) ? $payload : wp_json_encode( $payload ) );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $line );
	}

	/**
	 * Send email via provider API instead of SMTP.
	 *
	 * @param null|bool $return Short-circuit return value.
	 * @param array     $atts   wp_mail attributes (to, subject, message, headers, attachments).
	 * @return bool|null True if sent via API, null to fall back to SMTP.
	 */
	public function send_via_api( $return, $atts ) {
		$provider = $this->settings['provider'] ?? '';
		$mailer   = SendForce_API_Mailer::get_instance( $provider, $this->settings );

		if ( ! $mailer ) {
			return null; // Fall back to SMTP.
		}

		/**
		 * Fires before SendForce hands an email off to a provider API.
		 * Filter $atts to mutate recipients/subject/headers, or short-circuit by
		 * returning a boolean from a sibling pre_wp_mail filter.
		 *
		 * @param array  $atts     wp_mail attributes (to, subject, message, headers, attachments).
		 * @param string $provider Provider key (e.g. "sendgrid", "mailgun").
		 * @param string $mode     Always "api" here.
		 */
		do_action( 'sendforce_before_send', $atts, $provider, 'api' );

		$to          = $atts['to'] ?? '';
		$subject     = $atts['subject'] ?? '';
		$message     = $atts['message'] ?? '';
		$headers     = $atts['headers'] ?? '';
		$attachments = $atts['attachments'] ?? array();

		$sent = $mailer->send( $to, $subject, $message, $headers, $attachments );

		// Attach captured request/response so the logger can persist it.
		$debug = $mailer->get_last_debug();
		if ( ! empty( $debug ) ) {
			$atts['_sendforce_debug'] = $debug;
		}

		/**
		 * Fires after SendForce attempts a provider API send.
		 *
		 * @param array  $atts     wp_mail attributes (with _sendforce_debug key when available).
		 * @param bool   $sent     Whether the provider returned success.
		 * @param string $provider Provider key.
		 * @param string $mode     Always "api" here.
		 */
		do_action( 'sendforce_after_send', $atts, $sent, $provider, 'api' );

		if ( $sent ) {
			// Trigger WordPress core hook for logging.
			do_action( 'wp_mail_succeeded', $atts ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		} else {
			// Build a useful error: include the HTTP status and response snippet
			// returned by the provider so users can actually diagnose the problem
			// (e.g. unverified sender domain, wrong region endpoint, bad key).
			$message = sprintf(
				/* translators: %s: provider name */
				__( 'Failed to send email via %s API.', 'sendforce-mail-relay' ),
				$mailer->get_name()
			);
			if ( ! empty( $debug['resp_code'] ) || ! empty( $debug['resp_body'] ) ) {
				$message .= ' [HTTP ' . ( $debug['resp_code'] ?? 0 ) . '] '
					. mb_strimwidth( (string) ( $debug['resp_body'] ?? '' ), 0, 600, '…' );
			}

			$error = new WP_Error( 'sendforce_api_error', $message, $atts );
			do_action( 'wp_mail_failed', $error ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		}

		return $sent;
	}

	/**
	 * Configure PHPMailer to use SMTP.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer The PHPMailer instance.
	 */
	public function configure_phpmailer( $phpmailer ) {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->isSMTP();
		$phpmailer->Host       = $this->settings['host']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Port       = absint( $this->settings['port'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->SMTPSecure = $this->settings['encryption']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Timeout    = 15; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Exceptions = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		if ( 'none' === $this->settings['encryption'] ) {
			$phpmailer->SMTPSecure  = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->SMTPAutoTLS = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		if ( ! empty( $this->settings['auth'] ) ) {
			$phpmailer->SMTPAuth = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->Username = $this->settings['username']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->Password = self::decrypt_password( $this->settings['password'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	/**
	 * Set the from email address.
	 *
	 * @param string $from_email The current from email.
	 * @return string
	 */
	public function set_from_email( $from_email ) {
		return sanitize_email( $this->settings['from_email'] );
	}

	/**
	 * Set the from name.
	 *
	 * @param string $from_name The current from name.
	 * @return string
	 */
	public function set_from_name( $from_name ) {
		return sanitize_text_field( $this->settings['from_name'] );
	}

	/**
	 * Intercept email in simulation mode — log but do not send.
	 *
	 * @param null|bool $return Short-circuit return value.
	 * @param array     $atts   wp_mail attributes.
	 * @return true
	 */
	public function intercept_simulation( $return, $atts ) {
		do_action( 'wp_mail_failed', new WP_Error( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			'sendforce_simulation',
			__( '[Simulation Mode] Email not sent — simulation mode is active.', 'sendforce-mail-relay' ),
			$atts
		) );
		return true; // Return non-null to short-circuit wp_mail.
	}

	/**
	 * Add plain-text alternative body to HTML emails.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer The PHPMailer instance.
	 */
	public function add_plain_text_alt( $phpmailer ) {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( empty( $phpmailer->AltBody ) && ! empty( $phpmailer->Body ) ) {
			$phpmailer->AltBody = wp_strip_all_tags( $phpmailer->Body ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	/**
	 * Add custom cron schedule for queue processing.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array
	 */
	public function add_cron_schedule( $schedules ) {
		$schedules['sendforce_every_5_minutes'] = array(
			'interval' => 300,
			'display'  => __( 'Every 5 Minutes (SendForce Mail Relay)', 'sendforce-mail-relay' ),
		);
		return $schedules;
	}

	/**
	 * Encrypt a password for storage.
	 *
	 * @param string $password Plain text password.
	 * @return string Encrypted password (base64 encoded).
	 */
	public static function encrypt_password( $password ) {
		if ( empty( $password ) ) {
			return '';
		}

		$key    = self::get_encryption_key();
		$iv     = openssl_random_pseudo_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
		$cipher = openssl_encrypt( $password, 'aes-256-cbc', $key, 0, $iv );

		if ( false === $cipher ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $iv . '::' . $cipher );
	}

	/**
	 * Decrypt a stored password.
	 *
	 * @param string $encrypted_password Encrypted password (base64 encoded).
	 * @return string Decrypted password.
	 */
	public static function decrypt_password( $encrypted_password ) {
		if ( empty( $encrypted_password ) ) {
			return '';
		}

		$key  = self::get_encryption_key();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( $encrypted_password );

		if ( false === $data || false === strpos( $data, '::' ) ) {
			return $encrypted_password; // Return as-is if not encrypted.
		}

		list( $iv, $cipher ) = explode( '::', $data, 2 );
		$decrypted           = openssl_decrypt( $cipher, 'aes-256-cbc', $key, 0, $iv );

		return false !== $decrypted ? $decrypted : '';
	}

	/**
	 * Get the encryption key derived from WordPress salts.
	 *
	 * @return string
	 */
	private static function get_encryption_key() {
		return hash( 'sha256', wp_salt( 'auth' ) . 'sendforce' );
	}
}
