<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** What happened lately. Needs $data. Nothing known: no panel. */
$events = $data->activity();
if ( empty( $events ) ) {
	return;
}
?>
<section class="tr-app__panel">
	<h2><?php esc_html_e( 'Recent activity', 'tangnest-robotics' ); ?></h2>
	<ul class="tr-app__events">
		<?php foreach ( $events as $event ) : ?>
			<li class="tr-app__event--<?php echo esc_attr( $event['kind'] ); ?>"><?php echo TR_App::icon( 'lesson' === $event['kind'] ? 'check' : 'payments', 'tr-app__icon tr-app__round' ); // Escaped where it is built. ?><div><p><?php echo esc_html( $event['text'] ); ?></p><p class="tr-app__small"><?php echo esc_html( date_i18n( 'j F Y', $event['at'] ) ); ?></p></div></li>
		<?php endforeach; ?>
	</ul>
</section>
