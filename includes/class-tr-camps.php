<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Holiday-camp data and operations (v0.12.0) — everything that
 * deliberately looks at camp_type() families, in one place: the Camps
 * admin screen, `wp tangnest camps`, the camp block in `wp tangnest
 * status`, and Move to programme.
 *
 * Camp families are kept structurally out of the recurring billing
 * engine (see TR_Families::billing_type()); this class is the only
 * reporting path that asks for them, always by naming camp_type()
 * explicitly. Camp revenue is reported here, never inside a monthly
 * collection figure.
 */
class TR_Camps {

	/** Admin page slug — here, not in TR_Admin_Menu, because the public registration email links to it and that class only loads in wp-admin. */
	const PAGE = 'tangnest-robotics-camps';

	const VIEW_CURRENT = 'current';
	const VIEW_PAST    = 'past';

	/**
	 * Camp families with their parent, camp package and invoice resolved —
	 * one row per family. $args:
	 *   view       'current' (camp ends today or later) | 'past' | 'all'
	 *   package_id restrict to one camp package
	 *   search     part of the parent's name or email, a child's name or the camp
	 *   per_page, page   (v0.20.1) without per_page: all of them
	 */
	public static function get_rows( array $args = [] ): array {
		global $wpdb;

		$each = absint( $args['per_page'] ?? 0 );
		$rows = (array) $wpdb->get_results(
			"SELECT f.*, u.display_name, u.user_email,
					p.name AS camp_name,
					(SELECT um.meta_value FROM {$wpdb->usermeta} um WHERE um.user_id = f.parent_user_id AND um.meta_key = 'phone_number' LIMIT 1) AS phone,
					(SELECT COUNT(*) FROM " . TR_DB::table_students() . " s WHERE s.family_id = f.id AND s.status = 'active') AS active_students
				" . self::list_sql( $args ) . '
				ORDER BY f.created_at DESC, f.id DESC'
				. ( $each > 0 ? sprintf( ' LIMIT %d OFFSET %d', $each, ( max( 1, absint( $args['page'] ?? 1 ) ) - 1 ) * $each ) : '' )
		);

		$invoices = TR_Invoices::get_by_families( array_map( static fn( $row ) => (int) $row->id, $rows ) );
		foreach ( $rows as $row ) {
			$row->invoice = self::live_invoice( $invoices[ (int) $row->id ] );
		}

		return $rows;
	}

	public static function count_rows( array $args = [] ): int {
		global $wpdb;

		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . self::list_sql( $args ) );
	}

	/** "FROM ... WHERE ..." for the list and for its number of rows. Prepared. */
	private static function list_sql( array $args ): string {
		global $wpdb;

		$args = wp_parse_args( $args, [ 'view' => self::VIEW_CURRENT, 'package_id' => 0, 'search' => '' ] );

		$where  = [ TR_Families::type_clause( TR_Families::camp_type(), 'f.family_type' ) ];
		$params = [];

		// v0.12.2: a camp is a label on a family, so the family's own end
		// date (from the package's duration at registration) is the date.
		$end_expr = 'f.program_end_date';
		$today    = current_time( 'Y-m-d' );

		if ( self::VIEW_CURRENT === $args['view'] ) {
			$where[]  = "{$end_expr} >= %s";
			$params[] = $today;
		} elseif ( self::VIEW_PAST === $args['view'] ) {
			$where[]  = "( {$end_expr} < %s OR {$end_expr} IS NULL )";
			$params[] = $today;
		}

		if ( absint( $args['package_id'] ) > 0 ) {
			$where[]  = 'f.package_id = %d';
			$params[] = absint( $args['package_id'] );
		}

		if ( '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '( u.display_name LIKE %s OR u.user_email LIKE %s OR p.name LIKE %s OR EXISTS ( SELECT 1 FROM ' . TR_DB::table_students() . " s WHERE s.family_id = f.id AND CONCAT( s.first_name, ' ', s.last_name ) LIKE %s ) )";
			$params   = array_merge( $params, [ $like, $like, $like, $like ] );
		}

		$sql = 'FROM ' . TR_DB::table_families() . " f
				LEFT JOIN {$wpdb->users} u ON u.ID = f.parent_user_id
				LEFT JOIN " . TR_DB::table_programs() . ' p ON p.id = f.package_id
				WHERE ' . implode( ' AND ', $where );

		return empty( $params ) ? $sql : $wpdb->prepare( $sql, $params );
	}

	/**
	 * The numbers of the tiles, for each view and camp: families, active
	 * children, and the invoices by status (one invoice for each family, as in
	 * the list). Kept by TR_Admin_Stats::camps().
	 *
	 * @return array<string, array<int, array{families:int, children:int, total:array<string, float>, unpaid:int}>>
	 */
	public static function numbers(): array {
		global $wpdb;

		$families = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT f.id, f.package_id, ( f.program_end_date >= %s ) AS is_current,
				( SELECT COUNT(*) FROM ' . TR_DB::table_students() . ' s WHERE s.family_id = f.id AND s.status = %s ) AS children
			FROM ' . TR_DB::table_families() . ' f WHERE ' . TR_Families::type_clause( TR_Families::camp_type(), 'f.family_type' ),
			[ current_time( 'Y-m-d' ), 'active' ]
		) );
		$invoices = TR_Invoices::get_by_families( array_map( static fn( $family ) => (int) $family->id, $families ) );

		$out = [ self::VIEW_CURRENT => [], self::VIEW_PAST => [] ];
		foreach ( $families as $family ) {
			$one     = &$out[ (int) $family->is_current ? self::VIEW_CURRENT : self::VIEW_PAST ][ (int) $family->package_id ];
			$one     = $one ?? [ 'families' => 0, 'children' => 0, 'total' => [], 'unpaid' => 0 ];
			$invoice = self::live_invoice( $invoices[ (int) $family->id ] );
			$one['families']++;
			$one['children'] += (int) $family->children;
			if ( null !== $invoice ) {
				$one['total'][ $invoice->status ] = ( $one['total'][ $invoice->status ] ?? 0.0 ) + (float) $invoice->amount;
				$one['unpaid']                   += in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ? 1 : 0;
			}
			unset( $one );
		}

		return $out;
	}

	/**
	 * A camp family's one invoice — the live (non-cancelled) one if there
	 * is any, else whatever exists.
	 */
	public static function invoice_for_family( int $family_id ): ?object {
		return self::live_invoice( TR_Invoices::get_by_family( $family_id ) );
	}

	private static function live_invoice( array $invoices ): ?object {
		foreach ( $invoices as $invoice ) {
			if ( 'cancelled' !== $invoice->status ) {
				return $invoice;
			}
		}

		return $invoices[0] ?? null;
	}

	/**
	 * Invoiced / Collected / Outstanding / Paid rate for a set of camp
	 * rows — same definition as the invoice summary (cancelled and waived
	 * excluded from the money), via the one shared
	 * TR_Invoices::totals_from_status_map().
	 */
	public static function totals_for_rows( array $rows ): array {
		$by_status = [];

		foreach ( $rows as $row ) {
			if ( empty( $row->invoice ) ) {
				continue;
			}
			$by_status[ $row->invoice->status ] = ( $by_status[ $row->invoice->status ] ?? 0.0 ) + (float) $row->invoice->amount;
		}

		return TR_Invoices::totals_from_status_map( $by_status );
	}

	/**
	 * The `wp tangnest status` Camps block: how many camp families are on
	 * a current vs past camp, and revenue across ALL of them.
	 */
	public static function summary(): array {
		$all     = self::get_rows( [ 'view' => 'all' ] );
		$current = self::get_rows( [ 'view' => self::VIEW_CURRENT ] );

		return [
			'active'  => count( $current ),
			'past'    => count( $all ) - count( $current ),
			'revenue' => self::totals_for_rows( $all ),
		];
	}

	/**
	 * The packages camp families are actually on, for the Camps screen's
	 * package filter (v0.12.2: any package can be one — there is no camp
	 * package type to filter by).
	 */
	public static function camp_packages(): array {
		return TR_Programs::used_by( TR_Families::camp_type() );
	}

	/**
	 * Move to programme — preview. What the family would be billed monthly
	 * on $package_id, from their current active child count; NULL (with a
	 * reason) when it can't be priced, in which case the move is refused.
	 *
	 * @return array{amount: ?float, children: int, error: string}
	 */
	public static function preview_programme_amount( int $family_id, int $package_id ): array {
		$children = TR_Families::active_child_count( $family_id );
		$package  = $package_id > 0 ? TR_Programs::get( $package_id ) : null;

		if ( null === $package ) {
			return [ 'amount' => null, 'children' => $children, 'error' => __( 'Please choose a programme package.', 'tangnest-robotics' ) ];
		}

		if ( $children < 1 ) {
			return [ 'amount' => null, 'children' => $children, 'error' => __( 'This family has no active children to bill for.', 'tangnest-robotics' ) ];
		}

		$amount = TR_Families::price_for_child_count( $package_id, $children );
		if ( null === $amount ) {
			return [
				'amount'   => null,
				'children' => $children,
				'error'    => TR_Families::pricing_issue_message( [ 'type' => 'missing_price', 'child_count' => $children ] ),
			];
		}

		return [ 'amount' => $amount, 'children' => $children, 'error' => '' ];
	}

	/**
	 * The first date a converted family would actually be invoiced: the
	 * first occurrence of $billing_day on or after the later of today and
	 * the programme start date. (The daily generator also needs the
	 * programme to have started — it skips 'not_started' until then.)
	 */
	public static function first_billing_date( int $billing_day, string $program_start_date = '' ): string {
		$billing_day = min( 28, max( 1, $billing_day ) );
		$from        = new DateTime( current_time( 'Y-m-d' ) );

		if ( '' !== $program_start_date ) {
			$start = DateTime::createFromFormat( 'Y-m-d', $program_start_date );
			if ( $start && $start > $from ) {
				$from = $start;
			}
		}

		$candidate = DateTime::createFromFormat( 'Y-m-d', $from->format( 'Y-m' ) . '-' . str_pad( (string) $billing_day, 2, '0', STR_PAD_LEFT ) );
		if ( $candidate < $from ) {
			$candidate->modify( '+1 month' );
		}

		return $candidate->format( 'Y-m-d' );
	}

	/**
	 * Move to programme. Validates, converts in one UPDATE
	 * (TR_Families::convert_to_programme()) and records a family event.
	 * Never touches the camp invoice — it stays as history.
	 *
	 * @return array{ok: bool, errors: string[], amount: ?float}
	 */
	public static function move_to_programme( int $family_id, int $package_id, string $start, string $end, int $billing_day, int $admin_id ): array {
		$errors = [];

		$family = TR_Families::get( $family_id );
		if ( null === $family || ! TR_Families::is_camp( $family ) ) {
			return [ 'ok' => false, 'errors' => [ __( 'That camp family could not be found.', 'tangnest-robotics' ) ], 'amount' => null ];
		}

		$preview = self::preview_programme_amount( $family_id, $package_id );
		if ( null === $preview['amount'] ) {
			$errors[] = $preview['error'];
		}

		foreach ( [ 'start' => $start, 'end' => $end ] as $label => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$dt = DateTime::createFromFormat( 'Y-m-d', $value );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $value ) {
				$errors[] = 'start' === $label
					? __( 'Programme start date is not a valid date.', 'tangnest-robotics' )
					: __( 'Programme end date is not a valid date.', 'tangnest-robotics' );
			}
		}

		if ( '' !== $start && '' !== $end && $start > $end ) {
			$errors[] = __( 'Programme start date must be on or before the programme end date.', 'tangnest-robotics' );
		}

		if ( $billing_day < 1 || $billing_day > 28 ) {
			$errors[] = __( 'Billing day must be between 1 and 28.', 'tangnest-robotics' );
		}

		if ( ! empty( $errors ) ) {
			return [ 'ok' => false, 'errors' => $errors, 'amount' => null ];
		}

		$old_package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$new_package = TR_Programs::get( $package_id );

		$converted = TR_Families::convert_to_programme( $family_id, [
			'package_id'         => $package_id,
			'monthly_amount'     => $preview['amount'],
			'billing_day'        => $billing_day,
			'program_start_date' => '' !== $start ? $start : null,
			'program_end_date'   => '' !== $end ? $end : null,
		] );

		if ( ! $converted ) {
			TR_Logger::error( 'Move to programme failed', [ 'family_id' => $family_id, 'package_id' => $package_id ] );
			return [ 'ok' => false, 'errors' => [ __( 'The family could not be moved — nothing was changed.', 'tangnest-robotics' ) ], 'amount' => null ];
		}

		TR_Family_Events::record(
			$family_id,
			'moved_to_programme',
			sprintf(
				/* translators: 1: camp name, 2: programme package name, 3: monthly amount, 4: billing day */
				__( 'Moved from camp "%1$s" to programme "%2$s" — %3$s RWF a month, billing day %4$d', 'tangnest-robotics' ),
				$old_package->name ?? __( '(deleted camp)', 'tangnest-robotics' ),
				$new_package->name ?? '',
				number_format( (float) $preview['amount'], 0 ),
				$billing_day
			),
			TR_Families::camp_type(),
			TR_Families::billing_type(),
			$admin_id
		);

		TR_Logger::info( 'Camp family moved to programme', [
			'family_id'      => $family_id,
			'package_id'     => $package_id,
			'monthly_amount' => number_format( (float) $preview['amount'], 2, '.', '' ),
			'billing_day'    => $billing_day,
		] );

		return [ 'ok' => true, 'errors' => [], 'amount' => (float) $preview['amount'] ];
	}
}
