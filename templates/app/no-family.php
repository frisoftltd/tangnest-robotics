<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<?php if ( $data->may_add ) : // Signed in (for example through another course) but no family yet. ?>
	<p class="tr-app__empty"><?php esc_html_e( 'There are no children on your account yet.', 'tangnest-robotics' ); ?></p>
	<div class="tr-app__cards"><?php TR_Online_Add_Child::render_tile( null ); ?></div>
	<?php TR_Online_Add_Child::render_panel( null, true, true ); ?>
<?php else : ?>
	<p class="tr-app__empty"><?php esc_html_e( 'We could not find a Tangnest Robotics family linked to your account. Please contact Tangnest for help.', 'tangnest-robotics' ); ?></p>
<?php endif; ?>
