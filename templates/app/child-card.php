<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** One child of an online family. Needs $block and $card. */
$student  = $card['student'];
$badge    = TR_App_Data::badge( $card, $block['family'] );
$progress = TR_App_Data::progress( $block, $card );
$access   = TR_Online_Cards::access( $block['family'], $student, TR_App_Data::is_open( $card ) );
?>
<article class="tr-app__card" id="tr-child-<?php echo esc_attr( (int) $student->id ); ?>">
	<div class="tr-app__card-head">
		<?php echo TR_App::avatar( $student ); // Escaped where it is built. ?>
		<div>
			<h3><?php echo esc_html( TR_Invoice_Lines::child_name( $student ) ); ?></h3>
			<?php echo TR_App::age_chip( $student ); // Escaped where it is built. ?>
		</div>
		<span class="tr-app__badge tr-app__badge--<?php echo esc_attr( $badge[1] ); ?>"><?php echo esc_html( $badge[0] ); ?></span>
	</div>
	<div>
		<p class="tr-app__small"><?php esc_html_e( 'Enrolled course', 'tangnest-robotics' ); ?></p>
		<p class="tr-app__course"><?php echo esc_html( $block['course'] ); ?></p>
	</div>
	<?php TR_App::part( 'app/progress', [ 'progress' => $progress ] ); ?>
	<?php
	foreach ( $card['money'] as $money ) {
		if ( 'due' === $money['kind'] ) {
			TR_Online_Cards::render_due( $money, $card['state'] );
		}
	}
	?>
	<div class="tr-app__actions">
		<a class="tr-app__btn tr-app__btn--second" href="<?php echo esc_url( TR_App::child_url( (int) $student->id ) ); ?>"><?php esc_html_e( 'View details', 'tangnest-robotics' ); ?></a>
		<?php if ( null !== $access && '' !== $access['link'] ) : ?>
			<a class="tr-app__btn tr-app__open" href="<?php echo esc_url( $access['link'] ); ?>" rel="nofollow"><?php esc_html_e( 'Open learner dashboard', 'tangnest-robotics' ); ?><?php echo TR_App::icon( 'open' ); // Escaped where it is built. ?></a>
			<p class="tr-app__small"><?php echo esc_html( sprintf( /* translators: %s: child's first name */ __( 'This signs you out and signs %s in.', 'tangnest-robotics' ), TR_Online_Cards::name( $student ) ) ); ?></p>
		<?php endif; ?>
	</div>
</article>
