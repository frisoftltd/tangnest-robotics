<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Monthly invoice generation. Always evaluates against today only — there
 * is no parameter anywhere in this class that accepts an arbitrary date,
 * which is what makes it structurally impossible for a cron run (or a
 * plugin outage of several weeks) to silently backfill past periods.
 * Catching up on missed months is the admin's "Create invoice" action on
 * the Families screen, not something this class ever does on its own.
 *
 * v0.9.0 splits the old single run() loop into a pure decision step
 * (build_plan()/evaluate_family(), which touches no data and logs
 * nothing) and an execution step (execute_plan(), which does). run() is
 * just those two glued together, plus the overdue sweep. This is what
 * lets `wp tangnest generate --dry-run` show exactly what a real run
 * would do — it calls build_plan() and stops, instead of maintaining a
 * second copy of the eligibility rules that could quietly drift from
 * the real ones.
 */
class TR_Invoice_Generator {

	/**
	 * The level each skip code logs at (v0.11.0: every skip now gets a
	 * line — see Task 4 of the release this shipped in. The 26 Nov 2026
	 * incident, where thirteen silently-skipped families had to be
	 * reconstructed from the invoices table a week later, is exactly what
	 * this exists to prevent). A code not listed here still logs, at the
	 * default 'info' level in log_skips() below — this map only raises
	 * the more serious ones to 'warning'.
	 */
	const SKIP_LOG_LEVELS = [
		'no_package'  => 'warning',
		'zero_amount' => 'warning',
	];

	/**
	 * Runs (or re-runs) generation. $only_family_id restricts both the
	 * decision and the execution to one family — used by
	 * `wp tangnest generate --family=<id>`; the overdue sweep, which is
	 * unrelated to any one family, is skipped in that case so a targeted
	 * run never has a wider side effect than the admin asked for.
	 */
	public static function run( ?int $only_family_id = null ): array {
		$plan = self::build_plan( $only_family_id );

		self::log_skips( $plan['skipped'] );

		$result = self::execute_plan( $plan );

		$overdue_count = null;
		if ( null === $only_family_id ) {
			$overdue_count = TR_Invoices::mark_overdue_due_before( $plan['today'] );
		}

		TR_Logger::info( 'Invoice generation run complete', [
			'created'        => count( $result['created'] ),
			'skipped'        => count( $plan['skipped'] ),
			'marked_overdue' => $overdue_count ?? 0,
		] );

		return [
			'plan'           => $plan,
			'created'        => $result['created'],
			'failed'         => $result['failed'],
			'marked_overdue' => $overdue_count,
		];
	}

	/**
	 * The decision step. Reads family/student/invoice data and returns
	 * what generation would do today — never writes anything, sends
	 * nothing, and calls no external API, which is what makes it safe for
	 * `wp tangnest generate --dry-run` to call directly.
	 */
	public static function build_plan( ?int $only_family_id = null ): array {
		$today      = current_datetime();
		$today_str  = $today->format( 'Y-m-d' );
		$period_end = $today->modify( '+1 month' )->modify( '-1 day' )->format( 'Y-m-d' );

		// v0.11.0: the period label is the month the cycle ENDS in, not
		// the month generation happens to run in — an invoice created on
		// 26 Nov covering 26 Nov - 25 Dec reads "2026-12", matching how
		// Tangnest and parents already talk about it. Taking this straight
		// off $period_end, rather than $today, is what makes this match
		// every other place a period is generated (the admin "Create
		// invoice" action, `wp tangnest backfill-cycle`).
		$period = substr( $period_end, 0, 7 );

		// v0.12.0: billing_type() families only. Camp families are filtered
		// out of the query itself — never evaluated, so never listed, not
		// even as skipped-with-a-reason. Camps are billed once, at
		// registration, and have no billing day for this to anchor on.
		$families = TR_Families::get_list( [
			'status'      => 'active',
			'family_type' => TR_Families::billing_type(),
			'per_page'    => 10000,
		] );

		$to_bill = [];
		$skipped = [];

		foreach ( $families as $family ) {
			$family_id = (int) $family->id;

			if ( null !== $only_family_id && $family_id !== $only_family_id ) {
				continue;
			}

			$decision = self::evaluate_family( $family, $today, $today_str );

			if ( null !== $decision['skip'] ) {
				$skipped[] = array_merge(
					[ 'family_id' => $family_id ],
					$decision['skip']
				);
				continue;
			}

			$to_bill[] = [
				'family_id'       => $family_id,
				'family'          => $family,
				'period'          => $period,
				'period_start'    => $today_str,
				'period_end'      => $period_end,
				'due_date'        => $today_str,
				'amount'          => $decision['amount'],
				'currency'        => $family->currency ?: 'RWF',
				'active_students' => $decision['active_students'],
			];
		}

		return [
			'today'        => $today_str,
			'period'       => $period,
			'period_start' => $today_str,
			'period_end'   => $period_end,
			'to_bill'      => $to_bill,
			'skipped'      => $skipped,
		];
	}

	/**
	 * Whether $family could produce an invoice at all right now, ignoring
	 * anything specific to "today" or to a particular period — has a
	 * package, has at least one active child, has a positive monthly
	 * amount, and its programme hasn't already ended. Deliberately does
	 * NOT check program_start_date: a programme that hasn't started yet
	 * will still bill once it does, on its already-anchored billing day,
	 * so it isn't "permanently unbillable" the way the other four are.
	 *
	 * Shared by evaluate_family() (which adds the today/period-specific
	 * checks on top) and `wp tangnest status`'s "next billing" figure —
	 * before this was extracted, that figure counted every active family
	 * with a billing day set, including ones with no package or no
	 * active children that could never actually generate an invoice, so
	 * a stranded family's stale billing anchor could surface as a
	 * phantom "next billing" date no admin could account for.
	 */
	public static function is_billable( object $family, string $today_str ): array {
		// Second line of defence (the list queries already exclude camps):
		// anything that hands this method a camp family directly still
		// gets "no", never an invoice.
		if ( ! TR_Families::is_billing_type( $family ) ) {
			return [ 'billable' => false, 'code' => 'not_billing_type', 'message' => 'family is not billed monthly', 'context' => [] ];
		}

		if ( empty( $family->package_id ) ) {
			return [ 'billable' => false, 'code' => 'no_package', 'message' => 'family has no package', 'context' => [] ];
		}

		if ( TR_Families::is_date_set( $family->program_end_date ) && $family->program_end_date < $today_str ) {
			return [
				'billable' => false,
				'code'     => 'ended',
				'message'  => sprintf( 'programme has ended (ended %s)', $family->program_end_date ),
				'context'  => [ 'program_end_date' => $family->program_end_date ],
			];
		}

		$active_students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'status' => 'active', 'per_page' => 200 ] );
		if ( empty( $active_students ) ) {
			return [ 'billable' => false, 'code' => 'no_children', 'message' => 'no active children', 'context' => [] ];
		}

		$amount = (float) $family->monthly_amount;
		if ( $amount <= 0 ) {
			return [ 'billable' => false, 'code' => 'zero_amount', 'message' => 'monthly_amount is zero', 'context' => [] ];
		}

		return [ 'billable' => true, 'amount' => $amount, 'active_students' => $active_students ];
	}

	/**
	 * One family's eligibility, in isolation — every rule real generation
	 * applies, and nothing else. Returns ['skip' => null, 'amount' => ...,
	 * 'active_students' => [...]] when the family would be billed, or
	 * ['skip' => ['code' => ..., 'message' => ..., 'context' => [...]]]
	 * naming the first rule that excluded it.
	 */
	private static function evaluate_family( object $family, DateTimeInterface $today, string $today_str ): array {
		$family_id = (int) $family->id;

		$billable = self::is_billable( $family, $today_str );
		if ( ! $billable['billable'] ) {
			return [ 'skip' => [
				'code'    => $billable['code'],
				'message' => $billable['message'],
				'context' => $billable['context'],
			] ];
		}

		if ( TR_Families::is_date_set( $family->program_start_date ) && $family->program_start_date > $today_str ) {
			return [ 'skip' => [
				'code'    => 'not_started',
				'message' => sprintf( 'programme has not started yet (starts %s)', $family->program_start_date ),
				'context' => [ 'program_start_date' => $family->program_start_date ],
			] ];
		}

		if ( ! self::is_billing_day( (int) $family->billing_day, $today ) ) {
			return [ 'skip' => [
				'code'    => 'not_billing_day',
				'message' => sprintf( 'today is not billing day %d', (int) $family->billing_day ),
				'context' => [ 'billing_day' => (int) $family->billing_day ],
			] ];
		}

		// v0.11.0: keyed on period_start, not the period label — see
		// TR_Invoices::get_blocking_for_period_start(). A cancelled or
		// waived invoice no longer blocks this cycle from being billed
		// again.
		if ( null !== TR_Invoices::get_blocking_for_period_start( $family_id, $today_str ) ) {
			return [ 'skip' => [
				'code'    => 'already_invoiced',
				'message' => 'already invoiced for this cycle',
				'context' => [ 'period_start' => $today_str ],
			] ];
		}

		return [ 'skip' => null, 'amount' => $billable['amount'], 'active_students' => $billable['active_students'] ];
	}

	/**
	 * The execution step. Creates the invoice and sends the issued-invoice
	 * email for every entry in $plan['to_bill'] — the one place either of
	 * those actually happens. Never called for a dry run.
	 *
	 * v0.11.0: build_plan()'s get_blocking_for_period_start() check and
	 * this method's insert() used to be protected end-to-end by the
	 * UNIQUE KEY (family_id, period) — that key is gone (see TR_Invoices'
	 * class doc), so each entry now re-checks for a blocking invoice
	 * immediately before its own insert, inside its own transaction. This
	 * is a deliberate trade of a DB-level guarantee for correct handling
	 * of cancelled/waived invoices: it leaves a real, if tiny, race
	 * window between the check and the insert. That's acceptable because
	 * generation runs once a day, in a single process — the thing that
	 * would actually need this race closed (two concurrent runs for the
	 * same family) doesn't happen in practice. Whoever changes that
	 * assumption later should put the uniqueness guarantee back at the DB
	 * level instead of trusting this re-check alone.
	 */
	public static function execute_plan( array $plan ): array {
		global $wpdb;

		$created = [];
		$failed  = [];

		foreach ( $plan['to_bill'] as $entry ) {
			$family    = $entry['family'];
			$family_id = $entry['family_id'];

			// Belt and braces, same as is_billable(): never insert a
			// recurring invoice for anything but a billing_type() family.
			if ( ! TR_Families::is_billing_type( $family ) ) {
				TR_Logger::error( 'Invoice generation refused: family is not a billing-type family', [ 'family_id' => $family_id ] );
				$failed[] = $entry;
				continue;
			}

			$wpdb->query( 'START TRANSACTION' );

			if ( null !== TR_Invoices::get_blocking_for_period_start( $family_id, $entry['period_start'] ) ) {
				$wpdb->query( 'ROLLBACK' );
				TR_Logger::info( 'Invoice generation skipped at insert time: already invoiced for this cycle', [
					'family_id'    => $family_id,
					'period_start' => $entry['period_start'],
				] );
				continue;
			}

			$invoice_id = TR_Invoices::insert( [
				'family_id'        => $family_id,
				'period'           => $entry['period'],
				'period_start'     => $entry['period_start'],
				'period_end'       => $entry['period_end'],
				'amount'           => $entry['amount'],
				'currency'         => $entry['currency'],
				'status'           => 'pending',
				'due_date'         => $entry['due_date'],
				'issued_at'        => current_time( 'mysql' ),
				'student_snapshot' => self::build_student_snapshot( $family, $entry['active_students'] ),
			] );

			if ( $invoice_id <= 0 ) {
				$wpdb->query( 'ROLLBACK' );
				TR_Logger::error( 'Invoice insert failed', [
					'family_id' => $family_id,
					'period'    => $entry['period'],
				] );
				$failed[] = $entry;
				continue;
			}

			$wpdb->query( 'COMMIT' );

			TR_Logger::info( 'Invoice generated', [
				'family_id'  => $family_id,
				'invoice_id' => $invoice_id,
				'period'     => $entry['period'],
				'amount'     => number_format( $entry['amount'], 2, '.', '' ),
			] );

			TR_Family_Events::record(
				$family_id,
				'invoice_created',
				sprintf(
					/* translators: 1: billing period, 2: amount */
					__( 'Invoice created for %1$s (%2$s RWF)', 'tangnest-robotics' ),
					$entry['period'],
					number_format( $entry['amount'], 0 )
				),
				null,
				(string) $invoice_id
			);

			TR_Notifications::send_invoice_issued_email( $family_id, $invoice_id );

			$created[] = array_merge( $entry, [ 'invoice_id' => $invoice_id ] );
		}

		return [ 'created' => $created, 'failed' => $failed ];
	}

	private static function log_skips( array $skipped ): void {
		foreach ( $skipped as $skip ) {
			$level   = self::SKIP_LOG_LEVELS[ $skip['code'] ] ?? 'info';
			$context = array_merge( [ 'family_id' => $skip['family_id'] ], $skip['context'] ?? [] );
			$message = 'Invoice generation skipped: ' . $skip['message'];

			if ( 'warning' === $level ) {
				TR_Logger::warning( $message, $context );
			} else {
				TR_Logger::info( $message, $context );
			}
		}
	}

	/**
	 * True on the family's billing day, or on the last day of a month
	 * shorter than the billing day. Anchors are clamped to a maximum of 28
	 * at creation (TR_Families::set_billing_anchor()), and every month has
	 * at least 28 days, so the second branch is belt-and-braces — it
	 * cannot currently fire, but it's cheap insurance against that
	 * invariant changing later.
	 */
	private static function is_billing_day( int $billing_day, DateTimeInterface $today ): bool {
		if ( $billing_day < 1 ) {
			return false;
		}

		$day_of_month = (int) $today->format( 'j' );
		if ( $day_of_month === $billing_day ) {
			return true;
		}

		$last_day_of_month = (int) $today->format( 't' );

		return $day_of_month === $last_day_of_month && $last_day_of_month < $billing_day;
	}

	/**
	 * Shared by the daily generator and the admin "Create invoice" action —
	 * one place that knows how to build the frozen-at-issue-time snapshot
	 * an invoice email reads later. Every row carries the same family-level
	 * package name and progress figures (v0.8.0: siblings finish together,
	 * so there is one figure to show, not one per child); $active_students
	 * is accepted rather than re-queried so a caller that already has the
	 * list (the daily loop) doesn't fetch it twice.
	 */
	public static function build_student_snapshot( object $family, ?array $active_students = null ): array {
		if ( null === $active_students ) {
			$active_students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'status' => 'active', 'per_page' => 200 ] );
		}

		$package      = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$package_name = $package->name ?? '';

		// v0.10.0: the family's own total (programme dates, falling back
		// to the package's default duration) — NULL when neither is
		// known; the email template already hides the "Month X of Y" line
		// whenever months_total is empty, so this never prints a guess.
		$months_total = $package ? TR_Families::total_months( (int) $family->id ) : null;
		$month_number = null !== $months_total ? min( (int) $family->months_paid + 1, max( $months_total, 1 ) ) : (int) $family->months_paid + 1;

		$snapshot = [];
		foreach ( $active_students as $student ) {
			$snapshot[] = [
				'student_name' => trim( $student->first_name . ' ' . $student->last_name ),
				'package_name' => $package_name,
				'month_number' => $month_number,
				'months_total' => $months_total,
			];
		}

		return $snapshot;
	}
}
