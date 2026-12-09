<?php
namespace SG_Security\Password_Service;

use \WP_Session_Tokens;

/**
 * Class that manages password reset services.
 */
class Password_Service {
	/**
	 * Session tokens issued by auth cookies in the current request, keyed by user ID.
	 *
	 * @var array
	 */
	private $login_session_tokens = array();

	/**
	 * Update user meta, so users are forced to change their passwords upon next login.
	 *
	 * @since  1.0.0
	 */
	public function invalidate_passwords() {
		// Get all users.
		$users = get_users( array( 'fields' => array( 'ID' ) ) );

		// Loop and update the user meta.
		foreach ( $users as $user ) {
			update_user_meta( $user->ID, 'sg_security_force_password_reset', 1 );
		}
	}

	/**
	 * Remember the session token of an auth cookie issued in this request.
	 *
	 * @since 1.7.1
	 *
	 * @param string $cookie     The auth cookie value.
	 * @param int    $expire     The login grace period expiration timestamp.
	 * @param int    $expiration The cookie expiration timestamp.
	 * @param int    $user_id    The user ID.
	 * @param string $scheme     The authentication scheme.
	 * @param string $token      The session token (passed since WP 4.9).
	 */
	public function capture_login_session_token( $cookie, $expire, $expiration, $user_id, $scheme, $token = '' ) {
		// Parse the cookie too: older WP versions do not pass $token and the cookie may be filtered.
		$cookie_data = wp_parse_auth_cookie( $cookie, $scheme );

		foreach ( array( $token, empty( $cookie_data['token'] ) ? '' : $cookie_data['token'] ) as $session_token ) {
			if ( ! empty( $session_token ) ) {
				$this->login_session_tokens[ (int) $user_id ][ $session_token ] = true;
			}
		}
	}

	/**
	 * Check if the user has changed his password after a force reset.
	 *
	 * @since  1.0.0
	 *
	 * @param string      $username The username - either email or username.
	 * @param object|null $user     The authenticated user object.
	 */
	public function force_password_reset( $username, $user = null ) {
		if ( ! ( $user instanceof \WP_User ) ) {
			// Try to get the user by username.
			$user = get_user_by( 'login', $username );

			// If not, try getting the user by email.
			if ( false === $user ) {
				$user = get_user_by( 'email', $username );
			}
		}

		// Bail if we have no match.
		if ( false === $user ) {
			return $username;
		}

		// Get the current user if the user param is empty.
		if ( empty( $user ) ) {
			$user = wp_get_current_user();
		}

		// Bail if there is no user.
		if ( empty( $user->ID ) ) {
			return;
		}

		$login_session_tokens = isset( $this->login_session_tokens[ $user->ID ] ) ? array_keys( $this->login_session_tokens[ $user->ID ] ) : array();
		unset( $this->login_session_tokens[ $user->ID ] );

		// Bail if the user has changed the password.
		if ( 1 !== (int) get_user_meta( $user->ID, 'sg_security_force_password_reset', true ) ) {
			return;
		}

		// Revoke only the sessions created by this login, so other devices stay logged in.
		$session_manager = WP_Session_Tokens::get_instance( $user->ID );

		if ( empty( $login_session_tokens ) ) {
			// Fail closed if the token was not captured (e.g. wp_set_auth_cookie() is overridden).
			$session_manager->destroy_all();
		}

		foreach ( $login_session_tokens as $session_token ) {
			$session_manager->destroy( $session_token );
		}

		// Remove the auth cookie.
		wp_clear_auth_cookie();

		// Retirect to the reset url.
		wp_redirect( self::get_redirect_url( $user ) );
		exit;
	}

	/**
	 * Get the reset password url.
	 *
	 * @since  1.0.0
	 *
	 * @param  object $user WP_User obejct.
	 *
	 * @return string       The reset password url.
	 */
	public static function get_redirect_url( $user ) {

		$key = get_password_reset_key( $user );

		if ( is_wp_error( $key ) ) {
			// Redirect to the reset URL, if they key could not be generated.
			return site_url( 'wp-login.php?action=rp&sgsrp=1' );
		}

		return sprintf(
			site_url( 'wp-login.php?action=rp&key=%s&login=%s&sgsrp=1' ),
			$key,
			rawurlencode( $user->user_login )
		);
	}

	/**
	 * Redirect to password reset page.
	 *
	 * @since  1.0.0
	 */
	public function password_reset_redirect() {
		$user = wp_get_current_user();

		// Bail if there is no user.
		if ( empty( $user->ID ) ) {
			return;
		}

		// Bail if the user has changed the password.
		if ( 1 !== (int) get_user_meta( $user->ID, 'sg_security_force_password_reset', true ) ) { // phpcs:ignore
			return;
		}

		// Retirect to the reset url.
		wp_redirect( site_url( 'wp-login.php?action=rp&sgsrp=1' ) );
		exit;
	}

	/**
	 * Add a hidden field to the password reset form.
	 *
	 * @since 1.1.0
	 */
	public function hidden_login_field() {
		// Add the field only if you are on the password reset page forced by the plugin.
		if (
			isset( $_GET['sgsrp'] ) || // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			isset( $_POST['sgsrp_field'] ) // phpcs:ignore
		) {
			echo '<input type="hidden" value="1" id="sgsrp_field" name="sgsrp_field"/>';
		}
	}

	/**
	 * Validate the password.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_Error $errors WP_Errors object.
	 * @param WP_User  $user   WP_User object.
	 */
	public function validate_password( $errors, $user ) {
		// Bail if we are not on the forced password reset form.
		if ( ! isset( $_POST['sgsrp_field'] ) ) { // phpcs:ignore
			return;
		}

		// Return error if the entered password matches the previously used one.
		if (
			isset( $_POST['pass1'] ) && // phpcs:ignore
			wp_check_password( $_POST['pass1'], $user->user_pass ) // phpcs:ignore
		) {
			$errors->add( 'error', 'You can not use your old password.', '' );
		}
	}

	/**
	 * Remove the password reset meta.
	 *
	 * @since  1.0.0
	 *
	 * @param  object $user The user object.
	 */
	public function remove_password_reset_meta( $user ) {
		update_user_meta( $user->ID, 'sg_security_force_password_reset', 0 ); // phpcs:ignore
	}

	/**
	 * Add custom reset password message.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message The custom login message.
	 */
	public function add_custom_login_message( $message ) {
		// Bail if we don't force the password reset.
		if ( ! isset( $_GET['sgsrp'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $message;
		}

		// Return the custom message.
		return '<p class="message reset-pass">' . esc_html__( 'The administrator of this site has requested that you change your password. Enter your new password below or generate one.', 'sg-security' ) . '</p>';
	}
}
