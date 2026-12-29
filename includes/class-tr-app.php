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

	/** Only screens that exist. @return array<string, array{0:string, 1:string}> name => [ short word for the phone's menu, title ] */
	public static function screens(): array {
		return [
			'overview' => [ __( 'Overview', 'tangnest-robotics' ), __( 'Overview', 'tangnest-robotics' ) ],
			'children' => [ __( 'Children', 'tangnest-robotics' ), __( 'My Children', 'tangnest-robotics' ) ],
			'payments' => [ __( 'Payments', 'tangnest-robotics' ), __( 'Payments', 'tangnest-robotics' ) ],
			'profile'  => [ __( 'Profile', 'tangnest-robotics' ), __( 'My Profile', 'tangnest-robotics' ) ],
			'security' => [ __( 'Password', 'tangnest-robotics' ), __( 'Security & Password', 'tangnest-robotics' ) ],
			'help'     => [ __( 'Help', 'tangnest-robotics' ), __( 'Help & Support', 'tangnest-robotics' ) ],
		];
	}

	public static function url( string $view = 'overview', array $args = [] ): string {
		$args = ( 'overview' === $view ? [] : [ self::VIEW_ARG => $view ] ) + $args;
		$url  = empty( $args ) ? TR_Parent_Dashboard::get_url() : add_query_arg( $args, TR_Parent_Dashboard::get_url() );

		return 'security' === $view ? $url . '#tr-password' : $url; // My Profile, at the password form.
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

	const ICONS = [
		'overview' => 'M3 11.5 12 4l9 7.5M5.5 10v10h13V10M10 20v-6h4v6',
		'children' => 'M8.5 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM2 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6M16 11a3 3 0 1 0-1-5.8M17 14.2c2.9.3 5 2.5 5 5.8',
		'payments' => 'M3 6h18v12H3zM3 10h18M7 15h4',
		'profile'  => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM4 21c0-4 3.5-7 8-7s8 3 8 7',
		'help'     => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .8-1 1.7M12 16.5v.2',
		'wallet'   => 'M4 7.5V18a2 2 0 0 0 2 2h14V9H6a2 2 0 0 1 0-4h11v4M16.5 14.5v.2',
		'cap'      => 'M12 5 2 10l10 5 10-5-10-5ZM6 12.5V17c3.5 2.7 8.5 2.7 12 0v-4.5M22 10v6',
		'mail'     => 'M3 6h18v12H3zM3.5 6.5 12 13l8.5-6.5',
		'phone'    => 'M6 3h3.5l1.5 5-2.2 1.5a12 12 0 0 0 5.7 5.7L16 13l5 1.5V18a3 3 0 0 1-3 3C10.3 21 3 13.7 3 6a3 3 0 0 1 3-3Z',
		'lock'     => 'M5 11h14v10H5zM8 11V8a4 4 0 0 1 8 0v3M12 15v2.5',
		'open'     => 'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6',
		'check'    => 'M5 12.5 10 17.5 19.5 7',
		'chevron'  => 'm9 5 7 7-7 7',
		'security' => 'M12 3 4.5 6v5.5c0 4.6 3 7.9 7.5 9.5 4.5-1.6 7.5-4.9 7.5-9.5V6ZM8.8 12l2.3 2.3 4.2-4.4',
		'again'    => 'M20 11a8 8 0 0 0-14.5-3.5L4 9M4 4v5h5M4 13a8 8 0 0 0 14.5 3.5L20 15M20 20v-5h-5',
		'copy'     => 'M9 9h11v11H9zM5 15H4V4h11v1',
		'history'  => 'M3.5 9A9 9 0 1 1 3 12M3 4.5V9h4.5M12 7v5.5l3.5 2',
	];

	/** Filled drawings, for the coloured circles, the headings and the pills. */
	const SOLID = [
		'eye'      => 'M12 5C5.5 5 1.5 12 1.5 12s4 7 10.5 7 10.5-7 10.5-7-4-7-10.5-7ZM12 7.8a4.2 4.2 0 1 1 0 8.4 4.2 4.2 0 0 1 0-8.4ZM12 9.8a2.2 2.2 0 1 0 0 4.4 2.2 2.2 0 0 0 0-4.4Z',
		'home'     => 'M12 2.5 1.5 11.5H5V21h5v-6h4v6h5v-9.5h3.5Z',
		'children' => 'M9 4a4 4 0 1 1 0 8 4 4 0 0 1 0-8ZM1.5 20c0-4 3.3-6.5 7.5-6.5s7.5 2.5 7.5 6.5ZM15 11.6a6 6 0 0 0 .4-6.8 3.5 3.5 0 1 1-.4 6.8ZM18.2 20c0-2.7-1-4.7-2.6-6.3 4-.5 6.9 2 6.9 6.3Z',
		'wallet'   => 'M5 4h12.5v3H5.5v1H20a1.2 1.2 0 0 1 1.2 1.2v2.6H16a2.7 2.7 0 0 0 0 5.4h5.2v2.6A1.2 1.2 0 0 1 20 21H5a2.5 2.5 0 0 1-2.5-2.5v-12A2.5 2.5 0 0 1 5 4ZM16 13h6v3h-6a1.5 1.5 0 0 1 0-3Z',
		'cap'      => 'M12 4 .8 9.7 12 15.4l8.5-4.3V17h1.9V9.7ZM5 13.7V17c3.5 3.2 10.5 3.2 14 0v-3.3l-7 3.6Z',
		'mail'     => 'M2.5 7.5 12 13.5l9.5-6V18a1.5 1.5 0 0 1-1.5 1.5H4A1.5 1.5 0 0 1 2.5 18ZM3 5.5h18L12 11.2Z',
		'phone'    => 'M6 3h3.5l1.5 5-2.2 1.5a12 12 0 0 0 5.7 5.7L16 13l5 1.5V18a3 3 0 0 1-3 3C10.3 21 3 13.7 3 6a3 3 0 0 1 3-3Z',
		'lock'     => 'M7 9.5V7.5a5 5 0 0 1 10 0v2h1a1.5 1.5 0 0 1 1.5 1.5v9a1.5 1.5 0 0 1-1.5 1.5H6A1.5 1.5 0 0 1 4.5 20v-9A1.5 1.5 0 0 1 6 9.5ZM9 9.5h6v-2a3 3 0 0 0-6 0ZM12 13a1.6 1.6 0 0 0-.9 2.9V18h1.8v-2.1A1.6 1.6 0 0 0 12 13Z',
		'security' => 'M12 2 3.5 5.3v6C3.5 16.5 7 20.3 12 22c5-1.7 8.5-5.5 8.5-10.7v-6ZM10.9 16 7.3 12.4l1.5-1.5 2.1 2.1 4.3-4.3 1.5 1.5Z',
		'ok'       => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20ZM10.4 16.8 5.9 12.3l1.6-1.6 2.9 2.9 6.1-6.1 1.6 1.6Z',
		'pay'      => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20ZM10.9 6.5h2.2v7h-2.2ZM10.9 15.3h2.2v2.2h-2.2Z',
		'trial'    => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20ZM11 6h2v5.4l3.7 2.2-1 1.7L11 12.5Z',
		'info'     => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20ZM10.9 10.5h2.2v7h-2.2ZM10.9 6.5h2.2v2.2h-2.2Z',
	];

	public static function solid( string $name, string $class = '' ): string {
		return '<svg class="' . esc_attr( trim( 'tr-app__icon tr-app__solid ' . $class ) ) . '" viewBox="0 0 24 24" aria-hidden="true"><path d="' . esc_attr( self::SOLID[ $name ] ) . '"/></svg>';
	}

	/** Paid, Payment pending, Trial until ...: the word, a colour and a sign. $badge is from TR_App_Data::badge(). */
	public static function pill( array $badge ): string {
		$sign = [ 'ok' => 'ok', 'pay' => 'pay', 'trial' => 'trial', 'problem' => 'info' ][ $badge[1] ] ?? '';

		return '<span class="tr-app__badge tr-app__badge--' . esc_attr( $badge[1] ) . '">' . ( '' !== $sign ? self::solid( $sign ) : '' ) . esc_html( $badge[0] ) . '</span>';
	}

	/** A line drawing, for the eye only: words are always next to it. */
	public static function icon( string $name, string $class = 'tr-app__icon' ): string {
		return '<svg class="' . esc_attr( $class ) . '" viewBox="0 0 24 24" aria-hidden="true"><path d="' . esc_attr( self::ICONS[ $name ] ) . '"/></svg>';
	}

	/** The age as a small coloured chip; '' without a believable date of birth. Two tints, by turns: they mean nothing. */
	public static function age_chip( object $student ): string {
		$age = TR_App_Data::age( $student );

		return '' === $age ? '' : '<span class="tr-app__age tr-app__age--' . ( (int) $student->id % 2 ) . '">' . esc_html( $age ) . '</span>';
	}

	/** assets/img/welcome-family.webp, and .png or .jpg for a browser that cannot show it. Neither is there: the drawn robot. */
	public static function welcome_picture(): string {
		$url  = TR_Child_Pictures::image_url( 'welcome-family', [ 'png', 'jpg' ] );
		$webp = TR_Child_Pictures::image_url( 'welcome-family', [ 'webp' ] );

		return '' !== $url ? '<picture class="tr-app__family">' . ( '' !== $webp ? '<source type="image/webp" srcset="' . esc_url( $webp ) . '">' : '' ) . '<img src="' . esc_url( $url ) . '" alt=""></picture>' : '<svg class="tr-app__robot" viewBox="0 0 160 130" aria-hidden="true"><path d="M80 24V10" stroke="#f5b400" stroke-width="5" stroke-linecap="round"/><circle cx="80" cy="9" r="7" fill="#f5b400"/><rect x="36" y="24" width="88" height="62" rx="18" fill="#19b7e6"/><rect x="47" y="36" width="66" height="36" rx="12" fill="#0f2a47"/><circle cx="66" cy="52" r="6" fill="#fff"/><circle cx="94" cy="52" r="6" fill="#fff"/><path d="M70 63q10 7 20 0" fill="none" stroke="#f5b400" stroke-width="4" stroke-linecap="round"/><path d="M28 46v20M132 46v20" stroke="#f5b400" stroke-width="7" stroke-linecap="round"/><rect x="50" y="92" width="60" height="38" rx="12" fill="#1a86f0"/><path d="M50 104 30 92M110 104l22-18" stroke="#19b7e6" stroke-width="8" stroke-linecap="round"/><circle cx="80" cy="110" r="7" fill="#f5b400"/></svg>';
	}

	/** A part of the app. $vars are its variables. */
	public static function part( string $name, array $vars = [] ): void {
		extract( $vars, EXTR_SKIP );
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/' . $name . '.php';
	}

	public static function parent_name( WP_User $user ): string {
		return $user->first_name ? $user->first_name : $user->display_name;
	}

	/** To the website's home page (v0.18.1). The sign-in card is for who opens the dashboard's address signed out. */
	public static function logout_url(): string {
		return wp_logout_url( home_url( '/' ) );
	}

	/**
	 * Where a new parent registers: the page chosen in the settings while
	 * online registration is on (otherwise that page is empty), else the
	 * address the site's theme is given, else '' (no link).
	 */
	public static function enroll_url(): string {
		$page = TR_Online_Registration::open_url();
		if ( '' !== $page ) {
			return $page;
		}
		$url = apply_filters( 'tangnest_theme_enroll_url', '' );

		return is_string( $url ) ? $url : '';
	}

	/** The child's circle. The picture the parent or staff chose, the automatic one, or the first letter. The filter may return another address. */
	public static function avatar( object $student ): string {
		$picture = (string) apply_filters( 'tr_child_avatar_url', TR_Child_Pictures::url( TR_Child_Pictures::chosen( (int) $student->id ) ), $student );
		$class   = 'tr-app__avatar tr-app__avatar--' . ( (int) $student->id % 6 );

		return '' !== $picture
			? '<img class="' . esc_attr( $class ) . '" src="' . esc_url( $picture ) . '" alt="">'
			: '<span class="' . esc_attr( $class ) . '" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( TR_Online_Cards::name( $student ), 0, 1 ) ) ) . '</span>';
	}

	/** "Generate new password" was pressed: back to the screen it is on. */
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

	/** The signed-out page knows these notes only, and never says to which address. */
	public static function render_login_note(): void {
		$notes = [ 'pw_asked' => __( 'We sent you an email. Open it and choose your password.', 'tangnest-robotics' ) ] + TR_Profile::link_notes();
		$note  = isset( $_GET[ self::NOTE_ARG ] ) && is_string( $_GET[ self::NOTE_ARG ] ) ? $_GET[ self::NOTE_ARG ] : '';
		if ( isset( $notes[ $note ] ) ) {
			echo '<p class="tr-app__notice' . ( 'mail_bad' === $note ? ' tr-app__notice--bad' : '' ) . '" role="status">' . esc_html( $notes[ $note ] ) . '</p>';
		}
	}

	/** Words only: the parameter carries no data. */
	public static function render_note( WP_User $user ): void {
		$notes = [
			/* translators: %s: the parent's own email address */
			'pw_sent' => sprintf( __( 'We sent an email to %s. Open it and choose your password.', 'tangnest-robotics' ), $user->user_email ),
			'pw_wait' => __( 'We sent you an email a moment ago. Please look for it, also in your spam folder. You can ask again in 5 minutes.', 'tangnest-robotics' ),
			'pw_fail' => __( 'The email could not be sent. Please contact Tangnest.', 'tangnest-robotics' ),
		] + TR_Profile::notes();
		$note = isset( $_GET[ self::NOTE_ARG ] ) && is_string( $_GET[ self::NOTE_ARG ] ) ? $_GET[ self::NOTE_ARG ] : '';
		if ( isset( $notes[ $note ] ) ) {
			echo '<p class="tr-app__notice' . ( in_array( $note, [ 'pw_fail', 'mail_bad', 'edit_no' ], true ) ? ' tr-app__notice--bad' : '' ) . '" role="status">' . esc_html( $notes[ $note ] ) . ( 'pw_fail' === $note ? self::contact_html() : '' ) . '</p>';
		}
	}

	/** The Help phone and WhatsApp from Settings, as links, escaped. '' when none is set. */
	private static function contact_html(): string {
		$contact = TR_App_Data::contact();
		$html    = '';
		if ( '' !== $contact['phone'] ) {
			$html .= ' ' . esc_html__( 'Phone:', 'tangnest-robotics' ) . ' <a class="tr-app__link" href="' . esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $contact['phone'] ) ) . '">' . esc_html( $contact['phone'] ) . '</a>.';
		}
		if ( '' !== $contact['whatsapp'] ) {
			$html .= ' ' . esc_html__( 'WhatsApp:', 'tangnest-robotics' ) . ' <a class="tr-app__link" href="' . esc_url( 'https://wa.me/' . preg_replace( '/\D/', '', $contact['whatsapp'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $contact['whatsapp'] ) . '</a>.';
		}

		return $html;
	}
}
