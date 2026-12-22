<?php
/**
 * Login sessions.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Login sessions: one row per QR code shown.
 *
 * - sid        random id, part of the QR code
 * - challenge  random, part of the QR code and signed by the app
 * - browser    sha256 of a secret that only lives in an HttpOnly cookie of the
 *              browser showing the QR code; only that browser can exchange the
 *              approved session for a WordPress login
 * - status     0 = pending, 1 = approved by the app, 2 = redeemed, 3 = denied
 */
class TBLID_Sessions {

	const DB_VERSION = '2.0';
	const TTL        = 120;   // Seconds a QR code is valid.
	const MAX_PER_IP = 30;    // Max. open sessions per IP (keeps the table from filling up).

	const PENDING  = 0;
	const APPROVED = 1;
	const USED     = 2;
	const DENIED   = 3;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'tblid_sessions2';
	}

	/**
	 * Create or upgrade the sessions table.
	 */
	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE $table (
			sid char(36) NOT NULL,
			challenge char(64) NOT NULL,
			browser char(64) NOT NULL,
			status tinyint NOT NULL DEFAULT 0,
			user_id bigint unsigned NULL,
			ip varchar(45) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			redirect_to text NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (sid),
			KEY expires_at (expires_at),
			KEY ip (ip)
		) $collate;"
		);

		// Table of plugin version 1 is no longer used.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tblid_sessions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( 'tblid_sessions_db_version' );

		update_option( 'tblid_db_version', self::DB_VERSION, false );
	}

	/**
	 * New session.
	 *
	 * @param string $ip          Client IP.
	 * @param string $user_agent  Client user agent.
	 * @param string $redirect_to Where to go after login.
	 * @return array|WP_Error [sid, challenge, browser_secret]
	 */
	public static function create( $ip, $user_agent, $redirect_to ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$open = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ip = %s AND status = %d AND expires_at > UTC_TIMESTAMP()', $table, $ip, self::PENDING ) );
		if ( $open >= self::MAX_PER_IP ) {
			return new WP_Error( 'tblid_too_many', __( 'Too many pending login attempts, please try again later.', 'tblid' ), array( 'status' => 429 ) );
		}

		$sid       = wp_generate_uuid4();
		$challenge = bin2hex( random_bytes( 32 ) );
		$secret    = bin2hex( random_bytes( 32 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$table,
			array(
				'sid'         => $sid,
				'challenge'   => $challenge,
				'browser'     => hash( 'sha256', $secret ),
				'status'      => self::PENDING,
				'ip'          => substr( $ip, 0, 45 ),
				'user_agent'  => substr( $user_agent, 0, 255 ),
				'redirect_to' => $redirect_to,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'  => gmdate( 'Y-m-d H:i:s', time() + self::TTL ),
			)
		);

		return array( $sid, $challenge, $secret );
	}

	/**
	 * Get a session (also expired ones).
	 *
	 * @param string $sid Session id.
	 * @return object|null
	 */
	public static function get( $sid ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT *, (expires_at < UTC_TIMESTAMP()) AS expired FROM %i WHERE sid = %s', $table, $sid ) );
		return $row ? $row : null;
	}

	/**
	 * Move a session from PENDING to APPROVED/DENIED. Atomic, so it can only happen once.
	 *
	 * @param string $sid       Session id.
	 * @param string $challenge Challenge from the QR code.
	 * @param int    $status    New status.
	 * @param int    $user_id   User that approved.
	 * @return bool
	 */
	public static function decide( $sid, $challenge, $status, $user_id = 0 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %d, user_id = %d WHERE sid = %s AND challenge = %s AND status = %d AND expires_at > UTC_TIMESTAMP()', $table, $status, (int) $user_id, $sid, $challenge, self::PENDING ) );
	}

	/**
	 * Redeem an approved session (once).
	 *
	 * @param string $sid            Session id.
	 * @param string $browser_secret Secret from the browser cookie.
	 * @return int User id or 0.
	 */
	public static function redeem( $sid, $browser_secret ) {
		global $wpdb;
		$table = self::table();
		$row   = self::get( $sid );
		if ( ! $row || self::APPROVED !== (int) $row->status ) {
			return 0;
		}
		if ( ! hash_equals( $row->browser, hash( 'sha256', $browser_secret ) ) ) {
			return 0;
		}
		// After approval the browser has another 60 s to redeem.
		if ( strtotime( $row->expires_at . ' UTC' ) + 60 < time() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %d WHERE sid = %s AND status = %d', $table, self::USED, $sid, self::APPROVED ) );
		return $ok ? (int) $row->user_id : 0;
	}

	/**
	 * Remove old sessions (hourly cron).
	 */
	public static function delete_expired() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE', $table ) );
	}
}
