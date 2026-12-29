<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Needs $user and $data. */
$children = $data->active_children();
$money    = $data->to_pay();
$courses  = $data->open_courses();
$sentence = '';
foreach ( $data->blocks as $block ) {
	$sentence = '' === $sentence && 'online' === $block['type'] ? TR_Online_Cards::trial_sentence( $block['family'], $block['facts']['due'] ) : $sentence;
}
if ( '' === $sentence && empty( array_filter( array_column( $data->blocks, 'students' ) ) ) ) {
	$sentence = __( 'No children are enrolled yet.', 'tangnest-robotics' );
}
?>
<div class="tr-app__welcome">
	<div>
		<h2><?php echo esc_html( sprintf( /* translators: %s: parent first name or display name */ __( 'Welcome back, %s!', 'tangnest-robotics' ), TR_App::parent_name( $user ) ) ); ?></h2>
		<p><?php esc_html_e( 'Your children\'s learning, progress and account details in one place.', 'tangnest-robotics' ); ?></p>
		<?php if ( '' !== $sentence ) : ?><p class="tr-app__today"><?php echo esc_html( $sentence ); ?></p><?php endif; ?>
	</div>
	<?php echo TR_App::welcome_picture(); // Escaped where it is built. ?>
</div>

<div class="tr-app__tiles">
	<?php if ( $children > 0 ) : ?>
		<a class="tr-app__tile tr-app__tile--blue" href="<?php echo esc_url( TR_App::url( 'children' ) ); ?>">
			<?php echo TR_App::icon( 'children', 'tr-app__icon tr-app__round' ); // Escaped where it is built. ?>
			<div>
				<h3><?php esc_html_e( 'Children', 'tangnest-robotics' ); ?></h3>
				<p class="tr-app__figure"><?php echo esc_html( sprintf( /* translators: %d: number of children */ __( '%d enrolled', 'tangnest-robotics' ), $children ) ); ?></p>
				<p class="tr-app__small"><?php esc_html_e( 'See my children', 'tangnest-robotics' ); ?></p>
			</div>
		</a>
	<?php endif; ?>
	<a class="tr-app__tile tr-app__tile--yellow" href="<?php echo esc_url( TR_App::url( 'payments' ) ); ?>">
		<?php echo TR_App::icon( 'wallet', 'tr-app__icon tr-app__round' ); // Escaped where it is built. ?>
		<div>
			<h3><?php echo $data->has_type( 'online' ) ? esc_html__( 'Still to pay', 'tangnest-robotics' ) : esc_html__( 'Amount due', 'tangnest-robotics' ); ?></h3>
			<?php if ( 0 === $money['count'] ) : ?>
				<p class="tr-app__figure"><?php esc_html_e( 'Nothing to pay', 'tangnest-robotics' ); ?></p>
			<?php elseif ( '' !== $money['total'] ) : ?>
				<p class="tr-app__figure"><?php echo esc_html( $money['total'] ); ?></p>
			<?php endif; ?>
			<p class="tr-app__small"><?php echo $money['count'] > 0 && ! $money['can_pay'] ? esc_html__( 'Please contact Tangnest to pay.', 'tangnest-robotics' ) : esc_html__( 'See payments', 'tangnest-robotics' ); ?></p>
		</div>
	</a>
	<?php if ( null !== $courses ) : ?>
		<a class="tr-app__tile tr-app__tile--green" href="<?php echo esc_url( TR_App::url( 'children' ) ); ?>">
			<?php echo TR_App::icon( 'cap', 'tr-app__icon tr-app__round' ); // Escaped where it is built. ?>
			<div>
				<h3><?php esc_html_e( 'Active courses', 'tangnest-robotics' ); ?></h3>
				<p class="tr-app__figure"><?php echo esc_html( sprintf( /* translators: 1: children whose course is open, 2: all children */ __( '%1$d of %2$d', 'tangnest-robotics' ), $courses['open'], $courses['of'] ) ); ?></p>
				<p class="tr-app__small"><?php echo esc_html( _n( 'child can open the course now', 'children can open the course now', $courses['of'], 'tangnest-robotics' ) ); ?></p>
			</div>
		</a>
	<?php endif; ?>
</div>

<div class="tr-app__heading">
	<h2><?php esc_html_e( 'My Children', 'tangnest-robotics' ); ?></h2>
	<a class="tr-app__link" href="<?php echo esc_url( TR_App::url( 'children' ) ); ?>"><?php esc_html_e( 'View all children', 'tangnest-robotics' ); ?> &rarr;</a>
</div>
<?php TR_App::part( 'app/family-children', [ 'data' => $data, 'full' => false ] ); ?>

<div class="tr-app__panels tr-app__panels--three">
	<?php TR_App::part( 'app/access-panel', [ 'data' => $data ] ); ?>
	<section class="tr-app__panel">
		<h2><?php esc_html_e( 'Parent account & security', 'tangnest-robotics' ); ?></h2>
		<?php TR_App::part( 'app/account', [ 'user' => $user ] ); ?>
	</section>
	<?php TR_App::part( 'app/activity', [ 'data' => $data ] ); ?>
</div>
