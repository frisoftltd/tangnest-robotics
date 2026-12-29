<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<?php if ( TR_Parent_Dashboard::consume_dead_token_notice() ) : ?>
	<p class="tr-app__notice tr-app__notice--bad"><?php esc_html_e( 'This link is no longer active. Contact Tangnest and we\'ll send you a new one.', 'tangnest-robotics' ); ?></p>
<?php endif; ?>
<div class="tr-app__panel tr-app__login">
	<h2><?php esc_html_e( 'Parent Login', 'tangnest-robotics' ); ?></h2>
	<?php wp_login_form( [ 'redirect' => TR_Parent_Dashboard::get_url() ] ); ?>
</div>
