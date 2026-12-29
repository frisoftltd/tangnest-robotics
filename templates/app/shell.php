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
$tr_app_title   = 'child' === $tr_app_view ? TR_Invoice_Lines::child_name( $tr_app_kid[1]['student'] ) : ( $tr_app_screens[ $tr_app_view ][1] ?? __( 'Tangnest parents', 'tangnest-robotics' ) );
$tr_app_paths   = [
	'overview' => 'M3 11.5 12 4l9 7.5M5.5 10v10h13V10M10 20v-6h4v6',
	'children' => 'M8.5 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM2 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6M16 11a3 3 0 1 0-1-5.8M17 14.2c2.9.3 5 2.5 5 5.8',
	'payments' => 'M3 6h18v12H3zM3 10h18M7 15h4',
	'profile'  => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM4 21c0-4 3.5-7 8-7s8 3 8 7',
	'help'     => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .8-1 1.7M12 16.5v.2',
];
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
			<a class="tr-app__brand" href="<?php echo esc_url( home_url( '/' ) ); ?>" title="<?php esc_attr_e( 'Back to the website', 'tangnest-robotics' ); ?>">Tangnest <span>STEM</span></a>
			<ul>
				<?php foreach ( $tr_app_screens as $tr_app_name => $tr_app_words ) : ?>
					<?php $tr_app_here = $tr_app_name === $tr_app_view || ( 'child' === $tr_app_view && 'children' === $tr_app_name ); ?>
					<li><a href="<?php echo esc_url( TR_App::url( $tr_app_name ) ); ?>"<?php echo $tr_app_here ? ' class="is-here" aria-current="page"' : ''; ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="<?php echo esc_attr( $tr_app_paths[ $tr_app_name ] ); ?>"/></svg><span><?php echo esc_html( $tr_app_words[0] ); ?></span></a></li>
				<?php endforeach; ?>
			</ul>
			<a class="tr-app__logout tn-parent-logout" href="<?php echo esc_url( TR_App::logout_url() ); ?>"><?php esc_html_e( 'Log out', 'tangnest-robotics' ); ?></a>
		</nav>
	<?php endif; ?>
	<div class="tr-app__page">
		<header class="tr-app__top">
			<h1><?php echo esc_html( $tr_app_title ); ?></h1>
			<?php if ( $tr_app_menu ) : ?>
				<details class="tr-app__user">
					<summary><span class="tr-app__initial" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( TR_App::parent_name( $tr_app_user ), 0, 1 ) ) ); ?></span><span class="tr-app__user-name"><?php echo esc_html( TR_App::parent_name( $tr_app_user ) ); ?></span></summary>
					<div>
						<a href="<?php echo esc_url( TR_App::url( 'profile' ) ); ?>"><?php esc_html_e( 'My profile', 'tangnest-robotics' ); ?></a>
						<a class="tr-app__home" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back to the website', 'tangnest-robotics' ); ?></a>
						<a href="<?php echo esc_url( TR_App::url( 'help' ) ); ?>"><?php esc_html_e( 'Help', 'tangnest-robotics' ); ?></a>
						<a class="tn-parent-logout" href="<?php echo esc_url( TR_App::logout_url() ); ?>"><?php esc_html_e( 'Log out', 'tangnest-robotics' ); ?></a>
					</div>
				</details>
			<?php endif; ?>
		</header>
		<main class="tr-app__main" id="tr-app-main">
			<?php
			TR_Child_Links::render_notice();
			if ( ! $tr_app_in ) {
				TR_App::part( 'app/login' );
			} elseif ( $tr_app_child ) {
				TR_Online_Cards::render_child_view( $tr_app_user );
			} else {
				TR_App::part( 'app/notices', [ 'user' => $tr_app_user, 'data' => $tr_app_data, 'view' => $tr_app_view ] );
				if ( empty( $tr_app_data->blocks ) && in_array( $tr_app_view, [ 'overview', 'children', 'payments' ], true ) ) {
					TR_App::part( 'app/no-family', [ 'data' => $tr_app_data ] );
				} else {
					TR_App::part( 'app/' . $tr_app_view, [ 'user' => $tr_app_user, 'data' => $tr_app_data, 'kid' => $tr_app_kid ] );
				}
				if ( $tr_app_data->has_type( 'online' ) ) {
					TR_Online_Cards::render_script();
				}
			}
			?>
		</main>
	</div>
</div>
<?php wp_footer(); ?>
</body>
</html>
