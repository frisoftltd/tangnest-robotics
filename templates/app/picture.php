<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** "Choose a picture" for one child. Needs $student. */
$chosen = TR_Child_Pictures::chosen( (int) $student->id );
?>
<details class="tr-app__picture">
	<summary class="tr-app__link"><?php esc_html_e( 'Choose a picture', 'tangnest-robotics' ); ?></summary>
	<form method="post" action="">
		<?php wp_nonce_field( TR_Child_Pictures::ACTION . (int) $student->id, 'tr_child_picture_nonce' ); ?>
		<input type="hidden" name="<?php echo esc_attr( TR_Child_Pictures::ACTION ); ?>" value="<?php echo esc_attr( (int) $student->id ); ?>">
		<div class="tr-app__pictures">
			<?php for ( $n = 0; $n <= TR_Child_Pictures::COUNT; $n++ ) : ?>
				<button type="submit" name="tr_picture" value="<?php echo esc_attr( $n ); ?>" aria-pressed="<?php echo $n === $chosen ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( 0 === $n ? __( 'First letter', 'tangnest-robotics' ) : sprintf( /* translators: %d: number */ __( 'Picture %d', 'tangnest-robotics' ), $n ) ); ?>">
					<?php if ( 0 === $n ) : ?><span class="tr-app__avatar tr-app__avatar--<?php echo esc_attr( (int) $student->id % 6 ); ?>" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( TR_Online_Cards::name( $student ), 0, 1 ) ) ); ?></span><?php else : ?><img src="<?php echo esc_url( TR_Child_Pictures::url( $n ) ); ?>" alt=""><?php endif; ?>
				</button>
			<?php endfor; ?>
		</div>
	</form>
</details>
