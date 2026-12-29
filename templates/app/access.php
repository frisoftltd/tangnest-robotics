<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** One child's username, password and link. Needs $block, $card and $back ('overview' or 'child'). */
$student = $card['student'];
$access  = TR_Online_Cards::access( $block['family'], $student, TR_App_Data::is_open( $card ) );
if ( null === $access ) {
	return;
}
?>
<div class="tr-app__access">
	<p class="tr-app__pair"><span><?php esc_html_e( 'Username', 'tangnest-robotics' ); ?></span> <strong><?php echo esc_html( $access['user']->user_login ); ?></strong></p>
	<?php if ( null !== $access['password'] ) : ?>
		<p class="tr-app__pair"><span><?php esc_html_e( 'Password', 'tangnest-robotics' ); ?></span> <strong><?php echo esc_html( $access['password'] ); ?></strong></p>
		<?php if ( $access['is_new'] ) : ?><p class="tr-app__small"><?php esc_html_e( 'Save this password now.', 'tangnest-robotics' ); ?></p><?php endif; ?>
		<?php TR_Online_Cards::copy_button( __( 'Copy login details', 'tangnest-robotics' ), TR_Online_Cards::login_text( $access ), 'tr-app__btn tr-app__btn--second' ); ?>
	<?php else : ?>
		<p class="tr-app__pair"><span><?php esc_html_e( 'Password', 'tangnest-robotics' ); ?></span> <?php esc_html_e( 'Press "Get a new password" once.', 'tangnest-robotics' ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $access['link'] ) : ?>
		<a class="tr-app__btn" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $access['message'] ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Send the link to my child', 'tangnest-robotics' ); ?></a>
		<?php if ( 'child' === $back ) : ?>
			<a class="tr-app__btn tr-app__btn--second tr-app__open" href="<?php echo esc_url( $access['link'] ); ?>" rel="nofollow"><?php esc_html_e( 'Open learner dashboard', 'tangnest-robotics' ); ?></a>
			<p class="tr-app__small"><?php echo esc_html( sprintf( /* translators: %s: child's first name */ __( 'This signs you out and signs %s in.', 'tangnest-robotics' ), TR_Online_Cards::name( $student ) ) ); ?></p>
			<?php TR_Online_Cards::copy_button( __( 'Copy link', 'tangnest-robotics' ), $access['link'], 'tr-app__text-btn' ); ?>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( $access['ours'] ) : ?>
		<form method="post" action="">
			<?php wp_nonce_field( 'tr_online_reset_' . (int) $student->id, 'tr_online_reset_nonce' ); ?>
			<input type="hidden" name="tr_online_reset_student" value="<?php echo esc_attr( (int) $student->id ); ?>">
			<input type="hidden" name="tr_app_back" value="<?php echo esc_attr( $back ); ?>">
			<button type="submit" class="tr-app__text-btn"><?php esc_html_e( 'Get a new password', 'tangnest-robotics' ); ?></button>
		</form>
	<?php endif; ?>
</div>
