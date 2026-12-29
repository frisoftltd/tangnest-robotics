<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/**
 * The parent app: the whole page (v0.16.0). Loaded by TR_App::template() in
 * place of the theme's page. Which screen to show comes from TR_App::current();
 * this file and the screens never read $_GET or $_POST.
 */
$tr_app_user  = wp_get_current_user();
$tr_app_in    = is_user_logged_in();
$tr_app_data  = new TR_App_Data( $tr_app_in ? (int) $tr_app_user->ID : 0 );
$tr_app_child = $tr_app_in && empty( $tr_app_data->blocks ) && TR_Online::is_child_user( $tr_app_user );
$tr_app_menu  = $tr_app_in && ! $tr_app_child;
[ $tr_app_view, $tr_app_kid ] = $tr_app_menu ? TR_App::current( $tr_app_data ) : [ $tr_app_in ? 'child-account' : 'login', null ];
$tr_app_screens = TR_App::screens();
$tr_app_home    = 'overview' === $tr_app_view; // The bar says "Parent dashboard" there, and nothing twice.
$tr_app_title   = $tr_app_home ? __( 'Parent dashboard', 'tangnest-robotics' ) : ( 'child' === $tr_app_view ? TR_Invoice_Lines::child_name( $tr_app_kid[1]['student'] ) : ( $tr_app_screens[ 'security' === $tr_app_view ? 'profile' : $tr_app_view ][1] ?? __( 'Tangnest parents', 'tangnest-robotics' ) ) );
$tr_app_name    = $tr_app_in ? TR_App::parent_name( $tr_app_user ) : '';
$tr_app_picture = $tr_app_menu ? TR_Parent_Picture::html( $tr_app_user ) : '';
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php if ( ! current_theme_supports( 'title-tag' ) ) : ?><title><?php echo esc_html( $tr_app_title ); ?></title><?php endif; ?>
	<?php wp_head(); ?>
</head>
<body class="tr-app-page">
<div class="tr-app<?php echo $tr_app_menu ? '' : ' tr-app--plain'; ?>">
	<?php if ( $tr_app_menu ) : ?>
		<nav class="tr-app__nav" aria-label="<?php esc_attr_e( 'Menu', 'tangnest-robotics' ); ?>">
			<a class="tr-app__brand" href="<?php echo esc_url( home_url( '/' ) ); ?>" title="<?php esc_attr_e( 'Back to the website', 'tangnest-robotics' ); ?>"><svg class="tr-app__logo" viewBox="0 0 40 38" aria-hidden="true"><path fill="#24d3e1" d="M1 1h38l-4 9H25v28H15V10H5Z"/><path fill="#fff" d="M4 13h9v8ZM36 13h-9v8Z"/></svg><span class="tr-app__brand-words"><strong>Tangnest</strong> <small>STEM ACADEMY</small></span></a>
			<ul>
				<?php foreach ( $tr_app_screens as $tr_app_key => $tr_app_words ) : ?>
					<?php $tr_app_here = $tr_app_key === $tr_app_view || ( 'child' === $tr_app_view && 'children' === $tr_app_key ); ?>
					<li class="tr-app__to-<?php echo esc_attr( $tr_app_key ); ?>"><a href="<?php echo esc_url( TR_App::url( $tr_app_key ) ); ?>"<?php echo $tr_app_here ? ' class="is-here" aria-current="page"' : ''; ?>><?php echo $tr_app_here && 'overview' === $tr_app_key ? TR_App::solid( 'home' ) : TR_App::icon( $tr_app_key ); // Escaped where it is built. ?><span class="tr-app__short"><?php echo esc_html( $tr_app_words[0] ); ?></span><span class="tr-app__long"><?php echo esc_html( $tr_app_words[1] ); ?></span></a></li>
				<?php endforeach; ?>
			</ul>
			<details class="tr-app__account">
				<summary><?php echo $tr_app_picture; // Escaped where it is built. ?><span><?php esc_html_e( 'Parent account', 'tangnest-robotics' ); ?></span></summary>
				<div>
					<a href="<?php echo esc_url( TR_App::url( 'profile' ) ); ?>"><?php esc_html_e( 'Profile', 'tangnest-robotics' ); ?></a>
					<a class="tn-parent-logout" href="<?php echo esc_url( TR_App::logout_url() ); ?>"><?php esc_html_e( 'Log out', 'tangnest-robotics' ); ?></a>
				</div>
			</details>
		</nav>
	<?php endif; ?>
	<div class="tr-app__page">
		<header class="tr-app__top">
			<div class="tr-app__crumbs">
				<?php echo TR_App::solid( 'home' ); // Escaped where it is built. ?>
				<?php if ( $tr_app_menu && ! $tr_app_home ) : ?><a class="tr-app__home-crumb" href="<?php echo esc_url( TR_App::url() ); ?>"><?php esc_html_e( 'Parent dashboard', 'tangnest-robotics' ); ?></a><span class="tr-app__slash" aria-hidden="true">/</span><?php endif; ?>
				<h1><?php echo esc_html( $tr_app_title ); ?></h1>
			</div>
			<?php if ( $tr_app_menu ) : ?>
				<div class="tr-app__tools">
					<?php if ( TR_IremboPay_Settings::show_test_label() ) : ?>
						<?php $tr_app_test = wp_strip_all_tags( TR_IremboPay_Settings::test_label_html() ); ?>
						<span class="tr-app__test" title="<?php echo esc_attr( $tr_app_test ); ?>"><span aria-hidden="true"><?php esc_html_e( 'TEST MODE', 'tangnest-robotics' ); ?></span><span class="tr-app__unseen"><?php echo esc_html( $tr_app_test ); ?></span></span>
					<?php endif; ?>
					<a class="tr-app__ask" href="<?php echo esc_url( TR_App::url( 'help' ) ); ?>" aria-label="<?php esc_attr_e( 'Help', 'tangnest-robotics' ); ?>"><?php echo TR_App::icon( 'help' ); // Escaped where it is built. ?></a>
					<details class="tr-app__user">
						<summary><?php echo $tr_app_picture; // Escaped where it is built. ?><span class="tr-app__user-name"><?php echo esc_html( $tr_app_name ); ?></span></summary>
						<div>
							<a href="<?php echo esc_url( TR_App::url( 'profile' ) ); ?>"><?php esc_html_e( 'My profile', 'tangnest-robotics' ); ?></a>
							<a class="tr-app__home" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back to the website', 'tangnest-robotics' ); ?></a>
							<a href="<?php echo esc_url( TR_App::url( 'help' ) ); ?>"><?php esc_html_e( 'Help', 'tangnest-robotics' ); ?></a>
							<a class="tn-parent-logout" href="<?php echo esc_url( TR_App::logout_url() ); ?>"><?php esc_html_e( 'Log out', 'tangnest-robotics' ); ?></a>
						</div>
					</details>
				</div>
			<?php endif; ?>
		</header>
		<main class="tr-app__main" id="tr-app-main">
			<?php
			TR_Child_Links::render_notice();
			if ( ! $tr_app_in ) {
				TR_App::part( 'app/login' );
			} elseif ( $tr_app_child ) {
				TR_App::render_login_note();
				TR_Online_Cards::render_child_view( $tr_app_user );
			} else {
				TR_App::part( 'app/notices', [ 'user' => $tr_app_user, 'data' => $tr_app_data, 'view' => $tr_app_view ] );
				if ( empty( $tr_app_data->blocks ) && in_array( $tr_app_view, [ 'overview', 'children', 'payments' ], true ) ) {
					TR_App::part( 'app/no-family', [ 'data' => $tr_app_data ] );
				} else {
					TR_App::part( 'app/' . ( 'security' === $tr_app_view ? 'profile' : $tr_app_view ), [ 'user' => $tr_app_user, 'data' => $tr_app_data, 'kid' => $tr_app_kid ] );
				}
				if ( TR_Access_Tokens::is_link_session() && $tr_app_data->has_type( 'online' ) ) {
					echo '<p class="tr-app__link-note">' . esc_html__( 'You are viewing this page through your access link. Do not forward the link.', 'tangnest-robotics' ) . '</p>';
				}
				if ( $tr_app_data->has_type( 'online' ) ) {
					TR_Online_Cards::render_script();
					?>
					<script>
					// The small copy buttons are pictures: show a tick once the script above has said "Copied".
					document.addEventListener('click', function (event) {
						var button = event.target.closest && event.target.closest('.tr-app__copy');
						if (!button) { return; }
						setTimeout(function () {
							if (button.textContent !== button.getAttribute('data-copied')) { return; }
							button.classList.add('is-copied');
							setTimeout(function () { button.classList.remove('is-copied'); }, 1700);
						}, 150);
					});
					</script>
					<?php
				}
			}
			?>
		</main>
	</div>
</div>
<?php wp_footer(); ?>
</body>
</html>
