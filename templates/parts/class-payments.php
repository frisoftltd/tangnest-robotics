<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * Camp fee, or amount due, schedule and history of a programme family (v0.16.0:
 * shared by the [tangnest_parent_dashboard] shortcode and the app). Never reads the
 * request. Needs $family, $is_camp_family and $camp_dates_long.
 */
?>
			<?php if ( $is_camp_family ) : ?>

				<h3 class="tr-dashboard__section-title"><?php esc_html_e( 'Camp fee', 'tangnest-robotics' ); ?></h3>

				<?php
				$camp_invoice = TR_Camps::invoice_for_family( (int) $family->id );
				$camp_status  = $camp_invoice ? TR_Invoices::effective_status( $camp_invoice ) : '';
				?>

				<?php if ( null === $camp_invoice ) : ?>

					<div class="tr-dashboard__empty"><p><?php esc_html_e( 'No invoice yet. Please contact Tangnest.', 'tangnest-robotics' ); ?></p></div>

				<?php elseif ( 'paid' === $camp_status || 'waived' === $camp_status ) : ?>

					<div class="tr-dashboard__due-card tr-dashboard__due-card--ok">
						<p class="tr-dashboard__due-amount">
							<?php
							echo esc_html( '' !== $camp_dates_long
								? sprintf(
									/* translators: %s: camp dates, e.g. "15 to 26 December" */
									__( 'Paid — your place is confirmed for %s.', 'tangnest-robotics' ),
									$camp_dates_long
								)
								: __( 'Paid — your place is confirmed.', 'tangnest-robotics' )
							);
							?>
						</p>
						<p class="tr-dashboard__due-sub">
							<?php
							echo esc_html( number_format( (float) $camp_invoice->amount, 0 ) . ' ' . $camp_invoice->currency );
							if ( 'paid' === $camp_status && $camp_invoice->paid_at ) {
								echo ' &middot; ' . esc_html( substr( $camp_invoice->paid_at, 0, 10 ) );
								if ( ! empty( $camp_invoice->payment_method ) ) {
									echo ' &middot; ' . esc_html( ucfirst( str_replace( '_', ' ', $camp_invoice->payment_method ) ) );
								}
							}
							?>
						</p>
					</div>

				<?php elseif ( 'cancelled' === $camp_status ) : ?>

					<div class="tr-dashboard__empty"><p><?php esc_html_e( 'This registration has been cancelled. Please contact Tangnest.', 'tangnest-robotics' ); ?></p></div>

				<?php else : ?>

					<div class="tr-dashboard__due-card tr-dashboard__due-card--due">
						<p class="tr-dashboard__due-amount"><?php echo esc_html( number_format( (float) $camp_invoice->amount, 0 ) . ' ' . $camp_invoice->currency ); ?></p>
						<p class="tr-dashboard__due-sub"><?php esc_html_e( 'Pay to confirm your place.', 'tangnest-robotics' ); ?></p>
						<?php if ( TR_IremboPay_Settings::is_enabled() ) : ?>
							<?php if ( TR_Payment::is_payable( $camp_invoice ) ) : ?>
								<a class="tr-payment-button tr-payment-button--dashboard" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $camp_invoice->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
							<?php else : ?>
								<p class="tr-dashboard__due-sub"><?php esc_html_e( 'Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
					</div>

				<?php endif; ?>

			<?php else : ?>

			<?php
			$invoices = TR_Invoices::get_by_family( (int) $family->id );

			$due_invoices = array_values( array_filter( $invoices, static function ( $invoice ) {
				return in_array( $invoice->status, [ 'pending', 'overdue' ], true );
			} ) );
			usort( $due_invoices, static function ( $a, $b ) {
				return strcmp( $a->due_date, $b->due_date );
			} );

			$total_due = 0.0;
			foreach ( $due_invoices as $invoice ) {
				$total_due += (float) $invoice->amount;
			}

			$paid_invoices = array_values( array_filter( $invoices, static function ( $invoice ) {
				return 'paid' === $invoice->status;
			} ) );
			?>

			<h3 class="tr-dashboard__section-title"><?php esc_html_e( 'Amount Due', 'tangnest-robotics' ); ?></h3>

			<?php if ( empty( $due_invoices ) ) : ?>

				<div class="tr-dashboard__due-card tr-dashboard__due-card--ok">
					<p class="tr-dashboard__due-amount"><?php esc_html_e( 'You\'re up to date', 'tangnest-robotics' ); ?></p>
					<p class="tr-dashboard__due-sub"><?php esc_html_e( 'No payment is currently due.', 'tangnest-robotics' ); ?></p>
				</div>

			<?php else : ?>

				<?php
				$earliest_due = $due_invoices[0];
				$day_diff     = (int) floor( ( strtotime( $earliest_due->due_date ) - current_time( 'timestamp' ) ) / DAY_IN_SECONDS );
				$is_overdue   = 'overdue' === $earliest_due->status || $day_diff < 0;
				?>
				<div class="tr-dashboard__due-card <?php echo $is_overdue ? 'tr-dashboard__due-card--overdue' : 'tr-dashboard__due-card--due'; ?>">
					<p class="tr-dashboard__due-amount"><?php echo esc_html( number_format( $total_due, 2 ) . ' ' . $earliest_due->currency ); ?></p>
					<p class="tr-dashboard__due-sub">
						<?php
						if ( $is_overdue ) {
							printf(
								/* translators: 1: due date, 2: days overdue */
								esc_html__( 'Was due %1$s — %2$d day(s) overdue', 'tangnest-robotics' ),
								esc_html( $earliest_due->due_date ),
								absint( abs( $day_diff ) )
							);
						} else {
							printf(
								/* translators: 1: due date, 2: days remaining */
								esc_html__( 'Due %1$s — %2$d day(s) remaining', 'tangnest-robotics' ),
								esc_html( $earliest_due->due_date ),
								absint( $day_diff )
							);
						}
						?>
					</p>
					<?php if ( TR_IremboPay_Settings::is_enabled() ) : ?>
						<?php if ( TR_Payment::is_payable( $earliest_due ) ) : ?>
							<a class="tr-payment-button tr-payment-button--dashboard" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $earliest_due->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
						<?php else : ?>
							<p class="tr-dashboard__due-sub"><?php esc_html_e( 'Contact Tangnest to pay this month.', 'tangnest-robotics' ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
				</div>

			<?php endif; ?>

			<h3 class="tr-dashboard__section-title"><?php esc_html_e( 'Payment Schedule', 'tangnest-robotics' ); ?></h3>

			<?php if ( empty( $invoices ) ) : ?>

				<div class="tr-dashboard__empty"><p><?php esc_html_e( 'No invoices yet.', 'tangnest-robotics' ); ?></p></div>

			<?php else : ?>

				<div class="tr-dashboard__invoice-list">
					<?php foreach ( $invoices as $invoice ) : ?>
						<div class="tr-dashboard__invoice-row">
							<span class="tr-dashboard__invoice-period-group">
								<span class="tr-dashboard__invoice-period"><?php echo esc_html( $invoice->period ); ?></span>
								<?php $range = TR_Invoices::period_range_short( $invoice ); ?>
								<?php if ( '' !== $range ) : ?>
									<span class="tr-dashboard__invoice-range"><?php echo esc_html( $range ); ?></span>
								<?php endif; ?>
							</span>
							<span class="tr-dashboard__invoice-amount"><?php echo esc_html( number_format( (float) $invoice->amount, 2 ) . ' ' . $invoice->currency ); ?></span>
							<span class="tr-badge tr-badge--<?php echo esc_attr( $invoice->status ); ?>"><?php echo esc_html( ucfirst( $invoice->status ) ); ?></span>
							<?php if ( TR_IremboPay_Settings::is_enabled() && in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ) : ?>
								<?php if ( TR_Payment::is_payable( $invoice ) ) : ?>
									<a class="tr-payment-button tr-payment-button--small" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $invoice->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
								<?php else : ?>
									<span class="tr-dashboard__invoice-meta"><?php esc_html_e( 'Contact Tangnest to pay this month.', 'tangnest-robotics' ); ?></span>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>

			<?php endif; ?>

			<?php if ( ! empty( $paid_invoices ) ) : ?>

				<h3 class="tr-dashboard__section-title"><?php esc_html_e( 'History', 'tangnest-robotics' ); ?></h3>

				<div class="tr-dashboard__invoice-list">
					<?php foreach ( $paid_invoices as $invoice ) : ?>
						<div class="tr-dashboard__invoice-row">
							<span class="tr-dashboard__invoice-period-group">
								<span class="tr-dashboard__invoice-period"><?php echo esc_html( $invoice->period ); ?></span>
								<?php $range = TR_Invoices::period_range_short( $invoice ); ?>
								<?php if ( '' !== $range ) : ?>
									<span class="tr-dashboard__invoice-range"><?php echo esc_html( $range ); ?></span>
								<?php endif; ?>
							</span>
							<span class="tr-dashboard__invoice-amount"><?php echo esc_html( number_format( (float) $invoice->amount, 2 ) . ' ' . $invoice->currency ); ?></span>
							<span class="tr-dashboard__invoice-meta">
								<?php
								echo esc_html( $invoice->paid_at ? substr( $invoice->paid_at, 0, 10 ) : '' );
								if ( ! empty( $invoice->payment_method ) ) {
									echo ' &middot; ' . esc_html( ucfirst( str_replace( '_', ' ', $invoice->payment_method ) ) );
								}
								?>
							</span>
						</div>
					<?php endforeach; ?>
				</div>

			<?php endif; ?>

			<?php endif; ?>
