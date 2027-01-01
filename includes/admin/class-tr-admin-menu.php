<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registers the Robotics admin menu and routes each submenu between its
 * list view and its add/edit form. Form POST handling happens on
 * admin_init (before any output) so each handler can redirect after save.
 */
class TR_Admin_Menu {
	const CAP = 'manage_options';

	const PAGE_FAMILIES = 'tangnest-robotics-families';
	const PAGE_STUDENTS = 'tangnest-robotics-students';
	const PAGE_PACKAGES = 'tangnest-robotics-packages';
	const PAGE_INVOICES = 'tangnest-robotics-invoices';
	const PAGE_CAMPS    = TR_Camps::PAGE;
	const PAGE_ONLINE   = TR_Online::ADMIN_PAGE;
	const PAGE_SETTINGS = 'tangnest-robotics-settings';
	const PAGE_ANALYTICS = 'tangnest-robotics-analytics';

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_filter( 'admin_body_class', [ $this, 'filter_admin_body_class' ] );
		add_action( 'admin_notices', [ $this, 'render_composition_notices' ] );
		add_action( 'admin_notices', [ $this, 'render_dashboard_page_notice' ] );
		add_action( 'admin_notices', [ $this, 'render_short_link_base_notice' ] );
		add_action( 'admin_notices', [ $this, 'render_payment_mode_notice' ] );
		add_action( 'admin_notices', [ $this, 'render_held_payments_notice' ] );
		add_action( 'admin_notices', [ $this, 'render_families_without_package_notice' ] );
		add_action( 'admin_notices', [ $this, 'render_action_notices' ] );

		add_action( 'admin_init', [ 'TR_Family_Edit', 'maybe_handle_submit' ] );
		add_action( 'admin_init', [ 'TR_Family_Edit', 'maybe_handle_invoice_update_action' ] );
		add_action( 'admin_init', [ 'TR_Student_Edit', 'maybe_handle_submit' ] );
		add_action( 'admin_init', [ 'TR_Packages_Page', 'maybe_handle_submit' ] );
		add_action( 'admin_init', [ 'TR_Packages_Page', 'maybe_handle_row_actions' ] );
		add_action( 'admin_init', [ 'TR_Settings_Page', 'maybe_handle_submit' ] );
		add_action( 'admin_init', [ 'TR_Camps_Page', 'maybe_handle_actions' ] );
		add_action( 'admin_init', [ 'TR_Online_Page', 'maybe_handle_actions' ] );
		add_action( 'admin_init', [ 'TR_Invoice_Actions', 'maybe_handle_submit' ] );
		add_action( 'admin_init', [ 'TR_Invoice_Actions', 'maybe_handle_row_actions' ] );
		add_action( 'admin_init', [ 'TR_Invoice_Actions', 'maybe_handle_bulk_actions' ] );
		add_action( 'admin_init', [ $this, 'maybe_handle_row_actions' ] );
		add_action( 'admin_init', [ $this, 'maybe_handle_family_row_actions' ] );
		add_action( 'current_screen', [ 'TR_Csv', 'maybe_send' ] );
	}

	public function register_menu(): void {
		add_menu_page(
			__( 'Robotics', 'tangnest-robotics' ),
			__( 'Robotics', 'tangnest-robotics' ),
			self::CAP,
			self::PAGE_FAMILIES,
			[ $this, 'render_families_page' ],
			'dashicons-groups',
			30
		);

		add_submenu_page( self::PAGE_FAMILIES, __( 'Families', 'tangnest-robotics' ), __( 'Families', 'tangnest-robotics' ), self::CAP, self::PAGE_FAMILIES, [ $this, 'render_families_page' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Analytics', 'tangnest-robotics' ), __( 'Analytics', 'tangnest-robotics' ), self::CAP, self::PAGE_ANALYTICS, [ 'TR_Analytics_Page', 'render' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Camps', 'tangnest-robotics' ), __( 'Camps', 'tangnest-robotics' ), self::CAP, self::PAGE_CAMPS, [ $this, 'render_camps_page' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Online', 'tangnest-robotics' ), __( 'Online', 'tangnest-robotics' ), self::CAP, self::PAGE_ONLINE, [ 'TR_Online_Page', 'render' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Students', 'tangnest-robotics' ), __( 'Students', 'tangnest-robotics' ), self::CAP, self::PAGE_STUDENTS, [ $this, 'render_students_page' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Packages', 'tangnest-robotics' ), __( 'Packages', 'tangnest-robotics' ), self::CAP, self::PAGE_PACKAGES, [ $this, 'render_packages_page' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Invoices', 'tangnest-robotics' ), __( 'Invoices', 'tangnest-robotics' ), self::CAP, self::PAGE_INVOICES, [ $this, 'render_invoices_page' ] );
		add_submenu_page( self::PAGE_FAMILIES, __( 'Settings', 'tangnest-robotics' ), __( 'Settings', 'tangnest-robotics' ), self::CAP, self::PAGE_SETTINGS, [ $this, 'render_settings_page' ] );
	}

	public function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, 'tangnest-robotics' ) ) {
			return;
		}

		wp_enqueue_style(
			'tangnest-robotics-admin',
			TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/css/admin.css',
			[],
			TANGNEST_ROBOTICS_VERSION
		);
		wp_enqueue_script( 'tangnest-robotics-admin', TANGNEST_ROBOTICS_PLUGIN_URL . 'assets/js/admin.js', [], TANGNEST_ROBOTICS_VERSION, true );
	}

	/**
	 * Scopes the always-visible-row-actions and pill-action CSS to only
	 * this plugin's own screens — WooCommerce and Tutor LMS share this
	 * install and must never see it.
	 */
	public function filter_admin_body_class( string $classes ): string {
		$screen = get_current_screen();
		if ( $screen && false !== strpos( $screen->id, 'tangnest-robotics' ) ) {
			$classes .= ' tangnest-robotics-page ';
		}

		return $classes;
	}

	public function render_families_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( in_array( $action, [ 'add', 'edit' ], true ) ) {
			TR_Family_Edit::render();
			return;
		}

		if ( 'create_invoice' === $action && $id > 0 ) {
			TR_Invoice_Actions::render_create_invoice_form( $id );
			return;
		}

		$this->render_families_list();
	}

	private function render_families_list(): void {
		$table = new TR_Families_Table();
		$table->prepare_items();

		?>
		<?php
		$now = TR_Admin_Stats::families();
		$n   = static fn( string $status ): int => $now['status'][ $status ] ?? 0;
		/* translators: 1: active families, 2: inactive families */
		$split = sprintf( __( 'Active: %1$d | Inactive: %2$d', 'tangnest-robotics' ), $n( 'active' ), $n( 'inactive' ) )
			/* translators: %d: families that finished the programme */
			. ( $n( 'completed' ) > 0 ? ' | ' . sprintf( __( 'Completed: %d', 'tangnest-robotics' ), $n( 'completed' ) ) : '' );
		TR_Admin_Shell::open( [
			'page'     => self::PAGE_FAMILIES,
			'title'    => __( 'Families & Robotics Management', 'tangnest-robotics' ),
			'subtitle' => __( 'Manage parents, enrolled students, packages, access links, and invoice status.', 'tangnest-robotics' ),
			'search'   => __( 'Search by parent name or email…', 'tangnest-robotics' ),
			'buttons'  => [ TR_Csv::button( self::PAGE_FAMILIES ), [ __( 'Add New Family', 'tangnest-robotics' ), add_query_arg( [ 'page' => self::PAGE_FAMILIES, 'action' => 'add' ], admin_url( 'admin.php' ) ), true ] ],
			'tiles'    => [
				[ 'blue', 'families', __( 'Total Families', 'tangnest-robotics' ), number_format_i18n( array_sum( $now['status'] ) ), $split, $now['at'] ],
				[ 'turquoise', 'invoices', __( 'Total Invoiced', 'tangnest-robotics' ), number_format( $now['invoiced'] ) . ' RWF', __( 'This month', 'tangnest-robotics' ), $now['at'] ],
				/* translators: %s: percentage */
				[ 'green', 'paid', __( 'Collected', 'tangnest-robotics' ), number_format( $now['collected'] ) . ' RWF', sprintf( __( 'This month, %s%% paid', 'tangnest-robotics' ), number_format( $now['collection_rate'], 1 ) ), $now['at'] ],
				/* translators: %d: number of invoices */
				[ 'orange', 'clock', __( 'Outstanding', 'tangnest-robotics' ), number_format( $now['outstanding'] ) . ' RWF', sprintf( _n( 'This month, %d unpaid invoice', 'This month, %d unpaid invoices', $now['unpaid'], 'tangnest-robotics' ), $now['unpaid'] ), $now['at'] ],
			],
		] );
		?>
			<?php self::render_copy_link_box(); ?>
			<?php if ( 'invoice' === ( $_GET['tr_for'] ?? '' ) ) : ?><p class="tr-admin__only"><strong><?php esc_html_e( 'Create an invoice:', 'tangnest-robotics' ); ?></strong> <?php esc_html_e( 'find the family below, then press "More…" and "Create invoice" in its row.', 'tangnest-robotics' ); ?></p><?php endif; ?>

			<form method="get" id="<?php echo esc_attr( TR_Admin_Shell::FORM ); ?>" class="tr-list">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_FAMILIES ); ?>">
				<?php
				$table->views();
				$table->display();
				?>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	/** The link that "Copy link" or "Regenerate link" was pressed for, shown once. On Families, Online and Camps. */
	public static function render_copy_link_box(): void {
		if ( ! isset( $_GET['tr_show_link'] ) ) {
			return;
		}
		$key       = 'tr_copy_link_' . get_current_user_id();
		$copy_link = get_transient( $key );
		if ( ! $copy_link ) {
			?>
			<div class="notice notice-error"><p><?php esc_html_e( 'Could not generate a link — check that a dashboard page is configured under Robotics → Settings.', 'tangnest-robotics' ); ?></p></div>
			<?php
			return;
		}
		delete_transient( $key );
		?>
		<div class="notice notice-warning tr-link-box">
			<p>
				<strong>
					<?php
					echo $copy_link['regenerated']
						? esc_html__( 'New access link generated — the previous link has stopped working.', 'tangnest-robotics' )
						: esc_html__( 'Here is the family\'s current access link.', 'tangnest-robotics' );
					?>
				</strong>
			</p>
			<p>
				<input type="text" readonly value="<?php echo esc_attr( $copy_link['url'] ); ?>" id="tr-copy-link-field" class="large-text" onclick="this.select();" style="max-width:480px;">
				<button type="button" class="button" onclick="var f=document.getElementById('tr-copy-link-field'); f.select(); f.setSelectionRange(0,99999); document.execCommand('copy');"><?php esc_html_e( 'Copy', 'tangnest-robotics' ); ?></button>
			</p>
		</div>
		<?php
	}

	/** $return 'online': back to Robotics > Online afterwards, not to Families. */
	public static function family_row_action_url( int $family_id, string $action, string $return = '' ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => self::PAGE_FAMILIES, 'tr_row_action' => $action, 'id' => $family_id ] + ( '' !== $return ? [ 'tr_return' => $return ] : [] ), admin_url( 'admin.php' ) ),
			'tr_family_row_action_' . $family_id
		);
	}

	/** Welcome email and access link, for the parent's cell. @return array<string, string> action => link, escaped. */
	public static function family_send_actions( object $family, string $return = '' ): array {
		$id = (int) $family->id;

		return [
			'resend_welcome'     => sprintf( '<a href="%s">%s</a>', esc_url( self::family_row_action_url( $id, 'resend_welcome', $return ) ), esc_html__( 'Resend welcome email', 'tangnest-robotics' ) ),
			// New tab: hits our own handler first (logs the send, generates or
			// reuses the token), which then issues the raw header() redirect to
			// web.whatsapp.com. Opening in a new tab just means that landing
			// happens there instead of navigating the admin away from the list.
			'send_link_whatsapp' => sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( self::family_row_action_url( $id, 'send_link_whatsapp', $return ) ), esc_html__( 'Send access link (WhatsApp)', 'tangnest-robotics' ) ),
			'send_link_email'    => sprintf( '<a href="%s">%s</a>', esc_url( self::family_row_action_url( $id, 'send_link_email', $return ) ), esc_html__( 'Send access link (Email)', 'tangnest-robotics' ) ),
		];
	}

	/** Copy, Regenerate and Revoke, for the Access Link cell. @return array<string, string> action => link, escaped. */
	public static function family_link_actions( object $family, string $return = '' ): array {
		$id      = (int) $family->id;
		$actions = [
			'copy_link' => sprintf( '<a href="%s">%s</a>', esc_url( self::family_row_action_url( $id, 'copy_link', $return ) ), esc_html__( 'Copy link', 'tangnest-robotics' ) ),
		];

		if ( ! empty( $family->access_token_hash ) ) {
			$actions['regenerate_link'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( self::family_row_action_url( $id, 'regenerate_link', $return ) ),
				esc_js( __( 'Generate a fresh access link for this family? The current link (on any device that has not yet consumed it) will stop working.', 'tangnest-robotics' ) ),
				esc_html__( 'Regenerate link', 'tangnest-robotics' )
			);
			$actions['revoke_link'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( self::family_row_action_url( $id, 'revoke_link', $return ) ),
				esc_js( __( 'Revoke this family\'s access link? They will no longer be able to use it.', 'tangnest-robotics' ) ),
				esc_html__( 'Revoke', 'tangnest-robotics' )
			);
		}

		return $actions;
	}

	/** The list a family row action was pressed on. */
	private static function return_page(): string {
		return 'online' === ( $_GET['tr_return'] ?? '' ) ? self::PAGE_ONLINE : self::PAGE_FAMILIES;
	}

	public function render_students_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';

		if ( in_array( $action, [ 'add', 'edit' ], true ) ) {
			TR_Student_Edit::render();
			return;
		}

		$this->render_students_list();
	}

	private function render_students_list(): void {
		$table = new TR_Students_Table();
		$table->prepare_items();
		?>
		<?php
		$now      = TR_Admin_Stats::students();
		$progress = TR_Admin_Stats::progress();
		$n        = static fn( string $status ): int => $now['status'][ $status ] ?? 0;
		/* translators: 1: active students, 2: withdrawn students */
		$split = sprintf( __( '%1$d Active | %2$d Withdrawn', 'tangnest-robotics' ), $n( 'active' ), $n( 'withdrawn' ) )
			/* translators: %d: archived students */
			. ( $n( 'archived' ) > 0 ? ' | ' . sprintf( __( '%d Archived', 'tangnest-robotics' ), $n( 'archived' ) ) : '' );
		$tiles = [ [ 'blue', 'families', __( 'Total Students', 'tangnest-robotics' ), number_format_i18n( array_sum( $now['status'] ) ), $split, $now['at'] ] ];
		foreach ( $now['packages'] as $i => $package ) {
			/* translators: %d: number of families */
			$tiles[] = [ [ 'turquoise', 'purple' ][ $i ], [ 'packages', 'online' ][ $i ], $package['name'], number_format_i18n( $package['children'] ), sprintf( _n( 'Active students, %d family', 'Active students, %d families', $package['families'], 'tangnest-robotics' ), $package['families'] ), $now['at'] ];
		}
		$tiles[] = [
			'green', 'chart', __( 'Avg. Course Progress', 'tangnest-robotics' ), null === $progress['percent'] ? '—' : $progress['percent'] . '%',
			/* translators: %d: number of children */
			0 === $progress['children'] ? __( 'No child has a Tutor course yet', 'tangnest-robotics' ) : sprintf( _n( 'Based on %d child with a Tutor course', 'Based on %d children with a Tutor course', $progress['children'], 'tangnest-robotics' ), $progress['children'] ),
			$progress['at'],
		];
		TR_Admin_Shell::open( [
			'page'     => self::PAGE_STUDENTS,
			'title'    => __( 'Students Directory', 'tangnest-robotics' ),
			'subtitle' => __( 'Monitor individual student enrollment, progress through packages, and active status.', 'tangnest-robotics' ),
			'search'   => __( 'Search by student or parent name…', 'tangnest-robotics' ),
			'buttons'  => [ TR_Csv::button( self::PAGE_STUDENTS ), [ __( 'Add New Student', 'tangnest-robotics' ), add_query_arg( [ 'page' => self::PAGE_STUDENTS, 'action' => 'add' ], admin_url( 'admin.php' ) ), true ] ],
			'tiles'    => $tiles,
		] );
		?>
			<form method="get" id="<?php echo esc_attr( TR_Admin_Shell::FORM ); ?>" class="tr-list">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_STUDENTS ); ?>">
				<?php
				TR_Admin_Shell::keep_order();
				$table->views();
				$table->display();
				?>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	public function render_packages_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		TR_Packages_Page::render();
	}

	public function render_camps_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		TR_Camps_Page::render();
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		TR_Settings_Page::render();
	}

	public function render_invoices_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( 'record_payment' === $action && $id > 0 ) {
			TR_Invoice_Actions::render_record_payment_form( $id );
			return;
		}

		if ( 'waive' === $action && $id > 0 ) {
			TR_Invoice_Actions::render_waive_form( $id );
			return;
		}

		if ( 'edit_amount' === $action && $id > 0 ) {
			TR_Invoice_Actions::render_edit_amount_form( $id );
			return;
		}

		$this->render_invoices_list();
	}

	private function render_invoices_list(): void {
		$table = new TR_Invoices_Table();
		$table->prepare_items();

		// v0.11.1 Task 1: names the period in the heading whenever one is
		// in effect, so a scoped figure (the common case now, since the
		// default is the current month, not "All") is never mistaken for
		// an all-time total.
		$period_label = TR_Invoices_Table::period_heading_label( $table->resolve_period_filter() );
		$heading      = '' !== $period_label
			? sprintf(
				/* translators: %s: month and year, e.g. December 2026 */
				__( 'Invoices — %s', 'tangnest-robotics' ),
				$period_label
			)
			: __( 'Invoices', 'tangnest-robotics' );

		// v0.20.0: "Invoices" on a family's row.
		$family    = TR_Invoices_Table::family_filter() > 0 ? TR_Families::get( TR_Invoices_Table::family_filter() ) : null;
		$user      = null !== $family ? get_userdata( (int) $family->parent_user_id ) : null;
		$of_family = $user ? $user->display_name : ( TR_Invoices_Table::family_filter() > 0 ? __( '(no user)', 'tangnest-robotics' ) : '' );
		?>
		<?php
		TR_Admin_Shell::open( [
			'page'     => self::PAGE_INVOICES,
			'title'    => $heading,
			'subtitle' => __( 'Track IremboPay billing, monthly summaries, payment reminders, and collection progress.', 'tangnest-robotics' ),
			'search'   => __( 'Search by parent name', 'tangnest-robotics' ),
			'tiles'    => $table->tiles(),
			'below'    => [ $table, 'render_overview' ],
			'aside'    => static function () use ( $table ): void { $table->render_month_box(); TR_Invoices_Table::render_quick_actions(); },
		] );
		?>

			<?php if ( '' !== $of_family ) : ?>
				<p class="tr-admin__only"><?php /* translators: %s: parent name */ echo esc_html( sprintf( __( 'Only the invoices of %s, all periods.', 'tangnest-robotics' ), $of_family ) ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_INVOICES ) ); ?>"><?php esc_html_e( 'Show all families', 'tangnest-robotics' ); ?></a></p>
			<?php endif; ?>

			<form method="get" id="<?php echo esc_attr( TR_Admin_Shell::FORM ); ?>" class="tr-list">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_INVOICES ); ?>">
				<?php
				TR_Admin_Shell::keep_order();
				if ( TR_Invoices_Table::family_filter() > 0 ) {
					echo '<input type="hidden" name="family_id" value="' . esc_attr( (string) TR_Invoices_Table::family_filter() ) . '">';
				}
				$table->keep_view();
				$table->views();
				$table->display();
				?>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	/**
	 * Handles every row action from the Families table's parent-name column:
	 * resend the welcome email, send/copy/revoke a passwordless access
	 * link. WhatsApp send is the one branch that redirects off-site.
	 */
	public function maybe_handle_family_row_actions(): void {
		if ( ! isset( $_GET['tr_row_action'], $_GET['id'], $_GET['page'] ) ) {
			return;
		}

		if ( self::PAGE_FAMILIES !== $_GET['page'] ) {
			return;
		}

		$row_action    = sanitize_key( wp_unslash( $_GET['tr_row_action'] ) );
		$family_id     = absint( $_GET['id'] );
		$valid_actions = [ 'resend_welcome', 'send_link_whatsapp', 'send_link_email', 'copy_link', 'regenerate_link', 'revoke_link', 'stop_child_links', 'delete' ];

		if ( ! in_array( $row_action, $valid_actions, true ) || $family_id <= 0 ) {
			return;
		}

		check_admin_referer( 'tr_family_row_action_' . $family_id );

		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$family = TR_Families::get( $family_id );

		if ( 'resend_welcome' === $row_action ) {
			$sent = null !== $family && TR_Notifications::resend_welcome_email( (int) $family->parent_user_id, $family_id );
			$this->redirect_with_notice( $sent ? 'welcome_sent' : 'welcome_failed' );
		}

		if ( 'send_link_email' === $row_action ) {
			$sent = false;
			if ( null !== $family ) {
				$user = get_userdata( (int) $family->parent_user_id );
				if ( $user ) {
					$sent = TR_Notifications::send_access_link_email( $user, $family_id );
				}
			}
			$this->redirect_with_notice( $sent ? 'access_email_sent' : 'access_email_failed' );
		}

		if ( 'send_link_whatsapp' === $row_action ) {
			$whatsapp_url = null !== $family ? $this->build_access_link_whatsapp_url( $family ) : '';
			if ( '' === $whatsapp_url ) {
				$this->redirect_with_notice( 'whatsapp_failed' );
			}
			// Deliberately a raw header() call — not wp_redirect() or
			// wp_safe_redirect(), and NOT esc_url()'d. Both WP redirect
			// functions run the Location value through wp_sanitize_redirect(),
			// which strips every "%0d"/"%0a" (either case) as a defense
			// against CRLF header-injection — that silently deletes the
			// WhatsApp message's line breaks. esc_url() would additionally
			// uppercase any surviving "%0a" to "%0A", which WhatsApp Web
			// also ignores. Safe to bypass both here: every byte of
			// $whatsapp_url is our own construction (fixed host, per-line
			// urlencode()'d text, a phone number already validated against
			// /^07\d{8}$/) — there is no untrusted input that could smuggle
			// a raw CR/LF into the header.
			header( 'Location: ' . $whatsapp_url );
			exit;
		}

		if ( 'copy_link' === $row_action ) {
			if ( null !== $family ) {
				$url = TR_Access_Tokens::get_or_generate_url( $family_id );
				if ( '' !== $url ) {
					$this->store_copy_link( $url, false );
				}
			}
			wp_safe_redirect( add_query_arg( [ 'page' => self::return_page(), 'tr_show_link' => 1 ], admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( 'regenerate_link' === $row_action ) {
			if ( null !== $family ) {
				$url = TR_Access_Tokens::regenerate_url( $family_id );
				if ( '' !== $url ) {
					$this->store_copy_link( $url, true );
				}
			}
			wp_safe_redirect( add_query_arg( [ 'page' => self::return_page(), 'tr_show_link' => 1 ], admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( 'revoke_link' === $row_action ) {
			if ( null !== $family ) {
				TR_Access_Tokens::revoke( $family_id );
			}
			$this->redirect_with_notice( 'link_revoked' );
		}

		if ( 'stop_child_links' === $row_action ) {
			if ( null === $family || ! TR_Families::is_online( $family ) ) {
				$this->redirect_with_notice( 'family_delete_failed' );
			}
			TR_Child_Links::stop_family( $family, get_current_user_id() );
			wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE_FAMILIES, 'action' => 'edit', 'id' => $family_id, 'tr_notice' => 'child_links_stopped' ], admin_url( 'admin.php' ) ) );
			exit;
		}

		if ( 'delete' === $row_action ) {
			if ( null === $family ) {
				$this->redirect_with_notice( 'family_delete_failed' );
			}

			// Re-checked here regardless of what the row action link was
			// rendered for — paid invoices are the financial record and
			// must never be orphaned by a deleted family.
			$paid_count = TR_Invoices::count( [ 'family_id' => $family_id, 'status' => 'paid' ] );
			if ( $paid_count > 0 ) {
				$this->redirect_with_notice( 'family_delete_has_paid_invoices' );
			}

			$user        = get_userdata( (int) $family->parent_user_id );
			$child_count = TR_Families::delete_with_dependents( $family_id );

			TR_Logger::info( 'Family permanently deleted', [
				'family_id'   => $family_id,
				'parent_name' => $user ? $user->display_name : '(unknown)',
				'child_count' => $child_count,
				'deleted_by'  => wp_get_current_user()->user_login,
			] );

			$this->redirect_with_notice( 'family_deleted' );
		}
	}

	private function store_copy_link( string $url, bool $regenerated ): void {
		set_transient(
			'tr_copy_link_' . get_current_user_id(),
			[ 'url' => $url, 'regenerated' => $regenerated ],
			MINUTE_IN_SECONDS
		);
	}

	private function redirect_with_notice( string $notice ): void {
		wp_safe_redirect( add_query_arg( [
			'page'      => self::return_page(),
			'tr_notice' => $notice,
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Builds the pre-filled WhatsApp message from spec Task 3, carrying a
	 * fresh access link (never a password-reset key), via the shared
	 * TR_Notifications::build_whatsapp_message_url() helper (also used by
	 * the invoice-reminder WhatsApp send in TR_Invoice_Actions). Logs both
	 * outcomes — matching the 'Email sent' / 'Email failed to send' pair in
	 * TR_Notifications::send() — since this channel has no other choke
	 * point to log from.
	 */
	private function build_access_link_whatsapp_url( object $family ): string {
		$phone = get_user_meta( (int) $family->parent_user_id, 'phone_number', true );
		if ( '' === TR_Notifications::msisdn( $phone ) ) {
			TR_Logger::error( 'WhatsApp access link not sent: no valid phone number on file', [ 'family_id' => $family->id ] );
			return '';
		}

		$user = get_userdata( (int) $family->parent_user_id );
		if ( ! $user ) {
			TR_Logger::error( 'WhatsApp access link not sent: parent user not found', [ 'family_id' => $family->id ] );
			return '';
		}

		$access_url = TR_Access_Tokens::get_or_generate_url( (int) $family->id );
		if ( '' === $access_url ) {
			TR_Logger::error( 'WhatsApp access link not sent: no dashboard page configured', [ 'family_id' => $family->id ] );
			return '';
		}

		$lines = [
			sprintf( __( 'Hello %s,', 'tangnest-robotics' ), $user->display_name ),
			TR_Notifications::account_line( $family ),
			$access_url,
			__( 'Open it on the phone you want to use. The link stops working after a short while — if you lose it, just ask us for a new one.', 'tangnest-robotics' ),
		];

		$url = TR_Notifications::build_whatsapp_message_url( $phone, $lines );

		if ( '' !== $url ) {
			TR_Logger::info( 'WhatsApp access link sent', [ 'family_id' => $family->id ] );
		} else {
			TR_Logger::error( 'WhatsApp access link not sent: could not build message URL', [ 'family_id' => $family->id ] );
		}

		return $url;
	}

	public function render_action_notices(): void {
		if ( ! isset( $_GET['tr_notice'] ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		$notice   = sanitize_key( wp_unslash( $_GET['tr_notice'] ) );
		$messages = TR_Payment::check_messages() + [
			'welcome_sent'            => [ 'success', __( 'Welcome email sent.', 'tangnest-robotics' ) ],
			'welcome_failed'          => [ 'error', __( 'Welcome email failed to send. Check WP Mail SMTP → Email Log.', 'tangnest-robotics' ) ],
			'access_email_sent'       => [ 'success', __( 'Access link email sent.', 'tangnest-robotics' ) ],
			'access_email_failed'     => [ 'error', __( 'Access link email failed to send. Check WP Mail SMTP → Email Log.', 'tangnest-robotics' ) ],
			'whatsapp_failed'         => [ 'error', __( 'Could not build a WhatsApp link — check the parent has a valid phone number on file and that a dashboard page is configured.', 'tangnest-robotics' ) ],
			'child_links_stopped'     => [ 'success', __( 'All child links of this family are stopped.', 'tangnest-robotics' ) ],
			'link_revoked'            => [ 'success', __( 'Access link revoked.', 'tangnest-robotics' ) ],
			'payment_recorded'        => [ 'success', __( 'Payment recorded.', 'tangnest-robotics' ) ],
			'invoice_waived'          => [ 'success', __( 'Invoice waived.', 'tangnest-robotics' ) ],
			'invoice_cancelled'       => [ 'success', __( 'Invoice cancelled.', 'tangnest-robotics' ) ],
			'reminder_sent'           => [ 'success', __( 'Reminder email sent.', 'tangnest-robotics' ) ],
			'reminder_failed'         => [ 'error', __( 'Reminder email failed to send. Check WP Mail SMTP → Email Log.', 'tangnest-robotics' ) ],
			'reminder_not_needed'     => [ 'error', __( 'No reminder was sent: that invoice is not waiting for payment any more.', 'tangnest-robotics' ) ],
			'whatsapp_reminder_failed' => [ 'error', __( 'Could not build a WhatsApp reminder — check the parent has a valid phone number on file.', 'tangnest-robotics' ) ],
			'marked_overdue'          => [ 'success', __( 'Selected invoices marked overdue.', 'tangnest-robotics' ) ],
			'no_invoices_selected'    => [ 'error', __( 'No invoices were selected.', 'tangnest-robotics' ) ],
			'invoice_created'         => [ 'success', __( 'Invoice created.', 'tangnest-robotics' ) ],
			'invoice_created_date_warning' => [ 'warning', __( 'Invoice created — note the period dates fall outside the selected period month.', 'tangnest-robotics' ) ],
			'invoice_create_failed'   => [ 'error', __( 'Could not create invoice — an invoice for that period may already exist.', 'tangnest-robotics' ) ],
			'invoice_deleted'         => [ 'success', __( 'Invoice permanently deleted.', 'tangnest-robotics' ) ],
			'invoice_delete_failed'   => [ 'error', __( 'That invoice could not be deleted — only cancelled invoices can be deleted.', 'tangnest-robotics' ) ],
			'family_deleted'          => [ 'success', __( 'Family permanently deleted.', 'tangnest-robotics' ) ],
			'family_delete_failed'    => [ 'error', __( 'That family could not be found.', 'tangnest-robotics' ) ],
			'family_delete_has_paid_invoices' => [ 'error', __( 'That family could not be deleted — it has a paid invoice, which is the financial record and must never be removed.', 'tangnest-robotics' ) ],
			'student_status_changed'  => [ 'success', __( 'Student status updated.', 'tangnest-robotics' ) ],
			'invoice_updated'         => [ 'success', __( 'Invoice updated to the new amount.', 'tangnest-robotics' ) ],
			'amount_edited'           => [ 'success', __( 'Invoice amount updated.', 'tangnest-robotics' ) ],
			'camp_moved'              => [ 'success', __( 'Moved to the programme. Monthly billing will start from the next billing day.', 'tangnest-robotics' ) ],
			'camp_deleted'            => [ 'success', __( 'Camp family permanently deleted.', 'tangnest-robotics' ) ],
			'camp_not_found'          => [ 'error', __( 'That camp family could not be found.', 'tangnest-robotics' ) ],
			'camp_delete_has_paid_invoices' => [ 'error', __( 'That camp family could not be deleted — it has a paid invoice, which is the financial record and must never be removed.', 'tangnest-robotics' ) ],
		];

		if ( 'invoices_bulk_deleted' === $notice ) {
			$deleted = isset( $_GET['deleted'] ) ? absint( $_GET['deleted'] ) : 0;
			$skipped = isset( $_GET['skipped'] ) ? absint( $_GET['skipped'] ) : 0;

			$text = $skipped > 0
				? sprintf(
					/* translators: 1: number deleted, 2: number skipped */
					_n( '%1$d invoice deleted, %2$d skipped (not cancelled).', '%1$d invoices deleted, %2$d skipped (not cancelled).', $deleted, 'tangnest-robotics' ),
					$deleted,
					$skipped
				)
				: sprintf(
					/* translators: %d: number deleted */
					_n( '%d invoice deleted.', '%d invoices deleted.', $deleted, 'tangnest-robotics' ),
					$deleted
				);

			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $skipped > 0 ? 'warning' : 'success' ), esc_html( $text ) );
			return;
		}

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		[ $type, $text ] = $messages[ $notice ];
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	/**
	 * v0.14.3 — red, not dismissible, on every plugin screen: either test
	 * mode is on, or live payments are paused because this looks like a copy
	 * of the live site.
	 *
	 * v0.20.1: where the top bar has the "Sandbox Test Mode" pill, the test mode
	 * bar would say it twice. It stays on Settings > IremboPay, where test mode is switched.
	 * On the live site there is no pill, so there the bar stays everywhere.
	 */
	public function render_payment_mode_notice(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		if ( TR_IremboPay_Settings::is_test_mode() ) {
			if ( TR_IremboPay_Settings::show_test_label() && TR_Admin_Shell::has_screen( $screen->id ) && ! ( false !== strpos( $screen->id, self::PAGE_SETTINGS ) && 'irembopay' === TR_Settings_Page::current_tab() ) ) {
				return;
			}
			$title = __( 'TEST MODE is on.', 'tangnest-robotics' );
			$text  = TR_IremboPay_Settings::test_mode_text();
		} elseif ( TR_IremboPay_Settings::is_live_paused() && ! empty( TR_IremboPay_Settings::get()['enabled'] ) ) {
			$title = __( 'Online payments are paused.', 'tangnest-robotics' );
			$text  = __( 'This site has a different address from the one where live payments were set up, so it may be a copy. Parents cannot pay online until an administrator confirms the address.', 'tangnest-robotics' );
		} else {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html( $title ),
			esc_html( $text ),
			esc_url( TR_Settings_Page::tab_url( 'irembopay' ) . '#tr-irembopay' ),
			esc_html__( 'Settings > IremboPay', 'tangnest-robotics' )
		);
	}

	/** v0.14.3 — payments IremboPay reported that could not be accepted, until each invoice is settled. */
	public function render_held_payments_notice(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		foreach ( TR_Payment::hold_messages() as $message ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/** Active programme families that cannot be billed. For the notice and the bell. */
	public static function families_without_package(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . TR_DB::table_families() . ' WHERE status = %s AND package_id IS NULL AND ' . TR_Families::type_clause(),
			[ 'active' ]
		) );
	}

	/**
	 * A family with no package can never be billed correctly and its Pay
	 * button is hidden everywhere — this is the admin-facing counterpart
	 * so it doesn't just go silently unnoticed.
	 */
	public function render_families_without_package_notice(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		$count = self::families_without_package();

		if ( $count <= 0 ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<?php
				printf(
					/* translators: 1: number of families, 2: link to the Families screen */
					esc_html( _n(
						'%1$d active family has no package selected — it cannot be billed or shown a Pay button until you assign one. %2$s',
						'%1$d active families have no package selected — they cannot be billed or shown a Pay button until you assign one. %2$s',
						$count,
						'tangnest-robotics'
					) ),
					$count,
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_FAMILIES ) ) . '">' . esc_html__( 'Review families', 'tangnest-robotics' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	public function render_dashboard_page_notice(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		if ( '' !== TR_Parent_Dashboard::get_url() ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<?php
				printf(
					/* translators: %s: link to the settings page */
					esc_html__( 'No parent dashboard page is set — the welcome email cannot link anywhere until you choose one under %s.', 'tangnest-robotics' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SETTINGS ) ) . '">' . esc_html__( 'Robotics → Settings', 'tangnest-robotics' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * v0.10.4: "/p/" is short and could collide with another plugin's or
	 * the theme's own rewrite rules — TR_Parent_Dashboard::short_link_base()
	 * checks for that once and falls back to "/go/" if so. One-time
	 * informational notice, not a warning the admin needs to act on —
	 * short links work fine either way, this just reports which base won.
	 */
	public function render_short_link_base_notice(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		if ( 'go' !== TR_Parent_Dashboard::short_link_base() ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible">
			<p>
				<?php esc_html_e( 'Short access links use "/go/" instead of "/p/" — another rewrite rule on this site already claims "/p/".', 'tangnest-robotics' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Handles the Deactivate / Reactivate row-action links from the
	 * Students table AND the Family edit screen's children sublist (v0.9.3
	 * — the toggle is reachable from both, since the need to deactivate a
	 * child most often arises while already looking at their family). The
	 * target student's own family_id (not a URL param) decides where to
	 * redirect back to, since "id" already means "family" on the Families
	 * page — the row-action link itself only ever carries the student id.
	 * Nonce + capability are re-verified here even though the link is only
	 * ever rendered for users who already have the capability.
	 */
	public function maybe_handle_row_actions(): void {
		if ( ! isset( $_GET['tr_row_action'], $_GET['id'], $_GET['page'] ) ) {
			return;
		}

		if ( ! in_array( $_GET['page'], [ self::PAGE_STUDENTS, self::PAGE_FAMILIES ], true ) ) {
			return;
		}

		$from_family = self::PAGE_FAMILIES === $_GET['page'];

		$row_action = sanitize_key( wp_unslash( $_GET['tr_row_action'] ) );
		$student_id = absint( $_GET['id'] );

		if ( ! in_array( $row_action, [ 'deactivate', 'reactivate' ], true ) || $student_id <= 0 ) {
			return;
		}

		check_admin_referer( 'tr_student_row_action_' . $student_id );

		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$student = TR_Students::get( $student_id );
		if ( null === $student ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_STUDENTS ) );
			exit;
		}

		$old_status = $student->status;
		$new_status = 'deactivate' === $row_action ? 'withdrawn' : 'active';
		$family_id  = (int) $student->family_id;
		$admin      = wp_get_current_user();
		$child_name = trim( $student->first_name . ' ' . $student->last_name );

		TR_Students::update( $student_id, [
			'first_name'    => $student->first_name,
			'last_name'     => $student->last_name,
			'date_of_birth' => $student->date_of_birth,
			'school'        => $student->school,
			'status'        => $new_status,
			'notes'         => $student->notes,
		] );

		TR_Family_Events::record(
			$family_id,
			'deactivate' === $row_action ? 'child_deactivated' : 'child_reactivated',
			sprintf(
				/* translators: %s: child's full name */
				'deactivate' === $row_action ? __( '%s deactivated', 'tangnest-robotics' ) : __( '%s reactivated', 'tangnest-robotics' ),
				$child_name
			),
			null,
			null,
			$admin->ID
		);

		// v0.10.0: the active child count just changed — recompute the
		// family's billed amount for it. A child's status always toggles
		// regardless; only the amount write is held back (and surfaced via
		// the existing composition-review notice, now able to show exactly
		// why) when there's no price for the new count or a negotiated
		// rate has gone stale. Neither the old nor a guessed new amount is
		// ever written in that case.
		TR_Families::recompute_and_save_amount( $family_id, $admin->ID );

		// Enrollments are historical only (v0.8.0) — a withdrawal no longer
		// touches one, since progress and billing both live on the family.
		TR_Families::flag_composition_change( $family_id );

		TR_Logger::info( 'Student status changed', [
			'student_id' => $student_id,
			'family_id'  => $family_id,
			'old_status' => $old_status,
			'new_status' => $new_status,
			'changed_by' => $admin->user_login,
		] );

		if ( $from_family ) {
			wp_safe_redirect( add_query_arg( [
				'page'      => self::PAGE_FAMILIES,
				'action'    => 'edit',
				'id'        => (int) $student->family_id,
				'tr_notice' => 'student_status_changed',
			], admin_url( 'admin.php' ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( [
			'page'      => self::PAGE_STUDENTS,
			'tr_notice' => 'student_status_changed',
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render_composition_notices(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || false === strpos( $screen->id, 'tangnest-robotics' ) ) {
			return;
		}

		$family_ids = get_option( TR_Families::REVIEW_OPTION, [] );
		if ( ! is_array( $family_ids ) || empty( $family_ids ) ) {
			return;
		}

		foreach ( $family_ids as $family_id ) {
			$family = TR_Families::get( (int) $family_id );
			if ( null === $family ) {
				TR_Families::clear_composition_flag( (int) $family_id );
				continue;
			}

			$user = get_userdata( (int) $family->parent_user_id );
			$name = $user ? $user->display_name : __( '(unknown parent)', 'tangnest-robotics' );

			$review_url = add_query_arg(
				[ 'page' => self::PAGE_FAMILIES, 'action' => 'edit', 'id' => $family->id ],
				admin_url( 'admin.php' )
			);

			// v0.10.0: a child count change that TR_Families::
			// recompute_and_save_amount() couldn't resolve on its own
			// (a missing table price, or a negotiated rate gone stale)
			// gets the specific copy naming exactly what's wrong — the
			// same wording the family form's own hard-block uses — in
			// place of the old generic "composition changed" notice.
			$pricing_issue = TR_Families::pricing_issue( $family );
			?>
			<div class="notice notice-warning">
				<p>
					<?php
					if ( null !== $pricing_issue ) {
						printf(
							/* translators: 1: parent name, 2: the specific pricing problem */
							esc_html__( '%1$s: %2$s', 'tangnest-robotics' ),
							esc_html( $name ),
							esc_html( TR_Families::pricing_issue_message( $pricing_issue ) )
						);
					} else {
						printf(
							/* translators: 1: parent name, 2: monthly amount */
							esc_html__( 'Family composition changed for %1$s. Current monthly amount: %2$s RWF.', 'tangnest-robotics' ),
							esc_html( $name ),
							esc_html( $family->monthly_amount )
						);
					}
					?>
					<a href="<?php echo esc_url( $review_url ); ?>"><?php esc_html_e( 'Review', 'tangnest-robotics' ); ?></a>
				</p>
			</div>
			<?php
		}
	}
}
