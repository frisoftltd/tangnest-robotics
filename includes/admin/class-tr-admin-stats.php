<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The numbers in the tiles of the staff screens (v0.20.0). Reads only.
 *
 * They are kept for five minutes, and forgotten as soon as a family, a child,
 * an invoice or a package is written, whoever writes it: staff, a payment
 * notice, the daily job or WP-CLI. That is why this class is loaded on every
 * request and not only in the admin.
 */
class TR_Admin_Stats {
	const PREFIX       = 'tr_admin_stats_';
	const TTL          = 5 * MINUTE_IN_SECONDS;
	const PROGRESS_TTL = 15 * MINUTE_IN_SECONDS; // The slow one: every lesson of every child.

	/** Something was written in this request. */
	private static bool $changed = false;

	public function __construct() {
		add_filter( 'query', [ __CLASS__, 'watch' ] );
		add_action( 'shutdown', [ __CLASS__, 'forget_if_changed' ], 0 ); // Before WordPress sends the page (priority 1), and after any COMMIT.
	}

	/** Every statement WordPress runs passes here. It is never changed. */
	public static function watch( $sql ) {
		if ( ! self::$changed && is_string( $sql ) && preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql )
			&& preg_match( '/\b(?:' . implode( '|', array_map( 'preg_quote', [ TR_DB::table_families(), TR_DB::table_students(), TR_DB::table_invoices(), TR_DB::table_programs() ] ) ) . ')\b/', $sql )
			&& ! preg_match( '/\bSET\s+(?:access|message)_token/i', $sql ) ) { // A parent who opens a link changes no number.
			self::$changed = true;
		}

		return $sql;
	}

	public static function forget_if_changed(): void {
		if ( self::$changed ) {
			self::forget();
		}
	}

	public static function forget(): void {
		foreach ( [ 'families', 'students', 'progress', 'online', 'camps', 'packages', 'all_months', 'analytics' ] as $name ) {
			delete_transient( self::PREFIX . $name );
		}
		self::$changed = false;
	}

	/** @return array The numbers, with 'at': the time they were counted. */
	private static function kept( string $name, int $ttl, callable $count ): array {
		$kept = self::$changed ? false : get_transient( self::PREFIX . $name );
		if ( is_array( $kept ) && isset( $kept['at'] ) && time() - (int) $kept['at'] < $ttl ) {
			return $kept;
		}

		$fresh = $count() + [ 'at' => time() ];
		if ( ! self::$changed ) {
			set_transient( self::PREFIX . $name, $fresh, $ttl );
		}

		return $fresh;
	}

	/** Programme families, and this month's programme invoices. Camps and Online have their own screens. */
	public static function families(): array {
		return self::kept( 'families', self::TTL, static function (): array {
			global $wpdb;

			$status = [];
			foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . TR_DB::table_families() . ' WHERE ' . TR_Families::type_clause() . ' GROUP BY status' ) as $row ) {
				$status[ $row->status ] = (int) $row->n;
			}

			$totals = [];
			$unpaid = 0;
			foreach ( (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM ' . TR_DB::table_invoices() . ' WHERE period = %s AND ' . TR_Families::family_id_in_type( 'family_id' ) . ' GROUP BY status',
				[ current_time( 'Y-m' ) ]
			) ) as $row ) {
				$totals[ $row->status ] = (float) $row->total;
				$unpaid                += in_array( $row->status, [ 'pending', 'overdue' ], true ) ? (int) $row->n : 0;
			}

			return [ 'status' => $status, 'unpaid' => $unpaid ] + TR_Invoices::totals_from_status_map( $totals );
		} );
	}

	/** The invoices of all online families, whatever their month. */
	public static function online(): array {
		return self::kept( 'online', self::TTL, static function (): array {
			global $wpdb;

			$totals = $count = [];
			foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM ' . TR_DB::table_invoices() . ' WHERE ' . TR_Families::family_id_in_type( 'family_id', TR_Families::online_type() ) . ' GROUP BY status' ) as $row ) {
				$totals[ $row->status ] = (float) $row->total;
				$count[ $row->status ]  = (int) $row->n;
			}

			return [ 'paid' => $count['paid'] ?? 0, 'unpaid' => ( $count['pending'] ?? 0 ) + ( $count['overdue'] ?? 0 ) ] + TR_Invoices::totals_from_status_map( $totals );
		} );
	}

	/** The camps of one tab of the Camps screen, or one of its camps ($package_id). */
	public static function camps( string $view, int $package_id = 0 ): array {
		$kept  = self::kept( 'camps', self::TTL, static fn(): array => [ 'views' => TR_Camps::numbers() ] );
		$camps = $kept['views'][ $view ] ?? [];
		if ( $package_id > 0 ) {
			$camps = array_intersect_key( $camps, [ $package_id => 1 ] );
		}

		$out    = [ 'camps' => count( $camps ), 'families' => 0, 'children' => 0, 'unpaid' => 0, 'at' => $kept['at'] ];
		$totals = [];
		foreach ( $camps as $camp ) {
			foreach ( [ 'families', 'children', 'unpaid' ] as $name ) {
				$out[ $name ] += $camp[ $name ];
			}
			foreach ( $camp['total'] as $status => $total ) {
				$totals[ $status ] = ( $totals[ $status ] ?? 0.0 ) + $total;
			}
		}

		return $out + TR_Invoices::totals_from_status_map( $totals );
	}

	/**
	 * The packages that are active: how many stand on each public form now, the
	 * families on them, and the one with the most families ('top', NULL without any).
	 */
	public static function packages(): array {
		return self::kept( 'packages', self::TTL, static function (): array {
			$families = TR_Programs::family_counts();
			$out      = [ 'active' => 0, 'online' => 0, 'camp' => 0, 'families' => 0, 'families_active' => 0, 'top' => null ];
			foreach ( TR_Programs::get_list( [ 'status' => 'active', 'orderby' => 'id', 'per_page' => 1000 ] ) as $package ) {
				$n = $families[ (int) $package->id ] ?? [ 'all' => 0, 'active' => 0 ];
				$out['active']++;
				$out['online']          += TR_Programs::qualifies_for_online( $package ) ? 1 : 0;
				$out['camp']            += TR_Programs::qualifies_for_registration( $package ) ? 1 : 0;
				$out['families']        += $n['all'];
				$out['families_active'] += $n['active'];
				if ( $n['all'] > ( $out['top']['families'] ?? 0 ) ) {
					$out['top'] = [ 'name' => (string) $package->name, 'families' => $n['all'], 'price' => TR_Programs::price_for_count( $package, 1 ) ];
				}
			}

			return $out;
		} );
	}

	/** The monthly summary of the Invoices screen, newest month first: programme families only. */
	public static function months(): array {
		return self::kept( 'all_months', self::TTL, static fn(): array => [ 'rows' => TR_Invoices_Table::monthly_breakdown() ] );
	}

	/** The month an invoice counts in on Analytics: see TR_Analytics_Page. Prepared. */
	private static function month_sql(): string {
		return '( CASE WHEN ' . TR_Families::type_clause( null, 'f.family_type' ) . ' THEN i.period ELSE LEFT( i.issued_at, 7 ) END )';
	}

	private static function is_month( string $month ): bool {
		return 1 === preg_match( '/^[1-9]\d{3}-(?:0[1-9]|1[0-2])$/', $month );
	}

	/**
	 * Everything the Analytics screen adds up, of all months and all three kinds
	 * of families, so that another choice of months asks the database nothing.
	 *
	 * @return array months: 'Y-m' => rows of type, status, method (paid only), n, total. families: 'Y-m' => families
	 *               with an invoice. added: 'Y-m' => new children. active: type => active children now. trials: see TR_Online_Trials::counts().
	 */
	public static function analytics(): array {
		return self::kept( 'analytics', self::TTL, static function (): array {
			global $wpdb;

			$out  = [ 'months' => [], 'families' => [], 'added' => [], 'active' => [], 'trials' => TR_Online_Trials::counts() ];
			$from = ' FROM ' . TR_DB::table_invoices() . ' i INNER JOIN ' . TR_DB::table_families() . ' f ON f.id = i.family_id';
			foreach ( (array) $wpdb->get_results( 'SELECT ' . self::month_sql() . " AS ym, f.family_type AS type, i.status, ( CASE WHEN i.status = 'paid' THEN COALESCE( i.payment_method, '' ) ELSE '' END ) AS method, COUNT(*) AS n, COALESCE( SUM( i.amount ), 0 ) AS total" . $from . ' GROUP BY ym, type, i.status, method' ) as $row ) {
				if ( self::is_month( (string) $row->ym ) ) {
					$out['months'][ $row->ym ][] = [ 'type' => (string) $row->type, 'status' => (string) $row->status, 'method' => (string) $row->method, 'n' => (int) $row->n, 'total' => (float) $row->total ];
				}
			}
			foreach ( (array) $wpdb->get_results( 'SELECT ' . self::month_sql() . ' AS ym, COUNT( DISTINCT i.family_id ) AS n' . $from . " WHERE i.status <> 'cancelled' GROUP BY ym" ) as $row ) {
				$out['families'][ $row->ym ] = (int) $row->n;
			}
			foreach ( (array) $wpdb->get_results( 'SELECT LEFT( created_at, 7 ) AS ym, COUNT(*) AS n FROM ' . TR_DB::table_students() . ' GROUP BY ym' ) as $row ) {
				$out['added'][ $row->ym ] = (int) $row->n;
			}
			foreach ( (array) $wpdb->get_results( 'SELECT f.family_type AS type, COUNT(*) AS n FROM ' . TR_DB::table_students() . ' s INNER JOIN ' . TR_DB::table_families() . " f ON f.id = s.family_id WHERE s.status = 'active' GROUP BY f.family_type" ) as $row ) {
				$out['active'][ $row->type ] = (int) $row->n;
			}

			return $out;
		} );
	}

	/** Families with an invoice in these months, each counted once. The one number that months cannot be added up for. */
	public static function families_invoiced( string $from, string $to ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT( DISTINCT i.family_id ) FROM ' . TR_DB::table_invoices() . ' i INNER JOIN ' . TR_DB::table_families() . " f ON f.id = i.family_id WHERE i.status <> 'cancelled' AND " . self::month_sql() . ' BETWEEN %s AND %s',
			[ $from, $to ]
		) );
	}

	/** All children, and the two packages with the most active children. */
	public static function students(): array {
		return self::kept( 'students', self::TTL, static function (): array {
			global $wpdb;

			$status = [];
			foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . TR_DB::table_students() . ' GROUP BY status' ) as $row ) {
				$status[ $row->status ] = (int) $row->n;
			}

			$packages = [];
			foreach ( (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT p.name, COUNT(*) AS children, COUNT(DISTINCT f.id) AS families FROM ' . TR_DB::table_students() . ' s'
				. ' INNER JOIN ' . TR_DB::table_families() . ' f ON f.id = s.family_id INNER JOIN ' . TR_DB::table_programs() . ' p ON p.id = f.package_id'
				. ' WHERE s.status = %s GROUP BY p.id, p.name ORDER BY children DESC, p.id ASC LIMIT 2',
				[ 'active' ]
			) ) as $row ) {
				$packages[] = [ 'name' => (string) $row->name, 'children' => (int) $row->children, 'families' => (int) $row->families ];
			}

			return [ 'status' => $status, 'packages' => $packages ];
		} );
	}

	/**
	 * The average part of the lessons that is done, over the active children who
	 * have their course in Tutor now. 'percent' is NULL when there is no such child.
	 */
	public static function progress(): array {
		return self::kept( 'progress', self::PROGRESS_TTL, static function (): array {
			global $wpdb;

			$courses = [];
			foreach ( TR_Online::tutor_available() ? (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT DISTINCT s.wp_user_id, p.tutor_course_id FROM ' . TR_DB::table_students() . ' s'
				. ' INNER JOIN ' . TR_DB::table_families() . ' f ON f.id = s.family_id INNER JOIN ' . TR_DB::table_programs() . ' p ON p.id = f.package_id'
				. " INNER JOIN {$wpdb->posts} e ON e.post_type = %s AND e.post_parent = p.tutor_course_id AND e.post_author = s.wp_user_id AND e.post_status = %s"
				. ' WHERE s.status = %s AND s.wp_user_id > 0',
				[ 'tutor_enrolled', 'completed', 'active' ]
			) ) : [] as $row ) {
				$courses[ (int) $row->tutor_course_id ][] = (int) $row->wp_user_id;
			}

			$parts = [];
			foreach ( $courses as $course_id => $children ) {
				foreach ( TR_Tutor_Progress::counts( $course_id, $children ) as $count ) {
					$parts[] = $count['done'] / $count['total'];
				}
			}

			return [ 'children' => count( $parts ), 'percent' => $parts ? (int) round( 100 * array_sum( $parts ) / count( $parts ) ) : null ];
		} );
	}
}
