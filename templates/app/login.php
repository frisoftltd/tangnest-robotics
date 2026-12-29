<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<?php if ( TR_Parent_Dashboard::consume_dead_token_notice() ) : ?>
	<p class="tr-app__notice tr-app__notice--bad"><?php esc_html_e( 'This link is no longer active. Contact Tangnest and we\'ll send you a new one.', 'tangnest-robotics' ); ?></p>
<?php endif; ?>
<div class="tr-app__panel tr-app__login">
	<h2><?php esc_html_e( 'Parent Login', 'tangnest-robotics' ); ?></h2>
	<?php TR_App::render_login_note(); ?>
	<?php wp_login_form( [ 'redirect' => TR_Parent_Dashboard::get_url() ] ); ?>
	<div class="tr-app__login-links">
		<a class="tr-app__link" href="<?php echo esc_url( TR_App::lost_password_url() ); ?>"><?php esc_html_e( 'Lost your password?', 'tangnest-robotics' ); ?></a>
		<?php $enroll_url = TR_App::enroll_url(); ?>
		<?php if ( '' !== $enroll_url ) : ?>
			<p><?php esc_html_e( 'New to Tangnest?', 'tangnest-robotics' ); ?> <a class="tr-app__link" href="<?php echo esc_url( $enroll_url ); ?>"><?php esc_html_e( 'Enroll your child', 'tangnest-robotics' ); ?></a></p>
		<?php endif; ?>
		<a class="tr-app__link" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back to the website', 'tangnest-robotics' ); ?></a>
	</div>
</div>
