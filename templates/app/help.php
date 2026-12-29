<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Needs $data. */
$contact = TR_App_Data::contact();
$online  = $data->has_type( 'online' );
?>
<div class="tr-app__panels">
	<?php if ( '' !== implode( '', $contact ) ) : ?>
		<section class="tr-app__panel">
			<h2><?php esc_html_e( 'Contact Tangnest', 'tangnest-robotics' ); ?></h2>
			<?php if ( '' !== $contact['whatsapp'] ) : ?><a class="tr-app__btn" href="<?php echo esc_url( 'https://wa.me/' . preg_replace( '/\D/', '', $contact['whatsapp'] ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Write to us on WhatsApp', 'tangnest-robotics' ); ?></a><?php endif; ?>
			<?php if ( '' !== $contact['phone'] ) : ?><p class="tr-app__pair"><span><?php esc_html_e( 'Phone', 'tangnest-robotics' ); ?></span> <a class="tr-app__link" href="<?php echo esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $contact['phone'] ) ); ?>"><?php echo esc_html( $contact['phone'] ); ?></a></p><?php endif; ?>
			<?php if ( '' !== $contact['email'] ) : ?><p class="tr-app__pair"><span><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></span> <a class="tr-app__link" href="<?php echo esc_url( 'mailto:' . $contact['email'] ); ?>"><?php echo esc_html( $contact['email'] ); ?></a></p><?php endif; ?>
		</section>
	<?php endif; ?>
	<section class="tr-app__panel">
		<h2><?php esc_html_e( 'Questions and answers', 'tangnest-robotics' ); ?></h2>
		<h3><?php esc_html_e( 'How do I pay?', 'tangnest-robotics' ); ?></h3>
		<p><?php esc_html_e( 'Open Payments and press "Pay now". A secure payment window opens. When the payment is confirmed, it shows as paid here. If you see no "Pay now" button, please contact Tangnest.', 'tangnest-robotics' ); ?></p>
		<?php if ( $online ) : ?>
			<h3><?php esc_html_e( 'My child forgot the password. What now?', 'tangnest-robotics' ); ?></h3>
			<p><?php esc_html_e( 'Open My Children, then "View details". You find the username and password there. "Generate new password" makes a new one; the old one stops working.', 'tangnest-robotics' ); ?></p>
			<h3><?php esc_html_e( 'What is the link for my child?', 'tangnest-robotics' ); ?></h3>
			<p><?php esc_html_e( 'With "Send the link to my child" your child opens the course without typing a password. The link is only for your child: do not share it with others. If somebody else has it, press "Generate new password" and the old link stops working.', 'tangnest-robotics' ); ?></p>
		<?php endif; ?>
		<h3><?php esc_html_e( 'How do I set or change my own password?', 'tangnest-robotics' ); ?></h3>
		<p><?php esc_html_e( 'Open My Profile and press "Reset password". We send you an email. Open it and choose your password.', 'tangnest-robotics' ); ?></p>
	</section>
</div>
