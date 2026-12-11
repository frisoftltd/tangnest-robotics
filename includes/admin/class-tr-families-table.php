<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Families list. Joins wp_users/wp_usermeta directly (with prepare()) since
 * TR_Families itself stays a thin wrapper over its own table only.
 */
class TR_Families_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct( [
			'singular' => 'family',
			'plural'   => 'families',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'parent_name'      => __( 'Parent', 'tangnest-robotics' ),
			'email'            => __( 'Email', 'tangnest-robotics' ),
			'phone'            => __( 'Phone', 'tangnest-robotics' ),
			'active_students'  => __( 'Active Students', 'tangnest-robotics' ),
			'package'          => __( 'Package', 'tangnest-robotics' ),
			'monthly_amount'   => __( 'Monthly Amount', 'tangnest-robotics' ),
			'progress'         => __( 'Progress', 'tangnest-robotics' ),
			'billing_day'      => __( 'Billing Day', 'tangnest-robotics' ),
			'next_billing'     => __( 'Next Billing Date', 'tangnest-robotics' ),
			'balance'          => __( 'Balance', 'tangnest-robotics' ),
			'last_payment'     => __( 'Last Payment', 'tangnest-robotics' ),
			'link_status'      => __( 'Access Link', 'tangnest-robotics' ),
			'message_link'     => __( 'Message Link', 'tangnest-robotics' ),
			'status'           => __( 'Status', 'tangnest-robotics' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'monthly_amount' => [ 'monthly_amount', false ],
			'billing_day'    => [ 'billing_day', false ],
			'status'         => [ 'status', false ],
		];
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

		$per_page     = 20;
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
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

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

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
		$this->set_pagination_args( [
			'total_items' => $total,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		] );
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'email':
				return esc_html( $item->user_email ?? '' );
			case 'phone':
				return esc_html( $item->phone ?? '' );
			case 'active_students':
				return esc_html( (string) $item->active_students );
			case 'package':
				if ( empty( $item->package_id ) ) {
					return '<span class="tr-warning-flag">' . esc_html__( '⚠ No package', 'tangnest-robotics' ) . '</span>';
				}
				$package = TR_Programs::get( (int) $item->package_id );
				return esc_html( $package->name ?? __( '(deleted)', 'tangnest-robotics' ) );
			case 'monthly_amount':
				return $this->format_monthly_amount( $item );
			case 'progress':
				return esc_html( TR_Families::progress_label( $item ) );
			case 'billing_day':
				return (int) $item->billing_day > 0 ? esc_html( (string) (int) $item->billing_day ) : esc_html__( 'Not set', 'tangnest-robotics' );
			case 'next_billing':
				$next = TR_Families::next_billing_date( (int) $item->id );
				return $next ? esc_html( $next ) : '&#8212;';
			case 'balance':
				$balance = TR_Invoices::family_balance( (int) $item->id );
				return esc_html( number_format( $balance, 2 ) ) . ' RWF';
			case 'last_payment':
				$last = TR_Invoices::last_payment_for_family( (int) $item->id );
				return $last && $last->paid_at ? esc_html( substr( $last->paid_at, 0, 10 ) ) : esc_html__( 'Never', 'tangnest-robotics' );
			case 'status':
				return esc_html( ucfirst( $item->status ) );
			default:
				return '';
		}
	}

	/**
	 * Negotiated badge (v0.10.0 Task 3) — and a warning flag in place of
	 * it the moment that negotiated rate goes stale, since the figure
	 * shown then is whatever was last written, not necessarily what the
	 * family would actually be billed next.
	 */
	private function format_monthly_amount( object $item ): string {
		$amount = esc_html( $item->monthly_amount ) . ' RWF';

		if ( null === $item->negotiated_amount ) {
			return $amount;
		}

		if ( TR_Families::is_negotiated_stale( $item ) ) {
			return $amount . ' <span class="tr-warning-flag">' . esc_html__( '⚠ Negotiated rate needs review', 'tangnest-robotics' ) . '</span>';
		}

		return $amount . ' <span class="tr-badge tr-badge--negotiated">' . esc_html__( 'Negotiated', 'tangnest-robotics' ) . '</span>';
	}

	public function column_parent_name( $item ): string {
		$edit_url = add_query_arg(
			[ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $item->id ],
			admin_url( 'admin.php' )
		);

		$name = $item->display_name ?? __( '(no user)', 'tangnest-robotics' );

		$actions = [
			'edit' => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'Edit', 'tangnest-robotics' ) ),
		];

		$actions['resend_welcome'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $this->row_action_url( $item->id, 'resend_welcome' ) ),
			esc_html__( 'Resend welcome email', 'tangnest-robotics' )
		);

		// New tab: hits our own handler first (logs the send, generates or
		// reuses the token), which then issues the raw header() redirect to
		// web.whatsapp.com. Opening in a new tab just means that landing
		// happens there instead of navigating the admin away from the list.
		$actions['send_link_whatsapp'] = sprintf(
			'<a href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( $this->row_action_url( $item->id, 'send_link_whatsapp' ) ),
			esc_html__( 'Send access link (WhatsApp)', 'tangnest-robotics' )
		);

		$actions['send_link_email'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $this->row_action_url( $item->id, 'send_link_email' ) ),
			esc_html__( 'Send access link (Email)', 'tangnest-robotics' )
		);

		$actions['create_invoice'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'create_invoice', 'id' => $item->id ], admin_url( 'admin.php' ) ) ),
			esc_html__( 'Create invoice', 'tangnest-robotics' )
		);

		$actions['delete'] = sprintf(
			'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
			esc_url( $this->row_action_url( $item->id, 'delete' ) ),
			esc_js( sprintf(
				/* translators: %s: parent name */
				__( 'Permanently delete the family for %s, including their children? This cannot be undone. Families with a paid invoice cannot be deleted.', 'tangnest-robotics' ),
				$name
			) ),
			esc_html__( 'Delete', 'tangnest-robotics' )
		);

		return sprintf( '<a href="%s"><strong>%s</strong></a>%s', esc_url( $edit_url ), esc_html( $name ), $this->render_actions_html( $actions ) );
	}

	/**
	 * Copy link / Regenerate / Revoke live here, next to the status text
	 * they act on, instead of crowding the Parent column with eight links.
	 */
	public function column_link_status( $item ): string {
		$status_text = esc_html( TR_Access_Tokens::status_label( $item ) );

		$actions = [
			'copy_link' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $this->row_action_url( $item->id, 'copy_link' ) ),
				esc_html__( 'Copy link', 'tangnest-robotics' )
			),
		];

		if ( ! empty( $item->access_token_hash ) ) {
			$actions['regenerate_link'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $this->row_action_url( $item->id, 'regenerate_link' ) ),
				esc_js( __( 'Generate a fresh access link for this family? The current link (on any device that has not yet consumed it) will stop working.', 'tangnest-robotics' ) ),
				esc_html__( 'Regenerate link', 'tangnest-robotics' )
			);

			$actions['revoke_link'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $this->row_action_url( $item->id, 'revoke_link' ) ),
				esc_js( __( 'Revoke this family\'s access link? They will no longer be able to use it.', 'tangnest-robotics' ) ),
				esc_html__( 'Revoke', 'tangnest-robotics' )
			);
		}

		return $status_text . '<div class="tr-access-link-actions">' . $this->render_actions_html( $actions ) . '</div>';
	}

	/**
	 * The message-token slot (spec v0.7.0) has no admin actions of its
	 * own — it mints itself automatically on the first automatic send and
	 * is then reused by every later one for as long as it stays valid
	 * (v0.8.4: see TR_Message_Tokens::get_or_generate()), and Revoke above
	 * already clears both slots at once. Just the status, so an admin can
	 * tell at a glance which of the two a parent is stuck on.
	 */
	public function column_message_link( $item ): string {
		return esc_html( TR_Message_Tokens::status_label( $item ) );
	}

	/**
	 * Builds row-actions markup by hand instead of WP core's row_actions()
	 * helper — see the identical method in TR_Invoices_Table for why (that
	 * helper always joins with a literal " | ", with no clean way to strip
	 * it via CSS without also hiding the links).
	 */
	private function render_actions_html( array $actions ): string {
		$items = '';
		foreach ( $actions as $key => $html ) {
			$items .= '<span class="tr-row-action tr-row-action--' . esc_attr( $key ) . '">' . $html . '</span>';
		}

		return '<div class="row-actions tr-row-actions">' . $items . '</div>';
	}

	private function row_action_url( int $family_id, string $action ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'tr_row_action' => $action, 'id' => $family_id ], admin_url( 'admin.php' ) ),
			'tr_family_row_action_' . $family_id
		);
	}

	public function no_items(): void {
		esc_html_e( 'No families yet.', 'tangnest-robotics' );
	}
}
