<?php
/**
 * Linked phones.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Linked phones. Per phone (per account) an EC P-256 public key, stored as
 * user meta "tblid_cred_<id>". The private key lives in the Android Keystore
 * and can only be used after a fingerprint scan.
 */
class TBLID_Credentials {

	const META_PREFIX = 'tblid_cred_';
	const ENROLL_TTL  = 600;   // Link QR code is valid for 10 minutes.
	const REAUTH_TTL  = 600;   // Without password re-entry only within 10 minutes after logging in.
	const REAUTH_MAX  = 5;     // Wrong passwords per 15 minutes.

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'after_password_reset', array( __CLASS__, 'on_password_reset' ) );
	}

	/**
	 * Linking a phone gives lasting access, so it needs a fresh login or the
	 * password: a stolen session cookie alone is not enough.
	 *
	 * @param int    $user_id  User id.
	 * @param string $password Password (may be empty).
	 * @return true|WP_Error
	 */
	public static function reauth( $user_id, $password ) {
		$session = WP_Session_Tokens::get_instance( $user_id )->get( wp_get_session_token() );
		if ( '' === $password && $session && isset( $session['login'] ) && time() - (int) $session['login'] < self::REAUTH_TTL ) {
			return true;
		}
		if ( '' === $password ) {
			return new WP_Error( 'tblid_reauth', __( 'Enter your password to link a phone.', 'tblid' ), array( 'status' => 401 ) );
		}
		$key   = 'tblid_reauth_fail_' . $user_id;
		$fails = (int) get_transient( $key );
		if ( $fails >= self::REAUTH_MAX ) {
			return new WP_Error( 'tblid_reauth_locked', __( 'Too many wrong passwords, try again in 15 minutes.', 'tblid' ), array( 'status' => 429 ) );
		}
		$user = get_userdata( $user_id );
		if ( ! $user || ! wp_check_password( $password, $user->user_pass, $user_id ) ) {
			set_transient( $key, $fails + 1, 15 * MINUTE_IN_SECONDS );
			return new WP_Error( 'tblid_reauth', __( 'Wrong password.', 'tblid' ), array( 'status' => 401 ) );
		}
		delete_transient( $key );
		return true;
	}

	/**
	 * Email the user that a phone was linked.
	 *
	 * @param int    $user_id User id.
	 * @param string $device  Device name.
	 * @param string $ip      IP address of the phone.
	 */
	public static function notify_linked( $user_id, $device, $ip ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! $user->user_email || ! apply_filters( 'tblid_notify_linked', true, $user ) ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] A phone was linked to your account', 'tblid' ), $site );
		$body    = sprintf(
			/* translators: 1: display name, 2: device, 3: site URL, 4: date and time, 5: IP address, 6: account page URL */
			__( "Hi %1\$s,\n\nThe phone \"%2\$s\" was just linked to your account on %3\$s. With it, you can log in with a fingerprint.\n\nTime: %4\$s\nIP address: %5\$s\n\nNot you? Reset your password straight away (this unlinks all phones) and check your linked phones here:\n%6\$s\n", 'tblid' ),
			$user->display_name,
			$device,
			home_url( '/' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			$ip,
			TBLID_Settings::account_url()
		);
		wp_mail( $user->user_email, $subject, $body );
	}

	/**
	 * After a password reset (possibly because the account was taken over)
	 * all linked phones are unlinked.
	 *
	 * @param WP_User $user User.
	 */
	public static function on_password_reset( $user ) {
		if ( ! apply_filters( 'tblid_unlink_on_password_reset', true, $user ) ) {
			return;
		}
		foreach ( self::for_user( $user->ID ) as $c ) {
			self::delete( $user->ID, $c['id'] );
		}
	}

	/**
	 * Valid credential id?
	 *
	 * @param mixed $id Credential id.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return is_string( $id ) && preg_match( '/^[0-9a-f]{32}$/', $id );
	}

	/**
	 * Credentials of a user.
	 *
	 * @param int $user_id User id.
	 * @return array
	 */
	public static function for_user( $user_id ) {
		$creds = array();
		foreach ( get_user_meta( $user_id ) as $key => $values ) {
			if ( 0 === strpos( $key, self::META_PREFIX ) ) {
				$c = maybe_unserialize( $values[0] );
				if ( is_array( $c ) ) {
					$creds[] = $c;
				}
			}
		}
		usort(
			$creds,
			function ( $a, $b ) {
				return $a['created'] <=> $b['created'];
			}
		);
		return $creds;
	}

	/**
	 * Find a credential by id.
	 *
	 * @param string $id Credential id.
	 * @return array|null [user_id, credential]
	 */
	public static function find( $id ) {
		global $wpdb;
		if ( ! self::valid_id( $id ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT 1", self::META_PREFIX . $id ) );
		if ( ! $row ) {
			return null;
		}
		$c = maybe_unserialize( $row->meta_value );
		return is_array( $c ) ? array( (int) $row->user_id, $c ) : null;
	}

	/**
	 * Store a new credential.
	 *
	 * @param int    $user_id    User id.
	 * @param string $id         Credential id.
	 * @param string $pubkey_pem Public key (PEM).
	 * @param string $name       Device name.
	 */
	public static function add( $user_id, $id, $pubkey_pem, $name ) {
		update_user_meta(
			$user_id,
			self::META_PREFIX . $id,
			array(
				'id'        => $id,
				'pubkey'    => $pubkey_pem,
				'name'      => $name,
				'created'   => time(),
				'last_used' => 0,
			)
		);
	}

	/**
	 * Update "last used".
	 *
	 * @param int   $user_id User id.
	 * @param array $cred    Credential.
	 */
	public static function touch( $user_id, $cred ) {
		$cred['last_used'] = time();
		update_user_meta( $user_id, self::META_PREFIX . $cred['id'], $cred );
	}

	/**
	 * Remove a credential.
	 *
	 * @param int    $user_id User id.
	 * @param string $id      Credential id.
	 */
	public static function delete( $user_id, $id ) {
		if ( self::valid_id( $id ) ) {
			delete_user_meta( $user_id, self::META_PREFIX . $id );
		}
	}

	/**
	 * Convert a base64 SubjectPublicKeyInfo (as returned by Android's
	 * PublicKey.getEncoded()) to PEM; only EC P-256 keys are accepted.
	 *
	 * @param mixed $b64 Base64 DER.
	 * @return string|null
	 */
	public static function pubkey_to_pem( $b64 ) {
		$der = base64_decode( (string) $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! $der || strlen( $der ) > 1024 ) {
			return null;
		}
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$key = openssl_pkey_get_public( $pem );
		if ( ! $key ) {
			return null;
		}
		$details = openssl_pkey_get_details( $key );
		if ( OPENSSL_KEYTYPE_EC !== $details['type'] || 'prime256v1' !== ( $details['ec']['curve_name'] ?? '' ) ) {
			return null;
		}
		return $pem;
	}

	/**
	 * Verify an ECDSA-SHA256 signature (DER, base64).
	 *
	 * @param string $pubkey_pem Public key.
	 * @param string $message    Signed message.
	 * @param mixed  $sig_b64    Signature.
	 * @return bool
	 */
	public static function verify( $pubkey_pem, $message, $sig_b64 ) {
		$sig = base64_decode( (string) $sig_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! $sig ) {
			return false;
		}
		return 1 === openssl_verify( $message, $sig, $pubkey_pem, OPENSSL_ALGO_SHA256 );
	}

	/* --- Link tokens (QR code on the account/profile page) --- */

	/**
	 * Start linking a phone.
	 *
	 * @param int $user_id User id.
	 * @return string Token.
	 */
	public static function enroll_start( $user_id ) {
		$token = bin2hex( random_bytes( 24 ) );
		set_transient( 'tblid_enroll_' . hash( 'sha256', $token ), (int) $user_id, self::ENROLL_TTL );
		return $token;
	}

	/**
	 * Use a token (once).
	 *
	 * @param mixed $token Token.
	 * @return int User id or 0.
	 */
	public static function enroll_consume( $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[0-9a-f]{48}$/', $token ) ) {
			return 0;
		}
		$key     = 'tblid_enroll_' . hash( 'sha256', $token );
		$user_id = (int) get_transient( $key );
		if ( $user_id ) {
			delete_transient( $key );
		}
		return $user_id;
	}

	/**
	 * Remember that a token was used, for the polling page.
	 *
	 * @param string $token   Token.
	 * @param string $name    Device name.
	 * @param int    $user_id User the token belonged to.
	 */
	public static function enroll_mark_done( $token, $name, $user_id ) {
		set_transient(
			'tblid_enrolled_' . hash( 'sha256', $token ),
			array(
				'name' => $name,
				'user' => (int) $user_id,
			),
			self::ENROLL_TTL
		);
	}

	/**
	 * Has the token been used?
	 *
	 * @param mixed $token   Token.
	 * @param int   $user_id Asking user (only sees their own tokens).
	 * @return string|false Device name.
	 */
	public static function enroll_done( $token, $user_id ) {
		$done = get_transient( 'tblid_enrolled_' . hash( 'sha256', (string) $token ) );
		return is_array( $done ) && (int) $done['user'] === (int) $user_id ? $done['name'] : false;
	}
}
