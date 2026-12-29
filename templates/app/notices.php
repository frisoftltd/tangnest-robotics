<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** On top of every screen. Needs $user, $data and $view. */
if ( ! empty( $data->blocks ) ) :
	if ( TR_Parent_Dashboard::consume_token_login_notice( $user->ID ) && ! $data->online_only() ) : ?>
		<p class="tr-app__notice"><?php esc_html_e( 'You\'re signed in with your private link. For extra security you can set a password.', 'tangnest-robotics' ); ?> <a href="<?php echo esc_url( TR_App::url( 'profile' ) ); ?>"><?php esc_html_e( 'Set a password', 'tangnest-robotics' ); ?></a></p>
	<?php endif;
	if ( TR_Parent_Dashboard::just_paid() ) : ?>
		<p class="tr-app__notice" role="status"><?php esc_html_e( 'Payment received — thank you! It may take a minute to appear below.', 'tangnest-robotics' ); ?></p>
	<?php endif;
	echo TR_IremboPay_Settings::test_label_html(); // Escaped where it is built.
	if ( TR_Access_Tokens::is_link_session() && $data->has_type( 'online' ) ) : ?>
		<p class="tr-app__small"><?php esc_html_e( 'You are viewing this page through your access link. Do not forward the link.', 'tangnest-robotics' ); ?></p>
	<?php endif;
	if ( in_array( $view, [ 'overview', 'children' ], true ) ) {
		foreach ( $data->blocks as $block ) {
			if ( 'online' === $block['type'] ) {
				TR_Online_Cards::render_declined( $block['family'], $block['facts'] );
			}
		}
	}
endif;
TR_App::render_note( $user );
