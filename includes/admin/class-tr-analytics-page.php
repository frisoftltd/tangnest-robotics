<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Robotics → Analytics (v0.21.0). Reads only; everything here is counted from
 * the invoices and children themselves by TR_Admin_Stats::analytics().
 *
 * The month of an invoice: for programme families the invoice's own month, as
 * on the Invoices screen; camp and online invoices are paid once, for a time
 * that can end months later, so they count in the month they were issued.
 * "Collected" is what is paid of the invoices of that month, whenever it was
 * paid. What only today knows (children, trials, lessons) says "now".
 *
 * The charts are inline SVG without a library: the places across are in
 * percent, so words and lines keep their size on every screen.
 */
class TR_Analytics_Page {
	const RANGES = [ 1, 3, 6, 12 ];
	const USUAL  = 3;

	const PLOT   = 190; // Height of the bars' space, in px.
	const ABOVE  = 26;  // Room for a value above the highest bar.

	// ------------------------------------------------------------- the months

	/** @return string 'Y-m', $by months later. */
	private static function move( string $month, int $by ): string {
		return ( new DateTimeImmutable( $month . '-01' ) )->modify( sprintf( '%+d months', $by ) )->format( 'Y-m' );
	}

	/** Every month from the first to the last, both included. @return string[] */
	private static function between( string $from, string $to ): array {
		$out = [];
		for ( $month = $from; $month <= $to; $month = self::move( $month, 1 ) ) {
			$out[] = $month;
		}

		return $out;
	}

	/** The months one can choose: from the oldest invoice to the newest, and at least the last twelve. */
	private static function choices( array $all ): array {
		$now    = current_time( 'Y-m' );
		$months = array_merge( array_keys( $all['months'] ), [ $now, self::move( $now, -11 ) ] );

		return self::between( min( $months ), max( $months ) );
	}

	/** From the address. @return array{0:string, 1:string, 2:int} first month, last month, and 1, 3, 6, 12 or 0 for a range of one's own. */
	public static function range( array $all ): array {
		$asked = static fn( string $name ): string => isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
		$good  = static fn( string $month ): bool => 1 === preg_match( '/^\d{4}-(?:0[1-9]|1[0-2])$/', $month );
		$from  = $asked( 'from' );
		$to    = $asked( 'to' );
		if ( $good( $from ) && $good( $to ) ) {
			$choices = self::choices( $all );
			$fit     = static fn( string $month ): string => max( $choices[0], min( end( $choices ), $month ) );

			return [ $fit( min( $from, $to ) ), $fit( max( $from, $to ) ), 0 ];
		}

		$months = in_array( (int) $asked( 'range' ), self::RANGES, true ) ? (int) $asked( 'range' ) : self::USUAL;
		$now    = current_time( 'Y-m' );

		return [ self::move( $now, 1 - $months ), $now, $months ];
	}

	private static function name( string $month, string $format = 'F Y' ): string {
		return date_i18n( $format, strtotime( $month . '-01' ) );
	}

	// ------------------------------------------------------------ the numbers

	/**
	 * The sum of some months. $type: one kind of family only.
	 *
	 * @return array invoiced, collected, outstanding, collection_rate (the rule of the Invoices screen), count (invoices that are not cancelled), unpaid, methods.
	 */
	private static function sum( array $all, array $months, string $type = '' ): array {
		$totals = $methods = [];
		$count  = $unpaid = 0;
		foreach ( $months as $month ) {
			foreach ( $all['months'][ $month ] ?? [] as $row ) {
				if ( '' !== $type && $type !== $row['type'] ) {
					continue;
				}
				$totals[ $row['status'] ] = ( $totals[ $row['status'] ] ?? 0.0 ) + $row['total'];
				$count                   += 'cancelled' === $row['status'] ? 0 : $row['n'];
				$unpaid                  += in_array( $row['status'], [ 'pending', 'overdue' ], true ) ? $row['n'] : 0;
				if ( 'paid' === $row['status'] ) {
					$methods[ $row['method'] ] = ( $methods[ $row['method'] ] ?? 0.0 ) + $row['total'];
				}
			}
		}
		arsort( $methods );

		return TR_Invoices::totals_from_status_map( $totals ) + [ 'count' => $count, 'unpaid' => $unpaid, 'methods' => $methods ];
	}

	/** One row a month, oldest first. */
	private static function rows( array $all, array $months ): array {
		$out = [];
		foreach ( $months as $month ) {
			$out[ $month ] = self::sum( $all, [ $month ] ) + [ 'families' => $all['families'][ $month ] ?? 0 ];
		}

		return $out;
	}

	private static function types(): array {
		return [
			TR_Families::billing_type() => [ 'blue', __( 'In-Person Programme', 'tangnest-robotics' ) ],
			TR_Families::camp_type()    => [ 'orange', __( 'Camp', 'tangnest-robotics' ) ],
			TR_Families::online_type()  => [ 'turquoise', __( 'Online', 'tangnest-robotics' ) ],
		];
	}

	/** The file: the months of the chosen range, and in each the programme alone, which is what the Invoices screen shows. */
	public static function export(): array {
		$all          = TR_Admin_Stats::analytics();
		[ $from, $to ] = self::range( $all );
		$rows         = [];
		foreach ( self::rows( $all, self::between( $from, $to ) ) as $month => $row ) {
			$line = [ $month, $row['families'], $row['count'], $row['invoiced'], $row['collected'], $row['outstanding'], (float) $row['collection_rate'] ];
			foreach ( array_keys( self::types() ) as $type ) {
				$part = self::sum( $all, [ $month ], $type );
				array_push( $line, $part['invoiced'], $part['collected'] );
			}
			$rows[] = $line;
		}

		return [
			'months-' . $from . '-to-' . $to,
			[ 'Month', 'Families Invoiced', 'Invoices', 'Invoiced RWF', 'Collected RWF', 'Outstanding RWF', 'Paid Rate %', 'Programme Invoiced', 'Programme Collected', 'Camp Invoiced', 'Camp Collected', 'Online Invoiced', 'Online Collected' ],
			$rows,
		];
	}

	// ------------------------------------------------------------- the screen

	private static function money( float $amount ): string {
		return number_format( $amount ) . ' RWF';
	}

	/** 1,410,000 as 1.41M. */
	private static function brief( float $amount ): string {
		if ( $amount >= 999500 ) {
			return rtrim( rtrim( number_format( $amount / 1000000, 2 ), '0' ), '.' ) . 'M';
		}

		return $amount >= 1000 ? str_replace( '.0', '', number_format( $amount / 1000, $amount < 10000 ? 1 : 0 ) ) . 'K' : number_format( $amount );
	}

	private static function url( array $args = [] ): string {
		return add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_ANALYTICS ] + $args, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$all                   = TR_Admin_Stats::analytics();
		[ $from, $to, $range ] = self::range( $all );
		$months                = self::between( $from, $to );
		$rows                  = self::rows( $all, $months );
		$sum                   = self::sum( $all, $months );
		$n                     = count( $months );
		$added                 = array_sum( array_intersect_key( $all['added'], array_flip( $months ) ) );

		$before      = self::sum( $all, self::between( self::move( $from, -$n ), self::move( $from, -1 ) ) )['invoiced'];
		$against     = $before > 0
			/* translators: 1: percentage with its sign, 2: number of months */
			? sprintf( _n( '%1$s%% vs the month before', '%1$s%% vs the %2$d months before', $n, 'tangnest-robotics' ), sprintf( '%+.1f', 100 * ( $sum['invoiced'] - $before ) / $before ), $n )
			/* translators: %d: number of invoices */
			: sprintf( _n( '%d invoice', '%d invoices', $sum['count'], 'tangnest-robotics' ), $sum['count'] );

		TR_Admin_Shell::open( [
			'page'     => TR_Admin_Menu::PAGE_ANALYTICS,
			'title'    => __( 'Analytics & Performance Reports', 'tangnest-robotics' ),
			'subtitle' => __( 'Insights on revenue, student enrollment, course activity and collection rates.', 'tangnest-robotics' ),
			'buttons'  => [ TR_Csv::button( TR_Admin_Menu::PAGE_ANALYTICS ) ],
			'before'   => static function () use ( $all, $from, $to, $range ): void { self::range_bar( $all, $from, $to, $range ); },
			'tiles'    => [
				[ 'blue', 'chart', __( 'Total Revenue Invoiced', 'tangnest-robotics' ), self::money( $sum['invoiced'] ), $against, $all['at'], false, self::spark( array_column( $rows, 'invoiced' ) ) ],
				/* translators: %s: percentage */
				[ 'turquoise', 'paid', __( 'Total Collected (Paid)', 'tangnest-robotics' ), self::money( $sum['collected'] ), sprintf( __( '%s%% collection rate', 'tangnest-robotics' ), number_format( $sum['collection_rate'], 1 ) ), $all['at'], false, self::small_bar( $sum['collection_rate'], 'turquoise' ) ],
				/* translators: %d: number of invoices */
				[ 'orange', 'clock', __( 'Outstanding Balance', 'tangnest-robotics' ), self::money( $sum['outstanding'] ), sprintf( _n( '%d unpaid invoice', '%d unpaid invoices', $sum['unpaid'], 'tangnest-robotics' ), $sum['unpaid'] ), $all['at'], false, self::small_bar( $sum['invoiced'] > 0 ? 100 - $sum['collection_rate'] : 0, 'orange' ) ],
				/* translators: %d: number of children */
				[ 'purple', 'families', __( 'Active Students, now', 'tangnest-robotics' ), number_format_i18n( array_sum( $all['active'] ) ), sprintf( _n( '%d child added in these months', '%d children added in these months', $added, 'tangnest-robotics' ), $added ), $all['at'] ],
			],
		] );
		?>
			<div class="tr-two">
				<section class="tr-box tr-trend">
					<div class="tr-trend__head">
						<h2><?php esc_html_e( 'Revenue & Collections Trend', 'tangnest-robotics' ); ?> <small><?php esc_html_e( 'Invoiced and collected, by invoice month', 'tangnest-robotics' ); ?></small></h2>
						<p class="tr-legend"><span><i class="tr-is-blue"></i><?php esc_html_e( 'Invoiced', 'tangnest-robotics' ); ?></span><span><i class="tr-is-turquoise"></i><?php esc_html_e( 'Collected', 'tangnest-robotics' ); ?></span></p>
					</div>
					<?php echo self::chart( $rows ); // Escaped where it is built. ?>
					<p class="tr-trend__sum"><strong><?php
						/* translators: 1: amount, 2: amount */
						echo esc_html( sprintf( __( 'Total: %1$s RWF invoiced | %2$s RWF collected', 'tangnest-robotics' ), self::brief( $sum['invoiced'] ), self::brief( $sum['collected'] ) ) );
					?></strong></p>
				</section>
				<section class="tr-box">
					<h2><?php esc_html_e( 'Student Enrollment by Category', 'tangnest-robotics' ); ?> <small><?php esc_html_e( 'Active students now', 'tangnest-robotics' ); ?></small></h2>
					<?php self::donut( $all['active'] ); ?>
				</section>
				<section class="tr-box tr-months">
					<h2><?php esc_html_e( 'Monthly Summary Breakdown', 'tangnest-robotics' ); ?> <small>RWF</small></h2>
					<?php self::table( $all, $months, $sum ); ?>
					<?php self::notes( $all, $months, $range ); ?>
				</section>
				<section class="tr-box">
					<h2><?php esc_html_e( 'Course Activity & Retention', 'tangnest-robotics' ); ?></h2>
					<?php self::activity( $all['trials'] ); ?>
					<h3><?php esc_html_e( 'Payments by Method', 'tangnest-robotics' ); ?> <small><?php esc_html_e( 'Collected in the chosen months', 'tangnest-robotics' ); ?></small></h3>
					<?php self::methods( $sum['methods'], $sum['collected'] ); ?>
				</section>
			</div>
		<?php
		TR_Admin_Shell::close();
	}

	private static function range_bar( array $all, string $from, string $to, int $range ): void {
		/* translators: %d: number of months */
		$name = static fn( int $months ): string => 12 === $months ? __( '1 Year', 'tangnest-robotics' ) : sprintf( _n( '%d Month', '%d Months', $months, 'tangnest-robotics' ), $months );
		$list = array_reverse( self::choices( $all ) );
		?>
		<div class="tr-range">
			<nav aria-label="<?php esc_attr_e( 'Months shown', 'tangnest-robotics' ); ?>">
				<?php foreach ( self::RANGES as $months ) : ?><a href="<?php echo esc_url( self::url( [ 'range' => $months ] ) ); ?>"<?php echo $months === $range ? ' class="is-here" aria-current="true"' : ''; ?>><?php echo esc_html( $name( $months ) ); ?></a><?php endforeach; ?>
			</nav>
			<form method="get"<?php echo 0 === $range ? ' class="is-here"' : ''; ?>>
				<input type="hidden" name="page" value="<?php echo esc_attr( TR_Admin_Menu::PAGE_ANALYTICS ); ?>">
				<span><?php esc_html_e( 'Custom Range:', 'tangnest-robotics' ); ?></span>
				<?php foreach ( [ 'from' => [ $from, __( 'First month', 'tangnest-robotics' ) ], 'to' => [ $to, __( 'Last month', 'tangnest-robotics' ) ] ] as $field => [ $chosen, $label ] ) : ?>
					<?php echo 'to' === $field ? '<span aria-hidden="true">–</span>' : ''; ?>
					<select name="<?php echo esc_attr( $field ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
						<?php foreach ( $list as $month ) : ?><option value="<?php echo esc_attr( $month ); ?>" <?php selected( $chosen, $month ); ?>><?php echo esc_html( self::name( $month, 'M Y' ) ); ?></option><?php endforeach; ?>
					</select>
				<?php endforeach; ?>
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'tangnest-robotics' ); ?></button>
			</form>
		</div>
		<?php
	}

	// ------------------------------------------------------------- the pictures

	/** The end of the scale: the lines stand at round amounts. @return array{0:float, 1:float} top, step. */
	private static function scale( float $most ): array {
		$size = 10 ** floor( log10( $most / 4 ) );
		foreach ( [ 1, 2, 2.5, 5, 10 ] as $times ) {
			if ( $times * $size * 4 >= $most ) {
				break;
			}
		}
		$step = $times * $size;

		return [ $step * ceil( $most / $step ), $step ];
	}

	/** Bars and lines: invoiced and collected. */
	private static function chart( array $rows ): string {
		return self::drawing( $rows, [ 'invoiced' => 'blue', 'collected' => 'turquoise' ], true, __( 'Invoiced and collected for each month. The same numbers are in the table below.', 'tangnest-robotics' ) );
	}

	/** Lines only, for the Invoices screen: outstanding and collected. $rows: 'Y-m' => invoiced, collected, outstanding. */
	public static function lines( array $rows ): string {
		return self::drawing( $rows, [ 'outstanding' => 'orange', 'collected' => 'turquoise' ], false, __( 'Collected and outstanding for each month. The same numbers are in the Monthly Summary.', 'tangnest-robotics' ), 240 );
	}

	/** $series: what is drawn, and its colour; the first one is the higher in the legend's order. $with_bars: also bars, and the value of the first. */
	private static function drawing( array $rows, array $series, bool $with_bars, string $label, int $plot = self::PLOT ): string {
		$n    = count( $rows );
		$base = self::ABOVE + $plot;
		$tall = $base + ( $n > 4 ? 40 : 26 ); // More than four months: short names, with the year under them.
		$most = (float) max( array_merge( ...array_map( static fn( string $what ): array => array_column( $rows, $what ), array_keys( $series ) ) ) );
		if ( $most <= 0 ) {
			return '<p class="tr-chart__none">' . esc_html__( 'No invoices in these months.', 'tangnest-robotics' ) . '</p>';
		}
		[ $top, $step ] = self::scale( $most );

		$y     = static fn( float $value ): string => sprintf( '%.1F', $base - $plot * $value / $top );
		$x     = static fn( int $i, float $move = 0.0 ): string => sprintf( '%.3F', ( $i + 0.5 ) * 100 / $n + $move );
		$wide  = min( 5.5, 30 / $n );
		$each  = (int) ceil( $n / 12 ); // With more than twelve months, not every month has its name.
		$axis  = $grid = $bars = $lines = $dots = $words = $hover = '';

		for ( $value = 0.0; $value <= $top + 0.001; $value += $step ) {
			$axis .= '<text x="40" y="' . $y( $value ) . '" dy="4" text-anchor="end">' . esc_html( self::brief( $value ) ) . '</text>';
			$grid .= '<line class="' . ( $value > 0 ? 'tr-chart__grid' : 'tr-chart__base' ) . '" x1="0" x2="100%" y1="' . $y( $value ) . '" y2="' . $y( $value ) . '"/>';
		}

		$i    = 0;
		$last = null;
		$area = [];
		foreach ( $rows as $month => $row ) {
			foreach ( $series as $what => $colour ) {
				$left = array_key_first( $series ) === $what;
				if ( $with_bars && $row[ $what ] > 0 ) { // The foot of the bar is cut off by the frame around it, so only its top is round.
					$bars .= '<rect class="tr-is-' . $colour . '" x="' . $x( $i, $left ? -$wide : 0.0 ) . '%" width="' . sprintf( '%.3F', $wide ) . '%" y="' . $y( $row[ $what ] ) . '" height="' . sprintf( '%.1F', $plot * $row[ $what ] / $top + 6 ) . '" rx="4" transform="translate(' . ( $left ? -1 : 1 ) . ' 0)"/>';
				}
				if ( null !== $last ) {
					$lines .= '<line class="tr-is-' . $colour . '" x1="' . $x( $i - 1 ) . '%" y1="' . $y( $last[ $what ] ) . '" x2="' . $x( $i ) . '%" y2="' . $y( $row[ $what ] ) . '"/>';
				}
				$area[ $what ] = ( $area[ $what ] ?? '' ) . $x( $i ) . ',' . $y( $row[ $what ] ) . ' ';
				$dots .= $n > 1 ? '<circle class="tr-is-' . $colour . '" cx="' . $x( $i ) . '%" cy="' . $y( $row[ $what ] ) . '" r="' . ( $n > 12 ? 3 : 4.5 ) . '"/>' : '';
			}
			$skip   = 0 !== ( $n - 1 - $i ) % $each ? null : ( $n > 6 && 1 === intdiv( $n - 1 - $i, $each ) % 2 ? ' class="tr-chart__other"' : '' );
			$words .= null === $skip ? '' : '<text' . $skip . ' x="' . $x( $i ) . '%" y="' . ( $base + 19 ) . '" text-anchor="middle">' . esc_html( self::name( $month, $n > 4 ? 'M' : 'M Y' ) ) . '</text>';
			if ( $n > 4 && ( '01' === substr( $month, 5 ) || ( 0 === $i && '12' !== substr( $month, 5 ) ) ) ) {
				$words .= '<text x="' . $x( $i ) . '%" y="' . ( $base + 34 ) . '" text-anchor="middle">' . esc_html( substr( $month, 0, 4 ) ) . '</text>';
			}
			if ( $with_bars && $n <= 12 && $row['invoiced'] > 0 ) {
				$words .= '<text class="tr-chart__value' . ( $n > 6 ? ' tr-chart__many' : '' ) . '" x="' . $x( $i ) . '%" y="' . $y( $row['invoiced'] ) . '" dy="-11" text-anchor="middle">' . esc_html( $n <= 3 ? self::money( $row['invoiced'] ) : self::brief( $row['invoiced'] ) ) . '</text>';
			}
			/* translators: 1: month, 2: amount, 3: amount, 4: amount */
			$hover .= '<rect class="tr-chart__month" x="' . sprintf( '%.3F', $i * 100 / $n ) . '%" y="0" width="' . sprintf( '%.3F', 100 / $n ) . '%" height="' . $tall . '"><title>' . esc_html( sprintf( __( '%1$s: invoiced %2$s, collected %3$s, outstanding %4$s', 'tangnest-robotics' ), self::name( $month ), self::money( $row['invoiced'] ), self::money( $row['collected'] ), self::money( $row['outstanding'] ) ) ) . '</title></rect>';
			$last   = $row;
			$i++;
		}
		$wash = '';
		foreach ( $n > 1 ? ( $with_bars ? array_slice( $series, 0, 1 ) : $series ) : [] as $what => $colour ) {
			$wash .= '<polygon class="tr-chart__wash tr-is-' . $colour . '" points="' . $x( 0 ) . ',' . $base . ' ' . $area[ $what ] . $x( $n - 1 ) . ',' . $base . '"/>';
		}
		$wash = '' !== $wash ? '<svg viewBox="0 0 100 ' . $base . '" width="100%" height="' . $base . '" preserveAspectRatio="none">' . $wash . '</svg>' : '';

		return '<div class="tr-chart"><svg class="tr-chart__axis" width="46" height="' . $tall . '" aria-hidden="true">' . $axis . '</svg>'
			. '<svg class="tr-chart__plot" width="100%" height="' . $tall . '" role="img" aria-label="' . esc_attr( $label ) . '">'
			. $grid . $wash . '<svg width="100%" height="' . $base . '">' . $bars . '</svg><g class="tr-chart__lines">' . $lines . '</g><g class="tr-chart__dots">' . $dots . '</g>' . $words . $hover . '</svg></div>';
	}

	private static function donut( array $active ): void {
		$total = array_sum( $active );
		$round = 2 * M_PI * 76;
		$done  = 0.0;
		$rings = '';
		foreach ( self::types() as $type => [ $colour, $name ] ) {
			$part = $total > 0 ? $round * ( $active[ $type ] ?? 0 ) / $total : 0.0;
			if ( $part > 0 ) {
				$gap    = $part < $round - 0.01 ? min( 2.0, $part / 2 ) : 0.0;
				$rings .= '<circle class="tr-is-' . $colour . '" cx="100" cy="100" r="76" stroke-dasharray="' . sprintf( '%.2F %.2F', $part - $gap, $round - $part + $gap ) . '" stroke-dashoffset="' . sprintf( '%.2F', -$done ) . '"/>';
			}
			$done += $part;
		}
		?>
		<div class="tr-donut">
			<svg viewBox="0 0 200 200" width="200" height="200" aria-hidden="true"><circle class="tr-donut__empty" cx="100" cy="100" r="76"/><g transform="rotate(-90 100 100)"><?php echo $rings; // Numbers and our own words. ?></g><text class="tr-donut__total" x="100" y="104" text-anchor="middle"><?php echo esc_html( number_format_i18n( $total ) ); ?></text><text x="100" y="124" text-anchor="middle"><?php esc_html_e( 'Total Students', 'tangnest-robotics' ); ?></text></svg>
			<ul>
				<?php foreach ( self::types() as $type => [ $colour, $name ] ) : $here = (int) ( $active[ $type ] ?? 0 ); ?>
					<li><i class="tr-is-<?php echo esc_attr( $colour ); ?>"></i><span><strong><?php echo esc_html( $name ); ?></strong> <?php /* translators: 1: number of children, 2: percentage */ echo esc_html( sprintf( _n( '%1$d student (%2$s%%)', '%1$d students (%2$s%%)', $here, 'tangnest-robotics' ), $here, number_format( $total > 0 ? 100 * $here / $total : 0, 1 ) ) ); ?></span></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/** In a tile: the invoiced amount of each month. */
	private static function spark( array $values ): string {
		$most = max( $values );
		if ( count( $values ) < 2 || $most <= 0 ) {
			return '';
		}
		$points = [];
		foreach ( array_values( $values ) as $i => $value ) {
			$points[] = sprintf( '%.1F,%.1F', 2 + 40 * $i / ( count( $values ) - 1 ), 22 - 20 * $value / $most );
		}

		return '<svg class="tr-spark" viewBox="0 0 44 24" width="44" height="24" aria-hidden="true"><polyline points="' . implode( ' ', $points ) . '"/></svg>';
	}

	private static function small_bar( float $percent, string $colour ): string {
		return '<span class="tr-spark tr-meter" aria-hidden="true"><b class="tr-is-' . esc_attr( $colour ) . '" style="width:' . (int) round( $percent ) . '%"></b></span>';
	}

	// ----------------------------------------------------------- the lower half

	/** Every month there is, newest first, the chosen ones marked; the box scrolls and the sums stay in view. */
	private static function table( array $all, array $months, array $sum ): void {
		$known = array_merge( array_keys( $all['months'] ), $months );
		$every = array_values( array_unique( $known ) ); // Only these: one mistyped year must not fill the list with empty months.
		sort( $every );
		$rows  = self::rows( $all, $every );
		$span  = self::name( $months[0], 'M Y' ) . ( count( $months ) > 1 ? ' – ' . self::name( end( $months ), 'M Y' ) : '' );
		$sums  = [ [ count( $every ) > count( $months ) ? __( 'Chosen months', 'tangnest-robotics' ) : __( 'Total', 'tangnest-robotics' ), $span, $sum, TR_Admin_Stats::families_invoiced( $months[0], end( $months ) ) ] ];
		if ( count( $every ) > count( $months ) ) {
			$sums[] = [ __( 'All months', 'tangnest-robotics' ), '', self::sum( $all, $every ), TR_Admin_Stats::families_invoiced( $every[0], end( $every ) ) ];
		}
		$heads = [ __( 'Month', 'tangnest-robotics' ), __( 'Families', 'tangnest-robotics' ), __( 'Invoices', 'tangnest-robotics' ), __( 'Invoiced', 'tangnest-robotics' ), __( 'Collected', 'tangnest-robotics' ), __( 'Outstanding', 'tangnest-robotics' ), __( 'Paid Rate', 'tangnest-robotics' ) ];
		/* translators: %d: number of families */
		$small = static fn( array $row, int $families ): string => '<small>' . esc_html( sprintf( _n( '%d family', '%d families', $families, 'tangnest-robotics' ), $families ) )
			/* translators: %d: number of invoices */
			. '<br>' . esc_html( sprintf( _n( '%d invoice', '%d invoices', $row['count'], 'tangnest-robotics' ), $row['count'] ) ) . '</small>'; // Where it is narrow, in place of two columns.
		$cells = static function ( array $row, int $families ): void {
			foreach ( [ number_format( $families ), number_format( $row['count'] ), number_format( $row['invoiced'] ), number_format( $row['collected'] ), number_format( $row['outstanding'] ), $row['invoiced'] > 0 ? number_format( $row['collection_rate'], 1 ) . '%' : '—' ] as $i => $cell ) {
				echo '<td class="tr-num' . ( $i < 2 ? ' tr-count' : ( 2 === $i ? ' tr-invoiced' : '' ) ) . '">' . esc_html( $cell ) . '</td>';
			}
		};
		?>
		<div class="tr-months__scroll tr-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Monthly Summary Breakdown', 'tangnest-robotics' ); ?>">
			<table class="tr-monthly-summary__table">
				<thead><tr><?php foreach ( $heads as $i => $head ) : ?><th scope="col"<?php echo $i > 0 ? ' class="tr-num' . ( $i < 3 ? ' tr-count' : ( 3 === $i ? ' tr-invoiced' : '' ) ) . '"' : ''; ?>><?php echo esc_html( $head ); ?></th><?php endforeach; ?></tr></thead>
				<tbody>
					<?php foreach ( array_reverse( $rows, true ) as $month => $row ) : ?><tr<?php echo count( $sums ) > 1 && in_array( $month, $months, true ) ? ' class="is-chosen"' : ''; ?>><th scope="row"><?php echo esc_html( self::name( $month, 'M Y' ) ) . $small( $row, $row['families'] ); // Escaped where it is built. ?></th><?php $cells( $row, $row['families'] ); ?></tr><?php endforeach; ?>
				</tbody>
				<tfoot><?php foreach ( $sums as [ $name, $title, $row, $families ] ) : ?><tr class="tr-monthly-summary__total"><th scope="row"<?php echo '' !== $title ? ' title="' . esc_attr( $title ) . '"' : ''; ?>><?php echo esc_html( $name ) . $small( $row, $families ); // Escaped where it is built. ?></th><?php $cells( $row, $families ); ?></tr><?php endforeach; ?></tfoot>
			</table>
		</div>
		<?php
	}

	/** How the months are counted, the part of each kind of family, and what lies after the last month. */
	private static function notes( array $all, array $months, int $range ): void {
		$parts = [];
		foreach ( self::types() as $type => [ , $name ] ) {
			$part = self::sum( $all, $months, $type );
			/* translators: 1: kind of family, 2: amount, 3: amount */
			$parts[] = sprintf( __( '%1$s: %2$s invoiced, %3$s collected', 'tangnest-robotics' ), $name, number_format( $part['invoiced'] ), number_format( $part['collected'] ) );
		}
		echo '<p class="tr-note">' . esc_html( implode( ' · ', $parts ) ) . '</p>';
		echo '<p class="tr-note">' . esc_html__( 'Programme invoices count in their invoice month, as on the Invoices screen; camp and online invoices in the month they were issued. Waived and cancelled invoices are not in the amounts.', 'tangnest-robotics' ) . '</p>';

		$later = array_filter( array_keys( $all['months'] ), static fn( string $month ): bool => $month > end( $months ) );
		$sum   = $range > 0 && $later ? self::sum( $all, $later ) : [ 'count' => 0 ];
		if ( $sum['count'] > 0 ) {
			echo '<p class="tr-note">' . esc_html( sprintf(
				/* translators: 1: number of invoices, 2: amount */
				_n( '%1$d invoice for a later month (%2$s) is not in the chosen months.', '%1$d invoices for later months (%2$s) are not in the chosen months.', $sum['count'], 'tangnest-robotics' ),
				$sum['count'],
				self::money( $sum['invoiced'] )
			) ) . ' <a href="' . esc_url( self::url( [ 'from' => $months[0], 'to' => max( $later ) ] ) ) . '">' . esc_html__( 'Show them too', 'tangnest-robotics' ) . '</a></p>';
		}
	}

	/** A name, a bar and what it means. $percent NULL: not known yet. */
	private static function measure( string $name, ?float $percent, string $words, string $colour, string $right = '' ): void {
		?>
		<div class="tr-measure">
			<p><span><?php echo esc_html( $name ); ?></span><strong><?php echo esc_html( '' !== $right ? $right : ( null === $percent ? '—' : round( $percent ) . '%' ) ); ?></strong></p>
			<span class="tr-measure__bar"><b class="tr-is-<?php echo esc_attr( $colour ); ?>" style="width:<?php echo esc_attr( sprintf( '%.1F', (float) $percent ) ); ?>%"></b></span>
			<?php if ( '' !== $words ) : ?><small><?php echo esc_html( $words ); ?></small><?php endif; ?>
		</div>
		<?php
	}

	private static function activity( array $trials ): void {
		$lessons = TR_Admin_Stats::progress();
		$ended   = $trials['converted'] + $trials['suspended'];
		echo '<div class="tr-measures">';
		self::measure(
			__( 'Avg. Lesson Completion', 'tangnest-robotics' ),
			$lessons['percent'],
			/* translators: %d: number of children */
			0 === $lessons['children'] ? __( 'No child has a Tutor course yet', 'tangnest-robotics' ) : sprintf( _n( 'Now, based on %d child with a Tutor course', 'Now, based on %d children with a Tutor course', $lessons['children'], 'tangnest-robotics' ), $lessons['children'] ),
			'blue'
		);
		/* translators: 1: children who paid, 2: children whose trial is over */
		$words = 0 === $ended ? __( 'No free trial has ended yet', 'tangnest-robotics' ) : sprintf( _n( '%1$d of %2$d child paid', '%1$d of %2$d children paid', $ended, 'tangnest-robotics' ), $trials['converted'], $ended );
		/* translators: %d: number of trials */
		$words .= $trials['active'] > 0 ? ' · ' . sprintf( _n( '%d trial still running, not counted', '%d trials still running, not counted', $trials['active'], 'tangnest-robotics' ), $trials['active'] ) : '';
		self::measure( __( 'Free Trial Conversion, all time', 'tangnest-robotics' ), $ended > 0 ? 100 * $trials['converted'] / $ended : null, $words, 'turquoise' );
		echo '</div>';
	}

	private static function methods( array $methods, float $collected ): void {
		if ( empty( $methods ) || $collected <= 0 ) {
			echo '<p class="tr-note">' . esc_html__( 'No payments in these months.', 'tangnest-robotics' ) . '</p>';
			return;
		}
		foreach ( $methods as $method => $total ) {
			$method = (string) $method;
			$name   = [ 'irembopay' => 'IremboPay', '' => __( 'Not recorded', 'tangnest-robotics' ) ][ $method ] ?? ucfirst( str_replace( '_', ' ', $method ) );
			self::measure( $name, 100 * $total / $collected, '', 'blue', self::money( $total ) . ' (' . number_format( 100 * $total / $collected, 1 ) . '%)' );
		}
	}
}
