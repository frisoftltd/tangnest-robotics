<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Free trial for online course families (v0.14.0).
 *
 * A package with trial_days > 0 enrolls the children at registration; the
 * family's single invoice is due on the last trial day. Paying (at any time)
 * converts the trial. If the invoice is still unpaid when trial end + grace
 * has passed, access is SUSPENDED — the Tutor enrollment is cancelled, never
 * deleted, so progress survives and a later payment restores the same
 * enrollment. Packages without a trial are untouched: they keep the v0.13.0
 * rule "enroll only when paid".
 *
 * Every state change is a compare-and-set UPDATE (… WHERE trial_status = X,
 * rows_affected = 1), so a cron that runs twice, or a webhook that replays,
 * can never double-send or double-act.
 *
 * Trial data lives on wp_tr_families (trial_status, trial_days, trial_ends_at,
 * trial_phone, two reminder flags). trial_days is copied onto the family at
 * registration, so changing the package later never moves a running trial.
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

	/** The family's trial end as Y-m-d ('' when none). */
	public static function end_date( object $family ): string {
		return ! empty( $family->trial_ends_at ) ? substr( (string) $family->trial_ends_at, 0, 10 ) : '';
	}

	/** Whole days from today to the trial's last day (0 = today is the last day). */
	public static function days_left( object $family, ?string $as_of = null ): int {
		$end = self::end_date( $family );

		return '' === $end ? 0 : self::days_between( self::today( $as_of ), $end );
	}

	public static function status( object $family ): string {
		return isset( $family->trial_status ) && '' !== (string) $family->trial_status ? (string) $family->trial_status : self::STATUS_NONE;
	}

	// ------------------------------------------------------------ eligibility

	public static function package_trial_days( ?object $package ): int {
		if ( null === $package ) {
			return 0;
		}

		return max( 0, min( self::MAX_TRIAL_DAYS, (int) ( $package->trial_days ?? 0 ) ) );
	}

	/** Digits only, country code kept: "+250 788 123 456", "250788123456" → "250788123456". */
	public static function phone_digits( string $phone ): string {
		$normalized = TR_Camp_Registration::normalize_phone( $phone );

		return (string) preg_replace( '/\D+/', '', $normalized );
	}

	public static function active_trial_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . TR_DB::table_families() . ' WHERE ' . TR_Families::type_clause( TR_Families::online_type() ) . ' AND trial_status = %s',
			[ self::STATUS_ACTIVE ]
		) );
	}

	/** True once this phone number has been given a trial (any outcome). */
	public static function phone_had_trial( string $digits ): bool {
		global $wpdb;
		if ( '' === $digits ) {
			return false;
		}

		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . TR_DB::table_families() . ' WHERE trial_phone = %s',
			[ $digits ]
		) ) > 0;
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
	 * Decides whether THIS registration gets a trial. Never throws; a refusal
	 * is never an error — the family simply registers pay-first.
	 *
	 * @return array{grant:bool, reason:string, days:int, end_date:string}
	 */
	public static function decide( ?object $package, string $phone, int $child_count ): array {
		$days = self::package_trial_days( $package );
		$no   = static fn( string $reason ) => [ 'grant' => false, 'reason' => $reason, 'days' => $days, 'end_date' => '' ];

		if ( $days <= 0 ) {
			return $no( 'none' );
		}
		if ( ! TR_Online::tutor_available() ) {
			return $no( 'tutor' );
		}
		if ( self::phone_had_trial( self::phone_digits( $phone ) ) ) {
			return $no( 'phone' );
		}
		if ( self::cap_reached() ) {
			return $no( 'cap' );
		}
		$seats = self::seats_left( (int) ( $package->tutor_course_id ?? 0 ) );
		if ( null !== $seats && $seats < $child_count ) {
			return $no( 'seats' );
		}

		return [ 'grant' => true, 'reason' => '', 'days' => $days, 'end_date' => self::end_date_for( $days ) ];
	}

	/** What the parent is told when a package has a trial but this registration did not get one. */
	public static function declined_message( string $reason ): string {
		switch ( $reason ) {
			case 'phone':
				return __( 'This phone number has already used a free trial, so your children will be enrolled as soon as your payment is confirmed.', 'tangnest-robotics' );
			case 'cap':
			case 'seats':
				return __( 'Free trial places are full at the moment, so your children will be enrolled as soon as your payment is confirmed.', 'tangnest-robotics' );
			default:
				return __( 'The free trial is not available for this registration, so your children will be enrolled as soon as your payment is confirmed.', 'tangnest-robotics' );
		}
	}

	// ------------------------------------------------- the trial's invoices (v0.15.0)

	/**
	 * The invoices that belong to the free trial, oldest first. A child added
	 * during the trial adds one; an invoice that is pay-first does not count.
	 *
	 * @return object[]
	 */
	public static function invoices( object $family ): array {
		return array_values( array_filter( TR_Online::invoices_for_family( (int) $family->id ), static function ( $invoice ) {
			return TR_Invoice_Lines::is_trial_invoice( (int) $invoice->id );
		} ) );
	}

	/** Those still to be paid. The trial ends when there are none left. @return object[] */
	public static function open_invoices( object $family ): array {
		return array_values( array_filter( self::invoices( $family ), static function ( $invoice ) {
			return in_array( $invoice->status, [ 'pending', 'overdue' ], true );
		} ) );
	}

	/** @return object[] */
	private static function paid_invoices( object $family ): array {
		return array_values( array_filter( self::invoices( $family ), static function ( $invoice ) {
			return 'paid' === $invoice->status;
		} ) );
	}

	/**
	 * The active children on unpaid trial invoices, as invoice id => children.
	 * A child on a paid invoice is never in the list.
	 */
	private static function unpaid_children( object $family ): array {
		$students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'status' => 'active', 'per_page' => 50 ] );
		$safe     = [];
		foreach ( self::paid_invoices( $family ) as $invoice ) {
			foreach ( TR_Invoice_Lines::students_for_invoice( (int) $family->id, (int) $invoice->id, $students ) as $student ) {
				$safe[ (int) $student->id ] = true;
			}
		}

		$out = [];
		foreach ( self::open_invoices( $family ) as $invoice ) {
			$out[ (int) $invoice->id ] = array_values( array_filter(
				TR_Invoice_Lines::students_for_invoice( (int) $family->id, (int) $invoice->id, $students ),
				static function ( $student ) use ( $safe ) {
					return ! isset( $safe[ (int) $student->id ] );
				}
			) );
		}

		return $out;
	}

	/** "Ada, Ben" when only SOME of the children are still to be paid for; '' when it is about all of them. */
	private static function unpaid_names( object $family ): string {
		if ( empty( self::paid_invoices( $family ) ) ) {
			return '';
		}
		$unpaid = self::unpaid_children( $family );

		return empty( $unpaid ) ? '' : implode( ', ', array_map( [ 'TR_Invoice_Lines', 'child_name' ], array_merge( ...array_values( $unpaid ) ) ) );
	}

	// ------------------------------------------------------------- state writes

	/** Inside the registration transaction: stamp the family as a running trial. */
	public static function start_trial( int $family_id, int $days, string $end_date, string $phone_digits ): bool {
		global $wpdb;

		return false !== $wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_families() . ' SET trial_status = %s, trial_days = %d, trial_ends_at = %s, trial_phone = %s, trial_reminded_early = 0, trial_reminded_last = 0 WHERE id = %d',
			[ self::STATUS_ACTIVE, $days, $end_date . ' 23:59:59', $phone_digits, $family_id ]
		) );
	}

	/** Compare-and-set: true only for the one caller that actually made the change. */
	private static function transition( int $family_id, array $from, string $to, string $extra_set = '' ): bool {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_families() . ' SET trial_status = %s' . $extra_set . ' WHERE id = %d AND trial_status IN (' . $placeholders . ')',
			array_merge( [ $to, $family_id ], $from )
		) );

		return 1 === (int) $wpdb->rows_affected;
	}

	/** Atomically claims a once-only reminder flag. */
	private static function claim_flag( int $family_id, string $column ): bool {
		global $wpdb;
		if ( ! in_array( $column, [ 'trial_reminded_early', 'trial_reminded_last' ], true ) ) {
			return false;
		}

		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_families() . " SET {$column} = 1 WHERE id = %d AND {$column} = 0 AND trial_status = %s",
			[ $family_id, self::STATUS_ACTIVE ]
		) );

		return 1 === (int) $wpdb->rows_affected;
	}

	private static function set_invoice_due( int $invoice_id, string $due_date ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_invoices() . ' SET due_date = %s, updated_at = %s WHERE id = %d',
			[ $due_date, current_time( 'mysql' ), $invoice_id ]
		) );
	}

	// ------------------------------------------------------------ the daily job

	/**
	 * Reminders and suspensions as of a day. Safe to run any number of times.
	 * Called by the daily cron and by `wp tangnest online-trials-run`.
	 *
	 * @return array{checked:int, reminded_early:int, reminded_last:int, suspended:int, converted:int, skipped:int}
	 */
	public static function run( ?string $as_of = null ): array {
		global $wpdb;

		$today = self::today( $as_of );
		$out   = [ 'checked' => 0, 'reminded_early' => 0, 'reminded_last' => 0, 'suspended' => 0, 'converted' => 0, 'skipped' => 0 ];
		$set   = TR_Online::settings();

		$families = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . TR_DB::table_families() . ' WHERE ' . TR_Families::type_clause( TR_Families::online_type() ) . ' AND trial_status = %s ORDER BY id ASC',
			[ self::STATUS_ACTIVE ]
		) );

		foreach ( (array) $families as $family ) {
			$out['checked']++;
			try {
				$invoices = self::invoices( $family );
				$open     = self::open_invoices( $family );
				$paid     = self::paid_invoices( $family );
				if ( empty( $invoices ) ) {
					$out['skipped']++;
					TR_Logger::warning( 'Online trial: family has no invoice — skipped', [ 'family_id' => (int) $family->id ] );
					continue;
				}

				if ( empty( $open ) && ! empty( $paid ) ) {
					// Paid but the payment hook never converted it (e.g. a payment recorded before this version). Heal it.
					if ( self::convert( $family, (int) $paid[0]->id, 'cron' ) ) {
						$out['converted']++;
					}
					continue;
				}
				if ( empty( $open ) ) {
					// waived / cancelled: a human decides — never auto-suspend, never auto-enroll.
					$out['skipped']++;
					TR_Logger::info( 'Online trial: invoice is ' . $invoices[0]->status . ' — left for an admin', [ 'family_id' => (int) $family->id, 'invoice_id' => (int) $invoices[0]->id ] );
					continue;
				}

				$days_left = self::days_between( $today, self::end_date( $family ) );
				$grace     = (int) $set['trial_grace_days'];

				if ( $days_left < -$grace ) {
					if ( self::suspend( $family, 'trial ended' ) ) {
						$out['suspended']++;
					}
					continue;
				}

				if ( $days_left <= 0 ) {
					if ( self::claim_flag( (int) $family->id, 'trial_reminded_last' ) ) {
						self::send_reminder( $family, $open, true );
						$out['reminded_last']++;
					}
					continue;
				}

				$window = (int) $set['trial_reminder_days'];
				// A trial no longer than the window gets only the last-day reminder.
				if ( $window > 0 && (int) $family->trial_days > $window && $days_left <= $window && self::claim_flag( (int) $family->id, 'trial_reminded_early' ) ) {
					self::send_reminder( $family, $open, false );
					$out['reminded_early']++;
				}
			} catch ( \Throwable $e ) {
				$out['skipped']++;
				TR_Logger::error( 'Online trial: job error', [ 'family_id' => (int) $family->id, 'reason' => $e->getMessage() ] );
			}
		}

		TR_Logger::info( 'Online trials run complete', array_merge( [ 'as_of' => $today ], $out ) );

		return $out;
	}

	// ------------------------------------------------- suspend / convert / admin

	/**
	 * Cancel (never delete) the enrollment of every child whose trial invoice
	 * is unpaid. Returns true for the one caller that moved the family
	 * active → suspended.
	 */
	public static function suspend( object $family, string $reason ): bool {
		if ( ! self::transition( (int) $family->id, [ self::STATUS_ACTIVE ], self::STATUS_SUSPENDED ) ) {
			return false;
		}

		$result = self::set_access( $family, false );
		TR_Logger::info( 'Online trial: access suspended', array_merge( [ 'family_id' => (int) $family->id, 'reason' => $reason ], $result ) );
		TR_Family_Events::record( (int) $family->id, 'online_trial_suspended', sprintf( /* translators: %s: reason */ __( 'Trial access suspended (%s)', 'tangnest-robotics' ), $reason ) );

		if ( $result['failed'] > 0 ) {
			TR_Logger::error( 'Online trial: some enrollments could not be cancelled', [ 'family_id' => (int) $family->id, 'failed' => $result['failed'] ] );
		}

		self::send_suspended_email( $family, self::open_invoices( $family ) );

		return true;
	}

	/**
	 * Every trial invoice is paid. Active or suspended → converted; the clock is cleared.
	 * Access itself is restored by the normal enrollment that follows (it
	 * re-approves a cancelled enrollment instead of creating a second one).
	 */
	public static function convert( object $family, int $invoice_id, string $source ): bool {
		if ( ! self::transition( (int) $family->id, [ self::STATUS_ACTIVE, self::STATUS_SUSPENDED ], self::STATUS_CONVERTED, ', trial_ends_at = NULL' ) ) {
			return false;
		}

		TR_Logger::info( 'Online trial: converted by payment', [ 'family_id' => (int) $family->id, 'invoice_id' => $invoice_id, 'source' => $source ] );
		TR_Family_Events::record( (int) $family->id, 'online_trial_converted', __( 'Payment received — trial converted', 'tangnest-robotics' ), null, (string) $invoice_id );

		// The enrollment path is shared with plain payment so restore + failure notices behave identically.
		$paid = array_map( static function ( $invoice ) {
			return (int) $invoice->id;
		}, self::paid_invoices( $family ) );
		foreach ( array_unique( array_merge( [ $invoice_id ], $paid ) ) as $id ) {
			TR_Online::enroll_for_invoice( $id, 'payment' );
		}
		self::send_converted_email( $family );

		return true;
	}

	/** Admin: move the end date. Re-arms the reminders; reactivates a suspended trial from today. */
	public static function extend( int $family_id, int $days, string $source = 'admin' ): array {
		$family = TR_Families::get( $family_id );
		if ( null === $family || ! TR_Families::is_online( $family ) ) {
			return [ 'ok' => false, 'message' => 'Not an online family.' ];
		}
		$days = max( 1, min( self::MAX_TRIAL_DAYS, $days ) );
		$st   = self::status( $family );
		if ( ! in_array( $st, [ self::STATUS_ACTIVE, self::STATUS_SUSPENDED ], true ) ) {
			return [ 'ok' => false, 'message' => 'Only a running or suspended trial can be extended.' ];
		}

		$open = self::open_invoices( $family );
		if ( empty( $open ) ) {
			return [ 'ok' => false, 'message' => 'The invoice is not open (pending), so there is nothing to extend.' ];
		}

		$from     = self::STATUS_SUSPENDED === $st ? self::today() : self::end_date( $family );
		$new_end  = self::end_date_for( $days, $from );

		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . TR_DB::table_families() . ' SET trial_status = %s, trial_ends_at = %s, trial_reminded_early = 0, trial_reminded_last = 0 WHERE id = %d',
			[ self::STATUS_ACTIVE, $new_end . ' 23:59:59', $family_id ]
		) );
		foreach ( $open as $invoice ) {
			self::set_invoice_due( (int) $invoice->id, $new_end );
		}

		if ( self::STATUS_SUSPENDED === $st ) {
			$fresh = TR_Families::get( $family_id );
			self::set_access( $fresh ?: $family, true );
		}

		TR_Logger::info( 'Online trial: extended', [ 'family_id' => $family_id, 'days' => $days, 'new_end' => $new_end, 'source' => $source, 'was' => $st ] );
		TR_Family_Events::record( $family_id, 'online_trial_extended', sprintf( /* translators: 1: days, 2: date */ __( 'Trial extended by %1$d day(s) — now ends %2$s', 'tangnest-robotics' ), $days, $new_end ) );

		return [ 'ok' => true, 'message' => sprintf( 'Trial now ends %s.', $new_end ), 'new_end' => $new_end ];
	}

	/** Admin: end the trial immediately (no grace). */
	public static function end_now( int $family_id, string $source = 'admin' ): array {
		$family = TR_Families::get( $family_id );
		if ( null === $family || ! TR_Families::is_online( $family ) || self::STATUS_ACTIVE !== self::status( $family ) ) {
			return [ 'ok' => false, 'message' => 'Only a running trial can be ended.' ];
		}

		TR_Logger::info( 'Online trial: ended by admin', [ 'family_id' => $family_id, 'source' => $source ] );

		return self::suspend( $family, 'ended by admin' )
			? [ 'ok' => true, 'message' => 'Trial ended; access paused.' ]
			: [ 'ok' => false, 'message' => 'Trial was already changed by something else.' ];
	}

	/**
	 * Cancel or restore the Tutor enrollment of every active child whose trial
	 * invoice is unpaid (v0.15.0 — a child already paid for is never touched).
	 * Cancelling uses
	 * Tutor's own cancel_course_enrol() with status 'cancelled' (the default
	 * 'canceled' is not what Tutor's UI filters on, and 'cancel' calls die()).
	 *
	 * @return array{changed:int, failed:int}
	 */
	public static function set_access( object $family, bool $open ): array {
		$out     = [ 'changed' => 0, 'failed' => 0 ];
		$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$course  = $package ? (int) ( $package->tutor_course_id ?? 0 ) : 0;

		if ( $course <= 0 || ! TR_Online::tutor_available() ) {
			$out['failed'] = 1;
			TR_Logger::error( 'Online trial: cannot change access', [ 'family_id' => (int) $family->id, 'course_id' => $course, 'tutor' => TR_Online::tutor_available() ] );
			return $out;
		}

		foreach ( self::unpaid_children( $family ) as $invoice_id => $students ) {
			foreach ( $students as $student ) {
				$user_id = (int) ( $student->wp_user_id ?? 0 );
				if ( $user_id <= 0 ) {
					continue;
				}

				if ( $open ) {
					$r = TR_Online::ensure_course_access( $course, $user_id, $invoice_id );
					if ( 'failed' === $r ) {
						$out['failed']++;
					} elseif ( 'already' !== $r ) {
						$out['changed']++;
					}
				} elseif ( tutor_utils()->is_enrolled( $course, $user_id ) ) {
					tutor_utils()->cancel_course_enrol( $course, $user_id, 'cancelled' );
					$out['changed']++;
				}
			}
		}

		return $out;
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

	/** One open invoice: straight to its payment page. Several: to the dashboard, where each has its own button. @param object[] $open */
	private static function pay_buttons( object $family, array $open ): string {
		$names = self::unpaid_names( $family );
		$html  = '' !== $names ? '<p>' . sprintf( /* translators: %s: children's names */ esc_html__( 'This is about: %s.', 'tangnest-robotics' ), esc_html( $names ) ) . '</p>' : '';

		if ( count( $open ) < 2 ) {
			return $html . self::pay_button( $open[0] ?? null );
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

	/** Sent by registration, after the commit. No passwords here (those go in their own email). */
	public static function send_started_email( object $family, ?object $invoice, string $course_name ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$end   = self::format_date( self::end_date( $family ) );
		$inner = '<p>' . sprintf(
			/* translators: 1: course name, 2: days, 3: end date */
			esc_html__( 'Your children can start %1$s now. Their free trial lasts %2$d days and ends on %3$s.', 'tangnest-robotics' ),
			'<strong>' . esc_html( $course_name ) . '</strong>',
			(int) $family->trial_days,
			'<strong>' . esc_html( $end ) . '</strong>'
		) . '</p><p>' . esc_html__( 'To keep access after that, please pay the invoice before the trial ends. If it is not paid, access is paused (nothing is deleted, and paying restores it).', 'tangnest-robotics' ) . '</p>' . self::pay_button( $invoice );

		TR_Notifications::send( $user->user_email, __( 'Your free trial has started — Tangnest', 'tangnest-robotics' ), self::wrap( $user, $inner ) );
	}

	/** @param object[] $open */
	private static function send_reminder( object $family, array $open, bool $last_day ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$end = self::format_date( self::end_date( $family ) );
		if ( $last_day ) {
			$inner   = '<p>' . sprintf( /* translators: %s: date */ esc_html__( 'Today is the last day of your children\'s free trial (%s). Pay today to keep their access.', 'tangnest-robotics' ), esc_html( $end ) ) . '</p>';
			$subject = __( 'Last day of your free trial — Tangnest', 'tangnest-robotics' );
		} else {
			$left    = max( 1, self::days_left( $family ) );
			$inner   = '<p>' . sprintf( /* translators: 1: days left, 2: date */ esc_html__( 'Your children\'s free trial ends in %1$d day(s), on %2$s. Pay before then to keep their access.', 'tangnest-robotics' ), $left, esc_html( $end ) ) . '</p>';
			$subject = __( 'Your free trial is ending soon — Tangnest', 'tangnest-robotics' );
		}

		TR_Notifications::send( $user->user_email, $subject, self::wrap( $user, $inner . self::pay_buttons( $family, $open ) ) );
		TR_Logger::info( 'Online trial: reminder sent', [ 'family_id' => (int) $family->id, 'last_day' => $last_day ] );
		TR_Family_Events::record( (int) $family->id, 'online_trial_reminder', $last_day ? __( 'Last-day trial reminder sent', 'tangnest-robotics' ) : __( 'Trial-ending reminder sent', 'tangnest-robotics' ) );
	}

	/** @param object[] $open */
	private static function send_suspended_email( object $family, array $open ): void {
		$user = self::parent_of( $family );
		if ( ! $user ) {
			return;
		}

		$inner = '<p>' . esc_html__( 'The free trial has ended and the invoice has not been paid, so your children\'s access to the course is paused. Nothing has been deleted: pay now and access comes back, with their progress kept.', 'tangnest-robotics' ) . '</p>' . self::pay_buttons( $family, $open );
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

	// --------------------------------------------------------- dashboard banner

	/** The parent dashboard's trial banner. Nothing for none/converted families. */
	public static function render_banner( object $family ): void {
		$status = self::status( $family );
		$all    = TR_Online::invoices_for_family( (int) $family->id );
		$open   = self::open_invoices( $family );

		// Enrollment failed: the children do NOT have access, so never show the healthy trial banner.
		if ( ( self::STATUS_ACTIVE === $status || in_array( 'paid', array_column( $all, 'status' ), true ) ) && TR_Online::enrollment_failed( (int) $family->id ) ) {
			echo '<p class="tr-dashboard__notice" role="status">' . esc_html__( 'Your children\'s course access could not be opened automatically. Tangnest has been told and will fix it — you do not need to do anything, and your trial dates have not changed.', 'tangnest-robotics' ) . '</p>';
			return;
		}

		$names = self::unpaid_names( $family );
		if ( self::STATUS_ACTIVE === $status && ! empty( $open ) ) {
			$left = self::days_left( $family );
			$end  = self::format_date( self::end_date( $family ) );
			$text = $left > 0
				? sprintf( /* translators: 1: days, 2: date */ _n( 'Trial: %1$d day left, ends %2$s.', 'Trial: %1$d days left, ends %2$s.', $left, 'tangnest-robotics' ), $left, $end )
				: sprintf( /* translators: %s: date */ __( 'Trial: last day today (%s).', 'tangnest-robotics' ), $end );
			self::banner_html( $text, $names, $open );
		} elseif ( self::STATUS_SUSPENDED === $status && ! empty( $open ) ) {
			self::banner_html( __( 'Access paused. Pay to restore.', 'tangnest-robotics' ), $names, $open );
		} elseif ( self::STATUS_NONE === $status && 1 === count( $all ) && '' !== (string) get_user_meta( (int) $family->parent_user_id, self::META_DECLINED, true ) && ! empty( $open ) ) {
			echo '<p class="tr-dashboard__notice" role="status">' . esc_html( self::declined_message( (string) get_user_meta( (int) $family->parent_user_id, self::META_DECLINED, true ) ) ) . '</p>';
		}
	}

	/** @param object[] $open With several, each has its own Pay now button in the list below. */
	private static function banner_html( string $text, string $names, array $open ): void {
		$invoice = 1 === count( $open ) ? $open[0] : null;
		?>
		<div class="tr-dashboard__notice tr-online-trial-banner" role="status">
			<strong><?php echo esc_html( $text ); ?></strong>
			<?php echo esc_html( $names ); ?>
			<?php if ( $invoice && TR_Payment::parents_can_pay( $invoice ) ) : ?>
				<a class="tr-payment-button tr-payment-button--dashboard" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $invoice->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	// --------------------------------------------------------------- reporting

	/** Counts for `wp tangnest status` — online families only, kept apart from programme and camp. */
	public static function counts(): array {
		global $wpdb;

		$rows = $wpdb->get_results( 'SELECT trial_status, COUNT(*) AS n FROM ' . TR_DB::table_families() . ' WHERE ' . TR_Families::type_clause( TR_Families::online_type() ) . ' GROUP BY trial_status' );
		$out  = [ 'active' => 0, 'suspended' => 0, 'converted' => 0 ];
		foreach ( (array) $rows as $row ) {
			if ( isset( $out[ $row->trial_status ] ) ) {
				$out[ $row->trial_status ] = (int) $row->n;
			}
		}

		return $out;
	}
}
