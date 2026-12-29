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
	<p class="tr-app__label"><?php esc_html_e( 'Username', 'tangnest-robotics' ); ?></p>
	<div class="tr-app__field"><strong><?php echo esc_html( $access['user']->user_login ); ?></strong><?php TR_Online_Cards::copy_button( __( 'Copy username', 'tangnest-robotics' ), $access['user']->user_login, 'tr-app__copy' ); ?></div>
	<p class="tr-app__label"><?php esc_html_e( 'Password', 'tangnest-robotics' ); ?></p>
	<?php if ( null !== $access['password'] ) : ?>
		<div class="tr-app__field"><strong><?php echo esc_html( $access['password'] ); ?></strong><?php TR_Online_Cards::copy_button( __( 'Copy password', 'tangnest-robotics' ), $access['password'], 'tr-app__copy' ); ?></div>
		<?php if ( $access['is_new'] ) : ?><p class="tr-app__small"><?php esc_html_e( 'Save this password now.', 'tangnest-robotics' ); ?></p><?php endif; ?>
	<?php else : ?>
		<div class="tr-app__field"><span><?php esc_html_e( 'Press "Generate new password" once.', 'tangnest-robotics' ); ?></span></div>
	<?php endif; ?>
	<div class="tr-app__pair-buttons">
		<?php if ( $access['ours'] ) : ?>
			<form method="post" action="">
				<?php wp_nonce_field( 'tr_online_reset_' . (int) $student->id, 'tr_online_reset_nonce' ); ?>
				<input type="hidden" name="tr_online_reset_student" value="<?php echo esc_attr( (int) $student->id ); ?>">
				<input type="hidden" name="tr_app_back" value="<?php echo esc_attr( $back ); ?>">
				<button type="submit" class="tr-app__btn tr-app__btn--second"><?php esc_html_e( 'Generate new password', 'tangnest-robotics' ); ?></button>
			</form>
		<?php endif; ?>
		<?php if ( null !== $access['password'] ) : ?><div><?php TR_Online_Cards::copy_button( __( 'Copy login details', 'tangnest-robotics' ), TR_Online_Cards::login_text( $access ), 'tr-app__btn' ); ?></div><?php endif; ?>
	</div>
	<?php if ( '' !== $access['link'] ) : ?>
		<a class="tr-app__btn tr-app__btn--second" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $access['message'] ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Send the link to my child', 'tangnest-robotics' ); ?></a>
		<?php if ( 'child' === $back ) : ?>
			<?php TR_Online_Cards::copy_button( __( 'Copy link', 'tangnest-robotics' ), $access['link'], 'tr-app__text-btn' ); ?>
			<a class="tr-app__btn tr-app__open" href="<?php echo esc_url( $access['link'] ); ?>" rel="nofollow"><?php esc_html_e( 'Open learner dashboard', 'tangnest-robotics' ); ?><?php echo TR_App::icon( 'open' ); // Escaped where it is built. ?></a>
			<p class="tr-app__small"><?php echo esc_html( sprintf( /* translators: %s: child's first name */ __( 'This signs you out and signs %s in.', 'tangnest-robotics' ), TR_Online_Cards::name( $student ) ) ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<p class="tr-app__info"><?php echo TR_App::icon( 'lock' ); // Escaped where it is built. ?><span><?php esc_html_e( 'Share login details securely with your child.', 'tangnest-robotics' ); ?></span></p>
</div>
