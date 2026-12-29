<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<section class="tr-app__panel tr-app__narrow">
	<h2><?php echo esc_html( trim( $user->first_name . ' ' . $user->last_name ) ?: $user->display_name ); ?></h2>
	<?php TR_App::part( 'app/account', [ 'user' => $user ] ); ?>
	<p class="tr-app__small"><?php esc_html_e( 'With a password you can sign in at any time with your email address, on any device.', 'tangnest-robotics' ); ?></p>
</section>
