<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The free trial of an online course (v0.14.0; PER CHILD since v0.18.0).
 *
 * A package with trial_days > 0 opens the course at once for every child who is
 * enrolled for the first time: registration, the parent's "Add a child" and
 * staff alike. The child's invoice is due on the last trial day. Paying it (at
 * any time) converts the trial. If it is still unpaid when trial end + grace
 * has passed, access is SUSPENDED for THAT child only — the Tutor enrollment is
 * cancelled, never deleted, so progress survives and a later payment restores
 * the same enrollment. Without a trial: "enroll only when paid" (v0.13.0).
 *
 * One trial per child in their life (see known_child()). Staff can extend a
 * child's trial, switch it off, or give one to a child who never had one.
 *
 * Every state change is a compare-and-set UPDATE (… WHERE trial_status = X,
 * rows_affected = 1), so a cron that runs twice, or a webhook that replays,
 * can never double-send or double-act.
 *
 * Trial data lives on wp_tr_students (trial_status, trial_days, trial_ends_at,
 * two reminder flags). trial_days is copied onto the child, so changing the
 * package later never moves a running trial. The trial_* columns of
 * wp_tr_families are what 0.14.0 to 0.16.0 used: copy_from_families() read them
 * once, and nothing reads or writes them now.
 */
class TR_Online_Trials {

	/** Hard ceiling for a package's trial length, enforced on save and again on read. */
	const MAX_TRIAL_DAYS = 60;

	const STATUS_NONE      = 'none';
	const STATUS_ACTIVE    = 'active';
	const STATUS_SUSPENDED = 'suspended';
	const STATUS_CONVERTED = 'converted';

	/** User meta on the parent: set when a registration asked for a trial and was refused one. Value = reason. */
	const META_DECLINED = 'tr_online_trial_declined';

	// -------------------------------------------------------------- settings

	public static function default_terms_text(): string {
		return __( 'I understand that my children have free access for {days} days, and that their access stops if the invoice is not paid by {date}.', 'tangnest-robotics' );
	}

	/** The tickbox wording with {days} and {date} filled in. */
	public static function terms_text( int $days, string $end_date ): string {
		$text = TR_Online::settings()['trial_terms_text'];

		return str_replace( [ '{days}', '{date}' ], [ (string) $days, self::format_date( $end_date ) ], $text );
	}

	public static function format_date( string $ymd ): string {
		$ts = strtotime( $ymd . ' 12:00:00' );

		return false === $ts ? $ymd : gmdate( 'j F Y', $ts );
	}

	// ------------------------------------------------------------------ dates

	/** Today in the SITE timezone, Y-m-d. $as_of lets the CLI/tests run "as of" another day. */
	public static function today( ?string $as_of = null ): string {
		if ( null !== $as_of && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $as_of ) ) {
			return $as_of;
		}

		return current_datetime()->format( 'Y-m-d' );
	}

	/** Last day of a trial that starts today and lasts $days days (the trial ends at the end of that local day). */
	public static function end_date_for( int $days, ?string $from = null ): string {
		$base = new DateTimeImmutable( ( $from ?? self::today() ) . ' 12:00:00', wp_timezone() );

		return $base->modify( sprintf( '+%d days', max( 0, $days ) ) )->format( 'Y-m-d' );
	}

	public static function days_between( string $from_ymd, string $to_ymd ): int {
		$a = new DateTimeImmutable( $from_ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) );
		$b = new DateTimeImmutable( $to_ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) );

		return (int) round( ( $b->getTimestamp() - $a->getTimestamp() ) / DAY_IN_SECONDS );
	}

	/** The child's trial end as Y-m-d ('' when none). */
	public static function end_date( object $student ): string {
		return ! empty( $student->trial_ends_at ) ? substr( (string) $student->trial_ends_at, 0, 10 ) : '';
	}

	/** Whole days from today to the trial's last day (0 = today is the last day). */
	public static function days_left( object $student, ?string $as_of = null ): int {
		$end = self::end_date( $student );

		return '' === $end ? 0 : self::days_between( self::today( $as_of ), $end );
	}

	public static function status( object $student ): string {
		return isset( $student->trial_status ) && '' !== (string) $student->trial_status ? (string) $student->trial_status : self::STATUS_NONE;
	}

	public static function is_running( object $student ): bool {
		return self::STATUS_ACTIVE === self::status( $student );
	}

	// ------------------------------------------------------------ eligibility

	public static function package_trial_days( ?object $package ): int {
		if ( null === $package ) {
			return 0;
		}

		return max( 0, min( self::MAX_TRIAL_DAYS, (int) ( $package->trial_days ?? 0 ) ) );
	}

	/** Families with at least one child on a running trial: what the limit in the settings counts. */
	public static function active_trial_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT family_id) FROM ' . TR_DB::table_students() . ' WHERE trial_status = %s', [ self::STATUS_ACTIVE ] ) );
	}

	/**
	 * The same child: first name, last name and date of birth. The forms do not
	 * ask for a date of birth; where one of the two is missing, the names decide.
	 */
	private static function same_child( object $a, object $b ): bool {
		$name = static fn( object $c ) => mb_strtolower( remove_accents( (string) preg_replace( '/\s+/u', ' ', trim( ( $c->first_name ?? '' ) . ' ' . ( $c->last_name ?? '' ) ) ) ) );
		$born = array_filter( [ (string) ( $a->date_of_birth ?? '' ), (string) ( $b->date_of_birth ?? '' ) ], static fn( $d ) => '' !== $d && '0000-00-00' !== $d );

		return '' !== $name( $a ) && $name( $a ) === $name( $b ) && count( array_unique( $born ) ) < 2;
	}

	/**
	 * Is this child already on file with this parent? 'had_trial': had a free
	 * trial, whatever came of it. 'enrolled': in an online family without ever
	 * having had one. '' = a new child.
	 */
	private static function known_child( int $parent_id, object $child, int $except_id = 0 ): string {
		$found = '';
		foreach ( $parent_id > 0 ? TR_Families::get_all_by_user( $parent_id ) : [] as $family ) {
			foreach ( TR_Students::get_list( [ 'family_id' => (int) $family->id, 'per_page' => 200 ] ) as $student ) {
				if ( (int) $student->id === $except_id || ! self::same_child( $student, $child ) ) {
					continue;
				}
				if ( self::STATUS_NONE !== self::status( $student ) ) {
					return 'had_trial';
				}
				$found = TR_Families::is_online( $family ) ? 'enrolled' : $found;
			}
		}

		return $found;
	}

	public static function cap_reached(): bool {
		$max = (int) TR_Online::settings()['max_active_trials'];

		return $max > 0 && self::active_trial_count() >= $max;
	}

	/**
	 * Free places left in a Tutor course (null = unlimited or unknown).
	 * Tutor's do_enroll() never checks maximum_students, so the trial path
	 * checks it itself. Only COMPLETED enrollments count — a suspended
	 * (cancelled) trial frees its seat.
	 */
	public static function seats_left( int $course_id ): ?int {
		if ( ! TR_Online::tutor_available() || $course_id <= 0 ) {
			return null;
		}

		$max = (int) tutor_utils()->get_course_settings( $course_id, 'maximum_students' );
		if ( $max <= 0 ) {
			return null;
		}

		return max( 0, $max - (int) tutor_utils()->count_enrolled_users_by_course( $course_id ) );
	}

	/**
	 * Which of the children being enrolled now get the free trial. Never
	 * throws; a refusal is never an error — the child is simply pay-first.
	 *
	 * The limit on running trials is there against made-up registrations, so it
	 * is not applied to a family that is already here.
	 *
	 * @param array $children first_name, last_name, date_of_birth of each; [ [] ] = one child not named yet.
	 * @return array{grant:bool, reason:string, days:int, end_date:string, children:bool[]} children: one answer per child, same order.
	 */
	public static function decide( ?object $package, array $children, int $parent_id = 0, bool $new_family = true ): array {
		$days     = self::package_trial_days( $package );
		$children = array_values( $children );
		$no       = static fn( string $reason ) => [ 'grant' => false, 'reason' => $reason, 'days' => $days, 'end_date' => '', 'children' => array_fill( 0, count( $children ), false ) ];

		if ( $days <= 0 ) {
			return $no( 'none' );
		}
		if ( ! TR_Online::tutor_available() ) {
			return $no( 'tutor' );
		}

		$first = [];
		foreach ( $children as $i => $child ) {
			$first[ $i ] = '' === self::known_child( $parent_id, (object) $child );
			for ( $n = 0; $n < $i; $n++ ) {
				$first[ $i ] = $first[ $i ] && ! self::same_child( (object) $children[ $n ], (object) $child );
			}
		}
		if ( empty( array_filter( $first ) ) ) {
			return $no( 'used' );
		}
		if ( $new_family && self::cap_reached() ) {
			return $no( 'cap' );
		}
		$seats = self::seats_left( (int) ( $package->tutor_course_id ?? 0 ) );
		if ( null !== $seats && $seats < count( array_filter( $first ) ) ) {
			return $no( 'seats' );
		}

		return [ 'grant' => true, 'reason' => '', 'days' => $days, 'end_date' => self::end_date_for( $days ), 'children' => $first ];
	}

	/** What the parent is told when a package has a trial but this registration did not get one. */
	public static function declined_message( string $reason ): string {
		switch ( $reason ) {
			case 'used':
				return __( 'This child was already registered with us, so there is no new free trial.', 'tangnest-robotics' );
			case 'cap':
			case 'seats':
				return __( 'Free trial places are full at the moment, so your children will be enrolled as soon as your payment is confirmed.', 'tangnest-robotics' );
			default:
				return __( 'The free trial is not available for this registration, so your children will be enrolled as soon as your payment is confirmed.', 'tangnest-robotics' );
		}
	}

	// ------------------------------------------------------- a child's invoices

	/**
	 * The child's invoices, oldest first (cancelled ones only when there is
	 * nothing else).
	 *
	 * @param object[] $students Every child of the family.
	 * @return object[]
	 */
	private static function invoices_of( object $student, array $students ): array {
		return array_values( array_filter( TR_Online::invoices_for_family( (int) $student->family_id ), static function ( $invoice ) use ( $student, $students ) {
			$ids = array_map( static fn( $s ) => (int) $s->id, TR_Invoice_Lines::students_for_invoice( (int) $student->family_id, (int) $invoice->id, $students ) );

			return in_array( (int) $student->id, $ids, true );
		} ) );
	}

	/** @param object[] $invoices @return object[] */
	private static function with_status( array $invoices, array $statuses ): array {
		return array_values( array_filter( $invoices, static fn( $invoice ) => in_array( $invoice->status, $statuses, true ) ) );
	}

	/** @return object[] */
	private static function students_of( int $family_id ): array {
		return TR_Students::get_list( [ 'family_id' => $family_id, 'orderby' => 'id', 'per_page' => 200 ] );
	}

	// ------------------------------------------------------------- state writes

	/** A child who never had a trial gets one. Inside the transaction that creates the child, or by staff. */
	public static function start( int $student_id, int $days, string $end_date ): bool {
		global $wpdb;

		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_students() . ' SET trial_status = %s, trial_days = %d, trial_ends_at = %s, trial_reminded_early = 0, trial_reminded_last = 0 WHERE id = %d AND trial_status IN (%s)',
			[ self::STATUS_ACTIVE, $days, $end_date . ' 23:59:59', $student_id, self::STATUS_NONE ]
		) );

		return 1 === (int) $wpdb->rows_affected;
	}

	/** Compare-and-set: true only for the one caller that actually made the change. */
	private static function transition( int $student_id, array $from, string $to, string $extra_set = '' ): bool {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_students() . ' SET trial_status = %s' . $extra_set . ' WHERE id = %d AND trial_status IN (' . $placeholders . ')',
			array_merge( [ $to, $student_id ], $from )
		) );

		return 1 === (int) $wpdb->rows_affected;
	}

	/** Atomically claims a once-only reminder flag. */
	private static function claim_flag( int $student_id, string $column ): bool {
		global $wpdb;
		if ( ! in_array( $column, [ 'trial_reminded_early', 'trial_reminded_last' ], true ) ) {
			return false;
		}

		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_students() . " SET {$column} = 1 WHERE id = %d AND {$column} = 0 AND trial_status = %s",
			[ $student_id, self::STATUS_ACTIVE ]
		) );

		return 1 === (int) $wpdb->rows_affected;
	}

	/** An invoice is due on the last day of the longest trial it is for. @param object[] $students Every child of the family, as they are now. */
	private static function move_due_date( object $invoice, array $students ): void {
		global $wpdb;

		$ends = array_map( [ self::class, 'end_date' ], array_filter( TR_Invoice_Lines::students_for_invoice( (int) $invoice->family_id, (int) $invoice->id, $students ), [ self::class, 'is_running' ] ) );
		if ( empty( $ends ) ) {
			return;
		}
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_invoices() . ' SET due_date = %s, updated_at = %s WHERE id = %d',
			[ max( $ends ), current_time( 'mysql' ), (int) $invoice->id ]
		) );
	}

	// ------------------------------------------------------- upgrade to 0.18.0

	/**
	 * Once, when a site comes from 0.14.0 to 0.16.0: what the family's trial
	 * meant for each child is written on the child. Nobody's access changes and
	 * nobody is given a trial: a child whose invoice was pay-first stays so.
	 */
	public static function copy_from_families(): void {
		global $wpdb;

		$families = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . TR_DB::table_families() . ' WHERE ' . TR_Families::type_clause( TR_Families::online_type() ) . ' AND trial_status <> %s ORDER BY id ASC',
			[ self::STATUS_NONE ]
		) );
		$copied   = 0;

		foreach ( (array) $families as $family ) {
			$students = self::students_of( (int) $family->id );
			$trial    = [];
			foreach ( TR_Online::invoices_for_family( (int) $family->id ) as $invoice ) {
				if ( ! TR_Invoice_Lines::is_trial_invoice( (int) $invoice->id ) ) {
					continue;
				}
				foreach ( TR_Invoice_Lines::students_for_invoice( (int) $family->id, (int) $invoice->id, $students ) as $student ) {
					$trial[ (int) $student->id ] = 'paid' === $invoice->status || 'converted' === ( $trial[ (int) $student->id ] ?? '' ) ? self::STATUS_CONVERTED : (string) $family->trial_status;
				}
			}
			foreach ( $trial as $student_id => $status ) {
				$ends = self::STATUS_CONVERTED !== $status && ! empty( $family->trial_ends_at ) ? $wpdb->prepare( '%s', [ $family->trial_ends_at ] ) : 'NULL';
				$wpdb->query( $wpdb->prepare(
					'UPDATE ' . TR_DB::table_students() . ' SET trial_status = %s, trial_days = %d, trial_ends_at = ' . $ends . ', trial_reminded_early = %d, trial_reminded_last = %d WHERE id = %d AND trial_status IN (%s)',
					[ $status, (int) $family->trial_days, (int) $family->trial_reminded_early, (int) $family->trial_reminded_last, $student_id, self::STATUS_NONE ]
				) );
				$copied += (int) $wpdb->rows_affected;
			}
		}

		TR_Logger::info( 'Upgrade to 0.18.0: free trials are now kept per child', [ 'families' => count( (array) $families ), 'children' => $copied ] );
	}

	// ------------------------------------------------------------ the daily job

	/**
	 * Reminders and suspensions as of a day. Safe to run any number of times.
	 * Called by the daily cron and by `wp tangnest online-trials-run`. The
	 * figures count children; a parent gets one email for children whose trial
	 * ends on the same day.
	 *
	 * @return array{checked:int, reminded_early:int, reminded_last:int, suspended:int, converted:int, skipped:int}
	 */
	public static function run( ?string $as_of = null ): array {
		global $wpdb;

		$today = self::today( $as_of );
		$out   = [ 'checked' => 0, 'reminded_early' => 0, 'reminded_last' => 0, 'suspended' => 0, 'converted' => 0, 'skipped' => 0 ];
		$ids   = [];

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . TR_DB::table_students() . ' WHERE trial_status = %s ORDER BY id ASC', [ self::STATUS_ACTIVE ] ) ) as $student ) {
			$ids[ (int) $student->family_id ][] = (int) $student->id;
		}

		foreach ( $ids as $family_id => $child_ids ) {
			try {
				$family = TR_Families::get( $family_id );
				if ( null === $family || ! TR_Families::is_online( $family ) ) {
					$out['skipped'] += count( $child_ids );
					continue;
				}
				self::run_family( $family, $child_ids, $today, $out );
			} catch ( \Throwable $e ) {
				$out['skipped']++;
				TR_Logger::error( 'Online trial: job error', [ 'family_id' => $family_id, 'reason' => $e->getMessage() ] );
			}
		}

		TR_Logger::info( 'Online trials run complete', array_merge( [ 'as_of' => $today ], $out ) );

		return $out;
	}

	/** @param int[] $child_ids Those with a running trial. */
	private static function run_family( object $family, array $child_ids, string $today, array &$out ): void {
		$set      = TR_Online::settings();
		$window   = (int) $set['trial_reminder_days'];
		$students = self::students_of( (int) $family->id );
		$early    = [];
		$last     = [];
		$paused   = [];

		foreach ( $students as $student ) {
			if ( ! in_array( (int) $student->id, $child_ids, true ) ) {
				continue;
			}
			$out['checked']++;
			$about    = [ 'family_id' => (int) $family->id, 'student_id' => (int) $student->id ];
			$invoices = self::invoices_of( $student, $students );
			$paid     = self::with_status( $invoices, [ 'paid' ] );

			if ( ! empty( $paid ) ) {
				// Paid but the payment hook never converted it (e.g. a payment recorded before v0.14.0). Heal it.
				$out['converted'] += self::convert( $family, (int) $paid[0]->id, 'cron' );
				continue;
			}
			if ( empty( self::with_status( $invoices, [ 'pending', 'overdue' ] ) ) ) {
				// No invoice, or waived / cancelled: a human decides — never auto-suspend, never auto-enroll.
				$out['skipped']++;
				TR_Logger::info( 'Online trial: nothing to pay — left for an admin', $about );
				continue;
			}

			$days_left = self::days_between( $today, self::end_date( $student ) );
			$listed    = 'active' === $student->status; // a child who has left: access ends too, without emails

			if ( $days_left < -(int) $set['trial_grace_days'] ) {
				if ( self::suspend( $family, $student, 'trial ended' ) ) {
					$out['suspended']++;
					$paused = $listed ? array_merge( $paused, [ $student ] ) : $paused;
				}
			} elseif ( $listed && $days_left <= 0 ) {
				if ( self::claim_flag( (int) $student->id, 'trial_reminded_last' ) ) {
					$out['reminded_last']++;
					$last[ self::end_date( $student ) ][] = $student;
				}
			} elseif ( $listed && $window > 0 && (int) $student->trial_days > $window && $days_left <= $window && self::claim_flag( (int) $student->id, 'trial_reminded_early' ) ) {
				// A trial no longer than the window gets only the last-day reminder.
				$out['reminded_early']++;
				$early[ self::end_date( $student ) ][] = $student;
			}
		}

		foreach ( $early as $children ) {
			self::send_reminder( $family, $children, $students, $today, false );
		}
		foreach ( $last as $children ) {
			self::send_reminder( $family, $children, $students, $today, true );
		}
		if ( ! empty( $paused ) ) {
			self::send_suspended_email( $family, $paused, $students );
		}
	}

	// ------------------------------------------------- suspend / convert / staff

	/**
	 * Closes the course for ONE child: the enrollment is cancelled, never
	 * deleted. Returns true for the one caller that moved the child active →
	 * suspended. Cancelling uses Tutor's own cancel_course_enrol() with status
	 * 'cancelled' (the default 'canceled' is not what Tutor's UI filters on,
	 * and 'cancel' calls die()).
	 */
	private static function suspend( object $family, object $student, string $reason, int $staff_id = 0 ): bool {
		if ( ! self::transition( (int) $student->id, [ self::STATUS_ACTIVE ], self::STATUS_SUSPENDED ) ) {
			return false;
		}

		$about   = [ 'family_id' => (int) $family->id, 'student_id' => (int) $student->id ];
		$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$course  = $package ? (int) ( $package->tutor_course_id ?? 0 ) : 0;
		$user_id = (int) ( $student->wp_user_id ?? 0 );

		if ( $course <= 0 || ! TR_Online::tutor_available() ) {
			TR_Logger::error( 'Online trial: cannot change access', $about + [ 'course_id' => $course, 'tutor' => TR_Online::tutor_available() ] );
		} elseif ( $user_id > 0 && tutor_utils()->is_enrolled( $course, $user_id ) ) {
			tutor_utils()->cancel_course_enrol( $course, $user_id, 'cancelled' );
		}

		TR_Logger::info( 'Online trial: access suspended', $about + [ 'reason' => $reason ] );
		TR_Family_Events::record( (int) $family->id, 'online_trial_suspended', $staff_id > 0
			? sprintf( /* translators: %s: child's name */ __( 'Free trial of %s switched off', 'tangnest-robotics' ), TR_Invoice_Lines::child_name( $student ) )
			: sprintf( /* translators: %s: child's name */ __( 'Free trial of %s ended without payment — access paused', 'tangnest-robotics' ), TR_Invoice_Lines::child_name( $student ) ), null, null, $staff_id );

		return true;
	}

	/**
	 * An invoice is paid: the trial of every child it is for is over, for good.
	 * Active or suspended → converted; the clock is cleared. Access itself is
	 * restored by the normal enrollment that follows (it re-approves a cancelled
	 * enrollment instead of creating a second one).
	 *
	 * @return int How many children. 0: none of them was on a trial, and nothing was done.
	 */
	public static function convert( object $family, int $invoice_id, string $source ): int {
		$names = [];
		foreach ( TR_Invoice_Lines::students_for_invoice( (int) $family->id, $invoice_id, self::students_of( (int) $family->id ) ) as $student ) {
			if ( self::transition( (int) $student->id, [ self::STATUS_ACTIVE, self::STATUS_SUSPENDED ], self::STATUS_CONVERTED, ', trial_ends_at = NULL' ) ) {
				$names[] = TR_Invoice_Lines::child_name( $student );
			}
		}
		if ( empty( $names ) ) {
			return 0;
		}

		TR_Logger::info( 'Online trial: converted by payment', [ 'family_id' => (int) $family->id, 'invoice_id' => $invoice_id, 'children' => count( $names ), 'source' => $source ] );
		TR_Family_Events::record( (int) $family->id, 'online_trial_converted', sprintf( /* translators: %s: children's names */ __( 'Payment received — trial converted: %s', 'tangnest-robotics' ), implode( ', ', $names ) ), null, (string) $invoice_id );

		TR_Online::enroll_for_invoice( $invoice_id, 'payment' );
		self::send_converted_email( $family );

		return count( $names );
	}

	/** The family history of a trial that starts with the child. @param array $children first_name, last_name @param array $trial From decide(). */
	public static function record_started( int $family_id, array $children, array $trial, int $staff_id = 0 ): void {
		foreach ( array_values( $children ) as $i => $child ) {
			if ( ! empty( $trial['children'][ $i ] ) ) {
				self::record_start( $family_id, trim( $child['first_name'] . ' ' . $child['last_name'] ), (int) $trial['days'], (string) $trial['end_date'], $staff_id );
			}
		}
	}

	private static function record_start( int $family_id, string $name, int $days, string $end, int $staff_id ): void {
		TR_Family_Events::record( $family_id, 'online_trial_started', sprintf( /* translators: 1: child's name, 2: days, 3: end date */ __( 'Free trial started for %1$s — %2$d days, ends %3$s', 'tangnest-robotics' ), $name, $days, $end ), null, $end, $staff_id );
	}

	/** @return array{0:?object, 1:?object, 2:object[], 3:object[]} family, child, every child of the family, the child's invoices */
	private static function load( int $student_id ): array {
		$student = TR_Students::get( $student_id );
		$family  = null !== $student ? TR_Families::get( (int) $student->family_id ) : null;
		if ( null === $family || ! TR_Families::is_online( $family ) ) {
			return [ null, null, [], [] ];
		}
		$students = self::students_of( (int) $family->id );

		return [ $family, $student, $students, self::invoices_of( $student, $students ) ];
	}

	/**
	 * What staff can do for a child now: 'extend' and 'off' (running), 'extend'
	 * (paused), 'grant' (never had a trial). Days need an unpaid invoice.
	 *
	 * @return string[]
	 */
	public static function staff_actions( object $student ): array {
		[ $family, , , $invoices ] = self::load( (int) $student->id );
		$status = self::status( $student );
		if ( null === $family || 'active' !== $student->status || self::STATUS_CONVERTED === $status || ! empty( self::with_status( $invoices, [ 'paid' ] ) ) ) {
			return [];
		}
		if ( empty( self::with_status( $invoices, [ 'pending', 'overdue' ] ) ) ) {
			return self::STATUS_ACTIVE === $status ? [ 'off' ] : []; // waived or cancelled during the trial
		}
		if ( self::STATUS_NONE === $status ) {
			return 'had_trial' === self::known_child( (int) $family->parent_user_id, $student, (int) $student->id ) ? [] : [ 'grant' ];
		}

		return self::STATUS_ACTIVE === $status ? [ 'extend', 'off' ] : [ 'extend' ];
	}

	/**
	 * Staff: more days for a running trial, a paused one again from today, or a
	 * first trial from today. Re-arms the reminders and moves the due date.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public static function give_days( int $student_id, int $days, int $staff_id ): array {
		[ $family, $student, $students, $invoices ] = self::load( $student_id );
		$actions = null !== $student ? self::staff_actions( $student ) : [];
		if ( empty( array_intersect( [ 'extend', 'grant' ], $actions ) ) ) {
			return [ 'ok' => false, 'message' => __( 'This child cannot have a free trial: it was used already, or there is no unpaid invoice.', 'tangnest-robotics' ) ];
		}

		$days = max( 1, min( self::MAX_TRIAL_DAYS, $days ) );
		$was  = self::status( $student );
		$name = TR_Invoice_Lines::child_name( $student );
		$end  = self::end_date_for( $days, self::STATUS_ACTIVE === $was ? max( self::today(), self::end_date( $student ) ) : self::today() );

		if ( self::STATUS_NONE === $was ) {
			$done = self::start( $student_id, $days, $end );
		} else {
			global $wpdb;
			$done = self::transition( $student_id, [ $was ], self::STATUS_ACTIVE, $wpdb->prepare( ', trial_ends_at = %s, trial_reminded_early = 0, trial_reminded_last = 0', [ $end . ' 23:59:59' ] ) );
		}
		if ( ! $done ) {
			return [ 'ok' => false, 'message' => __( 'The trial was changed a moment ago. Please look again.', 'tangnest-robotics' ) ];
		}

		if ( self::STATUS_NONE === $was ) {
			self::record_start( (int) $family->id, $name, $days, $end, $staff_id );
		} else {
			TR_Family_Events::record( (int) $family->id, 'online_trial_extended', sprintf( /* translators: 1: child's name, 2: days, 3: date */ __( 'Free trial of %1$s extended by %2$d day(s) — now ends %3$s', 'tangnest-robotics' ), $name, $days, $end ), self::end_date( $student ), $end, $staff_id );
		}
		TR_Logger::info( 'Online trial: days given by staff', [ 'family_id' => (int) $family->id, 'student_id' => $student_id, 'days' => $days, 'new_end' => $end, 'was' => $was ] );

		$now  = self::students_of( (int) $family->id );
		$open = true;
		foreach ( self::with_status( $invoices, [ 'pending', 'overdue' ] ) as $invoice ) {
			self::move_due_date( $invoice, $now );
			$open = self::STATUS_ACTIVE === $was || ( TR_Online::enroll_for_invoice( (int) $invoice->id, 'admin' )['ok'] && $open );
		}

		/* translators: 1: child's name, 2: date */
		$message = sprintf( __( 'Free trial of %1$s: until %2$s.', 'tangnest-robotics' ), $name, self::format_date( $end ) );

		return [ 'ok' => $open, 'message' => $open ? $message : $message . ' ' . __( 'The course could not be opened. See the Online screen.', 'tangnest-robotics' ) ];
	}

	/** Staff: the trial ends now, without grace. @return array{ok:bool, message:string} */
	public static function switch_off( int $student_id, int $staff_id ): array {
		[ $family, $student, $students ] = self::load( $student_id );
		if ( null === $student || ! in_array( 'off', self::staff_actions( $student ), true ) || ! self::suspend( $family, $student, 'switched off by staff', $staff_id ) ) {
			return [ 'ok' => false, 'message' => __( 'Only a running trial can be switched off.', 'tangnest-robotics' ) ];
		}
		self::send_suspended_email( $family, [ $student ], $students );

		/* translators: %s: child's name */
		return [ 'ok' => true, 'message' => sprintf( __( 'The free trial of %s is off. The course opens again when the invoice is paid.', 'tangnest-robotics' ), TR_Invoice_Lines::child_name( $student ) ) ];
	}

	// ------------------------------------------------------------------ emails

	private static function parent_of( object $family ): ?WP_User {
		$user = get_userdata( (int) $family->parent_user_id );
		if ( ! $user || '' === (string) $user->user_email || TR_Online::is_placeholder_email( (string) $user->user_email ) ) {
			return null;
		}

		return $user;
	}

	private static function pay_link( ?object $invoice ): string {
		return $invoice ? TR_Payment::payment_page_url( (int) $invoice->id ) : TR_Parent_Dashboard::get_url();
	}

	private static function wrap( WP_User $user, string $inner ): string {
		return TR_IremboPay_Settings::test_label_html() . '<p>' . sprintf( /* translators: %s: parent name */ esc_html__( 'Hello %s,', 'tangnest-robotics' ), esc_html( $user->display_name ) ) . '</p>' . $inner;
	}

	/**
	 * One open invoice: straight to its payment page. Several: to the dashboard,
	 * where each has its own button. The children are named when it is not about
	 * all of them.
	 *
	 * @param object[] $children Those the email is about. @param object[] $students Every child of the family.
	 */
	private static function pay_buttons( array $children, array $students ): string {
		$html = '';
		if ( count( $children ) < count( array_filter( $students, static fn( $s ) => 'active' === $s->status ) ) ) {
			$html = '<p>' . sprintf( /* translators: %s: children's names */ esc_html__( 'This is about: %s.', 'tangnest-robotics' ), esc_html( implode( ', ', array_map( [ 'TR_Invoice_Lines', 'child_name' ], $children ) ) ) ) . '</p>';
		}

		$open = [];
		foreach ( $children as $child ) {
			foreach ( self::with_status( self::invoices_of( $child, $students ), [ 'pending', 'overdue' ] ) as $invoice ) {
				$open[ (int) $invoice->id ] = $invoice;
			}
		}
		if ( count( $open ) < 2 ) {
			return $html . self::pay_button( reset( $open ) ?: null );
		}

		return $html . '<p>' . sprintf( /* translators: %d: number of invoices */ esc_html__( 'There are %d invoices to pay. You find them on your dashboard.', 'tangnest-robotics' ), count( $open ) ) . '</p>' . self::pay_button( null );
	}

	private static function pay_button( ?object $invoice ): string {
		// v0.14.3: no button that cannot work (payments off, paused, or test mode on the live site).
		if ( ! TR_IremboPay_Settings::is_enabled() || ( $invoice && ! TR_Payment::is_payable( $invoice ) ) ) {
			return '<p>' . esc_html__( 'Please contact Tangnest to pay.', 'tangnest-robotics' ) . '</p>';
		}

		return '<p><a href="' . esc_url( self::pay_link( $invoice ) ) . '" style="display:inline-block;padding:12px 22px;background:#0a7c86;color:#fff;text-decoration:none;border-radius:6px;">' . esc_html__( 'Pay now', 'tangnest-robotics' ) . '</a></p>';
	}

	/** Sent after the commit that enrolled the children. No passwords here (those go in their own email). @param string[] $names */
	public static function send_started_email( object $family, ?object $invoice, string $course_name, array $trial, array $names ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$end   = self::format_date( (string) $trial['end_date'] );
		$inner = '<p>' . sprintf(
			/* translators: 1: course name, 2: days, 3: end date, 4: children's names */
			esc_html__( '%4$s can start %1$s now. The free trial lasts %2$d days and ends on %3$s.', 'tangnest-robotics' ),
			'<strong>' . esc_html( $course_name ) . '</strong>',
			(int) $trial['days'],
			'<strong>' . esc_html( $end ) . '</strong>',
			esc_html( implode( ', ', $names ) )
		) . '</p><p>' . esc_html__( 'To keep access after that, please pay the invoice before the trial ends. If it is not paid, access is paused (nothing is deleted, and paying restores it).', 'tangnest-robotics' ) . '</p>' . self::pay_button( $invoice );

		TR_Notifications::send( $user->user_email, __( 'Your free trial has started — Tangnest', 'tangnest-robotics' ), self::wrap( $user, $inner ) );
	}

	/** @param object[] $children With the same last day. @param object[] $students Every child of the family. */
	private static function send_reminder( object $family, array $children, array $students, string $today, bool $last_day ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$end = self::format_date( self::end_date( $children[0] ) );
		if ( $last_day ) {
			$inner   = '<p>' . sprintf( /* translators: %s: date */ esc_html__( 'Today is the last day of your children\'s free trial (%s). Pay today to keep their access.', 'tangnest-robotics' ), esc_html( $end ) ) . '</p>';
			$subject = __( 'Last day of your free trial — Tangnest', 'tangnest-robotics' );
		} else {
			$left    = max( 1, self::days_left( $children[0], $today ) );
			$inner   = '<p>' . sprintf( /* translators: 1: days left, 2: date */ esc_html__( 'Your children\'s free trial ends in %1$d day(s), on %2$s. Pay before then to keep their access.', 'tangnest-robotics' ), $left, esc_html( $end ) ) . '</p>';
			$subject = __( 'Your free trial is ending soon — Tangnest', 'tangnest-robotics' );
		}

		TR_Notifications::send( $user->user_email, $subject, self::wrap( $user, $inner . self::pay_buttons( $children, $students ) ) );
		TR_Logger::info( 'Online trial: reminder sent', [ 'family_id' => (int) $family->id, 'last_day' => $last_day ] );
		TR_Family_Events::record( (int) $family->id, 'online_trial_reminder', $last_day ? __( 'Last-day trial reminder sent', 'tangnest-robotics' ) : __( 'Trial-ending reminder sent', 'tangnest-robotics' ) );
	}

	/** @param object[] $children @param object[] $students Every child of the family. */
	private static function send_suspended_email( object $family, array $children, array $students ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$inner = '<p>' . esc_html__( 'The free trial has ended and the invoice has not been paid, so your children\'s access to the course is paused. Nothing has been deleted: pay now and access comes back, with their progress kept.', 'tangnest-robotics' ) . '</p>' . self::pay_buttons( $children, $students );
		TR_Notifications::send( $user->user_email, __( 'Course access paused — Tangnest', 'tangnest-robotics' ), self::wrap( $user, $inner ) );
	}

	private static function send_converted_email( object $family ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$inner = '<p>' . esc_html__( 'Thank you — your payment has been received and your children\'s access to the course is confirmed.', 'tangnest-robotics' ) . '</p>';
		TR_Notifications::send( $user->user_email, __( 'Payment received — Tangnest', 'tangnest-robotics' ), self::wrap( $user, $inner ) );
	}

	// --------------------------------------------------------------- reporting

	/** Counts for `wp tangnest status`: children, by the state of their trial. */
	public static function counts(): array {
		global $wpdb;

		$rows = $wpdb->get_results( 'SELECT trial_status, COUNT(*) AS n FROM ' . TR_DB::table_students() . ' GROUP BY trial_status' );
		$out  = [ 'active' => 0, 'suspended' => 0, 'converted' => 0 ];
		foreach ( (array) $rows as $row ) {
			if ( isset( $out[ $row->trial_status ] ) ) {
				$out[ $row->trial_status ] = (int) $row->n;
			}
		}

		return $out;
	}
}
