<?php
/**
 * REST endpoints.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST endpoints, namespace tblid/v2.
 *
 * Browser:
 *   POST session            new QR session (sets an HttpOnly cookie with the browser secret)
 *   POST status             poll; logs in once the app has approved
 * App (the URLs are in the QR code; a GET on the same URL redirects to the app download):
 *   POST l   action=info    site/browser/IP of the login attempt, shown before the fingerprint
 *   POST l   action=approve signed approval "TBLID2-LOGIN|<host>|<sid>|<challenge>"
 *   POST l   action=deny    signed denial  "TBLID2-DENY|<host>|<sid>|<challenge>"
 *   POST e                  link a phone, signed "TBLID2-ENROLL|<host>|<token>"
 * Account/profile page (logged in, X-WP-Nonce):
 *   POST enroll-start, GET enroll-status, POST credential-delete
 */
class TBLID_Rest {

	const NS     = 'tblid/v2';
	const COOKIE = 'tblid_browser';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		$public = '__return_true';
		register_rest_route(
			self::NS,
			'session',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'session' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			self::NS,
			'status',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			self::NS,
			'l',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'download' ),
					'permission_callback' => $public,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'app_login' ),
					'permission_callback' => $public,
				),
			)
		);
		register_rest_route(
			self::NS,
			'e',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'download' ),
					'permission_callback' => $public,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'app_enroll' ),
					'permission_callback' => $public,
				),
			)
		);
		$logged_in = 'is_user_logged_in';
		register_rest_route(
			self::NS,
			'enroll-start',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'enroll_start' ),
				'permission_callback' => $logged_in,
			)
		);
		register_rest_route(
			self::NS,
			'enroll-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'enroll_status' ),
				'permission_callback' => $logged_in,
			)
		);
		register_rest_route(
			self::NS,
			'credential-delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'credential_delete' ),
				'permission_callback' => $logged_in,
			)
		);
	}

	/**
	 * Client IP.
	 *
	 * @return string
	 */
	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Client IP. Behind a reverse proxy that does not restore REMOTE_ADDR,
		 * return the real visitor IP here.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		return (string) apply_filters( 'tblid_client_ip', $ip );
	}

	/**
	 * Are the browser and the phone on the same network? Same IPv4 address, or
	 * same IPv6 /64. Null when this cannot be told (different IP versions,
	 * private/reserved addresses, e.g. a proxy in between).
	 *
	 * @param string $a Browser IP.
	 * @param string $b Phone IP.
	 * @return bool|null
	 */
	public static function same_network( $a, $b ) {
		$public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if ( ! filter_var( $a, FILTER_VALIDATE_IP, $public ) || ! filter_var( $b, FILTER_VALIDATE_IP, $public ) ) {
			return null;
		}
		$pa = inet_pton( $a );
		$pb = inet_pton( $b );
		if ( false === $pa || false === $pb || strlen( $pa ) !== strlen( $pb ) ) {
			return null;
		}
		return 4 === strlen( $pa ) ? $pa === $pb : substr( $pa, 0, 8 ) === substr( $pb, 0, 8 );
	}

	/**
	 * Run the normal WordPress login checks (the "authenticate" filter, without
	 * a password): plugins that block or lock out users, multisite spam flags, …
	 *
	 * @param WP_User $user User.
	 * @return true|WP_Error
	 */
	public static function may_log_in( $user ) {
		$res = apply_filters( 'authenticate', $user, $user->user_login, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! $res instanceof WP_User || (int) $res->ID !== (int) $user->ID ) {
			return new WP_Error( 'tblid_blocked', __( 'This account may not log in.', 'tblid' ) );
		}
		/**
		 * Last word on a TBLID login.
		 *
		 * @param true|WP_Error $allowed True or an error.
		 * @param WP_User       $user    User.
		 */
		return apply_filters( 'tblid_allow_login', true, $user );
	}

	/**
	 * Error response.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Cookie name for a session.
	 *
	 * @param string $sid Session id.
	 * @return string
	 */
	private static function cookie_name( $sid ) {
		return self::COOKIE . '_' . str_replace( '-', '', $sid );
	}

	/* ------------------------------------------------------------ browser */

	/**
	 * POST session.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function session( WP_REST_Request $req ) {
		$redirect = wp_validate_redirect( (string) $req->get_param( 'redirect_to' ), '' );
		$ua       = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		$res = TBLID_Sessions::create( self::client_ip(), $ua, $redirect );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		list( $sid, $challenge, $secret ) = $res;

		// One cookie per session, so several tabs do not get in each other's way.
		setcookie(
			self::cookie_name( $sid ),
			$secret,
			array(
				'expires'  => time() + TBLID_Sessions::TTL + 120,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Strict',
			)
		);

		$qr = add_query_arg(
			array(
				's' => $sid,
				'c' => $challenge,
			),
			tblid_rest_base() . 'l'
		);
		return rest_ensure_response(
			array(
				'sid'     => $sid,
				'qr'      => $qr,
				'expires' => TBLID_Sessions::TTL,
			)
		);
	}

	/**
	 * POST status.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function status( WP_REST_Request $req ) {
		$sid = (string) $req->get_param( 'sid' );
		if ( ! wp_is_uuid( $sid, 4 ) ) {
			return self::error( 'tblid_bad_sid', __( 'Invalid session.', 'tblid' ) );
		}
		$row = TBLID_Sessions::get( $sid );
		if ( ! $row ) {
			return rest_ensure_response( array( 'status' => 'expired' ) );
		}

		switch ( (int) $row->status ) {
			case TBLID_Sessions::APPROVED:
				$cookie  = self::cookie_name( $sid );
				$secret  = isset( $_COOKIE[ $cookie ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) : '';
				$user_id = TBLID_Sessions::redeem( $sid, $secret );
				$user    = $user_id ? get_userdata( $user_id ) : false;
				if ( ! $user || is_wp_error( self::may_log_in( $user ) ) ) {
					return rest_ensure_response( array( 'status' => 'denied' ) );
				}
				wp_set_auth_cookie( $user_id, false, is_ssl() );
				setcookie( $cookie, '', time() - 3600, '/' );
				do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.

				$redirect = $row->redirect_to ? $row->redirect_to : ( user_can( $user, 'edit_posts' ) ? admin_url() : home_url( '/' ) );
				$redirect = apply_filters( 'login_redirect', $redirect, $row->redirect_to, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
				return rest_ensure_response(
					array(
						'status'   => 'ok',
						'redirect' => $redirect,
					)
				);
			case TBLID_Sessions::DENIED:
			case TBLID_Sessions::USED:
				return rest_ensure_response( array( 'status' => 'denied' ) );
			default:
				return rest_ensure_response( array( 'status' => $row->expired ? 'expired' : 'pending' ) );
		}
	}

	/* ---------------------------------------------------------------- app */

	/**
	 * GET on a QR URL (scanned with a normal camera): send to the app download.
	 */
	public static function download() {
		wp_redirect( TBLID_Settings::app_url() ); // phpcs:ignore WordPress.Security.SafeRedirect -- configured by the admin, may be external.
		exit;
	}

	/**
	 * POST l.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function app_login( WP_REST_Request $req ) {
		$sid       = (string) $req->get_param( 's' );
		$challenge = (string) $req->get_param( 'c' );
		$action    = (string) $req->get_param( 'action' );

		if ( ! wp_is_uuid( $sid, 4 ) || ! preg_match( '/^[0-9a-f]{64}$/', $challenge ) ) {
			return self::error( 'tblid_bad_request', __( 'Invalid QR code.', 'tblid' ) );
		}
		$row = TBLID_Sessions::get( $sid );
		if ( ! $row || ! hash_equals( $row->challenge, $challenge ) ) {
			return self::error( 'tblid_unknown', __( 'Unknown or expired QR code.', 'tblid' ), 404 );
		}
		if ( $row->expired || TBLID_Sessions::PENDING !== (int) $row->status ) {
			return self::error( 'tblid_expired', __( 'This QR code has expired or was already used. Reload the login page.', 'tblid' ), 410 );
		}

		if ( 'info' === $action ) {
			return rest_ensure_response(
				array(
					'site'       => get_bloginfo( 'name' ),
					'host'       => tblid_host(),
					'ip'           => $row->ip,
					'phone_ip'     => self::client_ip(),
					'same_network' => self::same_network( $row->ip, self::client_ip() ),
					'user_agent'   => $row->user_agent,
					'expires_in' => max( 0, strtotime( $row->expires_at . ' UTC' ) - time() ),
				)
			);
		}

		$found = TBLID_Credentials::find( (string) $req->get_param( 'cred' ) );
		if ( ! $found ) {
			// Phone was unlinked (or never linked): the app should drop the account.
			return self::error( 'tblid_unknown_cred', __( 'This phone is not (or no longer) linked to an account on this site.', 'tblid' ), 403 );
		}
		list( $user_id, $cred ) = $found;

		$message = 'TBLID2-' . ( 'deny' === $action ? 'DENY' : 'LOGIN' ) . '|' . tblid_host() . '|' . $sid . '|' . $challenge;
		if ( ! TBLID_Credentials::verify( $cred['pubkey'], $message, $req->get_param( 'sig' ) ) ) {
			return self::error( 'tblid_bad_sig', __( 'Invalid signature.', 'tblid' ), 403 );
		}

		if ( 'deny' === $action ) {
			TBLID_Sessions::decide( $sid, $challenge, TBLID_Sessions::DENIED );
			return rest_ensure_response( array( 'result' => 'denied' ) );
		}
		if ( 'approve' !== $action ) {
			return self::error( 'tblid_bad_action', __( 'Unknown action.', 'tblid' ) );
		}
		$allowed = self::may_log_in( get_userdata( $user_id ) );
		if ( is_wp_error( $allowed ) ) {
			TBLID_Sessions::decide( $sid, $challenge, TBLID_Sessions::DENIED );
			return self::error( 'tblid_blocked', wp_strip_all_tags( $allowed->get_error_message() ), 403 );
		}
		if ( ! TBLID_Sessions::decide( $sid, $challenge, TBLID_Sessions::APPROVED, $user_id ) ) {
			return self::error( 'tblid_expired', __( 'This QR code has expired or was already used.', 'tblid' ), 410 );
		}
		TBLID_Credentials::touch( $user_id, $cred );
		$user = get_userdata( $user_id );
		return rest_ensure_response(
			array(
				'result'     => 'ok',
				'user_login' => $user->user_login,
			)
		);
	}

	/**
	 * POST e.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function app_enroll( WP_REST_Request $req ) {
		$token  = (string) $req->get_param( 't' );
		$cred   = (string) $req->get_param( 'cred' );
		$device = sanitize_text_field( (string) $req->get_param( 'device' ) );

		if ( ! TBLID_Credentials::valid_id( $cred ) ) {
			return self::error( 'tblid_bad_request', __( 'Invalid request.', 'tblid' ) );
		}
		$pem = TBLID_Credentials::pubkey_to_pem( $req->get_param( 'pubkey' ) );
		if ( ! $pem ) {
			return self::error( 'tblid_bad_key', __( 'Invalid key (only EC P-256 is supported).', 'tblid' ) );
		}
		// Check the signature first, only then use up the token.
		$message = 'TBLID2-ENROLL|' . tblid_host() . '|' . $token;
		if ( ! TBLID_Credentials::verify( $pem, $message, $req->get_param( 'sig' ) ) ) {
			return self::error( 'tblid_bad_sig', __( 'Invalid signature.', 'tblid' ), 403 );
		}
		if ( TBLID_Credentials::find( $cred ) ) {
			return self::error( 'tblid_dup', __( 'This key is already linked.', 'tblid' ), 409 );
		}
		$user_id = TBLID_Credentials::enroll_consume( $token );
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return self::error( 'tblid_expired', __( 'This link code has expired or was already used. Create a new one on your account page.', 'tblid' ), 410 );
		}

		$name = '' !== $device ? mb_substr( $device, 0, 60 ) : __( 'Phone', 'tblid' );
		TBLID_Credentials::add( $user_id, $cred, $pem, $name );
		TBLID_Credentials::enroll_mark_done( $token, $name, $user_id );
		TBLID_Credentials::notify_linked( $user_id, $name, self::client_ip() );

		$user = get_userdata( $user_id );
		return rest_ensure_response(
			array(
				'result'       => 'ok',
				'site'         => get_bloginfo( 'name' ),
				'host'         => tblid_host(),
				'user_login'   => $user->user_login,
				'display_name' => $user->display_name,
			)
		);
	}

	/* ------------------------------------------------- account / profile */

	/**
	 * User the request is about (self, or someone the current user may edit).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return int
	 */
	private static function target_user( WP_REST_Request $req ) {
		$user_id = (int) $req->get_param( 'user_id' );
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}
		if ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) ) {
			return 0;
		}
		return $user_id;
	}

	/**
	 * POST enroll-start.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function enroll_start( WP_REST_Request $req ) {
		$user_id = self::target_user( $req );
		// Only your own account: otherwise an admin could attach their phone to someone else's account.
		if ( ! $user_id || get_current_user_id() !== $user_id ) {
			return self::error( 'tblid_forbidden', __( 'You can only link your own account.', 'tblid' ), 403 );
		}
		$ok = TBLID_Credentials::reauth( $user_id, (string) $req->get_param( 'password' ) );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$token = TBLID_Credentials::enroll_start( $user_id );
		return rest_ensure_response(
			array(
				'token'   => $token,
				'qr'      => add_query_arg( 't', $token, tblid_rest_base() . 'e' ),
				'expires' => TBLID_Credentials::ENROLL_TTL,
			)
		);
	}

	/**
	 * GET enroll-status.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function enroll_status( WP_REST_Request $req ) {
		$name = TBLID_Credentials::enroll_done( $req->get_param( 'token' ), get_current_user_id() );
		return rest_ensure_response(
			array(
				'done' => (bool) $name,
				'name' => $name ? $name : '',
			)
		);
	}

	/**
	 * POST credential-delete.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function credential_delete( WP_REST_Request $req ) {
		$user_id = self::target_user( $req );
		if ( ! $user_id ) {
			return self::error( 'tblid_forbidden', __( 'Not allowed.', 'tblid' ), 403 );
		}
		TBLID_Credentials::delete( $user_id, (string) $req->get_param( 'cred' ) );
		return rest_ensure_response( array( 'result' => 'ok' ) );
	}
}
