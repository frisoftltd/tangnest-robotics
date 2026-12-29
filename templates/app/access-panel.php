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
	<h2><?php esc_html_e( 'Child account access', 'tangnest-robotics' ); ?></h2>
	<?php if ( count( $kids ) > 1 ) : ?>
		<p class="tr-app__pick" hidden>
			<label for="tr-app-kid"><?php esc_html_e( 'Child', 'tangnest-robotics' ); ?></label>
			<select id="tr-app-kid">
				<?php foreach ( $kids as $id => $pair ) : ?><option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( TR_Invoice_Lines::child_name( $pair[1]['student'] ) ); ?></option><?php endforeach; ?>
			</select>
		</p>
	<?php endif; ?>
	<?php foreach ( $kids as $id => $pair ) : ?>
		<div class="tr-app__kid" id="tr-access-<?php echo esc_attr( $id ); ?>">
			<h3><?php echo esc_html( TR_Invoice_Lines::child_name( $pair[1]['student'] ) ); ?></h3>
			<?php TR_App::part( 'app/access', [ 'block' => $pair[0], 'card' => $pair[1], 'back' => 'overview' ] ); ?>
		</div>
	<?php endforeach; ?>
	<?php if ( count( $kids ) > 1 ) : ?>
		<script>
		(function () {
			var pick = document.getElementById('tr-app-kid'), kids = document.querySelectorAll('#tr-app-access .tr-app__kid');
			function show() { kids.forEach(function (kid) { kid.hidden = kid.id !== 'tr-access-' + pick.value; }); }
			// After "Get a new password" the address says which child it was.
			var asked = (location.hash.match(/^#tr-access-(\d+)$/) || [])[1];
			if (asked && pick.querySelector('option[value="' + asked + '"]')) { pick.value = asked; }
			pick.parentNode.hidden = false;
			pick.addEventListener('change', show);
			window.addEventListener('pageshow', show);
			show();
		})();
		</script>
	<?php endif; ?>
</section>
