<?php
/**
 * Plugin Name:       TBLID – Touch Biometric Login
 * Plugin URI:        https://tblid.nl/
 * Description:       Passwordless login: scan the QR code with the TBLID app and confirm with your fingerprint.
 * Version:           2.3.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            RSquare
 * Author URI:        https://www.rsquare.nl/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tblid
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TBLID_VERSION', '2.3.0' );
define( 'TBLID_FILE', __FILE__ );
define( 'TBLID_DIR', plugin_dir_path( __FILE__ ) );
define( 'TBLID_URL', plugin_dir_url( __FILE__ ) );

require_once TBLID_DIR . 'includes/class-tblid-sessions.php';
require_once TBLID_DIR . 'includes/class-tblid-credentials.php';
require_once TBLID_DIR . 'includes/class-tblid-rest.php';
require_once TBLID_DIR . 'includes/class-tblid-login.php';
require_once TBLID_DIR . 'includes/class-tblid-profile.php';
require_once TBLID_DIR . 'includes/class-tblid-settings.php';
require_once TBLID_DIR . 'includes/class-tblid-account.php';

register_activation_hook( __FILE__, array( 'TBLID_Sessions', 'create_table' ) );
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'tblid_cleanup' );
	}
);

add_action(
	'plugins_loaded',
	function () {
		// Create or upgrade the table after an update without re-activation.
		if ( get_option( 'tblid_db_version' ) !== TBLID_Sessions::DB_VERSION ) {
			TBLID_Sessions::create_table();
		}
		TBLID_Rest::init();
		TBLID_Credentials::init();
		TBLID_Login::init();
		TBLID_Profile::init();
		TBLID_Settings::init();
		TBLID_Account::init();
	}
);

add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'tblid_cleanup' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'tblid_cleanup' );
		}
	}
);

add_action(
	'admin_init',
	function () {
		// After installing or updating: create the account page if there is none yet.
		// Admin-only (not every frontend request) and defended against fatals coming
		// from other active plugins reacting to wp_insert_post() via their own hooks.
		if ( get_option( 'tblid_version' ) !== TBLID_VERSION ) {
			try {
				TBLID_Settings::ensure_account_page();
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'TBLID: ensure_account_page() failed, will retry next admin load: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG.
				}
				return;
			}
			update_option( 'tblid_version', TBLID_VERSION );
		}
	}
);

add_action( 'tblid_cleanup', array( 'TBLID_Sessions', 'delete_expired' ) );

/**
 * Host name of this site as used in the signed messages. The app always signs
 * the host from the scanned URL, so a QR code of another site produces an
 * invalid signature here.
 *
 * @return string
 */
function tblid_host() {
	return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/**
 * Base URL of the REST endpoints, e.g. https://example.com/wp-json/tblid/v2/
 *
 * @return string
 */
function tblid_rest_base() {
	return rest_url( 'tblid/v2/' );
}
