<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/** What the lists in the new look share (v0.20.0): pictures, pills, button-style actions and page numbers. */
abstract class TR_Admin_Table extends WP_List_Table {

	/** Rows on a page. */
	protected int $each = 20;

	/** Names of the columns in the CSV file (v0.21.0), and one row of it. */
	protected function csv_header(): array {
		return [];
	}

	protected function csv_row( object $item ): array {
		return [];
	}

	/** What the list shows now, on all its pages. @return array{0:string[], 1:array[]} */
	public function export(): array {
		global $wpdb;

		unset( $_REQUEST['paged'] );
		$this->each = 1000000;
		// The packages and the families in one statement each, not a few for every row.
		TR_Programs::$at_hand = array_column( (array) $wpdb->get_results( 'SELECT * FROM ' . TR_DB::table_programs() ), null, 'id' );
		try {
			$this->prepare_items();
			$ids = array_unique( array_filter( array_map( static fn( $item ) => (int) ( $item->family_id ?? $item->id ), (array) $this->items ) ) );
			TR_Families::$at_hand = $ids ? array_column( (array) $wpdb->get_results( 'SELECT * FROM ' . TR_DB::table_families() . ' WHERE id IN (' . implode( ', ', $ids ) . ')' ), null, 'id' ) : [];

			return [ $this->csv_header(), array_map( [ $this, 'csv_row' ], (array) $this->items ) ];
		} finally {
			TR_Programs::$at_hand = TR_Families::$at_hand = null;
		}
	}

	protected function get_table_classes(): array {
		return [ 'widefat', 'tr-table', 'tr-table--' . $this->_args['plural'] ];
	}

	/** Page numbers under the table only: "Showing 1–20 of 37". */
	protected function pagination( $which ): void {
		if ( 'bottom' !== $which || empty( $this->_pagination_args['total_items'] ) ) {
			return;
		}

		$total = (int) $this->_pagination_args['total_items'];
		$each  = (int) $this->_pagination_args['per_page'];
		$now   = $this->get_pagenum();
		$from  = min( $total, ( $now - 1 ) * $each + 1 );

		echo '<p class="tr-table__count">' . esc_html( sprintf(
			/* translators: 1: first row, 2: last row, 3: all rows */
			__( 'Showing %1$s–%2$s of %3$s', 'tangnest-robotics' ),
			number_format_i18n( $from ),
			number_format_i18n( min( $total, $now * $each ) ),
			number_format_i18n( $total )
		) ) . '</p>';

		// A page number must not bring an old message or a used link back.
		// WordPress puts everything of this address into each link, so it is taken out of the finished links too.
		$used = array_merge( wp_removable_query_args(), [ 'tr_notice', 'tr_show_link', 'tr_online_notice', 'tr_online_msg' ] );
		$tidy = static fn( $link ) => remove_query_arg( $used, $link );
		$here = $tidy( remove_query_arg( 'paged' ) );
		add_filter( 'paginate_links', $tidy );
		echo '<nav class="tr-table__pages" aria-label="' . esc_attr__( 'Pages', 'tangnest-robotics' ) . '">' . paginate_links( [
			'base'      => str_replace( '%', '%%', esc_url_raw( $here ) ) . ( false === strpos( $here, '?' ) ? '?' : '&' ) . 'paged=%#%',
			'format'    => '',
			'total'     => (int) $this->_pagination_args['total_pages'],
			'current'   => $now,
			'mid_size'  => 1,
			'prev_text' => '<span aria-hidden="true">&lsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Previous page', 'tangnest-robotics' ) . '</span>',
			'next_text' => '<span aria-hidden="true">&rsaquo;</span><span class="screen-reader-text">' . esc_html__( 'Next page', 'tangnest-robotics' ) . '</span>',
		] ) . '</nav>'; // paginate_links() escapes the addresses.
		remove_filter( 'paginate_links', $tidy );
	}

	/** @param string $kind good, wait, bad, trial or off. */
	protected static function pill( string $words, string $kind ): string {
		return '<span class="tr-pill tr-pill--' . esc_attr( $kind ) . '">' . esc_html( $words ) . '</span>';
	}

	/** A round picture, or the first letter. For the eye only: the name stands next to it. */
	protected static function face( string $picture, string $name, string $class = '' ): string {
		$class = trim( 'tr-face ' . $class );

		return '' !== $picture
			? '<img class="' . esc_attr( $class ) . '" src="' . esc_url( $picture ) . '" alt="" loading="lazy">'
			: '<span class="' . esc_attr( $class ) . '" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( trim( $name ), 0, 1 ) ) ) . '</span>';
	}

	protected static function child_face( int $student_id, string $name, string $class = '' ): string {
		return self::face( TR_Child_Pictures::url( TR_Child_Pictures::chosen( $student_id ) ), $name, $class );
	}

	/** The picture the parent has in the parent app. No choice made: the letter, so that staff do not see one face in every row. */
	protected static function parent_face( int $user_id, string $name ): string {
		$chosen = '' === (string) get_user_meta( $user_id, TR_Parent_Picture::META, true ) ? '' : TR_Parent_Picture::chosen( $user_id );
		$url    = TR_Parent_Picture::PORTRAIT === $chosen ? TR_Child_Pictures::image_url( 'parent-portrait', [ 'png', 'webp', 'jpg' ] ) : TR_Child_Pictures::url( (int) $chosen );

		return self::face( $url, $name );
	}

	/**
	 * The first cell of a family: the parent with picture, some small lines, and
	 * the children with theirs. $address: of the form behind the name.
	 */
	protected static function parent_cell( object $item, string $address, array $lines, array $children ): string {
		$name = self::parent_name( $item );

		return '<div class="tr-person">' . self::parent_face( (int) $item->parent_user_id, $name )
			. '<div><a class="tr-strong" href="' . esc_url( $address ) . '">' . esc_html( $name ) . '</a>'
			. implode( '', array_map( [ self::class, 'line' ], array_filter( array_map( 'strval', $lines ), 'strlen' ) ) )
			. self::kids( $children )
			. '</div></div>';
	}

	/** One line with the children: three pictures at most, all first names. */
	protected static function kids( array $children ): string {
		if ( ! $children ) {
			return '';
		}
		$faces = '';
		foreach ( array_slice( $children, 0, 3 ) as $child ) {
			$faces .= self::child_face( (int) $child->id, $child->first_name, 'tr-face--small' );
		}
		$names = array_map( static fn( $child ) => $child->first_name, $children );
		$last  = array_pop( $names );

		return '<span class="tr-kids">' . $faces . '<span>' . esc_html( $names ? implode( ', ', $names ) . ' & ' . $last : $last ) . '</span></span>';
	}

	protected static function parent_name( object $item ): string {
		return (string) ( $item->display_name ?? __( '(no user)', 'tangnest-robotics' ) );
	}

	protected static function invoice_pill( object $invoice ): string {
		$status = TR_Invoices::effective_status( $invoice );

		return self::pill( ucfirst( $status ), [ 'paid' => 'good', 'pending' => 'wait', 'overdue' => 'bad' ][ $status ] ?? 'off' );
	}

	/** The packages above a list. */
	protected static function package_filter( array $packages, int $chosen, string $all, string $label ): void {
		?>
		<select name="package_id" aria-label="<?php echo esc_attr( $label ); ?>">
			<option value="0"><?php echo esc_html( $all ); ?></option>
			<?php foreach ( $packages as $package ) : ?><option value="<?php echo esc_attr( $package->id ); ?>" <?php selected( $chosen, (int) $package->id ); ?>><?php echo esc_html( $package->name ); ?></option><?php endforeach; ?>
		</select>
		<?php
	}

	/** One value of the address, cleaned. */
	protected static function asked( string $name ): string {
		return isset( $_REQUEST[ $name ] ) && is_string( $_REQUEST[ $name ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $name ] ) ) : '';
	}

	/**
	 * A row action as a button. $link is the finished, escaped link, with its
	 * nonce and its confirmation: they are never touched here. $short: fewer
	 * words on the button; the whole words become its tooltip. What stands before
	 * "|" in them is left out where there is little room.
	 */
	protected static function action( string $key, string $link, string $icon = '', string $short = '' ): string {
		$icon  = '' !== $icon ? TR_Admin_Shell::icon( $icon ) : '';
		$parts = explode( '|', $short, 2 );
		$label = isset( $parts[1] ) ? '<span class="tr-roomy">' . esc_html( $parts[0] ) . '</span>' . esc_html( $parts[1] ) : esc_html( $short );
		$link = preg_replace_callback( '#^<a (.*)>([^<>]*)</a>$#s', static function ( array $m ) use ( $icon, $short, $label ): string {
			return '<a ' . ( '' !== $short ? 'title="' . $m[2] . '" ' : '' ) . $m[1] . '>' . $icon . ( '' !== $short ? $label : $m[2] ) . '</a>';
		}, $link );

		return '<span class="tr-row-action tr-row-action--' . esc_attr( $key ) . '">' . $link . '</span>';
	}

	/** "More...": opens without JavaScript and with the keyboard. @param array<string, string> $actions key => finished link. */
	protected static function more( array $actions, string $name ): string {
		$items = '';
		foreach ( $actions as $key => $link ) {
			$items .= self::action( $key, $link );
		}

		return '' === $items ? '' : '<details class="tr-more" name="tr-more"><summary>' . esc_html__( 'More…', 'tangnest-robotics' )
			. '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></summary><div>' . $items . '</div></details>';
	}

	/** One small grey line. */
	protected static function line( string $words, string $class = '' ): string {
		return '<span class="' . esc_attr( trim( 'tr-line ' . $class ) ) . '">' . esc_html( $words ) . '</span>';
	}

	/** Whole amounts without decimals. */
	protected static function money( float $amount ): string {
		return number_format( $amount, floor( $amount ) === $amount ? 0 : 2 ) . ' RWF';
	}
}
