<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Opens the child's course. Needs $link and $student. What it does to the parent's sign-in is behind the "i": with the mouse, a key or a finger. */
$tr_hint = TR_Online_Cards::open_hint( $student );
$tr_tip  = 'tr-tip-' . (int) $student->id;
?>
<div class="tr-app__open-box">
	<a class="tr-app__btn tr-app__open" href="<?php echo esc_url( $link ); ?>" target="_blank" rel="nofollow noopener" title="<?php echo esc_attr( $tr_hint ); ?>" aria-describedby="<?php echo esc_attr( $tr_tip ); ?>"><?php esc_html_e( 'Open learner dashboard', 'tangnest-robotics' ); ?><?php echo TR_App::icon( 'open' ); // Escaped where it is built. ?></a>
	<details class="tr-app__tip"><summary aria-label="<?php esc_attr_e( 'What happens when I open it?', 'tangnest-robotics' ); ?>"><?php echo TR_App::solid( 'info' ); // Escaped where it is built. ?></summary><p id="<?php echo esc_attr( $tr_tip ); ?>"><?php echo esc_html( $tr_hint ); ?></p></details>
</div>
