<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** The children of every family. Needs $data and $full (true on My Children: "Add another child" always; on the Overview only where it fills the second place of a row). */
foreach ( $data->blocks as $tr_app_index => $block ) :
	if ( count( $data->blocks ) > 1 ) {
		echo '<h2 class="tr-app__section">' . esc_html( TR_App_Data::type_label( $block['type'] ) ) . '</h2>';
	}
	$tr_app_add = $data->may_add && ( $full || 1 === count( $block['students'] ) % 2 || empty( $block['students'] ) );
	if ( 'online' !== $block['type'] ) {
		TR_App::part( 'parts/class-children', TR_App_Data::class_family_vars( $block ) + [ 'may_add' => $tr_app_add, 'avatars' => true ] );
	} else {
		if ( empty( $block['students'] ) ) {
			echo '<p class="tr-app__empty">' . esc_html__( 'No children are enrolled yet.', 'tangnest-robotics' ) . '</p>';
		}
		echo '<div class="tr-app__cards">';
		foreach ( $block['facts']['cards'] as $card ) {
			TR_App::part( 'app/child-card', [ 'block' => $block, 'card' => $card, 'full' => $full ] );
		}
		if ( $tr_app_add ) {
			TR_Online_Add_Child::render_tile( $block['family'] );
		}
		echo '</div>';
	}
	if ( $full ) {
		TR_Online_Add_Child::render_panel( $block['family'], 0 === $tr_app_index, true );
	}
endforeach;
