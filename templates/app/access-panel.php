<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** "Child account access" on the Overview. Needs $data. Without JavaScript every child is shown, one after the other. */
$kids = [];
foreach ( $data->blocks as $block ) {
	foreach ( $block['facts']['cards'] ?? [] as $id => $card ) {
		if ( ! empty( $card['student']->wp_user_id ) && get_userdata( (int) $card['student']->wp_user_id ) ) {
			$kids[ $id ] = [ $block, $card ];
		}
	}
}
if ( empty( $kids ) ) {
	return;
}
?>
<section class="tr-app__panel" id="tr-app-access">
	<h2><?php echo TR_App::solid( 'lock' ); // Escaped where it is built. ?><?php esc_html_e( 'Child account access', 'tangnest-robotics' ); ?></h2>
	<?php if ( count( $kids ) > 1 ) : ?>
		<?php // The list lies, unseen, over the row of the selected child below, so that the whole row opens it. ?>
		<p class="tr-app__pick" hidden>
			<select id="tr-app-kid" aria-label="<?php esc_attr_e( 'Child', 'tangnest-robotics' ); ?>">
				<?php foreach ( $kids as $id => $pair ) : ?><option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( TR_Invoice_Lines::child_name( $pair[1]['student'] ) ); ?></option><?php endforeach; ?>
			</select>
		</p>
	<?php endif; ?>
	<?php foreach ( $kids as $id => $pair ) : ?>
		<div class="tr-app__kid" id="tr-access-<?php echo esc_attr( $id ); ?>">
			<div class="tr-app__picked">
				<?php echo TR_App::avatar( $pair[1]['student'] ); // Escaped where it is built. ?>
				<div><div class="tr-app__card-head"><h3><?php echo esc_html( TR_App_Data::card_name( $pair[1]['student'], $pair[0]['students'] ) ); ?></h3><?php echo TR_App::age_chip( $pair[1]['student'] ); // Escaped where it is built. ?></div><?php if ( count( $kids ) > 1 ) : ?><span class="tr-app__tag"><?php esc_html_e( 'Selected child', 'tangnest-robotics' ); ?></span><?php endif; ?></div>
				<?php if ( count( $kids ) > 1 ) : ?><?php echo TR_App::icon( 'chevron' ); // Escaped where it is built. ?><?php endif; ?>
			</div>
			<?php TR_App::part( 'app/access', [ 'block' => $pair[0], 'card' => $pair[1], 'back' => 'overview' ] ); ?>
		</div>
	<?php endforeach; ?>
	<?php if ( count( $kids ) > 1 ) : ?>
		<script>
		(function () {
			var pick = document.getElementById('tr-app-kid'), kids = document.querySelectorAll('#tr-app-access .tr-app__kid');
			function show() { kids.forEach(function (kid) { kid.hidden = kid.id !== 'tr-access-' + pick.value; }); }
			// After "Generate new password" the address says which child it was.
			var asked = (location.hash.match(/^#tr-access-(\d+)$/) || [])[1];
			if (asked && pick.querySelector('option[value="' + asked + '"]')) { pick.value = asked; }
			pick.parentNode.hidden = false;
			document.getElementById('tr-app-access').classList.add('has-pick');
			pick.addEventListener('change', show);
			window.addEventListener('pageshow', show);
			show();
		})();
		</script>
	<?php endif; ?>
</section>
