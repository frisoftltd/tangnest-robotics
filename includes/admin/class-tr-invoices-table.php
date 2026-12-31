<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Invoices list. Joins wp_users/wp_tr_families directly (with prepare())
 * for the same reason the Families/Students tables do — TR_Invoices stays
 * a thin wrapper over its own table only.
 *
 * v0.20.2: in the look of the design. Every action is still there: the
 * reminders in their own column, the less used ones under "More...".
 */
class TR_Invoices_Table extends TR_Admin_Table {

	const PERIOD_FILTER_META_KEY     = 'tr_invoices_period_filter';
	const MONTHLY_COLLAPSED_META_KEY = 'tr_invoices_monthly_collapsed';

	private array $summary = [];

	/** The active children of the families on this page, by family id. */
	private array $children = [];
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
			'family'         => __( 'Parent / Family', 'tangnest-robotics' ),
			'period'         => __( 'Billing Period', 'tangnest-robotics' ),
			'amount'         => __( 'Amount', 'tangnest-robotics' ),
			'status'         => __( 'Payment Status', 'tangnest-robotics' ),
			'due_date'       => __( 'Due Date', 'tangnest-robotics' ),
			'paid_at'        => __( 'Paid Date', 'tangnest-robotics' ),
			'payment_method' => __( 'Payment Method', 'tangnest-robotics' ),
			'reminder'       => __( 'Reminders', 'tangnest-robotics' ),
			'actions'        => __( 'Actions', 'tangnest-robotics' ),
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

	/** What the list, its tabs and the numbers above it are limited to. $all: also the tab and the search. @return array{0:string, 1:array} SQL and its values. */
	private function where( bool $all ): array {
		global $wpdb;

		// v0.12.0: this screen is programme-only — camp invoices are
		// reported separately under Robotics → Camps and must never sit in
		// a monthly collection figure. The numbers above the list reuse this
		// exact where clause, so they are scoped by the same rule.
		$where   = [ TR_Families::type_clause( null, 'f.family_type' ) ];
		$params  = [];
		$period  = $this->resolve_period_filter();
		$package = self::package_id();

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

		if ( ! $all ) {
			return [ implode( ' AND ', $where ), $params ];
		}

		// v0.11.1: the Pending/Overdue tabs must filter on
		// TR_Invoices::effective_status(), not the stored column, or the
		// list would show different rows than its own tab counts
		// just reported — SQL can't call that PHP method, so this must
		// stay the exact same rule ('pending' AND due_date in the past).
		$status = self::status();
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

		$search = self::asked( 's' );
		if ( '' !== $search ) {
			$where[]  = 'u.display_name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		return [ implode( ' AND ', $where ), $params ];
	}

	private static function status(): string {
		return sanitize_key( self::asked( 'status' ) );
	}

	private static function package_id(): int {
		return absint( self::asked( 'program_id' ) );
	}

	/** The filter and the search stay in the tab. */
	public function keep_view(): void {
		if ( in_array( self::status(), TR_Invoices::STATUSES, true ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( self::status() ) . '">';
		}
	}

	/**
	 * v0.20.2: the number of a tab is the number of rows it shows, for the
	 * chosen month, package and family (before: of all months). A pending
	 * invoice after its due date counts as overdue, by the rule of
	 * TR_Invoices::effective_status().
	 */
	protected function get_views(): array {
		global $wpdb;

		[ $where_sql, $params ] = $this->where( false );

		$count = [];
		$total = 0;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT IF( i.status = 'pending' AND i.due_date < %s, 'overdue', i.status ) AS state, COUNT(*) AS n " . self::from_sql() . " WHERE {$where_sql} GROUP BY state",
			array_merge( [ current_time( 'Y-m-d' ) ], $params )
		) ) as $row ) {
			$count[ $row->state ] = (int) $row->n;
			$total               += (int) $row->n;
		}

		$base = [ 'page' => TR_Admin_Menu::PAGE_INVOICES ]
			+ ( self::family_filter() > 0 ? [ 'family_id' => self::family_filter() ] + ( '' !== $this->resolve_period_filter() ? [ 'period' => $this->resolve_period_filter() ] : [] ) : [] )
			+ ( self::package_id() > 0 ? [ 'program_id' => self::package_id() ] : [] );

		$out = [];
		foreach ( [
			''          => __( 'All Invoices', 'tangnest-robotics' ),
			'pending'   => __( 'Pending', 'tangnest-robotics' ),
			'overdue'   => __( 'Overdue', 'tangnest-robotics' ),
			'paid'      => __( 'Paid', 'tangnest-robotics' ),
			'waived'    => __( 'Waived', 'tangnest-robotics' ),
			'cancelled' => __( 'Cancelled', 'tangnest-robotics' ),
		] as $status => $label ) {
			$out[ $status ?: 'all' ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( $base + ( '' !== $status ? [ 'status' => $status ] : [] ), admin_url( 'admin.php' ) ) ),
				self::status() === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				'' === $status ? $total : ( $count[ $status ] ?? 0 )
			);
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
		$selected_package = self::package_id();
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

		[ $where_sql, $params ] = $this->where( true );
		$from_sql = self::from_sql();

		$total = (int) $wpdb->get_var( empty( $params ) ? "SELECT COUNT(*) {$from_sql} WHERE {$where_sql}" : $wpdb->prepare( "SELECT COUNT(*) {$from_sql} WHERE {$where_sql}", $params ) );

		$offset          = ( max( 1, $current_page ) - 1 ) * $per_page;
		$select_params   = $params;
		$select_params[] = $per_page;
		$select_params[] = $offset;

		$sql = "SELECT i.*, f.parent_user_id, u.display_name
				{$from_sql}
				WHERE {$where_sql}
				ORDER BY {$orderby} {$order}
				LIMIT %d OFFSET %d";

		$this->items    = $wpdb->get_results( $wpdb->prepare( $sql, $select_params ) );
		$this->children = [];
		$in             = implode( ', ', array_unique( array_map( static fn( $item ) => (int) $item->family_id, (array) $this->items ) ) ); // Whole numbers.
		foreach ( '' === $in ? [] : (array) $wpdb->get_results( 'SELECT * FROM ' . TR_DB::table_students() . " WHERE status = 'active' AND family_id IN ({$in}) ORDER BY id ASC" ) as $child ) {
			$this->children[ (int) $child->family_id ][] = $child;
		}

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
		$sql  = 'SELECT i.status, COUNT(*) AS n, COALESCE(SUM(i.amount), 0) AS total ' . self::from_sql() . " WHERE {$where_sql} GROUP BY i.status";
		$rows = $wpdb->get_results( empty( $params ) ? $sql : $wpdb->prepare( $sql, $params ) );

		$totals_by_status = [];
		$n                = [];
		foreach ( $rows as $row ) {
			$totals_by_status[ $row->status ] = (float) $row->total;
			$n[ $row->status ]                = (int) $row->n;
		}

		$unpaid = ( $n['pending'] ?? 0 ) + ( $n['overdue'] ?? 0 );

		return self::totals_from_status_map( $totals_by_status ) + [ 'count' => $unpaid + ( $n['paid'] ?? 0 ), 'unpaid' => $unpaid ];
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

	/**
	 * The first three follow the list below (month, package, tab, search), as
	 * the bar above it always did; the last is this month's, whatever is chosen.
	 */
	public function tiles(): array {
		$now   = $this->summary + [ 'count' => 0, 'unpaid' => 0 ] + self::totals_from_status_map( [] );
		$kept  = TR_Admin_Stats::months();
		$month = [ 'invoiced' => 0.0, 'invoice_count' => 0 ];
		foreach ( $kept['rows'] as $row ) {
			$month = current_time( 'Y-m' ) === $row['period'] ? $row : $month;
		}

		return [
			/* translators: %d: number of invoices */
			[ 'blue', 'invoices', __( 'Total Invoiced', 'tangnest-robotics' ), number_format( $now['invoiced'] ) . ' RWF', sprintf( _n( '%d invoice', '%d invoices', $now['count'], 'tangnest-robotics' ), $now['count'] ), time() ],
			/* translators: %s: percentage */
			[ 'turquoise', 'paid', __( 'Collected', 'tangnest-robotics' ), number_format( $now['collected'] ) . ' RWF', sprintf( __( '%s%% collection rate', 'tangnest-robotics' ), number_format( $now['collection_rate'], 1 ) ), time() ],
			/* translators: %d: number of invoices */
			[ 'orange', 'clock', __( 'Outstanding', 'tangnest-robotics' ), number_format( $now['outstanding'] ) . ' RWF', sprintf( _n( '%d unpaid invoice', '%d unpaid invoices', $now['unpaid'], 'tangnest-robotics' ), $now['unpaid'] ), time() ],
			/* translators: %s: month and year, e.g. Dec 2026 */
			[ 'purple', 'calendar', sprintf( __( 'This Month (%s)', 'tangnest-robotics' ), date_i18n( 'M Y', current_time( 'timestamp' ) ) ), number_format( $month['invoiced'] ) . ' RWF', sprintf( _n( '%d invoice issued', '%d invoices issued', $month['invoice_count'], 'tangnest-robotics' ), $month['invoice_count'] ), $kept['at'] ],
		];
	}

	/** The box next to the tiles: the three newest months. The table with twelve opens below it. */
	public function render_mini_summary(): void {
		$kept = TR_Admin_Stats::months();
		?>
		<section class="tr-admin__tile tr-mini">
			<div>
				<h2><?php esc_html_e( 'Monthly Summary', 'tangnest-robotics' ); ?> <small><?php /* translators: %s: time, e.g. 14:05 */ echo esc_html( sprintf( __( 'RWF, updated %s', 'tangnest-robotics' ), wp_date( 'H:i', (int) $kept['at'] ) ) ); ?></small></h2>
				<?php if ( empty( $kept['rows'] ) ) : ?>
					<p><?php esc_html_e( 'No invoices yet.', 'tangnest-robotics' ); ?></p>
				<?php else : ?>
					<table>
						<thead><tr><th><?php esc_html_e( 'Period', 'tangnest-robotics' ); ?></th><th><?php esc_html_e( 'Invoices', 'tangnest-robotics' ); ?></th><th><?php esc_html_e( 'Invoiced', 'tangnest-robotics' ); ?></th><th><?php esc_html_e( 'Collected', 'tangnest-robotics' ); ?></th><th><?php esc_html_e( 'Outstanding', 'tangnest-robotics' ); ?></th><th><?php esc_html_e( 'Rate', 'tangnest-robotics' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( array_slice( $kept['rows'], 0, 3 ) as $row ) : ?>
								<tr>
									<td><?php echo $this->month_link( $row['period'] ); // Escaped where it is built. ?></td>
									<td><?php echo esc_html( number_format( $row['invoice_count'] ) ); ?></td>
									<td><?php echo esc_html( number_format( $row['invoiced'] ) ); ?></td>
									<td><?php echo esc_html( number_format( $row['collected'] ) ); ?></td>
									<td><?php echo esc_html( number_format( $row['outstanding'] ) ); ?></td>
									<td><?php echo esc_html( number_format( $row['collection_rate'], 1 ) ); ?>%</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<a class="tr-link" href="<?php echo esc_url( self::toggle_url() ); ?>"><?php echo esc_html( self::monthly_summary_collapsed() ? __( 'Show more months, with totals', 'tangnest-robotics' ) : __( 'Hide the longer list', 'tangnest-robotics' ) ); ?></a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/** This address without what belongs to one look only: a page number, an old message. */
	private static function here(): string {
		return remove_query_arg( [ 'paged', 'tr_notice', 'deleted', 'skipped' ], $_SERVER['REQUEST_URI'] ?? '' );
	}

	private function month_link( string $period ): string {
		return '<a href="' . esc_url( add_query_arg( 'period', $period, self::here() ) ) . '"' . ( $period === $this->resolve_period_filter() ? ' aria-current="true"' : '' ) . '>' . esc_html( $period ) . '</a>';
	}

	private static function toggle_url(): string {
		return wp_nonce_url( add_query_arg( 'tr_toggle_monthly', '1', self::here() ), 'tr_toggle_monthly_summary' );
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
	 * Whether the table with all twelve months is closed — user meta, not a
	 * site option, so one admin can open it without affecting anyone else's
	 * screen. v0.20.2: closed until somebody opens it ('0'), because the
	 * newest three months always stand next to the tiles.
	 */
	public static function monthly_summary_collapsed(): bool {
		return '0' !== (string) get_user_meta( get_current_user_id(), self::MONTHLY_COLLAPSED_META_KEY, true );
	}

	/**
	 * The toggle link is a plain nonced GET round-trip, like every other
	 * interactive control on this screen (row actions, bulk actions,
	 * filters): it works without JavaScript, and the choice is kept.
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
		update_user_meta( $user_id, self::MONTHLY_COLLAPSED_META_KEY, $collapsed ? '0' : '1' );

		wp_safe_redirect( remove_query_arg( [ 'tr_toggle_monthly', '_wpnonce' ], $_SERVER['REQUEST_URI'] ?? '' ) );
		exit;
	}

	public function render_monthly_breakdown(): void {
		$breakdown = TR_Admin_Stats::months()['rows'];
		if ( self::monthly_summary_collapsed() || empty( $breakdown ) ) {
			return;
		}

		$selected_period = $this->resolve_period_filter();
		$total           = self::monthly_breakdown_total( $breakdown );
		?>
		<section class="tr-box tr-monthly-summary">
			<h2><?php esc_html_e( 'Monthly summary (RWF)', 'tangnest-robotics' ); ?></h2>
			<table class="tr-monthly-summary__table">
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
						<tr<?php echo $row['period'] === $selected_period ? ' class="tr-monthly-summary__row--current"' : ''; ?>>
							<td><?php echo $this->month_link( $row['period'] ); // Escaped where it is built. ?></td>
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
		</section>
		<?php
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'id':
				return '#' . esc_html( $item->id );
			case 'period':
				$range = TR_Invoices::period_range_short( $item );
				return esc_html( $item->period ) . ( '' !== $range ? self::line( $range ) : '' );
			case 'amount':
				return $this->format_amount( $item );
			case 'due_date':
				return esc_html( $item->due_date );
			case 'paid_at':
				return $item->paid_at ? esc_html( substr( $item->paid_at, 0, 10 ) ) : '—';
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
		$current = self::sum( $item, 'amount' );

		if ( empty( $item->original_amount ) ) {
			return $current;
		}

		$original = self::sum( $item, 'original_amount' );
		$reason   = esc_attr( $item->amount_edit_reason ?? '' );

		return sprintf(
			'<span class="tr-invoice-amount-edited" title="%s"><del>%s</del><br>%s</span>',
			$reason,
			$original,
			$current
		);
	}

	/** Escaped. Whole amounts without decimals. */
	private static function sum( object $item, string $column ): string {
		$amount = (float) $item->$column;

		return '<span class="tr-nowrap">' . esc_html( number_format( $amount, floor( $amount ) === $amount ? 0 : 2 ) . ' ' . $item->currency ) . '</span>';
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
				$label .= self::line( $item->payment_reference );
			}
			return $label;
		}

		if ( ! empty( $item->irembopay_invoice_number ) ) {
			return '—' . self::line( $item->irembopay_invoice_number );
		}

		return $item->payment_method ? esc_html( ucfirst( str_replace( '_', ' ', $item->payment_method ) ) ) : '—';
	}

	/** The pill, by TR_Invoices::effective_status(). Where there is little room the paid date and the method stand under it. */
	public function column_status( $item ): string {
		$paid = $item->paid_at ? substr( $item->paid_at, 0, 10 ) : '';

		return self::invoice_pill( $item ) . '<span class="tr-narrow">'
			/* translators: %s: date */
			. ( '' !== $paid ? self::line( sprintf( __( 'Paid %s', 'tangnest-robotics' ), $paid ) ) : '' )
			. ( $item->payment_method || ! empty( $item->irembopay_invoice_number ) ? '<span class="tr-line">' . $this->format_payment_method( $item ) . '</span>' : '' ) . '</span>';
	}

	public function column_family( $item ): string {
		$url = add_query_arg(
			[ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $item->family_id ],
			admin_url( 'admin.php' )
		);

		return '<a class="tr-strong" href="' . esc_url( $url ) . '">' . esc_html( self::parent_name( $item ) ) . '</a>' . self::kids( $this->children[ (int) $item->family_id ] ?? [] );
	}

	/** What was sent, and the two reminders for an invoice that is not paid. */
	public function column_reminder( $item ): string {
		$all = $this->row_actions_for( $item );
		$out = '';
		if ( isset( $all['send_reminder_email'] ) ) {
			$out = '<div class="tr-row-actions">'
				. self::action( 'send_reminder_email', $all['send_reminder_email'], 'mail', __( 'Email', 'tangnest-robotics' ) )
				. self::action( 'send_reminder_whatsapp', $all['send_reminder_whatsapp'], 'chat', __( 'WhatsApp', 'tangnest-robotics' ) ) . '</div>';
		}

		return $out . self::line( self::reminders_sent( $item ) );
	}

	/** Two buttons in the row; the others, some of which cannot be undone, under "More...". */
	public function column_actions( $item ): string {
		$all = array_diff_key( $this->row_actions_for( $item ), [ 'send_reminder_email' => 1, 'send_reminder_whatsapp' => 1 ] );
		$out = '';
		if ( isset( $all['record_payment'] ) ) {
			$out = self::action( 'record_payment', $all['record_payment'], '', __( 'Record |Payment', 'tangnest-robotics' ) )
				. self::action( 'edit_amount', $all['edit_amount'], '', __( 'Edit', 'tangnest-robotics' ) );
			unset( $all['record_payment'], $all['edit_amount'] );
		} else {
			$out = self::action( 'view_family', $all['view_family'] );
			unset( $all['view_family'] );
		}

		/* translators: %d: invoice number */
		return '<div class="tr-row-actions">' . $out . self::more( $all, sprintf( __( 'invoice #%d', 'tangnest-robotics' ), $item->id ) ) . '</div>';
	}

	private static function reminders_sent( object $item ): string {
		if ( empty( $item->reminder_count ) ) {
			return __( 'None sent', 'tangnest-robotics' );
		}

		$days_ago = $item->last_reminder_sent ? (int) floor( ( current_time( 'timestamp' ) - strtotime( $item->last_reminder_sent ) ) / DAY_IN_SECONDS ) : 0;

		if ( $days_ago <= 0 ) {
			return sprintf(
				/* translators: %d: number of reminders sent */
				__( '%d sent, last today', 'tangnest-robotics' ),
				(int) $item->reminder_count
			);
		}

		return sprintf(
			/* translators: 1: number of reminders sent, 2: days since the last one */
			_n( '%1$d sent, last %2$d day ago', '%1$d sent, last %2$d days ago', $days_ago, 'tangnest-robotics' ),
			(int) $item->reminder_count,
			$days_ago
		);
	}

	/** All actions of one invoice, whatever cell they stand in. @return array<string, string> action => finished link. */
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
		echo '' !== self::asked( 's' ) || '' !== self::status() || '' !== $this->resolve_period_filter() || self::package_id() > 0
			? esc_html__( 'No invoice matches. Choose another tab, month or package.', 'tangnest-robotics' )
			: esc_html__( 'No invoices yet.', 'tangnest-robotics' );
	}
}
