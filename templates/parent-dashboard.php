<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * [tangnest_parent_dashboard] output. The family shown here is resolved
 * ONLY from get_current_user_id() — this file must never read $_GET or
 * $_POST. That is what stops one parent editing a URL to see another
 * family's children.
 */
?>
<div class="tr-dashboard">
	<?php if ( ! is_user_logged_in() ) : ?>

		<?php if ( TR_Parent_Dashboard::consume_dead_token_notice() ) : ?>
			<p class="tr-dashboard__notice tr-dashboard__notice--dead">
				<?php esc_html_e( 'This link is no longer active. Contact Tangnest and we\'ll send you a new one.', 'tangnest-robotics' ); ?>
			</p>
		<?php endif; ?>

		<div class="tr-dashboard__login">
			<h2><?php esc_html_e( 'Parent Login', 'tangnest-robotics' ); ?></h2>
			<?php
			wp_login_form( [
				'redirect' => get_permalink(),
			] );
			?>
		</div>

	<?php else : ?>

		<?php
		$current_user = wp_get_current_user();
		$families     = TR_Families::get_all_by_user( $current_user->ID );
		$may_add      = TR_Online_Add_Child::user_may_add( $current_user->ID );
		?>

		<?php if ( empty( $families ) && $may_add ) : ?>

			<?php // v0.15.0: signed in (for example through another course) but no family yet. ?>
			<div class="tr-dashboard__empty">
				<p><?php esc_html_e( 'There are no children on your account yet.', 'tangnest-robotics' ); ?></p>
			</div>
			<div class="tr-dashboard__cards"><?php TR_Online_Add_Child::render_tile( null ); ?></div>
			<?php TR_Online_Add_Child::render_panel( null, true ); ?>

		<?php elseif ( empty( $families ) ) : ?>

			<div class="tr-dashboard__empty">
				<p><?php esc_html_e( 'We could not find a Tangnest Robotics family linked to your account. Please contact Tangnest for help.', 'tangnest-robotics' ); ?></p>
			</div>

		<?php else : ?>

			<?php if ( TR_Parent_Dashboard::consume_token_login_notice( $current_user->ID ) ) : ?>
				<p class="tr-dashboard__notice tr-dashboard__notice--token" id="tr-token-notice">
					<?php esc_html_e( 'You\'re signed in with your private link. For extra security you can set a password.', 'tangnest-robotics' ); ?>
					<button type="button" class="tr-dashboard__notice-dismiss" onclick="document.getElementById('tr-token-notice').style.display='none';" aria-label="<?php esc_attr_e( 'Dismiss', 'tangnest-robotics' ); ?>">&times;</button>
				</p>
			<?php endif; ?>

			<?php if ( TR_Parent_Dashboard::just_paid() ) : ?>
				<p class="tr-dashboard__notice tr-dashboard__notice--token">
					<?php esc_html_e( 'Payment received — thank you! It may take a minute to appear below.', 'tangnest-robotics' ); ?>
				</p>
			<?php endif; ?>

			<?php echo TR_IremboPay_Settings::test_label_html(); // Escaped where it is built. ?>

			<div class="tr-dashboard__header">
				<h2>
					<?php
					printf(
						/* translators: %s: parent first name or display name */
						esc_html__( 'Welcome, %s', 'tangnest-robotics' ),
						esc_html( $current_user->first_name ? $current_user->first_name : $current_user->display_name )
					);
					?>
				</h2>
			</div>

			<?php
			// v0.15.0: a parent can have one family of each type. Almost all have
			// one, and see exactly one of the blocks below.
			foreach ( $families as $family_index => $family ) :
			$students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'per_page' => 200 ] );

			// v0.12.0: a camp family sees its camp name and dates instead
			// of "Month N of 8", and one invoice instead of a schedule.
			// v0.13.0: an online-course family is shown like a camp one — one
			// fee, one invoice, no "Month N of 8" — plus the children's
			// learning-account panel.
			$is_online_family = TR_Families::is_online( $family );
			$is_camp_family   = TR_Families::is_camp( $family ) || $is_online_family;
			$camp_package   = ( $is_camp_family && ! empty( $family->package_id ) ) ? TR_Programs::get( (int) $family->package_id ) : null;
			// v0.12.2: the dates are the family's own (set at registration
			// from the package's duration) — a package carries no camp dates.
			$camp_dates      = TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date );
			$camp_dates_long = TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date, true );
			?>

			<?php if ( count( $families ) > 1 ) : ?>
				<h3 class="tr-dashboard__section-title"><?php echo $is_online_family ? esc_html__( 'Online course', 'tangnest-robotics' ) : ( $is_camp_family ? esc_html__( 'Holiday camp', 'tangnest-robotics' ) : esc_html__( 'Robotics programme', 'tangnest-robotics' ) ); ?></h3>
			<?php endif; ?>

			<?php if ( $is_camp_family ) : ?>
				<div class="tr-dashboard__due-card tr-dashboard__due-card--ok tr-dashboard__camp">
					<p class="tr-dashboard__due-amount"><?php echo esc_html( $camp_package->name ?? ( $is_online_family ? __( 'Online course', 'tangnest-robotics' ) : __( 'Holiday camp', 'tangnest-robotics' ) ) ); ?></p>
					<?php if ( '' !== $camp_dates ) : ?>
						<p class="tr-dashboard__due-sub"><?php echo esc_html( $camp_dates_long ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( empty( $students ) ) : ?>

				<div class="tr-dashboard__empty">
					<p><?php esc_html_e( 'No children are enrolled yet.', 'tangnest-robotics' ); ?></p>
				</div>
				<?php if ( $may_add ) : ?>
					<div class="tr-dashboard__cards"><?php TR_Online_Add_Child::render_tile( $family ); ?></div>
				<?php endif; ?>

			<?php else : ?>

				<?php
				// Every child on the family's package shows the same
				// package name and progress (v0.8.0) — siblings finish
				// together, so this is computed once, not per child.
				$family_package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;

				// v0.10.0: duration is per-family now, not read off the
				// package — total_months() falls back to the package's own
				// default only when the family has no programme dates of
				// its own. NULL (no known total) just means no bar, not a
				// 0% one.
				$family_months_total = TR_Families::total_months( (int) $family->id );

				$family_percent = null;
				if ( null !== $family_months_total && $family_months_total > 0 ) {
					$family_percent = min( 100, (int) round( ( (int) $family->months_paid / $family_months_total ) * 100 ) );
				}
				?>

				<div class="tr-dashboard__cards">
					<?php foreach ( $students as $student ) : ?>
						<div class="tr-dashboard__card<?php echo 'active' !== $student->status ? ' tr-dashboard__card--inactive' : ''; ?>">
							<h3><?php echo esc_html( trim( $student->first_name . ' ' . $student->last_name ) ); ?></h3>
							<p class="tr-dashboard__program"><?php echo esc_html( $family_package->name ?? __( 'No package yet', 'tangnest-robotics' ) ); ?></p>
							<?php if ( $is_camp_family ) : ?>
								<?php if ( '' !== $camp_dates ) : ?>
									<p class="tr-dashboard__progress-label"><?php echo esc_html( $camp_dates ); ?></p>
								<?php endif; ?>
							<?php elseif ( $family_package ) : ?>
								<p class="tr-dashboard__progress-label"><?php echo esc_html( TR_Families::progress_label( $family ) ); ?></p>
								<?php if ( null !== $family_percent ) : ?>
									<div class="tr-dashboard__progress-bar">
										<div class="tr-dashboard__progress-fill" style="width: <?php echo esc_attr( $family_percent ); ?>%;"></div>
									</div>
								<?php endif; ?>
							<?php endif; ?>
							<p class="tr-dashboard__status tr-dashboard__status--<?php echo esc_attr( $student->status ); ?>"><?php echo esc_html( 'active' === $student->status ? __( 'Active', 'tangnest-robotics' ) : __( 'Inactive', 'tangnest-robotics' ) ); ?></p>
						</div>
					<?php endforeach; ?>
					<?php if ( $may_add ) { TR_Online_Add_Child::render_tile( $family ); } ?>
				</div>

			<?php endif; ?>

			<?php TR_Online_Add_Child::render_panel( $family, 0 === $family_index ); ?>

			<?php if ( $is_online_family ) { TR_Online::render_dashboard_panel( $family, $students ); } ?>

			<?php if ( $is_camp_family ) : ?>

				<h3 class="tr-dashboard__section-title"><?php echo $is_online_family ? esc_html__( 'Course fee', 'tangnest-robotics' ) : esc_html__( 'Camp fee', 'tangnest-robotics' ); ?></h3>

				<?php
				// A camp has one invoice. An online family has one per time children
				// were added (v0.15.0): a card each, with the children it is for.
				$fee_invoices = $is_online_family ? TR_Online::invoices_for_family( (int) $family->id ) : [ TR_Camps::invoice_for_family( (int) $family->id ) ];
				foreach ( ! empty( $fee_invoices ) ? $fee_invoices : [ null ] as $camp_invoice ) :
				$camp_status = $camp_invoice ? TR_Invoices::effective_status( $camp_invoice ) : '';
				$fee_names   = $is_online_family && $camp_invoice
					? implode( ', ', array_map( [ 'TR_Invoice_Lines', 'child_name' ], TR_Invoice_Lines::students_for_invoice( (int) $family->id, (int) $camp_invoice->id, $students ) ) )
					: '';
				?>

				<?php if ( null === $camp_invoice ) : ?>

					<div class="tr-dashboard__empty"><p><?php esc_html_e( 'No invoice yet. Please contact Tangnest.', 'tangnest-robotics' ); ?></p></div>

				<?php elseif ( 'paid' === $camp_status || 'waived' === $camp_status ) : ?>

					<div class="tr-dashboard__due-card tr-dashboard__due-card--ok">
						<?php if ( '' !== $fee_names ) : ?><p class="tr-dashboard__due-sub"><?php echo esc_html( $fee_names ); ?></p><?php endif; ?>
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
						<?php if ( '' !== $fee_names ) : ?><p class="tr-dashboard__due-sub"><?php echo esc_html( $fee_names ); ?></p><?php endif; ?>
						<p class="tr-dashboard__due-amount"><?php echo esc_html( number_format( (float) $camp_invoice->amount, 0 ) . ' ' . $camp_invoice->currency ); ?></p>
						<p class="tr-dashboard__due-sub"><?php echo $is_online_family ? esc_html__( 'Pay to open the course for your children.', 'tangnest-robotics' ) : esc_html__( 'Pay to confirm your place.', 'tangnest-robotics' ); ?></p>
						<?php if ( TR_IremboPay_Settings::is_enabled() ) : ?>
							<?php if ( TR_Payment::is_payable( $camp_invoice ) ) : ?>
								<a class="tr-payment-button tr-payment-button--dashboard" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $camp_invoice->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
							<?php else : ?>
								<p class="tr-dashboard__due-sub"><?php esc_html_e( 'Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
					</div>

				<?php endif; ?>
				<?php endforeach; ?>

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

			<?php endforeach; ?>

			<?php if ( TR_IremboPay_Settings::is_live_paused() || ( TR_IremboPay_Settings::is_test_mode() && ! TR_IremboPay_Settings::is_enabled() ) ) : ?>
				<p class="tr-dashboard__footer"><?php esc_html_e( 'Online payment is not available right now. Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p>
			<?php elseif ( ! TR_IremboPay_Settings::is_enabled() ) : ?>
				<p class="tr-dashboard__footer"><?php esc_html_e( 'Online payment is coming soon. For now, payments are recorded by Tangnest directly.', 'tangnest-robotics' ); ?></p>
			<?php endif; ?>

		<?php endif; ?>

	<?php endif; ?>
</div>
