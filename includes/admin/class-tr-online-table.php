<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The list of Robotics → Online (v0.20.1), 20 families a page. What had a column
 * of its own before is a line in one of the eight, and every action is still
 * there.
 */
class TR_Online_Table extends TR_Admin_Table {
	/** For the rows on this page, read once: family id => children; family id => invoice id => state. */
	private array $children = [];
	private array $states   = [];

	public function __construct() {
		parent::__construct( [
			'singular' => 'online family',
			'plural'   => 'online',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'parent_name' => __( 'Parent & Contact', 'tangnest-robotics' ),
			'course'      => __( 'Course & Children', 'tangnest-robotics' ),
			'amount'      => __( 'Amount', 'tangnest-robotics' ),
			'invoice'     => __( 'Invoice Status', 'tangnest-robotics' ),
			'enrollment'  => __( 'Enrollment', 'tangnest-robotics' ),
			'trial'       => __( 'Trial Status', 'tangnest-robotics' ),
			'link_status' => __( 'Access Link & Messaging', 'tangnest-robotics' ),
			'actions'     => __( 'Actions', 'tangnest-robotics' ),
		];
	}

	private static function view(): string {
		return in_array( self::asked( 'view' ), TR_Online::VIEWS, true ) ? self::asked( 'view' ) : '';
	}

	/** What the list is narrowed to, from the address. */
	private static function filters(): array {
		return [
			'view'       => self::view(),
			'package_id' => absint( self::asked( 'package_id' ) ),
			'invoice'    => in_array( self::asked( 'invoice' ), TR_Invoices::STATUSES, true ) ? self::asked( 'invoice' ) : '',
			'search'     => self::asked( 's' ),
			'order'      => 'asc' === self::asked( 'order' ) ? 'asc' : 'desc',
		];
	}

	public function prepare_items(): void {
		$filters = self::filters();
		$total   = TR_Online::count_rows( $filters );

		$this->items = TR_Online::get_rows( $filters + [ 'per_page' => $this->each, 'page' => $this->get_pagenum() ] );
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

	/** The search and the filters stay in the tab. */
	public function keep_view(): void {
		if ( '' !== self::view() ) {
			echo '<input type="hidden" name="view" value="' . esc_attr( self::view() ) . '">';
		}
	}

	protected function get_views(): array {
		$counts = TR_Online::count_views();
		$labels = [
			'all'      => __( 'All', 'tangnest-robotics' ),
			'enrolled' => __( 'Enrolled', 'tangnest-robotics' ),
			'waiting'  => __( 'Waiting Payment', 'tangnest-robotics' ),
			'trial'    => __( 'Active Trials', 'tangnest-robotics' ),
			'overdue'  => __( 'Overdue', 'tangnest-robotics' ),
		];

		$out = [];
		foreach ( $labels as $view => $label ) {
			$url          = add_query_arg( [ 'page' => TR_Online_Page::PAGE ] + ( 'all' === $view ? [] : [ 'view' => $view ] ), admin_url( 'admin.php' ) );
			$out[ $view ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), ( self::view() ?: 'all' ) === $view ? ' class="current" aria-current="page"' : '', esc_html( $label ), $counts[ $view ] );
		}

		return $out;
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		$now = self::filters();
		?>
		<div class="alignleft actions">
			<?php self::package_filter( TR_Programs::used_by( TR_Families::online_type() ), $now['package_id'], __( 'All courses', 'tangnest-robotics' ), __( 'Filter by course', 'tangnest-robotics' ) ); ?>
			<select name="invoice" aria-label="<?php esc_attr_e( 'Filter by invoice status', 'tangnest-robotics' ); ?>">
				<option value=""><?php esc_html_e( 'Invoice status', 'tangnest-robotics' ); ?></option>
				<?php foreach ( TR_Invoices::STATUSES as $status ) : ?><option value="<?php echo esc_attr( $status ); ?>" <?php selected( $now['invoice'], $status ); ?>><?php echo esc_html( ucfirst( $status ) ); ?></option><?php endforeach; ?>
			</select>
			<select name="order" aria-label="<?php esc_attr_e( 'Sort by date', 'tangnest-robotics' ); ?>">
				<option value="desc"><?php esc_html_e( 'Newest first', 'tangnest-robotics' ); ?></option>
				<option value="asc" <?php selected( $now['order'], 'asc' ); ?>><?php esc_html_e( 'Oldest first', 'tangnest-robotics' ); ?></option>
			</select>
			<?php submit_button( __( 'Filter', 'tangnest-robotics' ), '', '', false ); ?>
		</div>
		<?php
	}

	// ----------------------------------------------------------------- the cells

	private static function edit_url( object $item ): string {
		return add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => (int) $item->id ], admin_url( 'admin.php' ) );
	}

	private function children( object $item ): array {
		return $this->children[ (int) $item->id ] ??= TR_Students::get_list( [ 'family_id' => (int) $item->id, 'orderby' => 'id', 'per_page' => 50 ] );
	}

	private function active_children( object $item ): array {
		return array_values( array_filter( $this->children( $item ), static fn( $child ) => 'active' === $child->status ) );
	}

	private function state( object $item, ?object $invoice ): string {
		return $this->states[ (int) $item->id ][ $invoice ? (int) $invoice->id : 0 ] ??= TR_Online::enrollment_state( $item, $invoice );
	}

	protected function csv_header(): array {
		return [ 'Family ID', 'Parent', 'Email', 'Phone', 'Registered', 'Course', 'Active Children', 'Children', 'Amount RWF', 'Invoices', 'Unpaid RWF', 'Enrollment', 'Trials' ];
	}

	/** One row a family. Several invoices or trials stand in one cell: "#12 Paid 47500; #15 Pending 37500". */
	protected function csv_row( object $item ): array {
		$names  = [
			'failed'       => 'Enrollment failed',
			'suspended'    => 'Suspended',
			'not_enrolled' => 'Not enrolled',
			'enrolled'     => 'Enrolled',
			'waiting'      => 'Waiting for payment',
		];
		$bills  = $states = $trials = [];
		foreach ( $item->invoices ?: [ null ] as $invoice ) {
			$state    = $this->state( $item, $invoice );
			$states[] = $names[ $state ] ?? $state;
			if ( $invoice ) {
				$bills[] = '#' . (int) $invoice->id . ' ' . ucfirst( TR_Invoices::effective_status( $invoice ) ) . ' ' . TR_Csv::cell( (float) $invoice->amount );
			}
		}
		foreach ( $this->children( $item ) as $child ) {
			$status = TR_Online_Trials::status( $child );
			if ( TR_Online_Trials::STATUS_NONE !== $status ) {
				$trials[] = $child->first_name . ': ' . $status . ( '' !== TR_Online_Trials::end_date( $child ) ? ' (' . TR_Online_Trials::end_date( $child ) . ')' : '' );
			}
		}
		$active = $this->active_children( $item );

		return [
			(int) $item->id,
			self::parent_name( $item ),
			(string) $item->user_email,
			TR_Csv::phone( (string) get_user_meta( (int) $item->parent_user_id, 'phone_number', true ) ),
			TR_Csv::date( $item->created_at ),
			(string) $item->package_name,
			count( $active ),
			TR_Csv::names( $active ),
			(float) $item->monthly_amount,
			implode( '; ', $bills ),
			(float) array_sum( array_map( static fn( $invoice ) => (float) $invoice->amount, $this->unpaid( $item ) ) ),
			implode( '; ', array_unique( $states ) ),
			implode( '; ', $trials ),
		];
	}

	public function column_parent_name( $item ): string {
		return self::parent_cell( $item, self::edit_url( $item ), [
			$item->user_email ?? '',
			/* translators: %s: date */
			sprintf( __( 'Registered %s', 'tangnest-robotics' ), substr( (string) $item->created_at, 0, 10 ) ),
		], $this->active_children( $item ) );
	}

	public function column_course( $item ): string {
		$n = (int) $item->active_students;

		return esc_html( $item->package_name ?? __( '(deleted package)', 'tangnest-robotics' ) )
			/* translators: %d: number of children */
			. self::line( sprintf( _n( '%d child', '%d children', $n, 'tangnest-robotics' ), $n ) );
	}

	public function column_amount( $item ): string {
		return '<span class="tr-nowrap">' . esc_html( self::money( (float) $item->monthly_amount ) ) . '</span>';
	}

	/** v0.15.0: one invoice per time children were added. With several, each says its number, amount and children. */
	public function column_invoice( $item ): string {
		$many = count( $item->invoices ) > 1;
		$out  = '';
		foreach ( $item->invoices as $invoice ) {
			$pill = self::invoice_pill( $invoice );
			$out .= $many
				? '<div class="tr-part">' . $pill . self::line( '#' . (int) $invoice->id . ' · ' . self::money( (float) $invoice->amount ) )
					. self::line( implode( ', ', array_map( [ 'TR_Invoice_Lines', 'child_name' ], TR_Invoice_Lines::students_for_invoice( (int) $item->id, (int) $invoice->id, $this->children( $item ) ) ) ) ) . '</div>'
				: $pill;
		}

		return ( '' !== $out ? $out : '—' ) . self::line( self::money( (float) $item->monthly_amount ), 'tr-narrow' ); // In place of the Amount column, where there is no room for it.
	}

	/** What the children on each invoice can do now. */
	public function column_enrollment( $item ): string {
		$many = count( $item->invoices ) > 1;
		$out  = '';
		foreach ( $item->invoices ?: [ null ] as $invoice ) {
			$out .= '<div class="tr-part">' . $this->enrollment( $item, $invoice ) . ( $many ? self::line( '#' . (int) $invoice->id ) : '' ) . '</div>';
		}

		return $out;
	}

	private function enrollment( object $item, ?object $invoice ): string {
		$status = $invoice ? TR_Invoices::effective_status( $invoice ) : '';

		switch ( $this->state( $item, $invoice ) ) {
			case 'failed':
				$message = $invoice ? (string) ( TR_Online::failures()[ (int) $invoice->id ]['message'] ?? '' ) : '';

				return self::pill( __( 'Enrollment failed', 'tangnest-robotics' ), 'bad' )
					. self::line( __( '⚠ Access NOT granted.', 'tangnest-robotics' ) . ' ' . $message, 'tr-line--due' )
					. self::line( __( 'Use "Re-run enrollment" to repair it.', 'tangnest-robotics' ) );
			case 'suspended':
				return self::pill( __( 'Suspended', 'tangnest-robotics' ), 'bad' )
					. self::line( __( 'Access paused; the enrollment is kept and comes back on payment.', 'tangnest-robotics' ) );
			case 'not_enrolled':
				return self::pill( __( '⚠ Not enrolled', 'tangnest-robotics' ), 'bad' )
					. self::line( __( 'Use "Re-run enrollment".', 'tangnest-robotics' ) );
			case 'enrolled':
				return self::pill( __( 'Enrolled', 'tangnest-robotics' ), 'good' )
					. ( in_array( $status, [ 'cancelled', 'waived' ], true )
						/* translators: %s: invoice status */
						? self::line( sprintf( __( '⚠ Invoice is %s but the children are still enrolled — access is kept; revoke it in Tutor yourself if you want to.', 'tangnest-robotics' ), $status ), 'tr-line--due' )
						: '' );
			default:
				return self::pill( __( 'Waiting for payment', 'tangnest-robotics' ), 'wait' );
		}
	}

	/** v0.18.0: the trial is per child; staff change it on the family screen. */
	public function column_trial( $item ): string {
		$out = '';
		foreach ( $this->children( $item ) as $child ) {
			$status = TR_Online_Trials::status( $child );
			if ( TR_Online_Trials::STATUS_NONE === $status ) {
				continue;
			}
			$runs = TR_Online_Trials::is_running( $child );
			$ends = TR_Online_Trials::end_date( $child );
			$left = $runs ? (int) TR_Online_Trials::days_left( $child ) : 0;
			$out .= '<div class="tr-part">' . self::pill( $runs ? __( 'Active trial', 'tangnest-robotics' ) : ucfirst( $status ), [ TR_Online_Trials::STATUS_ACTIVE => 'trial', TR_Online_Trials::STATUS_SUSPENDED => 'bad' ][ $status ] ?? 'good' )
				. self::line( $child->first_name )
				. ( '' === (string) $ends ? '' : self::line( $runs
					/* translators: 1: date, 2: number of days */
					? sprintf( _n( 'Ends %1$s (%2$d day left)', 'Ends %1$s (%2$d days left)', $left, 'tangnest-robotics' ), $ends, $left )
					/* translators: %s: date */
					: sprintf( __( 'Trial end: %s', 'tangnest-robotics' ), $ends ) ) ) . '</div>';
		}

		return '' === $out ? '—' : $out . '<a class="tr-link" href="' . esc_url( self::edit_url( $item ) ) . '">' . esc_html__( 'Change', 'tangnest-robotics' ) . '</a>';
	}

	/** v0.18.1: the same links as on Families, through the same code. */
	public function column_link_status( $item ): string {
		$link = TR_Admin_Menu::family_link_actions( $item, 'online' );
		$send = TR_Admin_Menu::family_send_actions( $item, 'online' );
		$out  = self::action( 'copy_link', $link['copy_link'], 'copy' )
			. self::action( 'send_link_whatsapp', $send['send_link_whatsapp'], 'chat', __( 'Send |WhatsApp', 'tangnest-robotics' ) )
			. self::action( 'send_link_email', $send['send_link_email'], 'mail', __( 'Send |Email', 'tangnest-robotics' ) );
		$due = $this->unpaid( $item )[0] ?? null;
		if ( null !== $due ) {
			$out .= self::action( 'send_reminder_email', $this->reminder_link( $item, $due, 'send_reminder_email' ), 'mail', 'overdue' === TR_Invoices::effective_status( $due ) ? __( 'Send |Overdue Notice', 'tangnest-robotics' ) : __( 'Send |Reminder', 'tangnest-robotics' ) );
		}

		return '<div class="tr-row-actions">' . $out . '</div>'
			/* translators: 1: state of the access link, 2: state of the link in automatic messages */
			. self::line( sprintf( __( 'Link: %1$s · in messages: %2$s', 'tangnest-robotics' ), TR_Access_Tokens::status_label( $item ), TR_Message_Tokens::status_label( $item ) ) )
			. self::line( TR_Profile::password_label( $item ) );
	}

	/** @return object[] The unpaid invoices, oldest first. */
	private function unpaid( object $item ): array {
		return array_values( array_filter( $item->invoices, static fn( $invoice ) => in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ) );
	}

	private static function link( string $url, string $words, string $more = '' ): string {
		return '<a href="' . esc_url( $url ) . '"' . $more . '>' . esc_html( $words ) . '</a>';
	}

	/** " #12", when the family has several invoices. */
	private static function number( object $item, object $invoice ): string {
		return count( $item->invoices ) > 1 ? ' #' . (int) $invoice->id : '';
	}

	/** The reminders of the Invoices screen, which come back here. WhatsApp opens in a new tab. */
	private function reminder_link( object $item, object $invoice, string $action ): string {
		$whatsapp = 'send_reminder_whatsapp' === $action;

		return self::link(
			TR_Online_Page::reminder_url( (int) $invoice->id, $action ),
			( $whatsapp ? __( 'Send payment reminder (WhatsApp)', 'tangnest-robotics' ) : __( 'Send payment reminder (Email)', 'tangnest-robotics' ) ) . self::number( $item, $invoice ),
			$whatsapp ? ' target="_blank" rel="noopener"' : ''
		);
	}

	/**
	 * In the row: Edit, "Record payment" for the oldest unpaid invoice, and
	 * "Re-run enrollment" where a child lacks the course. The others: "More…".
	 */
	public function column_actions( $item ): string {
		$row  = [];
		$more = [ 'resend_welcome' => TR_Admin_Menu::family_send_actions( $item, 'online' )['resend_welcome'] ];
		$form = static fn( string $action, object $invoice ): string => add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => $action, 'id' => (int) $invoice->id ], admin_url( 'admin.php' ) );
		$due  = $this->unpaid( $item );

		foreach ( $item->invoices as $invoice ) {
			$id     = (int) $invoice->id;
			$number = self::number( $item, $invoice );
			$unpaid = in_array( $invoice, $due, true );
			$first  = $unpaid && $due[0] === $invoice;

			if ( $unpaid ) {
				$pay = self::link( $form( 'record_payment', $invoice ), __( 'Record payment', 'tangnest-robotics' ) . $number );
				if ( $first ) {
					$row['record_payment'] = self::action( 'record_payment', $pay, '', __( 'Record |Payment', 'tangnest-robotics' ) . $number );
				} else {
					$more[ "record_payment_$id" ]      = $pay;
					$more[ "send_reminder_email_$id" ] = $this->reminder_link( $item, $invoice, 'send_reminder_email' );
				}
				if ( TR_Payment::can_check( $invoice ) ) {
					$more[ "check_$id" ] = self::link( TR_Online_Page::row_action_url( 'check', $id ), __( 'Check with IremboPay', 'tangnest-robotics' ) . $number );
				}
				$more[ "send_reminder_whatsapp_$id" ] = $this->reminder_link( $item, $invoice, 'send_reminder_whatsapp' );
				$more[ "waive_$id" ]                  = self::link( $form( 'waive', $invoice ), __( 'Waive', 'tangnest-robotics' ) . $number );
			}

			if ( 'paid' === $invoice->status || ( $unpaid && ! empty( array_filter( TR_Invoice_Lines::students_for_invoice( (int) $item->id, $id, $this->children( $item ) ), [ 'TR_Online_Trials', 'is_running' ] ) ) ) ) {
				$rerun = self::link( TR_Online_Page::row_action_url( 'rerun', $id ), __( 'Re-run enrollment', 'tangnest-robotics' ) . $number );
				if ( in_array( $this->state( $item, $invoice ), [ 'failed', 'not_enrolled' ], true ) ) {
					$row[ "rerun_$id" ] = self::action( 'rerun', $rerun );
				} else {
					$more[ "rerun_$id" ] = $rerun;
				}
			}
		}

		$more          += array_diff_key( TR_Admin_Menu::family_link_actions( $item, 'online' ), [ 'copy_link' => 1 ] ); // Regenerate, Revoke.
		$more['delete'] = self::link(
			TR_Online_Page::row_action_url( 'delete', (int) $item->id ),
			__( 'Delete', 'tangnest-robotics' ),
			' onclick="return confirm(\'' . esc_js( __( 'Permanently delete this online family, its children, their learning accounts and the unpaid invoice? This cannot be undone.', 'tangnest-robotics' ) ) . '\');"'
		);

		return '<div class="tr-row-actions">' . self::action( 'edit', self::link( self::edit_url( $item ), __( 'Edit', 'tangnest-robotics' ) ), 'edit' ) . implode( '', $row ) . self::more( $more, self::parent_name( $item ) ) . '</div>';
	}

	public function no_items(): void {
		$narrow = array_filter( array_diff_key( self::filters(), [ 'order' => 1 ] ) );
		echo esc_html( $narrow ? __( 'No online registration matches.', 'tangnest-robotics' ) : __( 'No online-course registrations yet.', 'tangnest-robotics' ) );
	}
}
