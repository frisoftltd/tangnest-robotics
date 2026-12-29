<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Read only in 0.16.0. Needs $user. */
$phone = (string) get_user_meta( $user->ID, 'phone_number', true );
?>
<p class="tr-app__pair"><span><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></span> <strong><?php echo esc_html( $user->user_email ); ?></strong></p>
<?php if ( '' !== $phone ) : ?>
	<p class="tr-app__pair"><span><?php esc_html_e( 'Phone', 'tangnest-robotics' ); ?></span> <strong><?php echo esc_html( $phone ); ?></strong></p>
<?php endif; ?>
<p class="tr-app__small"><?php esc_html_e( 'To change your email or phone number, please contact Tangnest.', 'tangnest-robotics' ); ?></p>
<form method="post" action="">
	<?php wp_nonce_field( TR_App::PASSWORD_ACTION, 'tr_app_password_nonce' ); ?>
	<button type="submit" class="tr-app__btn tr-app__btn--second" name="<?php echo esc_attr( TR_App::PASSWORD_ACTION ); ?>" value="1"><?php esc_html_e( 'Send me an email to set a password', 'tangnest-robotics' ); ?></button>
</form>
