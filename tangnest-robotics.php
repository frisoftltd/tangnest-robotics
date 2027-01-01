<?php
/**
 * Plugin Name:       Tangnest Robotics — Class & Payment Manager
 * Plugin URI:        https://github.com/frisoftltd/tangnest-robotics
 * Description:       Manages robotics class enrollment, family billing, and IremboPay payments for Tangnest. Standalone — does not require WooCommerce or Tutor LMS.
 * Version:           0.21.1
 * Author:            Fri Soft Ltd
 * Author URI:        https://frisoft.rw
 * License:           GPL-2.0-or-later
 * Text Domain:       tangnest-robotics
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Requires PHP:      7.4
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'TANGNEST_ROBOTICS_VERSION',     '0.21.1' );
define( 'TANGNEST_ROBOTICS_DB_VERSION',  '0.18.0' );
define( 'TANGNEST_ROBOTICS_PLUGIN_FILE', __FILE__ );
define( 'TANGNEST_ROBOTICS_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'TANGNEST_ROBOTICS_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );

// Passwordless dashboard access links (spec v0.3.1). Sites can predefine
// these in wp-config.php before the plugin loads to override the defaults;
// the matching tr_access_* filters give a second override path at runtime.
if ( ! defined( 'TR_ACCESS_LINK_UNUSED_EXPIRY_DAYS' ) ) { define( 'TR_ACCESS_LINK_UNUSED_EXPIRY_DAYS', 7 ); }
if ( ! defined( 'TR_ACCESS_GRACE_WINDOW_MINUTES' ) )    { define( 'TR_ACCESS_GRACE_WINDOW_MINUTES', 120 ); }
if ( ! defined( 'TR_ACCESS_MAX_DEVICES' ) )              { define( 'TR_ACCESS_MAX_DEVICES', 3 ); }

// Independent second token slot (spec v0.7.0) for automatic sends —
// invoice/reminder/welcome/receipt emails and the routine WhatsApp payment
// reminder — kept entirely separate from the device-bound access token
// above so an automatic send can never invalidate the admin's explicit
// "Send access link" links, or vice versa.
if ( ! defined( 'TR_MESSAGE_TOKEN_EXPIRY_DAYS' ) ) { define( 'TR_MESSAGE_TOKEN_EXPIRY_DAYS', 45 ); }

final class Tangnest_Robotics {
	private static ?Tangnest_Robotics $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->includes();
		$this->hooks();
	}

	private function includes(): void {
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-logger.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-db.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-github-updater.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-programs.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-family-events.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-families.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-students.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-enrollments.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-access-tokens.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-message-tokens.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-notifications.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-parent-dashboard.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-invoices.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-invoice-lines.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-invoice-generator.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-reminder-scheduler.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-cron.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-irembopay-settings.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-irembopay-api.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-payment.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-webhook.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-camps.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-camp-registration.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-child-passwords.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-online.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-online-registration.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-online-trials.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-online-add-child.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-child-links.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-online-cards.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-tutor-progress.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-app-data.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-app.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-profile.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-child-pictures.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-parent-picture.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-course-gate.php';
		require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-admin-stats.php'; // Every request: a payment notice changes the numbers too.

		if ( is_admin() ) {
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-admin-menu.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-admin-shell.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-admin-look.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-admin-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-csv.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-analytics-page.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-packages-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-packages-page.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-families-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-family-edit.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-students-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-student-edit.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-settings-page.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-invoices-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-invoice-actions.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-camps-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-camps-page.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-online-table.php';
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/admin/class-tr-online-page.php';
		}

		// wp-cli.phar loads the full plugin stack too, so this must stay
		// gated — nothing in this file may run on, or affect, a normal web
		// request (v0.9.0).
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/cli/class-tr-cli-commands.php';
		}
	}

	private function hooks(): void {
		// Deployment copies files directly and does not fire activation hooks,
		// so the schema must also be kept current via a version check on every load.
		add_action( 'plugins_loaded', [ $this, 'maybe_upgrade' ], 5 );
		add_action( 'init', [ $this, 'load_textdomain' ] );
		add_action( 'admin_init', [ $this, 'admin_init' ] );
		add_action( 'init', [ 'TR_IremboPay_Settings', 'remember_address_once' ] );
		add_action( 'tr_invoice_paid', [ 'TR_Payment', 'clear_hold' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( TANGNEST_ROBOTICS_PLUGIN_FILE ), [ $this, 'plugin_action_links' ] );

		new TR_Parent_Dashboard();
		new TR_Cron();
		new TR_Webhook();
		new TR_Camp_Registration();
		new TR_Child_Passwords();
		new TR_Child_Links();
		new TR_Online();
		new TR_Online_Registration();
		new TR_Online_Add_Child();
		new TR_App();
		new TR_Profile();
		new TR_Child_Pictures();
		new TR_Parent_Picture();
		new TR_Course_Gate();
		new TR_Admin_Stats();

		if ( is_admin() ) {
			new TR_Admin_Menu();
			new TR_Admin_Look();
		}
	}

	public function maybe_upgrade(): void {
		TR_DB::maybe_upgrade();
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'tangnest-robotics', false, dirname( plugin_basename( TANGNEST_ROBOTICS_PLUGIN_FILE ) ) . '/languages' );
	}

	public function admin_init(): void {
		if ( ! is_admin() ) {
			return;
		}

		$this->maybe_handle_check_for_updates();

		$token = defined( 'TANGNEST_ROBOTICS_GITHUB_TOKEN' ) ? TANGNEST_ROBOTICS_GITHUB_TOKEN : '';
		new TR_GitHub_Updater(
			TANGNEST_ROBOTICS_PLUGIN_FILE,
			'frisoftltd',
			'tangnest-robotics',
			$token
		);
	}

	private function maybe_handle_check_for_updates(): void {
		if ( ! isset( $_GET['tr-check-for-updates'] ) ) {
			return;
		}

		check_admin_referer( 'tr_check_for_updates' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		delete_site_transient( 'update_plugins' );
		delete_site_transient( TR_GitHub_Updater::RELEASE_TRANSIENT );

		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	public function plugin_action_links( array $links ): array {
		$url = wp_nonce_url(
			add_query_arg( 'tr-check-for-updates', '1', admin_url( 'plugins.php' ) ),
			'tr_check_for_updates'
		);

		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for Updates', 'tangnest-robotics' ) . '</a>';

		return $links;
	}
}

function tangnest_robotics(): Tangnest_Robotics {
	return Tangnest_Robotics::instance();
}
tangnest_robotics();

register_activation_hook( TANGNEST_ROBOTICS_PLUGIN_FILE, function() {
	require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-db.php';
	// v0.15.0: through the version check, so that switching the plugin off and
	// on after a manual upload can never skip a migration.
	TR_DB::maybe_upgrade();
	TR_DB::create_tables();

	require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-cron.php';
	TR_Cron::maybe_schedule();

	// Belt-and-suspenders (v0.10.4): the 'init' hook registered by the
	// already-bootstrapped TR_Parent_Dashboard instance normally handles
	// this on the very same request, but activation can also run in
	// contexts (WP-CLI, multisite network activation) where that timing
	// isn't guaranteed — this makes the short-link rewrite rule exist
	// and be flushed immediately regardless.
	require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-parent-dashboard.php';
	TR_Parent_Dashboard::register_short_link_rewrite();
} );

register_deactivation_hook( TANGNEST_ROBOTICS_PLUGIN_FILE, function() {
	require_once TANGNEST_ROBOTICS_PLUGIN_DIR . 'includes/class-tr-cron.php';
	TR_Cron::unschedule();
} );
