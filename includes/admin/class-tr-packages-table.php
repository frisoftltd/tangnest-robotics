<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** The list of Robotics → Packages in the new look (v0.20.2). */
class TR_Packages_Table extends TR_Admin_Table {
	const PER_PAGE = 50;

	/** Families per package. Read once for all rows. */
	private array $families = [];

	public function __construct() {
		parent::__construct( [
			'singular' => 'package',
			'plural'   => 'packages',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'name'     => __( 'Package Name', 'tangnest-robotics' ),
			'course'   => __( 'Course', 'tangnest-robotics' ),
			'code'     => __( 'Product Code', 'tangnest-robotics' ),
			'price'    => __( 'Pricing (1 / 2 / 3 / each more)', 'tangnest-robotics' ),
			'form'     => __( 'Public Forms', 'tangnest-robotics' ),
			'families' => __( 'Families', 'tangnest-robotics' ),
			'status'   => __( 'Status', 'tangnest-robotics' ),
			'actions'  => __( 'Actions', 'tangnest-robotics' ),
		];
	}

	/** The tab: one of the statuses, or '' for all. */
	private function status(): string {
		$status = self::asked( 'status' );

		return in_array( $status, TR_Programs::STATUSES, true ) ? $status : '';
	}

	public function prepare_items(): void {
		$total = TR_Programs::count( [ 'status' => $this->status() ] );

		$this->items    = TR_Programs::get_list( [ 'status' => $this->status(), 'orderby' => 'name', 'per_page' => self::PER_PAGE, 'page' => $this->get_pagenum() ] );
		$this->families = TR_Programs::family_counts();

		$this->_column_headers = [ $this->get_columns(), [], [] ];
		$this->set_pagination_args( [
			'total_items' => $total,
			'per_page'    => self::PER_PAGE,
			'total_pages' => (int) ceil( $total / self::PER_PAGE ),
		] );
	}

	protected function get_views(): array {
		$out = [];
		foreach ( [ '' => __( 'All Packages', 'tangnest-robotics' ), 'active' => __( 'Active', 'tangnest-robotics' ), 'inactive' => __( 'Inactive', 'tangnest-robotics' ) ] as $status => $label ) {
			$url                    = add_query_arg( [ 'page' => TR_Packages_Page::PAGE ] + ( '' !== $status ? [ 'status' => $status ] : [] ), admin_url( 'admin.php' ) );
			$out[ $status ?: 'all' ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $this->status() === $status ? ' class="current" aria-current="page"' : '', esc_html( $label ), TR_Programs::count( [ 'status' => $status ] ) );
		}

		return $out;
	}

	// ----------------------------------------------------------------- the cells

	private static function link( string $url, string $words, string $more = '' ): string {
		return '<a href="' . esc_url( $url ) . '"' . $more . '>' . esc_html( $words ) . '</a>';
	}

	private static function warning( string $words ): string {
		return '<br><span class="tr-warning-flag">' . esc_html( $words ) . '</span>';
	}

	public function column_name( $item ): string {
		$notes = wp_trim_words( (string) ( $item->notes ?? '' ), 8 );

		return '<a class="tr-strong" href="' . esc_url( TR_Packages_Page::edit_url( (int) $item->id ) ) . '">' . esc_html( $item->name ) . '</a>'
			/* translators: %d: number of months */
			. ( TR_Programs::has_duration( $item ) ? self::line( sprintf( _n( 'Default duration: %d month', 'Default duration: %d months', (int) $item->duration_months, 'tangnest-robotics' ), (int) $item->duration_months ) ) : '' )
			. ( '' !== $notes ? self::line( $notes ) : '' );
	}

	public function column_course( $item ): string {
		return '' !== (string) ( $item->course ?? '' ) ? esc_html( $item->course ) : '—';
	}

	public function column_code( $item ): string {
		$code = (string) ( $item->irembopay_product_code ?? '' );

		return ( '' !== $code ? esc_html( $code ) : '—' )
			. ( 'active' === $item->status && '' === $code ? self::warning( __( '⚠ No product code — online payment will not work.', 'tangnest-robotics' ) ) : '' );
	}

	public function column_price( $item ): string {
		$missing = 'active' === $item->status ? TR_Programs::missing_price_labels( $item ) : [];

		return esc_html( TR_Programs::price_table_summary( $item ) . ' RWF' )
			/* translators: %s: comma-separated list of missing counts */
			. ( $missing ? self::warning( sprintf( __( '⚠ Incomplete pricing — missing %s.', 'tangnest-robotics' ), implode( ', ', $missing ) ) ) : '' );
	}

	/** One public form. $why: what keeps a ticked package off it. */
	private static function on_form( string $form, bool $ticked, array $why ): string {
		$shows = $ticked && ! $why;
		$words = $shows ? __( 'Visible', 'tangnest-robotics' ) : ( $ticked ? __( 'Ticked, but not showing', 'tangnest-robotics' ) : __( 'Hidden', 'tangnest-robotics' ) );

		return '<span class="tr-form-state tr-form-state--' . ( $shows ? 'yes' : ( $ticked ? 'held' : 'no' ) ) . '">' . TR_Admin_Shell::icon( $shows ? 'paid' : 'hidden' )
			. '<span>' . esc_html( $form . ': ' . $words ) . ( $ticked && $why ? self::warning( ucfirst( implode( '; ', $why ) ) ) : '' ) . '</span></span>';
	}

	public function column_form( $item ): string {
		return self::on_form( __( 'Online', 'tangnest-robotics' ), ! empty( $item->show_on_online_form ), TR_Programs::online_blockers( $item ) )
			. self::on_form( __( 'Camp', 'tangnest-robotics' ), ! empty( $item->show_on_registration ), TR_Programs::registration_blockers( $item ) );
	}

	public function column_families( $item ): string {
		$n = $this->families[ (int) $item->id ]['all'] ?? 0;

		/* translators: %d: number of families */
		return esc_html( sprintf( _n( '%d family', '%d families', $n, 'tangnest-robotics' ), $n ) );
	}

	public function column_status( $item ): string {
		return self::pill( ucfirst( $item->status ), 'active' === $item->status ? 'good' : 'off' );
	}

	public function column_actions( $item ): string {
		$id   = (int) $item->id;
		$more = [];
		if ( 'active' === $item->status ) {
			$more['archive'] = self::link( TR_Packages_Page::row_action_url( $id, 'archive' ), __( 'Archive', 'tangnest-robotics' ) );
		}
		/* translators: %s: package name */
		$ask            = sprintf( __( 'Permanently delete package "%s"? This cannot be undone.', 'tangnest-robotics' ), $item->name );
		$more['delete'] = self::link( TR_Packages_Page::row_action_url( $id, 'delete' ), __( 'Delete', 'tangnest-robotics' ), ' onclick="return confirm(\'' . esc_js( $ask ) . '\');"' );

		return '<div class="tr-row-actions">'
			. self::action( 'edit', self::link( TR_Packages_Page::edit_url( $id ), __( 'Edit', 'tangnest-robotics' ) ), 'edit' )
			. self::action( 'pricing', self::link( TR_Packages_Page::edit_url( $id ) . '#tr-prices', __( 'Pricing', 'tangnest-robotics' ) ) )
			. self::more( $more, (string) $item->name ) . '</div>';
	}

	public function no_items(): void {
		esc_html_e( 'No packages yet.', 'tangnest-robotics' );
	}
}
