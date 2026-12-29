<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * [tangnest_parent_dashboard] output. The family shown here is resolved
 * ONLY from get_current_user_id() — this file must never read $_GET or
 * $_POST. That is what stops one parent editing a URL to see another
 * family's children.
 */
?>
<?php
$families    = is_user_logged_in() ? TR_Families::get_all_by_user( get_current_user_id() ) : [];
$others      = array_filter( $families, static fn( $f ) => ! TR_Families::is_online( $f ) );
$online_only = ! empty( $families ) && empty( $others ); // v0.15.2: the wide page with one card per child.
?>
<div class="tr-dashboard<?php echo $online_only ? ' tr-dashboard--online' : ''; ?>">
	<?php TR_Child_Links::render_notice(); ?>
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
		$may_add      = TR_Online_Add_Child::user_may_add( $current_user->ID );
		?>

		<?php if ( empty( $families ) && TR_Online::is_child_user( $current_user ) ) : ?>

			<?php TR_Online_Cards::render_child_view( $current_user ); ?>

		<?php elseif ( empty( $families ) && $may_add ) : ?>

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

			<?php if ( TR_Parent_Dashboard::consume_token_login_notice( $current_user->ID ) && ! $online_only ) : ?>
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
			$is_online_family = TR_Families::is_online( $family );
			$is_camp_family   = TR_Families::is_camp( $family );
			$camp_package   = ( $is_camp_family && ! empty( $family->package_id ) ) ? TR_Programs::get( (int) $family->package_id ) : null;
			// v0.12.2: the dates are the family's own (set at registration
			// from the package's duration) — a package carries no camp dates.
			$camp_dates      = TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date );
			$camp_dates_long = TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date, true );
			?>

			<?php if ( count( $families ) > 1 ) : ?>
				<h3 class="tr-dashboard__section-title"><?php echo $is_online_family ? esc_html__( 'Online course', 'tangnest-robotics' ) : ( $is_camp_family ? esc_html__( 'Holiday camp', 'tangnest-robotics' ) : esc_html__( 'Robotics programme', 'tangnest-robotics' ) ); ?></h3>
			<?php endif; ?>

			<?php
			// v0.15.2: an online family has its own view, one card per child.
			if ( $is_online_family ) {
				TR_Online_Cards::render( $family, $students, $may_add );
				TR_Online_Add_Child::render_panel( $family, 0 === $family_index );
				continue;
			}
			?>

			<?php include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/parts/class-children.php'; ?>

			<?php TR_Online_Add_Child::render_panel( $family, 0 === $family_index ); ?>

			<?php include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/parts/class-payments.php'; ?>

			<?php endforeach; ?>

			<?php if ( $online_only ) : // The line at the top says how to pay. ?>
			<?php elseif ( TR_IremboPay_Settings::is_live_paused() || ( TR_IremboPay_Settings::is_test_mode() && ! TR_IremboPay_Settings::is_enabled() ) ) : ?>
				<p class="tr-dashboard__footer"><?php esc_html_e( 'Online payment is not available right now. Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p>
			<?php elseif ( ! TR_IremboPay_Settings::is_enabled() ) : ?>
				<p class="tr-dashboard__footer"><?php esc_html_e( 'Online payment is coming soon. For now, payments are recorded by Tangnest directly.', 'tangnest-robotics' ); ?></p>
			<?php endif; ?>

		<?php endif; ?>

	<?php endif; ?>
</div>
