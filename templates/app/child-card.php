<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** One child of an online family. Needs $block, $card and $full (true on My Children: also what is to pay). */
$student  = $card['student'];
$name     = TR_App_Data::card_name( $student, $block['students'] );
$progress = TR_App_Data::progress( $block, $card );
$access   = TR_Online_Cards::access( $block['family'], $student, TR_App_Data::is_open( $card ) );
$link     = $access['link'] ?? '';
$due      = array_values( array_filter( $card['money'], static fn( $m ) => 'due' === $m['kind'] ) );
$pay      = array_values( array_filter( $due, static fn( $m ) => $m['lead'] && TR_Payment::parents_can_pay( $m['invoice'] ) ) );
?>
<article class="tr-app__card" id="tr-child-<?php echo esc_attr( (int) $student->id ); ?>">
	<div class="tr-app__who">
		<?php echo TR_App::avatar( $student ); // Escaped where it is built. ?>
		<div>
			<div class="tr-app__card-head">
				<h3 title="<?php echo esc_attr( TR_Invoice_Lines::child_name( $student ) ); ?>"><?php echo esc_html( $name ); ?></h3>
				<?php echo TR_App::age_chip( $student ); // Escaped where it is built. ?>
				<?php echo TR_App::pill( TR_App_Data::badge( $card ) ); // Escaped where it is built. ?>
			</div>
			<p class="tr-app__small"><?php esc_html_e( 'Enrolled course', 'tangnest-robotics' ); ?></p>
			<p class="tr-app__course" title="<?php echo esc_attr( $block['course'] ); ?>"><?php echo esc_html( $block['course'] ); ?></p>
			<?php TR_App::part( 'app/progress', [ 'progress' => $progress ] ); ?>
			<?php if ( ! $full && null === $progress && ! empty( $due ) && 'waiting' === $card['state'] ) : ?>
				<p class="tr-app__small"><?php echo $due[0]['lead'] ? esc_html__( 'The course opens when you have paid.', 'tangnest-robotics' ) : esc_html( sprintf( /* translators: %s: name of the child whose card has the Pay button */ __( 'Included in the payment for %s.', 'tangnest-robotics' ), TR_Online_Cards::name( $due[0]['children'][0] ) ) ); ?></p>
			<?php endif; ?>
		</div>
	</div>
	<?php
	foreach ( $full ? $due : [] as $money ) {
		TR_Online_Cards::render_due( $money, $card['state'] );
	}
	?>
	<div class="tr-app__actions">
		<a class="tr-app__btn tr-app__btn--second" href="<?php echo esc_url( TR_App::child_url( (int) $student->id ) ); ?>"><?php echo TR_App::solid( 'eye' ); // Escaped where it is built. ?><?php esc_html_e( 'View details', 'tangnest-robotics' ); ?></a>
		<?php if ( '' !== $link ) : ?>
			<?php TR_App::part( 'app/open-button', [ 'link' => $link, 'student' => $student ] ); ?>
		<?php elseif ( ! $full && ! empty( $pay ) ) : ?>
			<a class="tr-app__btn" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $pay[0]['invoice']->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
		<?php endif; ?>
	</div>
</article>
