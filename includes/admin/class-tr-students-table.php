<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Students list. A child no longer carries its own program or progress
 * (v0.8.0) — both live on the family's package now, since siblings finish
 * together, so this table reads them from the family, not an enrollment.
 */
class TR_Students_Table extends TR_Admin_Table {

	/** Lessons done in Tutor, by the child's WordPress user id. Only for children who have their course now. */
	private array $lessons = [];

	public function __construct() {
		parent::__construct( [
			'singular' => 'student',
			'plural'   => 'students',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'student_name' => __( 'Student', 'tangnest-robotics' ),
			'family'       => __( 'Family', 'tangnest-robotics' ),
			'package'      => __( 'Assigned Package', 'tangnest-robotics' ),
			'progress'     => __( 'Current Progress', 'tangnest-robotics' ),
			'status'       => __( 'Status', 'tangnest-robotics' ),
			'actions'      => __( 'Actions', 'tangnest-robotics' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'student_name' => [ 'first_name', false ],
			'status'       => [ 'status', false ],
		];
	}

	private function base_from(): string {
		$students = TR_DB::table_students();
		$families = TR_DB::table_families();
		global $wpdb;

		return "FROM {$students} s
				LEFT JOIN {$families} f ON f.id = s.family_id
				LEFT JOIN {$wpdb->users} u ON u.ID = f.parent_user_id";
	}

	protected function get_views(): array {
		global $wpdb;

		$current  = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$base_url = admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_STUDENTS );
		$from     = $this->base_from();

		$labels = [ '' => __( 'All', 'tangnest-robotics' ) ];
		foreach ( TR_Students::STATUSES as $status_value ) {
			$labels[ $status_value ] = ucfirst( $status_value );
		}

		$out = [];
		foreach ( $labels as $status_value => $label ) {
			$count = '' === $status_value
				? (int) $wpdb->get_var( "SELECT COUNT(*) {$from}" )
				: (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from} WHERE s.status = %s", [ $status_value ] ) );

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

		$packages         = TR_Programs::get_list( [ 'per_page' => 200 ] );
		$selected_package = isset( $_REQUEST['package_id'] ) ? absint( $_REQUEST['package_id'] ) : 0;
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="tr-filter-package"><?php esc_html_e( 'Filter by package', 'tangnest-robotics' ); ?></label>
			<select name="package_id" id="tr-filter-package">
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

		$per_page     = $this->each;
		$current_page = $this->get_pagenum();
		$status       = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$package_id   = isset( $_REQUEST['package_id'] ) ? absint( $_REQUEST['package_id'] ) : 0;
		$search       = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';

		$orderby_map = [
			'first_name' => 's.first_name',
			'status'     => 's.status',
		];
		$orderby_key = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : '';
		$orderby     = $orderby_map[ $orderby_key ] ?? 's.first_name';
		$order       = isset( $_REQUEST['order'] ) && 'desc' === strtolower( wp_unslash( $_REQUEST['order'] ) ) ? 'DESC' : 'ASC';

		$where  = [ '1=1' ];
		$params = [];

		if ( in_array( $status, TR_Students::STATUSES, true ) ) {
			$where[]  = 's.status = %s';
			$params[] = $status;
		}

		if ( $package_id > 0 ) {
			$where[]  = 'f.package_id = %d';
			$params[] = $package_id;
		}

		if ( '' !== $search ) {
			$where[]  = '(s.first_name LIKE %s OR s.last_name LIKE %s OR u.display_name LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$from      = $this->base_from();

		$total = (int) $wpdb->get_var( empty( $params ) ? "SELECT COUNT(*) {$from} WHERE {$where_sql}" : $wpdb->prepare( "SELECT COUNT(*) {$from} WHERE {$where_sql}", $params ) );

		$offset          = ( max( 1, $current_page ) - 1 ) * $per_page;
		$select_params   = $params;
		$select_params[] = $per_page;
		$select_params[] = $offset;

		$sql = "SELECT s.*, f.id AS family_id, f.package_id, f.months_paid, f.status AS family_status, f.family_type, u.display_name AS parent_name
				{$from}
				WHERE {$where_sql}
				ORDER BY {$orderby} {$order}
				LIMIT %d OFFSET %d";

		$this->items = $wpdb->get_results( $wpdb->prepare( $sql, $select_params ) );
		$this->read_lessons();

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
		$this->set_pagination_args( [
			'total_items' => $total,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		] );
	}

	private function read_lessons(): void {
		$this->lessons = [];
		$courses       = [];
		foreach ( (array) $this->items as $item ) {
			$package = (int) $item->wp_user_id > 0 && 'active' === $item->status && ! empty( $item->package_id ) ? TR_Programs::get( (int) $item->package_id ) : null;
			$course  = (int) ( $package->tutor_course_id ?? 0 );
			if ( TR_Tutor_Progress::is_enrolled( $course, (int) $item->wp_user_id ) ) {
				$courses[ $course ][] = (int) $item->wp_user_id;
			}
		}
		foreach ( $courses as $course => $children ) {
			$this->lessons += TR_Tutor_Progress::counts( $course, $children );
		}
	}

	/**
	 * Reconstructs the bits of a family row TR_Families::progress_label()
	 * needs, from the columns already selected in prepare_items() — avoids
	 * a second query per row just to call a method that only reads these
	 * fields directly. 'id' is required too (v0.10.0): progress_label()
	 * calls TR_Families::total_months( $family->id ), which re-fetches the
	 * real row from the database itself rather than reading program dates
	 * off this stub.
	 */
	private function family_progress_stub( object $item ): object {
		return (object) [
			'id'          => $item->family_id,
			'status'      => $item->family_status,
			'package_id'  => $item->package_id,
			'months_paid' => $item->months_paid,
		];
	}

	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'package':
				if ( empty( $item->package_id ) ) {
					return '—';
				}
				$package = TR_Programs::get( (int) $item->package_id );
				return esc_html( $package->name ?? __( '(deleted)', 'tangnest-robotics' ) );
			case 'progress':
				return empty( $item->family_id ) ? '—' : $this->progress( $item );
			case 'status':
				return self::pill( ucfirst( $item->status ), 'active' === $item->status ? 'good' : 'off' );
			default:
				return '';
		}
	}

	/** The part of the lessons that is done; without lessons in Tutor, how far a programme family is in its months. */
	private function progress( object $item ): string {
		$family  = $this->family_progress_stub( $item );
		$words   = TR_Families::progress_label( $family );
		$lessons = $this->lessons[ (int) $item->wp_user_id ] ?? null;
		$percent = null;

		if ( null !== $lessons ) {
			$percent = 100 * $lessons['done'] / $lessons['total'];
			/* translators: 1: lessons done, 2: all lessons */
			$words  .= ' | ' . sprintf( __( '%1$d/%2$d lessons', 'tangnest-robotics' ), $lessons['done'], $lessons['total'] );
		} elseif ( 'active' === $item->status && TR_Families::billing_type() === $item->family_type && ! empty( $item->package_id ) ) {
			[ $month, $months ] = TR_Families::month_of( $family );
			$percent            = 'completed' === $item->family_status ? 100 : ( $months ? 100 * $month / $months : null );
		}

		return ( null === $percent ? '' : '<span class="tr-bar"><i><b style="width:' . (int) round( $percent ) . '%"></b></i><strong>' . (int) round( $percent ) . '%</strong></span>' ) . self::line( $words );
	}

	protected function csv_header(): array {
		return [ 'Student ID', 'First Name', 'Last Name', 'Parent', 'Family ID', 'Kind', 'Package', 'Progress', 'Lessons Done', 'Lessons', 'Status', 'Added On' ];
	}

	protected function csv_row( object $item ): array {
		$lessons = $this->lessons[ (int) $item->wp_user_id ] ?? null;

		return [
			(int) $item->id,
			(string) $item->first_name,
			(string) $item->last_name,
			(string) $item->parent_name,
			(int) $item->family_id,
			ucfirst( (string) $item->family_type ),
			empty( $item->package_id ) ? '' : (string) ( TR_Programs::get( (int) $item->package_id )->name ?? '' ),
			empty( $item->family_id ) || empty( $item->package_id ) ? '' : TR_Families::progress_label( $this->family_progress_stub( $item ) ),
			$lessons['done'] ?? '',
			$lessons['total'] ?? '',
			ucfirst( $item->status ),
			TR_Csv::date( $item->created_at ),
		];
	}

	private static function edit_url( object $item ): string {
		return add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_STUDENTS, 'action' => 'edit', 'id' => $item->id ], admin_url( 'admin.php' ) );
	}

	public function column_student_name( $item ): string {
		$name = trim( $item->first_name . ' ' . $item->last_name );

		return '<div class="tr-person">' . self::child_face( (int) $item->id, $name ) . '<div><a class="tr-strong" href="' . esc_url( self::edit_url( $item ) ) . '">' . esc_html( $name ) . '</a></div></div>';
	}

	public function column_actions( $item ): string {
		$edit = sprintf( '<a href="%s">%s</a>', esc_url( self::edit_url( $item ) ), esc_html__( 'Edit', 'tangnest-robotics' ) );
		$more = [];

		if ( 'active' === $item->status ) {
			$deactivate_url = wp_nonce_url(
				add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_STUDENTS, 'tr_row_action' => 'deactivate', 'id' => $item->id ], admin_url( 'admin.php' ) ),
				'tr_student_row_action_' . $item->id
			);
			$more['deactivate'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $deactivate_url ),
				esc_js( __( 'Deactivate this student?', 'tangnest-robotics' ) ),
				esc_html__( 'Deactivate', 'tangnest-robotics' )
			);
		} elseif ( 'withdrawn' === $item->status ) {
			$reactivate_url = wp_nonce_url(
				add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_STUDENTS, 'tr_row_action' => 'reactivate', 'id' => $item->id ], admin_url( 'admin.php' ) ),
				'tr_student_row_action_' . $item->id
			);
			$more['reactivate'] = sprintf( '<a href="%s">%s</a>', esc_url( $reactivate_url ), esc_html__( 'Reactivate', 'tangnest-robotics' ) );
		}

		return '<div class="tr-row-actions">' . self::action( 'edit', $edit, 'edit' ) . self::more( $more, trim( $item->first_name . ' ' . $item->last_name ) ) . '</div>';
	}

	public function column_family( $item ): string {
		if ( empty( $item->family_id ) ) {
			return '—';
		}

		$url = add_query_arg(
			[ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $item->family_id ],
			admin_url( 'admin.php' )
		);

		return sprintf( '<a class="tr-link" href="%s">%s</a>', esc_url( $url ), esc_html( $item->parent_name ?? __( '(no user)', 'tangnest-robotics' ) ) ) . self::line( __( 'parent', 'tangnest-robotics' ) );
	}

	public function no_items(): void {
		esc_html_e( 'No students yet.', 'tangnest-robotics' );
	}
}
