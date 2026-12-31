<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** The list of Robotics → Camps (v0.20.1), 20 families a page, in the look of the Online screen. */
class TR_Camps_Table extends TR_Admin_Table {
	public function __construct() {
		parent::__construct( [
			'singular' => 'camp family',
			'plural'   => 'camps',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'parent_name' => __( 'Parent & Contact', 'tangnest-robotics' ),
			'camp'        => __( 'Camp & Children', 'tangnest-robotics' ),
			'amount'      => __( 'Amount', 'tangnest-robotics' ),
			'invoice'     => __( 'Invoice Status', 'tangnest-robotics' ),
			'link_status' => __( 'Access Link & Messaging', 'tangnest-robotics' ),
			'actions'     => __( 'Actions', 'tangnest-robotics' ),
		];
	}

	public function view(): string {
		return TR_Camps::VIEW_PAST === self::asked( 'view' ) ? TR_Camps::VIEW_PAST : TR_Camps::VIEW_CURRENT;
	}

	public function package_id(): int {
		return absint( self::asked( 'package_id' ) );
	}

	public function prepare_items(): void {
		$filters = [ 'view' => $this->view(), 'package_id' => $this->package_id(), 'search' => self::asked( 's' ) ];
		$total   = TR_Camps::count_rows( $filters );

		$this->items = TR_Camps::get_rows( $filters + [ 'per_page' => $this->each, 'page' => $this->get_pagenum() ] );
		if ( $this->items ) {
			update_meta_cache( 'user', array_map( static fn( $item ) => (int) $item->parent_user_id, $this->items ) );
		}

		$this->_column_headers = [ $this->get_columns(), [], [] ];
		$this->set_pagination_args( [
			'total_items' => $total,
			'per_page'    => $this->each,
			'total_pages' => (int) ceil( $total / $this->each ),
		] );
	}

	/** The search and the camp filter stay in the tab. */
	public function keep_view(): void {
		if ( TR_Camps::VIEW_PAST === $this->view() ) {
			echo '<input type="hidden" name="view" value="' . esc_attr( TR_Camps::VIEW_PAST ) . '">';
		}
	}

	/** The chosen camp stays when the tab changes, and the number is that of the camp. */
	protected function get_views(): array {
		$base = [ 'page' => TR_Camps::PAGE ] + ( $this->package_id() > 0 ? [ 'package_id' => $this->package_id() ] : [] );
		$out  = [];
		foreach ( [ TR_Camps::VIEW_CURRENT => __( 'Current & upcoming', 'tangnest-robotics' ), TR_Camps::VIEW_PAST => __( 'Past camps', 'tangnest-robotics' ) ] as $view => $label ) {
			$url          = add_query_arg( $base + ( TR_Camps::VIEW_PAST === $view ? [ 'view' => $view ] : [] ), admin_url( 'admin.php' ) );
			$out[ $view ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $this->view() === $view ? ' class="current" aria-current="page"' : '', esc_html( $label ), TR_Camps::count_rows( [ 'view' => $view, 'package_id' => $this->package_id() ] ) );
		}

		return $out;
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' === $which ) {
			echo '<div class="alignleft actions">';
			self::package_filter( TR_Camps::camp_packages(), $this->package_id(), __( 'All camps', 'tangnest-robotics' ), __( 'Filter by camp', 'tangnest-robotics' ) );
			submit_button( __( 'Filter', 'tangnest-robotics' ), '', '', false );
			echo '</div>';
		}
	}

	// ----------------------------------------------------------------- the cells

	private static function edit_url( object $item ): string {
		return add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => (int) $item->id ], admin_url( 'admin.php' ) );
	}

	private static function link( string $url, string $words, string $more = '' ): string {
		return '<a href="' . esc_url( $url ) . '"' . $more . '>' . esc_html( $words ) . '</a>';
	}

	private static function is_unpaid( object $item ): bool {
		return $item->invoice && in_array( $item->invoice->status, [ 'pending', 'overdue' ], true );
	}

	protected function csv_header(): array {
		return [ 'Family ID', 'Parent', 'Email', 'Phone', 'Registered', 'Camp', 'Starts', 'Ends', 'Active Children', 'Children', 'Amount RWF', 'Invoice ID', 'Invoice Status', 'Paid On' ];
	}

	protected function csv_row( object $item ): array {
		return [
			(int) $item->id,
			self::parent_name( $item ),
			(string) $item->user_email,
			TR_Csv::phone( (string) $item->phone ),
			TR_Csv::date( $item->created_at ),
			(string) $item->camp_name,
			TR_Csv::date( $item->program_start_date ),
			TR_Csv::date( $item->program_end_date ),
			(int) $item->active_students,
			TR_Csv::names( self::active_children( $item ) ),
			(float) $item->monthly_amount,
			$item->invoice ? (int) $item->invoice->id : '',
			$item->invoice ? ucfirst( TR_Invoices::effective_status( $item->invoice ) ) : '',
			$item->invoice ? TR_Csv::date( $item->invoice->paid_at ) : '',
		];
	}

	private static function active_children( object $item ): array {
		return TR_Students::get_list( [ 'family_id' => (int) $item->id, 'status' => 'active', 'orderby' => 'id', 'per_page' => 50 ] );
	}

	public function column_parent_name( $item ): string {
		return self::parent_cell( $item, self::edit_url( $item ), [
			$item->user_email ?? '',
			$item->phone ?? '',
			/* translators: %s: date */
			sprintf( __( 'Registered %s', 'tangnest-robotics' ), substr( (string) $item->created_at, 0, 10 ) ),
		], self::active_children( $item ) );
	}

	public function column_camp( $item ): string {
		$n = (int) $item->active_students;

		return esc_html( $item->camp_name ?? __( '(deleted camp)', 'tangnest-robotics' ) )
			. self::line( TR_Programs::format_date_range( $item->program_start_date, $item->program_end_date ) )
			/* translators: %d: number of children */
			. self::line( sprintf( _n( '%d child', '%d children', $n, 'tangnest-robotics' ), $n ) );
	}

	public function column_amount( $item ): string {
		return '<span class="tr-nowrap">' . esc_html( self::money( (float) $item->monthly_amount ) ) . '</span>';
	}

	public function column_invoice( $item ): string {
		return $item->invoice ? self::invoice_pill( $item->invoice ) : '—';
	}

	public function column_link_status( $item ): string {
		$out = self::action( 'copy_link', self::link( TR_Camps_Page::row_action_url( (int) $item->id, 'copy_link' ), __( 'Copy access link', 'tangnest-robotics' ) ), 'copy', __( 'Copy link', 'tangnest-robotics' ) );
		if ( self::is_unpaid( $item ) ) {
			$out .= self::action( 'send_reminder_email', self::link( TR_Camps_Page::invoice_row_action_url( (int) $item->invoice->id, 'send_reminder_email' ), __( 'Send reminder (Email)', 'tangnest-robotics' ) ), 'mail', __( 'Remind: |Email', 'tangnest-robotics' ) )
				. self::action( 'send_reminder_whatsapp', self::link( TR_Camps_Page::invoice_row_action_url( (int) $item->invoice->id, 'send_reminder_whatsapp' ), __( 'Send reminder (WhatsApp)', 'tangnest-robotics' ) ), 'chat', __( 'Remind: |WhatsApp', 'tangnest-robotics' ) );
		}

		return '<div class="tr-row-actions">' . $out . '</div>'
			/* translators: %s: state of the access link */
			. self::line( sprintf( __( 'Link: %s', 'tangnest-robotics' ), TR_Access_Tokens::status_label( $item ) ) );
	}

	public function column_actions( $item ): string {
		$id  = (int) $item->id;
		$out = self::action( 'edit', self::link( self::edit_url( $item ), __( 'Edit', 'tangnest-robotics' ) ), 'edit' );
		if ( self::is_unpaid( $item ) ) {
			$out .= self::action( 'record_payment', self::link( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'record_payment', 'id' => (int) $item->invoice->id, 'tr_return' => 'camps' ], admin_url( 'admin.php' ) ), __( 'Record payment', 'tangnest-robotics' ) ), 'paid' );
		}

		return '<div class="tr-row-actions">' . $out . self::more( [
			'move'   => self::link( add_query_arg( [ 'page' => TR_Camps::PAGE, 'action' => 'move', 'id' => $id ], admin_url( 'admin.php' ) ), __( 'Move to programme', 'tangnest-robotics' ) ),
			'delete' => self::link(
				TR_Camps_Page::row_action_url( $id, 'delete' ),
				__( 'Delete', 'tangnest-robotics' ),
				' onclick="return confirm(\'' . esc_js( __( 'Permanently delete this camp family, its children and unpaid invoice? This cannot be undone.', 'tangnest-robotics' ) ) . '\');"'
			),
		], self::parent_name( $item ) ) . '</div>';
	}

	public function no_items(): void {
		if ( '' !== self::asked( 's' ) ) {
			esc_html_e( 'No camp registration matches.', 'tangnest-robotics' );
		} else {
			echo esc_html( TR_Camps::VIEW_PAST === $this->view() ? __( 'No past camps.', 'tangnest-robotics' ) : __( 'No camp registrations yet.', 'tangnest-robotics' ) );
		}
	}
}
