<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * [tangnest_camp_registration] — the public holiday-camp form (v0.12.0),
 * and the handler behind it. This is the first public WRITE path the
 * plugin has ever had: anyone on the internet can reach it and it creates
 * WordPress users and database rows. So:
 *
 *   - It has an off switch that does not need a page edited
 *     (settings()['enabled'], default OFF). Disabled, the shortcode
 *     renders nothing and the handler refuses.
 *   - Baseline abuse protection, no third-party dependency: an off-screen
 *     honeypot, a signed-timestamp time check, a per-IP rate limit and a
 *     WordPress nonce. Honeypot and time-check failures are discarded
 *     SILENTLY — the bot is shown the same "received" page as a real
 *     success, so it never learns it was caught. Every submission, caught
 *     or not, is logged with a truncated IP and its outcome.
 *   - Nothing a client submits is trusted: the camp package is re-checked
 *     against the qualifying list, the price is recomputed server-side
 *     from the package's price table, and the phone, email and children
 *     are validated again here regardless of what the browser enforced.
 *
 * The next step if this baseline proves insufficient is the already-
 * installed captcha-code-authentication plugin; deliberately not wired in
 * yet (see README).
 *
 * Registration creates a user, a camp-type family (billing_day NULL),
 * its children and exactly ONE invoice in a single transaction —
 * rolled back entirely on any failure. A user with no family, or a family
 * with no invoice, is worse than a clear error message.
 */
class TR_Camp_Registration {
	const SHORTCODE        = 'tangnest_camp_registration';
	const OPTION           = 'tangnest_robotics_camp_registration';
	const NONCE_ACTION     = 'tr_camp_register';
	const HONEYPOT_FIELD   = 'company_website';
	const TIME_FIELD       = 'tr_camp_ts';

	const MIN_FILL_SECONDS = 3;
	const MAX_FORM_AGE     = 2 * DAY_IN_SECONDS;

	const RATE_LIMIT_MAX    = 5;
	const RATE_LIMIT_WINDOW = HOUR_IN_SECONDS;

	/** Per-request state shared between the POST handler and the shortcode render. */
	private static array $state = [];

	public function __construct() {
		add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
		add_action( 'template_redirect', [ $this, 'maybe_redirect_signed_in_parent' ], 5 );
		add_action( 'template_redirect', [ $this, 'maybe_handle_submit' ], 6 );
		add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_assets' ] );
	}

	// ---------------------------------------------------------------- settings

	public static function settings(): array {
		$saved = get_option( self::OPTION, [] );
		$saved = is_array( $saved ) ? $saved : [];

		return [
			'enabled'      => ! empty( $saved['enabled'] ),
			'page_id'      => absint( $saved['page_id'] ?? 0 ),
			'notify_email' => isset( $saved['notify_email'] ) && is_email( $saved['notify_email'] ) ? $saved['notify_email'] : '',
		];
	}

	public static function is_enabled(): bool {
		return self::settings()['enabled'];
	}

	public static function notify_email(): string {
		$email = self::settings()['notify_email'];

		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	public static function registration_url(): string {
		$page_id = self::settings()['page_id'];
		$url     = $page_id > 0 ? get_permalink( $page_id ) : '';

		return $url ? $url : home_url( '/' );
	}

	private function is_registration_page(): bool {
		$page_id = self::settings()['page_id'];

		return $page_id > 0 && is_page( $page_id );
	}

	public function maybe_enqueue_assets(): void {
		if ( ! $this->is_registration_page() && ! $this->current_post_has_shortcode() ) {
			return;
		}

		self::enqueue_style();
	}

	private function current_post_has_shortcode(): bool {
		$post = function_exists( 'get_post' ) ? get_post() : null;

		return $post && isset( $post->post_content ) && has_shortcode( (string) $post->post_content, self::SHORTCODE );
	}

	private static function enqueue_style(): void {
		wp_enqueue_style(
			'tangnest-robotics-camp-registration',
			TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/css/camp-registration.css',
			[],
			TANGNEST_ROBOTICS_VERSION
		);
	}

	// ------------------------------------------------------- signed-in parents

	/**
	 * A visitor already signed in who already has a family has nothing to
	 * register for — send them to their dashboard instead. Done on
	 * template_redirect (before any output) so it is a real redirect.
	 */
	public function maybe_redirect_signed_in_parent(): void {
		if ( ! self::is_enabled() || ! $this->is_registration_page() || ! is_user_logged_in() ) {
			return;
		}

		if ( null === TR_Families::get_by_user( get_current_user_id() ) ) {
			return;
		}

		$dashboard_url = TR_Parent_Dashboard::get_url();
		if ( '' === $dashboard_url ) {
			return;
		}

		wp_safe_redirect( $dashboard_url );
		exit;
	}

	// ------------------------------------------------------------ abuse protection

	private static function client_ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Last IPv4 octet / last IPv6 groups zeroed — what gets logged. The
	 * rate-limit bucket itself keys on the full address.
	 */
	public static function truncate_ip( string $ip ): string {
		if ( '' === $ip ) {
			return '';
		}

		if ( false !== strpos( $ip, '.' ) ) {
			$parts    = explode( '.', $ip );
			$parts[3] = '0';
			return implode( '.', $parts );
		}

		if ( false !== strpos( $ip, ':' ) ) {
			return implode( ':', array_slice( explode( ':', $ip ), 0, 4 ) ) . '::';
		}

		return '';
	}

	/**
	 * The timestamped token the time check reads: "<unix time>.<HMAC>".
	 * Signed with the site's nonce salt, so a bot cannot rewrite it to look
	 * older than it is the way it could a plain hidden timestamp field —
	 * it can only replay a genuine old token, which the rate limit covers.
	 */
	public static function make_time_token( ?int $timestamp = null ): string {
		$timestamp = $timestamp ?? time();

		return $timestamp . '.' . substr( hash_hmac( 'sha256', 'tr_camp_ts|' . $timestamp, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * Seconds since the form was rendered, or NULL when the token is
	 * missing, malformed or its signature does not verify.
	 */
	public static function time_token_age( $token, ?int $now = null ): ?int {
		if ( ! is_string( $token ) || ! preg_match( '/^(\d{9,11})\.([a-f0-9]{32})$/', $token, $m ) ) {
			return null;
		}

		$expected = substr( hash_hmac( 'sha256', 'tr_camp_ts|' . $m[1], wp_salt( 'nonce' ) ), 0, 32 );
		if ( ! hash_equals( $expected, $m[2] ) ) {
			return null;
		}

		return ( $now ?? time() ) - (int) $m[1];
	}

	private static function rate_limit_key(): string {
		return 'tr_camp_rl_' . md5( self::client_ip() );
	}

	public static function is_rate_limited(): bool {
		$bucket = get_transient( self::rate_limit_key() );

		return is_array( $bucket ) && (int) $bucket['count'] >= self::RATE_LIMIT_MAX;
	}

	/**
	 * Fixed window: the first hit starts an hour, later hits do not extend
	 * it — "5 per hour", not "3 in any rolling hour".
	 */
	private static function record_submission_for_rate_limit(): void {
		$key    = self::rate_limit_key();
		$bucket = get_transient( $key );
		$now    = time();

		if ( ! is_array( $bucket ) || ( $bucket['started'] + self::RATE_LIMIT_WINDOW ) <= $now ) {
			$bucket = [ 'count' => 0, 'started' => $now ];
		}

		$bucket['count']++;
		set_transient( $key, $bucket, max( 1, $bucket['started'] + self::RATE_LIMIT_WINDOW - $now ) );
	}

	/**
	 * One line per submission, accepted or not — when this form is abused,
	 * this log is how anyone finds out. Truncated IP only.
	 */
	private static function log_submission( string $outcome, array $extra = [], string $level = 'info' ): void {
		$context = array_merge( [ 'ip' => self::truncate_ip( self::client_ip() ), 'outcome' => $outcome ], $extra );
		$message = 'Camp registration submission';

		if ( 'warning' === $level ) {
			TR_Logger::warning( $message, $context );
		} elseif ( 'error' === $level ) {
			TR_Logger::error( $message, $context );
		} else {
			TR_Logger::info( $message, $context );
		}
	}

	// ----------------------------------------------------------------- handler

	public function maybe_handle_submit(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['tr_camp_register'] ) ) {
			return;
		}

		if ( ! self::is_enabled() ) {
			self::log_submission( 'refused_disabled', [], 'warning' );
			wp_die( esc_html__( 'Camp registration is not open at the moment.', 'tangnest-robotics' ), '', [ 'response' => 403 ] );
		}

		// 1. Honeypot — silently discarded, shown the normal "received" page.
		if ( isset( $_POST[ self::HONEYPOT_FIELD ] ) && '' !== trim( (string) wp_unslash( $_POST[ self::HONEYPOT_FIELD ] ) ) ) {
			self::log_submission( 'discarded_honeypot' );
			self::record_submission_for_rate_limit(); // bots count
			self::redirect_received();
		}

		// 2. Time check — a missing/forged token, or one under 3 seconds
		// old, is discarded the same silent way.
		$age = self::time_token_age( isset( $_POST[ self::TIME_FIELD ] ) ? wp_unslash( $_POST[ self::TIME_FIELD ] ) : '' );
		if ( null === $age ) {
			self::log_submission( 'discarded_bad_time_token' );
			self::record_submission_for_rate_limit(); // bots count
			self::redirect_received();
		}
		if ( $age < self::MIN_FILL_SECONDS ) {
			self::log_submission( 'discarded_too_fast', [ 'seconds' => $age ] );
			self::record_submission_for_rate_limit(); // bots count
			self::redirect_received();
		}

		// 3. Nonce (and a form left open for days).
		if ( $age > self::MAX_FORM_AGE || ! wp_verify_nonce( isset( $_POST['tr_camp_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['tr_camp_nonce'] ) ) : '', self::NONCE_ACTION ) ) {
			self::log_submission( 'rejected_expired_or_bad_nonce' );
			self::$state = [
				'general' => __( 'This form has expired. Please reload the page and try again.', 'tangnest-robotics' ),
				'values'  => self::posted_values(),
			];
			return;
		}

		// 4. Rate limit — refuses once the allowance is used. Only bot
		// discards (above) and submissions that create a family (below)
		// consume it; a parent's validation mistakes never do.
		if ( self::is_rate_limited() ) {
			self::log_submission( 'rejected_rate_limited', [], 'warning' );
			self::$state = [
				'general'      => __( 'Please try again later.', 'tangnest-robotics' ),
				'rate_limited' => true,
				'values'       => self::posted_values(),
			];
			return;
		}

		// 5. Validate, then create.
		$result = self::process( self::posted_values() );

		if ( ! empty( $result['errors'] ) ) {
			self::log_submission( 'rejected_validation', [ 'fields' => implode( ',', array_keys( $result['errors'] ) ) ] );
			self::$state = [ 'errors' => $result['errors'], 'values' => self::posted_values() ];
			return;
		}

		self::record_submission_for_rate_limit();
		self::log_submission( 'accepted', [ 'family_id' => $result['family_id'] ] );

		$dashboard_url = TR_Parent_Dashboard::get_url();
		if ( '' === $dashboard_url ) {
			self::redirect_received();
		}

		wp_safe_redirect( $dashboard_url );
		exit;
	}

	private static function redirect_received(): void {
		wp_safe_redirect( add_query_arg( 'tr_camp_received', '1', self::registration_url() ) );
		exit;
	}

	private static function posted_values(): array {
		$children = [];
		$raw      = isset( $_POST['children'] ) && is_array( $_POST['children'] ) ? wp_unslash( $_POST['children'] ) : [];

		foreach ( array_slice( $raw, 0, TR_Programs::REGISTRATION_MAX_CHILDREN + 5 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$children[] = [
				'first_name' => sanitize_text_field( $row['first_name'] ?? '' ),
				'last_name'  => sanitize_text_field( $row['last_name'] ?? '' ),
			];
		}

		return [
			'first_name' => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
			'last_name'  => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
			'email'      => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'phone'      => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'camp_id'    => isset( $_POST['camp_id'] ) ? absint( $_POST['camp_id'] ) : 0,
			'children'   => $children,
		];
	}

	// -------------------------------------------------------------- validation

	/**
	 * Server-side validation. Pure of side effects beyond reading the
	 * database (email_exists, the qualifying camp list), so it can be
	 * tested on its own.
	 *
	 * @return array{errors: array<string,string>, clean: array}
	 */
	public static function validate( array $values ): array {
		$errors = [];
		$clean  = [];

		$clean['first_name'] = trim( (string) ( $values['first_name'] ?? '' ) );
		$clean['last_name']  = trim( (string) ( $values['last_name'] ?? '' ) );
		if ( '' === $clean['first_name'] || '' === $clean['last_name'] ) {
			$errors['parent_name'] = __( 'Please enter your first and last name.', 'tangnest-robotics' );
		} elseif ( mb_strlen( $clean['first_name'] ) > 60 || mb_strlen( $clean['last_name'] ) > 60 ) {
			$errors['parent_name'] = __( 'Names must be 60 characters or fewer.', 'tangnest-robotics' );
		}

		$clean['email'] = (string) ( $values['email'] ?? '' );
		if ( ! is_email( $clean['email'] ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'tangnest-robotics' );
		} elseif ( email_exists( $clean['email'] ) ) {
			// Deliberately says nothing about what kind of account it is.
			$errors['email'] = __( 'An account already exists for this email. Please contact Tangnest and we\'ll add your children to it.', 'tangnest-robotics' );
		}

		$clean['phone'] = self::normalize_phone( (string) ( $values['phone'] ?? '' ) );
		if ( ! self::is_valid_phone( $clean['phone'] ) ) {
			$errors['phone'] = __( 'Phone must be the full international number, starting with + and the country code — e.g. +250788123456.', 'tangnest-robotics' );
		}

		$clean['children'] = [];
		$child_error       = '';
		foreach ( (array) ( $values['children'] ?? [] ) as $row ) {
			$first = trim( (string) ( $row['first_name'] ?? '' ) );
			$last  = trim( (string) ( $row['last_name'] ?? '' ) );

			if ( '' === $first && '' === $last ) {
				continue;
			}
			if ( '' === $first || '' === $last ) {
				$child_error = __( 'Each child needs both a first and a last name.', 'tangnest-robotics' );
				continue;
			}
			if ( mb_strlen( $first ) > 60 || mb_strlen( $last ) > 60 ) {
				$child_error = __( 'Names must be 60 characters or fewer.', 'tangnest-robotics' );
				continue;
			}
			$clean['children'][] = [ 'first_name' => $first, 'last_name' => $last ];
		}

		if ( '' !== $child_error ) {
			$errors['children'] = $child_error;
		} elseif ( empty( $clean['children'] ) ) {
			$errors['children'] = __( 'Please add at least one child.', 'tangnest-robotics' );
		} elseif ( count( $clean['children'] ) > TR_Programs::REGISTRATION_MAX_CHILDREN ) {
			$errors['children'] = sprintf(
				/* translators: %d: maximum number of children */
				__( 'You can register up to %d children here. Please contact Tangnest for larger groups.', 'tangnest-robotics' ),
				TR_Programs::REGISTRATION_MAX_CHILDREN
			);
		}

		// The package is re-checked against the qualifying list — the
		// submitted ID alone is never trusted.
		$clean['camp'] = null;
		$camp_id       = absint( $values['camp_id'] ?? 0 );
		foreach ( TR_Programs::get_registration_packages() as $camp ) {
			if ( (int) $camp->id === $camp_id ) {
				$clean['camp'] = $camp;
				break;
			}
		}
		if ( null === $clean['camp'] ) {
			$errors['camp_id'] = __( 'Please choose one of the packages listed.', 'tangnest-robotics' );
		}

		$clean['amount'] = null;
		if ( null !== $clean['camp'] && ! empty( $clean['children'] ) && ! isset( $errors['children'] ) ) {
			$clean['amount'] = TR_Families::price_for_child_count( (int) $clean['camp']->id, count( $clean['children'] ) );
			if ( null === $clean['amount'] || $clean['amount'] <= 0 ) {
				$clean['amount'] = null;
				$errors['children'] = __( 'We can\'t price a registration for that many children online. Please contact Tangnest.', 'tangnest-robotics' );
			}
		}

		return [ 'errors' => $errors, 'clean' => $clean ];
	}

	/** Same cleaning the admin family form applies, plus nothing Rwanda-specific. */
	public static function normalize_phone( string $phone ): string {
		return (string) preg_replace( '/[\s\-().]/', '', $phone );
	}

	public static function is_valid_phone( string $normalized ): bool {
		return 1 === preg_match( '/^\+[1-9]\d{7,14}$/', $normalized );
	}

	// ----------------------------------------------------------------- creation

	/**
	 * Validate, then create everything in one transaction.
	 *
	 * @return array{errors: array<string,string>, family_id: int, user_id: int, invoice_id: int}
	 */
	public static function process( array $values ): array {
		$validated = self::validate( $values );
		if ( ! empty( $validated['errors'] ) ) {
			return [ 'errors' => $validated['errors'], 'family_id' => 0, 'user_id' => 0, 'invoice_id' => 0 ];
		}

		$created = self::create_registration( $validated['clean'] );
		if ( null === $created ) {
			return [
				'errors'     => [ 'general' => __( 'Something went wrong on our side and nothing was saved. Please try again in a moment, or contact Tangnest.', 'tangnest-robotics' ) ],
				'family_id'  => 0,
				'user_id'    => 0,
				'invoice_id' => 0,
			];
		}

		return array_merge( [ 'errors' => [] ], $created );
	}

	/**
	 * User + family + children + ONE invoice, or nothing. Returns NULL
	 * (after a full ROLLBACK) on any failure.
	 */
	private static function create_registration( array $clean ): ?array {
		global $wpdb;

		$camp      = $clean['camp'];
		$amount    = (float) $clean['amount'];
		$today     = current_time( 'Y-m-d' );

		// v0.12.2: the family's dates come from the package's duration
		// (one month when it has none), not from any camp dates.
		[ $start_date, $end_date ] = TR_Programs::registration_dates( $camp, $today );

		$user_id   = 0;
		$family_id = 0;

		$wpdb->query( 'START TRANSACTION' );

		try {
			$display_name = trim( $clean['first_name'] . ' ' . $clean['last_name'] );

			$user_id = wp_insert_user( [
				'user_login'   => self::generate_username( $clean['email'] ),
				'user_email'   => $clean['email'],
				'user_pass'    => wp_generate_password( 20, true, true ),
				'first_name'   => $clean['first_name'],
				'last_name'    => $clean['last_name'],
				'display_name' => $display_name,
				'role'         => 'subscriber',
			] );
			if ( is_wp_error( $user_id ) ) {
				throw new RuntimeException( 'user: ' . $user_id->get_error_message() );
			}

			update_user_meta( $user_id, 'phone_number', $clean['phone'] );
			update_user_meta( $user_id, 'parent_name', $display_name );
			update_user_meta( $user_id, 'parent_email', $clean['email'] );

			// Camp family: billing_day deliberately NULL (see
			// TR_Families::billing_day_fragment()) — a camp has no billing
			// day, and NULL is a second line of defence against the daily
			// generator ever picking it up. monthly_amount holds the camp
			// TOTAL, despite the column name.
			$family_id = TR_Families::insert( [
				'parent_user_id'     => $user_id,
				'family_type'        => TR_Families::camp_type(),
				'package_id'         => (int) $camp->id,
				'monthly_amount'     => $amount,
				'months_paid'        => 0,
				'currency'           => 'RWF',
				'billing_day'        => null,
				'program_start_date' => $start_date,
				'program_end_date'   => $end_date,
				'status'             => 'active',
			] );

			$family = $family_id > 0 ? TR_Families::get( $family_id ) : null;
			if ( null === $family || (int) $family->parent_user_id !== (int) $user_id || ! TR_Families::is_camp( $family ) || null !== $family->billing_day ) {
				throw new RuntimeException( 'family not created as a camp family' );
			}

			foreach ( $clean['children'] as $child ) {
				$student_id = TR_Students::insert( [
					'family_id'  => $family_id,
					'first_name' => $child['first_name'],
					'last_name'  => $child['last_name'],
					'status'     => 'active',
				] );
				if ( $student_id <= 0 ) {
					throw new RuntimeException( 'child insert failed' );
				}
			}

			$snapshot = [];
			foreach ( $clean['children'] as $child ) {
				$snapshot[] = [
					'student_name' => trim( $child['first_name'] . ' ' . $child['last_name'] ),
					'package_name' => $camp->name,
					'month_number' => null,
					'months_total' => null,
				];
			}

			$invoice_id = TR_Invoices::insert( [
				'family_id'        => $family_id,
				'period'           => substr( $end_date, 0, 7 ),
				'period_start'     => $start_date,
				'period_end'       => $end_date,
				'amount'           => $amount,
				'currency'         => 'RWF',
				'status'           => 'pending',
				'due_date'         => $today,
				'issued_at'        => current_time( 'mysql' ),
				'student_snapshot' => $snapshot,
			] );
			if ( $invoice_id <= 0 ) {
				throw new RuntimeException( 'invoice insert failed' );
			}

			$child_count = count( $clean['children'] );

			TR_Family_Events::record(
				$family_id,
				'camp_registered',
				sprintf(
					/* translators: 1: camp name, 2: camp dates, 3: child count, 4: total */
					__( 'Registered online for %1$s (%2$s) — %3$d child(ren), %4$s RWF', 'tangnest-robotics' ),
					$camp->name,
					TR_Programs::format_date_range( $start_date, $end_date ),
					$child_count,
					number_format( $amount, 0 )
				),
				null,
				(string) $camp->id
			);
			foreach ( $clean['children'] as $child ) {
				TR_Family_Events::record( $family_id, 'child_added', sprintf( /* translators: %s: child's full name */ __( '%s added', 'tangnest-robotics' ), trim( $child['first_name'] . ' ' . $child['last_name'] ) ) );
			}
			TR_Family_Events::record(
				$family_id,
				'invoice_created',
				sprintf(
					/* translators: 1: camp name, 2: amount */
					__( 'Camp invoice created for %1$s (%2$s RWF)', 'tangnest-robotics' ),
					$camp->name,
					number_format( $amount, 0 )
				),
				null,
				(string) $invoice_id
			);

			$wpdb->query( 'COMMIT' );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			if ( is_int( $user_id ) && $user_id > 0 ) {
				// The row is gone with the rollback; drop WordPress's cached copy too.
				clean_user_cache( (int) $user_id );
			}

			TR_Logger::error( 'Camp registration rolled back', [
				'ip'     => self::truncate_ip( self::client_ip() ),
				'reason' => $e->getMessage(),
			] );

			return null;
		}

		// Everything below is after the commit: a failed email must never
		// undo a registration that has genuinely happened.
		$user = get_userdata( (int) $user_id );

		$token = TR_Message_Tokens::get_or_generate( $family_id );
		if ( '' === $token ) {
			TR_Logger::error( 'Camp registration: could not mint a message token', [ 'family_id' => $family_id ] );
		}

		wp_set_current_user( (int) $user_id );
		wp_set_auth_cookie( (int) $user_id, true );

		// The registration is committed and the parent is signed in above;
		// nothing a notification does may stop the success return (and so
		// the redirect to the dashboard). wp_mail() failing returns false
		// and is already logged; this catches an exception thrown while
		// building or sending either email.
		try {
			if ( $user ) {
				TR_Notifications::maybe_send_welcome_email( (int) $user_id, $family_id );
				self::notify_admin( $user, $camp, $clean, $amount, $family_id );
			}
		} catch ( Throwable $e ) {
			TR_Logger::error( 'Camp registration: notification failed after commit', [
				'family_id' => $family_id,
				'user_id'   => (int) $user_id,
				'reason'    => $e->getMessage(),
			] );
		}

		return [ 'family_id' => $family_id, 'user_id' => (int) $user_id, 'invoice_id' => $invoice_id ];
	}

	private static function generate_username( string $email ): string {
		$base = sanitize_user( current( explode( '@', $email ) ), true );
		if ( '' === $base ) {
			$base = 'parent';
		}

		$username = $base;
		$i        = 1;
		while ( username_exists( $username ) ) {
			$username = $base . $i;
			$i++;
		}

		return $username;
	}

	/**
	 * Everything parent-supplied is escaped — this email is built from
	 * public form input.
	 */
	private static function notify_admin( WP_User $user, object $camp, array $clean, float $amount, int $family_id ): void {
		$children = array_map( static function ( $c ) {
			return '<li>' . esc_html( trim( $c['first_name'] . ' ' . $c['last_name'] ) ) . '</li>';
		}, $clean['children'] );

		$camps_url = admin_url( 'admin.php?page=' . TR_Camps::PAGE );

		$body  = '<p>' . esc_html__( 'A new holiday-camp registration just came in.', 'tangnest-robotics' ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Parent:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $user->display_name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Email:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $user->user_email ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Phone:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $clean['phone'] ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Camp:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $camp->name ) . ' (' . esc_html( TR_Programs::format_date_range( ...TR_Programs::registration_dates( $camp, current_time( 'Y-m-d' ) ) ) ) . ')<br>';
		$body .= '<strong>' . esc_html__( 'Total:', 'tangnest-robotics' ) . '</strong> ' . esc_html( number_format( $amount, 0 ) ) . ' RWF — ' . esc_html__( 'invoice issued, awaiting payment', 'tangnest-robotics' ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Children:', 'tangnest-robotics' ) . '</strong></p><ul>' . implode( '', $children ) . '</ul>';
		$body .= '<p><a href="' . esc_url( $camps_url ) . '">' . esc_html__( 'Open Robotics → Camps', 'tangnest-robotics' ) . '</a></p>';

		TR_Notifications::send(
			self::notify_email(),
			sprintf(
				/* translators: 1: parent name, 2: camp name */
				__( 'New camp registration — %1$s, %2$s', 'tangnest-robotics' ),
				$user->display_name,
				$camp->name
			),
			$body
		);
	}

	// -------------------------------------------------------------------- render

	public function render_shortcode(): string {
		self::enqueue_style(); // no-op if already queued; covers builder/widget output
		// v0.12.2: never output nothing. Disabled or no package → a plain
		// message for the visitor; a logged-in admin additionally gets the
		// reason, as an admin notice (never shown to a parent).
		if ( ! self::is_enabled() ) {
			return self::closed_message( __( 'Registration is turned off in Settings.', 'tangnest-robotics' ) );
		}

		if ( isset( $_GET['tr_camp_received'] ) ) {
			return '<div class="tr-camp-reg"><p class="tr-camp-reg__notice tr-camp-reg__notice--ok">'
				. esc_html__( 'Thank you — your registration has been received. Please check your email for the next steps.', 'tangnest-robotics' )
				. '</p></div>';
		}

		// Already signed in with a family: normally redirected before we
		// get here (see maybe_redirect_signed_in_parent()); this is the
		// fallback when no dashboard page is configured.
		if ( is_user_logged_in() && null !== TR_Families::get_by_user( get_current_user_id() ) ) {
			return '<div class="tr-camp-reg"><p class="tr-camp-reg__notice">'
				. esc_html__( 'You already have a Tangnest account — please use your parent dashboard.', 'tangnest-robotics' )
				. '</p></div>';
		}

		$camps = TR_Programs::get_registration_packages();
		if ( empty( $camps ) ) {
			return self::closed_message( __( 'No package is ticked for the registration form. Tick one on a package that is active, fully priced and has a product code.', 'tangnest-robotics' ) );
		}

		ob_start();
		self::render_form( $camps, self::$state );
		return ob_get_clean();
	}

	/**
	 * The "not open" message every closed state shows. Visitors see only
	 * the plain line; a user who can manage options also sees why, in an
	 * admin-notice box — configuration detail never reaches a parent.
	 */
	private static function closed_message( string $admin_reason ): string {
		$html = '<div class="tr-camp-reg"><p class="tr-camp-reg__notice">'
			. esc_html__( 'Registration is not open at the moment.', 'tangnest-robotics' )
			. '</p>';

		if ( current_user_can( 'manage_options' ) ) {
			$html .= '<div class="notice notice-warning inline tr-camp-reg__admin-note"><p><strong>'
				. esc_html__( 'Only you can see this (admin):', 'tangnest-robotics' ) . '</strong> '
				. esc_html( $admin_reason ) . '</p></div>';
		}

		return $html . '</div>';
	}

	/**
	 * The price map the live line reads — computed here with
	 * TR_Families::price_for_child_count(), the same function the server
	 * prices a submission with and the admin family form's totals come
	 * from, for 1..REGISTRATION_MAX_CHILDREN. The JavaScript below only
	 * looks a count up in it; it contains no pricing rules of its own.
	 */
	private static function price_map( object $camp ): array {
		$map = [];
		for ( $n = 1; $n <= TR_Programs::REGISTRATION_MAX_CHILDREN; $n++ ) {
			$price = TR_Families::price_for_child_count( (int) $camp->id, $n );
			if ( null !== $price ) {
				$map[ $n ] = $price;
			}
		}

		return $map;
	}

	private static function render_form( array $camps, array $state ): void {
		$values = $state['values'] ?? [];
		$errors = $state['errors'] ?? [];

		$children = ! empty( $values['children'] ) ? $values['children'] : [ [ 'first_name' => '', 'last_name' => '' ] ];
		$selected = (int) ( $values['camp_id'] ?? 0 );
		if ( 0 === $selected && 1 === count( $camps ) ) {
			$selected = (int) $camps[0]->id;
		}

		$field_error = static function ( string $key ) use ( $errors ): void {
			if ( isset( $errors[ $key ] ) ) {
				echo '<p class="tr-camp-reg__error" role="alert">' . esc_html( $errors[ $key ] ) . '</p>';
			}
		};

		$invalid = static function ( string $key ) use ( $errors ): string {
			return isset( $errors[ $key ] ) ? ' aria-invalid="true"' : '';
		};

		$general = $state['general'] ?? ( $errors['general'] ?? '' );
		?>
		<div class="tr-camp-reg">
			<div class="tr-camp-reg__card">
			<header class="tr-camp-reg__header">
				<h2 class="tr-camp-reg__title"><?php esc_html_e( 'Register for Tangnest Camp', 'tangnest-robotics' ); ?></h2>
				<p class="tr-camp-reg__lead"><?php esc_html_e( 'Fill in your details and your child\'s name. You\'ll go straight to your dashboard, where you can pay.', 'tangnest-robotics' ); ?></p>
			</header>

			<?php if ( '' !== $general ) : ?>
				<p class="tr-camp-reg__notice tr-camp-reg__notice--error" role="alert"><?php echo esc_html( $general ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( self::registration_url() ); ?>" id="tr-camp-reg-form" novalidate>
				<?php wp_nonce_field( self::NONCE_ACTION, 'tr_camp_nonce' ); ?>
				<input type="hidden" name="tr_camp_register" value="1">
				<input type="hidden" name="<?php echo esc_attr( self::TIME_FIELD ); ?>" value="<?php echo esc_attr( self::make_time_token() ); ?>">

				<div class="tr-camp-reg__hp" aria-hidden="true">
					<label for="tr-camp-hp"><?php esc_html_e( 'Leave this field empty', 'tangnest-robotics' ); ?></label>
					<input type="text" id="tr-camp-hp" name="<?php echo esc_attr( self::HONEYPOT_FIELD ); ?>" value="" tabindex="-1" autocomplete="off">
				</div>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Parent / guardian', 'tangnest-robotics' ); ?></legend>
					<div class="tr-camp-reg__row">
						<p>
							<label for="tr-camp-first"><?php esc_html_e( 'First name', 'tangnest-robotics' ); ?></label>
							<input type="text" id="tr-camp-first" name="first_name"<?php echo $invalid( 'parent_name' ); ?> required maxlength="60" autocomplete="given-name" value="<?php echo esc_attr( $values['first_name'] ?? '' ); ?>">
						</p>
						<p>
							<label for="tr-camp-last"><?php esc_html_e( 'Last name', 'tangnest-robotics' ); ?></label>
							<input type="text" id="tr-camp-last" name="last_name"<?php echo $invalid( 'parent_name' ); ?> required maxlength="60" autocomplete="family-name" value="<?php echo esc_attr( $values['last_name'] ?? '' ); ?>">
						</p>
					</div>
					<?php $field_error( 'parent_name' ); ?>
					<p>
						<label for="tr-camp-email"><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></label>
						<input type="email" id="tr-camp-email" name="email"<?php echo $invalid( 'email' ); ?> required autocomplete="email" value="<?php echo esc_attr( $values['email'] ?? '' ); ?>">
						<?php $field_error( 'email' ); ?>
					</p>
					<p>
						<label for="tr-camp-phone"><?php esc_html_e( 'Phone (with country code)', 'tangnest-robotics' ); ?></label>
						<input type="tel" id="tr-camp-phone" name="phone"<?php echo $invalid( 'phone' ); ?> required placeholder="+250788123456" autocomplete="tel" value="<?php echo esc_attr( $values['phone'] ?? '' ); ?>">
						<?php $field_error( 'phone' ); ?>
					</p>
				</fieldset>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Package', 'tangnest-robotics' ); ?></legend>
					<p>
						<label for="tr-camp-select"><?php esc_html_e( 'Which package?', 'tangnest-robotics' ); ?></label>
						<select id="tr-camp-select" name="camp_id"<?php echo $invalid( 'camp_id' ); ?> required>
							<option value=""><?php esc_html_e( '— Select a package —', 'tangnest-robotics' ); ?></option>
							<?php foreach ( $camps as $camp ) : ?>
								<?php
								$prices = self::price_map( $camp );
								$lowest = ! empty( $prices ) ? min( $prices ) : null;
								?>
								<option
									value="<?php echo esc_attr( $camp->id ); ?>"
									data-name="<?php echo esc_attr( $camp->name ); ?>"
									data-prices="<?php echo esc_attr( wp_json_encode( $prices ) ); ?>"
									<?php selected( $selected, (int) $camp->id ); ?>>
									<?php
									echo esc_html( $camp->name );
									if ( null !== $lowest ) {
										echo esc_html( ' — ' . sprintf(
											/* translators: %s: formatted price */
											__( 'from %s RWF', 'tangnest-robotics' ),
											number_format( $lowest, 0 )
										) );
									}
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php $field_error( 'camp_id' ); ?>
					</p>
					<div class="tr-camp-reg__price" id="tr-camp-price" aria-live="polite"></div>
				</fieldset>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Children', 'tangnest-robotics' ); ?></legend>
					<div id="tr-camp-children" class="<?php echo count( $children ) < 2 ? 'is-single' : ''; ?>" data-max="<?php echo esc_attr( TR_Programs::REGISTRATION_MAX_CHILDREN ); ?>">
						<?php foreach ( $children as $i => $child ) : ?>
							<div class="tr-camp-reg__child">
								<input type="text" name="children[<?php echo esc_attr( $i ); ?>][first_name]"<?php echo $invalid( 'children' ); ?> placeholder="<?php esc_attr_e( 'Child\'s first name', 'tangnest-robotics' ); ?>" maxlength="60" value="<?php echo esc_attr( $child['first_name'] ?? '' ); ?>">
								<input type="text" name="children[<?php echo esc_attr( $i ); ?>][last_name]"<?php echo $invalid( 'children' ); ?> placeholder="<?php esc_attr_e( 'Child\'s last name', 'tangnest-robotics' ); ?>" maxlength="60" value="<?php echo esc_attr( $child['last_name'] ?? '' ); ?>">
								<button type="button" class="tr-camp-reg__remove" aria-label="<?php esc_attr_e( 'Remove this child', 'tangnest-robotics' ); ?>">&times;</button>
							</div>
						<?php endforeach; ?>
					</div>
					<?php $field_error( 'children' ); ?>
					<p><button type="button" id="tr-camp-add-child" class="tr-camp-reg__add"><?php esc_html_e( '+ Add another child', 'tangnest-robotics' ); ?></button></p>
				</fieldset>

				<p class="tr-camp-reg__actions"><button type="submit" class="tr-camp-reg__submit" data-busy="<?php esc_attr_e( 'Registering…', 'tangnest-robotics' ); ?>"><?php esc_html_e( 'Register and see my invoice', 'tangnest-robotics' ); ?></button></p>
			</form>
			</div>
		</div>

		<script>
		(function () {
			var form = document.getElementById('tr-camp-reg-form');
			if (!form) { return; }
			var select = document.getElementById('tr-camp-select');
			var box = document.getElementById('tr-camp-children');
			var line = document.getElementById('tr-camp-price');
			var max = parseInt(box.getAttribute('data-max'), 10) || 8;

			function rows() { return box.querySelectorAll('.tr-camp-reg__child'); }
			function filled() {
				var n = 0;
				rows().forEach(function (r) {
					var f = r.querySelectorAll('input');
					if (f[0].value.trim() !== '' && f[1].value.trim() !== '') { n++; }
				});
				return n;
			}
			function fmt(n) { return Number(n).toLocaleString('en-US', {maximumFractionDigits: 0}); }
			function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

			// Reads the server-computed price map — no pricing rules here.
			function update() {
				var opt = select.options[select.selectedIndex];
				if (!opt || !opt.value) { line.innerHTML = ''; return; }
				var prices = {};
				try { prices = JSON.parse(opt.getAttribute('data-prices') || '{}'); } catch (e) {}
				var n = filled();
				var name = esc(opt.getAttribute('data-name'));
				var head = '<span class="tr-camp-reg__price-name">' + name + '</span>';
				if (n < 1) { line.innerHTML = head + '<span class="tr-camp-reg__price-help"><?php echo esc_js( __( 'Add your child\'s name to see the price.', 'tangnest-robotics' ) ); ?></span>'; return; }
				var label = n + ' ' + (n === 1 ? '<?php echo esc_js( __( 'child', 'tangnest-robotics' ) ); ?>' : '<?php echo esc_js( __( 'children', 'tangnest-robotics' ) ); ?>');
				if (prices[n] === undefined) {
					line.innerHTML = head + '<span class="tr-camp-reg__price-help">' + label + ' &mdash; <?php echo esc_js( __( 'please contact Tangnest for a price', 'tangnest-robotics' ) ); ?></span>';
					return;
				}
				line.innerHTML = '<span class="tr-camp-reg__price-amount">' + fmt(prices[n]) + ' RWF</span>'
					+ '<span class="tr-camp-reg__price-sub">' + label + ' &middot; ' + name + '</span>';
			}

			function renumber() {
				rows().forEach(function (r, i) {
					var f = r.querySelectorAll('input');
					f[0].name = 'children[' + i + '][first_name]';
					f[1].name = 'children[' + i + '][last_name]';
				});
				document.getElementById('tr-camp-add-child').style.display = rows().length >= max ? 'none' : '';
				box.classList.toggle('is-single', rows().length < 2);
			}

			document.getElementById('tr-camp-add-child').addEventListener('click', function () {
				if (rows().length >= max) { return; }
				var clone = rows()[0].cloneNode(true);
				clone.querySelectorAll('input').forEach(function (i) { i.value = ''; });
				box.appendChild(clone);
				renumber(); update();
			});
			box.addEventListener('click', function (e) {
				if (!e.target.classList.contains('tr-camp-reg__remove')) { return; }
				if (rows().length > 1) { e.target.closest('.tr-camp-reg__child').remove(); }
				else { e.target.closest('.tr-camp-reg__child').querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
				renumber(); update();
			});
			box.addEventListener('input', update);
			select.addEventListener('change', update);
			renumber(); update();

			// Stop double submits. A validation failure re-renders the page
			// with a fresh, enabled button; pageshow covers the Back button.
			var submit = form.querySelector('.tr-camp-reg__submit');
			var idle = submit.textContent;
			form.addEventListener('submit', function () {
				if (submit.disabled) { return; }
				submit.disabled = true;
				submit.textContent = submit.getAttribute('data-busy') || idle;
			});
			window.addEventListener('pageshow', function (e) {
				if (e.persisted) { submit.disabled = false; submit.textContent = idle; }
			});
		})();
		</script>
		<?php
	}
}
