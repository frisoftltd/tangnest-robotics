<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * The children of a programme or camp family (v0.16.0: shared by the
 * [tangnest_parent_dashboard] shortcode and the app). Never reads the request.
 * Needs $family, $students, $may_add, $is_camp_family, $camp_package, $camp_dates
 * and $camp_dates_long: see TR_App_Data::class_family_vars().
 */
?>
			<?php if ( $is_camp_family ) : ?>
				<div class="tr-dashboard__due-card tr-dashboard__due-card--ok tr-dashboard__camp">
					<p class="tr-dashboard__due-amount"><?php echo esc_html( $camp_package->name ?? __( 'Holiday camp', 'tangnest-robotics' ) ); ?></p>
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
							<?php if ( ! empty( $avatars ) ) { echo TR_App::avatar( $student ); } // Only in the app. Escaped where it is built. ?>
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
