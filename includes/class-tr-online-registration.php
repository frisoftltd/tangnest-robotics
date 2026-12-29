<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * [tangnest_course_registration] — the public online-course form (v0.13.0).
 *
 * Sibling of TR_Camp_Registration (which is deliberately untouched): same
 * abuse protections (off switch, honeypot, signed time check, nonce,
 * per-IP rate limit), same single transaction, but it creates an `online`
 * family, 1–4 CHILD WordPress accounts, and one invoice, priced
 * server-side from the package's price table.
 *
 * Nothing is enrolled here. Children get accounts at registration and
 * Tutor access only when the invoice is paid (TR_Online::on_invoice_paid).
 *
 * Passwords: generated here, handed to WordPress (which stores only a
 * hash), emailed ONCE to the parent after the commit. They are never
 * written to the log, never stored in the database in plain text and never
 * shown in admin.
 */
class TR_Online_Registration {
	const SHORTCODE      = 'tangnest_course_registration';
	const NONCE_ACTION   = 'tr_online_register';
	const HONEYPOT_FIELD = 'company_website';
	const TIME_FIELD     = 'tr_online_ts';

	const MIN_FILL_SECONDS = 3;
	const MAX_FORM_AGE     = 2 * DAY_IN_SECONDS;

	const RATE_LIMIT_MAX    = 5;
	const RATE_LIMIT_WINDOW = HOUR_IN_SECONDS;

	/** Per-request state shared between the POST handler and the shortcode render. */
	private static array $state = [];

	public function __construct() {
		add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
		add_action( 'template_redirect', [ $this, 'maybe_handle_submit' ], 6 );
		add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_assets' ] );
	}

	// ---------------------------------------------------------------- settings

	public static function is_enabled(): bool {
		return TR_Online::settings()['enabled'];
	}

	public static function notify_email(): string {
		$email = TR_Online::settings()['notify_email'];

		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	public static function registration_url(): string {
		$page_id = TR_Online::settings()['page_id'];
		$url     = $page_id > 0 ? get_permalink( $page_id ) : '';

		return $url ? $url : home_url( '/' );
	}

	/** The page chosen in the settings while parents can really register there, else ''. */
	public static function open_url(): string {
		$settings = TR_Online::settings();

		return $settings['enabled'] && $settings['page_id'] > 0 && 'publish' === get_post_status( $settings['page_id'] ) ? (string) get_permalink( $settings['page_id'] ) : '';
	}

	/** v0.18.0: ?tr_package=ID from a course page. Only a package that is on the form; anything else chooses nothing. */
	private static function asked_package( array $packages ): int {
		$asked = isset( $_GET[ TR_Course_Gate::PACKAGE_ARG ] ) && is_scalar( $_GET[ TR_Course_Gate::PACKAGE_ARG ] ) ? absint( $_GET[ TR_Course_Gate::PACKAGE_ARG ] ) : 0;

		return in_array( $asked, array_map( static fn( $package ) => (int) $package->id, $packages ), true ) ? $asked : 0;
	}

	private function is_registration_page(): bool {
		$page_id = TR_Online::settings()['page_id'];

		return $page_id > 0 && is_page( $page_id );
	}

	public function maybe_enqueue_assets(): void {
		$post = function_exists( 'get_post' ) ? get_post() : null;
		$has  = $post && isset( $post->post_content ) && has_shortcode( (string) $post->post_content, self::SHORTCODE );

		if ( $this->is_registration_page() || $has ) {
			self::enqueue_style();
		}
	}

	public static function enqueue_style(): void {
		// The camp form's stylesheet carries the shared look; the second file only adds what this form needs on top.
		wp_enqueue_style( 'tangnest-robotics-camp-registration', TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/css/camp-registration.css', [], TANGNEST_ROBOTICS_VERSION );
		wp_enqueue_style( 'tangnest-robotics-online-registration', TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/css/online-registration.css', [ 'tangnest-robotics-camp-registration' ], TANGNEST_ROBOTICS_VERSION );
	}

	// ------------------------------------------------------------ abuse protection

	private static function client_ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	private static function rate_limit_key(): string {
		return 'tr_online_rl_' . md5( self::client_ip() );
	}

	public static function is_rate_limited(): bool {
		$bucket = get_transient( self::rate_limit_key() );

		return is_array( $bucket ) && (int) $bucket['count'] >= self::RATE_LIMIT_MAX;
	}

	/** Fixed window: the first hit starts an hour, later hits do not extend it. */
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

	/** One line per submission, accepted or not. Truncated IP only; never any password or child detail. */
	private static function log_submission( string $outcome, array $extra = [], string $level = 'info' ): void {
		$context = array_merge( [ 'ip' => TR_Camp_Registration::truncate_ip( self::client_ip() ), 'outcome' => $outcome ], $extra );
		$message = 'Online course registration submission';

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
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['tr_online_register'] ) ) {
			return;
		}

		if ( ! self::is_enabled() ) {
			self::log_submission( 'refused_disabled', [], 'warning' );
			wp_die( esc_html__( 'Course registration is not open at the moment.', 'tangnest-robotics' ), '', [ 'response' => 403 ] );
		}

		// 1. Honeypot — silently discarded, shown the normal "received" page.
		if ( isset( $_POST[ self::HONEYPOT_FIELD ] ) && '' !== trim( (string) wp_unslash( $_POST[ self::HONEYPOT_FIELD ] ) ) ) {
			self::log_submission( 'discarded_honeypot' );
			self::record_submission_for_rate_limit();
			self::redirect_received();
		}

		// 2. Signed time check — missing/forged, or under 3 seconds old.
		$age = TR_Camp_Registration::time_token_age( isset( $_POST[ self::TIME_FIELD ] ) ? wp_unslash( $_POST[ self::TIME_FIELD ] ) : '' );
		if ( null === $age ) {
			self::log_submission( 'discarded_bad_time_token' );
			self::record_submission_for_rate_limit();
			self::redirect_received();
		}
		if ( $age < self::MIN_FILL_SECONDS ) {
			self::log_submission( 'discarded_too_fast', [ 'seconds' => $age ] );
			self::record_submission_for_rate_limit();
			self::redirect_received();
		}

		// 3. Nonce (and a form left open for days).
		if ( $age > self::MAX_FORM_AGE || ! wp_verify_nonce( isset( $_POST['tr_online_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['tr_online_nonce'] ) ) : '', self::NONCE_ACTION ) ) {
			self::log_submission( 'rejected_expired_or_bad_nonce' );
			self::$state = [
				'general' => __( 'This form has expired. Please reload the page and try again.', 'tangnest-robotics' ),
				'values'  => self::posted_values(),
			];
			return;
		}

		// 4. Rate limit.
		if ( self::is_rate_limited() ) {
			self::log_submission( 'rejected_rate_limited', [], 'warning' );
			self::$state = [
				'general' => __( 'Please try again later.', 'tangnest-robotics' ),
				'values'  => self::posted_values(),
			];
			return;
		}

		// 5. Validate, then create.
		$result = self::process( self::posted_values() );

		if ( ! empty( $result['errors'] ) ) {
			self::log_submission( 'rejected_validation', [ 'fields' => implode( ',', array_keys( $result['errors'] ) ) ] );
			// v0.15.0: otherwise the form would answer "is this email known?" without limit.
			if ( ! empty( $result['known_email'] ) ) {
				self::record_submission_for_rate_limit();
			}
			self::$state = [ 'errors' => $result['errors'], 'values' => self::posted_values(), 'known_email' => ! empty( $result['known_email'] ) ];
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
		wp_safe_redirect( add_query_arg( 'tr_online_received', '1', self::registration_url() ) );
		exit;
	}

	private static function posted_values(): array {
		$children = [];
		$raw      = isset( $_POST['children'] ) && is_array( $_POST['children'] ) ? wp_unslash( $_POST['children'] ) : [];

		// MAX + 5: enough that a 5th row is SEEN and rejected, never silently dropped.
		foreach ( array_slice( $raw, 0, TR_Online::MAX_CHILDREN + 5 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$children[] = [
				'first_name' => sanitize_text_field( $row['first_name'] ?? '' ),
				'last_name'  => sanitize_text_field( $row['last_name'] ?? '' ),
				'email'      => sanitize_email( $row['email'] ?? '' ),
			];
		}

		return [
			'first_name' => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
			'last_name'  => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
			'email'      => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'phone'      => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'package_id' => isset( $_POST['package_id'] ) ? absint( $_POST['package_id'] ) : 0,
			'consent'    => isset( $_POST['consent'] ) && '1' === (string) wp_unslash( $_POST['consent'] ),
			'trial_terms' => isset( $_POST['trial_terms'] ) && '1' === (string) wp_unslash( $_POST['trial_terms'] ),
			'children'   => $children,
		];
	}

	// -------------------------------------------------------------- validation

	/**
	 * Server-side validation of EVERYTHING — nothing the browser enforced is
	 * trusted, and no amount is ever read from the request.
	 *
	 * @return array{errors: array<string,string>, clean: array, known_email: bool}
	 */
	public static function validate( array $values ): array {
		$errors      = [];
		$clean       = [];
		$known_email = false;

		$clean['first_name'] = trim( (string) ( $values['first_name'] ?? '' ) );
		$clean['last_name']  = trim( (string) ( $values['last_name'] ?? '' ) );
		if ( '' === $clean['first_name'] || '' === $clean['last_name'] ) {
			$errors['parent_name'] = __( 'Please enter your first and last name.', 'tangnest-robotics' );
		} elseif ( mb_strlen( $clean['first_name'] ) > 60 || mb_strlen( $clean['last_name'] ) > 60 ) {
			$errors['parent_name'] = __( 'Names must be 60 characters or fewer.', 'tangnest-robotics' );
		}

		$clean['email'] = (string) ( $values['email'] ?? '' );
		if ( ! is_email( $clean['email'] ) || TR_Online::is_placeholder_email( $clean['email'] ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'tangnest-robotics' );
		} elseif ( email_exists( $clean['email'] ) ) {
			// Rejected, never merged: a returning parent signs in and uses "Add a child". Says nothing about what kind of account it is.
			$errors['email'] = __( 'This email already has an account. Please sign in to add a child.', 'tangnest-robotics' );
			$known_email     = true;
		}

		$clean['phone'] = TR_Camp_Registration::normalize_phone( (string) ( $values['phone'] ?? '' ) );
		if ( ! TR_Camp_Registration::is_valid_phone( $clean['phone'] ) ) {
			$errors['phone'] = __( 'Phone must be the full international number, starting with + and the country code — e.g. +250788123456.', 'tangnest-robotics' );
		}

		[ $clean['children'], $child_error ] = self::clean_children( (array) ( $values['children'] ?? [] ), [ strtolower( $clean['email'] ) => true ] );

		if ( '' !== $child_error ) {
			$errors['children'] = $child_error;
		} elseif ( empty( $clean['children'] ) ) {
			$errors['children'] = __( 'Please add at least one child.', 'tangnest-robotics' );
		} elseif ( count( $clean['children'] ) > TR_Online::MAX_CHILDREN ) {
			$errors['children'] = sprintf(
				/* translators: %d: maximum number of children */
				__( 'You can register up to %d children here. Please contact Tangnest for larger groups.', 'tangnest-robotics' ),
				TR_Online::MAX_CHILDREN
			);
		}

		// The package is re-checked against the qualifying list — the submitted ID alone is never trusted.
		$clean['package'] = null;
		$package_id       = absint( $values['package_id'] ?? 0 );
		foreach ( TR_Programs::get_online_packages() as $package ) {
			if ( (int) $package->id === $package_id ) {
				$clean['package'] = $package;
				break;
			}
		}
		if ( null === $clean['package'] ) {
			$errors['package_id'] = __( 'Please choose one of the courses listed.', 'tangnest-robotics' );
		}

		// v0.14.0: free trial. The package decides whether one is PROMISED; this
		// registration may still be refused one (same phone before, trials full,
		// no free seats) — then it simply registers pay-first.
		$clean['trial']          = null;
		$clean['trial_declined'] = '';
		if ( null !== $clean['package'] && TR_Online_Trials::package_trial_days( $clean['package'] ) > 0 ) {
			$decision = TR_Online_Trials::decide( $clean['package'], (string) $clean['phone'], count( $clean['children'] ) );
			if ( $decision['grant'] ) {
				$clean['trial'] = $decision;
			} else {
				$clean['trial_declined'] = $decision['reason'];
			}
			// The form only shows (and requires) the trial tickbox while a trial is on offer.
			if ( ! in_array( $decision['reason'], [ 'cap', 'tutor' ], true ) && empty( $values['trial_terms'] ) ) {
				$errors['trial_terms'] = __( 'Please tick the box to confirm you understand the free trial terms.', 'tangnest-robotics' );
			}
		}

		if ( empty( $values['consent'] ) ) {
			$errors['consent'] = __( 'Please confirm you are the parent or guardian and consent to the accounts being created.', 'tangnest-robotics' );
		}

		// Priced here from the package's table and the validated count — the one and only source of the amount.
		$clean['amount'] = null;
		if ( null !== $clean['package'] && ! empty( $clean['children'] ) && ! isset( $errors['children'] ) ) {
			$clean['amount'] = TR_Families::price_for_child_count( (int) $clean['package']->id, count( $clean['children'] ) );
			if ( null === $clean['amount'] || $clean['amount'] <= 0 ) {
				$clean['amount']    = null;
				$errors['children'] = __( 'We can\'t price a registration for that many children online. Please contact Tangnest.', 'tangnest-robotics' );
			}
		}

		return [ 'errors' => $errors, 'clean' => $clean, 'known_email' => $known_email ];
	}

	/**
	 * The children rows of this form and of "Add a child" (v0.15.0: one check for both).
	 *
	 * @param array<string,bool> $seen_emails Lower-case addresses a child may not use.
	 * @return array{0: array, 1: string} [ valid children, last error or '' ]
	 */
	public static function clean_children( array $rows, array $seen_emails ): array {
		$children    = [];
		$child_error = '';

		foreach ( $rows as $row ) {
			$first = trim( (string) ( $row['first_name'] ?? '' ) );
			$last  = trim( (string) ( $row['last_name'] ?? '' ) );
			$email = trim( (string) ( $row['email'] ?? '' ) );

			if ( '' === $first && '' === $last && '' === $email ) {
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

			// The email is optional — the normal case is none. If given it must be real and unused.
			if ( '' !== $email ) {
				$key = strtolower( $email );
				if ( ! is_email( $email ) || TR_Online::is_placeholder_email( $email ) || isset( $seen_emails[ $key ] ) || email_exists( $email ) ) {
					$child_error = __( 'A child\'s email address could not be used (it may be invalid or already in use). Leave it blank to give the child a username and password instead.', 'tangnest-robotics' );
					continue;
				}
				$seen_emails[ $key ] = true;
			}

			$children[] = [ 'first_name' => $first, 'last_name' => $last, 'email' => $email ];
		}

		return [ $children, $child_error ];
	}

	// ---------------------------------------------------------------- creation

	/**
	 * @return array{errors: array<string,string>, family_id: int, user_id: int, invoice_id: int}
	 */
	public static function process( array $values ): array {
		$validated = self::validate( $values );
		if ( ! empty( $validated['errors'] ) ) {
			return [ 'errors' => $validated['errors'], 'known_email' => $validated['known_email'], 'family_id' => 0, 'user_id' => 0, 'invoice_id' => 0 ];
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
	 * Parent user + family + children + CHILD USERS + ONE invoice, or
	 * nothing. Any failure rolls the whole transaction back (WordPress users
	 * included) and returns NULL.
	 */
	private static function create_registration( array $clean ): ?array {
		global $wpdb;

		$package = $clean['package'];
		$amount  = (float) $clean['amount'];
		$today   = current_time( 'Y-m-d' );

		[ $start_date, $end_date ] = TR_Programs::registration_dates( $package, $today );

		$user_id     = 0;
		$family_id   = 0;
		$invoice_id  = 0;
		$child_users = []; // user_id => true, for cache cleanup after a rollback
		$credentials = []; // shown to nobody but the parent's email; never logged

		$wpdb->query( 'START TRANSACTION' );

		try {
			$display_name = trim( $clean['first_name'] . ' ' . $clean['last_name'] );

			$user_id = wp_insert_user( [
				'user_login'   => self::generate_parent_username( $clean['email'] ),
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

			$family_id = TR_Families::insert( [
				'parent_user_id'     => $user_id,
				'family_type'        => TR_Families::online_type(),
				'package_id'         => (int) $package->id,
				'monthly_amount'     => $amount, // the registration TOTAL, despite the column name (as for camps)
				'months_paid'        => 0,
				'currency'           => 'RWF',
				'billing_day'        => null,
				'program_start_date' => $start_date,
				'program_end_date'   => $end_date,
				'status'             => 'active',
			] );

			$family = $family_id > 0 ? TR_Families::get( $family_id ) : null;
			if ( null === $family || (int) $family->parent_user_id !== (int) $user_id || ! TR_Families::is_online( $family ) || null !== $family->billing_day ) {
				throw new RuntimeException( 'family not created as an online family' );
			}

			if ( ! empty( $clean['trial'] ) && ! TR_Online_Trials::start_trial( $family_id, (int) $clean['trial']['days'], (string) $clean['trial']['end_date'], TR_Online_Trials::phone_digits( (string) $clean['phone'] ) ) ) {
				throw new RuntimeException( 'trial not recorded' );
			}

			// v0.15.0: shared with "Add a child". Also writes the invoice's lines and the parent's consent.
			$made = TR_Online::create_children_with_invoice(
				$family_id,
				$package,
				$clean['children'],
				TR_Invoice_Lines::split( (int) $package->id, count( $clean['children'] ), $amount ),
				[
					'amount'   => $amount,
					'start'    => $start_date,
					'end'      => $end_date,
					// A trial family's invoice is due on the last trial day; otherwise due now, as before.
					'due'      => ! empty( $clean['trial'] ) ? (string) $clean['trial']['end_date'] : $today,
					'is_trial' => ! empty( $clean['trial'] ),
				],
				[ 'text' => TR_Online::parent_consent_text(), 'source' => 'registration form', 'parent_user_id' => $user_id ],
				$child_users
			);
			$invoice_id  = $made['invoice_id'];
			$credentials = $made['credentials'];

			TR_Family_Events::record(
				$family_id,
				'online_registered',
				sprintf(
					/* translators: 1: course package name, 2: child count, 3: total */
					__( 'Registered online for %1$s — %2$d child(ren), %3$s RWF', 'tangnest-robotics' ),
					$package->name,
					count( $clean['children'] ),
					number_format( $amount, 0 )
				),
				null,
				(string) $package->id
			);
			foreach ( $clean['children'] as $child ) {
				TR_Family_Events::record( $family_id, 'child_added', sprintf( /* translators: %s: child's full name */ __( '%s added', 'tangnest-robotics' ), trim( $child['first_name'] . ' ' . $child['last_name'] ) ) );
			}
			TR_Family_Events::record(
				$family_id,
				'invoice_created',
				sprintf(
					/* translators: 1: package name, 2: amount */
					__( 'Course invoice created for %1$s (%2$s RWF)', 'tangnest-robotics' ),
					$package->name,
					number_format( $amount, 0 )
				),
				null,
				(string) $invoice_id
			);

			$wpdb->query( 'COMMIT' );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			if ( is_int( $user_id ) && $user_id > 0 ) {
				clean_user_cache( (int) $user_id );
			}
			foreach ( array_keys( $child_users ) as $child_user_id ) {
				clean_user_cache( (int) $child_user_id );
			}

			// The reason can name a field, never a password: nothing secret is in an exception message.
			TR_Logger::error( 'Online course registration rolled back', [
				'ip'     => TR_Camp_Registration::truncate_ip( self::client_ip() ),
				'reason' => $e->getMessage(),
			] );

			return null;
		}

		// Committed. Everything below may fail without undoing the registration.
		$user = get_userdata( (int) $user_id );

		wp_set_current_user( (int) $user_id );
		wp_set_auth_cookie( (int) $user_id, true );

		$trial_family = null;
		if ( ! empty( $clean['trial'] ) ) {
			try {
				TR_Family_Events::record( $family_id, 'online_trial_started', sprintf( /* translators: 1: days, 2: end date */ __( 'Free trial started — %1$d days, ends %2$s', 'tangnest-robotics' ), (int) $clean['trial']['days'], $clean['trial']['end_date'] ) );
				// Enrolled now, unpaid — the one deliberate exception to "enroll only when paid".
				$enrolled = TR_Online::enroll_trial( $family_id );
				// Only a fully successful enrollment may be announced to the parent.
				$trial_family = ! empty( $enrolled['ok'] ) ? TR_Families::get( $family_id ) : null;
			} catch ( Throwable $e ) {
				TR_Logger::error( 'Online trial: enrollment at registration failed', [ 'family_id' => $family_id, 'reason' => $e->getMessage() ] );
			}
		} elseif ( '' !== (string) $clean['trial_declined'] && 'none' !== $clean['trial_declined'] ) {
			update_user_meta( (int) $user_id, TR_Online_Trials::META_DECLINED, (string) $clean['trial_declined'] );
			TR_Logger::info( 'Online trial declined for this registration', [ 'family_id' => $family_id, 'reason' => $clean['trial_declined'] ] );
		}

		try {
			if ( $user ) {
				TR_Notifications::maybe_send_welcome_email( (int) $user_id, $family_id );
				self::send_credentials_email( $user, $package, $credentials, $trial_family ? (string) $clean['trial']['end_date'] : '', ! empty( $clean['trial'] ) && ! $trial_family );
				if ( $trial_family ) {
					TR_Online_Trials::send_started_email( $trial_family, TR_Invoices::get( $invoice_id ), (string) $package->name );
				}
				self::notify_admin( $user, $package, $clean, $amount );
			}
		} catch ( Throwable $e ) {
			TR_Logger::error( 'Online course registration: notification failed after commit', [
				'family_id' => $family_id,
				'user_id'   => (int) $user_id,
				'reason'    => $e->getMessage(),
			] );
		}

		return [ 'family_id' => $family_id, 'user_id' => (int) $user_id, 'invoice_id' => $invoice_id ];
	}

	private static function generate_parent_username( string $email ): string {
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

	// ------------------------------------------------------------------ emails

	/**
	 * The ONE place the children's passwords leave the server — a single
	 * email to the PARENT. Every value is escaped; nothing here is logged
	 * (TR_Notifications::send() logs recipient and subject only).
	 */
	public static function send_credentials_email( WP_User $parent, object $package, array $credentials, string $trial_end = '', bool $access_pending = false ): void {
		$course_id = (int) ( $package->tutor_course_id ?? 0 );
		$link      = $course_id > 0 && get_permalink( $course_id ) ? wp_login_url( get_permalink( $course_id ) ) : wp_login_url();

		$rows = '';
		foreach ( $credentials as $c ) {
			$rows .= '<tr><td style="padding:6px 12px 6px 0;">' . esc_html( $c['name'] ) . '</td>'
				. '<td style="padding:6px 12px 6px 0;"><strong>' . esc_html( $c['username'] ) . '</strong></td>'
				. '<td style="padding:6px 0;"><strong>' . esc_html( $c['password'] ) . '</strong></td></tr>';
		}

		$body  = '<p>' . sprintf( /* translators: %s: parent name */ esc_html__( 'Hello %s,', 'tangnest-robotics' ), esc_html( $parent->display_name ) ) . '</p>';
		$body .= '<p>' . sprintf( /* translators: %s: course name */ esc_html__( 'Your children\'s learning accounts for %s are ready.', 'tangnest-robotics' ), '<strong>' . esc_html( $package->name ) . '</strong>' ) . '</p>';
		$body .= '<table role="presentation" cellspacing="0" cellpadding="0" style="margin:12px 0;"><tr><th align="left" style="padding:6px 12px 6px 0;">' . esc_html__( 'Child', 'tangnest-robotics' ) . '</th><th align="left" style="padding:6px 12px 6px 0;">' . esc_html__( 'Username', 'tangnest-robotics' ) . '</th><th align="left" style="padding:6px 0;">' . esc_html__( 'Password', 'tangnest-robotics' ) . '</th></tr>' . $rows . '</table>';
		if ( $access_pending ) {
			$open_line = esc_html__( 'We could not open the course for your children automatically. Tangnest has been told and will fix this — you do not need to do anything, and your free trial dates have not changed. Each child signs in here once it is open:', 'tangnest-robotics' );
		} else {
			$open_line = '' !== $trial_end
			? sprintf( /* translators: %s: trial end date */ esc_html__( 'The course is open now — the free trial runs until %s. Each child signs in here:', 'tangnest-robotics' ), esc_html( TR_Online_Trials::format_date( $trial_end ) ) )
			: esc_html__( 'The course opens as soon as your payment is confirmed — pay from your parent dashboard. Then each child signs in here:', 'tangnest-robotics' );
		}
		$body .= '<p>' . $open_line . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Open the course', 'tangnest-robotics' ) . '</a></p>';
		$body .= '<p>' . ( TR_Child_Passwords::is_ready()
			? esc_html__( 'You can always see the usernames and passwords on your parent dashboard, and get a new password for each child there.', 'tangnest-robotics' ) . ' ' . esc_html( TR_Online::login_details_sentence() )
			: esc_html__( 'Please keep this email safe — we do not store the passwords and will not send them again. If one is lost, you can get a new password for each child from your parent dashboard.', 'tangnest-robotics' ) ) . '</p>';

		TR_Notifications::send( $parent->user_email, __( 'Your children\'s learning accounts — Tangnest', 'tangnest-robotics' ), $body );
	}

	/** Everything parent-supplied is escaped — this email is built from public form input. No credentials here. */
	private static function notify_admin( WP_User $user, object $package, array $clean, float $amount ): void {
		$children = array_map( static function ( $c ) {
			return '<li>' . esc_html( trim( $c['first_name'] . ' ' . $c['last_name'] ) ) . '</li>';
		}, $clean['children'] );

		$url = add_query_arg( [ 'page' => TR_Online::ADMIN_PAGE ], admin_url( 'admin.php' ) );

		$body  = '<p>' . esc_html__( 'A new online-course registration just came in.', 'tangnest-robotics' ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Parent:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $user->display_name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Email:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $user->user_email ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Phone:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $clean['phone'] ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Course:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $package->name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Total:', 'tangnest-robotics' ) . '</strong> ' . esc_html( number_format( $amount, 0 ) ) . ' RWF — ' . esc_html__( 'invoice issued, awaiting payment (children are enrolled only once it is paid)', 'tangnest-robotics' ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Children:', 'tangnest-robotics' ) . '</strong></p><ul>' . implode( '', $children ) . '</ul>';
		$body .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Robotics → Online', 'tangnest-robotics' ) . '</a></p>';

		TR_Notifications::send(
			self::notify_email(),
			sprintf(
				/* translators: 1: parent name, 2: course name */
				__( 'New online-course registration — %1$s, %2$s', 'tangnest-robotics' ),
				$user->display_name,
				$package->name
			),
			$body
		);
	}

	// ------------------------------------------------------------------ render

	public function render_shortcode(): string {
		self::enqueue_style();

		if ( ! self::is_enabled() ) {
			return self::closed_message( __( 'Registration is turned off in Settings.', 'tangnest-robotics' ) );
		}

		if ( isset( $_GET['tr_online_received'] ) ) {
			return '<div class="tr-camp-reg tr-online-reg"><p class="tr-camp-reg__notice tr-camp-reg__notice--ok">'
				. esc_html__( 'Thank you — your registration has been received. Please check your email for the next steps.', 'tangnest-robotics' )
				. '</p></div>';
		}

		// v0.15.0: a signed-in parent is no longer sent away. Staff and a child's login still see the form, as before.
		if ( is_user_logged_in() && TR_Online_Add_Child::user_may_add( get_current_user_id() ) ) {
			return self::signed_in_message();
		}

		$packages = TR_Programs::get_online_packages();
		if ( empty( $packages ) ) {
			return self::closed_message( __( 'No package is ticked for the online course form. Tick "Show on online course form" on a package that is active, priced for 1–4 children, has a product code and a Tutor course.', 'tangnest-robotics' ) );
		}

		ob_start();
		self::render_form( $packages, self::$state );
		return ob_get_clean();
	}

	private static function signed_in_message(): string {
		$dashboard = TR_Parent_Dashboard::get_url();
		$html      = '<div class="tr-camp-reg tr-online-reg"><div class="tr-camp-reg__card"><p class="tr-camp-reg__notice">'
			. esc_html__( 'You are already signed in to your Tangnest account. You can add a child to it.', 'tangnest-robotics' ) . '</p>';
		if ( '' !== $dashboard ) {
			$html .= '<p><a class="tr-online-reg__link" href="' . esc_url( TR_Online_Add_Child::url( 'online' ) ) . '">' . esc_html__( 'Add a child', 'tangnest-robotics' ) . '</a> '
				. '<a class="tr-online-reg__link" href="' . esc_url( $dashboard ) . '">' . esc_html__( 'My dashboard', 'tangnest-robotics' ) . '</a></p>';
		}

		return $html . '</div></div>';
	}

	private static function closed_message( string $admin_reason ): string {
		$html = '<div class="tr-camp-reg tr-online-reg"><p class="tr-camp-reg__notice">'
			. esc_html__( 'Registration is not open at the moment.', 'tangnest-robotics' )
			. '</p>';

		if ( current_user_can( 'manage_options' ) ) {
			$html .= '<div class="notice notice-warning inline tr-camp-reg__admin-note"><p><strong>'
				. esc_html__( 'Only you can see this (admin):', 'tangnest-robotics' ) . '</strong> '
				. esc_html( $admin_reason ) . '</p></div>';
		}

		return $html . '</div>';
	}

	/** The price map the live line reads — computed server-side with the same function that prices a submission, for 1..MAX_CHILDREN. */
	private static function price_map( object $package ): array {
		$map = [];
		for ( $n = 1; $n <= TR_Online::MAX_CHILDREN; $n++ ) {
			$price = TR_Families::price_for_child_count( (int) $package->id, $n );
			if ( null !== $price ) {
				$map[ $n ] = $price;
			}
		}

		return $map;
	}

	private static function child_row( int $i, array $child, callable $invalid ): void {
		?>
		<div class="tr-camp-reg__child">
			<input type="text" data-field="first_name" name="children[<?php echo esc_attr( $i ); ?>][first_name]"<?php echo $invalid( 'children' ); ?> placeholder="<?php esc_attr_e( 'Child\'s first name', 'tangnest-robotics' ); ?>" aria-label="<?php esc_attr_e( 'Child\'s first name', 'tangnest-robotics' ); ?>" maxlength="60" autocomplete="off" value="<?php echo esc_attr( $child['first_name'] ?? '' ); ?>">
			<input type="text" data-field="last_name" name="children[<?php echo esc_attr( $i ); ?>][last_name]"<?php echo $invalid( 'children' ); ?> placeholder="<?php esc_attr_e( 'Child\'s last name', 'tangnest-robotics' ); ?>" aria-label="<?php esc_attr_e( 'Child\'s last name', 'tangnest-robotics' ); ?>" maxlength="60" autocomplete="off" value="<?php echo esc_attr( $child['last_name'] ?? '' ); ?>">
			<input type="email" data-field="email" class="tr-online-reg__child-email" name="children[<?php echo esc_attr( $i ); ?>][email]" placeholder="<?php esc_attr_e( 'Child\'s email (optional — most children have none)', 'tangnest-robotics' ); ?>" aria-label="<?php esc_attr_e( 'Child\'s email (optional)', 'tangnest-robotics' ); ?>" autocomplete="off" value="<?php echo esc_attr( $child['email'] ?? '' ); ?>">
			<button type="button" class="tr-camp-reg__remove" aria-label="<?php esc_attr_e( 'Remove this child', 'tangnest-robotics' ); ?>">&times;</button>
		</div>
		<?php
	}

	private static function render_form( array $packages, array $state ): void {
		$values = $state['values'] ?? [];
		$errors = $state['errors'] ?? [];

		$children = ! empty( $values['children'] ) ? $values['children'] : [ [ 'first_name' => '', 'last_name' => '', 'email' => '' ] ];
		$selected = (int) ( $values['package_id'] ?? self::asked_package( $packages ) );
		if ( 0 === $selected && 1 === count( $packages ) ) {
			$selected = (int) $packages[0]->id;
		}

		// A trial is only promised while it can be granted: Tutor present and the trial limit not reached.
		$trial_on_offer = TR_Online::tutor_available() && ! TR_Online_Trials::cap_reached();

		$field_error = static function ( string $key ) use ( $errors ): void {
			if ( isset( $errors[ $key ] ) ) {
				echo '<p class="tr-camp-reg__error" role="alert">' . esc_html( $errors[ $key ] ) . '</p>';
			}
		};
		$invalid = static function ( string $key ) use ( $errors ): string {
			return isset( $errors[ $key ] ) ? ' aria-invalid="true"' : '';
		};

		$general = $state['general'] ?? ( $errors['general'] ?? '' );

		// v0.14.3: what happens after registering depends on the chosen course. The script below keeps it in step.
		$lead_pay   = __( 'Fill in your details and your children\'s names. We create a learning account for each child, and you go straight to your dashboard to pay. The course opens when your payment is confirmed.', 'tangnest-robotics' );
		$lead_trial = __( 'Fill in your details and your children\'s names. We create a learning account for each child, the course opens at once and your invoice is due on the last trial day.', 'tangnest-robotics' );
		$lead       = $lead_pay;
		foreach ( $packages as $package ) {
			if ( (int) $package->id === $selected && $trial_on_offer && TR_Online_Trials::package_trial_days( $package ) > 0 ) {
				$lead = $lead_trial;
			}
		}
		?>
		<div class="tr-camp-reg tr-online-reg">
			<div class="tr-camp-reg__card">
			<header class="tr-camp-reg__header">
				<h2 class="tr-camp-reg__title"><?php esc_html_e( 'Register for an online course', 'tangnest-robotics' ); ?></h2>
				<p class="tr-camp-reg__lead" id="tr-online-lead" data-lead-pay="<?php echo esc_attr( $lead_pay ); ?>" data-lead-trial="<?php echo esc_attr( $lead_trial ); ?>"><?php echo esc_html( $lead ); ?></p>
			</header>

			<?php if ( '' !== $general ) : ?>
				<p class="tr-camp-reg__notice tr-camp-reg__notice--error" role="alert"><?php echo esc_html( $general ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( self::registration_url() ); ?>" id="tr-online-reg-form" novalidate>
				<?php wp_nonce_field( self::NONCE_ACTION, 'tr_online_nonce' ); ?>
				<input type="hidden" name="tr_online_register" value="1">
				<input type="hidden" name="<?php echo esc_attr( self::TIME_FIELD ); ?>" value="<?php echo esc_attr( TR_Camp_Registration::make_time_token() ); ?>">

				<div class="tr-camp-reg__hp" aria-hidden="true">
					<label for="tr-online-hp"><?php esc_html_e( 'Leave this field empty', 'tangnest-robotics' ); ?></label>
					<input type="text" id="tr-online-hp" name="<?php echo esc_attr( self::HONEYPOT_FIELD ); ?>" value="" tabindex="-1" autocomplete="off">
				</div>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Parent / guardian', 'tangnest-robotics' ); ?></legend>
					<div class="tr-camp-reg__row">
						<p>
							<label for="tr-online-first"><?php esc_html_e( 'First name', 'tangnest-robotics' ); ?></label>
							<input type="text" id="tr-online-first" name="first_name"<?php echo $invalid( 'parent_name' ); ?> required maxlength="60" autocomplete="given-name" value="<?php echo esc_attr( $values['first_name'] ?? '' ); ?>">
						</p>
						<p>
							<label for="tr-online-last"><?php esc_html_e( 'Last name', 'tangnest-robotics' ); ?></label>
							<input type="text" id="tr-online-last" name="last_name"<?php echo $invalid( 'parent_name' ); ?> required maxlength="60" autocomplete="family-name" value="<?php echo esc_attr( $values['last_name'] ?? '' ); ?>">
						</p>
					</div>
					<?php $field_error( 'parent_name' ); ?>
					<p>
						<label for="tr-online-email"><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></label>
						<input type="email" id="tr-online-email" name="email"<?php echo $invalid( 'email' ); ?> required autocomplete="email" value="<?php echo esc_attr( $values['email'] ?? '' ); ?>">
						<?php $field_error( 'email' ); ?>
						<?php if ( ! empty( $state['known_email'] ) && '' !== TR_Parent_Dashboard::get_url() ) : ?>
							<a class="tr-online-reg__link" href="<?php echo esc_url( wp_login_url( TR_Parent_Dashboard::get_url() ) ); ?>"><?php esc_html_e( 'Sign in', 'tangnest-robotics' ); ?></a>
						<?php endif; ?>
					</p>
					<p>
						<label for="tr-online-phone"><?php esc_html_e( 'Phone (with country code)', 'tangnest-robotics' ); ?></label>
						<input type="tel" id="tr-online-phone" name="phone"<?php echo $invalid( 'phone' ); ?> required placeholder="+250788123456" autocomplete="tel" value="<?php echo esc_attr( $values['phone'] ?? '' ); ?>">
						<?php $field_error( 'phone' ); ?>
					</p>
				</fieldset>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Course', 'tangnest-robotics' ); ?></legend>
					<p>
						<label for="tr-online-select"><?php esc_html_e( 'Which course?', 'tangnest-robotics' ); ?></label>
						<select id="tr-online-select" name="package_id"<?php echo $invalid( 'package_id' ); ?> required>
							<option value=""><?php esc_html_e( '— Select a course —', 'tangnest-robotics' ); ?></option>
							<?php foreach ( $packages as $package ) : ?>
								<?php
								$prices = self::price_map( $package );
								$lowest = ! empty( $prices ) ? min( $prices ) : null;
								?>
								<option
									value="<?php echo esc_attr( $package->id ); ?>"
									data-name="<?php echo esc_attr( $package->name ); ?>"
									data-prices="<?php echo esc_attr( wp_json_encode( $prices ) ); ?>"
									<?php
									$trial_days = TR_Online_Trials::package_trial_days( $package );
									if ( $trial_days > 0 && $trial_on_offer ) {
										$trial_end = TR_Online_Trials::end_date_for( $trial_days );
										echo 'data-trial-days="' . esc_attr( $trial_days ) . '" data-trial-date="' . esc_attr( TR_Online_Trials::format_date( $trial_end ) ) . '" data-trial-terms="' . esc_attr( TR_Online_Trials::terms_text( $trial_days, $trial_end ) ) . '"';
									}
									?>
									<?php selected( $selected, (int) $package->id ); ?>>
									<?php
									echo esc_html( $package->name );
									if ( null !== $lowest ) {
										echo esc_html( ' — ' . sprintf( /* translators: %s: formatted price */ __( 'from %s RWF', 'tangnest-robotics' ), number_format( $lowest, 0 ) ) );
									}
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php $field_error( 'package_id' ); ?>
					</p>
					<div class="tr-camp-reg__price" id="tr-online-price" aria-live="polite"></div>
				</fieldset>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Children (up to 4)', 'tangnest-robotics' ); ?></legend>
					<div id="tr-online-children" class="<?php echo count( $children ) < 2 ? 'is-single' : ''; ?>" data-max="<?php echo esc_attr( TR_Online::MAX_CHILDREN ); ?>">
						<?php foreach ( array_values( $children ) as $i => $child ) { self::child_row( $i, $child, $invalid ); } ?>
					</div>
					<?php $field_error( 'children' ); ?>
					<p><button type="button" id="tr-online-add-child" class="tr-camp-reg__add"><?php esc_html_e( '+ Add another child', 'tangnest-robotics' ); ?></button></p>
				</fieldset>

				<fieldset class="tr-camp-reg__group" id="tr-online-trial" hidden>
					<legend><?php esc_html_e( 'Free trial', 'tangnest-robotics' ); ?></legend>
					<p class="tr-camp-reg__notice" data-trial-line></p>
					<p class="tr-online-reg__consent">
						<input type="checkbox" id="tr-online-trial-terms" name="trial_terms" value="1"<?php echo $invalid( 'trial_terms' ); ?> <?php checked( ! empty( $values['trial_terms'] ) ); ?>>
						<label for="tr-online-trial-terms"></label>
					</p>
					<?php $field_error( 'trial_terms' ); ?>
				</fieldset>

				<fieldset class="tr-camp-reg__group">
					<legend><?php esc_html_e( 'Consent', 'tangnest-robotics' ); ?></legend>
					<p class="tr-online-reg__consent">
						<input type="checkbox" id="tr-online-consent" name="consent" value="1"<?php echo $invalid( 'consent' ); ?> required <?php checked( ! empty( $values['consent'] ) ); ?>>
						<label for="tr-online-consent"><?php echo esc_html( TR_Online::parent_consent_text() ); ?></label>
					</p>
					<?php $field_error( 'consent' ); ?>
				</fieldset>

				<p class="tr-camp-reg__actions"><button type="submit" class="tr-camp-reg__submit" data-busy="<?php esc_attr_e( 'Registering…', 'tangnest-robotics' ); ?>"><?php esc_html_e( 'Register and see my invoice', 'tangnest-robotics' ); ?></button></p>
			</form>
			</div>
		</div>

		<script>
		(function () {
			var form = document.getElementById('tr-online-reg-form');
			if (!form) { return; }
			var select = document.getElementById('tr-online-select');
			var box = document.getElementById('tr-online-children');
			var line = document.getElementById('tr-online-price');
			var addBtn = document.getElementById('tr-online-add-child');
			var max = parseInt(box.getAttribute('data-max'), 10) || 4;

			function rows() { return box.querySelectorAll('.tr-camp-reg__child'); }
			function filled() {
				var n = 0;
				rows().forEach(function (r) {
					if (r.querySelector('[data-field="first_name"]').value.trim() !== '' && r.querySelector('[data-field="last_name"]').value.trim() !== '') { n++; }
				});
				return n;
			}
			function fmt(n) { return Number(n).toLocaleString('en-US', {maximumFractionDigits: 0}); }
			function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

			// Reads the server-computed price map — no pricing rules here.
			function trialUi() {
				var box = document.getElementById('tr-online-trial');
				if (!box) { return; }
				var cb = document.getElementById('tr-online-trial-terms');
				var opt = select.options[select.selectedIndex];
				var days = opt ? parseInt(opt.getAttribute('data-trial-days') || '0', 10) : 0;
				var lead = document.getElementById('tr-online-lead');
				lead.textContent = lead.getAttribute(days ? 'data-lead-trial' : 'data-lead-pay');
				if (!days) { box.hidden = true; cb.required = false; return; }
				var prices = {};
				try { prices = JSON.parse(opt.getAttribute('data-prices') || '{}'); } catch (e) {}
				var n = Math.max(1, filled());
				var then = prices[n] !== undefined ? ', <?php echo esc_js( __( 'then', 'tangnest-robotics' ) ); ?> ' + fmt(prices[n]) + ' RWF' : '';
				box.querySelector('[data-trial-line]').textContent = '<?php echo esc_js( __( 'Free for', 'tangnest-robotics' ) ); ?> ' + days + ' <?php echo esc_js( __( 'days', 'tangnest-robotics' ) ); ?>' + then + '. <?php echo esc_js( __( 'Access stops if the invoice is not paid by', 'tangnest-robotics' ) ); ?> ' + opt.getAttribute('data-trial-date') + '.';
				box.querySelector('label').textContent = opt.getAttribute('data-trial-terms');
				box.hidden = false; cb.required = true;
			}

			function update() {
				trialUi();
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
					r.querySelectorAll('[data-field]').forEach(function (f) { f.name = 'children[' + i + '][' + f.getAttribute('data-field') + ']'; });
				});
				addBtn.style.display = rows().length >= max ? 'none' : '';
				box.classList.toggle('is-single', rows().length < 2);
			}

			addBtn.addEventListener('click', function () {
				if (rows().length >= max) { return; }
				var clone = rows()[0].cloneNode(true);
				clone.querySelectorAll('input').forEach(function (i) { i.value = ''; i.removeAttribute('aria-invalid'); });
				box.appendChild(clone);
				renumber(); update();
				clone.querySelector('input').focus();
			});
			box.addEventListener('click', function (e) {
				if (!e.target.classList.contains('tr-camp-reg__remove')) { return; }
				var row = e.target.closest('.tr-camp-reg__child');
				if (rows().length > 1) { row.remove(); }
				else { row.querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
				renumber(); update();
			});
			box.addEventListener('input', update);
			select.addEventListener('change', update);
			renumber(); update();

			// Stop double submits. pageshow covers the Back button.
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
