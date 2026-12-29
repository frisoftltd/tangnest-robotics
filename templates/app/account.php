<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** On the Overview and on the Profile. Needs $user; $on_profile true where the forms to change things are (v0.18.1). */
$on_profile = ! empty( $on_profile );
$has_forms  = TR_Profile::has_forms( $user );
$phone      = (string) get_user_meta( $user->ID, 'phone_number', true );
$rows       = [ [ 'mail', 'email', __( 'Email address', 'tangnest-robotics' ), $user->user_email, __( 'Edit email address', 'tangnest-robotics' ) ] ];
if ( '' !== $phone || $has_forms ) {
	$rows[] = [ 'phone', 'phone', __( 'Phone number', 'tangnest-robotics' ), '' !== $phone ? $phone : __( 'Not given yet', 'tangnest-robotics' ), __( 'Edit phone number', 'tangnest-robotics' ) ];
}
$rows[] = [ 'lock', 'password', __( 'Password', 'tangnest-robotics' ), '', __( 'Edit password', 'tangnest-robotics' ) ];
?>
<ul class="tr-app__facts">
	<?php foreach ( $rows as [ $tr_icon, $tr_form, $tr_label, $tr_value, $tr_edit ] ) : ?>
		<li>
			<?php echo TR_App::solid( $tr_icon, 'tr-app__round' ); // Escaped where it is built. ?>
			<div><p class="tr-app__small"><?php echo esc_html( $tr_label ); ?></p><?php if ( '' !== $tr_value ) : ?><strong title="<?php echo esc_attr( $tr_value ); ?>"><?php echo esc_html( $tr_value ); ?></strong><?php else : ?><strong class="tr-app__dots" aria-hidden="true">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</strong><?php endif; ?></div>
			<?php if ( $has_forms && ! $on_profile ) : ?><a class="tr-app__btn tr-app__btn--second" href="<?php echo esc_url( TR_App::url( 'profile' ) . '#tr-' . $tr_form ); ?>" aria-label="<?php echo esc_attr( $tr_edit ); ?>"><?php esc_html_e( 'Edit', 'tangnest-robotics' ); ?></a><?php endif; ?>
			<?php if ( 'password' === $tr_form ) : ?>
				<form method="post" action="">
					<?php wp_nonce_field( TR_App::PASSWORD_ACTION, 'tr_app_password_nonce' ); ?>
					<button type="submit" class="tr-app__btn" name="<?php echo esc_attr( TR_App::PASSWORD_ACTION ); ?>" value="1"><?php esc_html_e( 'Reset password', 'tangnest-robotics' ); ?></button>
				</form>
			<?php endif; ?>
		</li>
	<?php endforeach; ?>
</ul>
<?php if ( ! $has_forms ) : ?><p class="tr-app__small"><?php esc_html_e( 'To change your email or phone number, please contact Tangnest.', 'tangnest-robotics' ); ?></p><?php endif; ?>
