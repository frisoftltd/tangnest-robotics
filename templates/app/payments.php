<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Needs $data. */
foreach ( $data->blocks as $block ) :
	if ( count( $data->blocks ) > 1 ) {
		echo '<h2 class="tr-app__section">' . esc_html( TR_App_Data::type_label( $block['type'] ) ) . '</h2>';
	}
	if ( 'online' !== $block['type'] ) {
		TR_App::part( 'parts/class-payments', TR_App_Data::class_family_vars( $block ) );
		continue;
	}
	$sentence = TR_Online_Cards::trial_sentence( $block['family'], $block['facts']['due'] );
	$invoices = array_reverse( TR_Online::invoices_for_family( (int) $block['family']->id ) );
	if ( '' !== $sentence ) {
		echo '<p class="tr-app__notice">' . esc_html( $sentence ) . '</p>';
	}
	if ( empty( $invoices ) ) {
		echo '<p class="tr-app__empty">' . esc_html__( 'There are no payments yet.', 'tangnest-robotics' ) . '</p>';
		continue;
	}
	?>
	<ul class="tr-app__rows">
		<?php foreach ( $invoices as $invoice ) : ?>
			<?php $children = TR_Invoice_Lines::students_for_invoice( (int) $block['family']->id, (int) $invoice->id, $block['students'] ); ?>
			<li class="tr-app__row">
				<div>
					<strong><?php echo esc_html( empty( $children ) ? $block['course'] : TR_Online_Cards::names( $children ) ); ?></strong>
					<p class="tr-app__small"><?php echo esc_html( ( empty( $children ) ? '' : $block['course'] . ' · ' ) . date_i18n( 'j F Y', strtotime( substr( $invoice->issued_at, 0, 10 ) ) ) ); ?></p>
				</div>
				<strong class="tr-app__sum"><?php echo esc_html( TR_App_Data::amount( (float) $invoice->amount, (string) $invoice->currency ) ); ?></strong>
				<?php if ( 'paid' === $invoice->status ) : ?>
					<p><span class="tr-app__badge tr-app__badge--ok"><?php echo esc_html( TR_App_Data::receipt( $invoice ) ); ?></span></p>
				<?php elseif ( 'waived' === $invoice->status ) : ?>
					<p><span class="tr-app__badge tr-app__badge--ok"><?php esc_html_e( 'No payment needed', 'tangnest-robotics' ); ?></span></p>
				<?php elseif ( 'cancelled' === $invoice->status ) : ?>
					<p><span class="tr-app__badge tr-app__badge--closed"><?php esc_html_e( 'Cancelled', 'tangnest-robotics' ); ?></span></p>
				<?php elseif ( TR_Payment::parents_can_pay( $invoice ) ) : ?>
					<a class="tr-app__btn" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $invoice->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
				<?php else : ?>
					<p><?php esc_html_e( 'Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
<?php endforeach; ?>

<?php if ( ! $data->online_only() ) : ?>
	<?php if ( TR_IremboPay_Settings::is_live_paused() || ( TR_IremboPay_Settings::is_test_mode() && ! TR_IremboPay_Settings::is_enabled() ) ) : ?>
		<p class="tr-app__small"><?php esc_html_e( 'Online payment is not available right now. Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p>
	<?php elseif ( ! TR_IremboPay_Settings::is_enabled() ) : ?>
		<p class="tr-app__small"><?php esc_html_e( 'Online payment is coming soon. For now, payments are recorded by Tangnest directly.', 'tangnest-robotics' ); ?></p>
	<?php endif; ?>
<?php endif; ?>
