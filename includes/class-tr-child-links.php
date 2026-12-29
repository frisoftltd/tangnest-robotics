<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * A child's own sign-in link, and a limit on wrong passwords for child
 * accounts (v0.15.2).
 *
 * The link opens the course without a password. It is /p/c/<22 characters>
 * and follows the pattern of TR_Access_Tokens, but is kept apart from it: that
 * class works per family, for the PARENT, and its links die within hours.
 *
 * The secret is never stored. It is calculated from the key in wp-config.php
 * (TR_CHILD_PASSWORD_KEY), the account and a random number, so the dashboard
 * can show the same link again while the database holds only a hash. Without
 * the key there are no links; with another key the old ones stop.
 *
 * Rules that matter:
 *   - url_for() is for the signed-in parent's dashboard only
 *     (TR_Online_Cards). Never staff screens, logs or emails;
 *   - a link signs in one child account of this plugin, nobody else;
 *   - wrong links have their own counter. It can never block a parent's
 *     access link, and a correct child link always works: a whole school can
 *     share one internet address.
 */
class TR_Child_Links {
	const META_HASH    = '_tr_child_link_hash';
	const META_NONCE   = '_tr_child_link_nonce';
	/** Last valid day, Y-m-d in the site's time zone. */
	const META_EXPIRES = '_tr_child_link_expires';

	const VALID_DAYS = 90;
	const QUERY_VAR  = 'tr_child';
	const NOTICE_VAR = 'tr_child_link';

	const MAX_WRONG_LINKS = 30;
	const WINDOW_MINUTES  = 15;
	const BLOCK_MINUTES   = 60;

	const WRONG_IN_A_ROW = 5;
	const WAIT_MINUTES   = 15;
	const WRONG_PER_DAY  = 20;
	const WAIT_CODE      = 'tr_child_wait';

	public function __construct() {
		add_filter( 'query_vars', [ __CLASS__, 'add_query_var' ] );
		add_action( 'init', [ __CLASS__, 'register_rewrite' ], 9 ); // before TR_Parent_Dashboard flushes the rules.
		add_action( 'template_redirect', [ __CLASS__, 'maybe_open' ], 5 ); // before WordPress tidies the address.

		// Every password sign-in goes through wp_authenticate(): the WordPress form, Tutor's, REST and XML-RPC.
		add_filter( 'authenticate', [ __CLASS__, 'hold_back' ], 100, 2 );
		add_action( 'wp_login_failed', [ __CLASS__, 'count_wrong_password' ], 10, 2 );
	}

	// ---------------------------------------------------------------- the link

	private static function token( int $user_id, string $nonce ): string {
		$secret = '' !== $nonce ? TR_Child_Passwords::derive( 'child-link|' . $user_id . '|' . $nonce ) : null;

		return null === $secret ? '' : rtrim( strtr( base64_encode( substr( $secret, 0, 16 ) ), '+/', '-_' ), '=' );
	}

	private static function last_day(): string {
		return TR_Online_Trials::end_date_for( self::VALID_DAYS );
	}

	private static function renew( int $user_id ): void {
		$day = self::last_day();
		if ( $day !== (string) get_user_meta( $user_id, self::META_EXPIRES, true ) ) {
			update_user_meta( $user_id, self::META_EXPIRES, $day );
		}
	}

	/**
	 * The child's link, made when there is none and good for another 90 days.
	 * For the parent's dashboard only. '' when there can be none: no key, no
	 * dashboard page, or an account a link would not sign in.
	 */
	public static function url_for( WP_User $child ): string {
		$dashboard = TR_Parent_Dashboard::get_url();
		if ( '' === $dashboard || null === self::family_of( $child ) ) {
			return '';
		}

		$token = self::token( (int) $child->ID, (string) get_user_meta( $child->ID, self::META_NONCE, true ) );
		if ( '' === $token || ! hash_equals( hash( 'sha256', $token ), (string) get_user_meta( $child->ID, self::META_HASH, true ) ) ) {
			$nonce = bin2hex( random_bytes( 16 ) );
			$token = self::token( (int) $child->ID, $nonce );
			if ( '' === $token ) {
				return '';
			}
			update_user_meta( $child->ID, self::META_NONCE, $nonce );
			update_user_meta( $child->ID, self::META_HASH, hash( 'sha256', $token ) );
		}
		self::renew( (int) $child->ID );

		return '' === get_option( 'permalink_structure' )
			? add_query_arg( self::QUERY_VAR, $token, $dashboard )
			: home_url( '/' . TR_Parent_Dashboard::short_link_base() . '/c/' . $token );
	}

	/** The family whose course this account may open by link, or NULL: not a child of ours, withdrawn, or the family is closed. */
	private static function family_of( WP_User $child ): ?object {
		if ( ! TR_Child_Passwords::is_plugin_child( (int) $child->ID ) || TR_Access_Tokens::user_is_privileged( $child ) ) {
			return null;
		}

		$student = TR_Students::get( (int) get_user_meta( $child->ID, TR_Online::META_CHILD_STUDENT, true ) );
		$family  = TR_Families::get( (int) get_user_meta( $child->ID, TR_Online::META_CHILD_FAMILY, true ) );
		if ( null === $student || null === $family || 'active' !== $student->status || 'active' !== $family->status
			|| (int) $student->family_id !== (int) $family->id || (int) $student->wp_user_id !== (int) $child->ID
			|| ! TR_Families::is_online( $family ) ) {
			return null;
		}

		return $family;
	}

	/** The old link stops for good. The next dashboard view makes a new one. */
	public static function forget( int $user_id ): void {
		foreach ( [ self::META_HASH, self::META_NONCE, self::META_EXPIRES ] as $key ) {
			delete_user_meta( $user_id, $key );
		}
	}

	/** Staff, family screen: all links of the family stop and its children are signed out. Returns how many children. */
	public static function stop_family( object $family, int $staff_id ): int {
		$stopped = 0;
		foreach ( TR_Students::get_list( [ 'family_id' => (int) $family->id, 'per_page' => 50 ] ) as $student ) {
			$user_id = (int) ( $student->wp_user_id ?? 0 );
			if ( ! TR_Child_Passwords::is_plugin_child( $user_id ) || (int) get_user_meta( $user_id, TR_Online::META_CHILD_FAMILY, true ) !== (int) $family->id ) {
				continue;
			}
			self::forget( $user_id );
			WP_Session_Tokens::get_instance( $user_id )->destroy_all();
			$stopped++;
		}

		TR_Logger::info( 'Child sign-in links stopped by staff', [ 'family_id' => (int) $family->id, 'children' => $stopped ] );
		TR_Family_Events::record( (int) $family->id, 'child_links_stopped', __( 'Children\'s sign-in links stopped, children signed out', 'tangnest-robotics' ), null, null, $staff_id );

		return $stopped;
	}

	// ------------------------------------------------------------- opening one

	public static function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/** /p/c/<token>, next to the parent links' /p/<token>. TR_Parent_Dashboard flushes the rules once per version. */
	public static function register_rewrite(): void {
		$page_id = (int) get_option( TR_Parent_Dashboard::OPTION_PAGE_ID, 0 );
		$slug    = $page_id > 0 ? (string) get_post_field( 'post_name', $page_id ) : '';
		if ( '' !== $slug ) {
			add_rewrite_rule( '^' . TR_Parent_Dashboard::short_link_base() . '/c/(' . TR_Parent_Dashboard::SHORT_TOKEN_PATTERN . ')/?$', 'index.php?pagename=' . $slug . '&' . self::QUERY_VAR . '=$matches[1]', 'top' );
		}
	}

	/** The child this link signs in, or NULL. A link that is too old, stopped or from another key is simply wrong. */
	private static function child_for( string $token ): ?WP_User {
		if ( 1 !== preg_match( '/^' . TR_Parent_Dashboard::SHORT_TOKEN_PATTERN . '$/D', $token ) ) {
			return null;
		}

		global $wpdb;
		$user_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", [ self::META_HASH, hash( 'sha256', $token ) ] ) );
		$child   = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $child
			|| ! hash_equals( self::token( $user_id, (string) get_user_meta( $user_id, self::META_NONCE, true ) ), $token )
			|| (string) get_user_meta( $user_id, self::META_EXPIRES, true ) < TR_Online_Trials::today()
			|| null === self::family_of( $child ) ) {
			return null;
		}

		return $child;
	}

	public static function maybe_open(): void {
		$token = $_GET[ self::QUERY_VAR ] ?? get_query_var( self::QUERY_VAR, '' );
		$token = is_string( $token ) ? sanitize_text_field( wp_unslash( $token ) ) : '';
		$page  = (int) get_option( TR_Parent_Dashboard::OPTION_PAGE_ID, 0 );
		if ( '' === $token || $page <= 0 || ! is_page( $page ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();

		// A chat app fetching a preview, or a browser loading ahead, must not sign anybody in or out.
		if ( TR_Parent_Dashboard::is_link_previewer_request() || self::is_prefetch() ) {
			return;
		}

		// Never replace a staff member's session.
		$current = wp_get_current_user();
		if ( $current->ID > 0 && TR_Access_Tokens::user_is_privileged( $current ) ) {
			self::back_with_notice( 'staff' );
		}

		$child = self::child_for( $token );
		if ( null === $child ) {
			self::count_wrong_link();
			self::back_with_notice( 'old' );
		}

		if ( (int) $current->ID !== (int) $child->ID ) {
			if ( $current->ID > 0 ) {
				wp_logout();
			}
			self::sign_in( $child );
		}
		self::renew( (int) $child->ID );
		TR_Logger::info( 'Child sign-in link used', [ 'user_id' => (int) $child->ID ] );

		$family  = self::family_of( $child );
		$package = $family && ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$course  = $package && (int) ( $package->tutor_course_id ?? 0 ) > 0 ? get_permalink( (int) $package->tutor_course_id ) : '';
		wp_safe_redirect( $course ?: TR_Parent_Dashboard::get_url() );
		exit;
	}

	private static function is_prefetch(): bool {
		foreach ( [ 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_MOZ', 'HTTP_X_PURPOSE' ] as $header ) {
			if ( isset( $_SERVER[ $header ] ) && 1 === preg_match( '/prefetch|prerender|preview/i', (string) $_SERVER[ $header ] ) ) {
				return true;
			}
		}

		return false;
	}

	/** WordPress's own "remember me" is 14 days; a child's link keeps the device signed in for 90. */
	private static function sign_in( WP_User $child ): void {
		$length = static function (): int {
			return self::VALID_DAYS * DAY_IN_SECONDS;
		};
		wp_set_current_user( $child->ID );
		add_filter( 'auth_cookie_expiration', $length, 999 );
		wp_set_auth_cookie( $child->ID, true );
		remove_filter( 'auth_cookie_expiration', $length, 999 );
	}

	/** To the bare dashboard address, so that no link stays in the address bar. */
	private static function back_with_notice( string $why ): void {
		wp_safe_redirect( add_query_arg( self::NOTICE_VAR, $why, TR_Parent_Dashboard::get_url() ) );
		exit;
	}

	public static function old_link_message(): string {
		return __( 'This link does not work any more. Ask your parent to open the dashboard and send it again.', 'tangnest-robotics' );
	}

	/** Words only: the parameter carries no data and gives no access. */
	public static function render_notice(): void {
		$messages = [
			'old'   => self::old_link_message(),
			'staff' => __( 'You are signed in as Tangnest staff. Sign out first, then open the child\'s link again.', 'tangnest-robotics' ),
		];
		$why = isset( $_GET[ self::NOTICE_VAR ] ) && is_string( $_GET[ self::NOTICE_VAR ] ) ? $_GET[ self::NOTICE_VAR ] : '';
		if ( isset( $messages[ $why ] ) ) {
			echo '<p class="tr-dashboard__notice tr-dashboard__notice--dead" role="alert">' . esc_html( $messages[ $why ] ) . '</p>';
		}
	}

	/** Only wrong links come here. After too many, this address gets a bare answer for an hour; correct links still work. */
	private static function count_wrong_link(): void {
		$ip = TR_Access_Tokens::client_ip();
		if ( '' === $ip ) {
			return;
		}

		$blocked = 'tr_clb_' . md5( $ip );
		if ( ! get_transient( $blocked ) ) {
			$key   = 'tr_clf_' . md5( $ip );
			$count = (int) get_transient( $key ) + 1;
			set_transient( $key, $count, self::WINDOW_MINUTES * MINUTE_IN_SECONDS );
			if ( $count < self::MAX_WRONG_LINKS ) {
				return;
			}
			delete_transient( $key );
			set_transient( $blocked, 1, self::BLOCK_MINUTES * MINUTE_IN_SECONDS );
			TR_Logger::error( 'Many wrong child sign-in links from one address' );
		}
		wp_die( esc_html( self::old_link_message() ), '', [ 'response' => 429 ] );
	}

	// ------------------------------------------- wrong passwords, children only

	/** @param mixed $username What was typed: the username, or the account's email address. */
	private static function child_id_of( $username ): int {
		$user = is_string( $username ) && '' !== $username ? ( get_user_by( 'login', $username ) ?: get_user_by( 'email', $username ) ) : false;

		return $user && TR_Child_Passwords::is_plugin_child( (int) $user->ID ) ? (int) $user->ID : 0;
	}

	/** @return array{row:int, day:string, total:int, until:int} */
	private static function wrong( int $user_id ): array {
		$saved = get_transient( 'tr_cpw_' . $user_id );
		$saved = ( is_array( $saved ) ? $saved : [] ) + [ 'row' => 0, 'day' => '', 'total' => 0, 'until' => 0 ];
		if ( TR_Online_Trials::today() !== $saved['day'] ) {
			$saved = [ 'day' => TR_Online_Trials::today(), 'total' => 0 ] + $saved;
		}

		return $saved;
	}

	/**
	 * The last word on a password sign-in. While a child account has to wait,
	 * the right password is refused too, with the same answer. The link still works.
	 *
	 * @param mixed $user WP_User, WP_Error or NULL
	 */
	public static function hold_back( $user, $username ) {
		$child_id = self::child_id_of( $username );
		if ( 0 === $child_id ) {
			return $user;
		}

		$wrong = self::wrong( $child_id );
		if ( $wrong['until'] > time() ) {
			return new WP_Error( self::WAIT_CODE, $wrong['total'] >= self::WRONG_PER_DAY
				? __( 'Too many wrong passwords today. Try again tomorrow, or ask your parent to open the dashboard.', 'tangnest-robotics' )
				: __( 'Too many wrong passwords. Wait 15 minutes, or ask your parent to open the dashboard.', 'tangnest-robotics' ) );
		}
		if ( $user instanceof WP_User && $wrong['row'] > 0 ) {
			set_transient( 'tr_cpw_' . $child_id, [ 'row' => 0 ] + $wrong, DAY_IN_SECONDS );
		}

		return $user;
	}

	public static function count_wrong_password( $username, $error = null ): void {
		if ( is_wp_error( $error ) && self::WAIT_CODE === $error->get_error_code() ) {
			return; // Already waiting: trying again does not make it longer.
		}
		$child_id = self::child_id_of( $username );
		if ( 0 === $child_id ) {
			return;
		}

		$wrong = self::wrong( $child_id );
		$wrong['row']++;
		$wrong['total']++;
		if ( $wrong['total'] >= self::WRONG_PER_DAY ) {
			$wrong['until'] = current_datetime()->modify( 'tomorrow' )->getTimestamp();
			$wrong['row']   = 0;
		} elseif ( $wrong['row'] >= self::WRONG_IN_A_ROW ) {
			$wrong['until'] = time() + self::WAIT_MINUTES * MINUTE_IN_SECONDS;
			$wrong['row']   = 0;
		}
		set_transient( 'tr_cpw_' . $child_id, $wrong, DAY_IN_SECONDS );
	}

	/** After "Get a new password". */
	public static function clear_wrong_passwords( int $user_id ): void {
		delete_transient( 'tr_cpw_' . $user_id );
	}
}
