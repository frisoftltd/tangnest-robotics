<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The parent changes their own phone number, password and email address on the
 * Profile screen (v0.18.1).
 *
 * Only a parent with a family who signed in with a password: whoever came
 * through an access link sees the forms but cannot use them, because a link can
 * be forwarded. The one exception (v0.19.1): a parent who never set a password
 * may create one through the link, once. A child's account is never changed here.
 *
 * The email address changes only when the link sent to the NEW address is
 * opened. What waits for that is one user meta on the parent: the new address, a
 * hash of the link's token, and when it ends. The password is never stored,
 * logged or written in an email.
 */
class TR_Profile {
	const FIELD      = 'tr_profile';
	const NONCE      = 'tr_profile_nonce';
	const LINK_ARG   = 'tr_email_ok';
	const META_EMAIL = 'tr_email_change';
	const META_SET   = '_tr_password_set'; // 1 as soon as the parent chose a password. Empty: never, or before v0.19.1.
	const TRIES_KEY  = 'tr_profile_tries_';
	const TRIES      = 5;
	const TRIES_TIME = 15 * MINUTE_IN_SECONDS;
	const LINK_TIME  = 24 * HOUR_IN_SECONDS;
	const MIN_LENGTH = 8;

	/** @var array<string, string> field => what is wrong, for this page view. */
	private static $errors = [];
	/** @var array<string, string> What was typed; never a password. */
	private static $typed = [];

	public function __construct() {
		add_action( 'template_redirect', [ __CLASS__, 'maybe_confirm_email' ], 6 );
		add_action( 'template_redirect', [ __CLASS__, 'maybe_save' ], 7 );
		// A new password, set in whatever way, also ends an email change that someone else may have started.
		add_action( 'wp_set_password', [ __CLASS__, 'on_password_set' ], 10, 2 );
		// Before TR_Parent_Dashboard signs the parent in and ends the request, at 10.
		add_action( 'after_password_reset', [ __CLASS__, 'on_password_reset' ], 5 );
		add_action( 'profile_update', [ __CLASS__, 'on_profile_update' ], 10, 2 ); // WordPress's or a shop's own account page.
	}

	/** Do the forms belong on this person's Profile at all? */
	public static function has_forms( WP_User $user ): bool {
		return $user->ID > 0 && ! TR_Online::is_child_user( $user ) && ! empty( TR_Families::get_all_by_user( (int) $user->ID ) );
	}

	public static function can_edit( WP_User $user ): bool {
		return self::has_forms( $user ) && ! TR_Access_Tokens::is_link_session();
	}

	/** Came through an access link and never set a password: may create one, without the current one. */
	public static function can_create( WP_User $user ): bool {
		return self::has_forms( $user ) && TR_Access_Tokens::is_link_session() && ! self::has_password( (int) $user->ID );
	}

	public static function has_password( int $user_id ): bool {
		return '' !== (string) get_user_meta( $user_id, self::META_SET, true );
	}

	/** For staff, under the status of the access link. */
	public static function password_label( object $family ): string {
		return self::has_password( (int) $family->parent_user_id ) ? __( 'Password: set', 'tangnest-robotics' ) : __( 'Password: not set', 'tangnest-robotics' );
	}

	public static function error( string $field ): string {
		return self::$errors[ $field ] ?? '';
	}

	public static function typed( string $field, string $saved = '' ): string {
		return self::$typed[ $field ] ?? $saved;
	}

	// ----------------------------------------------------------------- saving

	public static function maybe_save(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST[ self::FIELD ] ) || ! is_string( $_POST[ self::FIELD ] ) || ! is_user_logged_in() ) {
			return;
		}
		$what = sanitize_key( $_POST[ self::FIELD ] );
		if ( ! in_array( $what, [ 'phone', 'password', 'create', 'email', 'email_cancel' ], true ) ) {
			return;
		}
		check_admin_referer( 'tr_profile_' . $what, self::NONCE );

		$user = wp_get_current_user();
		if ( 'create' === $what ? ! self::can_create( $user ) : ! self::can_edit( $user ) ) {
			self::back( 'edit_no' );
		}

		if ( 'phone' === $what ) {
			self::save_phone( $user );
		} elseif ( 'password' === $what ) {
			self::save_password( $user );
		} elseif ( 'create' === $what ) {
			self::create_password( $user );
		} elseif ( 'email' === $what ) {
			self::ask_email( $user );
		} else {
			delete_user_meta( $user->ID, self::META_EMAIL );
			self::back( 'mail_cancel' );
		}
	}

	private static function back( string $note, string $view = 'profile' ): void {
		wp_safe_redirect( TR_App::url( $view, [ TR_App::NOTE_ARG => $note ] ) );
		exit;
	}

	private static function text( string $name ): string {
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/** As WordPress's own sign-in and password forms take it: trimmed, and NOT unslashed. Anything else would make another password of one with a quote in it. */
	private static function secret( string $name ): string {
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? trim( $_POST[ $name ] ) : '';
	}

	private static function save_phone( WP_User $user ): void {
		self::$typed['phone'] = self::text( 'tr_phone' );
		$phone                = TR_Camp_Registration::normalize_phone( self::$typed['phone'] );
		if ( ! TR_Camp_Registration::is_valid_phone( $phone ) ) {
			self::$errors['phone'] = __( 'Phone must be the full international number, starting with + and the country code — e.g. +250788123456.', 'tangnest-robotics' );
			return;
		}

		$old = (string) get_user_meta( $user->ID, 'phone_number', true );
		if ( $old !== $phone ) {
			update_user_meta( $user->ID, 'phone_number', $phone );
			self::history( $user->ID, 'phone_changed', __( 'The parent changed the phone number', 'tangnest-robotics' ), $old, $phone );
		}
		self::back( 'phone_ok' );
	}

	/** The new password, typed twice. '' when it cannot be used; $errors then says why. */
	private static function new_password(): string {
		$new = self::secret( 'tr_new' );
		if ( mb_strlen( wp_unslash( $new ) ) < self::MIN_LENGTH ) {
			/* translators: %d: number of characters */
			self::$errors['new'] = sprintf( __( 'The new password needs at least %d characters.', 'tangnest-robotics' ), self::MIN_LENGTH );
		} elseif ( $new !== self::secret( 'tr_again' ) ) {
			self::$errors['again'] = __( 'The two new passwords are not the same.', 'tangnest-robotics' );
		}

		return empty( self::$errors ) ? $new : '';
	}

	private static function save_password( WP_User $user ): void {
		$new = self::new_password();
		if ( '' === $new || ! self::password_is_right( $user, 'password' ) ) {
			return;
		}
		self::set_password( $user, $new, __( 'The parent changed the password', 'tangnest-robotics' ) );
		self::back( 'pass_ok' );
	}

	/** The first password, through the access link. The new session is an ordinary one: the forms are open afterwards. */
	private static function create_password( WP_User $user ): void {
		if ( ! self::may_try( (int) $user->ID ) ) {
			self::$errors['new'] = self::too_many();
			return;
		}
		$new = self::new_password();
		if ( '' === $new ) {
			return;
		}
		self::set_password( $user, $new, __( 'Password created through access link', 'tangnest-robotics' ) );
		self::back( 'pass_new' );
	}

	private static function set_password( WP_User $user, string $new, string $line ): void {
		$remember = self::is_remembered( $user->ID );
		wp_set_password( $new, $user->ID );
		self::remember_password( (int) $user->ID ); // Also where WordPress is older than the wp_set_password hook (6.2).
		delete_user_meta( $user->ID, self::META_EMAIL );
		// Everywhere else the parent is signed out; here they stay signed in.
		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
		wp_set_auth_cookie( $user->ID, $remember );

		self::history( $user->ID, 'password_changed', $line );
		self::mail( $user, $user->user_email, __( 'Your Tangnest password was changed', 'tangnest-robotics' ),
			'<p>' . esc_html__( 'The password of your Tangnest parent account was just changed on your profile page.', 'tangnest-robotics' ) . '</p>'
			. '<p>' . esc_html__( 'If this was not you, ask for a new password on the sign-in page now and contact Tangnest.', 'tangnest-robotics' ) . '</p>' );
	}

	/** Was "Remember me" on for this session? The same rule as in wp_update_user(). */
	private static function is_remembered( int $user_id ): bool {
		$cookie = wp_parse_auth_cookie( '', 'logged_in' );

		/** This filter is documented in wp-includes/pluggable.php */
		return is_array( $cookie ) && (int) $cookie['expiration'] - time() > (int) apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $user_id, false );
	}

	/** Counts every try, also the right ones: the forms can then not be used to send many emails either. */
	private static function may_try( int $user_id ): bool {
		$key   = self::TRIES_KEY . $user_id;
		$saved = get_transient( $key );
		$tries = is_array( $saved ) && $saved['until'] > time() ? $saved : [ 'count' => 0, 'until' => time() + self::TRIES_TIME ];
		if ( $tries['count'] >= self::TRIES ) {
			return false;
		}
		$tries['count']++;
		set_transient( $key, $tries, max( 1, $tries['until'] - time() ) );

		return true;
	}

	private static function too_many(): string {
		return __( 'Too many tries. Please wait 15 minutes and try again.', 'tangnest-robotics' );
	}

	private static function password_is_right( WP_User $user, string $form ): bool {
		$field = 'current_' . $form;
		if ( ! self::may_try( (int) $user->ID ) ) {
			self::$errors[ $field ] = self::too_many();
			return false;
		}

		$typed = self::secret( 'tr_current' );
		if ( '' !== $typed && wp_check_password( $typed, $user->user_pass, $user->ID ) ) {
			return true;
		}
		self::$errors[ $field ] = __( 'This is not your current password.', 'tangnest-robotics' );
		TR_Logger::warning( 'Profile: wrong current password', [ 'user_id' => $user->ID ] );

		return false;
	}

	// ----------------------------------------------------------- email address

	/** The change that waits for its link. @return array{email:string, hash:string, expires:int}|null */
	public static function pending( int $user_id ): ?array {
		$saved = get_user_meta( $user_id, self::META_EMAIL, true );

		return is_array( $saved ) && isset( $saved['email'], $saved['hash'], $saved['expires'] ) && (int) $saved['expires'] > time() ? $saved : null;
	}

	private static function ask_email( WP_User $user ): void {
		self::$typed['email'] = self::text( 'tr_email' );
		$new                  = sanitize_email( self::$typed['email'] );
		if ( ! is_email( $new ) || $new !== self::$typed['email'] ) {
			self::$errors['email'] = __( 'Please enter a valid email address.', 'tangnest-robotics' );
		} elseif ( strtolower( $new ) === strtolower( $user->user_email ) ) {
			self::$errors['email'] = __( 'This is already your email address.', 'tangnest-robotics' );
		}
		if ( ! empty( self::$errors ) || ! self::password_is_right( $user, 'email' ) ) {
			return;
		}
		// After the password, so that this form does not tell a stranger which addresses have an account.
		if ( ! self::is_free( $new, (int) $user->ID ) ) {
			self::$errors['email'] = __( 'This address cannot be used. Please choose another one or contact Tangnest.', 'tangnest-robotics' );
			return;
		}

		$token = bin2hex( random_bytes( 16 ) );
		update_user_meta( $user->ID, self::META_EMAIL, [ 'email' => $new, 'hash' => hash( 'sha256', $token ), 'expires' => time() + self::LINK_TIME ] );

		$link = add_query_arg( self::LINK_ARG, $user->ID . '-' . $token, TR_Parent_Dashboard::get_url() );
		$sent = self::mail( $user, $new, __( 'Confirm your new email address — Tangnest', 'tangnest-robotics' ),
			'<p>' . esc_html__( 'You asked to use this email address for your Tangnest parent account. Open this link to confirm it:', 'tangnest-robotics' ) . '</p>'
			. '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Confirm my new email address', 'tangnest-robotics' ) . '</a></p>'
			. '<p>' . esc_html__( 'The link works for 24 hours. If you did not ask for this, do nothing.', 'tangnest-robotics' ) . '</p>' );
		if ( ! $sent ) {
			delete_user_meta( $user->ID, self::META_EMAIL );
			self::$errors['email'] = __( 'The email could not be sent. Please try again later or contact Tangnest.', 'tangnest-robotics' );
			return;
		}

		self::mail( $user, $user->user_email, __( 'Your Tangnest email address is about to change', 'tangnest-robotics' ),
			/* translators: %s: the new email address */
			'<p>' . sprintf( esc_html__( 'Someone who is signed in to your Tangnest parent account asked to change its email address to %s. Nothing changes until the link sent to that address is opened.', 'tangnest-robotics' ), '<strong>' . esc_html( $new ) . '</strong>' ) . '</p>'
			. '<p>' . esc_html__( 'If this was not you, sign in, press "Cancel" on your profile page and change your password. Then contact Tangnest.', 'tangnest-robotics' ) . '</p>' );
		TR_Logger::info( 'Profile: email change asked for', [ 'user_id' => $user->ID ] );
		self::back( 'mail_wait' );
	}

	private static function is_free( string $email, int $user_id ): bool {
		$owner = email_exists( $email );

		return ! TR_Online::is_placeholder_email( $email ) && ( false === $owner || (int) $owner === $user_id );
	}

	/** The link in the email to the new address. It works signed out too, and signs nobody in. */
	public static function maybe_confirm_email(): void {
		if ( ! isset( $_GET[ self::LINK_ARG ] ) || ! TR_App::is_app() || TR_Parent_Dashboard::is_link_previewer_request() ) {
			return;
		}
		nocache_headers();

		$parts   = is_string( $_GET[ self::LINK_ARG ] ) && 1 === preg_match( '/^(\d{1,10})-([0-9a-f]{32})$/', $_GET[ self::LINK_ARG ], $m ) ? $m : [ '', 0, '' ];
		$user    = get_userdata( (int) $parts[1] );
		$pending = $user ? self::pending( (int) $user->ID ) : null;
		$view    = is_user_logged_in() ? 'profile' : 'overview';
		if ( null === $pending || ! hash_equals( $pending['hash'], hash( 'sha256', $parts[2] ) ) || ! self::has_forms( $user ) || ! self::is_free( $pending['email'], (int) $user->ID ) ) {
			self::back( 'mail_bad', $view );
		}

		$old = $user->user_email;
		// WordPress itself tells the old address that the change is done.
		$done = wp_update_user( [ 'ID' => (int) $user->ID, 'user_email' => $pending['email'] ] );
		if ( is_wp_error( $done ) ) {
			TR_Logger::error( 'Profile: email change failed', [ 'user_id' => $user->ID, 'error' => $done->get_error_code() ] );
			self::back( 'mail_bad', $view );
		}
		delete_user_meta( $user->ID, self::META_EMAIL );
		self::history( (int) $user->ID, 'email_changed', __( 'The parent changed the email address', 'tangnest-robotics' ), $old, $pending['email'] );
		self::back( 'mail_ok', $view );
	}

	public static function on_password_set( $password, $user_id ): void {
		delete_user_meta( (int) $user_id, self::META_EMAIL );
		self::remember_password( (int) $user_id );
	}

	public static function on_password_reset( $user ): void {
		self::remember_password( (int) $user->ID );
	}

	public static function on_profile_update( $user_id, $old_user ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && isset( $old_user->user_pass ) && $user->user_pass !== $old_user->user_pass ) {
			self::remember_password( (int) $user_id );
		}
	}

	/** Everybody but the children: who has an account today may be a parent tomorrow. */
	private static function remember_password( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( $user && ! TR_Online::is_child_user( $user ) ) {
			update_user_meta( $user_id, self::META_SET, 1 );
		}
	}

	// ------------------------------------------------------------------ shared

	/** One line in the history of every family of this parent, by the parent. */
	private static function history( int $user_id, string $type, string $line, ?string $old = null, ?string $new = null ): void {
		foreach ( TR_Families::get_all_by_user( $user_id ) as $family ) {
			TR_Family_Events::record( (int) $family->id, $type, $line, $old, $new, $user_id );
		}
		TR_Logger::info( 'Profile: ' . $type, [ 'user_id' => $user_id ] );
	}

	private static function mail( WP_User $user, string $to, string $subject, string $inner ): bool {
		/* translators: %s: parent name */
		return TR_Notifications::send( $to, $subject, '<p>' . sprintf( esc_html__( 'Hello %s,', 'tangnest-robotics' ), esc_html( TR_App::parent_name( $user ) ) ) . '</p>' . $inner );
	}

	/** The answers after a redirect. Those about the link may also be read signed out, so they name nobody. @return array<string, string> */
	public static function link_notes(): array {
		return [
			'mail_ok'  => __( 'Your new email address is confirmed. Use it to sign in from now on.', 'tangnest-robotics' ),
			'mail_bad' => __( 'This confirmation link does not work any more. Ask for a new one on your profile page.', 'tangnest-robotics' ),
		];
	}

	/** @return array<string, string> */
	public static function notes(): array {
		return self::link_notes() + [
			'phone_ok'    => __( 'Your phone number is saved.', 'tangnest-robotics' ),
			'pass_ok'     => __( 'Your password is changed. You are still signed in here.', 'tangnest-robotics' ),
			'pass_new'    => __( 'Your password is saved. From now on sign in with your email and this password.', 'tangnest-robotics' ),
			'mail_wait'   => __( 'We sent an email to your new address. Open the link in it to confirm.', 'tangnest-robotics' ),
			'mail_cancel' => __( 'The email change is cancelled. Your address stays as it was.', 'tangnest-robotics' ),
			'edit_no'     => __( 'Sign in with your password to change this.', 'tangnest-robotics' ),
		];
	}
}
