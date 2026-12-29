<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** What happened lately. Needs $data and $user. */
$events = $data->activity();
?>
<section class="tr-app__panel tr-app__panel--activity">
	<h2><?php echo TR_App::icon( 'history' ); // Escaped where it is built. ?><?php esc_html_e( 'Recent activity', 'tangnest-robotics' ); ?></h2>
	<?php if ( empty( $events ) ) : ?>
		<p class="tr-app__small"><?php esc_html_e( 'Nothing yet. Finished lessons and payments will appear here.', 'tangnest-robotics' ); ?></p>
	<?php else : ?>
		<ul class="tr-app__events">
			<?php foreach ( $events as $event ) : ?>
				<li class="tr-app__event--<?php echo esc_attr( $event['kind'] ); ?>">
					<?php echo null !== $event['student'] ? TR_App::avatar( $event['student'] ) : TR_Parent_Picture::html( $user ); // Escaped where it is built. ?>
					<?php echo 'lesson' === $event['kind'] ? TR_App::solid( 'ok', 'tr-app__sign' ) : TR_App::solid( 'wallet', 'tr-app__sign' ); // Escaped where it is built. ?>
					<div>
						<p class="tr-app__event-text" title="<?php echo esc_attr( $event['text'] ); ?>"><?php echo esc_html( $event['text'] ); ?></p>
						<p class="tr-app__small"><?php echo esc_html( $event['about'] ); ?></p>
						<p class="tr-app__small"><?php echo esc_html( TR_App_Data::ago( $event['at'] ) ); ?></p>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>
