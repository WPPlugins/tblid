<?php
/**
 * Settings and admin page.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings (option "tblid_settings") and the admin page in wp-admin:
 * tab Settings + tab Linked phones (who linked which phone).
 */
class TBLID_Settings {

	const OPTION  = 'tblid_settings';
	const SLUG    = 'tblid';
	const APP_URL = 'https://play.google.com/store/apps/details?id=nl.tblid.app';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'account_page'   => 0,    // Page with [tblid_account].
			'app_url'        => '',   // Where to download the app; empty = Google Play.
			'allow_register' => 1,    // New customers may sign up themselves.
			'keep_out_admin' => 1,    // Users without edit_posts: no wp-admin, no admin bar.
			'qr_on_wp_login' => 1,    // QR code on wp-login.php as well.
			'notify_admin'   => 1,    // Mail the admin about new sign-ups.
		);
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Setting.
	 * @return mixed
	 */
	public static function get( $key ) {
		$opts = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		return $opts[ $key ] ?? null;
	}

	/**
	 * Admin menu icon: the TBLID fingerprint mark as a monochrome SVG (WordPress recolours it).
	 *
	 * @return string Data URI, or a dashicon when the file is missing.
	 */
	public static function menu_icon() {
		$file = TBLID_DIR . 'assets/img/menu-icon.svg';
		if ( ! is_readable( $file ) ) {
			return 'dashicons-smartphone';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		return 'data:image/svg+xml;base64,' . base64_encode( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required format for menu icons.
	}

	/**
	 * ID of the translation of a post in the current language (Polylang, WPML).
	 * Returns the original ID on single-language sites or when there is no translation.
	 *
	 * @param int $id Post ID.
	 * @return int
	 */
	public static function translated_id( $id ) {
		$id = (int) $id;
		if ( function_exists( 'pll_get_post' ) ) {
			$translated = (int) pll_get_post( $id );
		} elseif ( function_exists( 'wpml_object_id_filter' ) ) {
			$translated = (int) wpml_object_id_filter( $id, get_post_type( $id ), true );
		} else {
			$translated = 0;
		}
		return $translated > 0 ? $translated : $id;
	}

	/**
	 * URL of the account page.
	 *
	 * @return string
	 */
	public static function account_url() {
		$id = (int) self::get( 'account_page' );
		// Multilingual sites (WPML, Polylang): use the account page in the current language.
		$id = $id ? self::translated_id( $id ) : 0;
		return $id && 'publish' === get_post_status( $id ) ? get_permalink( $id ) : home_url( '/' );
	}

	/**
	 * URL to download the app.
	 *
	 * @return string
	 */
	public static function app_url() {
		$url = (string) self::get( 'app_url' );
		if ( '' === $url ) {
			return self::APP_URL;
		}
		// A page on this site: link to its translation on multilingual sites (WPML, Polylang).
		$page = url_to_postid( $url );
		if ( $page ) {
			$translated = self::translated_id( $page );
			if ( $translated && $translated !== $page && 'publish' === get_post_status( $translated ) ) {
				$url = get_permalink( $translated );
			}
		}
		/**
		 * Filters the URL where visitors download the TBLID app.
		 *
		 * @param string $url Download URL.
		 */
		return (string) apply_filters( 'tblid_app_url', $url );
	}

	/**
	 * Customer = cannot edit posts; those stay on the website itself.
	 *
	 * @param WP_User|null $user User.
	 * @return bool
	 */
	public static function is_customer( $user ) {
		return $user && $user->exists() && ! user_can( $user, 'edit_posts' );
	}

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_tblid_revoke', array( __CLASS__, 'revoke' ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( TBLID_FILE ),
			function ( $links ) {
				array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'tblid' ) . '</a>' );
				return $links;
			}
		);
	}

	/**
	 * On install/update: create the account page if there is none yet.
	 */
	public static function ensure_account_page() {
		$opts = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		if ( $opts['account_page'] && get_post( $opts['account_page'] ) ) {
			return;
		}
		$existing             = get_page_by_path( 'tblid-account' );
		$opts['account_page'] = $existing ? $existing->ID : wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'My account', 'tblid' ),
				'post_name'    => 'tblid-account',
				'post_content' => '<!-- wp:shortcode -->[tblid_account]<!-- /wp:shortcode -->',
			)
		);
		update_option( self::OPTION, $opts );
	}

	/**
	 * Admin menu.
	 */
	public static function menu() {
		add_menu_page( 'TBLID', 'TBLID', 'manage_options', self::SLUG, array( __CLASS__, 'page' ), self::menu_icon(), 71 );
	}

	/**
	 * Register the setting.
	 */
	public static function register() {
		register_setting(
			self::SLUG,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $in Raw input.
	 * @return array
	 */
	public static function sanitize( $in ) {
		$in                  = is_array( $in ) ? $in : array();
		$out                 = self::defaults();
		$out['account_page'] = absint( $in['account_page'] ?? 0 );
		$out['app_url']      = esc_url_raw( trim( (string) ( $in['app_url'] ?? '' ) ), array( 'https' ) );
		foreach ( array( 'allow_register', 'keep_out_admin', 'qr_on_wp_login', 'notify_admin' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		return $out;
	}

	/**
	 * Admin page.
	 */
	public static function page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$tab = isset( $_GET['tab'] ) && 'users' === $_GET['tab'] ? 'users' : 'settings';
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'TBLID – Touch Biometric Login', 'tblid' ); ?></h1>
			<?php if ( isset( $_GET['revoked'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Phone unlinked.', 'tblid' ); ?></p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( $url ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'tblid' ); ?></a>
				<a href="<?php echo esc_url( $url . '&tab=users' ); ?>" class="nav-tab <?php echo 'users' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Linked phones', 'tblid' ); ?></a>
			</nav>
			<?php 'users' === $tab ? self::users_tab() : self::settings_tab(); ?>
		</div>
		<?php
		// phpcs:enable
	}

	/**
	 * Settings tab.
	 */
	private static function settings_tab() {
		$o    = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
		$name = self::OPTION;
		$box  = function ( $key, $label, $help = '' ) use ( $o, $name ) {
			printf(
				'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label><br>%5$s',
				esc_attr( $name ),
				esc_attr( $key ),
				checked( $o[ $key ], 1, false ),
				esc_html( $label ),
				$help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
			);
		};
		$roles = wp_roles()->role_names;
		$role  = get_option( 'default_role' );
		?>
		<form method="post" action="options.php">
			<?php settings_fields( self::SLUG ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="tblid_account_page"><?php esc_html_e( 'Account page', 'tblid' ); ?></label></th>
					<td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => esc_attr( $name . '[account_page]' ),
								'id'                => 'tblid_account_page',
								'selected'          => (int) $o['account_page'],
								'show_option_none'  => esc_html__( '— Select a page —', 'tblid' ),
								'option_none_value' => 0,
							)
						);
						?>
						<?php if ( $o['account_page'] ) : ?>
							<a href="<?php echo esc_url( get_permalink( $o['account_page'] ) ); ?>" target="_blank"><?php esc_html_e( 'View', 'tblid' ); ?></a>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Page with the [tblid_account] shortcode. Customers log in, sign up and link their phone here, within the design of your website.', 'tblid' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="tblid_app_url"><?php esc_html_e( 'App download link', 'tblid' ); ?></label></th>
					<td>
						<input type="url" class="regular-text" id="tblid_app_url" name="<?php echo esc_attr( $name ); ?>[app_url]" value="<?php echo esc_attr( $o['app_url'] ); ?>" placeholder="<?php echo esc_attr( self::APP_URL ); ?>">
						<p class="description"><?php esc_html_e( 'Where people go when they scan a TBLID code with a normal camera, and the "TBLID app" link on the account page. Leave empty for Google Play.', 'tblid' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Customers', 'tblid' ); ?></th>
					<td>
						<?php
						$box(
							'allow_register',
							__( 'New customers may sign up on the account page', 'tblid' ),
							/* translators: %s: role name */
							sprintf( __( 'New accounts get the role "%s" (Settings → General → New User Default Role).', 'tblid' ), translate_user_role( $roles[ $role ] ?? $role ) )
						);
						$box( 'notify_admin', __( 'Email the administrator about new sign-ups', 'tblid' ) );
						$box( 'keep_out_admin', __( 'Keep customers (users without editing rights) out of wp-admin: redirect them to the account page and hide the admin bar', 'tblid' ) );
						?>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Login page', 'tblid' ); ?></th>
					<td><?php $box( 'qr_on_wp_login', __( 'Also show the TBLID QR code on wp-login.php', 'tblid' ) ); ?></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<h2><?php esc_html_e( 'Shortcodes', 'tblid' ); ?></h2>
		<p><code>[tblid_account]</code> – <?php esc_html_e( 'log in, sign up and manage phones (account page)', 'tblid' ); ?><br>
		<code>[tblid]</code> – <?php esc_html_e( 'only the login QR code', 'tblid' ); ?></p>
		<?php
	}

	/**
	 * Linked phones tab.
	 */
	private static function users_tab() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$user_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( TBLID_Credentials::META_PREFIX ) . '%' ) );
		$fmt      = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		if ( ! $user_ids ) {
			echo '<p>' . esc_html__( 'Nobody has linked a phone yet.', 'tblid' ) . '</p>';
			return;
		}
		?>
		<p>
		<?php
		/* translators: %d: number of users */
		echo esc_html( sprintf( _n( '%d user with a linked phone.', '%d users with a linked phone.', count( $user_ids ), 'tblid' ), count( $user_ids ) ) );
		?>
		</p>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'User', 'tblid' ); ?></th>
				<th><?php esc_html_e( 'Email', 'tblid' ); ?></th>
				<th><?php esc_html_e( 'Phone', 'tblid' ); ?></th>
				<th><?php esc_html_e( 'Linked', 'tblid' ); ?></th>
				<th><?php esc_html_e( 'Last used', 'tblid' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $user_ids as $uid ) :
				$u = get_userdata( $uid );
				if ( ! $u ) {
					continue;
				}
				foreach ( TBLID_Credentials::for_user( $uid ) as $c ) :
					$revoke = wp_nonce_url( admin_url( 'admin-post.php?action=tblid_revoke&user=' . $uid . '&cred=' . $c['id'] ), 'tblid_revoke_' . $c['id'] );
					?>
					<tr>
						<td><a href="<?php echo esc_url( get_edit_user_link( $uid ) ); ?>"><?php echo esc_html( $u->user_login ); ?></a></td>
						<td><?php echo esc_html( $u->user_email ); ?></td>
						<td><?php echo esc_html( $c['name'] ); ?></td>
						<td><?php echo esc_html( wp_date( $fmt, $c['created'] ) ); ?></td>
						<td><?php echo $c['last_used'] ? esc_html( wp_date( $fmt, $c['last_used'] ) ) : '&ndash;'; ?></td>
						<td><a class="button-link-delete" href="<?php echo esc_url( $revoke ); ?>"
							onclick="return confirm('<?php echo esc_js( __( 'Unlink this phone?', 'tblid' ) ); ?>');"><?php esc_html_e( 'Unlink', 'tblid' ); ?></a></td>
					</tr>
					<?php
				endforeach;
			endforeach;
			?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Admin action: unlink a phone.
	 */
	public static function revoke() {
		$cred = isset( $_GET['cred'] ) ? sanitize_key( wp_unslash( $_GET['cred'] ) ) : '';
		$user = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tblid_revoke_' . $cred ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tblid' ) );
		}
		TBLID_Credentials::delete( $user, $cred );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=users&revoked=1' ) );
		exit;
	}
}
