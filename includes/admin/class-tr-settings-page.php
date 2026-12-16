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

	public static function maybe_handle_submit(): void {
		if ( isset( $_POST['tr_settings_nonce'] ) ) {
			self::handle_settings_save();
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
		}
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

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'online_updated' => 1 ], admin_url( 'admin.php' ) ) );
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

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'camp_updated' => 1 ], admin_url( 'admin.php' ) ) );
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

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'updated' => 1 ], admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function handle_generate_now(): void {
		check_admin_referer( self::GENERATE_NONCE, 'tr_generate_invoices_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		TR_Invoice_Generator::run();

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'generated' => 1 ], admin_url( 'admin.php' ) ) );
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

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'reminders_updated' => 1 ], admin_url( 'admin.php' ) ) );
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
		if ( '' !== $product_code && ! preg_match( '/^PC-[A-Za-z0-9]+$/', $product_code ) ) {
			set_transient( self::error_key(), [ __( 'Default product code must look like PC- followed by letters/numbers.', 'tangnest-robotics' ) ], MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
			exit;
		}

		$expiry_hours = isset( $_POST['irembopay_expiry_hours'] ) ? absint( $_POST['irembopay_expiry_hours'] ) : $existing['expiry_hours'];

		TR_IremboPay_Settings::save( [
			'enabled'                    => ! empty( $_POST['irembopay_enabled'] ),
			'secret_key'                 => '' !== $new_secret ? $new_secret : $existing['secret_key'],
			'public_key'                 => isset( $_POST['irembopay_public_key'] ) ? sanitize_text_field( wp_unslash( $_POST['irembopay_public_key'] ) ) : $existing['public_key'],
			'payment_account_identifier' => isset( $_POST['irembopay_account_identifier'] ) ? sanitize_text_field( wp_unslash( $_POST['irembopay_account_identifier'] ) ) : $existing['payment_account_identifier'],
			'default_product_code'       => $product_code,
			'expiry_hours'               => $expiry_hours > 0 ? $expiry_hours : 24,
			'webhook_secret'             => '' !== $new_webhook_secret ? $new_webhook_secret : $existing['webhook_secret'],
		] );

		wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'irembopay_updated' => 1 ], admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function error_key(): string {
		return 'tr_irembopay_errors_' . get_current_user_id();
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$current_page_id = (int) get_option( TR_Parent_Dashboard::OPTION_PAGE_ID, 0 );
		$enabled_stages   = TR_Reminder_Scheduler::enabled_stages();
		$irembopay        = TR_IremboPay_Settings::get();

		$irembopay_errors = get_transient( self::error_key() );
		if ( $irembopay_errors ) {
			delete_transient( self::error_key() );
		}
		?>
		<div class="wrap tr-admin-wrap">
			<h1><?php esc_html_e( 'Robotics Settings', 'tangnest-robotics' ); ?></h1>

			<?php if ( isset( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['generated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Invoice generation run complete. Check the Invoices screen and the plugin log for details.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( isset( $_GET['reminders_updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Reminder schedule saved.', 'tangnest-robotics' ); ?></p></div>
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
					<p><?php esc_html_e( 'Online payments are enabled, there is no default product code set, and at least one active program has no product code of its own. Parents on those programs will see "Could not start the payment" when they try to pay. Set a default below, or a code on each program.', 'tangnest-robotics' ); ?></p>
				</div>
			<?php endif; ?>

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

			<hr>

			<h2><?php esc_html_e( 'Payment Reminders', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::REMINDERS_NONCE, 'tr_reminders_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Automatic reminders', 'tangnest-robotics' ); ?></th>
						<td>
							<?php foreach ( TR_Reminder_Scheduler::STAGE_LABELS as $stage_key => $label ) : ?>
								<label style="display:block;margin-bottom:6px;">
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

			<hr>

			<h2><?php esc_html_e( 'IremboPay', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::IREMBOPAY_NONCE, 'tr_irembopay_nonce' ); ?>
				<table class="form-table" role="presentation">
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
							<input type="password" id="tr-irembopay-secret" name="irembopay_secret_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $irembopay['secret_key'] ? TR_IremboPay_Settings::masked_secret_key() : __( 'Not set', 'tangnest-robotics' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Never displayed again in full once saved. Leave blank to keep the current key.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-public"><?php esc_html_e( 'Public key', 'tangnest-robotics' ); ?></label></th>
						<td><input type="text" id="tr-irembopay-public" name="irembopay_public_key" class="regular-text" value="<?php echo esc_attr( $irembopay['public_key'] ); ?>"></td>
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
					<tr>
						<th><label for="tr-irembopay-webhook-url"><?php esc_html_e( 'Webhook URL', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="text" id="tr-irembopay-webhook-url" class="regular-text" readonly value="<?php echo esc_attr( TR_IremboPay_Settings::webhook_url() ); ?>" onclick="this.select();">
							<p class="description"><?php esc_html_e( 'Paste this into the IremboPay merchant dashboard.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-irembopay-webhook-secret"><?php esc_html_e( 'Webhook secret (optional)', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="password" id="tr-irembopay-webhook-secret" name="irembopay_webhook_secret" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $irembopay['webhook_secret'] ? TR_IremboPay_Settings::masked_webhook_secret() : __( 'Not set', 'tangnest-robotics' ) ); ?>">
							<p class="description"><?php esc_html_e( 'If set, incoming webhooks must carry a matching signature or they are rejected.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save IremboPay Settings', 'tangnest-robotics' ) ); ?>
			</form>

			<hr>

			<?php $camp_settings = TR_Camp_Registration::settings(); ?>
			<h2><?php esc_html_e( 'Camp registration', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::CAMP_NONCE, 'tr_camp_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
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

			<hr>

			<?php $online_settings = TR_Online::settings(); ?>
			<h2><?php esc_html_e( 'Online course registration', 'tangnest-robotics' ); ?></h2>
			<?php if ( isset( $_GET['online_updated'] ) ) : ?>
				<div class="notice notice-success inline"><p><?php echo esc_html( $online_settings['enabled'] ? __( 'Online registration settings saved — registration is ON.', 'tangnest-robotics' ) : __( 'Online registration settings saved — registration is OFF.', 'tangnest-robotics' ) ); ?></p></div>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( self::ONLINE_NONCE, 'tr_online_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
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
					<tr>
						<th><label for="tr-online-consent"><?php esc_html_e( 'Parental consent wording', 'tangnest-robotics' ); ?></label></th>
						<td>
							<textarea id="tr-online-consent" name="online_consent_text" rows="4" class="large-text"><?php echo esc_textarea( $online_settings['consent_text'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown beside the consent tickbox on the form. Have the final wording confirmed by whoever advises Tangnest on data protection (children\'s data). Clear the box to go back to the default text.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-online-grace"><?php esc_html_e( 'Free trials', 'tangnest-robotics' ); ?></label></th>
						<td>
							<p><label for="tr-online-grace"><?php esc_html_e( 'Grace days after the trial ends', 'tangnest-robotics' ); ?></label>
							<input type="number" id="tr-online-grace" name="online_trial_grace_days" min="0" max="30" class="small-text" value="<?php echo esc_attr( $online_settings['trial_grace_days'] ); ?>"></p>
							<p><label for="tr-online-remind"><?php esc_html_e( 'First reminder, days before the trial ends (0 = last-day reminder only)', 'tangnest-robotics' ); ?></label>
							<input type="number" id="tr-online-remind" name="online_trial_reminder_days" min="0" max="30" class="small-text" value="<?php echo esc_attr( $online_settings['trial_reminder_days'] ); ?>"></p>
							<p><label for="tr-online-maxtrials"><?php esc_html_e( 'Most trials running at once (0 = no limit)', 'tangnest-robotics' ); ?></label>
							<input type="number" id="tr-online-maxtrials" name="online_max_active_trials" min="0" class="small-text" value="<?php echo esc_attr( $online_settings['max_active_trials'] ); ?>"></p>
							<p class="description"><?php esc_html_e( 'The trial length itself is set per package. One trial per parent phone number; a repeat registration, or one made when the limit is reached, simply registers as pay-first. There is no email or SMS check on this form, so the limit is what stops fake registrations filling the course.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-online-trial-terms"><?php esc_html_e( 'Trial terms wording', 'tangnest-robotics' ); ?></label></th>
						<td>
							<textarea id="tr-online-trial-terms" name="online_trial_terms_text" rows="3" class="large-text"><?php echo esc_textarea( $online_settings['trial_terms_text'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Beside the separate required tickbox shown for a package with a trial. {days} and {date} are filled in. Have the final wording confirmed by your adviser. Clear the box to go back to the default.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Online Settings', 'tangnest-robotics' ) ); ?>
			</form>

			<hr>

			<h2><?php esc_html_e( 'Invoices', 'tangnest-robotics' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::GENERATE_NONCE, 'tr_generate_invoices_nonce' ); ?>
				<p><?php esc_html_e( 'Runs the same daily job that checks every active family\'s billing day and creates any invoices that are due today. Safe to run more than once — an invoice already created for the current period is never duplicated.', 'tangnest-robotics' ); ?></p>
				<?php submit_button( __( 'Generate Invoices Now', 'tangnest-robotics' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}
}
