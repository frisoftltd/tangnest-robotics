<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** The parent's own details and, since v0.18.1, the forms to change them. Needs $user. TR_Profile saves. */
$tr_forms   = TR_Profile::has_forms( $user );
$tr_off     = ! TR_Profile::can_edit( $user );
$tr_create  = TR_Profile::can_create( $user ); // Through the access link, and never set a password (v0.19.1).
$tr_pending = $tr_forms ? TR_Profile::pending( (int) $user->ID ) : null;
/** A label, its field and what is wrong with it. */
$tr_input = static function ( string $label, string $name, string $error_key, array $attributes ): void {
	$error = TR_Profile::error( $error_key );
	$id    = 'tr-profile-' . $error_key;
	echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" required';
	foreach ( $attributes as $key => $value ) {
		echo ' ' . esc_attr( $key ) . '="' . esc_attr( $value ) . '"';
	}
	echo '' !== $error ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error">' : '>';
	echo '</p>';
	if ( '' !== $error ) {
		echo '<p class="tr-app-form__error" id="' . esc_attr( $id ) . '-error" role="alert">' . esc_html( $error ) . '</p>';
	}
};
/** The hidden fields, and in place of them the line for who came through an access link. */
$tr_open = static function ( string $what ) use ( $tr_off, $tr_create ): void {
	if ( $tr_off && ! ( $tr_create && 'create' === $what ) ) {
		echo '<p class="tr-app__small">' . esc_html__( 'Sign in with your password to change this.', 'tangnest-robotics' ) . '</p>';
		return;
	}
	wp_nonce_field( 'tr_profile_' . $what, TR_Profile::NONCE );
	echo '<input type="hidden" name="' . esc_attr( TR_Profile::FIELD ) . '" value="' . esc_attr( $what ) . '">';
};
$tr_url      = TR_App::url( 'profile' );
$tr_disabled = $tr_off ? ' disabled' : '';
?>
<div class="tr-app__profile">
<section class="tr-app__panel">
	<h2><?php echo TR_Parent_Picture::html( $user ); // Escaped where it is built. ?><?php echo esc_html( trim( $user->first_name . ' ' . $user->last_name ) ?: $user->display_name ); ?></h2>
	<?php TR_App::part( 'app/account', [ 'user' => $user, 'on_profile' => true ] ); ?>
	<p class="tr-app__small"><?php esc_html_e( 'With a password you can sign in at any time with your email address, on any device.', 'tangnest-robotics' ); ?></p>
	<form class="tr-app__picture" method="post" action="">
		<?php wp_nonce_field( TR_Parent_Picture::ACTION, TR_Parent_Picture::NONCE ); ?>
		<h3><?php esc_html_e( 'Choose your picture', 'tangnest-robotics' ); ?></h3>
		<div class="tr-app__pictures">
			<?php $tr_chosen = TR_Parent_Picture::chosen( (int) $user->ID ); ?>
			<?php foreach ( TR_Parent_Picture::choices() as $tr_choice ) : ?>
				<button type="submit" name="<?php echo esc_attr( TR_Parent_Picture::ACTION ); ?>" value="<?php echo esc_attr( $tr_choice ); ?>" aria-pressed="<?php echo $tr_choice === $tr_chosen ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( TR_Parent_Picture::PORTRAIT === $tr_choice ? __( 'Portrait', 'tangnest-robotics' ) : ( TR_Parent_Picture::LETTER === $tr_choice ? __( 'First letter', 'tangnest-robotics' ) : sprintf( /* translators: %s: number */ __( 'Picture %s', 'tangnest-robotics' ), $tr_choice ) ) ); ?>"><?php echo TR_Parent_Picture::html( $user, $tr_choice ); // Escaped where it is built. ?></button>
			<?php endforeach; ?>
		</div>
	</form>
</section>
<?php if ( $tr_forms ) : ?>
	<div class="tr-app__stack">
	<form class="tr-app-form" id="tr-phone" method="post" action="<?php echo esc_url( $tr_url . '#tr-phone' ); ?>" novalidate>
		<?php $tr_open( 'phone' ); ?>
		<fieldset<?php echo $tr_disabled; // A fixed word. ?>>
			<legend><?php esc_html_e( 'Change your phone number', 'tangnest-robotics' ); ?></legend>
			<?php $tr_input( __( 'Phone number', 'tangnest-robotics' ), 'tr_phone', 'phone', [ 'type' => 'tel', 'autocomplete' => 'tel', 'placeholder' => '+250788123456', 'value' => TR_Profile::typed( 'phone', (string) get_user_meta( $user->ID, 'phone_number', true ) ) ] ); ?>
			<button type="submit" class="tr-app-form__submit"><?php esc_html_e( 'Save phone number', 'tangnest-robotics' ); ?></button>
		</fieldset>
	</form>

	<form class="tr-app-form" id="tr-email" method="post" action="<?php echo esc_url( $tr_url . '#tr-email' ); ?>" novalidate>
		<?php $tr_open( null !== $tr_pending ? 'email_cancel' : 'email' ); ?>
		<fieldset<?php echo $tr_disabled; // A fixed word. ?>>
			<legend><?php esc_html_e( 'Change your email address', 'tangnest-robotics' ); ?></legend>
			<?php if ( null !== $tr_pending ) : ?>
				<p><?php echo esc_html( sprintf( /* translators: %s: the new email address */ __( 'Waiting for confirmation of %s', 'tangnest-robotics' ), $tr_pending['email'] ) ); ?></p>
				<p class="tr-app__small"><?php esc_html_e( 'Open the link in the email we sent there. It works for 24 hours.', 'tangnest-robotics' ); ?></p>
				<button type="submit" class="tr-app__btn tr-app__btn--second"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></button>
			<?php else : ?>
				<?php $tr_input( __( 'New email address', 'tangnest-robotics' ), 'tr_email', 'email', [ 'type' => 'email', 'autocomplete' => 'email', 'value' => TR_Profile::typed( 'email' ) ] ); ?>
				<?php $tr_input( __( 'Current password', 'tangnest-robotics' ), 'tr_current', 'current_email', [ 'type' => 'password', 'autocomplete' => 'current-password' ] ); ?>
				<p class="tr-app__small"><?php esc_html_e( 'We send a link to the new address. Your address changes when you open it.', 'tangnest-robotics' ); ?></p>
				<button type="submit" class="tr-app-form__submit"><?php esc_html_e( 'Send confirmation link', 'tangnest-robotics' ); ?></button>
			<?php endif; ?>
		</fieldset>
	</form>

	</div>
	<form class="tr-app-form" id="tr-password" method="post" action="<?php echo esc_url( $tr_url . '#tr-password' ); ?>" novalidate>
		<?php $tr_open( $tr_create ? 'create' : 'password' ); ?>
		<fieldset<?php echo $tr_create ? '' : $tr_disabled; // A fixed word. ?>>
			<legend><?php echo esc_html( $tr_create ? __( 'Create a password', 'tangnest-robotics' ) : __( 'Change your password', 'tangnest-robotics' ) ); ?></legend>
			<?php
			if ( ! $tr_create ) {
				$tr_input( __( 'Current password', 'tangnest-robotics' ), 'tr_current', 'current_password', [ 'type' => 'password', 'autocomplete' => 'current-password' ] );
			}
			$tr_input( sprintf( /* translators: %d: number of characters */ __( 'New password (at least %d characters)', 'tangnest-robotics' ), TR_Profile::MIN_LENGTH ), 'tr_new', 'new', [ 'type' => 'password', 'autocomplete' => 'new-password', 'minlength' => (string) TR_Profile::MIN_LENGTH ] );
			$tr_input( __( 'New password again', 'tangnest-robotics' ), 'tr_again', 'again', [ 'type' => 'password', 'autocomplete' => 'new-password' ] );
			?>
			<button type="submit" class="tr-app-form__submit"><?php echo esc_html( $tr_create ? __( 'Save password', 'tangnest-robotics' ) : __( 'Change password', 'tangnest-robotics' ) ); ?></button>
		</fieldset>
		<?php if ( ! $tr_create ) : ?><p class="tr-app__small"><?php esc_html_e( 'Never set a password, or forgot it? Press "Reset password" beside your password and we email you a link.', 'tangnest-robotics' ); ?></p><?php endif; ?>
	</form>
<?php endif; ?>
</div>
