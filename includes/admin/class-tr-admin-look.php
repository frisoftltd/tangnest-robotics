<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WordPress's own admin menu in the Tangnest look (v0.21.1), on every wp-admin
 * screen of a user who can open Robotics; and, on our screens, its bar in white
 * with the way to the screen in it. It is CSS (assets/css/admin-menu.css): no
 * entry is added, removed, renamed or moved, and no permission changes. Others
 * (editors, instructors) get none of it. Settings > General switches it off.
 *
 * The menu keeps WordPress's 160 px: the block editor and other plugins place
 * their bars by that number.
 */
class TR_Admin_Look {
	const OPTION = 'tr_navy_admin_menu'; // '0': off. Nothing stored: on.
	const ICONS  = [ 'robot' => 'M5 9.500h14v9.500H5ZM12 9.500V5.500M12 5.500a1.300 1.300 0 1 0 0-2.600 1.300 1.300 0 0 0 0 2.600ZM2.500 12.500v3.500M21.500 12.500v3.500M9 13v1.500M15 13v1.500M9.500 17h5' ];

	public function __construct() {
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
		add_filter( 'admin_body_class', [ __CLASS__, 'body_class' ] );
		add_action( 'adminmenu', [ __CLASS__, 'logo' ] );
		add_action( 'admin_bar_menu', [ __CLASS__, 'crumbs' ], 999 );
	}

	public static function is_on(): bool {
		return '0' !== (string) get_option( self::OPTION, '1' );
	}

	/** For this user, on this screen? */
	public static function applies(): bool {
		return is_admin() && self::is_on() && current_user_can( TR_Admin_Menu::CAP );
	}

	private static function on_our_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return null !== $screen && TR_Admin_Shell::has_screen( (string) $screen->id );
	}

	public static function enqueue(): void {
		if ( ! self::applies() ) {
			return;
		}
		wp_enqueue_style( 'tangnest-robotics-menu', TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/css/admin-menu.css', [], TANGNEST_ROBOTICS_VERSION );
		wp_add_inline_style( 'tangnest-robotics-menu', self::icons() );
	}

	/** Our line icons, from the same drawings as the screens. */
	public static function icons(): string {
		$image = static fn( string $path ): string => '--tr-i:url("data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>' ) . '")';
		$css   = '.tr-navy #toplevel_page_' . TR_Admin_Menu::PAGE_FAMILIES . '{' . $image( self::ICONS['robot'] ) . '}';
		foreach ( TR_Admin_Shell::SCREENS as $page => $icon ) {
			$css .= '.tr-navy #adminmenu .wp-submenu a[href="admin.php?page=' . $page . '"]{' . $image( TR_Admin_Shell::ICONS[ $icon ] ) . '}';
		}

		return $css;
	}

	public static function body_class( string $classes ): string {
		return self::applies() ? $classes . ' tr-navy ' : $classes;
	}

	/** Inside WordPress's list, so that its script counts the height; the CSS puts it at the top. */
	public static function logo(): void {
		if ( self::applies() ) {
			echo '<li class="tr-navy__logo"><a href="' . esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_FAMILIES ) ) . '" aria-label="' . esc_attr__( 'Tangnest STEM Academy: Robotics', 'tangnest-robotics' ) . '"><svg viewBox="0 0 40 38" aria-hidden="true"><path fill="#24d3e1" d="M1 1h38l-4 9H25v28H15V10H5Z"/><path fill="#fff" d="M4 13h9v8ZM36 13h-9v8Z"/></svg><span><strong>Tangnest</strong><small>STEM ACADEMY</small></span></a></li>';
		}
	}

	/** Admin Portal > Robotics > Screen, in WordPress's bar. A form's own name follows in the row below it. */
	public static function crumbs( $bar ): void {
		if ( ! self::applies() || ! self::on_our_screen() ) {
			return;
		}
		$id   = (string) get_current_screen()->id;
		$html = '';
		foreach ( TR_Admin_Shell::names() as $page => $name ) {
			if ( substr( $id, -strlen( $page ) - 1 ) === '_' . $page ) {
				$html = self::crumb( admin_url(), __( 'Admin Portal', 'tangnest-robotics' ) )
					. self::crumb( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_FAMILIES ), __( 'Robotics', 'tangnest-robotics' ) )
					. ( isset( $_GET['action'] ) ? self::crumb( admin_url( 'admin.php?page=' . $page ), $name ) : '<span aria-current="page">' . esc_html( $name ) . '</span>' );
			}
		}
		$bar->add_node( [ 'id' => 'tr-crumbs', 'title' => $html ] );
	}

	private static function crumb( string $url, string $name ): string {
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
	}
}
