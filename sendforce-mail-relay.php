<?php
/**
 * Plugin Name: SendForce Mail Relay
 * Plugin URI:  https://wordpress.org/plugins/sendforce-mail-relay/
 * Description: SMTP and email-API mailer for WordPress, with email logging, queue, retry, smart routing and failure alerts.
 * Version:     1.0.35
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
define( 'SENDFORCE_VERSION', '1.0.35' );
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
	global $wpdb;
	$installed     = get_option( 'sendforce_db_version' );
	$routes_table  = $wpdb->prefix . 'sendforce_routes';
	$routes_exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $routes_table ) );
	if ( $routes_exists && $installed && version_compare( $installed, SENDFORCE_VERSION, '>=' ) ) {
		return;
	}
	if ( ! class_exists( 'SendForce_Activator' ) ) {
		require_once SENDFORCE_PLUGIN_DIR . 'includes/class-sendforce-activator.php';
	}
	SendForce_Activator::create_tables_public();
}
add_action( 'plugins_loaded', 'sendforce_maybe_upgrade_db', 5 );

/**
 * One-time migration (1.0.35): re-encrypt stored credentials with the stable
 * `sendforce_enc_key` secret instead of the rotatable wp_salt('auth') key.
 *
 * Before 1.0.35 the encryption key was derived purely from the site's auth
 * salt, so anything that rotated salts — a security plugin's "regenerate
 * security keys", a host migration, a staging push — silently destroyed every
 * saved password and API key. Users experienced this as "updating the plugin
 * wiped my SMTP settings".
 *
 * This runs while the legacy key still works and rewrites each secret under
 * the stable key, after which salt rotation is harmless. Values that cannot be
 * decrypted are left untouched rather than overwritten, so a partially broken
 * install never loses data it might still recover.
 */
function sendforce_maybe_migrate_encryption_keys() {
	if ( ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	if ( get_option( 'sendforce_enc_key_migrated' ) ) {
		return;
	}
	if ( ! class_exists( 'SendForce_Mailer' ) ) {
		return;
	}

	$connections = get_option( 'sendforce_connections', array() );
	if ( ! is_array( $connections ) ) {
		update_option( 'sendforce_enc_key_migrated', '1', false );
		return;
	}

	$changed = false;
	foreach ( $connections as $i => $conn ) {
		if ( ! is_array( $conn ) ) {
			continue;
		}
		foreach ( array( 'password', 'api_key' ) as $field ) {
			$stored = (string) ( $conn[ $field ] ?? '' );
			if ( '' === $stored ) {
				continue;
			}
			SendForce_Mailer::$last_decrypt_failed = false;
			$plain                                 = SendForce_Mailer::decrypt_password( $stored );
			// Skip unrecoverable values — overwriting them would discard the
			// only copy of a secret the user might still be able to salvage.
			if ( SendForce_Mailer::$last_decrypt_failed || '' === $plain ) {
				continue;
			}
			$reencrypted = SendForce_Mailer::encrypt_password( $plain );
			if ( '' !== $reencrypted && $reencrypted !== $stored ) {
				$connections[ $i ][ $field ] = $reencrypted;
				$changed                     = true;
			}
		}
	}

	if ( $changed ) {
		update_option( 'sendforce_connections', $connections );
	}
	update_option( 'sendforce_enc_key_migrated', '1', false );
}
add_action( 'plugins_loaded', 'sendforce_maybe_migrate_encryption_keys', 6 );

// Register WP-CLI commands when running in CLI context.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once SENDFORCE_PLUGIN_DIR . 'includes/class-sendforce-cli.php';
}
