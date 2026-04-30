<?php
/**
 * Plugin Name: SendForce Mail SMTP Relay — Free WP SMTP & Email API Plugin for Amazon SES, SendGrid, Mailgun, Brevo, Postmark, Zoho ZeptoMail & Gmail
 * Plugin URI:  https://wordpress.org/plugins/sendforce-mail-relay/
 * Description: Free WordPress SMTP & email-API plugin with built-in support for Amazon SES, SendGrid, Mailgun, Brevo, Postmark, SparkPost, Zoho ZeptoMail, Gmail API, Microsoft 365, SMTP2GO, SMTP.com, Elastic Email, SocketLabs, Moosend, SendLayer, Mailjet, MailerSend, Mandrill and Resend. Includes email log, queue with retry, failure alerts, multiple connections with fallback, and live API debug capture.
 * Version:     1.0.10
 * Author:      Shipon Karmakar
 * Author URI:  https://profiles.wordpress.org/shiponkarmakar/
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sendforce-mail-relay
 * Domain Path: /languages
 * Requires at least: 5.9
 * Requires PHP: 7.4
 *
 * @package SendForce
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin constants.
 */
define( 'SENDFORCE_VERSION', '1.0.10' );
define( 'SENDFORCE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SENDFORCE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SENDFORCE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Autoload plugin classes.
 *
 * @param string $class_name The class name to load.
 */
function sendforce_autoload( $class_name ) {
	// Only handle our classes.
	if ( 0 !== strpos( $class_name, 'SendForce_' ) && 'SendForce' !== $class_name ) {
		return;
	}

	// Convert class name to file name.
	$file_name = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';

	// Check includes directory.
	$includes_path = SENDFORCE_PLUGIN_DIR . 'includes/' . $file_name;
	if ( file_exists( $includes_path ) ) {
		require_once $includes_path;
		return;
	}

	// Check includes/api directory.
	$api_path = SENDFORCE_PLUGIN_DIR . 'includes/api/' . $file_name;
	if ( file_exists( $api_path ) ) {
		require_once $api_path;
		return;
	}

	// Check admin directory.
	$admin_path = SENDFORCE_PLUGIN_DIR . 'admin/' . $file_name;
	if ( file_exists( $admin_path ) ) {
		require_once $admin_path;
		return;
	}
}
spl_autoload_register( 'sendforce_autoload' );

/**
 * Plugin activation.
 */
function sendforce_activate() {
	SendForce_Activator::activate();
}
register_activation_hook( __FILE__, 'sendforce_activate' );

/**
 * Plugin deactivation.
 */
function sendforce_deactivate() {
	SendForce_Deactivator::deactivate();
}
register_deactivation_hook( __FILE__, 'sendforce_deactivate' );

/**
 * Run one-time data migration from old smtpflow_* naming on first load after update.
 */
function sendforce_maybe_migrate() {
	if ( get_option( 'smtpflow_settings' ) || get_option( 'smtpflow_connections' ) || get_option( 'smtpflow_alerts' ) ) {
		SendForce_Activator::migrate_from_old_version();
	}
}
add_action( 'plugins_loaded', 'sendforce_maybe_migrate', 1 );

/**
 * Initialize the plugin.
 */
function sendforce_init() {
	$plugin = new SendForce();
	$plugin->run();
}
add_action( 'plugins_loaded', 'sendforce_init' );

/**
 * Run a lightweight DB upgrade when the stored db_version is older than the
 * plugin version (e.g. when a new column has been added).
 */
function sendforce_maybe_upgrade_db() {
	// Only run schema upgrades from admin or CLI context to avoid hitting
	// dbDelta on every front-end request (and to avoid giving anonymous
	// visitors a way to repeatedly trigger the upgrade path).
	if ( ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	$installed = get_option( 'sendforce_db_version' );
	if ( $installed && version_compare( $installed, SENDFORCE_VERSION, '>=' ) ) {
		return;
	}
	if ( ! class_exists( 'SendForce_Activator' ) ) {
		require_once SENDFORCE_PLUGIN_DIR . 'includes/class-sendforce-activator.php';
	}
	SendForce_Activator::create_tables_public();
}
add_action( 'plugins_loaded', 'sendforce_maybe_upgrade_db', 5 );

// Register WP-CLI commands when running in CLI context.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once SENDFORCE_PLUGIN_DIR . 'includes/class-sendforce-cli.php';
}
