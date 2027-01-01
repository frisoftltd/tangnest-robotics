<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The CSV files of the staff screens (v0.21.0): Families, Students, Online,
 * Camps and the months of Analytics; the export of the Invoices screen writes
 * through here too. Administrators only. A file has what the list shows now
 * (tab, filter, search), on all its pages. Never a password, a username or a
 * link of a parent or a child.
 */
class TR_Csv {
	const ARG   = 'tr_csv';
	const NONCE = 'tr_csv_export';

	/** What a list is narrowed to and sorted by. It goes from the screen's address into the button's. */
	const KEEP = [ 'status', 's', 'view', 'package_id', 'invoice', 'orderby', 'order', 'range', 'from', 'to', 'period', 'program_id', 'family_id' ];

	/** page => what makes the file: name, header, rows. */
	private static function makers(): array {
		return [
			TR_Admin_Menu::PAGE_FAMILIES  => static fn(): array => array_merge( [ 'families' ], ( new TR_Families_Table() )->export() ),
			TR_Admin_Menu::PAGE_STUDENTS  => static fn(): array => array_merge( [ 'students' ], ( new TR_Students_Table() )->export() ),
			TR_Admin_Menu::PAGE_ONLINE    => static fn(): array => array_merge( [ 'online' ], ( new TR_Online_Table() )->export() ),
			TR_Admin_Menu::PAGE_CAMPS     => static fn(): array => array_merge( [ 'camps' ], ( new TR_Camps_Table() )->export() ),
			TR_Admin_Menu::PAGE_INVOICES  => static fn(): array => array_merge( [ 'invoices' ], ( new TR_Invoices_Table() )->export() ),
			TR_Admin_Menu::PAGE_ANALYTICS => [ 'TR_Analytics_Page', 'export' ],
		];
	}

	/** The button for TR_Admin_Shell::open(). */
	public static function button( string $page ): array {
		$args = [ 'page' => $page, self::ARG => '1' ];
		foreach ( self::KEEP as $name ) {
			if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) && '' !== $_GET[ $name ] ) {
				$args[ $name ] = rawurlencode( sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) );
			}
		}

		return [ __( 'Export CSV', 'tangnest-robotics' ), wp_nonce_url( add_query_arg( $args, admin_url( 'admin.php' ) ), self::NONCE ), false, 'download' ];
	}

	/** On 'current_screen': the lists can be made, and nothing of the page is sent yet. */
	public static function maybe_send(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? $_GET['page'] : '';
		if ( ! isset( $_GET[ self::ARG ] ) || ! isset( self::makers()[ $page ] ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ), '', [ 'response' => 403 ] );
		}

		[ $name, $header, $rows ] = self::makers()[ $page ]();
		TR_Logger::info( 'CSV file exported', [ 'file' => $name, 'rows' => count( $rows ), 'by' => get_current_user_id() ] );
		self::send( $name, $header, $rows );
		exit;
	}

	public static function send( string $name, array $header, iterable $rows ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename=tangnest-' . $name . '-' . current_time( 'Y-m-d' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		self::write( $output, $header, $rows );
		fclose( $output );
	}

	/** @param resource $output */
	public static function write( $output, array $header, iterable $rows ): void {
		fwrite( $output, "\xEF\xBB\xBF" ); // Without it Excel reads é as two wrong letters.
		self::line( $output, $header );
		foreach ( $rows as $row ) {
			self::line( $output, $row );
		}
	}

	private static function line( $output, array $row ): void {
		fputcsv( $output, array_map( [ self::class, 'cell' ], $row ), ',', '"', '' ); // '': a \ in a name is only a \.
	}

	/**
	 * A spreadsheet runs a cell that begins with = + - or @, and a parent types
	 * their own name on the public forms. An apostrophe in front makes it plain
	 * text. Numbers of our own (int, float) are left alone.
	 */
	public static function cell( $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return number_format( $value, floor( $value ) === $value ? 0 : 2, '.', '' );
		}

		$value = (string) $value;

		return 1 === preg_match( '/^[\s\x00-\x1F\x{00A0}\x{200B}-\x{200F}\x{2060}\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $value ) || 1 !== preg_match( '//u', $value )
			? "'" . $value
			: $value;
	}

	/** +250788123456 as 0788-123-456. As a plain number a spreadsheet would eat the 0, and the + is a formula to it. */
	public static function phone( string $phone ): string {
		return (string) preg_replace( '/^(?:\+250|0)(\d{3})(\d{3})(\d{3})$/', '0$1-$2-$3', $phone );
	}

	/** The names of children in one cell. */
	public static function names( array $children ): string {
		return implode( '; ', array_map( [ 'TR_Invoice_Lines', 'child_name' ], $children ) );
	}

	public static function date( ?string $date ): string {
		return TR_Families::is_date_set( $date ) ? substr( (string) $date, 0, 10 ) : '';
	}
}
