<?php
/**
 * QR code login box.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * QR code on wp-login.php and via the [tblid] shortcode.
 */
class TBLID_Login {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'login_form', array( __CLASS__, 'login_form' ) );
		add_shortcode( 'tblid', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Scripts and styles for the login box.
	 */
	public static function enqueue() {
		wp_enqueue_style( 'tblid', TBLID_URL . 'assets/css/tblid.css', array(), TBLID_VERSION );
		wp_enqueue_script( 'tblid-qrcode', TBLID_URL . 'assets/js/qrcode.js', array(), '1.0.0', true );
		wp_enqueue_script( 'tblid-login', TBLID_URL . 'assets/js/tblid-login.js', array( 'tblid-qrcode' ), TBLID_VERSION, true );
		wp_localize_script(
			'tblid-login',
			'tblidLogin',
			array(
				'base'  => tblid_rest_base(),
				'texts' => array(
					'scan'    => __( 'Scan with the TBLID app and confirm with your fingerprint', 'tblid' ),
					'expired' => __( 'Code expired, creating a new one…', 'tblid' ),
					'denied'  => __( 'Login denied. Creating a new code…', 'tblid' ),
					'ok'      => __( 'Logged in, one moment…', 'tblid' ),
					'error'   => __( 'TBLID is temporarily unavailable.', 'tblid' ),
					'retry'   => __( 'Try again', 'tblid' ),
					'open'    => __( 'On this phone? Open in the TBLID app', 'tblid' ),
				),
			)
		);
	}

	/**
	 * HTML of the login box (filled by tblid-login.js).
	 *
	 * @param string $redirect_to Where to go after login.
	 * @return string
	 */
	public static function box( $redirect_to ) {
		return '<div class="tblid-login" data-redirect="' . esc_attr( $redirect_to ) . '">'
			. '<div class="tblid-qr" aria-label="' . esc_attr__( 'TBLID QR code', 'tblid' ) . '"></div>'
			. '<p class="tblid-msg"></p>'
			. '</div>';
	}

	/**
	 * QR code under the wp-login.php form.
	 */
	public static function login_form() {
		if ( ! TBLID_Settings::get( 'qr_on_wp_login' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only passed on as redirect target.
		$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		echo '<div class="tblid-or"><span>' . esc_html__( 'or log in with TBLID', 'tblid' ) . '</span></div>';
		echo self::box( $redirect ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box().
	}

	/**
	 * Shortcode [tblid redirect="..."].
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return '<p class="tblid-loggedin">' . sprintf(
				/* translators: %s: display name */
				esc_html__( 'You are logged in as %s.', 'tblid' ),
				esc_html( $user->display_name )
			) . ' <a href="' . esc_url( TBLID_Settings::account_url() ) . '">' . esc_html__( 'My account and phones', 'tblid' ) . '</a></p>';
		}
		$atts = shortcode_atts( array( 'redirect' => '' ), $atts, 'tblid' );
		self::enqueue();
		return self::box( $atts['redirect'] );
	}
}
