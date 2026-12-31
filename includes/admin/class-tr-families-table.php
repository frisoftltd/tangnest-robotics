<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Families list. Joins wp_users/wp_usermeta directly (with prepare()) since
 * TR_Families itself stays a thin wrapper over its own table only.
 *
 * v0.20.0: seven columns in the look of the design. What had a column of its
 * own before is a small line in one of them, and every action is still there.
 */
class TR_Families_Table extends TR_Admin_Table {

	/** For the families on this page, by family id. Read once for all rows. */
	private array $children = [];
	private array $invoices = [];

	public function __construct() {
		parent::__construct( [
			'singular' => 'family',
			'plural'   => 'families',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'parent_name'     => __( 'Parent & Contact', 'tangnest-robotics' ),
			'package'         => __( 'Package', 'tangnest-robotics' ),
			'active_students' => __( 'Children', 'tangnest-robotics' ),
			'monthly_amount'  => __( 'Amount', 'tangnest-robotics' ),
			'invoice'         => __( 'Invoice Status', 'tangnest-robotics' ),
			'link_status'     => __( 'Access Link & Messaging', 'tangnest-robotics' ),
			'actions'         => __( 'Actions', 'tangnest-robotics' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'monthly_amount' => [ 'monthly_amount', false ],
		];
	}

	/** Billing day and status have no column of their own any more, so sorting by them is here. */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		$by    = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : '';
		$words = [
			''               => __( 'Sort: as added', 'tangnest-robotics' ),
			'monthly_amount' => __( 'Monthly amount', 'tangnest-robotics' ),
			'billing_day'    => __( 'Billing day', 'tangnest-robotics' ),
			'status'         => __( 'Status', 'tangnest-robotics' ),
		];
		$down  = isset( $_REQUEST['order'] ) && 'desc' === $_REQUEST['order'];
		?>
		<div class="alignleft actions">
			<select name="orderby" aria-label="<?php esc_attr_e( 'Sort by', 'tangnest-robotics' ); ?>">
				<?php foreach ( $words as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $by, $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
			</select>
			<select name="order" aria-label="<?php esc_attr_e( 'Order', 'tangnest-robotics' ); ?>">
				<option value="asc"><?php esc_html_e( 'Lowest first', 'tangnest-robotics' ); ?></option>
				<option value="desc" <?php selected( $down, true ); ?>><?php esc_html_e( 'Highest first', 'tangnest-robotics' ); ?></option>
			</select>
			<?php submit_button( __( 'Sort', 'tangnest-robotics' ), '', '', false ); ?>
		</div>
		<?php
	}

	protected function get_primary_column_name(): string {
		return 'parent_name';
	}

	protected function get_views(): array {
		$current  = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$base_url = admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_FAMILIES );

		$views = [
			'all'       => [ '', __( 'All', 'tangnest-robotics' ), TR_Families::count() ],
			'active'    => [ 'active', __( 'Active', 'tangnest-robotics' ), TR_Families::count( [ 'status' => 'active' ] ) ],
			'completed' => [ 'completed', __( 'Completed', 'tangnest-robotics' ), TR_Families::count( [ 'status' => 'completed' ] ) ],
			'inactive'  => [ 'inactive', __( 'Inactive', 'tangnest-robotics' ), TR_Families::count( [ 'status' => 'inactive' ] ) ],
		];

		$out = [];
		foreach ( $views as $key => [ $status_value, $label, $count ] ) {
			$url   = '' === $status_value ? $base_url : add_query_arg( 'status', $status_value, $base_url );
			$class = $current === $status_value ? ' class="current"' : '';
			$out[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $class, esc_html( $label ), $count );
		}

		return $out;
	}

	public function prepare_items(): void {
		global $wpdb;

		$per_page     = $this->each;
		$current_page = $this->get_pagenum();
		$status       = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$search       = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';

		$families_table = TR_DB::table_families();
		$students_table = TR_DB::table_students();

		$orderby_map = [
			'monthly_amount' => 'f.monthly_amount',
			'billing_day'    => 'f.billing_day',
			'status'         => 'f.status',
		];
		$orderby_key = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : '';
		$orderby     = $orderby_map[ $orderby_key ] ?? 'f.id';
		$order       = isset( $_REQUEST['order'] ) && 'desc' === strtolower( wp_unslash( $_REQUEST['order'] ) ) ? 'DESC' : 'ASC';

		// v0.12.0: the Families screen lists programme families only —
		// camp families live under Robotics → Camps.
		$where  = [ TR_Families::type_clause( null, 'f.family_type' ) ];
		$params = [];

		if ( in_array( $status, TR_Families::STATUSES, true ) ) {
			$where[]  = 'f.status = %s';
			$params[] = $status;
		}

		if ( '' !== $search ) {
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$families_table} f LEFT JOIN {$wpdb->users} u ON u.ID = f.parent_user_id WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( empty( $params ) ? $count_sql : $wpdb->prepare( $count_sql, $params ) );

		$offset       = ( max( 1, $current_page ) - 1 ) * $per_page;
		$select_params = $params;
		$select_params[] = $per_page;
		$select_params[] = $offset;

		$sql = "SELECT f.*, u.display_name, u.user_email,
					(SELECT um.meta_value FROM {$wpdb->usermeta} um WHERE um.user_id = f.parent_user_id AND um.meta_key = 'phone_number' LIMIT 1) AS phone,
					(SELECT COUNT(*) FROM {$students_table} s WHERE s.family_id = f.id AND s.status = 'active') AS active_students
				FROM {$families_table} f
				LEFT JOIN {$wpdb->users} u ON u.ID = f.parent_user_id
				WHERE {$where_sql}
				ORDER BY {$orderby} {$order}
				LIMIT %d OFFSET %d";

		$this->items = $wpdb->get_results( $wpdb->prepare( $sql, $select_params ) );
		$this->read_rows_together();

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
		$this->set_pagination_args( [
			'total_items' => $total,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		] );
	}

	/** The children and the invoices of the families on this page: two statements instead of three for every row. */
	private function read_rows_together(): void {
		global $wpdb;

		$this->children = $this->invoices = [];
		$ids            = array_map( static fn( $item ) => (int) $item->id, (array) $this->items );
		if ( empty( $ids ) ) {
			return;
		}

		update_meta_cache( 'user', array_map( static fn( $item ) => (int) $item->parent_user_id, $this->items ) );
		$in = implode( ', ', $ids ); // Whole numbers.
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . TR_DB::table_students() . " WHERE status = 'active' AND family_id IN ({$in}) ORDER BY id ASC" ) as $child ) {
			$this->children[ (int) $child->family_id ][] = $child;
		}
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . TR_DB::table_invoices() . " WHERE status IN ('pending', 'overdue', 'paid') AND family_id IN ({$in}) ORDER BY due_date ASC" ) as $invoice ) {
			$this->invoices[ (int) $invoice->family_id ][] = $invoice;
		}
	}

	public function column_default( $item, $column_name ) {
		return 'active_students' === $column_name ? esc_html( (string) $item->active_students ) : '';
	}

	/** The package, how far the family is, and the family's status when it is not simply active. */
	public function column_package( $item ): string {
		$package = empty( $item->package_id ) ? null : TR_Programs::get( (int) $item->package_id );
		$words   = empty( $item->package_id ) ? '' : TR_Families::progress_label( $item );
		if ( 'active' === $item->status ) {
			$words = ltrim( $words . ' · ' . __( 'Active', 'tangnest-robotics' ), ' ·' );
		}

		return ( empty( $item->package_id )
				? '<span class="tr-warning-flag">' . esc_html__( '⚠ No package', 'tangnest-robotics' ) . '</span>'
				: '<span class="tr-strong">' . esc_html( $package->name ?? __( '(deleted)', 'tangnest-robotics' ) ) . '</span>' )
			. ( '' !== $words ? self::line( $words ) : '' )
			. ( 'active' !== $item->status ? self::pill( ucfirst( $item->status ), 'off' ) : '' );
	}

	/** The family's unpaid invoices, the one that was due first in front. */
	private function unpaid( object $item ): array {
		return array_values( array_filter( $this->invoices[ (int) $item->id ] ?? [], static fn( $invoice ) => 'paid' !== $invoice->status ) );
	}

	/** Overdue when any invoice is, else Pending when any is unpaid, else Paid. @return array{0:string, 1:string} words, kind of pill. */
	private function state( object $item ): array {
		$unpaid = $this->unpaid( $item );
		if ( in_array( 'overdue', array_map( [ 'TR_Invoices', 'effective_status' ], $unpaid ), true ) ) {
			return [ __( 'Overdue', 'tangnest-robotics' ), 'bad' ];
		}
		if ( ! empty( $unpaid ) ) {
			return [ __( 'Pending', 'tangnest-robotics' ), 'wait' ];
		}

		return ! empty( $this->invoices[ (int) $item->id ] ) ? [ __( 'Paid', 'tangnest-robotics' ), 'good' ] : [ __( 'No invoice', 'tangnest-robotics' ), 'off' ];
	}

	/** The day of the newest payment, '' without one. */
	private function last_payment( object $item ): string {
		$paid = array_filter( array_map( static fn( $invoice ) => 'paid' === $invoice->status ? substr( (string) $invoice->paid_at, 0, 10 ) : '', $this->invoices[ (int) $item->id ] ?? [] ) );

		return $paid ? max( $paid ) : '';
	}

	protected function csv_header(): array {
		return [ 'Family ID', 'Parent', 'Email', 'Phone', 'Active Children', 'Children', 'Package', 'Progress', 'Status', 'Monthly Amount RWF', 'Invoice Status', 'Balance RWF', 'Last Payment', 'Billing Day', 'Next Billing', 'Added On' ];
	}

	protected function csv_row( object $item ): array {
		$children = $this->children[ (int) $item->id ] ?? [];

		return [
			(int) $item->id,
			self::parent_name( $item ),
			(string) $item->user_email,
			TR_Csv::phone( (string) $item->phone ),
			count( $children ),
			TR_Csv::names( $children ),
			empty( $item->package_id ) ? '' : (string) ( TR_Programs::get( (int) $item->package_id )->name ?? '' ),
			empty( $item->package_id ) ? '' : TR_Families::progress_label( $item ),
			ucfirst( $item->status ),
			(float) $item->monthly_amount,
			$this->state( $item )[0],
			(float) array_sum( array_map( static fn( $invoice ) => (float) $invoice->amount, $this->unpaid( $item ) ) ),
			$this->last_payment( $item ),
			(int) $item->billing_day > 0 ? (int) $item->billing_day : '',
			(string) TR_Families::next_billing_date( (int) $item->id ),
			TR_Csv::date( $item->created_at ),
		];
	}

	/** The state of the invoices, and below it what the old columns said. */
	public function column_invoice( $item ): string {
		$unpaid = $this->unpaid( $item );
		$paid   = $this->last_payment( $item );
		$day    = (int) $item->billing_day;
		$next   = TR_Families::next_billing_date( (int) $item->id );

		return self::pill( ...$this->state( $item ) )
			/* translators: %s: amount */
			. self::line( sprintf( __( 'Balance: %s', 'tangnest-robotics' ), self::money( array_sum( array_map( static fn( $invoice ) => (float) $invoice->amount, $unpaid ) ) ) ), $unpaid ? 'tr-line--due' : '' )
			/* translators: %s: date, or "Never" */
			. self::line( sprintf( __( 'Last payment: %s', 'tangnest-robotics' ), $paid ?: __( 'Never', 'tangnest-robotics' ) ) )
			. self::line( $day > 0
				/* translators: 1: date, 2: day of the month */
				? sprintf( __( 'Next billing: %1$s (day %2$d)', 'tangnest-robotics' ), $next ?: '—', $day )
				: __( 'Billing day: Not set', 'tangnest-robotics' ) );
	}

	public function column_monthly_amount( $item ): string {
		return $this->format_monthly_amount( $item );
	}

	/**
	 * Negotiated badge (v0.10.0 Task 3) — and a warning flag in place of
	 * it the moment that negotiated rate goes stale, since the figure
	 * shown then is whatever was last written, not necessarily what the
	 * family would actually be billed next.
	 */
	private function format_monthly_amount( object $item ): string {
		$amount = '<span class="tr-nowrap">' . esc_html( self::money( (float) $item->monthly_amount ) ) . '</span>';

		if ( null === $item->negotiated_amount ) {
			return $amount;
		}

		if ( TR_Families::is_negotiated_stale( $item ) ) {
			return $amount . ' <span class="tr-warning-flag">' . esc_html__( '⚠ Negotiated rate needs review', 'tangnest-robotics' ) . '</span>';
		}

		return $amount . ' <span class="tr-badge tr-badge--negotiated">' . esc_html__( 'Negotiated', 'tangnest-robotics' ) . '</span>';
	}

	private static function edit_url( object $item ): string {
		return add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $item->id ], admin_url( 'admin.php' ) );
	}

	public function column_parent_name( $item ): string {
		return self::parent_cell( $item, self::edit_url( $item ), [ $item->user_email ?? '', $item->phone ?? '' ], $this->children[ (int) $item->id ] ?? [] );
	}

	/** Copy and send, the state of both links, and whether the parent has a password. Regenerate and Revoke are under "More...". */
	public function column_link_status( $item ): string {
		$link = TR_Admin_Menu::family_link_actions( $item );
		$send = TR_Admin_Menu::family_send_actions( $item );
		$due  = $this->unpaid( $item )[0] ?? null;
		$out  = self::action( 'copy_link', $link['copy_link'], 'copy' )
			. self::action( 'send_link_whatsapp', $send['send_link_whatsapp'], 'chat', __( 'Send |WhatsApp', 'tangnest-robotics' ) )
			. self::action( 'send_link_email', $send['send_link_email'], 'mail', __( 'Send |Email', 'tangnest-robotics' ) );
		if ( null !== $due ) {
			$out .= self::action(
				'send_reminder_email',
				self::reminder_link( $due, 'send_reminder_email', __( 'Send reminder (Email)', 'tangnest-robotics' ) ),
				'mail',
				'overdue' === TR_Invoices::effective_status( $due ) ? __( 'Send |Overdue Notice', 'tangnest-robotics' ) : __( 'Send |Reminder', 'tangnest-robotics' )
			);
		}

		return '<div class="tr-row-actions">' . $out . '</div>'
			/* translators: 1: state of the access link, 2: state of the link in automatic messages */
			. self::line( sprintf( __( 'Link: %1$s · in messages: %2$s', 'tangnest-robotics' ), TR_Access_Tokens::status_label( $item ), TR_Message_Tokens::status_label( $item ) ) )
			. self::line( TR_Profile::password_label( $item ) );
	}

	/** The payment reminder of the Invoices screen, which comes back here. */
	private static function reminder_link( object $invoice, string $action, string $words ): string {
		$url = wp_nonce_url(
			add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => $action, 'id' => (int) $invoice->id, 'tr_return' => 'families' ], admin_url( 'admin.php' ) ),
			'tr_invoice_row_action_' . (int) $invoice->id
		);

		return '<a href="' . esc_url( $url ) . '"' . ( 'send_reminder_whatsapp' === $action ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $words ) . '</a>';
	}

	public function column_actions( $item ): string {
		$name = self::parent_name( $item );
		$link = TR_Admin_Menu::family_link_actions( $item );
		$send = TR_Admin_Menu::family_send_actions( $item );
		$due  = $this->unpaid( $item )[0] ?? null;

		$more = [
			'create_invoice' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'create_invoice', 'id' => $item->id ], admin_url( 'admin.php' ) ) ),
				esc_html__( 'Create invoice', 'tangnest-robotics' )
			),
			'resend_welcome' => $send['resend_welcome'],
		];
		if ( null !== $due ) {
			$more['send_reminder_whatsapp'] = self::reminder_link( $due, 'send_reminder_whatsapp', __( 'Send reminder (WhatsApp)', 'tangnest-robotics' ) );
		}
		$more          += array_diff_key( $link, [ 'copy_link' => 1 ] ); // Regenerate, Revoke.
		$more['delete'] = sprintf(
			'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
			esc_url( TR_Admin_Menu::family_row_action_url( (int) $item->id, 'delete' ) ),
			esc_js( sprintf(
				/* translators: %s: parent name */
				__( 'Permanently delete the family for %s, including their children? This cannot be undone. Families with a paid invoice cannot be deleted.', 'tangnest-robotics' ),
				$name
			) ),
			esc_html__( 'Delete', 'tangnest-robotics' )
		);

		return '<div class="tr-row-actions">'
			. self::action( 'edit', sprintf( '<a href="%s">%s</a>', esc_url( self::edit_url( $item ) ), esc_html__( 'Edit', 'tangnest-robotics' ) ), 'edit' )
			. self::action( 'invoices', sprintf( '<a href="%s">%s</a>', esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'family_id' => $item->id ], admin_url( 'admin.php' ) ) ), esc_html__( 'Invoices', 'tangnest-robotics' ) ), 'invoices' )
			. self::more( $more, $name ) . '</div>';
	}

	public function no_items(): void {
		esc_html_e( 'No families yet.', 'tangnest-robotics' );
	}
}
