<?php
/**
 * Account page on the website.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Account page on the website itself ([tblid_account]): log in (QR or
 * password), sign up as a new customer and link/unlink phones, without
 * customers ever seeing wp-admin.
 */
class TBLID_Account {

	const MIN_FORM_SECONDS = 3;   // Filled in faster = bot.

	/**
	 * Errors of the sign-up form in this request.
	 *
	 * @var WP_Error|null
	 */
	private static $errors = null;

	/**
	 * Hook in.
	 */
	public static function init() {
		add_shortcode( 'tblid_account', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_register' ) );
		add_action( 'wp_login_failed', array( __CLASS__, 'login_failed' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 20, 3 );
		add_action( 'admin_init', array( __CLASS__, 'keep_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar' ) );
	}

	/* ---------------------------------------------------- redirects */

	/**
	 * Customers never go to wp-admin after login.
	 *
	 * @param string           $redirect_to Redirect.
	 * @param string           $requested   Requested redirect.
	 * @param WP_User|WP_Error $user        User.
	 * @return string
	 */
	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof WP_User && TBLID_Settings::is_customer( $user ) && TBLID_Settings::get( 'keep_out_admin' ) ) {
			if ( ! $requested || false !== strpos( $requested, '/wp-admin' ) ) {
				return TBLID_Settings::account_url();
			}
		}
		return $redirect_to;
	}

	/**
	 * Redirect customers away from wp-admin.
	 */
	public static function keep_out_of_admin() {
		if ( wp_doing_ajax() || wp_doing_cron() || ! TBLID_Settings::get( 'keep_out_admin' ) ) {
			return;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'admin-post.php' === $GLOBALS['pagenow'] ) {
			return;
		}
		if ( TBLID_Settings::is_customer( wp_get_current_user() ) ) {
			wp_safe_redirect( TBLID_Settings::account_url() );
			exit;
		}
	}

	/**
	 * No admin bar for customers.
	 *
	 * @param bool $show Show admin bar.
	 * @return bool
	 */
	public static function admin_bar( $show ) {
		if ( TBLID_Settings::get( 'keep_out_admin' ) && TBLID_Settings::is_customer( wp_get_current_user() ) ) {
			return false;
		}
		return $show;
	}

	/**
	 * Failed password login from the account page: back to the website instead of wp-login.php.
	 */
	public static function login_failed() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only a marker field, wp-login.php handles the login itself.
		if ( empty( $_POST['tblid_front'] ) ) {
			return;
		}
		wp_safe_redirect( add_query_arg( 'login', 'failed', TBLID_Settings::account_url() ) );
		exit;
	}

	/* ---------------------------------------------------- sign-up */

	/**
	 * Signature of the anti-bot fields.
	 *
	 * @param int    $ts     Form time.
	 * @param string $answer Sum answer.
	 * @return string
	 */
	private static function form_secret( $ts, $answer ) {
		return wp_hash( 'tblid_register|' . $ts . '|' . $answer );
	}

	/**
	 * Process the sign-up form.
	 */
	public static function handle_register() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['tblid_register'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked below.
			return;
		}
		$err          = new WP_Error();
		self::$errors = $err;

		if ( ! TBLID_Settings::get( 'allow_register' ) || is_user_logged_in() ) {
			$err->add( 'closed', __( 'Signing up is not possible at the moment.', 'tblid' ) );
			return;
		}
		if ( ! isset( $_POST['_tblid_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_tblid_nonce'] ) ), 'tblid_register' ) ) {
			$err->add( 'nonce', __( 'The form has expired, please try again.', 'tblid' ) );
			return;
		}

		// Anti-bot: honeypot, minimum time to fill in and a simple sum.
		$ts     = isset( $_POST['tblid_ts'] ) ? absint( $_POST['tblid_ts'] ) : 0;
		$answer = isset( $_POST['tblid_sum'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['tblid_sum'] ) ) ) : '';
		$sig    = isset( $_POST['tblid_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['tblid_sig'] ) ) : '';
		if ( ! empty( $_POST['tblid_website'] ) || time() - $ts < self::MIN_FORM_SECONDS || time() - $ts > DAY_IN_SECONDS
			|| ! hash_equals( self::form_secret( $ts, $answer ), $sig ) ) {
			$err->add( 'bot', __( 'The answer to the sum is not correct, please try again.', 'tblid' ) );
			return;
		}

		$login = isset( $_POST['user_login'] ) ? sanitize_user( wp_unslash( $_POST['user_login'] ), true ) : '';
		$email = isset( $_POST['user_email'] ) ? sanitize_email( wp_unslash( $_POST['user_email'] ) ) : '';
		$name  = isset( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
		$pass  = isset( $_POST['user_pass'] ) ? (string) wp_unslash( $_POST['user_pass'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.
		$pass2 = isset( $_POST['user_pass2'] ) ? (string) wp_unslash( $_POST['user_pass2'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are not sanitized.

		if ( strlen( $login ) < 3 || ! validate_username( $login ) ) {
			$err->add( 'login', __( 'Choose a username of at least 3 characters (letters, digits, - _ . @).', 'tblid' ) );
		} elseif ( username_exists( $login ) ) {
			$err->add( 'login', __( 'This username is already taken.', 'tblid' ) );
		}
		if ( ! is_email( $email ) ) {
			$err->add( 'email', __( 'Please enter a valid email address.', 'tblid' ) );
		} elseif ( email_exists( $email ) ) {
			$err->add( 'email', __( 'There already is an account with this email address. Forgot your password?', 'tblid' ) );
		}
		if ( strlen( $pass ) < 10 ) {
			$err->add( 'pass', __( 'Choose a password of at least 10 characters.', 'tblid' ) );
		} elseif ( $pass !== $pass2 ) {
			$err->add( 'pass', __( 'The passwords do not match.', 'tblid' ) );
		}
		if ( $err->has_errors() ) {
			return;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => $pass,
				'display_name' => '' !== $name ? $name : $login,
				'first_name'   => $name,
				'role'         => get_option( 'default_role', 'subscriber' ),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			$err->add( 'insert', $user_id->get_error_message() );
			return;
		}
		if ( TBLID_Settings::get( 'notify_admin' ) ) {
			wp_new_user_notification( $user_id, null, 'admin' );
		}

		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, false, is_ssl() );
		do_action( 'wp_login', $login, get_userdata( $user_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core hook.
		wp_safe_redirect( add_query_arg( 'welcome', '1', TBLID_Settings::account_url() ) );
		exit;
	}

	/* ---------------------------------------------------- output */

	/**
	 * Shortcode [tblid_account].
	 *
	 * @return string
	 */
	public static function shortcode() {
		wp_enqueue_style( 'tblid', TBLID_URL . 'assets/css/tblid.css', array(), TBLID_VERSION );
		return is_user_logged_in() ? self::render_account() : self::render_guest();
	}

	/**
	 * Notice box.
	 *
	 * @param string $text HTML.
	 * @param string $type info|success|error.
	 * @return string
	 */
	private static function notice( $text, $type = 'info' ) {
		return '<div class="tblid-notice tblid-notice-' . esc_attr( $type ) . '">' . wp_kses_post( $text ) . '</div>';
	}

	/**
	 * Not logged in: login options and sign-up.
	 *
	 * @return string
	 */
	private static function render_guest() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$url      = TBLID_Settings::account_url();
		$register = TBLID_Settings::get( 'allow_register' );
		$show_reg = $register && ( isset( $_GET['signup'] ) || self::$errors );
		$out      = '<div class="tblid-account">';

		if ( isset( $_GET['login'] ) ) {
			$out .= self::notice( __( 'Login failed: username or password is not correct.', 'tblid' ), 'error' );
		}
		// phpcs:enable

		if ( $show_reg ) {
			$out .= self::render_register_form();
			$out .= '<p class="tblid-switch">' . esc_html__( 'Already have an account?', 'tblid' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Log in', 'tblid' ) . '</a></p>';
			return $out . '</div>';
		}

		TBLID_Login::enqueue();
		// Marks the password login as "from the website", see login_failed().
		$hidden = function () {
			return '<input type="hidden" name="tblid_front" value="1">';
		};
		add_filter( 'login_form_middle', $hidden );
		$out .= '<div class="tblid-cols">';
		$out .= '<section class="tblid-col"><h3>' . esc_html__( 'Log in with your phone', 'tblid' ) . '</h3>'
			. TBLID_Login::box( $url ) . '</section>';
		$out .= '<section class="tblid-col"><h3>' . esc_html__( 'Log in with password', 'tblid' ) . '</h3>'
			. wp_login_form(
				array(
					'echo'           => false,
					'redirect'       => $url,
					'form_id'        => 'tblid-loginform',
					'label_username' => __( 'Username or email address', 'tblid' ),
					'label_password' => __( 'Password', 'tblid' ),
					'label_remember' => __( 'Remember me', 'tblid' ),
					'label_log_in'   => __( 'Log in', 'tblid' ),
				)
			)
			. '<p class="tblid-lost"><a href="' . esc_url( wp_lostpassword_url( $url ) ) . '">' . esc_html__( 'Forgot your password?', 'tblid' ) . '</a></p>'
			. '</section>';
		$out .= '</div>';
		remove_filter( 'login_form_middle', $hidden );

		if ( $register ) {
			$out .= '<p class="tblid-switch">' . esc_html__( 'New here?', 'tblid' ) . ' <a class="tblid-button" href="' . esc_url( add_query_arg( 'signup', '1', $url ) ) . '">' . esc_html__( 'Create an account', 'tblid' ) . '</a></p>';
		}
		return $out . '</div>';
	}

	/**
	 * Sign-up form.
	 *
	 * @return string
	 */
	private static function render_register_form() {
		$a   = wp_rand( 2, 9 );
		$b   = wp_rand( 1, 9 );
		$ts  = time();
		$sig = self::form_secret( $ts, (string) ( $a + $b ) );
		$v   = function ( $k ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- refill after a failed submit.
			return isset( $_POST[ $k ] ) ? esc_attr( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
		};

		$out = '<h3>' . esc_html__( 'Create an account', 'tblid' ) . '</h3>';
		if ( self::$errors && self::$errors->has_errors() ) {
			$out .= self::notice( '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', self::$errors->get_error_messages() ) ) . '</li></ul>', 'error' );
		}
		$out .= '<p>' . esc_html__( 'After creating your account you link your phone right away; from then on you log in with your fingerprint.', 'tblid' ) . '</p>';
		$out .= '<form method="post" class="tblid-form" action="' . esc_url( add_query_arg( 'signup', '1', TBLID_Settings::account_url() ) ) . '">'
			. wp_nonce_field( 'tblid_register', '_tblid_nonce', true, false )
			. '<input type="hidden" name="tblid_register" value="1">'
			. '<input type="hidden" name="tblid_ts" value="' . (int) $ts . '">'
			. '<input type="hidden" name="tblid_sig" value="' . esc_attr( $sig ) . '">'
			. '<p class="tblid-hp" aria-hidden="true"><label>Website <input type="text" name="tblid_website" tabindex="-1" autocomplete="off"></label></p>'
			. '<p><label for="tblid_name">' . esc_html__( 'Name', 'tblid' ) . '</label><input type="text" id="tblid_name" name="display_name" value="' . $v( 'display_name' ) . '" autocomplete="name"></p>'
			. '<p><label for="tblid_login">' . esc_html__( 'Username', 'tblid' ) . ' *</label><input type="text" id="tblid_login" name="user_login" value="' . $v( 'user_login' ) . '" required minlength="3" autocomplete="username"></p>'
			. '<p><label for="tblid_email">' . esc_html__( 'Email address', 'tblid' ) . ' *</label><input type="email" id="tblid_email" name="user_email" value="' . $v( 'user_email' ) . '" required autocomplete="email"></p>'
			. '<p><label for="tblid_pass">' . esc_html__( 'Password (at least 10 characters)', 'tblid' ) . ' *</label><input type="password" id="tblid_pass" name="user_pass" required minlength="10" autocomplete="new-password"></p>'
			. '<p><label for="tblid_pass2">' . esc_html__( 'Repeat password', 'tblid' ) . ' *</label><input type="password" id="tblid_pass2" name="user_pass2" required minlength="10" autocomplete="new-password"></p>'
			/* translators: 1: number, 2: number */
			. '<p><label for="tblid_sum">' . esc_html( sprintf( __( 'What is %1$d + %2$d?', 'tblid' ), $a, $b ) ) . ' *</label><input type="text" id="tblid_sum" name="tblid_sum" required inputmode="numeric" autocomplete="off"></p>'
			. '<p><button type="submit" class="tblid-button">' . esc_html__( 'Create account', 'tblid' ) . '</button></p>'
			. '</form>';
		return $out;
	}

	/**
	 * Logged in: phones and linking.
	 *
	 * @return string
	 */
	private static function render_account() {
		$user  = wp_get_current_user();
		$creds = TBLID_Credentials::for_user( $user->ID );
		$fmt   = get_option( 'date_format' );
		TBLID_Profile::enqueue_assets();

		$out = '<div class="tblid-account">';
		if ( isset( $_GET['welcome'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			/* translators: %s: display name */
			$out .= self::notice( esc_html( sprintf( __( 'Welcome %s, your account has been created! Now link your phone, from then on you log in with your fingerprint.', 'tblid' ), $user->display_name ) ), 'success' );
		}
		/* translators: %s: display name */
		$out .= '<p>' . sprintf( esc_html__( 'Logged in as %s.', 'tblid' ), '<strong>' . esc_html( $user->display_name ) . '</strong>' )
			. ' <a href="' . esc_url( wp_logout_url( TBLID_Settings::account_url() ) ) . '">' . esc_html__( 'Log out', 'tblid' ) . '</a></p>';

		$out .= '<h3>' . esc_html__( 'My phones', 'tblid' ) . '</h3>';
		if ( $creds ) {
			$out .= '<table class="tblid-creds"><thead><tr><th>' . esc_html__( 'Phone', 'tblid' ) . '</th><th>' . esc_html__( 'Linked', 'tblid' ) . '</th><th>' . esc_html__( 'Last used', 'tblid' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $creds as $c ) {
				$out .= '<tr><td>' . esc_html( $c['name'] ) . '</td>'
					. '<td>' . esc_html( wp_date( $fmt, $c['created'] ) ) . '</td>'
					. '<td>' . ( $c['last_used'] ? esc_html( wp_date( $fmt, $c['last_used'] ) ) : '&ndash;' ) . '</td>'
					. '<td><button type="button" class="tblid-delete tblid-link" data-cred="' . esc_attr( $c['id'] ) . '" data-user="' . (int) $user->ID . '">' . esc_html__( 'Unlink', 'tblid' ) . '</button></td></tr>';
			}
			$out .= '</tbody></table>';
		} else {
			$out .= '<p>' . esc_html__( 'You have not linked a phone yet.', 'tblid' ) . '</p>';
		}

		$app  = '<a href="' . esc_url( TBLID_Settings::app_url() ) . '">' . esc_html__( 'TBLID app', 'tblid' ) . '</a>';
		$out .= '<div class="tblid-enroll-wrap' . ( $creds ? '' : ' tblid-highlight' ) . '">'
			. '<h3>' . esc_html( $creds ? __( 'Link another phone', 'tblid' ) : __( 'Link your phone', 'tblid' ) ) . '</h3>'
			/* translators: %s: link to the app */
			. '<ol><li>' . sprintf( esc_html__( 'Install the %s on your phone.', 'tblid' ), $app ) . '</li>'
			. '<li>' . esc_html__( 'Click "Link my phone" and scan the code with the app (or tap "Open in the TBLID app" if you are on your phone).', 'tblid' ) . '</li>'
			. '<li>' . esc_html__( 'Confirm with your fingerprint. Done!', 'tblid' ) . '</li></ol>'
			. '<button type="button" class="tblid-enroll tblid-button">' . esc_html__( 'Link my phone', 'tblid' ) . '</button>'
			. '<div class="tblid-enroll-box" hidden><div class="tblid-qr"></div>'
			. '<p><a class="tblid-open tblid-button" hidden>' . esc_html__( 'On this phone? Open in the TBLID app', 'tblid' ) . '</a></p>'
			. '<p class="tblid-msg"></p></div>'
			. '</div>';

		if ( user_can( $user, 'edit_posts' ) ) {
			$out .= '<p><a href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Go to the dashboard', 'tblid' ) . '</a></p>';
		}
		return $out . '</div>';
	}
}
