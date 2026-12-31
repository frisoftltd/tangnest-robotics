<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * What every staff screen stands in (v0.20.0): our menu, the top bar, the title
 * with its buttons, and the tiles. open() and close() take the place of
 * '<div class="wrap"><h1>' and '</div>'. The look is assets/css/admin.css.
 *
 * WordPress's own menu and bar stay. The phone menu, "More..." and the bell
 * open without JavaScript; assets/js/admin.js only adds comfort.
 */
class TR_Admin_Shell {
	const COLLAPSED = 'tr_admin_menu_collapsed'; // User meta: each staff member's own choice.
	const ACTION    = 'tr_admin_menu';
	const README    = 'https://github.com/frisoftltd/tangnest-robotics#staff-screens-v0200';
	/** The table's form. The search box of the top bar belongs to it. */
	const FORM      = 'tr-admin-list';

	const ICONS = [
		'families' => 'M8.5 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM2 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6M16 11a3 3 0 1 0-1-5.8M17 14.2c2.9.3 5 2.5 5 5.8',
		'camps'    => 'M12 5 3 20h18L12 5ZM12 5l1.5-2.5M12 5l-1.5-2.5M9 20l3-6 3 6',
		'online'   => 'M3 5h18v11H3zM8 20h8M12 16v4',
		'students' => 'M12 5 2 10l10 5 10-5-10-5ZM6 12.5V17c3.5 2.7 8.5 2.7 12 0v-4.5',
		'packages' => 'M12 3 4 7.2v9.6L12 21l8-4.2V7.2ZM4 7.2l8 4.2 8-4.2M12 11.4V21',
		'invoices' => 'M6 3h8l5 5v13H6ZM14 3v5h5M9 13h7M9 17h7',
		'settings' => 'M12 15.2a3.2 3.2 0 1 0 0-6.4 3.2 3.2 0 0 0 0 6.4ZM19 12a7 7 0 0 0-.1-1.3l2-1.5-2-3.4-2.3 1a7 7 0 0 0-2.3-1.3L14 3h-4l-.3 2.5a7 7 0 0 0-2.3 1.3l-2.3-1-2 3.4 2 1.5a7 7 0 0 0 0 2.6l-2 1.5 2 3.4 2.3-1a7 7 0 0 0 2.3 1.3L10 21h4l.3-2.5a7 7 0 0 0 2.3-1.3l2.3 1 2-3.4-2-1.5a7 7 0 0 0 .1-1.3Z',
		'menu'     => 'M4 6h16M4 12h16M4 18h16',
		'collapse' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM13.500 8.500 10 12l3.500 3.500',
		'search'   => 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14ZM16 16l5 5',
		'help'     => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM9.5 9.5a2.5 2.5 0 1 1 3.500 2.300c-.7.3-1 .8-1 1.700M12 16.500v.2',
		'bell'     => 'M6 16.500V11a6 6 0 0 1 12 0v5.500l1.500 1.500h-15ZM10 20.500h4',
		'plus'     => 'M12 5v14M5 12h14',
		'paid'     => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM8 12.300l2.800 2.800L16 9.500',
		'clock'    => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM12 7v5.500l3.500 2',
		'chart'    => 'M4 17 10 11l3.500 3.500L20 8M15.500 8H20v4.500',
		'copy'     => 'M9 9h11v11H9zM5 15H4V4h11v1',
		'chat'     => 'M4 20l1.200-4A8 8 0 1 1 8.300 19ZM9 10.500h6M9 13.500h4',
		'mail'     => 'M3 6h18v12H3zM3.500 6.500 12 13l8.500-6.500',
		'calendar' => 'M4 6h16v15H4zM4 10.500h16M8 3v4.500M16 3v4.500',
		'top'      => 'M8 4h8v6a4 4 0 0 1-8 0ZM8 5.500H4.500c0 3 1.500 4.500 3.700 4.700M16 5.500h3.500c0 3-1.500 4.500-3.700 4.700M12 14v4M8.500 20.500h7',
		'money'    => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM12 6.500v11M14.800 9.300c-.5-.9-1.500-1.300-2.800-1.300-1.600 0-2.800.7-2.800 1.900 0 2.700 5.800 1.300 5.800 4.100 0 1.200-1.200 2-3 2-1.500 0-2.500-.5-3-1.500',
		'hidden'   => 'M4 4l16 16M9.900 5.900A9.800 9.800 0 0 1 12 5.700c5 0 8.300 4 9.300 6.300a13 13 0 0 1-2.700 3.700M6.500 7.700A13.500 13.500 0 0 0 2.700 12c1 2.300 4.300 6.300 9.300 6.300 1.700 0 3.200-.5 4.500-1.200M10 10a3 3 0 0 0 4 4',
		'analytics' => 'M4 20h16M6 17v-5h3v5ZM11 17V8h3v9ZM16 17V4h3v13Z',
		'download' => 'M12 4v11M7.500 10.500 12 15l4.500-4.500M4 19.500h16',
		'edit'     => 'M4 20l1-4L16 5l3 3L8 19ZM14 7l3 3',
	];

	/** The screen's own menu entry; an edit form belongs to its list. page => icon. */
	const SCREENS = [
		TR_Admin_Menu::PAGE_ANALYTICS => 'analytics',
		TR_Admin_Menu::PAGE_FAMILIES => 'families',
		TR_Admin_Menu::PAGE_CAMPS    => 'camps',
		TR_Admin_Menu::PAGE_ONLINE   => 'online',
		TR_Admin_Menu::PAGE_STUDENTS => 'students',
		TR_Admin_Menu::PAGE_PACKAGES => 'packages',
		TR_Admin_Menu::PAGE_INVOICES => 'invoices',
		TR_Admin_Menu::PAGE_SETTINGS => 'settings',
	];

	public function __construct() {
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'save_collapsed' ] );
	}

	public static function icon( string $name, string $class = '' ): string {
		return '<svg class="' . esc_attr( trim( 'tr-admin__icon ' . $class ) ) . '" viewBox="0 0 24 24" aria-hidden="true"><path d="' . esc_attr( self::ICONS[ $name ] ) . '"/></svg>';
	}

	public static function is_collapsed(): bool {
		return '1' === (string) get_user_meta( get_current_user_id(), self::COLLAPSED, true );
	}

	/** "Collapse Menu". The script sends the same form without leaving the page. */
	public static function save_collapsed(): void {
		check_admin_referer( self::ACTION, 'tr_menu_nonce' );
		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ), '', [ 'response' => 403 ] );
		}
		update_user_meta( get_current_user_id(), self::COLLAPSED, '1' === ( $_POST['collapsed'] ?? '' ) ? '1' : '0' );

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_FAMILIES ) );
		exit;
	}

	/** @return array<string, string> page => name. */
	private static function names(): array {
		return [
			TR_Admin_Menu::PAGE_ANALYTICS => __( 'Analytics', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_FAMILIES => __( 'Families', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_CAMPS    => __( 'Camps', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_ONLINE   => __( 'Online', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_STUDENTS => __( 'Students', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_PACKAGES => __( 'Packages', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_INVOICES => __( 'Invoices', 'tangnest-robotics' ),
			TR_Admin_Menu::PAGE_SETTINGS => __( 'Settings', 'tangnest-robotics' ),
		];
	}

	/** Is this one of the screens drawn in the shell? $screen_id: WordPress's name for it. */
	public static function has_screen( string $screen_id ): bool {
		foreach ( array_keys( self::SCREENS ) as $page ) {
			if ( substr( $screen_id, -strlen( $page ) - 1 ) === '_' . $page ) {
				return true;
			}
		}

		return false;
	}

	private static function page_url( string $page ): string {
		return admin_url( 'admin.php?page=' . $page );
	}

	/** Our own screens only (v0.20.1): the WordPress menu next to ours has all the others. @return array<int, array{0:string, 1:string, 2:string, 3:string}> address, icon, name, page. */
	private static function menu(): array {
		$out = [];
		foreach ( self::names() as $page => $name ) {
			$out[] = [ self::page_url( $page ), self::SCREENS[ $page ], $name, $page ];
		}

		return $out;
	}

	private static function role_name( WP_User $user ): string {
		$role  = (string) ( array_values( (array) $user->roles )[0] ?? '' );
		$names = wp_roles()->role_names;

		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : '';
	}

	/** Only things that are really waiting for staff. @return array<int, array{0:string, 1:string}> words, address. */
	public static function notices(): array {
		$out = [];
		foreach ( TR_Payment::hold_messages() as $message ) {
			$out[] = [ (string) $message, self::page_url( TR_Admin_Menu::PAGE_INVOICES ) ];
		}
		$count = TR_Admin_Menu::families_without_package();
		if ( $count > 0 ) {
			/* translators: %d: number of families */
			$out[] = [ sprintf( _n( '%d active family has no package.', '%d active families have no package.', $count, 'tangnest-robotics' ), $count ), self::page_url( TR_Admin_Menu::PAGE_FAMILIES ) ];
		}

		return $out;
	}

	/**
	 * @param array $args page: the menu entry (TR_Admin_Menu::PAGE_...). title. subtitle. here: the last crumb of a form.
	 *                    buttons: list of [ words, address, main?, icon ]. tiles: see tile(). before: draws something above the tiles, aside: a box next to them. search: words in the search box, '' for none.
	 */
	public static function open( array $args ): void {
		$args += [ 'subtitle' => '', 'here' => '', 'buttons' => [], 'tiles' => [], 'before' => null, 'aside' => null, 'search' => '' ];
		$user    = wp_get_current_user();
		$role    = self::role_name( $user );
		$name    = self::names()[ $args['page'] ];
		$notices = self::notices();
		$closed  = self::is_collapsed();
		?>
		<div class="wrap tr-admin-wrap tr-admin<?php echo $closed ? ' is-collapsed' : ''; ?>">
			<input type="checkbox" id="tr-admin-open" class="tr-admin__open" aria-label="<?php esc_attr_e( 'Show the Robotics menu', 'tangnest-robotics' ); ?>">
			<nav class="tr-admin__menu" aria-label="<?php esc_attr_e( 'Robotics menu', 'tangnest-robotics' ); ?>">
				<div class="tr-admin__menu-in">
					<a class="tr-admin__brand" href="<?php echo esc_url( self::page_url( TR_Admin_Menu::PAGE_FAMILIES ) ); ?>"><svg class="tr-admin__logo" viewBox="0 0 40 38" aria-hidden="true"><path fill="#24d3e1" d="M1 1h38l-4 9H25v28H15V10H5Z"/><path fill="#fff" d="M4 13h9v8ZM36 13h-9v8Z"/></svg><span class="tr-admin__word"><strong>Tangnest</strong> <small>STEM ACADEMY</small></span></a>
					<ul>
						<?php foreach ( self::menu() as $entry ) : ?>
							<li><a href="<?php echo esc_url( $entry[0] ); ?>" title="<?php echo esc_attr( $entry[2] ); ?>"<?php echo $entry[3] === $args['page'] ? ' class="is-here" aria-current="page"' : ''; ?>><?php echo self::icon( $entry[1] ); // Escaped where it is built. ?><span class="tr-admin__word"><?php echo esc_html( $entry[2] ); ?></span></a></li>
						<?php endforeach; ?>
					</ul>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tr-admin__collapse">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
						<?php wp_nonce_field( self::ACTION, 'tr_menu_nonce' ); ?>
						<button type="submit" name="collapsed" value="<?php echo $closed ? '0' : '1'; ?>" aria-pressed="<?php echo $closed ? 'true' : 'false'; ?>" title="<?php esc_attr_e( 'Collapse Menu', 'tangnest-robotics' ); ?>"><?php echo self::icon( 'collapse' ); // Escaped where it is built. ?><span class="tr-admin__word"><?php esc_html_e( 'Collapse Menu', 'tangnest-robotics' ); ?></span></button>
					</form>
					<div class="tr-admin__me"><?php echo get_avatar( $user->ID, 36 ); // Escaped by WordPress. ?><span class="tr-admin__word"><strong><?php echo esc_html( $user->display_name ); ?></strong> <small><?php echo esc_html( $role ); ?></small></span></div>
				</div>
			</nav>
			<div class="tr-admin__page">
				<header class="tr-admin__top">
					<label class="tr-admin__burger" for="tr-admin-open" title="<?php esc_attr_e( 'Menu', 'tangnest-robotics' ); ?>"><?php echo self::icon( 'menu' ); // Escaped where it is built. ?></label>
					<nav class="tr-admin__crumbs" aria-label="<?php esc_attr_e( 'Where you are', 'tangnest-robotics' ); ?>">
						<a href="<?php echo esc_url( admin_url() ); ?>"><?php esc_html_e( 'Admin Portal', 'tangnest-robotics' ); ?></a>
						<a href="<?php echo esc_url( self::page_url( TR_Admin_Menu::PAGE_FAMILIES ) ); ?>"><?php esc_html_e( 'Robotics', 'tangnest-robotics' ); ?></a>
						<?php if ( '' !== $args['here'] ) : ?><a href="<?php echo esc_url( self::page_url( $args['page'] ) ); ?>"><?php echo esc_html( $name ); ?></a><?php endif; ?>
						<span aria-current="page"><?php echo esc_html( '' !== $args['here'] ? $args['here'] : $name ); ?></span>
					</nav>
					<?php if ( '' !== $args['search'] ) : ?>
						<div class="tr-admin__search" role="search">
							<button type="submit" form="<?php echo esc_attr( self::FORM ); ?>" aria-label="<?php esc_attr_e( 'Search', 'tangnest-robotics' ); ?>"><?php echo self::icon( 'search' ); // Escaped where it is built. ?></button>
							<input type="search" name="s" form="<?php echo esc_attr( self::FORM ); ?>" value="<?php echo esc_attr( isset( $_REQUEST['s'] ) && is_string( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '' ); ?>" placeholder="<?php echo esc_attr( $args['search'] ); ?>" aria-label="<?php echo esc_attr( $args['search'] ); ?>">
						</div>
					<?php endif; ?>
					<div class="tr-admin__tools">
						<?php if ( TR_IremboPay_Settings::show_test_label() ) : ?><span class="tr-admin__test" title="<?php echo esc_attr( __( 'TEST MODE is on.', 'tangnest-robotics' ) . ' ' . TR_IremboPay_Settings::test_mode_text() ); ?>"><?php esc_html_e( 'Sandbox Test Mode', 'tangnest-robotics' ); ?></span><?php endif; ?>
						<a class="tr-admin__tool" href="<?php echo esc_url( self::README ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Help (opens the plugin guide)', 'tangnest-robotics' ); ?>" aria-label="<?php esc_attr_e( 'Help (opens the plugin guide)', 'tangnest-robotics' ); ?>"><?php echo self::icon( 'help' ); // Escaped where it is built. ?></a>
						<?php if ( ! empty( $notices ) ) : ?>
							<details class="tr-admin__drop tr-admin__bell" name="tr-admin-drop">
								<summary aria-label="<?php /* translators: %d: number of notices */ echo esc_attr( sprintf( _n( '%d thing needs attention', '%d things need attention', count( $notices ), 'tangnest-robotics' ), count( $notices ) ) ); ?>"><?php echo self::icon( 'bell' ); // Escaped where it is built. ?><b><?php echo esc_html( (string) count( $notices ) ); ?></b></summary>
								<div><?php foreach ( $notices as $notice ) : ?><a href="<?php echo esc_url( $notice[1] ); ?>"><?php echo esc_html( $notice[0] ); ?></a><?php endforeach; ?></div>
							</details>
						<?php endif; ?>
						<span class="tr-admin__staff"><?php echo get_avatar( $user->ID, 36 ); // Escaped by WordPress. ?><span><strong><?php echo esc_html( $user->display_name ); ?></strong><?php if ( '' !== $role ) : ?><small>(<?php echo esc_html( $role ); ?>)</small><?php endif; ?></span></span>
					</div>
				</header>
				<div class="tr-admin__main">
					<div class="tr-admin__head">
						<div>
							<h1 class="wp-heading-inline"><?php echo esc_html( $args['title'] ); ?></h1>
							<?php if ( '' !== $args['subtitle'] ) : ?><p><?php echo esc_html( $args['subtitle'] ); ?></p><?php endif; ?>
						</div>
						<?php if ( ! empty( $args['buttons'] ) ) : ?>
							<div class="tr-admin__buttons">
								<?php foreach ( $args['buttons'] as $button ) : ?><a class="tr-admin__btn<?php echo ! empty( $button[2] ) ? ' tr-admin__btn--main' : ''; ?>" href="<?php echo esc_url( $button[1] ); ?>"><?php echo self::icon( $button[3] ?? 'plus' ); // Escaped where it is built. ?><?php echo esc_html( $button[0] ); ?></a><?php endforeach; ?>
							</div>
						<?php endif; ?>
					</div>
					<hr class="wp-header-end">
					<?php if ( null !== $args['before'] ) { ( $args['before'] )(); } ?>
					<?php if ( ! empty( $args['tiles'] ) ) : ?>
						<div class="tr-admin__tiles<?php echo null !== $args['aside'] ? ' tr-admin__tiles--aside' : ''; ?>"><?php foreach ( $args['tiles'] as $tile ) { self::tile( $tile ); } if ( null !== $args['aside'] ) { ( $args['aside'] )(); } ?></div>
					<?php endif; ?>
		<?php
	}

	public static function close(): void {
		echo '</div></div></div>';
	}

	/** The order of the list, for its form: the search and the filters do not lose it. */
	public static function keep_order(): void {
		foreach ( [ 'orderby', 'order' ] as $name ) {
			if ( ! empty( $_REQUEST[ $name ] ) && is_string( $_REQUEST[ $name ] ) ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( sanitize_key( wp_unslash( $_REQUEST[ $name ] ) ) ) . '">';
			}
		}
	}

	/** One number. $tile: [ colour, icon, name, value, small line, when it was counted (a timestamp), is the value words and not a number?, a small picture: finished HTML ]. */
	private static function tile( array $tile ): void {
		?>
		<div class="tr-admin__tile">
			<span class="tr-admin__square tr-admin__square--<?php echo esc_attr( $tile[0] ); ?>"><?php echo self::icon( $tile[1] ); // Escaped where it is built. ?></span>
			<div>
				<span class="tr-admin__tile-name" title="<?php echo esc_attr( $tile[2] ); ?>"><?php echo esc_html( $tile[2] ); ?></span>
				<strong<?php echo ! empty( $tile[6] ) ? ' class="is-words" title="' . esc_attr( $tile[3] ) . '"' : ''; ?>><?php echo esc_html( $tile[3] ); ?></strong>
				<span class="tr-admin__tile-line"><span><?php echo esc_html( $tile[4] ); ?></span> <small><?php /* translators: %s: time, e.g. 14:05 */ echo esc_html( sprintf( __( 'updated %s', 'tangnest-robotics' ), wp_date( 'H:i', (int) $tile[5] ) ) ); ?></small></span>
			</div>
			<?php echo $tile[7] ?? ''; // Escaped where it is built. ?>
		</div>
		<?php
	}
}
