<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<?php if ( null !== $progress ) : ?>
	<?php $percent = (int) floor( 100 * $progress['done'] / $progress['total'] ); ?>
	<div class="tr-app__progress">
		<div class="tr-app__bar-row"><div class="tr-app__bar" aria-hidden="true"><span style="width:<?php echo esc_attr( $percent ); ?>%"></span></div><strong><?php echo esc_html( $percent ); ?>%</strong></div>
		<p class="tr-app__small tr-app__count"><?php echo TR_App::solid( 'ok' ); // Escaped where it is built. ?><?php echo esc_html( sprintf( /* translators: 1: lessons completed, 2: all lessons */ _n( '%1$d of %2$d lesson completed', '%1$d of %2$d lessons completed', $progress['total'], 'tangnest-robotics' ), $progress['done'], $progress['total'] ) ); ?></p>
	</div>
<?php endif; ?>
