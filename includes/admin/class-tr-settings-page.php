<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Robotics → Settings: the dashboard page picker, the reminder schedule,
 * and a manual trigger for invoice generation (needed for testing, and for
 * the month cron inevitably doesn't fire).
 */
class TR_Settings_Page {
	const PAGE             = 'tangnest-robotics-settings';
	const NONCE            = 'tr_settings_save';
	const GENERATE_NONCE   = 'tr_generate_invoices_now';
	const REMINDERS_NONCE  = 'tr_reminders_save';
	const IREMBOPAY_NONCE  = 'tr_irembopay_save';
	const CAMP_NONCE       = 'tr_camp_settings_save';
	const ONLINE_NONCE     = 'tr_online_settings_save';
	const CONTACT_NONCE    = 'tr_save_contact';
	const LOOK_NONCE       = 'tr_look_save';
	const ADDRESS_NONCE    = 'tr_irembopay_confirm_address';

	/** v0.20.2: the tabs. Each box has its own form, key and button, as before; saving comes back to its tab. */
	const TABS = [ 'general', 'registration', 'irembopay', 'messaging', 'camp', 'access' ];

	/** The tab of this address; the first one when there is none. */
	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return in_array( $tab, self::TABS, true ) ? $tab : self::TABS[0];
	}

	public static function tab_url( string $tab, array $more = [] ): string {
		return add_query_arg( [ 'page' => self::PAGE ] + ( self::TABS[0] !== $tab ? [ 'tab' => $tab ] : [] ) + $more, admin_url( 'admin.php' ) );
	}

	public static function maybe_handle_submit(): void {
		if ( isset( $_POST['tr_settings_nonce'] ) ) {
			self::handle_settings_save();
			return;
		}

		if ( isset( $_POST['tr_look_nonce'] ) ) {
			self::handle_look_save();
			return;
		}

		if ( isset( $_POST['tr_generate_invoices_nonce'] ) ) {
			self::handle_generate_now();
			return;
		}

		if ( isset( $_POST['tr_reminders_nonce'] ) ) {
			self::handle_reminders_save();
			return;
		}

		if ( isset( $_POST['tr_irembopay_address_nonce'] ) ) {
			self::handle_address_confirm();
			return;
		}

		if ( isset( $_POST['tr_irembopay_nonce'] ) ) {
			self::handle_irembopay_save();
			return;
		}

		if ( isset( $_POST['tr_camp_settings_nonce'] ) ) {
			self::handle_camp_settings_save();
			return;
		}

		if ( isset( $_POST['tr_online_settings_nonce'] ) ) {
			self::handle_online_settings_save();
			return;
		}

		if ( isset( $_POST['tr_contact_nonce'] ) ) {
			self::handle_contact_save();
		}
	}

	/** v0.16.0 — what parents see on the dashboard's Help screen. An empty field shows no line there. */
	private static function handle_contact_save(): void {
		check_admin_referer( self::CONTACT_NONCE, 'tr_contact_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$sent = static function ( string $key ): string {
			return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};
		$old   = TR_App_Data::contact();
		$phone = $sent( 'help_phone' );
		$whats = TR_Camp_Registration::normalize_phone( $sent( 'help_whatsapp' ) );
		$email = $sent( 'help_email' );
		$ok    = [
			'phone'    => '' === $phone || 1 === preg_match( '/^\+?[\d\s().-]{3,25}$/', $phone ),
			'whatsapp' => '' === $whats || TR_Camp_Registration::is_valid_phone( $whats ),
			'email'    => '' === $email || (bool) is_email( $email ),
		];

		// A field that is not right keeps what it was; the others are saved.
		update_option( TR_App_Data::CONTACT_OPTION, [
			'phone'    => $ok['phone'] ? $phone : $old['phone'],
			'whatsapp' => $ok['whatsapp'] ? $whats : $old['whatsapp'],
			'email'    => $ok['email'] ? $email : $old['email'],
		], false );

		$bad = implode( ',', array_keys( array_filter( $ok, static fn( $good ) => ! $good ) ) );
		wp_safe_redirect( self::tab_url( 'messaging', '' === $bad ? [ 'contact_updated' => 1 ] : [ 'contact_bad' => $bad ] ) );
		exit;
	}

	/**
	 * v0.13.0 — the online-course form's own settings (own option, own
	 * nonce, nothing shared with the camp form). Same hidden-0 + checkbox-1
	 * pattern, read with !empty(); the log line records field_present so a
	 * missing field is visible in the log rather than guessed at.
	 */
	private static function handle_online_settings_save(): void {
		check_admin_referer( self::ONLINE_NONCE, 'tr_online_settings_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$notify  = isset( $_POST['online_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['online_notify_email'] ) ) : '';
		$consent = isset( $_POST['online_consent_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['online_consent_text'] ) ) : '';
		$enabled = ! empty( $_POST['online_registration_enabled'] ) && '0' !== (string) $_POST['online_registration_enabled'];

		update_option( TR_Online::OPTION, [
			'enabled'      => $enabled,
			'page_id'      => isset( $_POST['online_registration_page_id'] ) ? absint( $_POST['online_registration_page_id'] ) : 0,
			'notify_email' => is_email( $notify ) ? $notify : '',
			'consent_text' => $consent,
			'trial_grace_days'    => isset( $_POST['online_trial_grace_days'] ) ? max( 0, min( 30, absint( $_POST['online_trial_grace_days'] ) ) ) : 2,
			'trial_reminder_days' => isset( $_POST['online_trial_reminder_days'] ) ? max( 0, min( 30, absint( $_POST['online_trial_reminder_days'] ) ) ) : 3,
			'max_active_trials'   => isset( $_POST['online_max_active_trials'] ) ? absint( $_POST['online_max_active_trials'] ) : 20,
			'trial_terms_text'    => isset( $_POST['online_trial_terms_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['online_trial_terms_text'] ) ) : '',
		], false );

		TR_Logger::info( 'Online registration settings saved', [
			'enabled'       => $enabled,
			'field_present' => isset( $_POST['online_registration_enabled'] ),
			'raw_value'     => isset( $_POST['online_registration_enabled'] ) ? (string) $_POST['online_registration_enabled'] : null,
			'by'            => wp_get_current_user()->user_login,
		] );

		wp_safe_redirect( self::tab_url( 'registration', [ 'online_updated' => 1 ] ) );
		exit;
	}

	/**
	 * v0.12.0 — the public camp form's off switch (default OFF), the page
	 * it lives on, and who is told about each registration. A blank or
	 * invalid notify address is stored as blank, which means "the site
	 * admin email".
	 */
	private static function handle_camp_settings_save(): void {
		check_admin_referer( self::CAMP_NONCE, 'tr_camp_settings_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$notify = isset( $_POST['camp_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['camp_notify_email'] ) ) : '';

		// Absent or "0" is off; "1" is on. Only this key is read for it.
		$enabled = ! empty( $_POST['camp_registration_enabled'] );

		update_option( TR_Camp_Registration::OPTION, [
			'enabled'      => $enabled,
			'page_id'      => isset( $_POST['camp_registration_page_id'] ) ? absint( $_POST['camp_registration_page_id'] ) : 0,
			'notify_email' => is_email( $notify ) ? $notify : '',
		], false );

		TR_Logger::info( 'Camp registration settings saved', [
			'enabled'       => $enabled,
			// Whether the checkbox field reached the server at all (a ticked
			// box, or the explicit 0). false here means something between the
			// browser and PHP removed it — not the handler.
			'field_present' => isset( $_POST['camp_registration_enabled'] ),
			'by'            => wp_get_current_user()->user_login,
		] );

		wp_safe_redirect( self::tab_url( 'camp', [ 'camp_updated' => 1 ] ) );
		exit;
	}

	private static function handle_settings_save(): void {
		check_admin_referer( self::NONCE, 'tr_settings_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$page_id = isset( $_POST['dashboard_page_id'] ) ? absint( $_POST['dashboard_page_id'] ) : 0;
		update_option( TR_Parent_Dashboard::OPTION_PAGE_ID, $page_id );
		update_option( TR_Logger::DEBUG_OPTION, ! empty( $_POST['debug_logging'] ) );

		wp_safe_redirect( self::tab_url( 'general', [ 'updated' => 1 ] ) );
		exit;
	}

	/** v0.21.1 — WordPress's menu in the Tangnest look, or as WordPress made it. */
	private static function handle_look_save(): void {
		check_admin_referer( self::LOOK_NONCE, 'tr_look_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		update_option( TR_Admin_Look::OPTION, '0' === ( $_POST['navy_menu'] ?? '1' ) ? '0' : '1' );

		wp_safe_redirect( self::tab_url( 'general', [ 'updated' => 1 ] ) );
		exit;
	}

	private static function handle_generate_now(): void {
		check_admin_referer( self::GENERATE_NONCE, 'tr_generate_invoices_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		TR_Invoice_Generator::run();

		wp_safe_redirect( self::tab_url( 'general', [ 'generated' => 1 ] ) );
		exit;
	}

	private static function handle_reminders_save(): void {
		check_admin_referer( self::REMINDERS_NONCE, 'tr_reminders_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$selected = isset( $_POST['reminder_stages'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['reminder_stages'] ) ) : [];

		$stages = [];
		foreach ( array_keys( TR_Reminder_Scheduler::STAGES ) as $stage_key ) {
			$stages[ $stage_key ] = in_array( $stage_key, $selected, true );
		}

		update_option( TR_Reminder_Scheduler::OPTION_ENABLED_STAGES, $stages );

		wp_safe_redirect( self::tab_url( 'messaging', [ 'reminders_updated' => 1 ] ) );
		exit;
	}

	/** v0.14.3 — "yes, this is the live site": live payments may start again at this address. */
	private static function handle_address_confirm(): void {
		check_admin_referer( self::ADDRESS_NONCE, 'tr_irembopay_address_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		TR_IremboPay_Settings::confirm_address();
		TR_Logger::warning( 'Live IremboPay payments confirmed for this address', [ 'confirmed_by' => wp_get_current_user()->user_login ] );

		wp_safe_redirect( self::tab_url( 'irembopay', [ 'irembopay_updated' => 1 ] ) );
		exit;
	}

	/** Nothing is saved when anything is wrong, so a form is never half stored. */
	private static function irembopay_fail( array $errors ): void {
		set_transient( self::error_key(), $errors, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::tab_url( 'irembopay' ) );
		exit;
	}

	/**
	 * Secret-key fields are rendered empty (never pre-filled with the real
	 * value — only a placeholder showing the last 4 characters), so a blank
	 * submission means "keep the existing key", not "clear it".
	 */
	private static function handle_irembopay_save(): void {
		check_admin_referer( self::IREMBOPAY_NONCE, 'tr_irembopay_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$existing = TR_IremboPay_Settings::get();

		$new_secret         = isset( $_POST['irembopay_secret_key'] ) ? trim( wp_unslash( $_POST['irembopay_secret_key'] ) ) : '';
		$new_webhook_secret = isset( $_POST['irembopay_webhook_secret'] ) ? trim( wp_unslash( $_POST['irembopay_webhook_secret'] ) ) : '';

		$product_code = isset( $_POST['irembopay_default_product_code'] ) ? sanitize_text_field( wp_unslash( $_POST['irembopay_default_product_code'] ) ) : '';
		if ( '' !== $product_code && ! TR_IremboPay_Settings::is_valid_product_code( $product_code ) ) {
			self::irembopay_fail( [ __( 'Default product code must look like PC- or PI- followed by letters/numbers.', 'tangnest-robotics' ) ] );
		}

		$new_public = isset( $_POST['irembopay_public_key'] ) ? sanitize_text_field( wp_unslash( $_POST['irembopay_public_key'] ) ) : '';

		$sandbox = [];
		foreach ( [ 'sandbox_address', 'sandbox_proxy_address', 'sandbox_secret_key', 'sandbox_public_key', 'sandbox_payment_account', 'sandbox_product_code' ] as $field ) {
			$value = isset( $_POST[ 'irembopay_' . $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'irembopay_' . $field ] ) ) : '';
			if ( TR_IremboPay_Settings::is_live_value( $value ) ) {
				// The value itself is never repeated.
				self::irembopay_fail( [ __( 'A sandbox field contains a live key ("_live_"). Nothing was saved. Use only the sandbox keys there.', 'tangnest-robotics' ) ] );
			}
			$sandbox[ $field ] = $value;
		}
		// Blank keeps the saved key, as for the live keys.
		foreach ( [ 'sandbox_secret_key', 'sandbox_public_key' ] as $field ) {
			if ( '' === $sandbox[ $field ] ) {
				$sandbox[ $field ] = $existing[ $field ];
			}
		}
		if ( '' === $sandbox['sandbox_address'] ) {
			$sandbox['sandbox_address'] = TR_IremboPay_Settings::SANDBOX_API;
		}
		foreach ( [ 'sandbox_address', 'sandbox_proxy_address' ] as $field ) {
			if ( '' !== $sandbox[ $field ] && ! TR_IremboPay_Settings::is_valid_sandbox_address( $sandbox[ $field ] ) ) {
				self::irembopay_fail( [ __( 'The sandbox addresses must start with https:// and must not be the live IremboPay address or the live proxy. Nothing was saved.', 'tangnest-robotics' ) ] );
			}
		}
		if ( '' !== $sandbox['sandbox_product_code'] && ! TR_IremboPay_Settings::is_valid_product_code( $sandbox['sandbox_product_code'] ) ) {
			self::irembopay_fail( [ __( 'Sandbox product code must look like PC- or PI- followed by letters/numbers.', 'tangnest-robotics' ) ] );
		}

		$webhook_secret = '' !== $new_webhook_secret ? $new_webhook_secret : $existing['webhook_secret'];
		$signature_mode = isset( $_POST['irembopay_signature_mode'] ) && 'enforce' === $_POST['irembopay_signature_mode'] ? 'enforce' : 'observe';
		if ( 'enforce' === $signature_mode && '' === $webhook_secret ) {
			self::irembopay_fail( [ __( 'Signature check can be set to Enforce only when a webhook secret is saved. Nothing was saved.', 'tangnest-robotics' ) ] );
		}

		// Away from the live site the box is locked on, so the form says nothing about it: keep what is stored.
		$test_mode = TR_IremboPay_Settings::is_production_site() ? ! empty( $_POST['irembopay_test_mode'] ) : ! empty( $existing['test_mode'] );

		$expiry_hours = isset( $_POST['irembopay_expiry_hours'] ) ? absint( $_POST['irembopay_expiry_hours'] ) : $existing['expiry_hours'];

		TR_IremboPay_Settings::save( $sandbox + [
			'enabled'                    => ! empty( $_POST['irembopay_enabled'] ),
			'secret_key'                 => '' !== $new_secret ? $new_secret : $existing['secret_key'],
			'public_key'                 => '' !== $new_public ? $new_public : $existing['public_key'],
			'payment_account_identifier' => isset( $_POST['irembopay_account_identifier'] ) ? sanitize_text_field( wp_unslash( $_POST['irembopay_account_identifier'] ) ) : $existing['payment_account_identifier'],
			'default_product_code'       => $product_code,
			'expiry_hours'               => $expiry_hours > 0 ? $expiry_hours : 24,
			'webhook_secret'             => $webhook_secret,
			'test_mode'                  => $test_mode,
			'signature_mode'             => $signature_mode,
		] );

		if ( $test_mode !== ! empty( $existing['test_mode'] ) ) {
			TR_Logger::warning( $test_mode ? 'IremboPay test mode switched ON' : 'IremboPay test mode switched OFF', [ 'by' => wp_get_current_user()->user_login ] );
		}

		wp_safe_redirect( self::tab_url( 'irembopay', [ 'irembopay_updated' => 1 ] ) );
		exit;
	}

	private static function error_key(): string {
		return 'tr_irembopay_errors_' . get_current_user_id();
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$irembopay        = TR_IremboPay_Settings::get();
		$irembopay_errors = get_transient( self::error_key() );
		if ( $irembopay_errors ) {
			delete_transient( self::error_key() );
		}

		$tab   = self::current_tab();
		$names = [
			'general'      => __( 'General', 'tangnest-robotics' ),
			'registration' => __( 'Registration Forms', 'tangnest-robotics' ),
			'irembopay'    => __( 'IremboPay', 'tangnest-robotics' ),
			'messaging'    => __( 'Reminders & Messaging', 'tangnest-robotics' ),
			'camp'         => __( 'Camp', 'tangnest-robotics' ),
			'access'       => __( 'Access & Links', 'tangnest-robotics' ),
		];
		?>
		<?php
		TR_Admin_Shell::open( [
			'page'     => TR_Admin_Menu::PAGE_SETTINGS,
			'title'    => __( 'Robotics & Billing Settings', 'tangnest-robotics' ),
			'subtitle' => __( 'Configure the registration forms, IremboPay, reminders, camps and access links. Each box has its own Save button.', 'tangnest-robotics' ),
		] );
		?>
			<ul class="subsubsub">
				<?php foreach ( $names as $key => $name ) : ?>
					<li><a href="<?php echo esc_url( self::tab_url( $key ) ); ?>"<?php echo $key === $tab ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $name ); ?></a></li>
				<?php endforeach; ?>
			</ul>

			<?php if ( isset( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['generated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Invoice generation run complete. Check the Invoices screen and the plugin log for details.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['reminders_updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Reminder schedule saved.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['contact_updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Help details saved.', 'tangnest-robotics' ); ?></p></div>
			<?php elseif ( isset( $_GET['contact_bad'] ) ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'One of the Help details is not right and was not changed. Write the WhatsApp number with the country code, for example +250788123456.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['camp_updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Camp registration settings saved.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['irembopay_updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'IremboPay settings saved.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $irembopay_errors ) ) : ?>
				<div class="notice notice-error"><ul><?php foreach ( $irembopay_errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<?php if ( ! empty( $irembopay['enabled'] ) && '' === $irembopay['default_product_code'] && TR_Programs::has_active_without_product_code() ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Online payments are enabled, there is no default product code set, and at least one active program has no product code of its own. Parents on those programs will see "Could not start the payment" when they try to pay. Set a default on the IremboPay tab, or a code on each program.', 'tangnest-robotics' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="tr-settings tr-settings--<?php echo esc_attr( $tab ); ?>">
				<?php
				switch ( $tab ) {
					case 'registration':
						self::render_registration();
						break;
					case 'irembopay':
						self::render_irembopay( $irembopay );
						break;
					case 'messaging':
						self::render_messaging();
						break;
					case 'camp':
						self::render_camp();
						break;
					case 'access':
						self::render_access();
						break;
					default:
						self::render_general();
				}
				?>
			</div>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	private static function render_general(): void {
		$current_page_id = (int) get_option( TR_Parent_Dashboard::OPTION_PAGE_ID, 0 );
		?>
		<?php if ( ! TR_Child_Passwords::is_ready() ) : ?>
			<div class="notice notice-warning"><p><?php esc_html_e( 'Parents cannot see their children\'s passwords yet.', 'tangnest-robotics' ); ?> <a href="<?php echo esc_url( self::tab_url( 'access' ) ); ?>"><?php esc_html_e( 'See Access & Links', 'tangnest-robotics' ); ?></a></p></div>
		<?php endif; ?>
		<section class="tr-box">
			<h2><?php esc_html_e( 'Parent dashboard and log', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::NONCE, 'tr_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-dashboard-page"><?php esc_html_e( 'Parent dashboard page', 'tangnest-robotics' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages( [
								'name'              => 'dashboard_page_id',
								'id'                => 'tr-dashboard-page',
								'selected'          => $current_page_id,
								'show_option_none'  => __( '— Select page —', 'tangnest-robotics' ),
								'option_none_value' => 0,
								'post_status'       => 'publish',
							] );
							?>
							<p class="description"><?php esc_html_e( 'The page containing the [tangnest_parent_dashboard] shortcode.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Debug logging', 'tangnest-robotics' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="debug_logging" value="1" <?php checked( TR_Logger::debug_enabled() ); ?>>
								<?php esc_html_e( 'Write verbose debug lines to the plugin log', 'tangnest-robotics' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default. Info, warning and error lines are always written regardless of this setting — this only controls the high-volume debug ones. Turn on temporarily while diagnosing an issue, then off again.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'tangnest-robotics' ) ); ?>
			</form>
		</section>

		<?php $navy = TR_Admin_Look::is_on(); ?>
		<section class="tr-box">
			<h2><?php esc_html_e( 'Navy admin menu', 'tangnest-robotics' ); ?> <span class="tr-pill tr-pill--<?php echo $navy ? 'good' : 'off'; ?>"><?php echo $navy ? esc_html__( 'On', 'tangnest-robotics' ) : esc_html__( 'Off', 'tangnest-robotics' ); ?></span></h2>
			<form method="post">
				<?php wp_nonce_field( self::LOOK_NONCE, 'tr_look_nonce' ); ?>
				<p><?php esc_html_e( 'Shows the WordPress menu in the Tangnest look, for everybody who can open Robotics. It changes colours only: every entry stays and works. Switch it off if it ever clashes with another plugin.', 'tangnest-robotics' ); ?></p>
				<p class="submit"><button type="submit" class="button" name="navy_menu" value="<?php echo $navy ? '0' : '1'; ?>"><?php echo $navy ? esc_html__( 'Switch off', 'tangnest-robotics' ) : esc_html__( 'Switch on', 'tangnest-robotics' ); ?></button></p>
			</form>
		</section>

		<section class="tr-box">
			<h2><?php esc_html_e( 'Invoices', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::GENERATE_NONCE, 'tr_generate_invoices_nonce' ); ?>
				<p><?php esc_html_e( 'Runs the same daily job that checks every active family\'s billing day and creates any invoices that are due today. Safe to run more than once — an invoice already created for the current period is never duplicated.', 'tangnest-robotics' ); ?></p>
				<?php submit_button( __( 'Generate Invoices Now', 'tangnest-robotics' ), 'secondary' ); ?>
			</form>
		</section>
		<?php
	}

	private static function render_messaging(): void {
		$enabled_stages = TR_Reminder_Scheduler::enabled_stages();
		$contact        = TR_App_Data::contact();
		?>
		<section class="tr-box">
			<h2><?php esc_html_e( 'Payment Reminders', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::REMINDERS_NONCE, 'tr_reminders_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Automatic reminders', 'tangnest-robotics' ); ?></th>
						<td>
							<?php foreach ( TR_Reminder_Scheduler::STAGE_LABELS as $stage_key => $label ) : ?>
								<label class="tr-tick">
									<input type="checkbox" name="reminder_stages[]" value="<?php echo esc_attr( $stage_key ); ?>" <?php checked( ! empty( $enabled_stages[ $stage_key ] ) ); ?>>
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Each stage fires at most once per invoice, whether or not it is checked here at the time the invoice was created. Turning a stage off stops it going forward — it does not un-send anything already sent.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Reminder Settings', 'tangnest-robotics' ) ); ?>
			</form>
		</section>

		<section class="tr-box">
			<h2><?php esc_html_e( 'Help for parents', 'tangnest-robotics' ); ?></h2>
			<p><?php esc_html_e( 'Parents see these on the Help screen of their dashboard. Leave a field empty to show nothing.', 'tangnest-robotics' ); ?></p>
			<form method="post">
				<?php wp_nonce_field( self::CONTACT_NONCE, 'tr_contact_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-help-phone"><?php esc_html_e( 'Phone', 'tangnest-robotics' ); ?></label></th>
						<td><input type="tel" id="tr-help-phone" name="help_phone" class="regular-text" value="<?php echo esc_attr( $contact['phone'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-help-whatsapp"><?php esc_html_e( 'WhatsApp number', 'tangnest-robotics' ); ?></label></th>
						<td><input type="tel" id="tr-help-whatsapp" name="help_whatsapp" class="regular-text" placeholder="+250788123456" value="<?php echo esc_attr( $contact['whatsapp'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-help-email"><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></label></th>
						<td><input type="email" id="tr-help-email" name="help_email" class="regular-text" value="<?php echo esc_attr( $contact['email'] ); ?>"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Help details', 'tangnest-robotics' ) ); ?>
			</form>
		</section>
		<?php
	}

	private static function render_irembopay( array $irembopay ): void {
		?>
		<section class="tr-box">
			<h2 id="tr-irembopay"><?php esc_html_e( 'IremboPay', 'tangnest-robotics' ); ?></h2>

			<?php if ( TR_IremboPay_Settings::is_live_paused() ) : ?>
				<div class="notice notice-error inline">
					<p><strong><?php esc_html_e( 'Live payments are paused on this site.', 'tangnest-robotics' ); ?></strong></p>
					<p><?php esc_html_e( 'The plugin remembers the address of the live site. This site has a different address, so it may be a copy made for testing. A copy must never take real money, so parents cannot pay online here.', 'tangnest-robotics' ); ?></p>
					<p><?php esc_html_e( 'Press the button only if this is now the real, live site (for example, after moving to a new address). If this is a test copy, do not press it: switch test mode on instead.', 'tangnest-robotics' ); ?></p>
					<form method="post">
						<?php wp_nonce_field( self::ADDRESS_NONCE, 'tr_irembopay_address_nonce' ); ?>
						<p><button type="submit" class="button"><?php esc_html_e( 'This is the live site: allow live payments here', 'tangnest-robotics' ); ?></button></p>
					</form>
				</div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( self::IREMBOPAY_NONCE, 'tr_irembopay_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Test mode', 'tangnest-robotics' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="irembopay_test_mode" value="1" <?php checked( TR_IremboPay_Settings::is_test_mode() ); ?> <?php echo TR_IremboPay_Settings::is_production_site() ? '' : 'disabled'; ?>>
								<?php esc_html_e( 'Use the IremboPay sandbox instead of real payments', 'tangnest-robotics' ); ?>
							</label>
							<p class="description">
								<?php
								echo TR_IremboPay_Settings::is_production_site()
									? esc_html__( 'While this is on, parents see no Pay button and nobody can pay online.', 'tangnest-robotics' )
									: esc_html__( 'Always on here: WordPress says this is not the live site. The live keys are never used on it.', 'tangnest-robotics' );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Enable online payments', 'tangnest-robotics' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="irembopay_enabled" value="1" <?php checked( ! empty( $irembopay['enabled'] ) ); ?>>
								<?php esc_html_e( 'Show Pay now buttons on the dashboard and in invoice/reminder emails', 'tangnest-robotics' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'When off, no Pay button appears anywhere — manual recording (cash, bank, mobile money) is unaffected.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-secret"><?php esc_html_e( 'Secret key', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="password" id="tr-irembopay-secret" name="irembopay_secret_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( TR_IremboPay_Settings::masked( 'secret_key' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Never displayed again in full once saved. Leave blank to keep the current key.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-public"><?php esc_html_e( 'Public key', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="text" id="tr-irembopay-public" name="irembopay_public_key" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( TR_IremboPay_Settings::masked( 'public_key' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Leave blank to keep the current key.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-account"><?php esc_html_e( 'Payment account identifier', 'tangnest-robotics' ); ?></label></th>
						<td><input type="text" id="tr-irembopay-account" name="irembopay_account_identifier" class="regular-text" value="<?php echo esc_attr( $irembopay['payment_account_identifier'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-product"><?php esc_html_e( 'Default product code', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="text" id="tr-irembopay-product" name="irembopay_default_product_code" class="regular-text" placeholder="PC-XXXXXXXX" value="<?php echo esc_attr( $irembopay['default_product_code'] ); ?>">
							<p class="description"><?php esc_html_e( 'Used when a program has no IremboPay product code of its own.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-expiry"><?php esc_html_e( 'Invoice expiry (hours)', 'tangnest-robotics' ); ?></label></th>
						<td><input type="number" id="tr-irembopay-expiry" name="irembopay_expiry_hours" min="1" value="<?php echo esc_attr( $irembopay['expiry_hours'] ); ?>"></td>
					</tr>
					<tr class="tr-wide">
						<th><label for="tr-irembopay-webhook-url"><?php esc_html_e( 'Notice address (webhook)', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="text" id="tr-irembopay-webhook-url" class="regular-text" readonly value="<?php echo esc_attr( TR_IremboPay_Settings::webhook_url() ); ?>" onclick="this.select();">
							<button type="button" class="button" onclick="var f=document.getElementById('tr-irembopay-webhook-url'); f.select(); f.setSelectionRange(0,99999); document.execCommand('copy');"><?php esc_html_e( 'Copy', 'tangnest-robotics' ); ?></button>
							<p class="description"><?php esc_html_e( 'Set this address in your IremboPay portal. Until you do, notices still arrive at the old address:', 'tangnest-robotics' ); ?><br><code><?php echo esc_html( TR_IremboPay_Settings::old_webhook_url() ); ?></code></p>
							<p class="description"><?php esc_html_e( 'Both addresses work for Tangnest Robotics payments, and the log says which one a notice used. Change it only when nothing is sold through WooCommerce any more: notices about WooCommerce orders are not handled at the new address.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-webhook-secret"><?php esc_html_e( 'Webhook secret', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="password" id="tr-irembopay-webhook-secret" name="irembopay_webhook_secret" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e( 'Leave blank to keep the current one', 'tangnest-robotics' ); ?>">
							<strong><?php echo '' !== $irembopay['webhook_secret'] ? esc_html__( 'Webhook secret: set', 'tangnest-robotics' ) : esc_html__( 'Webhook secret: not set', 'tangnest-robotics' ); ?></strong>
							<p class="description"><?php esc_html_e( 'IremboPay signs notices with the secret set in the IremboPay portal for the callback address, which is the WooCommerce plugin\'s. Observe mode shows in the log whether the saved secret matches.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-signature"><?php esc_html_e( 'Signature check', 'tangnest-robotics' ); ?></label></th>
						<td>
							<select id="tr-irembopay-signature" name="irembopay_signature_mode">
								<option value="observe" <?php selected( $irembopay['signature_mode'], 'observe' ); ?>><?php esc_html_e( 'Observe: write the result in the log, accept the notice', 'tangnest-robotics' ); ?></option>
								<option value="enforce" <?php selected( $irembopay['signature_mode'], 'enforce' ); ?> <?php echo '' === $irembopay['webhook_secret'] ? 'disabled' : ''; ?>><?php esc_html_e( 'Enforce: refuse a notice with a wrong, missing or old signature', 'tangnest-robotics' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Choose Enforce only after the log shows real notices as valid. It needs a saved webhook secret.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Sandbox (used only in test mode)', 'tangnest-robotics' ); ?></h3>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-sandbox-address"><?php esc_html_e( 'Sandbox address', 'tangnest-robotics' ); ?></label></th>
						<td><input type="url" id="tr-sandbox-address" name="irembopay_sandbox_address" class="regular-text" value="<?php echo esc_attr( $irembopay['sandbox_address'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-sandbox-proxy"><?php esc_html_e( 'Sandbox proxy address', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="url" id="tr-sandbox-proxy" name="irembopay_sandbox_proxy_address" class="regular-text" value="<?php echo esc_attr( $irembopay['sandbox_proxy_address'] ); ?>">
							<p class="description"><?php esc_html_e( 'Only if this server cannot reach the sandbox by itself. When filled, it is used instead of the sandbox address.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-sandbox-secret"><?php esc_html_e( 'Sandbox secret key', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="password" id="tr-sandbox-secret" name="irembopay_sandbox_secret_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( TR_IremboPay_Settings::masked( 'sandbox_secret_key' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Leave blank to keep the current key. A live key is refused here.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-sandbox-public"><?php esc_html_e( 'Sandbox public key', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="text" id="tr-sandbox-public" name="irembopay_sandbox_public_key" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( TR_IremboPay_Settings::masked( 'sandbox_public_key' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Leave blank to keep the current key.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-sandbox-account"><?php esc_html_e( 'Sandbox payment account', 'tangnest-robotics' ); ?></label></th>
						<td><input type="text" id="tr-sandbox-account" name="irembopay_sandbox_payment_account" class="regular-text" value="<?php echo esc_attr( $irembopay['sandbox_payment_account'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-sandbox-product"><?php esc_html_e( 'Sandbox product code', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="text" id="tr-sandbox-product" name="irembopay_sandbox_product_code" class="regular-text" placeholder="PI-XXXXXXXX" value="<?php echo esc_attr( $irembopay['sandbox_product_code'] ); ?>">
							<p class="description"><?php esc_html_e( 'Used for every package in test mode.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save IremboPay Settings', 'tangnest-robotics' ) ); ?>
			</form>
		</section>
		<?php
	}

	private static function render_camp(): void {
		$camp_settings = TR_Camp_Registration::settings();
		?>
		<section class="tr-box">
			<h2><?php esc_html_e( 'Camp registration', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::CAMP_NONCE, 'tr_camp_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr class="tr-wide">
						<th><?php esc_html_e( 'Enable camp registration', 'tangnest-robotics' ); ?></th>
						<td>
							<label>
								<?php /* v0.12.3: an unticked box sends nothing, so send an explicit 0 first; the ticked box's 1 follows it and wins. */ ?>
								<input type="hidden" name="camp_registration_enabled" value="0">
								<input type="checkbox" name="camp_registration_enabled" value="1" <?php checked( $camp_settings['enabled'] ); ?>>
								<?php esc_html_e( 'Let parents register themselves for a holiday camp from the public form', 'tangnest-robotics' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default. This form creates real user accounts for anyone who submits it. While off, the [tangnest_camp_registration] shortcode shows nothing and submissions are refused — no page edit needed.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-camp-page"><?php esc_html_e( 'Registration page', 'tangnest-robotics' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages( [
								'name'              => 'camp_registration_page_id',
								'id'                => 'tr-camp-page',
								'selected'          => $camp_settings['page_id'],
								'show_option_none'  => __( '— Select page —', 'tangnest-robotics' ),
								'option_none_value' => 0,
								'post_status'       => 'publish',
							] );
							?>
							<p class="description"><?php esc_html_e( 'The page containing the [tangnest_camp_registration] shortcode.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-camp-notify"><?php esc_html_e( 'Notify on registration', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="email" id="tr-camp-notify" name="camp_notify_email" class="regular-text" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" value="<?php echo esc_attr( $camp_settings['notify_email'] ); ?>">
							<p class="description"><?php esc_html_e( 'Who is emailed about each new registration. Leave blank to use the site admin email.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Camp Settings', 'tangnest-robotics' ) ); ?>
			</form>
		</section>
		<?php
	}

	private static function render_registration(): void {
		$online_settings = TR_Online::settings();
		?>
		<section class="tr-box">
			<h2><?php esc_html_e( 'Online course registration', 'tangnest-robotics' ); ?></h2>
			<?php if ( isset( $_GET['online_updated'] ) ) : ?>
				<div class="notice notice-success inline"><p><?php echo esc_html( $online_settings['enabled'] ? __( 'Online registration settings saved — registration is ON.', 'tangnest-robotics' ) : __( 'Online registration settings saved — registration is OFF.', 'tangnest-robotics' ) ); ?></p></div>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( self::ONLINE_NONCE, 'tr_online_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr class="tr-wide">
						<th><?php esc_html_e( 'Enable online registration', 'tangnest-robotics' ); ?></th>
						<td>
							<label>
								<input type="hidden" name="online_registration_enabled" value="0">
								<input type="checkbox" name="online_registration_enabled" value="1" <?php checked( $online_settings['enabled'] ); ?>>
								<?php esc_html_e( 'Let parents register their children for an online course from the public form', 'tangnest-robotics' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default. This form creates real user accounts — a parent and up to four children — for anyone who submits it. While off, the [tangnest_course_registration] shortcode shows nothing and submissions are refused.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-online-page"><?php esc_html_e( 'Registration page', 'tangnest-robotics' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages( [
								'name'              => 'online_registration_page_id',
								'id'                => 'tr-online-page',
								'selected'          => $online_settings['page_id'],
								'show_option_none'  => __( '— Select page —', 'tangnest-robotics' ),
								'option_none_value' => 0,
								'post_status'       => 'publish',
							] );
							?>
							<p class="description"><?php esc_html_e( 'The page containing the [tangnest_course_registration] shortcode.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-online-notify"><?php esc_html_e( 'Notify on registration', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="email" id="tr-online-notify" name="online_notify_email" class="regular-text" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" value="<?php echo esc_attr( $online_settings['notify_email'] ); ?>">
							<p class="description"><?php esc_html_e( 'Who is emailed about each new registration. Leave blank to use the site admin email.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr class="tr-wide">
						<th><label for="tr-online-consent"><?php esc_html_e( 'Parental consent wording', 'tangnest-robotics' ); ?></label></th>
						<td>
							<textarea id="tr-online-consent" name="online_consent_text" rows="4" class="large-text"><?php echo esc_textarea( $online_settings['consent_text'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown beside the consent tickbox on the form. Have the final wording confirmed by whoever advises Tangnest on data protection (children\'s data). Clear the box to go back to the default text.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr class="tr-wide">
						<th><label for="tr-online-grace"><?php esc_html_e( 'Free trials', 'tangnest-robotics' ); ?></label></th>
						<td>
							<p><label for="tr-online-grace"><?php esc_html_e( 'Grace days after the trial ends', 'tangnest-robotics' ); ?></label>
							<input type="number" id="tr-online-grace" name="online_trial_grace_days" min="0" max="30" class="small-text" value="<?php echo esc_attr( $online_settings['trial_grace_days'] ); ?>"></p>
							<p><label for="tr-online-remind"><?php esc_html_e( 'First reminder, days before the trial ends (0 = last-day reminder only)', 'tangnest-robotics' ); ?></label>
							<input type="number" id="tr-online-remind" name="online_trial_reminder_days" min="0" max="30" class="small-text" value="<?php echo esc_attr( $online_settings['trial_reminder_days'] ); ?>"></p>
							<p><label for="tr-online-maxtrials"><?php esc_html_e( 'Most trials running at once (0 = no limit)', 'tangnest-robotics' ); ?></label>
							<input type="number" id="tr-online-maxtrials" name="online_max_active_trials" min="0" class="small-text" value="<?php echo esc_attr( $online_settings['max_active_trials'] ); ?>"></p>
							<p class="description"><?php esc_html_e( 'The trial length itself is set per package. Every child gets one free trial, when they are enrolled for the first time; you can extend it, switch it off or give one on the family screen. The limit counts families: a new family that registers when it is reached is pay-first. There is no email or SMS check on this form, so the limit is what stops fake registrations filling the course.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr class="tr-wide">
						<th><label for="tr-online-trial-terms"><?php esc_html_e( 'Trial terms wording', 'tangnest-robotics' ); ?></label></th>
						<td>
							<textarea id="tr-online-trial-terms" name="online_trial_terms_text" rows="3" class="large-text"><?php echo esc_textarea( $online_settings['trial_terms_text'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Beside the separate required tickbox shown for a package with a trial. {days} and {date} are filled in. Have the final wording confirmed by your adviser. Clear the box to go back to the default.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Online Settings', 'tangnest-robotics' ) ); ?>
			</form>
		</section>
		<?php
	}

	/** Two things that are not settings of this screen: they are shown here so that staff can see how they stand. */
	private static function render_access(): void {
		$base = home_url( '/' . TR_Parent_Dashboard::short_link_base() . '/' );
		?>
		<section class="tr-box">
			<h2><?php esc_html_e( 'Short access links', 'tangnest-robotics' ); ?></h2>
			<p><?php esc_html_e( 'The access links that parents get begin with this address:', 'tangnest-robotics' ); ?> <code><?php echo esc_html( $base ); ?></code></p>
			<p class="description"><?php echo esc_html( 'go' === TR_Parent_Dashboard::short_link_base()
				? __( 'The plugin uses "/go/" because another rule on this site already has "/p/". Nothing to do.', 'tangnest-robotics' )
				: __( 'The plugin chose it by itself. Nothing to do.', 'tangnest-robotics' ) ); ?></p>
			<?php if ( '' === TR_Parent_Dashboard::get_url() ) : ?>
				<p><strong><?php esc_html_e( 'The links do not work yet: no parent dashboard page is chosen.', 'tangnest-robotics' ); ?></strong> <a href="<?php echo esc_url( self::tab_url( 'general' ) ); ?>"><?php esc_html_e( 'Choose it on the General tab', 'tangnest-robotics' ); ?></a></p>
			<?php endif; ?>
		</section>

		<section class="tr-box">
			<h2><?php esc_html_e( 'Children\'s passwords', 'tangnest-robotics' ); ?></h2>
			<?php if ( TR_Child_Passwords::is_ready() ) : ?>
				<p><?php esc_html_e( 'The key in wp-config.php is in order: parents can see their children\'s passwords on their dashboard. The key itself is never shown here.', 'tangnest-robotics' ); ?></p>
			<?php else : ?>
				<?php TR_Child_Passwords::render_settings_notice(); ?>
			<?php endif; ?>
		</section>
		<?php
	}
}
