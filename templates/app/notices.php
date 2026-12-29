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
	// The full sentence where a payment starts; elsewhere the pill in the top bar.
	if ( 'payments' === $view || TR_Online_Add_Child::is_open() ) {
		echo TR_IremboPay_Settings::test_label_html(); // Escaped where it is built.
	}
	if ( in_array( $view, [ 'overview', 'children' ], true ) ) {
		foreach ( $data->blocks as $block ) {
			if ( 'online' === $block['type'] ) {
				TR_Online_Cards::render_declined( $block['family'], $block['facts'] );
			}
		}
	}
endif;
TR_App::render_note( $user );
