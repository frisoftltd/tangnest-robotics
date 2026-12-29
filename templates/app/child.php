<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** One child. $kid: the block and the card, from TR_App_Data::child(), so it is a child of this parent. */
[ $block, $card ] = $kid;
$student  = $card['student'];
$badge    = TR_App_Data::badge( $card, $block['family'] );
$age      = TR_App_Data::age( $student );
$dates    = TR_Programs::format_date_range( $block['family']->program_start_date, $block['family']->program_end_date );
$progress = TR_App_Data::progress( $block, $card );
?>
<p><a class="tr-app__link" href="<?php echo esc_url( TR_App::url( 'children' ) ); ?>">&larr; <?php esc_html_e( 'All my children', 'tangnest-robotics' ); ?></a></p>
<div class="tr-app__panels">
	<section class="tr-app__panel">
		<div class="tr-app__card-head">
			<?php echo TR_App::avatar( $student ); // Escaped where it is built. ?>
			<div>
				<h2><?php echo esc_html( $block['course'] ); ?></h2>
				<?php if ( '' !== $age ) : ?><p class="tr-app__small"><?php echo esc_html( $age ); ?></p><?php endif; ?>
				<?php if ( '' !== $dates ) : ?><p class="tr-app__small"><?php echo esc_html( $dates ); ?></p><?php endif; ?>
			</div>
		</div>
		<p><span class="tr-app__badge tr-app__badge--<?php echo esc_attr( $badge[1] ); ?>"><?php echo esc_html( $badge[0] ); ?></span></p>
		<?php
		if ( 'problem' === $card['state'] ) {
			echo '<p>' . esc_html__( 'The course could not be opened automatically. Tangnest has been told and will fix it. You do not need to do anything.', 'tangnest-robotics' ) . '</p>';
		}
		TR_App::part( 'app/progress', [ 'progress' => $progress ] );
		foreach ( $card['money'] as $money ) {
			$money['lead'] = true; // The other children are not on this screen, so nothing can point to them.
			if ( 'due' === $money['kind'] ) {
				TR_Online_Cards::render_due( $money, $card['state'] );
			} else {
				TR_Online_Cards::render_settled( $money, $card['state'], $dates );
			}
		}
		if ( empty( $card['money'] ) && 'active' === $student->status ) {
			echo '<p>' . esc_html__( 'Please contact Tangnest to open the course.', 'tangnest-robotics' ) . '</p>';
		}
		?>
	</section>
	<?php if ( null !== TR_Online_Cards::access( $block['family'], $student, false ) ) : ?>
		<section class="tr-app__panel">
			<h2><?php echo esc_html( sprintf( /* translators: %s: child's first name */ __( 'Login details of %s', 'tangnest-robotics' ), TR_Online_Cards::name( $student ) ) ); ?></h2>
			<?php TR_App::part( 'app/access', [ 'block' => $block, 'card' => $card, 'back' => 'child' ] ); ?>
		</section>
	<?php endif; ?>
</div>
<?php if ( null !== $progress ) : ?>
	<section class="tr-app__panel">
		<h2><?php esc_html_e( 'Lessons', 'tangnest-robotics' ); ?></h2>
		<ol class="tr-app__lessons">
			<?php foreach ( $progress['lessons'] as $lesson ) : ?>
				<li class="<?php echo $lesson['done'] ? 'is-done' : ''; ?>"><span class="tr-app__tick" aria-hidden="true"><?php echo $lesson['done'] ? '&#10003;' : ''; ?></span><span><?php echo esc_html( $lesson['title'] ); ?></span><span class="tr-app__small"><?php echo $lesson['done'] ? esc_html__( 'Completed', 'tangnest-robotics' ) : esc_html__( 'Not yet', 'tangnest-robotics' ); ?></span></li>
			<?php endforeach; ?>
		</ol>
	</section>
<?php endif; ?>
