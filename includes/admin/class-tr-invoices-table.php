<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Invoices list. Joins wp_users/wp_tr_families directly (with prepare())
 * for the same reason the Families/Students tables do — TR_Invoices stays
 * a thin wrapper over its own table only.
 */
class TR_Invoices_Table extends WP_List_Table {

	const PERIOD_FILTER_META_KEY     = 'tr_invoices_period_filter';
	const MONTHLY_COLLAPSED_META_KEY = 'tr_invoices_monthly_collapsed';

	private array $summary = [];
	private ?string $resolved_period = null;

	public function __construct() {
		parent::__construct( [
			'singular' => 'invoice',
			'plural'   => 'invoices',
			'ajax'     => false,
		] );
	}

	/**
	 * v0.11.1 — the period this request is scoped to. Resolved once and
	 * cached on the instance: prepare_items() (the actual filter),
	 * extra_tablenav() (which option the dropdown shows as selected) and
	 * the admin menu's page heading all need to agree on the exact same
	 * value, and each is called separately during one page render.
	 *
	 * - An explicit ?period= in the URL — including '' the "All periods"
	 *   option submits as — is the admin's choice from here on, saved to
	 *   user meta so it survives a later visit with no ?period= in the
	 *   URL at all (e.g. clicking "Invoices" fresh from the admin menu).
	 *   'all' is stored distinctly from an unset meta key so an explicit
	 *   "All periods" choice sticks too, rather than reverting to the
	 *   computed default below on every visit.
	 * - With nothing explicit in the URL, the last saved choice applies.
	 * - Never having chosen anything (no meta saved yet) defaults to the
	 *   current calendar month, falling back to the most recent period
	 *   that has any invoices if the current month doesn't yet.
	 */
	public function resolve_period_filter(): string {
		if ( null !== $this->resolved_period ) {
			return $this->resolved_period;
		}

		// v0.20.0: one family's invoices, of all periods unless one is chosen. The remembered period stays as it is.
		if ( self::family_filter() > 0 ) {
			$this->resolved_period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : '';
			return $this->resolved_period;
		}

		$user_id = get_current_user_id();

		if ( isset( $_GET['period'] ) ) {
			$requested = sanitize_text_field( wp_unslash( $_GET['period'] ) );
			update_user_meta( $user_id, self::PERIOD_FILTER_META_KEY, '' === $requested ? 'all' : $requested );
			$this->resolved_period = $requested;
			return $this->resolved_period;
		}

		$stored = get_user_meta( $user_id, self::PERIOD_FILTER_META_KEY, true );

		if ( '' === $stored ) {
			$this->resolved_period = self::default_period();
		} else {
			$this->resolved_period = 'all' === $stored ? '' : $stored;
		}

		return $this->resolved_period;
	}

	/** "Invoices" on a family's row (v0.20.0). 0: every family. */
	public static function family_filter(): int {
		return isset( $_GET['family_id'] ) && is_scalar( $_GET['family_id'] ) ? absint( $_GET['family_id'] ) : 0;
	}

	/**
	 * " — December 2026" worth of label for the admin heading, so a
	 * scoped figure is never read as all-time (v0.11.1 Task 1). Empty for
	 * "All periods" ('') or anything that isn't a clean Y-m, rather than
	 * guessing at a label for it.
	 */
	public static function period_heading_label( string $period ): string {
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			return '';
		}

		$timestamp = strtotime( $period . '-01' );

		return false !== $timestamp ? date_i18n( 'F Y', $timestamp ) : '';
	}

	/**
	 * The current calendar month, or — if nothing has been invoiced yet
	 * this month — the most recent period that has anything at all. A
	 * brand new install with zero invoices falls through to the current
	 * month anyway; there is nothing to fall back to.
	 */
	private static function default_period(): string {
		global $wpdb;
		$invoices_table = TR_DB::table_invoices();
		$current        = current_time( 'Y-m' );

		$has_current = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$invoices_table} WHERE period = %s AND " . TR_Families::family_id_in_type( 'family_id' ),
			[ $current ]
		) );
		if ( $has_current > 0 ) {
			return $current;
		}

		$most_recent = $wpdb->get_var( "SELECT period FROM {$invoices_table} WHERE " . TR_Families::family_id_in_type( 'family_id' ) . " ORDER BY period DESC LIMIT 1" );

		return $most_recent ? (string) $most_recent : $current;
	}

	public function get_columns(): array {
		return [
			'cb'             => '<input type="checkbox" />',
			'id'             => __( 'ID', 'tangnest-robotics' ),
			'family'         => __( 'Family', 'tangnest-robotics' ),
			'period'         => __( 'Period', 'tangnest-robotics' ),
			'amount'         => __( 'Amount', 'tangnest-robotics' ),
			'status'         => __( 'Status', 'tangnest-robotics' ),
			'due_date'       => __( 'Due Date', 'tangnest-robotics' ),
			'paid_at'        => __( 'Paid Date', 'tangnest-robotics' ),
			'payment_method' => __( 'Method', 'tangnest-robotics' ),
			'reminder'       => __( 'Reminders', 'tangnest-robotics' ),
		];
	}

	protected function get_primary_column_name(): string {
		return 'family';
	}

	protected function get_sortable_columns(): array {
		return [
			'id'       => [ 'id', false ],
			'period'   => [ 'period', false ],
			'amount'   => [ 'amount', false ],
			'due_date' => [ 'due_date', true ],
			'status'   => [ 'status', false ],
		];
	}

	protected function get_bulk_actions(): array {
		return [
			'mark_overdue' => __( 'Mark overdue', 'tangnest-robotics' ),
			'export_csv'   => __( 'Export to CSV', 'tangnest-robotics' ),
			'delete'       => __( 'Delete (cancelled only)', 'tangnest-robotics' ),
		];
	}

	public function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="invoice_ids[]" value="%d" />', (int) $item->id );
	}

	protected function get_views(): array {
		$current  = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$base_url = admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES );
		$family   = self::family_filter();
		if ( $family > 0 ) {
			$base_url = add_query_arg( 'family_id', $family, $base_url );
		}

		$labels = [
			''        => __( 'All', 'tangnest-robotics' ),
			'pending' => __( 'Pending', 'tangnest-robotics' ),
			'overdue' => __( 'Overdue', 'tangnest-robotics' ),
			'paid'    => __( 'Paid', 'tangnest-robotics' ),
			'waived'  => __( 'Waived', 'tangnest-robotics' ),
		];

		// v0.11.1: pending/overdue counted via TR_Invoices::
		// effective_status(), not the stored column — this is the tab
		// count half of the admin/CLI disagreement that helper exists to
		// close. Paid/waived are never reclassified, so they still use
		// the plain count.
		$pending_and_overdue = TR_Invoices::count_pending_and_overdue();

		$out = [];
		foreach ( $labels as $status_value => $label ) {
			if ( 'pending' === $status_value || 'overdue' === $status_value ) {
				$count = $pending_and_overdue[ $status_value ];
			} else {
				$count = TR_Invoices::count( '' === $status_value ? [] : [ 'status' => $status_value ] );
			}
			$url   = '' === $status_value ? $base_url : add_query_arg( 'status', $status_value, $base_url );
			$class = $current === $status_value ? ' class="current"' : '';
			$key   = '' === $status_value ? 'all' : $status_value;

			$out[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $class, esc_html( $label ), $count );
		}

		return $out;
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		global $wpdb;
		$periods  = $wpdb->get_col( 'SELECT DISTINCT period FROM ' . TR_DB::table_invoices() . ' WHERE ' . TR_Families::family_id_in_type( 'family_id' ) . ' ORDER BY period DESC' );
		$packages = TR_Programs::get_list( [ 'per_page' => 200 ] );

		// v0.11.1: the resolved period (current month by default, or
		// whatever the admin last chose — see resolve_period_filter()),
		// not a raw read of $_REQUEST — this dropdown must show the period
		// actually being filtered on, including on a fresh visit with no
		// ?period= in the URL at all.
		$selected_period  = $this->resolve_period_filter();
		$selected_package = isset( $_REQUEST['program_id'] ) ? absint( $_REQUEST['program_id'] ) : 0;
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="tr-filter-period"><?php esc_html_e( 'Filter by period', 'tangnest-robotics' ); ?></label>
			<select name="period" id="tr-filter-period">
				<option value=""><?php esc_html_e( 'All periods', 'tangnest-robotics' ); ?></option>
				<?php foreach ( $periods as $period ) : ?>
					<option value="<?php echo esc_attr( $period ); ?>" <?php selected( $selected_period, $period ); ?>><?php echo esc_html( $period ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="tr-filter-program"><?php esc_html_e( 'Filter by package', 'tangnest-robotics' ); ?></label>
			<select name="program_id" id="tr-filter-program">
				<option value="0"><?php esc_html_e( 'All packages', 'tangnest-robotics' ); ?></option>
				<?php foreach ( $packages as $package ) : ?>
					<option value="<?php echo esc_attr( $package->id ); ?>" <?php selected( $selected_package, (int) $package->id ); ?>><?php echo esc_html( $package->name ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'tangnest-robotics' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	public function prepare_items(): void {
		global $wpdb;

		$per_page     = 20;
		$current_page = $this->get_pagenum();

		$status  = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$period  = $this->resolve_period_filter();
		$package = isset( $_REQUEST['program_id'] ) ? absint( $_REQUEST['program_id'] ) : 0;
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';

		$orderby_map = [
			'id'       => 'i.id',
			'period'   => 'i.period',
			'amount'   => 'i.amount',
			'due_date' => 'i.due_date',
			'status'   => 'i.status',
		];
		$orderby_key = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : '';
		$orderby     = $orderby_map[ $orderby_key ] ?? 'i.due_date';
		$order       = isset( $_REQUEST['order'] ) && 'asc' === strtolower( wp_unslash( $_REQUEST['order'] ) ) ? 'ASC' : 'DESC';

		// v0.12.0: this screen is programme-only — camp invoices are
		// reported separately under Robotics → Camps and must never sit in
		// a monthly collection figure. The summary cards below reuse this
		// exact where clause, so they are scoped by the same rule.
		$where  = [ TR_Families::type_clause( null, 'f.family_type' ) ];
		$params = [];

		// v0.11.1: the Pending/Overdue tabs must filter on
		// TR_Invoices::effective_status(), not the stored column, or the
		// list would show different rows than its own tab counts above
		// just reported — SQL can't call that PHP method, so this must
		// stay the exact same rule ('pending' AND due_date in the past).
		if ( 'overdue' === $status ) {
			$where[]  = '( i.status = %s OR ( i.status = %s AND i.due_date < %s ) )';
			$params[] = 'overdue';
			$params[] = 'pending';
			$params[] = current_time( 'Y-m-d' );
		} elseif ( 'pending' === $status ) {
			$where[]  = '( i.status = %s AND i.due_date >= %s )';
			$params[] = 'pending';
			$params[] = current_time( 'Y-m-d' );
		} elseif ( in_array( $status, TR_Invoices::STATUSES, true ) ) {
			$where[]  = 'i.status = %s';
			$params[] = $status;
		}

		if ( '' !== $period ) {
			$where[]  = 'i.period = %s';
			$params[] = $period;
		}

		if ( $package > 0 ) {
			$families_table = TR_DB::table_families();
			$where[]        = "i.family_id IN ( SELECT id FROM {$families_table} WHERE package_id = %d )";
			$params[]       = $package;
		}

		if ( self::family_filter() > 0 ) {
			$where[]  = 'i.family_id = %d';
			$params[] = self::family_filter();
		}

		if ( '' !== $search ) {
			$where[]  = 'u.display_name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$where_sql = implode( ' AND ', $where );
		$from_sql  = self::from_sql();

		$total = (int) $wpdb->get_var( empty( $params ) ? "SELECT COUNT(*) {$from_sql} WHERE {$where_sql}" : $wpdb->prepare( "SELECT COUNT(*) {$from_sql} WHERE {$where_sql}", $params ) );

		$offset          = ( max( 1, $current_page ) - 1 ) * $per_page;
		$select_params   = $params;
		$select_params[] = $per_page;
		$select_params[] = $offset;

		$sql = "SELECT i.*, u.display_name AS parent_name
				{$from_sql}
				WHERE {$where_sql}
				ORDER BY {$orderby} {$order}
				LIMIT %d OFFSET %d";

		$this->items = $wpdb->get_results( $wpdb->prepare( $sql, $select_params ) );

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
		$this->set_pagination_args( [
			'total_items' => $total,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		] );

		$this->summary = self::compute_summary( $where_sql, $params );
	}

	private static function from_sql(): string {
		global $wpdb;
		$invoices_table = TR_DB::table_invoices();
		$families_table = TR_DB::table_families();

		return "FROM {$invoices_table} i
				LEFT JOIN {$families_table} f ON f.id = i.family_id
				LEFT JOIN {$wpdb->users} u ON u.ID = f.parent_user_id";
	}

	/**
	 * Aggregates over the exact same filtered WHERE clause as the list
	 * itself (minus pagination), so the summary bar always describes what
	 * the admin is currently looking at, not the whole table.
	 *
	 * Deliberately groups by the STORED i.status, unlike the view tabs and
	 * the badge (v0.11.1's effective_status()) — "Outstanding" is defined
	 * as pending + overdue combined (see totals_from_status_map() below),
	 * and that sum is identical regardless of which of the two a given
	 * row happens to be stored as. Reclassifying here would move rows
	 * between two buckets this method immediately adds back together, so
	 * there is nothing for effective_status() to fix at this level.
	 */
	public static function compute_summary( string $where_sql, array $params ): array {
		global $wpdb;

		// Must be i.status/i.amount, not bare column names — wp_tr_families
		// also has a "status" column, and a bare "status" in SELECT/GROUP BY
		// against this three-table join is an ambiguous column reference
		// that MySQL rejects outright. The query then silently returns no
		// rows, which is why every summary figure was showing zero.
		$sql  = 'SELECT i.status, COALESCE(SUM(i.amount), 0) AS total ' . self::from_sql() . " WHERE {$where_sql} GROUP BY i.status";
		$rows = $wpdb->get_results( empty( $params ) ? $sql : $wpdb->prepare( $sql, $params ) );

		$totals_by_status = [];
		foreach ( $rows as $row ) {
			$totals_by_status[ $row->status ] = (float) $row->total;
		}

		return self::totals_from_status_map( $totals_by_status );
	}

	/**
	 * Pure function, split out from compute_summary() so the maths can be
	 * unit-tested without a database, and shared as-is by
	 * monthly_breakdown() (v0.11.1) — one definition of these four
	 * figures, never a second copy that could drift. "Invoiced" is
	 * defined as exactly collected + outstanding — a strict identity, not
	 * a separate sum — so the two figures always reconcile regardless of
	 * filter. Cancelled and waived are both excluded from all four:
	 * neither is money the family still owes or that came in, so neither
	 * belongs here. (v0.4.0 included waived in "invoiced", which broke
	 * this identity whenever a waived invoice existed in the filtered
	 * set.) v0.11.1's "waived are included" rule for the monthly
	 * breakdown is about its separate Invoices COUNT column, not this
	 * dollar figure — see monthly_breakdown() below.
	 */
	public static function totals_from_status_map( array $totals_by_status ): array {
		return TR_Invoices::totals_from_status_map( $totals_by_status );
	}

	public function render_summary_bar(): void {
		$summary = $this->summary ?? self::totals_from_status_map( [] );
		?>
		<div class="tr-invoice-summary">
			<div class="tr-invoice-summary__item">
				<span class="tr-invoice-summary__label"><?php esc_html_e( 'Invoiced', 'tangnest-robotics' ); ?></span>
				<span class="tr-invoice-summary__value"><?php echo esc_html( number_format( $summary['invoiced'], 2 ) ); ?> RWF</span>
			</div>
			<div class="tr-invoice-summary__item">
				<span class="tr-invoice-summary__label"><?php esc_html_e( 'Collected', 'tangnest-robotics' ); ?></span>
				<span class="tr-invoice-summary__value tr-invoice-summary__value--good"><?php echo esc_html( number_format( $summary['collected'], 2 ) ); ?> RWF</span>
			</div>
			<div class="tr-invoice-summary__item">
				<span class="tr-invoice-summary__label"><?php esc_html_e( 'Outstanding', 'tangnest-robotics' ); ?></span>
				<span class="tr-invoice-summary__value tr-invoice-summary__value--bad"><?php echo esc_html( number_format( $summary['outstanding'], 2 ) ); ?> RWF</span>
			</div>
			<div class="tr-invoice-summary__item">
				<span class="tr-invoice-summary__label"><?php esc_html_e( 'Collection Rate', 'tangnest-robotics' ); ?></span>
				<span class="tr-invoice-summary__value"><?php echo esc_html( number_format( $summary['collection_rate'], 1 ) ); ?>%</span>
			</div>
		</div>
		<?php
	}

	/**
	 * Per-period rows for the Monthly summary table (v0.11.1 Task 2) —
	 * the last $limit periods that have any invoices, newest first, each
	 * using the exact same totals_from_status_map() maths as the scoped
	 * summary bar above, so a row and the cards agree exactly when that
	 * period is the one selected.
	 *
	 * The "Invoices" count is a separate rule from the four dollar/rate
	 * figures: cancelled rows are excluded from it — those are typically
	 * an immediate duplicate void (see the v0.11.0 October billing mess)
	 * and were never a real obligation for that period — while waived
	 * rows ARE counted, since a waived invoice genuinely existed and was
	 * only later forgiven, which is a different thing from one voided
	 * outright.
	 */
	public static function monthly_breakdown( int $limit = 12 ): array {
		global $wpdb;
		$invoices_table = TR_DB::table_invoices();

		$periods = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT period FROM {$invoices_table} WHERE " . TR_Families::family_id_in_type( 'family_id' ) . " ORDER BY period DESC LIMIT %d",
			[ $limit ]
		) );

		if ( empty( $periods ) ) {
			return [];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $periods ), '%s' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare(
			"SELECT period, status, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
			 FROM {$invoices_table}
			 WHERE period IN ( {$placeholders} ) AND " . TR_Families::family_id_in_type( 'family_id' ) . "
			 GROUP BY period, status",
			$periods
		) );

		$status_totals_by_period = array_fill_keys( $periods, [] );
		$invoice_count_by_period = array_fill_keys( $periods, 0 );

		foreach ( $rows as $row ) {
			$status_totals_by_period[ $row->period ][ $row->status ] = (float) $row->total;
			if ( 'cancelled' !== $row->status ) {
				$invoice_count_by_period[ $row->period ] += (int) $row->cnt;
			}
		}

		$breakdown = [];
		foreach ( $periods as $period ) {
			$breakdown[] = array_merge(
				[ 'period' => $period, 'invoice_count' => $invoice_count_by_period[ $period ] ],
				self::totals_from_status_map( $status_totals_by_period[ $period ] )
			);
		}

		return $breakdown;
	}

	/**
	 * The Total row across every period monthly_breakdown() returned.
	 * Counts and dollar figures add directly; the rate is recomputed from
	 * the summed collected/invoiced, never averaged across periods — an
	 * average of five monthly rates is exactly the "meaningless figure"
	 * this whole feature exists to get away from.
	 */
	public static function monthly_breakdown_total( array $breakdown ): array {
		$total = [ 'invoice_count' => 0, 'invoiced' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0 ];

		foreach ( $breakdown as $row ) {
			$total['invoice_count'] += $row['invoice_count'];
			$total['invoiced']      += $row['invoiced'];
			$total['collected']     += $row['collected'];
			$total['outstanding']   += $row['outstanding'];
		}

		$total['collection_rate'] = $total['invoiced'] > 0
			? round( ( $total['collected'] / $total['invoiced'] ) * 100, 1 )
			: 0.0;

		return $total;
	}

	/**
	 * Whether the current admin has collapsed the monthly summary — user
	 * meta, not a site option, so one admin working through a month's
	 * chasing can hide it without affecting anyone else's screen. Unset
	 * (never toggled) reads as expanded: this is new, so it should be
	 * seen at least once before anyone decides to hide it.
	 */
	public static function monthly_summary_collapsed(): bool {
		return (bool) get_user_meta( get_current_user_id(), self::MONTHLY_COLLAPSED_META_KEY, true );
	}

	/**
	 * The toggle link is a plain nonced GET round-trip, like every other
	 * interactive control on this screen (row actions, bulk actions,
	 * filters) — this plugin's admin has no enqueued JS to do this any
	 * other way, and a full page reload is also the simplest possible
	 * proof that the collapsed state actually persisted, not just a CSS
	 * class that would reset on the next real page load.
	 */
	public static function maybe_handle_monthly_toggle(): void {
		if ( ! isset( $_GET['tr_toggle_monthly'] ) || TR_Admin_Menu::PAGE_INVOICES !== ( $_GET['page'] ?? '' ) ) {
			return;
		}

		check_admin_referer( 'tr_toggle_monthly_summary' );

		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$user_id   = get_current_user_id();
		$collapsed = self::monthly_summary_collapsed();
		update_user_meta( $user_id, self::MONTHLY_COLLAPSED_META_KEY, $collapsed ? '' : '1' );

		wp_safe_redirect( remove_query_arg( [ 'tr_toggle_monthly', '_wpnonce' ], $_SERVER['REQUEST_URI'] ?? '' ) );
		exit;
	}

	public function render_monthly_breakdown(): void {
		$breakdown       = self::monthly_breakdown();
		$collapsed       = self::monthly_summary_collapsed();
		$selected_period = $this->resolve_period_filter();
		$current_url     = $_SERVER['REQUEST_URI'] ?? '';

		$toggle_url = wp_nonce_url( add_query_arg( 'tr_toggle_monthly', '1', $current_url ), 'tr_toggle_monthly_summary' );
		?>
		<div class="tr-monthly-summary">
			<h2 class="tr-monthly-summary__heading">
				<a href="<?php echo esc_url( $toggle_url ); ?>" class="tr-monthly-summary__toggle">
					<span class="tr-monthly-summary__arrow"><?php echo $collapsed ? '&#9656;' : '&#9662;'; ?></span>
					<?php esc_html_e( 'Monthly summary', 'tangnest-robotics' ); ?>
				</a>
			</h2>
			<?php if ( ! $collapsed ) : ?>
				<?php if ( empty( $breakdown ) ) : ?>
					<p><?php esc_html_e( 'No invoices yet.', 'tangnest-robotics' ); ?></p>
				<?php else : ?>
					<?php $total = self::monthly_breakdown_total( $breakdown ); ?>
					<table class="widefat tr-monthly-summary__table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Period', 'tangnest-robotics' ); ?></th>
								<th class="tr-num"><?php esc_html_e( 'Invoices', 'tangnest-robotics' ); ?></th>
								<th class="tr-num"><?php esc_html_e( 'Invoiced', 'tangnest-robotics' ); ?></th>
								<th class="tr-num"><?php esc_html_e( 'Collected', 'tangnest-robotics' ); ?></th>
								<th class="tr-num"><?php esc_html_e( 'Outstanding', 'tangnest-robotics' ); ?></th>
								<th class="tr-num"><?php esc_html_e( 'Rate', 'tangnest-robotics' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $breakdown as $row ) : ?>
								<?php
								$row_url    = add_query_arg( 'period', $row['period'], remove_query_arg( 'paged', $current_url ) );
								$is_current = $row['period'] === $selected_period;
								?>
								<tr<?php echo $is_current ? ' class="tr-monthly-summary__row--current"' : ''; ?>>
									<td><a href="<?php echo esc_url( $row_url ); ?>"><?php echo esc_html( $row['period'] ); ?></a></td>
									<td class="tr-num"><?php echo esc_html( number_format( $row['invoice_count'] ) ); ?></td>
									<td class="tr-num"><?php echo esc_html( number_format( $row['invoiced'], 0 ) ); ?></td>
									<td class="tr-num"><?php echo esc_html( number_format( $row['collected'], 0 ) ); ?></td>
									<td class="tr-num"><?php echo esc_html( number_format( $row['outstanding'], 0 ) ); ?></td>
									<td class="tr-num"><?php echo esc_html( number_format( $row['collection_rate'], 1 ) ); ?>%</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot>
							<tr class="tr-monthly-summary__total">
								<td><?php esc_html_e( 'Total', 'tangnest-robotics' ); ?></td>
								<td class="tr-num"><?php echo esc_html( number_format( $total['invoice_count'] ) ); ?></td>
								<td class="tr-num"><?php echo esc_html( number_format( $total['invoiced'], 0 ) ); ?></td>
								<td class="tr-num"><?php echo esc_html( number_format( $total['collected'], 0 ) ); ?></td>
								<td class="tr-num"><?php echo esc_html( number_format( $total['outstanding'], 0 ) ); ?></td>
								<td class="tr-num"><?php echo esc_html( number_format( $total['collection_rate'], 1 ) ); ?>%</td>
							</tr>
						</tfoot>
					</table>
					<p class="description tr-monthly-summary__note">
						<?php
						printf(
							/* translators: %s: link to the Camps screen */
							esc_html__( 'Camp revenue is shown separately under %s.', 'tangnest-robotics' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_CAMPS ) ) . '">' . esc_html__( 'Robotics → Camps', 'tangnest-robotics' ) . '</a>'
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'id':
				return '#' . esc_html( $item->id );
			case 'period':
				$range = TR_Invoices::period_range_short( $item );
				return esc_html( $item->period ) . ( '' !== $range ? '<br><span class="tr-invoice-meta">' . esc_html( $range ) . '</span>' : '' );
			case 'amount':
				return $this->format_amount( $item );
			case 'due_date':
				return esc_html( $item->due_date );
			case 'paid_at':
				return $item->paid_at ? esc_html( substr( $item->paid_at, 0, 10 ) ) : '&#8212;';
			case 'payment_method':
				return $this->format_payment_method( $item );
			default:
				return '';
		}
	}

	/**
	 * An edited invoice (v0.10.0 Task 6) shows both figures — the original
	 * struck through, the new one plain — and the required reason on
	 * hover, so a row that reads 40,000 when the family rate is 65,000
	 * explains itself without the admin having to go looking for why.
	 */
	private function format_amount( object $item ): string {
		$current = esc_html( number_format( (float) $item->amount, 2 ) . ' ' . $item->currency );

		if ( empty( $item->original_amount ) ) {
			return $current;
		}

		$original = esc_html( number_format( (float) $item->original_amount, 2 ) . ' ' . $item->currency );
		$reason   = esc_attr( $item->amount_edit_reason ?? '' );

		return sprintf(
			'<span class="tr-invoice-amount-edited" title="%s"><del>%s</del><br>%s</span>',
			$reason,
			$original,
			$current
		);
	}

	/**
	 * "irembopay" is stored as the payment_method value (see
	 * TR_Payment::mark_paid_and_advance()) but must render with its proper
	 * brand capitalisation, not the generic ucfirst(str_replace()) used for
	 * cash/bank/mobile_money — "Irembopay" reads as a typo, not a brand.
	 */
	private function format_payment_method( object $item ): string {
		if ( 'irembopay' === $item->payment_method ) {
			$label = esc_html__( 'IremboPay', 'tangnest-robotics' );
			if ( ! empty( $item->payment_reference ) ) {
				$label .= '<br><span class="tr-invoice-meta">' . esc_html( $item->payment_reference ) . '</span>';
			}
			return $label;
		}

		if ( ! empty( $item->irembopay_invoice_number ) ) {
			return '&#8212;<br><span class="tr-invoice-meta">' . esc_html( $item->irembopay_invoice_number ) . '</span>';
		}

		return $item->payment_method ? esc_html( ucfirst( str_replace( '_', ' ', $item->payment_method ) ) ) : '&#8212;';
	}

	public function column_status( $item ): string {
		// v0.11.1: the badge, like the tabs above and the list's own
		// WHERE clause, reads TR_Invoices::effective_status() — never the
		// stored column directly.
		$status = TR_Invoices::effective_status( $item );

		return sprintf(
			'<span class="tr-badge tr-badge--%s">%s</span>',
			esc_attr( $status ),
			esc_html( ucfirst( $status ) )
		);
	}

	public function column_family( $item ): string {
		$name = $item->parent_name ?? __( '(no user)', 'tangnest-robotics' );
		$url  = add_query_arg(
			[ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $item->family_id ],
			admin_url( 'admin.php' )
		);

		return sprintf( '<a href="%s">%s</a>%s', esc_url( $url ), esc_html( $name ), $this->render_actions_html( $this->row_actions_for( $item ) ) );
	}

	public function column_reminder( $item ): string {
		if ( empty( $item->reminder_count ) ) {
			return esc_html__( 'None sent', 'tangnest-robotics' );
		}

		$days_ago = $item->last_reminder_sent ? (int) floor( ( current_time( 'timestamp' ) - strtotime( $item->last_reminder_sent ) ) / DAY_IN_SECONDS ) : 0;

		if ( $days_ago <= 0 ) {
			return esc_html( sprintf(
				/* translators: %d: number of reminders sent */
				__( '%d sent, last today', 'tangnest-robotics' ),
				(int) $item->reminder_count
			) );
		}

		return esc_html( sprintf(
			/* translators: 1: number of reminders sent, 2: days since the last one */
			_n( '%1$d sent, last %2$d day ago', '%1$d sent, last %2$d days ago', $days_ago, 'tangnest-robotics' ),
			(int) $item->reminder_count,
			$days_ago
		) );
	}

	/**
	 * Builds the row-actions markup by hand instead of WP core's
	 * row_actions() helper — that helper always joins actions with a
	 * literal " | ", and there is no clean way to strip that via CSS alone
	 * without also hiding the links. This gives every action its own
	 * .tr-row-action--{key} class for the pill styling and per-action
	 * (e.g. destructive) targeting in admin.css.
	 */
	private function render_actions_html( array $actions ): string {
		$items = '';
		foreach ( $actions as $key => $html ) {
			$items .= '<span class="tr-row-action tr-row-action--' . esc_attr( $key ) . '">' . $html . '</span>';
		}

		return '<div class="row-actions tr-row-actions">' . $items . '</div>';
	}

	private function row_actions_for( object $item ): array {
		$actions      = [];
		$nonce_action = 'tr_invoice_row_action_' . $item->id;

		if ( in_array( $item->status, [ 'pending', 'overdue' ], true ) ) {
			$actions['record_payment'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'record_payment', 'id' => $item->id ], admin_url( 'admin.php' ) ) ),
				esc_html__( 'Record payment', 'tangnest-robotics' )
			);

			if ( TR_Payment::can_check( $item ) ) {
				$actions['check_irembopay'] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( wp_nonce_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => 'check_irembopay', 'id' => $item->id ], admin_url( 'admin.php' ) ), $nonce_action ) ),
					esc_html__( 'Check with IremboPay', 'tangnest-robotics' )
				);
			}

			$actions['send_reminder_email'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => 'send_reminder_email', 'id' => $item->id ], admin_url( 'admin.php' ) ), $nonce_action ) ),
				esc_html__( 'Send reminder (Email)', 'tangnest-robotics' )
			);

			$whatsapp_url = wp_nonce_url(
				add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => 'send_reminder_whatsapp', 'id' => $item->id ], admin_url( 'admin.php' ) ),
				$nonce_action
			);
			// New tab: this link hits our own handler first (so the send is
			// logged and reminder state recorded), which then issues the raw
			// header() redirect to web.whatsapp.com — target="_blank" just
			// means that final landing happens in a new tab instead of
			// carrying the admin away from the list.
			$actions['send_reminder_whatsapp'] = sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( $whatsapp_url ),
				esc_html__( 'Send reminder (WhatsApp)', 'tangnest-robotics' )
			);

			$actions['edit_amount'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'edit_amount', 'id' => $item->id ], admin_url( 'admin.php' ) ) ),
				esc_html__( 'Edit amount', 'tangnest-robotics' )
			);

			$actions['waive'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'waive', 'id' => $item->id ], admin_url( 'admin.php' ) ) ),
				esc_html__( 'Waive', 'tangnest-robotics' )
			);

			$actions['cancel'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => 'cancel', 'id' => $item->id ], admin_url( 'admin.php' ) ), $nonce_action ) ),
				esc_js( __( 'Cancel this invoice?', 'tangnest-robotics' ) ),
				esc_html__( 'Cancel', 'tangnest-robotics' )
			);
		}

		$actions['view_family'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $item->family_id ], admin_url( 'admin.php' ) ) ),
			esc_html__( 'View family', 'tangnest-robotics' )
		);

		// Only ever offered on an already-cancelled invoice — paid invoices
		// are the financial record and must never be deletable from here,
		// and the handler re-checks status regardless of what was rendered.
		if ( 'cancelled' === $item->status ) {
			$actions['delete'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( wp_nonce_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => 'delete', 'id' => $item->id ], admin_url( 'admin.php' ) ), $nonce_action ) ),
				esc_js( sprintf(
					/* translators: %d: invoice ID */
					__( 'Permanently delete invoice #%d? This cannot be undone.', 'tangnest-robotics' ),
					$item->id
				) ),
				esc_html__( 'Delete', 'tangnest-robotics' )
			);
		}

		return $actions;
	}

	public function no_items(): void {
		esc_html_e( 'No invoices yet.', 'tangnest-robotics' );
	}
}
