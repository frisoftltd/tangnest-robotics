<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** The children of every family. Needs $data and $full (true: also "Add another child"). */
foreach ( $data->blocks as $tr_app_index => $block ) :
	if ( count( $data->blocks ) > 1 ) {
		echo '<h2 class="tr-app__section">' . esc_html( TR_App_Data::type_label( $block['type'] ) ) . '</h2>';
	}
	if ( 'online' !== $block['type'] ) {
		TR_App::part( 'parts/class-children', TR_App_Data::class_family_vars( $block ) + [ 'may_add' => $full && $data->may_add, 'avatars' => true ] );
	} else {
		if ( empty( $block['students'] ) ) {
			echo '<p class="tr-app__empty">' . esc_html__( 'No children are enrolled yet.', 'tangnest-robotics' ) . '</p>';
		}
		echo '<div class="tr-app__cards">';
		foreach ( $block['facts']['cards'] as $card ) {
			TR_App::part( 'app/child-card', [ 'block' => $block, 'card' => $card ] );
		}
		if ( $full && $data->may_add ) {
			TR_Online_Add_Child::render_tile( $block['family'] );
		}
		echo '</div>';
	}
	if ( $full ) {
		TR_Online_Add_Child::render_panel( $block['family'], 0 === $tr_app_index, true );
	}
endforeach;
