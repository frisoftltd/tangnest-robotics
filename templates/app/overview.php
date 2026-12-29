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
?>
<div class="tr-app__welcome">
	<div>
		<h2><?php echo esc_html( sprintf( /* translators: %s: parent first name or display name */ __( 'Welcome, %s', 'tangnest-robotics' ), TR_App::parent_name( $user ) ) ); ?></h2>
		<p><?php echo esc_html( '' !== $sentence ? $sentence : ( ! empty( array_filter( array_column( $data->blocks, 'students' ) ) ) ? __( 'Here is how your children are doing.', 'tangnest-robotics' ) : __( 'No children are enrolled yet.', 'tangnest-robotics' ) ) ); ?></p>
	</div>
	<svg class="tr-app__robot" viewBox="0 0 160 130" aria-hidden="true"><path d="M80 24V10" stroke="#ffd166" stroke-width="5" stroke-linecap="round"/><circle cx="80" cy="9" r="7" fill="#ffd166"/><rect x="36" y="24" width="88" height="62" rx="18" fill="#06d5d9"/><rect x="47" y="36" width="66" height="36" rx="12" fill="#132241"/><circle cx="66" cy="52" r="6" fill="#fff"/><circle cx="94" cy="52" r="6" fill="#fff"/><path d="M70 63q10 7 20 0" fill="none" stroke="#ffd166" stroke-width="4" stroke-linecap="round"/><path d="M28 46v20M132 46v20" stroke="#ffd166" stroke-width="7" stroke-linecap="round"/><rect x="50" y="92" width="60" height="38" rx="12" fill="#0b6f7c"/><path d="M50 104 30 92M110 104l22-18" stroke="#06d5d9" stroke-width="8" stroke-linecap="round"/><circle cx="80" cy="110" r="7" fill="#ffd166"/></svg>
</div>

<div class="tr-app__tiles">
	<?php if ( $children > 0 ) : ?>
		<div class="tr-app__tile">
			<h3><?php esc_html_e( 'Children', 'tangnest-robotics' ); ?></h3>
			<p class="tr-app__figure"><?php echo esc_html( sprintf( /* translators: %d: number of children */ __( '%d enrolled', 'tangnest-robotics' ), $children ) ); ?></p>
			<a class="tr-app__link" href="<?php echo esc_url( TR_App::url( 'children' ) ); ?>"><?php esc_html_e( 'See my children', 'tangnest-robotics' ); ?></a>
		</div>
	<?php endif; ?>
	<div class="tr-app__tile<?php echo $money['count'] > 0 ? ' tr-app__tile--due' : ''; ?>">
		<h3><?php echo $data->has_type( 'online' ) ? esc_html__( 'Still to pay', 'tangnest-robotics' ) : esc_html__( 'Amount due', 'tangnest-robotics' ); ?></h3>
		<?php if ( 0 === $money['count'] ) : ?>
			<p class="tr-app__figure"><?php esc_html_e( 'Nothing to pay', 'tangnest-robotics' ); ?></p>
			<a class="tr-app__link" href="<?php echo esc_url( TR_App::url( 'payments' ) ); ?>"><?php esc_html_e( 'See payments', 'tangnest-robotics' ); ?></a>
		<?php else : ?>
			<?php if ( '' !== $money['total'] ) : ?><p class="tr-app__figure"><?php echo esc_html( $money['total'] ); ?></p><?php endif; ?>
			<?php if ( ! $money['can_pay'] ) : ?><p><?php esc_html_e( 'Please contact Tangnest to pay.', 'tangnest-robotics' ); ?></p><?php endif; ?>
			<?php if ( null !== $money['pay'] ) : ?>
				<a class="tr-app__btn" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $money['pay']->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
			<?php else : ?>
				<a class="tr-app__btn<?php echo $money['can_pay'] ? '' : ' tr-app__btn--second'; ?>" href="<?php echo esc_url( TR_App::url( 'payments' ) ); ?>"><?php esc_html_e( 'See payments', 'tangnest-robotics' ); ?></a>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php if ( null !== $courses ) : ?>
		<div class="tr-app__tile">
			<h3><?php esc_html_e( 'Active courses', 'tangnest-robotics' ); ?></h3>
			<p class="tr-app__figure"><?php echo esc_html( sprintf( /* translators: 1: children whose course is open, 2: all children */ __( '%1$d of %2$d', 'tangnest-robotics' ), $courses['open'], $courses['of'] ) ); ?></p>
			<p class="tr-app__small"><?php echo esc_html( _n( 'child can open the course now', 'children can open the course now', $courses['of'], 'tangnest-robotics' ) ); ?></p>
		</div>
	<?php endif; ?>
</div>

<?php TR_App::part( 'app/family-children', [ 'data' => $data, 'full' => false ] ); ?>

<div class="tr-app__panels">
	<?php TR_App::part( 'app/access-panel', [ 'data' => $data ] ); ?>
	<section class="tr-app__panel">
		<h2><?php esc_html_e( 'Parent account & security', 'tangnest-robotics' ); ?></h2>
		<?php TR_App::part( 'app/account', [ 'user' => $user ] ); ?>
	</section>
</div>
