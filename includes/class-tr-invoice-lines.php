<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Invoice lines for ONLINE families (v0.15.0): which child an invoice is for,
 * and how much of it is that child's.
 *
 * Until 0.14.3 an online family had one invoice for all its children. A child
 * added later gets an invoice of its own, so "which children does this payment
 * open the course for?" needs an answer that does not depend on names (two
 * siblings can share one).
 *
 * `amount` is the price BEFORE any staff discount: editing an invoice's amount
 * never touches its lines. That is what the next child's price is based on.
 *
 * Programme and camp invoices have no lines and never get any.
 */
class TR_Invoice_Lines {

	/** Result of the 0.15.0 upgrade. "Add a child" for online families needs ok = true. */
	const UPGRADE_OPTION = 'tangnest_robotics_upgrade_0150';

	private static function table(): string {
		return TR_DB::table_invoice_lines();
	}

	/**
	 * INSERT IGNORE + the unique key: running the upgrade twice, or in two
	 * requests at once, cannot write a line twice.
	 */
	public static function insert( array $line ): bool {
		global $wpdb;

		return false !== $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . self::table() . ' (invoice_id, student_id, package_id, course_id, description, amount, is_trial, created_at) VALUES (%d, %d, %d, %d, %s, %s, %d, %s)',
			[
				(int) $line['invoice_id'],
				(int) $line['student_id'],
				(int) $line['package_id'],
				(int) $line['course_id'],
				mb_substr( (string) $line['description'], 0, 255 ),
				number_format( (float) $line['amount'], 2, '.', '' ),
				empty( $line['is_trial'] ) ? 0 : 1,
				current_time( 'mysql' ),
			]
		) );
	}

	/** @return object[] */
	public static function get_by_invoice( int $invoice_id ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE invoice_id = %d ORDER BY id ASC', [ $invoice_id ] ) );
	}

	/** Every line of a family's invoices, with the invoice's status. @return object[] */
	public static function get_by_family( int $family_id ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT l.*, i.status AS invoice_status FROM ' . self::table() . ' l INNER JOIN ' . TR_DB::table_invoices() . ' i ON i.id = l.invoice_id WHERE i.family_id = %d ORDER BY l.id ASC',
			[ $family_id ]
		) );
	}

	/**
	 * The children one invoice is for. An invoice without lines (one the
	 * upgrade could not match) covers what it always covered: every child of
	 * the family — except a child that another invoice names.
	 *
	 * @param object[] $students The family's children.
	 * @return object[]
	 */
	public static function students_for_invoice( int $family_id, int $invoice_id, array $students ): array {
		$own   = [];
		$other = [];

		foreach ( self::get_by_family( $family_id ) as $line ) {
			if ( (int) $line->invoice_id === $invoice_id ) {
				$own[ (int) $line->student_id ] = true;
			} elseif ( 'cancelled' !== $line->invoice_status ) {
				$other[ (int) $line->student_id ] = true;
			}
		}

		return array_values( array_filter( $students, static function ( $student ) use ( $own, $other ) {
			return empty( $own ) ? ! isset( $other[ (int) $student->id ] ) : isset( $own[ (int) $student->id ] );
		} ) );
	}

	/**
	 * True when the invoice belongs to the free trial. An invoice without lines
	 * (from before 0.15.0, or made by hand) only does when no other invoice of
	 * the family does.
	 */
	public static function is_trial_invoice( int $invoice_id ): bool {
		$lines = self::get_by_invoice( $invoice_id );
		if ( ! empty( $lines ) ) {
			return ! empty( $lines[0]->is_trial );
		}

		$invoice = TR_Invoices::get( $invoice_id );
		foreach ( $invoice ? self::get_by_family( (int) $invoice->family_id ) : [] as $line ) {
			if ( ! empty( $line->is_trial ) && 'cancelled' !== $line->invoice_status ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Splits an invoice total over its children the way the price table builds
	 * it up: 120,000 for three = 47,500 + 37,500 + 35,000. Always adds up to
	 * the total. Falls back to equal shares when the table does not.
	 *
	 * @return float[]
	 */
	public static function split( int $package_id, int $children, float $total ): array {
		if ( $children < 1 ) {
			return [];
		}

		$shares   = [];
		$previous = 0.0;
		for ( $n = 1; $n <= $children; $n++ ) {
			$price = TR_Families::price_for_child_count( $package_id, $n );
			if ( null === $price || $price < $previous ) {
				$shares = [];
				break;
			}
			$shares[] = round( $price - $previous, 2 );
			$previous = $price;
		}
		if ( $children === count( $shares ) && abs( array_sum( $shares ) - $total ) < 0.005 ) {
			return $shares;
		}

		$each      = floor( $total / $children );
		$shares    = array_fill( 0, $children, $each );
		$shares[0] = round( $total - $each * ( $children - 1 ), 2 );

		return $shares;
	}

	public static function delete_by_invoice( int $invoice_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE invoice_id = %d', [ $invoice_id ] ) );
	}

	/** Called BEFORE a family's unpaid invoices are deleted; the lines of a paid invoice stay with it. */
	public static function delete_non_paid_by_family( int $family_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'DELETE l FROM ' . self::table() . ' l INNER JOIN ' . TR_DB::table_invoices() . ' i ON i.id = l.invoice_id WHERE i.family_id = %d AND i.status <> %s',
			[ $family_id, 'paid' ]
		) );
	}

	// --------------------------------------------------- upgrade to 0.15.0

	/** False until the upgrade has run and its before/after counts agreed. */
	public static function upgrade_ok(): bool {
		$result = get_option( self::UPGRADE_OPTION, [] );

		return is_array( $result ) && ! empty( $result['ok'] );
	}

	/**
	 * What the upgrade must leave untouched. Only rows that existed when it
	 * started are counted, so a registration arriving meanwhile is not an error.
	 *
	 * @param int[]|null $limits Highest ids to count, from the first call.
	 */
	public static function counts( ?array $limits = null ): array {
		global $wpdb;

		$families = TR_DB::table_families();
		$students = TR_DB::table_students();
		$invoices = TR_DB::table_invoices();

		$limits = $limits ?? [
			'families' => (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$families}" ),
			'children' => (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$students}" ),
			'invoices' => (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$invoices}" ),
		];

		$out = [ 'limits' => $limits, 'families' => [], 'children' => 0, 'invoices' => [] ];

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT family_type, COUNT(*) AS n FROM {$families} WHERE id <= %d GROUP BY family_type ORDER BY family_type", [ $limits['families'] ] ) ) as $row ) {
			$out['families'][ (string) $row->family_type ] = (int) $row->n;
		}
		$out['children'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$students} WHERE id <= %d", [ $limits['children'] ] ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM {$invoices} WHERE id <= %d GROUP BY status ORDER BY status", [ $limits['invoices'] ] ) ) as $row ) {
			$out['invoices'][ (string) $row->status ] = [ 'count' => (int) $row->n, 'total' => number_format( (float) $row->total, 2, '.', '' ) ];
		}

		return $out;
	}

	/** Writes the missing lines, counts again and stores the verdict staff see. */
	public static function finish_upgrade( array $before, bool $rule_ok ): array {
		$backfill = self::backfill();
		$after    = self::counts( $before['limits'] );
		$ok       = $rule_ok && $before === $after && 0 === $backfill['errors'];

		$result = [
			'time'     => current_time( 'mysql' ),
			'ok'       => $ok,
			'rule_ok'  => $rule_ok,
			'before'   => $before,
			'after'    => $after,
			'matched'  => $backfill['matched'],
			'errors'   => $backfill['errors'],
		];
		update_option( self::UPGRADE_OPTION, $result, false );

		$ok
			? TR_Logger::info( 'v0.15.0 upgrade: counts are the same before and after', $result )
			: TR_Logger::error( 'v0.15.0 upgrade: something differs, "Add a child" stays off', $result );

		return $result;
	}

	/** Online invoices, not cancelled, that have no lines. @return object[] */
	public static function unmatched(): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			'SELECT i.* FROM ' . TR_DB::table_invoices() . ' i
			INNER JOIN ' . TR_DB::table_families() . ' f ON f.id = i.family_id
			LEFT JOIN ' . self::table() . ' l ON l.invoice_id = i.id
			WHERE ' . TR_Families::type_clause( TR_Families::online_type(), 'f.family_type' ) . " AND i.status <> 'cancelled' AND l.id IS NULL
			ORDER BY i.id ASC"
		);
	}

	/** Safe to run any number of times: only invoices without lines are looked at. */
	public static function backfill(): array {
		$out = [ 'matched' => 0, 'unmatched' => 0, 'errors' => 0 ];

		foreach ( self::unmatched() as $invoice ) {
			$lines = self::lines_for_old_invoice( $invoice );
			if ( null === $lines ) {
				$out['unmatched']++;
				continue;
			}

			$written = true;
			foreach ( $lines as $line ) {
				$written = self::insert( $line ) && $written;
			}
			if ( $written && count( self::get_by_invoice( (int) $invoice->id ) ) === count( $lines ) ) {
				$out['matched']++;
			} else {
				// Half an invoice would open the course for half the children: take it back, and say so.
				self::delete_by_invoice( (int) $invoice->id );
				$out['errors']++;
			}
		}

		return $out;
	}

	/**
	 * The lines of an invoice made before 0.15.0 — or NULL when its children
	 * are not beyond doubt. Never a guess: the family must have this one valid
	 * invoice, the same package as at registration, and exactly the children
	 * named on the invoice.
	 */
	private static function lines_for_old_invoice( object $invoice ): ?array {
		$family = TR_Families::get( (int) $invoice->family_id );
		if ( null === $family || empty( $family->package_id ) ) {
			return null;
		}

		$valid = array_filter( TR_Invoices::get_by_family( (int) $family->id ), static function ( $i ) {
			return 'cancelled' !== $i->status;
		} );
		if ( 1 !== count( $valid ) ) {
			return null;
		}

		$package  = TR_Programs::get( (int) $family->package_id );
		$snapshot = json_decode( (string) $invoice->student_snapshot, true );
		if ( null === $package || ! is_array( $snapshot ) || empty( $snapshot ) ) {
			return null;
		}

		$students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'orderby' => 'id', 'per_page' => 50 ] );
		$on_file  = array_map( [ __CLASS__, 'child_name' ], $students );
		$billed   = array_map( static function ( $row ) {
			return is_array( $row ) ? trim( (string) ( $row['student_name'] ?? '' ) ) : '';
		}, $snapshot );
		sort( $on_file );
		sort( $billed );
		if ( $on_file !== $billed ) {
			return null;
		}

		// The first figure the invoice ever had, and whether the package was changed since.
		$original = null !== $invoice->original_amount ? (float) $invoice->original_amount : (float) $invoice->amount;
		foreach ( TR_Family_Events::get_by_family( (int) $family->id ) as $event ) { // newest first, so the oldest edit wins
			if ( 'package_changed' === $event->event_type ) {
				return null;
			}
			if ( 'invoice_amount_edited' === $event->event_type && 0 === strpos( (string) $event->summary, 'Invoice #' . (int) $invoice->id . ' ' ) && is_numeric( $event->old_value ) ) {
				$original = (float) $event->old_value;
			}
		}

		$shares = self::split( (int) $package->id, count( $students ), $original );
		$trial  = TR_Online_Trials::STATUS_NONE !== TR_Online_Trials::status( $family );
		$lines  = [];
		foreach ( $students as $i => $student ) {
			$lines[] = [
				'invoice_id'  => (int) $invoice->id,
				'student_id'  => (int) $student->id,
				'package_id'  => (int) $package->id,
				'course_id'   => (int) ( $package->tutor_course_id ?? 0 ),
				'description' => self::child_name( $student ) . ' — ' . $package->name,
				'amount'      => $shares[ $i ],
				'is_trial'    => $trial,
			];
		}

		return $lines;
	}

	public static function child_name( object $student ): string {
		return trim( $student->first_name . ' ' . $student->last_name );
	}

	// -------------------------------------------------------- staff screens

	/** On every plugin screen while the upgrade is not in order. */
	public static function render_upgrade_warning(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! current_user_can( 'manage_options' ) || null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) || self::upgrade_ok() ) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'The upgrade to version 0.15.0 needs a look: "Add a child" is off for online families.', 'tangnest-robotics' ); ?></strong>
				<?php esc_html_e( 'The numbers before and after the upgrade are not the same, or a database change did not go through. Registration and payments keep working. Compare the numbers on the Online screen, then run the check again.', 'tangnest-robotics' ); ?>
				<a href="<?php echo esc_url( self::check_again_url() ); ?>"><?php esc_html_e( 'Run the check again', 'tangnest-robotics' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Handled by TR_Online_Page. */
	public static function check_again_url(): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => TR_Online::ADMIN_PAGE, 'tr_row_action' => 'match', 'id' => 1 ], admin_url( 'admin.php' ) ),
			'tr_online_row_action_match_1'
		);
	}

	/** One line of counts, for the Online screen: "online 4, camp 2 · 9 children · paid 3 (250,000 RWF)". */
	public static function counts_text( array $counts ): string {
		$families = [];
		foreach ( $counts['families'] as $type => $n ) {
			$families[] = $type . ' ' . $n;
		}
		$invoices = [];
		foreach ( $counts['invoices'] as $status => $row ) {
			$invoices[] = $status . ' ' . $row['count'] . ' (' . number_format( (float) $row['total'], 0 ) . ' RWF)';
		}

		return sprintf(
			/* translators: 1: families per type, 2: number of children, 3: invoices per status */
			__( 'families: %1$s; children: %2$d; invoices: %3$s', 'tangnest-robotics' ),
			implode( ', ', $families ) ?: '0',
			(int) $counts['children'],
			implode( ', ', $invoices ) ?: '0'
		);
	}

	/** Online screen: what the upgrade counted, and the invoices a person has to look at. No names. */
	public static function render_upgrade_box(): void {
		$result    = get_option( self::UPGRADE_OPTION, [] );
		$unmatched = self::unmatched();
		if ( empty( $result['before'] ) && empty( $unmatched ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Upgrade check (0.15.0)', 'tangnest-robotics' ); ?></h2>
		<?php if ( ! empty( $result['before'] ) ) : ?>
			<p>
				<?php echo esc_html( __( 'Before:', 'tangnest-robotics' ) . ' ' . self::counts_text( $result['before'] ) ); ?><br>
				<?php echo esc_html( __( 'After:', 'tangnest-robotics' ) . ' ' . self::counts_text( $result['after'] ) ); ?><br>
				<strong><?php echo esc_html( ! empty( $result['ok'] ) ? __( 'The numbers are the same.', 'tangnest-robotics' ) : __( 'Something differs. "Add a child" is off.', 'tangnest-robotics' ) ); ?></strong>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $unmatched ) ) : ?>
			<p><?php esc_html_e( 'These invoices could not be matched to the family\'s children without guessing (for example because a name was changed or a child was added by hand). Payments still open the course for these families, but the parent cannot add a child online. Make the children\'s names the same as on the invoice, then run the check again.', 'tangnest-robotics' ); ?></p>
			<ul style="list-style:disc;margin-left:20px;">
				<?php foreach ( $unmatched as $invoice ) : ?>
					<li><a href="<?php echo esc_url( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => (int) $invoice->family_id ], admin_url( 'admin.php' ) ) ); ?>"><?php
						/* translators: 1: invoice number, 2: family number */
						echo esc_html( sprintf( __( 'Invoice #%1$d, family %2$d', 'tangnest-robotics' ), (int) $invoice->id, (int) $invoice->family_id ) );
					?></a></li>
				<?php endforeach; ?>
			</ul>
			<p><a class="button" href="<?php echo esc_url( self::check_again_url() ); ?>"><?php esc_html_e( 'Run the check again', 'tangnest-robotics' ); ?></a></p>
		<?php endif; ?>
		<?php
	}
}
