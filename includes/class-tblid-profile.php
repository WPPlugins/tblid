<?php
/**
 * TBLID section on the wp-admin profile page.
 *
 * @package tblid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "TBLID" section on the profile page: link a phone and remove linked phones.
 */
class TBLID_Profile {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'show_user_profile', array( __CLASS__, 'section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'section' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Admin assets, only on the profile screens.
	 *
	 * @param string $hook Admin page.
	 */
	public static function enqueue( $hook ) {
		if ( 'profile.php' !== $hook && 'user-edit.php' !== $hook ) {
			return;
		}
		self::enqueue_assets();
	}

	/**
	 * Assets for linking/unlinking; also used by the account page ([tblid_account]).
	 */
	public static function enqueue_assets() {
		wp_enqueue_style( 'tblid', TBLID_URL . 'assets/css/tblid.css', array(), TBLID_VERSION );
		wp_enqueue_script( 'tblid-qrcode', TBLID_URL . 'assets/js/qrcode.js', array(), '1.0.0', true );
		wp_enqueue_script( 'tblid-profile', TBLID_URL . 'assets/js/tblid-profile.js', array( 'tblid-qrcode' ), TBLID_VERSION, true );
		wp_localize_script(
			'tblid-profile',
			'tblidProfile',
			array(
				'base'  => tblid_rest_base(),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'texts' => array(
					'scan'     => __( 'Scan this code with the TBLID app (valid for 10 minutes).', 'tblid' ),
					'done'     => __( 'Linked:', 'tblid' ),
					'expired'  => __( 'Code expired, click link again.', 'tblid' ),
					'confirm'  => __( 'Unlink this phone?', 'tblid' ),
					'error'    => __( 'Something went wrong:', 'tblid' ),
					'password' => __( 'Password', 'tblid' ),
					'go'       => __( 'Continue', 'tblid' ),
					'reauth'   => __( 'For your security: enter your password to link a phone.', 'tblid' ),
				),
			)
		);
	}

	/**
	 * Profile section.
	 *
	 * @param WP_User $user User being edited.
	 */
	public static function section( $user ) {
		$own   = get_current_user_id() === (int) $user->ID;
		$creds = TBLID_Credentials::for_user( $user->ID );
		$fmt   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<h2 id="tblid">TBLID</h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><?php esc_html_e( 'Linked phones', 'tblid' ); ?></th>
				<td>
					<?php if ( ! $creds ) : ?>
						<p class="description"><?php esc_html_e( 'No phone linked yet.', 'tblid' ); ?></p>
					<?php else : ?>
						<table class="widefat striped tblid-creds" style="max-width:640px">
							<thead><tr>
								<th><?php esc_html_e( 'Name', 'tblid' ); ?></th>
								<th><?php esc_html_e( 'Linked', 'tblid' ); ?></th>
								<th><?php esc_html_e( 'Last used', 'tblid' ); ?></th>
								<th></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $creds as $c ) : ?>
								<tr>
									<td><?php echo esc_html( $c['name'] ); ?></td>
									<td><?php echo esc_html( wp_date( $fmt, $c['created'] ) ); ?></td>
									<td><?php echo $c['last_used'] ? esc_html( wp_date( $fmt, $c['last_used'] ) ) : '&ndash;'; ?></td>
									<td><button type="button" class="button-link button-link-delete tblid-delete"
										data-cred="<?php echo esc_attr( $c['id'] ); ?>"
										data-user="<?php echo (int) $user->ID; ?>"><?php esc_html_e( 'Unlink', 'tblid' ); ?></button></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</td>
			</tr>
			<?php if ( $own ) : ?>
			<tr>
				<th><?php esc_html_e( 'Link a phone', 'tblid' ); ?></th>
				<td>
					<button type="button" class="button tblid-enroll"><?php esc_html_e( 'Link a phone', 'tblid' ); ?></button>
					<div class="tblid-enroll-box" hidden>
						<div class="tblid-qr"></div>
						<p><a class="tblid-open button button-primary" hidden><?php esc_html_e( 'On this phone? Open in the TBLID app', 'tblid' ); ?></a></p>
						<p class="tblid-msg description"></p>
					</div>
				</td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
	}
}
