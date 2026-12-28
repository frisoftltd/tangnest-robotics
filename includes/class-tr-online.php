<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Online course registration — shared core (v0.13.0).
 *
 * A parent registers 1–4 children for a package that is linked to a Tutor
 * LMS course. This class holds everything that is not the public form
 * (TR_Online_Registration) or the admin screen (TR_Online_Page):
 *
 *   - the online family type's reporting (kept apart from programme and
 *     camp money, exactly like TR_Camps);
 *   - child WordPress accounts: username, readable password, placeholder
 *     address on the reserved `.invalid` TLD, and the two layers of mail
 *     suppression that guarantee nothing is ever sent to a placeholder;
 *   - enrollment in Tutor, which happens ONLY when an invoice is paid —
 *     never at registration — and is idempotent;
 *   - the parent-dashboard panel with "reset password" (new password shown
 *     once, in that response only, never stored or logged).
 *
 * The plugin stays independent of Tutor: every Tutor call is behind
 * function_exists( 'tutor_utils' ), and with Tutor inactive enrollment
 * fails visibly (log + admin notice) instead of fataling.
 */
class TR_Online {
	/** Hard server-side limit. NOT TR_Programs::REGISTRATION_MAX_CHILDREN (8, the camp form's). */
	const MAX_CHILDREN = 4;

	const PLACEHOLDER_DOMAIN = 'students.tangnest.invalid';

	/** Admin page slug — here, not in TR_Online_Page, because the public registration email links to it and that class only loads in wp-admin. */
	const ADMIN_PAGE = 'tangnest-robotics-online';

	/** User meta marking a WP user as a child account, and linking it back. */
	const META_CHILD_FAMILY  = 'tr_child_family_id';
	const META_CHILD_STUDENT = 'tr_child_student_id';
	/** User meta: the invoice that enrolled this child (the admin warning reads it). */
	const META_ENROLLED_VIA  = 'tr_online_enrolled_invoice';
	/** User meta on the child (v0.15.0): when, by whom and in which exact words the parent agreed to the account. */
	const META_CONSENT       = 'tr_child_consent';

	/** invoice_id => [ time, message ] — enrollments that failed and need an admin. */
	const FAILURES_OPTION = 'tangnest_robotics_online_enroll_failures';

	/** Set for the rest of the request after a successful dashboard reset: [ student_id, password ]. Never persisted. */
	private static ?array $just_reset = null;

	public function __construct() {
		// Layer 1 — WordPress's own notifications about a child account.
		add_filter( 'wp_send_new_user_notification_to_user', [ __CLASS__, 'filter_child_notification' ], 10, 2 );
		add_filter( 'send_password_change_email', [ __CLASS__, 'filter_child_user_email' ], 10, 2 );
		add_filter( 'send_email_change_email', [ __CLASS__, 'filter_child_user_email' ], 10, 2 );

		// Layer 2 — nothing is ever delivered to a `.invalid` address, whoever sends it (Tutor, Tutor Pro, WP).
		add_filter( 'pre_wp_mail', [ __CLASS__, 'filter_pre_wp_mail' ], 1, 2 );

		// Enrollment on payment, whatever path marked the invoice paid.
		add_action( 'tr_invoice_paid', [ __CLASS__, 'on_invoice_paid' ], 10, 2 );

		// Parent dashboard: reset a child's password.
		add_action( 'template_redirect', [ __CLASS__, 'maybe_handle_password_reset' ], 7 );

		if ( is_admin() ) {
			add_action( 'admin_notices', [ __CLASS__, 'render_failure_notice' ] );
		}
	}

	// ------------------------------------------------------------ reporting

	/** Online families with parent, package and invoice resolved — one row per family. */
	public static function get_rows( array $args = [] ): array {
		global $wpdb;

		$args = wp_parse_args( $args, [ 'package_id' => 0, 'search' => '' ] );

		$families_table = TR_DB::table_families();
		$programs_table = TR_DB::table_programs();
		$students_table = TR_DB::table_students();

		$where  = [ TR_Families::type_clause( TR_Families::online_type(), 'f.family_type' ) ];
		$params = [];

		if ( absint( $args['package_id'] ) > 0 ) {
			$where[]  = 'f.package_id = %d';
			$params[] = absint( $args['package_id'] );
		}

		if ( '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$sql = "SELECT f.*, u.display_name, u.user_email, p.name AS package_name, p.tutor_course_id,
					(SELECT COUNT(*) FROM {$students_table} s WHERE s.family_id = f.id AND s.status = 'active') AS active_students
				FROM {$families_table} f
				LEFT JOIN {$wpdb->users} u ON u.ID = f.parent_user_id
				LEFT JOIN {$programs_table} p ON p.id = f.package_id
				WHERE " . implode( ' AND ', $where ) . "
				ORDER BY f.created_at DESC, f.id DESC";

		$rows = $wpdb->get_results( empty( $params ) ? $sql : $wpdb->prepare( $sql, $params ) );

		foreach ( $rows as $row ) {
			$row->invoices = self::invoices_for_family( (int) $row->id );
		}

		return $rows;
	}

	/**
	 * v0.15.0 — an online family can have several invoices (one per time
	 * children were added), oldest first. Cancelled ones are left out, unless
	 * there is nothing else to show.
	 *
	 * @return object[]
	 */
	public static function invoices_for_family( int $family_id ): array {
		$invoices = TR_Invoices::get_by_family( $family_id );
		usort( $invoices, static function ( $a, $b ) {
			return (int) $a->id <=> (int) $b->id;
		} );
		$live = array_values( array_filter( $invoices, static function ( $invoice ) {
			return 'cancelled' !== $invoice->status;
		} ) );

		return ! empty( $live ) ? $live : array_slice( $invoices, -1 );
	}

	/**
	 * Read-only list for staff (v0.14.2): online families marked 'completed'
	 * although they have paid — before v0.14.2 the first payment on a short
	 * package did that by mistake. Nothing here repairs them.
	 *
	 * @return object[] family_id, package_name, last_paid_at
	 */
	public static function completed_with_payment(): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT f.id AS family_id, p.name AS package_name, MAX(i.paid_at) AS last_paid_at
			FROM ' . TR_DB::table_families() . ' f
			INNER JOIN ' . TR_DB::table_invoices() . ' i ON i.family_id = f.id AND i.status = %s
			LEFT JOIN ' . TR_DB::table_programs() . ' p ON p.id = f.package_id
			WHERE ' . TR_Families::type_clause( TR_Families::online_type(), 'f.family_type' ) . ' AND f.status = %s
			GROUP BY f.id, p.name
			ORDER BY f.id ASC',
			[ 'paid', 'completed' ]
		) );
	}

	/** Same definition as the camp and invoice figures: cancelled and waived are excluded from all four. */
	public static function totals_for_rows( array $rows ): array {
		$by_status = [];

		foreach ( $rows as $row ) {
			foreach ( $row->invoices as $invoice ) {
				$by_status[ $invoice->status ] = ( $by_status[ $invoice->status ] ?? 0.0 ) + (float) $invoice->amount;
			}
		}

		return TR_Invoices::totals_from_status_map( $by_status );
	}

	/** The `wp tangnest status` Online block. */
	public static function summary(): array {
		$rows = self::get_rows();

		return [
			'families' => count( $rows ),
			'children' => array_sum( array_map( static fn( $r ) => (int) $r->active_students, $rows ) ),
			'revenue'  => self::totals_for_rows( $rows ),
			'trials'   => TR_Online_Trials::counts(),
		];
	}

	// ------------------------------------------------------------ settings

	const OPTION = 'tangnest_robotics_online_registration';

	public static function login_details_sentence(): string {
		return __( 'Tangnest keeps your children\'s login details so that you can see them on your parent dashboard at any time.', 'tangnest-robotics' );
	}

	/** What a parent agrees to, on both forms and when staff tick it for them (v0.15.1): the text from Settings and the sentence above. Also what is recorded. */
	public static function parent_consent_text(): string {
		return self::settings()['consent_text'] . ' ' . self::login_details_sentence();
	}

	public static function default_consent_text(): string {
		return __( 'I am the parent or legal guardian of the children listed, and I consent to Tangnest creating learning accounts for them and processing their names for this course.', 'tangnest-robotics' );
	}

	public static function settings(): array {
		$saved = get_option( self::OPTION, [] );
		$saved = is_array( $saved ) ? $saved : [];

		$consent = isset( $saved['consent_text'] ) ? trim( (string) $saved['consent_text'] ) : '';
		$trial_terms = isset( $saved['trial_terms_text'] ) ? trim( (string) $saved['trial_terms_text'] ) : '';

		return [
			'enabled'      => ! empty( $saved['enabled'] ),
			'page_id'      => absint( $saved['page_id'] ?? 0 ),
			'notify_email' => isset( $saved['notify_email'] ) && is_email( $saved['notify_email'] ) ? $saved['notify_email'] : '',
			'consent_text' => '' !== $consent ? $consent : self::default_consent_text(),
			// v0.14.0 trial settings. Defaults are ASSUMPTIONS awaiting the owner's confirmation.
			'trial_grace_days'    => isset( $saved['trial_grace_days'] ) ? max( 0, min( 30, (int) $saved['trial_grace_days'] ) ) : 2,
			'trial_reminder_days' => isset( $saved['trial_reminder_days'] ) ? max( 0, min( 30, (int) $saved['trial_reminder_days'] ) ) : 3,
			'max_active_trials'   => isset( $saved['max_active_trials'] ) ? max( 0, (int) $saved['max_active_trials'] ) : 20,
			'trial_terms_text'    => '' !== $trial_terms ? $trial_terms : TR_Online_Trials::default_terms_text(),
		];
	}

	// ------------------------------------------------------- mail suppression

	public static function is_placeholder_email( string $email ): bool {
		return 1 === preg_match( '/\.invalid$/i', trim( $email ) );
	}

	public static function is_child_user( $user ): bool {
		if ( ! $user instanceof WP_User ) {
			$user = is_numeric( $user ) ? get_userdata( (int) $user ) : null;
		}
		if ( ! $user ) {
			return false;
		}

		return (int) get_user_meta( $user->ID, self::META_CHILD_FAMILY, true ) > 0 || self::is_placeholder_email( (string) $user->user_email );
	}

	/** wp_send_new_user_notification_to_user( $send, $user ) */
	public static function filter_child_notification( $send, $user = null ) {
		return self::is_child_user( $user ) ? false : $send;
	}

	/** send_password_change_email / send_email_change_email( $send, $user, $userdata ) */
	public static function filter_child_user_email( $send, $user = null ) {
		return self::is_child_user( is_array( $user ) ? get_userdata( (int) ( $user['ID'] ?? 0 ) ) : $user ) ? false : $send;
	}

	/**
	 * Short-circuits wp_mail() for `.invalid` recipients. Every recipient
	 * `.invalid` → nothing is sent (returns false, logs one line). A mixed
	 * list is re-sent without the placeholders so a real recipient (e.g. the
	 * course instructor on a Tutor Pro enrollment email) is not lost.
	 *
	 * @param null|bool $short_circuit
	 */
	public static function filter_pre_wp_mail( $short_circuit, $atts ) {
		if ( null !== $short_circuit || ! is_array( $atts ) || empty( $atts['to'] ) ) {
			return $short_circuit;
		}

		$to      = is_array( $atts['to'] ) ? $atts['to'] : explode( ',', (string) $atts['to'] );
		$real    = [];
		$dropped = 0;

		foreach ( $to as $recipient ) {
			$recipient = trim( (string) $recipient );
			if ( '' === $recipient ) {
				continue;
			}
			$address = preg_match( '/<([^>]+)>/', $recipient, $m ) ? $m[1] : $recipient;
			if ( self::is_placeholder_email( $address ) ) {
				$dropped++;
			} else {
				$real[] = $recipient;
			}
		}

		if ( 0 === $dropped ) {
			return $short_circuit;
		}

		TR_Logger::info( 'Mail to a .invalid placeholder address dropped', [
			'subject'          => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
			'dropped'          => $dropped,
			'real_recipients'  => count( $real ),
		] );

		if ( empty( $real ) ) {
			return false;
		}

		// Re-send to the real recipients only. No placeholder remains, so this cannot recurse into the branch above.
		$atts['to'] = $real;
		return (bool) wp_mail( $atts['to'], $atts['subject'] ?? '', $atts['message'] ?? '', $atts['headers'] ?? '', $atts['attachments'] ?? [] );
	}

	// ----------------------------------------------------------- child accounts

	private const WORDS = [
		'apple', 'bird', 'blue', 'boat', 'book', 'bread', 'brave', 'bridge', 'bright', 'cake', 'camel', 'candle', 'cloud', 'clover', 'coral', 'daisy',
		'dance', 'dolphin', 'dragon', 'drum', 'eagle', 'earth', 'ember', 'falcon', 'field', 'flame', 'forest', 'fox', 'frog', 'garden', 'giant', 'gold',
		'grape', 'green', 'happy', 'harbor', 'hill', 'honey', 'island', 'jungle', 'kite', 'lake', 'lemon', 'lion', 'maple', 'meadow', 'mango', 'moon',
		'mountain', 'music', 'nest', 'ocean', 'olive', 'orange', 'panda', 'pearl', 'pilot', 'planet', 'rabbit', 'rain', 'river', 'robot', 'rocket', 'sand',
		'silver', 'sky', 'smile', 'snow', 'spark', 'star', 'storm', 'sun', 'swift', 'tiger', 'tree', 'turtle', 'valley', 'violet', 'wave', 'whale',
		'wind', 'wolf', 'yellow', 'zebra', 'acorn', 'anchor', 'beach', 'castle', 'comet', 'crown', 'dream', 'engine', 'feather', 'galaxy', 'jewel', 'lantern',
	];

	/**
	 * One word of 4 to 6 letters and two digits, e.g. "lion42" (v0.15.1, the
	 * owner's choice: children of 11 to 14 type it themselves). Secure random
	 * source, but only 8,900 possibilities (89 words × 100): what keeps a
	 * stranger out is a limit on login attempts, not the password. Never
	 * logged; the encrypted copy is TR_Child_Passwords' business.
	 */
	public static function generate_password(): string {
		$words = array_values( array_filter( self::WORDS, static function ( $word ) {
			return strlen( $word ) >= 4 && strlen( $word ) <= 6;
		} ) );

		return $words[ random_int( 0, count( $words ) - 1 ) ] . sprintf( '%02d', random_int( 0, 99 ) );
	}

	public static function generate_username( string $first_name ): string {
		$base = strtolower( (string) sanitize_user( remove_accents( $first_name ), true ) );
		$base = substr( preg_replace( '/[^a-z0-9]/', '', $base ), 0, 14 );
		if ( '' === $base ) {
			$base = 'student';
		}

		for ( $i = 0; $i < 20; $i++ ) {
			$candidate = $base . random_int( 100, 9999 );
			if ( ! username_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return $base . bin2hex( random_bytes( 4 ) );
	}

	public static function placeholder_email(): string {
		return 'child-' . bin2hex( random_bytes( 6 ) ) . '@' . self::PLACEHOLDER_DOMAIN;
	}

	/**
	 * Creates one child's WordPress user. Role `subscriber` — Tutor has no
	 * student role on this site and treats ordinary users as students; a
	 * subscriber carries no capability beyond `read`. Called inside the
	 * registration transaction: a failure throws and the whole thing rolls
	 * back, WP users included.
	 *
	 * @return array{user_id:int, username:string, password:string, email:string, placeholder:bool}
	 */
	public static function create_child_user( string $first_name, string $last_name, string $email ): array {
		$placeholder = '' === $email;
		$email       = $placeholder ? self::placeholder_email() : $email;
		$username    = self::generate_username( $first_name );
		$password    = self::generate_password();

		$user_id = wp_insert_user( [
			'user_login'   => $username,
			'user_email'   => $email,
			'user_pass'    => $password,
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'display_name' => trim( $first_name . ' ' . $last_name ),
			'role'         => 'subscriber',
		] );

		if ( is_wp_error( $user_id ) ) {
			throw new RuntimeException( 'child user: ' . $user_id->get_error_message() );
		}

		return [
			'user_id'     => (int) $user_id,
			'username'    => $username,
			'password'    => $password,
			'email'       => $email,
			'placeholder' => $placeholder,
		];
	}

	/** The meta that makes a child account recognisable (and unlinkable from any parent capability). */
	public static function link_child_user( int $user_id, int $family_id, int $student_id ): void {
		update_user_meta( $user_id, self::META_CHILD_FAMILY, $family_id );
		update_user_meta( $user_id, self::META_CHILD_STUDENT, $student_id );
	}

	/**
	 * v0.15.0 — children, their accounts, the parent's consent, ONE invoice and
	 * its lines. The one place this happens: the registration form, the parent's
	 * "Add a child" and the staff screens all come here. Must run inside the
	 * caller's transaction; throws on any failure so the caller rolls back.
	 *
	 * @param array $children    [ first_name, last_name, email ] each.
	 * @param array $shares      Price of each child before any discount, same order.
	 * @param array $invoice     amount, start, end, due, is_trial.
	 * @param array $consent     text, parent_user_id, source, recorded_by.
	 * @param array $child_users Filled with user_id => true as accounts are made, for the cache clean-up after a rollback.
	 * @return array{invoice_id:int, credentials:array} The passwords exist only in this return value.
	 */
	public static function create_children_with_invoice( int $family_id, object $package, array $children, array $shares, array $invoice, array $consent, array &$child_users ): array {
		$credentials = [];
		$snapshot    = [];
		$student_ids = [];

		foreach ( $children as $child ) {
			$name       = trim( $child['first_name'] . ' ' . $child['last_name'] );
			$student_id = TR_Students::insert( [
				'family_id'  => $family_id,
				'first_name' => $child['first_name'],
				'last_name'  => $child['last_name'],
				'status'     => 'active',
			] );
			if ( $student_id <= 0 ) {
				throw new RuntimeException( 'child insert failed' );
			}

			$account = self::create_child_user( $child['first_name'], $child['last_name'], (string) ( $child['email'] ?? '' ) );
			$child_users[ $account['user_id'] ] = true;

			if ( ! TR_Students::set_wp_user_id( $student_id, $account['user_id'] ) ) {
				throw new RuntimeException( 'child link failed' );
			}
			self::link_child_user( $account['user_id'], $family_id, $student_id );
			TR_Child_Passwords::store( $account['user_id'], $account['password'] );
			update_user_meta( $account['user_id'], self::META_CONSENT, [
				'date'           => current_time( 'mysql' ),
				'text'           => (string) $consent['text'],
				'parent_user_id' => (int) $consent['parent_user_id'],
				'source'         => (string) $consent['source'],
				'recorded_by'    => (int) ( $consent['recorded_by'] ?? 0 ),
			] );

			$student_ids[] = $student_id;
			$credentials[] = [ 'name' => $name, 'username' => $account['username'], 'password' => $account['password'] ];
			$snapshot[]    = [ 'student_name' => $name, 'package_name' => $package->name, 'month_number' => null, 'months_total' => null ];
		}

		$invoice_id = TR_Invoices::insert( [
			'family_id'        => $family_id,
			'period'           => substr( $invoice['end'], 0, 7 ),
			'period_start'     => $invoice['start'],
			'period_end'       => $invoice['end'],
			'amount'           => (float) $invoice['amount'],
			'currency'         => 'RWF',
			'status'           => 'pending',
			'due_date'         => $invoice['due'],
			'issued_at'        => current_time( 'mysql' ),
			'student_snapshot' => $snapshot,
		] );
		if ( $invoice_id <= 0 ) {
			throw new RuntimeException( 'invoice insert failed' );
		}

		foreach ( $student_ids as $i => $student_id ) {
			$written = TR_Invoice_Lines::insert( [
				'invoice_id'  => $invoice_id,
				'student_id'  => $student_id,
				'package_id'  => (int) $package->id,
				'course_id'   => (int) ( $package->tutor_course_id ?? 0 ),
				'description' => $credentials[ $i ]['name'] . ' — ' . $package->name,
				'amount'      => $shares[ $i ],
				'is_trial'    => ! empty( $invoice['is_trial'] ),
			] );
			if ( ! $written ) {
				throw new RuntimeException( 'invoice line insert failed' );
			}
		}

		return [ 'invoice_id' => $invoice_id, 'credentials' => $credentials ];
	}

	// ------------------------------------------------------------- enrollment

	public static function tutor_available(): bool {
		return function_exists( 'tutor_utils' );
	}

	/** True for an invoice that belongs to an online family. */
	public static function invoice_is_online( object $invoice ): bool {
		$family = TR_Families::get( (int) $invoice->family_id );

		return null !== $family && TR_Families::is_online( $family );
	}

	/** tr_invoice_paid listener. Never throws: a failed enrollment must not break the webhook's 200. */
	public static function on_invoice_paid( $invoice_id, $previous_status = '' ): void {
		try {
			$invoice = TR_Invoices::get( (int) $invoice_id );
			if ( null === $invoice || ! self::invoice_is_online( $invoice ) ) {
				return;
			}

			// A waived or cancelled invoice that later gets "paid" is a case for a human:
			// enrolling a waived family is a deliberate admin action only.
			if ( in_array( $previous_status, [ 'waived', 'cancelled' ], true ) ) {
				TR_Logger::warning( 'Online invoice marked paid after being waived/cancelled — not enrolling', [
					'invoice_id'      => (int) $invoice_id,
					'previous_status' => $previous_status,
				] );
				self::record_failure( (int) $invoice_id, sprintf( 'Invoice was %s before it was paid; children were not enrolled automatically.', $previous_status ) );
				return;
			}

			// A trial family (running or suspended) is converted by the payment
			// that leaves no trial invoice open (v0.15.0: there can be several);
			// convert() restores access through the same enrollment path. Until
			// then only the children on this invoice are opened, below.
			$family = TR_Families::get( (int) $invoice->family_id );
			if ( $family && TR_Invoice_Lines::is_trial_invoice( (int) $invoice_id )
				&& in_array( TR_Online_Trials::status( $family ), [ TR_Online_Trials::STATUS_ACTIVE, TR_Online_Trials::STATUS_SUSPENDED ], true )
				&& empty( TR_Online_Trials::open_invoices( $family ) )
				&& TR_Online_Trials::convert( $family, (int) $invoice_id, 'payment' ) ) {
				return;
			}

			self::enroll_for_invoice( (int) $invoice_id, 'payment' );
		} catch ( \Throwable $e ) {
			TR_Logger::error( 'Online enrollment: unexpected error', [ 'invoice_id' => (int) $invoice_id, 'reason' => $e->getMessage() ] );
			self::record_failure( (int) $invoice_id, 'Unexpected error: ' . $e->getMessage() );
		}
	}

	/**
	 * Enrolls the active children THIS INVOICE is for (v0.15.0 — until then:
	 * all of the family's) in the package's Tutor course. Idempotent: a child already enrolled is left alone and
	 * counted, so a webhook replay or the admin/CLI re-run never doubles
	 * anything. Refuses unless the invoice is actually paid (a waived invoice
	 * is a different status, so it is refused too). Logs every attempt.
	 *
	 * @param string $source 'payment' | 'admin' | 'cli'
	 * @return array{ok:bool, enrolled:int, already:int, failed:int, message:string}
	 */
	public static function enroll_for_invoice( int $invoice_id, string $source ): array {
		$fail = static function ( string $message, int $failed = 0 ) use ( $invoice_id, $source ): array {
			TR_Logger::error( 'Online enrollment not done', [ 'invoice_id' => $invoice_id, 'source' => $source, 'reason' => $message ] );
			return [ 'ok' => false, 'enrolled' => 0, 'already' => 0, 'failed' => $failed, 'message' => $message ];
		};

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			return $fail( 'Invoice not found.' );
		}
		$family = TR_Families::get( (int) $invoice->family_id );
		if ( null === $family || ! TR_Families::is_online( $family ) ) {
			return $fail( 'Invoice does not belong to an online-course family.' );
		}

		// Paid, or a RUNNING trial whose invoice is still open (its children are meant to have access).
		// Waived, cancelled, a suspended trial, and a pay-first invoice next to a running trial stay refused.
		$running_trial = TR_Online_Trials::STATUS_ACTIVE === TR_Online_Trials::status( $family ) && in_array( $invoice->status, [ 'pending', 'overdue' ], true )
			&& TR_Invoice_Lines::is_trial_invoice( $invoice_id );
		if ( 'paid' !== $invoice->status && ! $running_trial ) {
			return $fail( sprintf( 'Invoice is %s, not paid and not a running trial — nothing to enroll.', $invoice->status ) );
		}

		$package   = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$course_id = $package ? (int) ( $package->tutor_course_id ?? 0 ) : 0;
		if ( $course_id <= 0 ) {
			self::record_failure( $invoice_id, 'The package has no Tutor course set.' );
			return $fail( 'The package has no Tutor course set.' );
		}

		if ( ! self::tutor_available() ) {
			self::record_failure( $invoice_id, 'Tutor LMS is not active — children could not be enrolled. Activate it, then use "Re-run enrollment".' );
			return $fail( 'Tutor LMS is not active.' );
		}

		return self::enroll_family( $family, $course_id, $invoice_id, $source );
	}

	/**
	 * Free-trial enrollment at registration, or of a child added to a running
	 * trial: the invoice is still UNPAID. Only for a family whose trial is
	 * running. Without an invoice number: the family's first trial invoice.
	 */
	public static function enroll_trial( int $family_id, int $invoice_id = 0 ): array {
		$family  = TR_Families::get( $family_id );
		$invoice = null;
		foreach ( $family ? TR_Online_Trials::invoices( $family ) : [] as $candidate ) {
			if ( 0 === $invoice_id || (int) $candidate->id === $invoice_id ) {
				$invoice = $candidate;
				break;
			}
		}
		if ( null === $family || null === $invoice || ! TR_Families::is_online( $family ) || TR_Online_Trials::STATUS_ACTIVE !== TR_Online_Trials::status( $family ) ) {
			TR_Logger::error( 'Online trial enrollment refused: not a running trial', [ 'family_id' => $family_id ] );
			return [ 'ok' => false, 'enrolled' => 0, 'already' => 0, 'failed' => 0, 'message' => 'Not a running trial.' ];
		}

		$package   = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$course_id = $package ? (int) ( $package->tutor_course_id ?? 0 ) : 0;
		if ( $course_id <= 0 || ! self::tutor_available() ) {
			$msg = $course_id <= 0 ? 'The package has no Tutor course set.' : 'Tutor LMS is not active — children could not be enrolled. Activate it, then use "Re-run enrollment".';
			self::record_failure( (int) $invoice->id, $msg );
			TR_Logger::error( 'Online trial enrollment not done', [ 'family_id' => $family_id, 'reason' => $msg ] );
			return [ 'ok' => false, 'enrolled' => 0, 'already' => 0, 'failed' => 0, 'message' => $msg ];
		}

		return self::enroll_family( $family, $course_id, (int) $invoice->id, 'trial' );
	}

	/**
	 * Every Tutor enrollment row of one child for one course, newest first,
	 * whatever its status. Read straight from the posts table on purpose:
	 * Tutor 4's is_enrolled() keeps answering "no" for the rest of a request
	 * once it has said so, and never reports a cancelled row. Reads only —
	 * creating, approving and cancelling stay with Tutor's own functions.
	 *
	 * @return object[] ID, post_status
	 */
	private static function enrollment_rows( int $course_id, int $user_id ): array {
		global $wpdb;

		if ( $course_id <= 0 || $user_id <= 0 ) {
			return [];
		}

		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type = %s AND post_parent = %d AND post_author = %d ORDER BY ID DESC",
			[ 'tutor_enrolled', $course_id, $user_id ]
		) );
	}

	/** @param object[] $rows From enrollment_rows(). */
	private static function has_completed_row( array $rows ): bool {
		return in_array( 'completed', array_column( $rows, 'post_status' ), true );
	}

	/**
	 * Makes sure one child can open the course. A cancelled (suspended)
	 * enrollment is RE-APPROVED in place — Tutor's do_enroll() only looks for a
	 * completed enrollment, so on a cancelled one it would insert a second.
	 * Works with Tutor 3.9.5 and 4.x (see enrollment_rows()).
	 *
	 * @return string 'already' | 'restored' | 'enrolled' | 'failed'
	 */
	public static function ensure_course_access( int $course_id, int $user_id, int $anchor_invoice_id ): string {
		try {
			$tutor = tutor_utils();

			$rows = self::enrollment_rows( $course_id, $user_id );
			if ( self::has_completed_row( $rows ) ) {
				return 'already';
			}

			// An enrollment that exists but is not COMPLETED (a suspended trial's
			// 'cancelled' row, or a 'pending' one left by an earlier failed run)
			// is approved in place — the newest, if there are several; the others
			// are left alone. do_enroll() would insert another row.
			if ( ! empty( $rows ) ) {
				$tutor->update_enrollments( 'completed', [ (int) $rows[0]->ID ] );

				return self::has_completed_row( self::enrollment_rows( $course_id, $user_id ) ) ? 'restored' : 'failed';
			}

			// The order id is 0 ON PURPOSE. Tutor treats a non-zero $order_id as an
			// order of its monetization engine: with monetize_by = wc it calls
			// wc_get_order( $order_id )->update_meta_data(), and our invoice id is
			// not a WooCommerce order (wc_get_order() returns false => fatal "on
			// bool" after the row was inserted; worse, an id that DID match a real
			// order would stamp it). Our invoice is linked through user meta instead.
			//
			// $fire_hook stays true: Tutor Pro's bookkeeping hangs off Tutor's
			// enrollment hooks. Its emails to a placeholder address are dropped by
			// filter_pre_wp_mail().
			$enrollment_id = (int) $tutor->do_enroll( $course_id, 0, $user_id );
			if ( $enrollment_id <= 0 ) {
				return 'failed';
			}

			// A PAID Tutor course makes do_enroll() create the row as 'pending',
			// which Tutor does not treat as enrolled. Approve it, then CHECK.
			if ( ! self::has_completed_row( self::enrollment_rows( $course_id, $user_id ) ) ) {
				$tutor->update_enrollments( 'completed', [ $enrollment_id ] );
			}

			return self::has_completed_row( self::enrollment_rows( $course_id, $user_id ) ) ? 'enrolled' : 'failed';
		} catch ( \Throwable $e ) {
			// One child's error must never stop the others.
			TR_Logger::error( 'Online enrollment: Tutor call threw', [ 'user_id' => $user_id, 'course_id' => $course_id, 'invoice_id' => $anchor_invoice_id, 'reason' => $e->getMessage() ] );

			return 'failed';
		}
	}

	private static function enroll_family( object $family, int $course_id, int $invoice_id, string $source ): array {
		$enrolled = 0;
		$already  = 0;
		$failed   = 0;

		$students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'status' => 'active', 'per_page' => 50 ] );
		foreach ( TR_Invoice_Lines::students_for_invoice( (int) $family->id, $invoice_id, $students ) as $student ) {
			$user_id = (int) ( $student->wp_user_id ?? 0 );
			if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
				$failed++;
				TR_Logger::error( 'Online enrollment: child has no WordPress user', [ 'invoice_id' => $invoice_id, 'student_id' => (int) $student->id ] );
				continue;
			}

			$result = self::ensure_course_access( $course_id, $user_id, $invoice_id );

			if ( 'already' === $result ) {
				$already++;
				TR_Logger::info( 'Online enrollment: already enrolled, skipped', [ 'invoice_id' => $invoice_id, 'student_id' => (int) $student->id, 'user_id' => $user_id, 'course_id' => $course_id, 'source' => $source ] );
				continue;
			}

			if ( 'enrolled' === $result || 'restored' === $result ) {
				$enrolled++;
				update_user_meta( $user_id, self::META_ENROLLED_VIA, $invoice_id );
				TR_Logger::info( 'Online enrollment: ' . $result, [ 'invoice_id' => $invoice_id, 'student_id' => (int) $student->id, 'user_id' => $user_id, 'course_id' => $course_id, 'source' => $source ] );
			} else {
				$failed++;
				TR_Logger::error( 'Online enrollment: do_enroll failed', [ 'invoice_id' => $invoice_id, 'student_id' => (int) $student->id, 'user_id' => $user_id, 'course_id' => $course_id, 'source' => $source ] );
			}
		}

		if ( $failed > 0 ) {
			self::record_failure( $invoice_id, sprintf( '%d child(ren) could not be enrolled.', $failed ) );
		} else {
			self::clear_failure( $invoice_id );
		}

		if ( $enrolled > 0 ) {
			TR_Family_Events::record(
				(int) $family->id,
				'online_enrolled',
				sprintf(
					/* translators: 1: number enrolled, 2: invoice ID */
					__( '%1$d child(ren) enrolled in the course (invoice #%2$d)', 'tangnest-robotics' ),
					$enrolled,
					$invoice_id
				),
				null,
				(string) $invoice_id
			);
		}

		$message = sprintf( '%d enrolled, %d already enrolled, %d failed.', $enrolled, $already, $failed );
		TR_Logger::info( 'Online enrollment finished', [ 'invoice_id' => $invoice_id, 'source' => $source, 'enrolled' => $enrolled, 'already' => $already, 'failed' => $failed ] );

		return [ 'ok' => 0 === $failed, 'enrolled' => $enrolled, 'already' => $already, 'failed' => $failed, 'message' => $message ];
	}

	// ------------------------------------------------------ failures & notices

	public static function failures(): array {
		$failures = get_option( self::FAILURES_OPTION, [] );

		return is_array( $failures ) ? $failures : [];
	}

	private static function record_failure( int $invoice_id, string $message ): void {
		$failures                = self::failures();
		$failures[ $invoice_id ] = [ 'time' => current_time( 'mysql' ), 'message' => $message ];
		update_option( self::FAILURES_OPTION, $failures, false );
	}

	public static function clear_failure( int $invoice_id ): void {
		$failures = self::failures();
		if ( isset( $failures[ $invoice_id ] ) ) {
			unset( $failures[ $invoice_id ] );
			update_option( self::FAILURES_OPTION, $failures, false );
		}
	}

	/** Not silent: an unenrolled paid family shows on every plugin screen until it is fixed. */
	public static function render_failure_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		$failures = self::failures();
		if ( empty( $failures ) ) {
			return;
		}

		$url = add_query_arg( [ 'page' => self::ADMIN_PAGE ], admin_url( 'admin.php' ) );
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'Online course: some paid children are not enrolled.', 'tangnest-robotics' ); ?></strong>
				<?php
				echo esc_html( implode( ' ', array_map(
					static function ( $invoice_id, $f ) {
						return sprintf( '#%d — %s', (int) $invoice_id, (string) ( $f['message'] ?? '' ) );
					},
					array_keys( $failures ),
					$failures
				) ) );
				?>
				<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Open Online', 'tangnest-robotics' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Cancelled or waived AFTER children were enrolled: access is kept (owner
	 * decision), so the admin gets a warning on the Online screen and
	 * revokes by hand if they want to.
	 */
	public static function has_enrolled_children( int $family_id, int $invoice_id = 0 ): bool {
		$students = TR_Students::get_list( [ 'family_id' => $family_id, 'per_page' => 50 ] );
		if ( $invoice_id > 0 ) {
			$students = TR_Invoice_Lines::students_for_invoice( $family_id, $invoice_id, $students );
		}
		foreach ( $students as $student ) {
			$user_id = (int) ( $student->wp_user_id ?? 0 );
			if ( $user_id > 0 && (int) get_user_meta( $user_id, self::META_ENROLLED_VIA, true ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Permanently removes a child's Tutor enrollment row(s), whatever their
	 * status (pending and cancelled included) — used only by the family delete
	 * tool. Finds them with enrollment_rows() and deletes each with
	 * wp_delete_post(); no raw SQL delete.
	 */
	public static function delete_child_enrollments( object $family, int $user_id ): int {
		if ( ! self::tutor_available() || $user_id <= 0 || empty( $family->package_id ) ) {
			return 0;
		}

		$package   = TR_Programs::get( (int) $family->package_id );
		$course_id = $package ? (int) ( $package->tutor_course_id ?? 0 ) : 0;
		$deleted   = 0;

		// A child should have one row per course, but never leave one behind.
		foreach ( self::enrollment_rows( $course_id, $user_id ) as $row ) {
			if ( ! wp_delete_post( (int) $row->ID, true ) ) {
				continue;
			}
			$deleted++;
			do_action( 'tutor_after_enrollment_deleted', $course_id, $user_id );
		}

		if ( $deleted > 0 ) {
			TR_Logger::info( 'Online family delete: Tutor enrollment removed', [ 'family_id' => (int) $family->id, 'user_id' => $user_id, 'course_id' => $course_id, 'rows' => $deleted ] );
		}

		return $deleted;
	}

	/** True when an enrollment failure is recorded for one of this family's invoices — access was NOT granted. */
	public static function enrollment_failed( int $family_id ): bool {
		$failures = self::failures();
		foreach ( self::invoices_for_family( $family_id ) as $invoice ) {
			if ( isset( $failures[ (int) $invoice->id ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Which children can open the course now (student id => true): the ones on
	 * a paid invoice, or on an invoice of a running trial. Never a child whose
	 * enrollment failed.
	 */
	public static function open_children( object $family, array $students ): array {
		$open     = [];
		$failures = self::failures();
		$running  = TR_Online_Trials::STATUS_ACTIVE === TR_Online_Trials::status( $family );

		foreach ( self::invoices_for_family( (int) $family->id ) as $invoice ) {
			$granted = 'paid' === $invoice->status || ( $running && TR_Invoice_Lines::is_trial_invoice( (int) $invoice->id ) );
			if ( ! $granted || isset( $failures[ (int) $invoice->id ] ) ) {
				continue;
			}
			foreach ( TR_Invoice_Lines::students_for_invoice( (int) $family->id, (int) $invoice->id, $students ) as $student ) {
				$open[ (int) $student->id ] = true;
			}
		}

		return $open;
	}

	/**
	 * The real enrollment state of the children on one invoice, for the Online screen:
	 * 'failed' | 'suspended' | 'enrolled' | 'waiting' (nothing owed to the
	 * parent yet: pay-first and unpaid) | 'not_enrolled'.
	 */
	public static function enrollment_state( object $family, ?object $invoice ): string {
		$on_trial = null === $invoice || TR_Invoice_Lines::is_trial_invoice( (int) $invoice->id );

		if ( null !== $invoice && isset( self::failures()[ (int) $invoice->id ] ) ) {
			return 'failed';
		}
		if ( TR_Online_Trials::STATUS_SUSPENDED === TR_Online_Trials::status( $family ) && $on_trial && ! ( $invoice && 'paid' === $invoice->status ) ) {
			return 'suspended';
		}
		if ( self::has_enrolled_children( (int) $family->id, $invoice ? (int) $invoice->id : 0 ) ) {
			return 'enrolled';
		}
		$trial_open = $on_trial && TR_Online_Trials::STATUS_ACTIVE === TR_Online_Trials::status( $family );

		return ( $invoice && 'paid' === $invoice->status ) || $trial_open ? 'not_enrolled' : 'waiting';
	}

	// -------------------------------------------------- parent dashboard panel

	public static function maybe_handle_password_reset(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['tr_online_reset_student'] ) ) {
			return;
		}

		$student_id = absint( $_POST['tr_online_reset_student'] );
		if ( $student_id <= 0 || ! is_user_logged_in() ) {
			return;
		}

		check_admin_referer( 'tr_online_reset_' . $student_id, 'tr_online_reset_nonce' );

		// Ownership: the family comes ONLY from the signed-in user, never from the request.
		$family  = TR_Families::get_online_by_user( get_current_user_id() );
		$student = TR_Students::get( $student_id );

		if ( null === $family || null === $student || ! TR_Families::is_online( $family ) || (int) $student->family_id !== (int) $family->id || empty( $student->wp_user_id ) ) {
			TR_Logger::warning( 'Online password reset refused', [ 'user_id' => get_current_user_id(), 'student_id' => $student_id ] );
			return;
		}

		$child = get_userdata( (int) $student->wp_user_id );
		if ( ! $child || (int) get_user_meta( $child->ID, self::META_CHILD_FAMILY, true ) !== (int) $family->id ) {
			TR_Logger::warning( 'Online password reset refused: not a child account of this family', [ 'user_id' => get_current_user_id(), 'student_id' => $student_id ] );
			return;
		}

		$password = self::generate_password();
		wp_set_password( $password, $child->ID ); // sends no email.
		if ( class_exists( 'WP_Session_Tokens' ) ) {
			WP_Session_Tokens::get_instance( $child->ID )->destroy_all();
		}

		// Only the fact is logged.
		TR_Logger::info( 'Online child password reset by parent', [ 'family_id' => (int) $family->id, 'student_id' => $student_id ] );

		// v0.15.1: the card shows the saved copy. The redirect means that a
		// refresh of the page does not make yet another password.
		$dashboard_url = TR_Parent_Dashboard::get_url();
		if ( TR_Child_Passwords::store( (int) $child->ID, $password ) && '' !== $dashboard_url ) {
			wp_safe_redirect( $dashboard_url . '#tr-child-' . $student_id );
			exit;
		}

		// No key in wp-config.php: the password exists only in this request, for the page below.
		self::$just_reset = [ 'student_id' => $student_id, 'password' => $password ];
	}

	/** Rendered from templates/parent-dashboard.php for online families only. */
	public static function render_dashboard_panel( object $family, array $students ): void {
		$package   = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$course_id = $package ? (int) ( $package->tutor_course_id ?? 0 ) : 0;
		$any       = false;

		TR_Online_Trials::render_banner( $family );
		// Paid, or in a running trial — but never promise access we have not actually granted.
		$open    = self::open_children( $family, $students );
		$paid    = ! empty( $open );
		$waiting = [];

		foreach ( $students as $student ) {
			if ( ! empty( $student->wp_user_id ) ) {
				$any = true;
				if ( 'active' === $student->status && ! isset( $open[ (int) $student->id ] ) ) {
					$waiting[] = TR_Invoice_Lines::child_name( $student );
				}
			}
		}
		if ( ! $any ) {
			return;
		}
		?>
		<?php if ( TR_Access_Tokens::is_link_session() ) : ?>
			<p class="tr-dashboard__due-sub tr-dashboard__link-note"><?php esc_html_e( 'You are viewing this page through your access link. Do not forward the link.', 'tangnest-robotics' ); ?></p>
		<?php endif; ?>
		<h3 class="tr-dashboard__section-title"><?php esc_html_e( 'Your children\'s learning accounts', 'tangnest-robotics' ); ?></h3>
		<p class="tr-dashboard__due-sub">
			<?php
			echo esc_html( $paid
				? __( 'Payment received — the course is open. Each child signs in with the username and password below.', 'tangnest-robotics' )
				: __( 'The course opens as soon as your payment is confirmed.', 'tangnest-robotics' ) );
			if ( $paid && ! empty( $waiting ) ) {
				/* translators: %s: names of the children whose invoice is not paid yet */
				echo ' ' . esc_html( sprintf( __( 'For %s it opens as soon as that payment is confirmed.', 'tangnest-robotics' ), implode( ', ', $waiting ) ) );
			}
			?>
			<?php if ( $paid && $course_id > 0 && get_permalink( $course_id ) ) : ?>
				<a href="<?php echo esc_url( wp_login_url( get_permalink( $course_id ) ) ); ?>"><?php esc_html_e( 'Open the course', 'tangnest-robotics' ); ?></a>
			<?php endif; ?>
		</p>
		<div class="tr-dashboard__cards">
			<?php foreach ( $students as $student ) : ?>
				<?php
				if ( empty( $student->wp_user_id ) ) {
					continue;
				}
				$child = get_userdata( (int) $student->wp_user_id );
				if ( ! $child ) {
					continue;
				}
				// Ownership again, right where a password is shown: a child account of THIS family.
				$is_ours   = (int) get_user_meta( $child->ID, self::META_CHILD_FAMILY, true ) === (int) $family->id;
				$password  = $is_ours ? TR_Child_Passwords::readable( $child ) : null;
				$only_once = null === $password && null !== self::$just_reset && (int) self::$just_reset['student_id'] === (int) $student->id;
				$password  = $only_once ? self::$just_reset['password'] : $password;
				?>
				<div class="tr-dashboard__card" id="tr-child-<?php echo esc_attr( (int) $student->id ); ?>">
					<h3><?php echo esc_html( trim( $student->first_name . ' ' . $student->last_name ) ); ?></h3>
					<p class="tr-dashboard__program tr-dashboard__login-row"><?php esc_html_e( 'Username:', 'tangnest-robotics' ); ?> <strong class="tr-dashboard__login-value"><?php echo esc_html( $child->user_login ); ?></strong> <?php self::copy_button( __( 'Copy', 'tangnest-robotics' ), __( 'Copy username', 'tangnest-robotics' ) ); ?></p>
					<?php if ( null !== $password ) : ?>
						<?php if ( $only_once ) : ?>
							<p class="tr-dashboard__notice tr-dashboard__notice--token" role="status"><?php esc_html_e( 'New password — shown only this once, please write it down:', 'tangnest-robotics' ); ?></p>
						<?php endif; ?>
						<p class="tr-dashboard__program tr-dashboard__login-row"><?php esc_html_e( 'Password:', 'tangnest-robotics' ); ?> <strong class="tr-dashboard__login-value"><?php echo esc_html( $password ); ?></strong> <?php self::copy_button( __( 'Copy', 'tangnest-robotics' ), __( 'Copy password', 'tangnest-robotics' ) ); ?></p>
						<p class="tr-dashboard__login-row"><span class="tr-dashboard__login-value tr-dashboard__login-both" hidden><?php echo esc_html( __( 'Username:', 'tangnest-robotics' ) . ' ' . $child->user_login . "\n" . __( 'Password:', 'tangnest-robotics' ) . ' ' . $password ); ?></span> <?php self::copy_button( __( 'Copy both', 'tangnest-robotics' ) ); ?></p>
					<?php elseif ( TR_Child_Passwords::is_ready() ) : ?>
						<p class="tr-dashboard__program"><?php esc_html_e( 'Press "Get a new password" once. After that you always see the password here.', 'tangnest-robotics' ); ?></p>
					<?php endif; ?>
					<form method="post" action="">
						<?php wp_nonce_field( 'tr_online_reset_' . (int) $student->id, 'tr_online_reset_nonce' ); ?>
						<input type="hidden" name="tr_online_reset_student" value="<?php echo esc_attr( (int) $student->id ); ?>">
						<button type="submit" class="tr-dashboard__notice-dismiss" style="position:static;min-height:44px;padding:0 14px;"><?php esc_html_e( 'Get a new password', 'tangnest-robotics' ); ?></button>
					</form>
				</div>
			<?php endforeach; ?>
		</div>
		<script>
		(function () {
			document.querySelectorAll('.tr-dashboard__copy').forEach(function (button) {
				var value = button.parentNode.querySelector('.tr-dashboard__login-value'), label = button.textContent, timer;
				function copied() {
					button.textContent = button.getAttribute('data-copied');
					clearTimeout(timer);
					timer = setTimeout(function () { button.textContent = label; }, 2000);
				}
				// No clipboard (old or in-app browser): select the text, so it can be copied by hand.
				function select() {
					var hidden = value.hidden, range = document.createRange(), selection = window.getSelection(), ok = false;
					value.hidden = false;
					range.selectNodeContents(value);
					selection.removeAllRanges();
					selection.addRange(range);
					try { ok = document.execCommand('copy'); } catch (e) {}
					if (ok) { value.hidden = hidden; copied(); }
				}
				button.addEventListener('click', function () {
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(value.textContent).then(copied, select);
					} else {
						select();
					}
				});
			});
		})();
		</script>
		<?php
	}

	private static function copy_button( string $text, string $label = '' ): void {
		echo '<button type="button" class="tr-dashboard__copy" aria-live="polite"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . ' data-copied="' . esc_attr__( 'Copied', 'tangnest-robotics' ) . '">' . esc_html( $text ) . '</button>';
	}
}
