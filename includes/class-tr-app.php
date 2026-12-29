<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The parent dashboard as an app (v0.16.0): the dashboard page gets the
 * plugin's own full page, without the theme's header, footer or styles.
 *
 * The address of the page does not change. Screens are ordinary links
 * (?tr_view=...), so they work without JavaScript and with the back button. The
 * payment page (?tr_pay=...) is on the same page and stays in the theme.
 *
 * No screen ever trusts an id from the request: the families come from the
 * signed-in user, and an id only picks one of that user's own children.
 */
class TR_App {
	const VIEW_ARG = 'tr_view';
	const KID_ARG  = 'tr_kid';
	const NOTE_ARG = 'tr_note';

	const PASSWORD_ACTION   = 'tr_app_password_email';
	const PASSWORD_WAIT_KEY = 'tr_app_pw_email_';
	const PASSWORD_WAIT     = 5 * MINUTE_IN_SECONDS;

	public function __construct() {
		add_filter( 'template_include', [ __CLASS__, 'template' ], 9999 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ], 20 );
		add_action( 'wp_print_styles', [ __CLASS__, 'drop_theme_styles' ], 9999 );
		add_action( 'wp_footer', [ __CLASS__, 'drop_theme_styles' ], 19 ); // before WordPress prints late styles at 20.
		add_filter( 'show_admin_bar', [ __CLASS__, 'show_admin_bar' ], 999 );
		add_action( 'template_redirect', [ __CLASS__, 'maybe_send_password_email' ], 7 );
	}

	// ---------------------------------------------------------------- the page

	/** The dashboard page, unless this request is for the payment page (the same test as in render_shortcode()). */
	public static function is_app(): bool {
		$page_id = (int) get_option( TR_Parent_Dashboard::OPTION_PAGE_ID, 0 );
		if ( $page_id <= 0 || is_admin() || ! is_page( $page_id ) || is_embed() ) {
			return false;
		}

		return ! ( isset( $_GET['tr_pay'] ) && absint( $_GET['tr_pay'] ) > 0 && is_user_logged_in() );
	}

	public static function template( $template ) {
		return self::is_app() ? TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/app/shell.php' : $template;
	}

	public static function enqueue(): void {
		if ( self::is_app() ) {
			wp_enqueue_style( 'tangnest-robotics-app', TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/css/app.css', [], TANGNEST_ROBOTICS_VERSION );
		}
	}

	/**
	 * Only the theme's styles and the site's "Additional CSS" go; what other
	 * plugins print stays. The entries are emptied, not removed: another
	 * stylesheet may name one of them as something it needs.
	 */
	public static function drop_theme_styles(): void {
		if ( ! self::is_app() ) {
			return;
		}
		remove_action( 'wp_head', 'wp_custom_css_cb', 101 );
		remove_action( 'wp_head', 'wp_print_font_faces', 50 );

		$styles = wp_styles();
		$root   = self::path_of( get_theme_root_uri() );
		$folder = wp_normalize_path( get_theme_root() );
		foreach ( $styles->registered as $handle => $style ) {
			$is_theme = is_string( $style->src ) && '' !== $root && 0 === strpos( self::path_of( $style->src ), $root . '/' );
			// WordPress prints a small stylesheet inside the page; then only its folder still says whose it is.
			$is_theme = $is_theme || 0 === strpos( wp_normalize_path( (string) ( $style->extra['path'] ?? '' ) ), $folder . '/' );
			// "global-styles" is the theme's theme.json, and may carry the Additional CSS too.
			if ( $is_theme || in_array( $handle, [ 'global-styles', 'classic-theme-styles' ], true ) ) {
				$style->src            = false;
				$style->extra['after'] = [];
			}
		}
	}

	private static function path_of( string $url ): string {
		return rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}

	/** Staff keep WordPress's bar; for a parent the app's own menu is the only one. */
	public static function show_admin_bar( $show ) {
		return $show && self::is_app() ? TR_Access_Tokens::user_is_privileged( wp_get_current_user() ) : $show;
	}

	// ----------------------------------------------------------------- screens

	/** Only screens that exist. @return array<string, array{0:string, 1:string}> name => [ menu word, title ] */
	public static function screens(): array {
		return [
			'overview' => [ __( 'Overview', 'tangnest-robotics' ), __( 'Overview', 'tangnest-robotics' ) ],
			'children' => [ __( 'Children', 'tangnest-robotics' ), __( 'My children', 'tangnest-robotics' ) ],
			'payments' => [ __( 'Payments', 'tangnest-robotics' ), __( 'Payments', 'tangnest-robotics' ) ],
			'profile'  => [ __( 'Profile', 'tangnest-robotics' ), __( 'My profile', 'tangnest-robotics' ) ],
			'help'     => [ __( 'Help', 'tangnest-robotics' ), __( 'Help & support', 'tangnest-robotics' ) ],
		];
	}

	public static function url( string $view = 'overview', array $args = [] ): string {
		$args = ( 'overview' === $view ? [] : [ self::VIEW_ARG => $view ] ) + $args;

		return empty( $args ) ? TR_Parent_Dashboard::get_url() : add_query_arg( $args, TR_Parent_Dashboard::get_url() );
	}

	public static function child_url( int $student_id ): string {
		return self::url( 'child', [ self::KID_ARG => $student_id ] );
	}

	/**
	 * Which screen to show.
	 *
	 * @return array{0:string, 1:?array} 'child' comes with that child's block and card.
	 */
	public static function current( TR_App_Data $data ): array {
		if ( TR_Online_Add_Child::is_open() ) {
			return [ 'children', null ]; // The form's own address has no screen in it.
		}
		$view = isset( $_GET[ self::VIEW_ARG ] ) && is_string( $_GET[ self::VIEW_ARG ] ) ? sanitize_key( $_GET[ self::VIEW_ARG ] ) : '';
		if ( 'child' === $view ) {
			$found = $data->child( isset( $_GET[ self::KID_ARG ] ) && is_scalar( $_GET[ self::KID_ARG ] ) ? absint( $_GET[ self::KID_ARG ] ) : 0 );

			return null === $found ? [ 'children', null ] : [ 'child', $found ];
		}

		return [ isset( self::screens()[ $view ] ) ? $view : 'overview', null ];
	}

	/** A part of the app. $vars are its variables. */
	public static function part( string $name, array $vars = [] ): void {
		extract( $vars, EXTR_SKIP );
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/' . $name . '.php';
	}

	public static function parent_name( WP_User $user ): string {
		return $user->first_name ? $user->first_name : $user->display_name;
	}

	public static function logout_url(): string {
		return wp_logout_url( TR_Parent_Dashboard::get_url() );
	}

	/**
	 * Where a new parent registers: the page chosen in the settings while
	 * online registration is on (otherwise that page is empty), else the
	 * address the site's theme is given, else '' (no link).
	 */
	public static function enroll_url(): string {
		$settings = TR_Online::settings();
		if ( $settings['enabled'] && $settings['page_id'] > 0 && 'publish' === get_post_status( $settings['page_id'] ) ) {
			return (string) get_permalink( $settings['page_id'] );
		}
		$url = apply_filters( 'tangnest_theme_enroll_url', '' );

		return is_string( $url ) ? $url : '';
	}

	/** The child's circle. The filter may return a picture's address (later: pictures parents can pick). */
	public static function avatar( object $student ): string {
		$picture = (string) apply_filters( 'tr_child_avatar_url', '', $student );
		$class   = 'tr-app__avatar tr-app__avatar--' . ( (int) $student->id % 6 );

		return '' !== $picture
			? '<img class="' . esc_attr( $class ) . '" src="' . esc_url( $picture ) . '" alt="">'
			: '<span class="' . esc_attr( $class ) . '" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( TR_Online_Cards::name( $student ), 0, 1 ) ) ) . '</span>';
	}

	/** "Get a new password" was pressed: back to the screen it is on. */
	public static function after_new_password( int $student_id ): string {
		$back = isset( $_POST['tr_app_back'] ) && is_string( $_POST['tr_app_back'] ) ? $_POST['tr_app_back'] : '';
		if ( 'child' === $back ) {
			return self::child_url( $student_id );
		}

		return TR_Parent_Dashboard::get_url() . ( 'overview' === $back ? '#tr-access-' : '#tr-child-' ) . $student_id;
	}

	// ------------------------------------------------- "email me to set a password"

	/** WordPress's own password email, to the address of the account. Nothing is changed here. */
	public static function maybe_send_password_email(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST[ self::PASSWORD_ACTION ] ) || ! is_user_logged_in() ) {
			return;
		}
		check_admin_referer( self::PASSWORD_ACTION, 'tr_app_password_nonce' );

		$user = wp_get_current_user();
		// A child's account has no real mailbox, and its password is the parent's to change.
		if ( TR_Online::is_child_user( $user ) || ! is_email( $user->user_email ) ) {
			$note = 'pw_fail';
		} elseif ( get_transient( self::PASSWORD_WAIT_KEY . $user->ID ) ) {
			$note = 'pw_wait';
		} else {
			$note = true === retrieve_password( $user->user_login ) ? 'pw_sent' : 'pw_fail';
			if ( 'pw_sent' === $note ) {
				set_transient( self::PASSWORD_WAIT_KEY . $user->ID, 1, self::PASSWORD_WAIT );
			}
			TR_Logger::info( 'Password email asked for on the parent dashboard', [ 'user_id' => $user->ID, 'sent' => 'pw_sent' === $note ] );
		}

		wp_safe_redirect( self::url( 'profile', [ self::NOTE_ARG => $note ] ) );
		exit;
	}

	/** Where WordPress sends the parent after "Lost your password?" worked: the sign-in card, with one line. */
	public static function lost_password_url(): string {
		return wp_lostpassword_url( self::url( 'overview', [ self::NOTE_ARG => 'pw_asked' ] ) );
	}

	/** The signed-out page knows this one note only, and never says to which address. */
	public static function render_login_note(): void {
		if ( 'pw_asked' === ( $_GET[ self::NOTE_ARG ] ?? '' ) ) {
			echo '<p class="tr-app__notice" role="status">' . esc_html__( 'We sent you an email. Open it and choose your password.', 'tangnest-robotics' ) . '</p>';
		}
	}

	/** Words only: the parameter carries no data. */
	public static function render_note( WP_User $user ): void {
		$notes = [
			/* translators: %s: the parent's own email address */
			'pw_sent' => sprintf( __( 'We sent an email to %s. Open it and choose your password.', 'tangnest-robotics' ), $user->user_email ),
			'pw_wait' => __( 'We sent you an email a moment ago. Please look for it, also in your spam folder. You can ask again in 5 minutes.', 'tangnest-robotics' ),
			'pw_fail' => __( 'The email could not be sent. Please contact Tangnest.', 'tangnest-robotics' ),
		];
		$note = isset( $_GET[ self::NOTE_ARG ] ) && is_string( $_GET[ self::NOTE_ARG ] ) ? $_GET[ self::NOTE_ARG ] : '';
		if ( isset( $notes[ $note ] ) ) {
			echo '<p class="tr-app__notice' . ( 'pw_fail' === $note ? ' tr-app__notice--bad' : '' ) . '" role="status">' . esc_html( $notes[ $note ] ) . '</p>';
		}
	}
}
