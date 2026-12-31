<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thin $wpdb wrapper over wp_tr_invoices. Before v0.11.0 a unique
 * (family_id, period) key was the safety net against double-billing —
 * it was dropped because period is a display label the generator and a
 * manual invoice can mean different things by (see TR_DB's migration
 * notes), not a key. get_blocking_for_period_start() is the
 * application-level replacement: a deliberate trade of a DB-level
 * guarantee for correct behaviour around cancelled/waived invoices, safe
 * only because generation is a once-a-day, single-process operation.
 *
 * v0.12.0 — every list, count and aggregate here is scoped to the
 * billing family type (TR_Families::billing_type()) unless the caller
 * passes a $family_type / 'family_type' naming camp_type() or TYPE_ANY,
 * or asks about one specific family_id (which is never scoped — a
 * family's own invoices are its own whatever its type). That default is
 * what keeps camp revenue out of every monthly figure without each
 * caller having to remember to exclude it.
 */
class TR_Invoices {
	const STATUSES = [ 'pending', 'paid', 'overdue', 'cancelled', 'waived' ];

	private static function table(): string {
		return TR_DB::table_invoices();
	}

	private static function is_date( ?string $date ): bool {
		return ! in_array( (string) $date, [ '', '0000-00-00' ], true );
	}

	/**
	 * v0.11.1 — the single source of truth for whether an invoice is
	 * overdue right now, as opposed to whichever of the nightly sweep
	 * (mark_overdue_due_before()) or a direct read of the stored status
	 * column happened most recently. Before this existed, the admin
	 * screen read ->status directly while `wp tangnest status` derived
	 * overdue from due_date, so the two disagreed on everything the sweep
	 * hadn't caught up to yet. Never writes anything — the stored column
	 * still only ever changes via the sweep or an explicit status change
	 * (payment, waive, cancel); this only changes what gets displayed or
	 * counted in between.
	 */
	public static function effective_status( object $invoice ): string {
		if ( 'pending' === $invoice->status && ! empty( $invoice->due_date ) && $invoice->due_date < current_time( 'Y-m-d' ) ) {
			return 'overdue';
		}

		return $invoice->status;
	}

	/**
	 * Pending/overdue counts reclassified through effective_status() —
	 * global, not scoped to any filter, matching every other status tab
	 * count this class exposes. Paid/cancelled/waived are never affected
	 * by effective_status() (it only ever reclassifies a stored 'pending'
	 * row), so counting those still uses the plain count() below.
	 */
	public static function count_pending_and_overdue( ?string $family_type = null ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT status, due_date FROM " . self::table() . " WHERE status IN (%s, %s) AND " . TR_Families::family_id_in_type( 'family_id', $family_type ),
			[ 'pending', 'overdue' ]
		) );

		$counts = [ 'pending' => 0, 'overdue' => 0 ];
		foreach ( $rows as $row ) {
			$counts[ self::effective_status( $row ) ]++;
		}

		return $counts;
	}

	/**
	 * Pure function — the one definition of the four headline figures,
	 * shared by the Invoices summary bar, the monthly breakdown, the Camps
	 * screen and `wp tangnest status` (the admin table class is not even
	 * loaded under WP-CLI, so this lives here). "Invoiced" is defined as
	 * exactly collected + outstanding — a strict identity, not a separate
	 * sum — so the two always reconcile. Cancelled and waived are excluded
	 * from all four: neither is money still owed or received.
	 */
	public static function totals_from_status_map( array $totals_by_status ): array {
		$collected   = $totals_by_status['paid'] ?? 0.0;
		$outstanding = ( $totals_by_status['pending'] ?? 0.0 ) + ( $totals_by_status['overdue'] ?? 0.0 );
		$invoiced    = $collected + $outstanding;

		$collection_rate = $invoiced > 0 ? round( ( $collected / $invoiced ) * 100, 1 ) : 0.0;

		return [
			'invoiced'        => $invoiced,
			'collected'       => $collected,
			'outstanding'     => $outstanding,
			'collection_rate' => $collection_rate,
		];
	}

	/**
	 * v0.21.0: every way to make an invoice gives both dates. Should one ever
	 * come without, it covers its whole month, as the 0.8.1 upgrade did for the
	 * old ones: prepare() would turn NULL into '' and MySQL that into 0000-00-00,
	 * which reads "30 Nov".
	 */
	public static function insert( array $data ): int {
		global $wpdb;
		$now   = current_time( 'mysql' );
		$month = 1 === preg_match( '/^\d{4}-\d{2}$/', (string) $data['period'] ) ? strtotime( $data['period'] . '-01' ) : false;
		foreach ( [ 'period_start' => 'Y-m-01', 'period_end' => 'Y-m-t' ] as $name => $format ) {
			if ( ! self::is_date( $data[ $name ] ?? null ) ) {
				if ( false === $month ) {
					return 0;
				}
				$data[ $name ] = gmdate( $format, $month );
			}
		}

		$snapshot = $data['student_snapshot'] ?? null;
		if ( is_array( $snapshot ) ) {
			$snapshot = wp_json_encode( $snapshot );
		}

		$sql = $wpdb->prepare(
			"INSERT INTO " . self::table() . " (family_id, period, period_start, period_end, amount, currency, status, due_date, issued_at, student_snapshot, created_at, updated_at)
			 VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
			[
				absint( $data['family_id'] ),
				$data['period'],
				$data['period_start'],
				$data['period_end'],
				number_format( (float) ( $data['amount'] ?? 0 ), 2, '.', '' ),
				$data['currency'] ?? 'RWF',
				in_array( $data['status'] ?? 'pending', self::STATUSES, true ) ? $data['status'] : 'pending',
				$data['due_date'],
				$data['issued_at'] ?? $now,
				( $snapshot ?? '' ) !== '' ? $snapshot : null,
				$now,
				$now,
			]
		);

		$result = $wpdb->query( $sql );

		// A duplicate (family_id, period) fails the unique key and $wpdb->query()
		// returns false — insert_id is not reliable in that case, so report 0.
		return $result ? (int) $wpdb->insert_id : 0;
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;
		$now = current_time( 'mysql' );

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET status = %s, due_date = %s, paid_at = %s, payment_method = %s, payment_reference = %s, recorded_by = %d, waive_reason = %s, updated_at = %s WHERE id = %d",
			[
				in_array( $data['status'] ?? 'pending', self::STATUSES, true ) ? $data['status'] : 'pending',
				$data['due_date'],
				( $data['paid_at'] ?? '' ) !== '' ? $data['paid_at'] : null,
				( $data['payment_method'] ?? '' ) !== '' ? sanitize_text_field( $data['payment_method'] ) : null,
				( $data['payment_reference'] ?? '' ) !== '' ? sanitize_text_field( $data['payment_reference'] ) : null,
				! empty( $data['recorded_by'] ) ? absint( $data['recorded_by'] ) : 0,
				( $data['waive_reason'] ?? '' ) !== '' ? sanitize_textarea_field( $data['waive_reason'] ) : null,
				$now,
				$id,
			]
		);

		return false !== $wpdb->query( $sql );
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table() . " WHERE id = %d", [ $id ] ) );

		return $row ?: null;
	}

	public static function get_list( array $args = [] ): array {
		global $wpdb;

		$args = wp_parse_args( $args, [
			'family_id' => 0,
			'status'    => '',
			'period'    => '',
			'orderby'   => 'due_date',
			'order'     => 'DESC',
			'per_page'  => 20,
			'page'      => 1,
		] );

		$allowed_orderby = [ 'due_date', 'period', 'amount', 'status', 'issued_at', 'paid_at', 'id' ];
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'due_date';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		[ $where_sql, $params ] = self::build_where( $args );

		$per_page = max( 1, absint( $args['per_page'] ) );
		$offset   = ( max( 1, absint( $args['page'] ) ) - 1 ) * $per_page;
		$params[] = $per_page;
		$params[] = $offset;

		$sql = "SELECT * FROM " . self::table() . " WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	public static function count( array $args = [] ): int {
		global $wpdb;

		[ $where_sql, $params ] = self::build_where( $args );
		$sql = "SELECT COUNT(*) FROM " . self::table() . " WHERE {$where_sql}";

		return (int) $wpdb->get_var( empty( $params ) ? $sql : $wpdb->prepare( $sql, $params ) );
	}

	private static function build_where( array $args ): array {
		$where  = [ '1=1' ];
		$params = [];

		if ( ! empty( $args['family_id'] ) ) {
			$where[]  = 'family_id = %d';
			$params[] = absint( $args['family_id'] );
		} else {
			$where[] = TR_Families::family_id_in_type( 'family_id', $args['family_type'] ?? null );
		}

		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['period'] ) ) {
			$where[]  = 'period = %s';
			$params[] = $args['period'];
		}

		return [ implode( ' AND ', $where ), $params ];
	}

	/** All invoices of several families in one statement, in the order of get_by_family(). @return array<int, object[]> family id => invoices. */
	public static function get_by_families( array $family_ids ): array {
		global $wpdb;

		$out = array_fill_keys( array_map( 'intval', $family_ids ), [] );
		if ( ! empty( $out ) ) {
			$in = implode( ', ', array_keys( $out ) ); // Whole numbers.
			foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE family_id IN ({$in}) ORDER BY period DESC, id ASC" ) as $invoice ) {
				$out[ (int) $invoice->family_id ][] = $invoice;
			}
		}

		return $out;
	}

	public static function get_by_family( int $family_id, string $status = 'any' ): array {
		global $wpdb;

		$where  = [ 'family_id = %d' ];
		$params = [ $family_id ];

		if ( 'any' !== $status && in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$sql = "SELECT * FROM " . self::table() . " WHERE " . implode( ' AND ', $where ) . " ORDER BY period DESC";

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	public static function get_for_period( int $family_id, string $period ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::table() . " WHERE family_id = %d AND period = %s",
			[ $family_id, $period ]
		) );

		return $row ?: null;
	}

	/**
	 * The v0.11.0 replacement for keying generation off the period label
	 * (see this class's own docblock): is there an invoice for this
	 * family covering a cycle that starts on $period_start, which isn't
	 * cancelled or waived — i.e. something that should still block this
	 * cycle from being billed again. period_start is not unique either
	 * (family #11 holds two), so this deliberately answers "is there
	 * something blocking", not "fetch the one invoice for this cycle".
	 */
	public static function get_blocking_for_period_start( int $family_id, string $period_start ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::table() . " WHERE family_id = %d AND period_start = %s AND status NOT IN (%s, %s) LIMIT 1",
			[ $family_id, $period_start, 'cancelled', 'waived' ]
		) );

		return $row ?: null;
	}

	public static function get_outstanding( ?string $family_type = null ): array {
		global $wpdb;
		$sql = $wpdb->prepare(
			"SELECT * FROM " . self::table() . " WHERE status IN (%s, %s) AND " . TR_Families::family_id_in_type( 'family_id', $family_type ) . " ORDER BY due_date ASC",
			[ 'pending', 'overdue' ]
		);

		return $wpdb->get_results( $sql );
	}

	public static function last_payment_for_family( int $family_id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::table() . " WHERE family_id = %d AND status = %s ORDER BY paid_at DESC LIMIT 1",
			[ $family_id, 'paid' ]
		) );

		return $row ?: null;
	}

	/**
	 * Idempotent: calling this on an invoice that is already 'paid' changes
	 * nothing and still returns true. Matters for admin double-clicks now,
	 * and for a webhook that fires twice later.
	 *
	 * v0.14.3: $changed tells the caller whether THIS call made the change.
	 * The database decides (the UPDATE only matches an unpaid row), so when
	 * an IremboPay notice and a staff check arrive at the same moment only
	 * one of them may advance the family and send the receipt.
	 */
	public static function mark_paid( int $id, array $payment, ?bool &$changed = null ): bool {
		global $wpdb;

		$changed = false;

		$invoice = self::get( $id );
		if ( null === $invoice ) {
			return false;
		}

		if ( 'paid' === $invoice->status ) {
			return true;
		}

		$now = current_time( 'mysql' );

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET status = %s, paid_at = %s, payment_method = %s, payment_reference = %s, recorded_by = %d, updated_at = %s WHERE id = %d AND status <> %s",
			[
				'paid',
				( $payment['paid_at'] ?? '' ) !== '' ? $payment['paid_at'] : $now,
				( $payment['payment_method'] ?? '' ) !== '' ? sanitize_text_field( $payment['payment_method'] ) : null,
				( $payment['payment_reference'] ?? '' ) !== '' ? sanitize_text_field( $payment['payment_reference'] ) : null,
				absint( $payment['recorded_by'] ?? 0 ),
				$now,
				$id,
				'paid',
			]
		);

		$updated = false !== $wpdb->query( $sql );
		$changed = $updated && 1 === (int) $wpdb->rows_affected;

		// v0.13.0 — fires exactly once per real unpaid→paid transition, from
		// whichever path got here (IremboPay webhook, admin "Record payment").
		// The online-course module listens to enroll children. The previous
		// status is passed so a listener can refuse a waived/cancelled one.
		// Behaviour-neutral for everything else: nothing else listens.
		if ( $changed ) {
			do_action( 'tr_invoice_paid', $id, (string) $invoice->status );
		}

		return $updated;
	}

	/**
	 * Waive or cancel — both are status flips only, never a row delete, and
	 * never touch months_paid (that only happens on an actual payment).
	 */
	public static function set_status( int $id, string $status, ?string $waive_reason = null ): bool {
		global $wpdb;

		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return false;
		}

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET status = %s, waive_reason = %s, updated_at = %s WHERE id = %d",
			[ $status, ( $waive_reason ?? '' ) !== '' ? sanitize_textarea_field( $waive_reason ) : null, current_time( 'mysql' ), $id ]
		);

		return false !== $wpdb->query( $sql );
	}

	/**
	 * A genuine hard delete — the one exception to this table's usual
	 * status-flip-only rule. Restricted by the caller (TR_Invoice_Actions)
	 * to invoices already in 'cancelled' status; this method itself does
	 * not re-check status, same as set_status()/mark_paid() leave their
	 * own preconditions to the caller.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		$sql = $wpdb->prepare( "DELETE FROM " . self::table() . " WHERE id = %d", [ $id ] );

		if ( false === $wpdb->query( $sql ) ) {
			return false;
		}
		TR_Invoice_Lines::delete_by_invoice( $id );

		return true;
	}

	/**
	 * Part of TR_Families::delete_with_dependents() — the caller has
	 * already refused the whole deletion if any invoice for this family is
	 * 'paid', so this only ever removes pending/overdue/cancelled/waived
	 * rows; a paid invoice is the financial record and is never touched.
	 */
	public static function delete_non_paid_by_family( int $family_id ): void {
		global $wpdb;

		$sql = $wpdb->prepare(
			"DELETE FROM " . self::table() . " WHERE family_id = %d AND status != %s",
			[ $family_id, 'paid' ]
		);
		$wpdb->query( $sql );
	}

	/**
	 * The nightly overdue sweep — programme invoices only. A camp invoice
	 * is due the day it is issued and is never part of the monthly cycle
	 * this sweep belongs to; its overdue state is still correct everywhere
	 * it is shown, because that is always derived via effective_status().
	 */
	public static function mark_overdue_due_before( string $date ): int {
		global $wpdb;

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET status = %s, updated_at = %s WHERE status = %s AND due_date < %s AND " . TR_Families::family_id_in_type( 'family_id' ),
			[ 'overdue', current_time( 'mysql' ), 'pending', $date ]
		);
		$wpdb->query( $sql );

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Sum of amount grouped by status, across every family — no per-filter
	 * WHERE clause, unlike TR_Invoices_Table::compute_summary() which
	 * aggregates whatever the admin's current list-table filters are. Used
	 * by `wp tangnest status` for the outstanding/collected figures.
	 */
	public static function totals_by_status( ?string $family_type = null ): array {
		global $wpdb;

		$rows = $wpdb->get_results( "SELECT status, COALESCE(SUM(amount), 0) AS total FROM " . self::table() . " WHERE " . TR_Families::family_id_in_type( 'family_id', $family_type ) . " GROUP BY status" );

		$totals = [];
		foreach ( $rows as $row ) {
			$totals[ $row->status ] = (float) $row->total;
		}

		return $totals;
	}

	/**
	 * Sum of amount for invoices actually paid within [$start_date,
	 * $end_date] (inclusive, by paid_at's date) — "collected this month" on
	 * `wp tangnest status`, as opposed to totals_by_status()'s all-time
	 * "collected" figure.
	 */
	public static function collected_in_period( string $start_date, string $end_date, ?string $family_type = null ): float {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT COALESCE(SUM(amount), 0) FROM " . self::table() . " WHERE status = %s AND paid_at IS NOT NULL AND DATE(paid_at) BETWEEN %s AND %s AND " . TR_Families::family_id_in_type( 'family_id', $family_type ),
			[ 'paid', $start_date, $end_date ]
		);

		return (float) $wpdb->get_var( $sql );
	}

	public static function family_balance( int $family_id ): float {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT COALESCE(SUM(amount), 0) FROM " . self::table() . " WHERE family_id = %d AND status IN (%s, %s)",
			[ $family_id, 'pending', 'overdue' ]
		);

		return (float) $wpdb->get_var( $sql );
	}

	public static function get_by_irembopay_invoice_number( string $invoice_number ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::table() . " WHERE irembopay_invoice_number = %s",
			[ $invoice_number ]
		) );

		return $row ?: null;
	}

	/**
	 * $expires_at is the same expiry moment we sent IremboPay in the
	 * create-invoice request (see TR_Payment::create_new()), stored so a
	 * later "should we reuse this invoice" decision can be made from our
	 * own row, without asking IremboPay on every page.
	 */
	public static function set_irembopay_reference( int $id, string $invoice_number, string $transaction_id, string $expires_at ): void {
		global $wpdb;

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET irembopay_invoice_number = %s, irembopay_transaction_id = %s, irembopay_expires_at = %s, updated_at = %s WHERE id = %d",
			[ $invoice_number, $transaction_id, $expires_at, current_time( 'mysql' ), $id ]
		);
		$wpdb->query( $sql );
	}

	/**
	 * Used after a family's package changes mid-period and the admin
	 * explicitly confirms updating that month's still-unpaid invoice
	 * (v0.9.3): writes the new amount and clears the three IremboPay
	 * reference fields so TR_Payment::is_reusable() returns false on the
	 * next Pay attempt, forcing TR_Payment::create_new() to resolve the new
	 * package's product code fresh (there is no product_code column on
	 * this table — it is always resolved live from the family's
	 * package_id) rather than reuse a stale invoice priced for the old one.
	 */
	public static function update_amount_and_reset_irembopay( int $id, float $new_amount ): bool {
		global $wpdb;

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET amount = %s, irembopay_invoice_number = NULL, irembopay_transaction_id = NULL, irembopay_expires_at = NULL, updated_at = %s WHERE id = %d",
			[ number_format( $new_amount, 2, '.', '' ), current_time( 'mysql' ), $id ]
		);

		return false !== $wpdb->query( $sql );
	}

	/**
	 * A deliberate manual override on an unpaid invoice (v0.10.0 Task 6) —
	 * a part-month credit or a goodwill adjustment the normal recalculation
	 * rules have no path for. Always records what the amount was before
	 * this edit in original_amount (overwritten on a second edit — this is
	 * "the figure before the most recent edit", not a full history; the
	 * family event log is what keeps every edit, not this column) and the
	 * required reason, and clears every IremboPay reference so the next
	 * Pay attempt creates a fresh invoice at the new amount instead of
	 * reusing one priced for the old one — same reset
	 * update_amount_and_reset_irembopay() already does after a package
	 * change. The caller (TR_Invoice_Actions) is responsible for refusing
	 * this on anything but a pending/overdue invoice; this method does not
	 * re-check status, same as every other write primitive on this table.
	 */
	public static function edit_amount( int $id, float $new_amount, string $reason ): bool {
		global $wpdb;

		$invoice = self::get( $id );
		if ( null === $invoice ) {
			return false;
		}

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET amount = %s, original_amount = %s, amount_edit_reason = %s,
			 irembopay_invoice_number = NULL, irembopay_transaction_id = NULL, irembopay_expires_at = NULL, updated_at = %s WHERE id = %d",
			[
				number_format( $new_amount, 2, '.', '' ),
				number_format( (float) $invoice->amount, 2, '.', '' ),
				sanitize_textarea_field( $reason ),
				current_time( 'mysql' ),
				$id,
			]
		);

		return false !== $wpdb->query( $sql );
	}

	private static function stages_sent( ?string $csv ): array {
		if ( empty( $csv ) ) {
			return [];
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', $csv ) ) ) );
	}

	/**
	 * Called only by the automatic scheduler. Appends $stage to
	 * reminder_stages_sent, which is what stops that stage from ever
	 * firing twice for this invoice.
	 */
	public static function record_automatic_reminder( int $id, string $stage ): void {
		global $wpdb;

		$invoice = self::get( $id );
		if ( null === $invoice ) {
			return;
		}

		$stages = self::stages_sent( $invoice->reminder_stages_sent );
		if ( ! in_array( $stage, $stages, true ) ) {
			$stages[] = $stage;
		}

		$now = current_time( 'mysql' );
		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET last_reminder_sent = %s, reminder_count = reminder_count + 1, reminder_stages_sent = %s, updated_at = %s WHERE id = %d",
			[ $now, implode( ',', $stages ), $now, $id ]
		);
		$wpdb->query( $sql );
	}

	/**
	 * Called by the admin "Send reminder" row actions. Deliberately never
	 * touches reminder_stages_sent — an admin's manual nudge must not
	 * suppress a later scheduled reminder for the same invoice.
	 */
	public static function record_manual_reminder( int $id ): void {
		global $wpdb;

		$now = current_time( 'mysql' );
		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET last_reminder_sent = %s, reminder_count = reminder_count + 1, updated_at = %s WHERE id = %d",
			[ $now, $now, $id ]
		);
		$wpdb->query( $sql );
	}

	public static function has_sent_stage( int $id, string $stage ): bool {
		$invoice = self::get( $id );
		if ( null === $invoice ) {
			return false;
		}

		return in_array( $stage, self::stages_sent( $invoice->reminder_stages_sent ), true );
	}

	/**
	 * "6 Sep – 5 Oct" — the compact form used wherever an invoice row is
	 * listed (admin table, dashboard). Empty when either date is unset, the
	 * caller falls back to showing $invoice->period alone (v0.8.1: an
	 * invoice created before period_start/period_end existed).
	 */
	public static function period_range_short( object $invoice ): string {
		if ( ! self::is_date( $invoice->period_start ?? null ) || ! self::is_date( $invoice->period_end ?? null ) ) {
			return '';
		}

		return date_i18n( 'j M', strtotime( $invoice->period_start ) ) . ' – ' . date_i18n( 'j M', strtotime( $invoice->period_end ) );
	}

	/**
	 * "2026-09 (6 September – 5 October)" — the long form used in email
	 * body copy. Falls back to the bare period when either date is unset.
	 */
	public static function period_label_with_range( object $invoice ): string {
		if ( ! self::is_date( $invoice->period_start ?? null ) || ! self::is_date( $invoice->period_end ?? null ) ) {
			return $invoice->period;
		}

		$range = date_i18n( 'j F', strtotime( $invoice->period_start ) ) . ' – ' . date_i18n( 'j F', strtotime( $invoice->period_end ) );

		return $invoice->period . ' (' . $range . ')';
	}
}
