<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Read only until the next release. Needs $user. */
$phone = (string) get_user_meta( $user->ID, 'phone_number', true );
$rows  = [ [ 'mail', __( 'Email address', 'tangnest-robotics' ), $user->user_email ] ];
if ( '' !== $phone ) {
	$rows[] = [ 'phone', __( 'Phone number', 'tangnest-robotics' ), $phone ];
}
?>
<ul class="tr-app__facts">
	<?php foreach ( $rows as $row ) : ?>
		<li><?php echo TR_App::icon( $row[0], 'tr-app__icon tr-app__round' ); // Escaped where it is built. ?><div><p class="tr-app__small"><?php echo esc_html( $row[1] ); ?></p><strong><?php echo esc_html( $row[2] ); ?></strong></div></li>
	<?php endforeach; ?>
	<li><?php echo TR_App::icon( 'lock', 'tr-app__icon tr-app__round' ); // Escaped where it is built. ?><div><p class="tr-app__small"><?php esc_html_e( 'Password', 'tangnest-robotics' ); ?></p><strong aria-hidden="true">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</strong></div></li>
</ul>
<p class="tr-app__small"><?php esc_html_e( 'To change your email or phone number, please contact Tangnest.', 'tangnest-robotics' ); ?></p>
<div class="tr-app__pair-buttons">
	<button type="button" class="tr-app__btn tr-app__btn--second" disabled><?php esc_html_e( 'Edit', 'tangnest-robotics' ); ?> <span class="tr-app__tag"><?php esc_html_e( 'Soon', 'tangnest-robotics' ); ?></span></button>
	<form method="post" action="">
		<?php wp_nonce_field( TR_App::PASSWORD_ACTION, 'tr_app_password_nonce' ); ?>
		<button type="submit" class="tr-app__btn" name="<?php echo esc_attr( TR_App::PASSWORD_ACTION ); ?>" value="1"><?php esc_html_e( 'Reset password', 'tangnest-robotics' ); ?></button>
	</form>
</div>
