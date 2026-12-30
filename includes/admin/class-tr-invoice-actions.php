<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Every invoice row action, the two small forms (record payment / waive),
 * and the bulk actions (mark overdue / export CSV) for the Invoices screen.
 */
class TR_Invoice_Actions {
	const PAYMENT_METHODS = [ 'cash', 'bank', 'mobile_money' ];

	public static function maybe_handle_submit(): void {
		if ( isset( $_POST['tr_invoice_payment_nonce'] ) ) {
			self::handle_record_payment_submit();
			return;
		}

		if ( isset( $_POST['tr_invoice_waive_nonce'] ) ) {
			self::handle_waive_submit();
			return;
		}

		if ( isset( $_POST['tr_invoice_create_nonce'] ) ) {
			self::handle_create_invoice_submit();
			return;
		}

		if ( isset( $_POST['tr_invoice_edit_amount_nonce'] ) ) {
			self::handle_edit_amount_submit();
		}
	}

	/**
	 * A deliberate manual override (v0.10.0 Task 6) — a part-month credit
	 * or a goodwill adjustment the normal recalculation rules have no path
	 * for. Refused server-side on anything but a pending/overdue invoice,
	 * regardless of what the row action link was rendered for, same as
	 * every other status-gated action on this screen.
	 */
	private static function handle_edit_amount_submit(): void {
		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( $_POST['invoice_id'] ) : 0;

		check_admin_referer( 'tr_invoice_edit_amount_' . $invoice_id, 'tr_invoice_edit_amount_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES ) );
			exit;
		}

		if ( ! in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ) {
			set_transient( self::error_key(), [ __( 'Only a pending or overdue invoice\'s amount can be edited.', 'tangnest-robotics' ) ], MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES ) );
			exit;
		}

		$errors = [];

		$new_amount = isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : -1;
		if ( $new_amount <= 0 ) {
			$errors[] = __( 'Amount must be greater than zero.', 'tangnest-robotics' );
		}

		$reason = isset( $_POST['amount_edit_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['amount_edit_reason'] ) ) : '';
		if ( '' === trim( $reason ) ) {
			$errors[] = __( 'A reason is required to edit an invoice amount.', 'tangnest-robotics' );
		}

		if ( ! empty( $errors ) ) {
			set_transient( self::error_key(), $errors, MINUTE_IN_SECONDS );
			wp_safe_redirect( self::form_url( 'edit_amount', $invoice_id ) );
			exit;
		}

		$old_amount = (float) $invoice->amount;

		TR_Invoices::edit_amount( $invoice_id, $new_amount, $reason );

		$admin = wp_get_current_user();

		TR_Logger::info( 'Invoice amount edited', [
			'invoice_id' => $invoice_id,
			'family_id'  => $invoice->family_id,
			'old_amount' => $old_amount,
			'new_amount' => $new_amount,
			'reason'     => $reason,
			'edited_by'  => $admin->user_login,
		] );

		TR_Family_Events::record(
			(int) $invoice->family_id,
			'invoice_amount_edited',
			sprintf(
				/* translators: 1: invoice ID, 2: old amount, 3: new amount, 4: reason */
				__( 'Invoice #%1$d amount edited from %2$s to %3$s RWF (%4$s)', 'tangnest-robotics' ),
				$invoice_id,
				number_format( $old_amount, 0 ),
				number_format( $new_amount, 0 ),
				$reason
			),
			number_format( $old_amount, 2, '.', '' ),
			number_format( $new_amount, 2, '.', '' ),
			$admin->ID
		);

		self::redirect_with_notice( 'amount_edited' );
	}

	/**
	 * The one place invoices can be created for a period other than
	 * today — deliberate, admin-initiated backdating or a one-off charge,
	 * never something the daily generator does on its own.
	 */
	private static function handle_create_invoice_submit(): void {
		$family_id = isset( $_POST['family_id'] ) ? absint( $_POST['family_id'] ) : 0;

		check_admin_referer( 'tr_invoice_create_' . $family_id, 'tr_invoice_create_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$family = TR_Families::get( $family_id );
		if ( null === $family ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_FAMILIES ) );
			exit;
		}

		$errors = [];

		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			$errors[] = __( 'Period must be in YYYY-MM format.', 'tangnest-robotics' );
		}

		// Mirrors the form's own JS default (first/last day of the chosen
		// period month) in case the field arrived blank — JS disabled, or a
		// tampered submission.
		$period_start = isset( $_POST['period_start'] ) ? sanitize_text_field( wp_unslash( $_POST['period_start'] ) ) : '';
		$period_end   = isset( $_POST['period_end'] ) ? sanitize_text_field( wp_unslash( $_POST['period_end'] ) ) : '';

		if ( preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			$period_month_timestamp = strtotime( $period . '-01' );
			if ( '' === $period_start && false !== $period_month_timestamp ) {
				$period_start = gmdate( 'Y-m-01', $period_month_timestamp );
			}
			if ( '' === $period_end && false !== $period_month_timestamp ) {
				$period_end = gmdate( 'Y-m-t', $period_month_timestamp );
			}
		}

		$period_start_dt = DateTime::createFromFormat( 'Y-m-d', $period_start );
		if ( ! $period_start_dt || $period_start_dt->format( 'Y-m-d' ) !== $period_start ) {
			$errors[] = __( 'Period start is not a valid date.', 'tangnest-robotics' );
			$period_start_dt = null;
		}

		$period_end_dt = DateTime::createFromFormat( 'Y-m-d', $period_end );
		if ( ! $period_end_dt || $period_end_dt->format( 'Y-m-d' ) !== $period_end ) {
			$errors[] = __( 'Period end is not a valid date.', 'tangnest-robotics' );
			$period_end_dt = null;
		}

		if ( $period_start_dt && $period_end_dt && $period_start_dt > $period_end_dt ) {
			$errors[] = __( 'Period start must be on or before period end.', 'tangnest-robotics' );
		}

		$amount = isset( $_POST['amount'] ) ? (float) wp_unslash( $_POST['amount'] ) : -1;
		if ( $amount <= 0 ) {
			$errors[] = __( 'Amount must be greater than zero.', 'tangnest-robotics' );
		}

		$due_date = isset( $_POST['due_date'] ) ? sanitize_text_field( wp_unslash( $_POST['due_date'] ) ) : '';
		$dt       = DateTime::createFromFormat( 'Y-m-d', $due_date );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $due_date ) {
			$errors[] = __( 'Due date is not a valid date.', 'tangnest-robotics' );
		}

		if ( ! empty( $errors ) ) {
			set_transient( self::error_key(), $errors, MINUTE_IN_SECONDS );
			wp_safe_redirect( self::family_form_url( $family_id ) );
			exit;
		}

		// v0.11.0: period is a derived display label, taken from the month
		// period_end falls in — never the raw month field above, which only
		// ever seeds the date defaults via this form's own JS. This is what
		// keeps a backdated invoice's label consistent with the daily
		// generator's and `wp tangnest backfill-cycle`'s convention.
		$period = $period_end_dt->format( 'Y-m' );

		// An admin may deliberately bill a span that crosses a month
		// boundary — this never blocks the save, it only changes which
		// success notice is shown afterward.
		$dates_outside_period_month = 0 !== strpos( $period_start, $period );

		$invoice_id = TR_Invoices::insert( [
			'family_id'        => $family_id,
			'period'           => $period,
			'period_start'     => $period_start,
			'period_end'       => $period_end,
			'amount'           => $amount,
			'currency'         => $family->currency ?: 'RWF',
			'status'           => 'pending',
			'due_date'         => $due_date,
			'issued_at'        => current_time( 'mysql' ),
			'student_snapshot' => TR_Invoice_Generator::build_student_snapshot( $family ),
		] );

		if ( $invoice_id <= 0 ) {
			wp_safe_redirect( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'tr_notice' => 'invoice_create_failed' ], admin_url( 'admin.php' ) ) );
			exit;
		}

		TR_Logger::info( 'Invoice created manually', [
			'family_id'    => $family_id,
			'invoice_id'   => $invoice_id,
			'period'       => $period,
			'period_start' => $period_start,
			'period_end'   => $period_end,
		] );

		TR_Family_Events::record(
			$family_id,
			'invoice_created',
			sprintf(
				/* translators: 1: billing period, 2: amount */
				__( 'Invoice created manually for %1$s (%2$s RWF)', 'tangnest-robotics' ),
				$period,
				number_format( $amount, 0 )
			),
			null,
			(string) $invoice_id,
			get_current_user_id()
		);

		// Every invoice-creation path emails the parent — no opt-in, no
		// toggle. The other two paths (cron, Generate Invoices Now) both
		// run through TR_Invoice_Generator::run(), which already sends
		// this; this row action is the one path that inserts directly.
		TR_Notifications::send_invoice_issued_email( $family_id, $invoice_id );

		$notice = $dates_outside_period_month ? 'invoice_created_date_warning' : 'invoice_created';
		wp_safe_redirect( add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'tr_notice' => $notice ], admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function family_form_url( int $family_id ): string {
		return add_query_arg(
			[ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'create_invoice', 'id' => $family_id ],
			admin_url( 'admin.php' )
		);
	}

	public static function render_create_invoice_form( int $family_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$family = TR_Families::get( $family_id );
		if ( null === $family ) {
			wp_die( esc_html__( 'Family not found.', 'tangnest-robotics' ) );
		}

		$user = get_userdata( (int) $family->parent_user_id );

		$errors = get_transient( self::error_key() );
		if ( $errors ) {
			delete_transient( self::error_key() );
		}
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'title' => __( 'Create Invoice', 'tangnest-robotics' ), 'here' => __( 'Create Invoice', 'tangnest-robotics' ) ] ); ?>

			<?php if ( ! empty( $errors ) ) : ?>
				<div class="notice notice-error"><ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<p><?php echo esc_html( $user ? $user->display_name : __( '(no user)', 'tangnest-robotics' ) ); ?></p>
			<p class="description"><?php esc_html_e( 'For backdating a missed period, or a one-off charge. The daily job only ever bills today — use this for anything else.', 'tangnest-robotics' ); ?></p>

			<form method="post">
				<?php wp_nonce_field( 'tr_invoice_create_' . $family_id, 'tr_invoice_create_nonce' ); ?>
				<input type="hidden" name="family_id" value="<?php echo esc_attr( $family_id ); ?>">
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-period"><?php esc_html_e( 'Period', 'tangnest-robotics' ); ?></label></th>
						<td><input type="month" id="tr-period" name="period" required value="<?php echo esc_attr( current_time( 'Y-m' ) ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-period-start"><?php esc_html_e( 'Period start', 'tangnest-robotics' ); ?></label></th>
						<td><input type="date" id="tr-period-start" name="period_start" required value="<?php echo esc_attr( current_time( 'Y-m-01' ) ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-period-end"><?php esc_html_e( 'Period end', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="date" id="tr-period-end" name="period_end" required value="<?php echo esc_attr( current_time( 'Y-m-t' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Both normally fall inside the period month above, but you can cross a month boundary if you need to.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-amount"><?php esc_html_e( 'Amount (RWF)', 'tangnest-robotics' ); ?></label></th>
						<td><input type="number" id="tr-amount" name="amount" step="0.01" min="0.01" required value="<?php echo esc_attr( $family->monthly_amount ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-due-date"><?php esc_html_e( 'Due date', 'tangnest-robotics' ); ?></label></th>
						<td><input type="date" id="tr-due-date" name="due_date" required value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Create Invoice', 'tangnest-robotics' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_FAMILIES ) ); ?>"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></a>
			</form>
			<script>
			(function() {
				var periodInput = document.getElementById( 'tr-period' );
				var startInput  = document.getElementById( 'tr-period-start' );
				var endInput    = document.getElementById( 'tr-period-end' );

				function pad( n ) { return n < 10 ? '0' + n : '' + n; }

				function defaultsFor( period ) {
					var parts = period.split( '-' );
					var year  = parseInt( parts[0], 10 );
					var month = parseInt( parts[1], 10 );
					if ( ! year || ! month ) { return null; }
					var lastDay = new Date( year, month, 0 ).getDate();
					return { start: period + '-01', end: period + '-' + pad( lastDay ) };
				}

				var lastDefaults = defaultsFor( periodInput.value ) || { start: '', end: '' };

				periodInput.addEventListener( 'change', function() {
					var next = defaultsFor( periodInput.value );
					if ( ! next ) { return; }
					if ( '' === startInput.value || startInput.value === lastDefaults.start ) {
						startInput.value = next.start;
					}
					if ( '' === endInput.value || endInput.value === lastDefaults.end ) {
						endInput.value = next.end;
					}
					lastDefaults = next;
				} );
			})();
			</script>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	private static function handle_record_payment_submit(): void {
		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( $_POST['invoice_id'] ) : 0;

		check_admin_referer( 'tr_invoice_payment_' . $invoice_id, 'tr_invoice_payment_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES ) );
			exit;
		}

		$errors = [];

		$method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		if ( ! in_array( $method, self::PAYMENT_METHODS, true ) ) {
			$errors[] = __( 'Please choose a payment method.', 'tangnest-robotics' );
		}

		$reference = isset( $_POST['payment_reference'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_reference'] ) ) : '';

		$paid_at       = current_time( 'mysql' );
		$paid_at_input = isset( $_POST['paid_at'] ) ? sanitize_text_field( wp_unslash( $_POST['paid_at'] ) ) : '';
		if ( '' !== $paid_at_input ) {
			$dt = DateTime::createFromFormat( 'Y-m-d', $paid_at_input );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $paid_at_input ) {
				$errors[] = __( 'Date paid is not a valid date.', 'tangnest-robotics' );
			} else {
				$paid_at = $paid_at_input . ' ' . current_time( 'H:i:s' );
			}
		}

		if ( ! empty( $errors ) ) {
			set_transient( self::error_key(), $errors, MINUTE_IN_SECONDS );
			wp_safe_redirect( self::form_url( 'record_payment', $invoice_id ) );
			exit;
		}

		// $changed is what stops a double-submitted form, or an IremboPay
		// notice arriving at the same moment, from incrementing months_paid
		// a second time: it is true only for the one request that really
		// moved the invoice to paid (v0.14.3).
		TR_Invoices::mark_paid( $invoice_id, [
			'payment_method'    => $method,
			'payment_reference' => $reference,
			'paid_at'           => $paid_at,
			'recorded_by'       => get_current_user_id(),
		], $changed );

		if ( $changed ) {
			// Exactly once per family per payment (v0.8.0) — every child on
			// a package finishes together, so there is one figure to
			// advance, not one per enrollment.
			TR_Families::increment_months_paid( (int) $invoice->family_id );

			TR_Family_Events::record(
				(int) $invoice->family_id,
				'invoice_paid',
				sprintf(
					/* translators: 1: invoice ID, 2: payment method */
					__( 'Invoice #%1$d paid (%2$s)', 'tangnest-robotics' ),
					$invoice_id,
					ucfirst( str_replace( '_', ' ', $method ) )
				),
				null,
				(string) $invoice_id,
				get_current_user_id()
			);
		}

		self::redirect_with_notice( 'payment_recorded' );
	}

	private static function handle_waive_submit(): void {
		$invoice_id = isset( $_POST['invoice_id'] ) ? absint( $_POST['invoice_id'] ) : 0;

		check_admin_referer( 'tr_invoice_waive_' . $invoice_id, 'tr_invoice_waive_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$reason = isset( $_POST['waive_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['waive_reason'] ) ) : '';

		if ( '' === trim( $reason ) ) {
			set_transient( self::error_key(), [ __( 'A reason is required to waive an invoice.', 'tangnest-robotics' ) ], MINUTE_IN_SECONDS );
			wp_safe_redirect( self::form_url( 'waive', $invoice_id ) );
			exit;
		}

		TR_Invoices::set_status( $invoice_id, 'waived', $reason );

		self::redirect_with_notice( 'invoice_waived' );
	}

	/**
	 * Cancel, and both "send reminder" channels — none of these need a
	 * form, so they're plain nonce-protected GET links handled here.
	 */
	public static function maybe_handle_row_actions(): void {
		if ( ! isset( $_GET['tr_row_action'], $_GET['id'], $_GET['page'] ) ) {
			return;
		}

		if ( TR_Admin_Menu::PAGE_INVOICES !== $_GET['page'] ) {
			return;
		}

		$row_action    = sanitize_key( wp_unslash( $_GET['tr_row_action'] ) );
		$invoice_id    = absint( $_GET['id'] );
		$valid_actions = [ 'cancel', 'send_reminder_email', 'send_reminder_whatsapp', 'delete', 'check_irembopay' ];

		if ( ! in_array( $row_action, $valid_actions, true ) || $invoice_id <= 0 ) {
			return;
		}

		check_admin_referer( 'tr_invoice_row_action_' . $invoice_id );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );

		if ( 'cancel' === $row_action ) {
			if ( null !== $invoice ) {
				TR_Invoices::set_status( $invoice_id, 'cancelled' );
			}
			self::redirect_with_notice( 'invoice_cancelled' );
		}

		if ( 'check_irembopay' === $row_action ) {
			self::redirect_with_notice( TR_Payment::check_with_irembopay( $invoice_id ) );
		}

		// v0.18.1: an online family's reminders go in the family history, and never out for an invoice that was settled meanwhile.
		$family    = null !== $invoice ? TR_Families::get( (int) $invoice->family_id ) : null;
		$is_online = null !== $family && TR_Families::is_online( $family );
		if ( $is_online && ! in_array( $invoice->status, [ 'pending', 'overdue' ], true ) && 0 === strpos( $row_action, 'send_reminder_' ) ) {
			self::redirect_with_notice( 'reminder_not_needed' );
		}

		if ( 'send_reminder_email' === $row_action ) {
			$sent = null !== $invoice && TR_Notifications::send_reminder_email( $invoice_id );
			if ( $sent ) {
				// Manual send — never touches reminder_stages_sent, so this
				// can't suppress a later scheduled reminder for the same
				// invoice. See TR_Invoices::record_manual_reminder().
				TR_Invoices::record_manual_reminder( $invoice_id );
				if ( $is_online ) {
					/* translators: %d: invoice number */
					TR_Family_Events::record( (int) $family->id, 'payment_reminder', sprintf( __( 'Payment reminder sent by email (invoice #%d)', 'tangnest-robotics' ), $invoice_id ), null, null, get_current_user_id() );
				}
			}
			self::redirect_with_notice( $sent ? 'reminder_sent' : 'reminder_failed' );
		}

		if ( 'send_reminder_whatsapp' === $row_action ) {
			$whatsapp_url = null !== $invoice ? self::build_reminder_whatsapp_url( $invoice ) : '';
			if ( '' === $whatsapp_url ) {
				self::redirect_with_notice( 'whatsapp_reminder_failed' );
			}
			TR_Invoices::record_manual_reminder( $invoice_id );
			if ( $is_online ) {
				// The plugin only opens WhatsApp: staff press Send there.
				/* translators: %d: invoice number */
				TR_Family_Events::record( (int) $family->id, 'payment_reminder', sprintf( __( 'Payment reminder opened in WhatsApp (invoice #%d)', 'tangnest-robotics' ), $invoice_id ), null, null, get_current_user_id() );
			}
			// See TR_Admin_Menu::build_access_link_whatsapp_url() for why
			// this is a raw header() call, never wp_redirect()/esc_url().
			header( 'Location: ' . $whatsapp_url );
			exit;
		}

		if ( 'delete' === $row_action ) {
			// Re-checked here regardless of what the row action link was
			// rendered for — a tampered ID/status combination must never
			// delete a pending, overdue, paid or waived invoice.
			if ( null === $invoice || 'cancelled' !== $invoice->status ) {
				self::redirect_with_notice( 'invoice_delete_failed' );
			}

			self::log_and_delete_invoice( $invoice );

			self::redirect_with_notice( 'invoice_deleted' );
		}
	}

	private static function log_and_delete_invoice( object $invoice ): void {
		$admin = wp_get_current_user();

		TR_Logger::info( 'Invoice permanently deleted', [
			'invoice_id'   => $invoice->id,
			'family_id'    => $invoice->family_id,
			'period'       => $invoice->period,
			'amount'       => $invoice->amount,
			'deleted_by'   => $admin->ID,
			'deleted_by_user' => $admin->user_login,
		] );

		TR_Invoices::delete( (int) $invoice->id );
	}

	/**
	 * Reuses TR_Notifications::build_whatsapp_message_url() — the same
	 * phone-conversion and %0a-safe encoding the access-link WhatsApp send
	 * already relies on — with a reminder-specific message instead of an
	 * access link.
	 *
	 * Carries a message token (spec v0.7.0), not the primary device-bound
	 * access token — this is a routine, high-frequency automatic send, and
	 * using the primary slot would invalidate whatever link the admin's
	 * own "Send access link (WhatsApp)" action deliberately sent. That is
	 * the exact collision the message-token slot exists to remove.
	 */
	private static function build_reminder_whatsapp_url( object $invoice ): string {
		$family = TR_Families::get( (int) $invoice->family_id );
		if ( null === $family ) {
			return '';
		}

		$user = get_userdata( (int) $family->parent_user_id );
		if ( ! $user ) {
			return '';
		}

		$phone      = get_user_meta( (int) $family->parent_user_id, 'phone_number', true );
		$access_url = TR_Message_Tokens::get_or_generate_url( (int) $family->id );

		$lines = TR_Families::is_online( $family ) ? self::online_reminder_lines( $user, $invoice, $family, $access_url ) : [
			sprintf( __( 'Hello %s,', 'tangnest-robotics' ), $user->display_name ),
			TR_Notifications::reminder_due_line( $invoice->due_date ),
			sprintf(
				/* translators: 1: amount and currency, 2: billing period (with date range when known), 3: due date */
				__( '%1$s — period %2$s, due %3$s.', 'tangnest-robotics' ),
				number_format( (float) $invoice->amount, 2 ) . ' ' . $invoice->currency,
				TR_Invoices::period_label_with_range( $invoice ),
				date_i18n( get_option( 'date_format' ), strtotime( $invoice->due_date ) )
			),
		];

		if ( '' !== $access_url && ! TR_Families::is_online( $family ) ) {
			$lines[] = __( 'You can view your payment schedule here:', 'tangnest-robotics' );
			$lines[] = $access_url;
		}

		$url = TR_Notifications::build_whatsapp_message_url( $phone, $lines );

		if ( '' !== $url ) {
			TR_Logger::info( 'WhatsApp payment reminder sent', [ 'invoice_id' => $invoice->id, 'family_id' => $family->id ] );
		} else {
			TR_Logger::error( 'WhatsApp payment reminder not sent: invalid phone or no dashboard page configured', [ 'invoice_id' => $invoice->id, 'family_id' => $family->id ] );
		}

		return $url;
	}

	/**
	 * Short, for an online family (v0.18.1). The link is the payment page that
	 * TR_Payment::payment_page_url() opens, with the sign-in token of the
	 * reminder email in it: without one, a parent who never set a password
	 * would stop at the sign-in form.
	 */
	private static function online_reminder_lines( WP_User $user, object $invoice, object $family, string $access_url ): array {
		$lines = [
			/* translators: %s: parent's name */
			sprintf( __( 'Hello %s,', 'tangnest-robotics' ), $user->display_name ),
			TR_Notifications::reminder_due_line( $invoice->due_date ),
			/* translators: %s: amount and currency */
			sprintf( __( 'Amount: %s.', 'tangnest-robotics' ), number_format( (float) $invoice->amount, 0 ) . ' ' . $invoice->currency ),
		];
		$pay_url = '' !== $access_url && TR_Payment::parents_can_pay( $invoice ) ? TR_Notifications::pay_url_with_token( (int) $invoice->id, TR_Message_Tokens::get_or_generate( (int) $family->id ) ) : '';
		if ( '' !== $pay_url ) {
			return array_merge( $lines, [ __( 'Pay here:', 'tangnest-robotics' ), $pay_url ] );
		}

		return array_merge( $lines, '' !== $access_url ? [ __( 'Your parent page:', 'tangnest-robotics' ), $access_url ] : [] );
	}

	public static function maybe_handle_bulk_actions(): void {
		if ( ! isset( $_REQUEST['page'] ) || TR_Admin_Menu::PAGE_INVOICES !== $_REQUEST['page'] ) {
			return;
		}

		$action = '';
		if ( isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action'] ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
		} elseif ( isset( $_REQUEST['action2'] ) && '-1' !== $_REQUEST['action2'] ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['action2'] ) );
		}

		if ( ! in_array( $action, [ 'mark_overdue', 'export_csv', 'delete' ], true ) ) {
			return;
		}

		check_admin_referer( 'bulk-invoices' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$ids = isset( $_REQUEST['invoice_ids'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_REQUEST['invoice_ids'] ) ) ) : [];

		if ( empty( $ids ) ) {
			self::redirect_with_notice( 'no_invoices_selected' );
		}

		if ( 'mark_overdue' === $action ) {
			foreach ( $ids as $id ) {
				$invoice = TR_Invoices::get( $id );
				if ( $invoice && 'pending' === $invoice->status ) {
					TR_Invoices::set_status( $id, 'overdue' );
				}
			}
			self::redirect_with_notice( 'marked_overdue' );
		}

		if ( 'export_csv' === $action ) {
			self::export_csv( $ids );
		}

		if ( 'delete' === $action ) {
			self::bulk_delete( $ids );
		}
	}

	/**
	 * Any selected invoice that isn't cancelled is silently skipped rather
	 * than aborting the whole batch — a paid or pending invoice must never
	 * be deletable no matter what else was checked alongside it.
	 */
	private static function bulk_delete( array $ids ): void {
		$deleted = 0;
		$skipped = 0;

		foreach ( $ids as $id ) {
			$invoice = TR_Invoices::get( $id );

			if ( null === $invoice || 'cancelled' !== $invoice->status ) {
				$skipped++;
				continue;
			}

			self::log_and_delete_invoice( $invoice );
			$deleted++;
		}

		wp_safe_redirect( add_query_arg( [
			'page'      => TR_Admin_Menu::PAGE_INVOICES,
			'tr_notice' => 'invoices_bulk_deleted',
			'deleted'   => $deleted,
			'skipped'   => $skipped,
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function export_csv( array $ids ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=tangnest-invoices-' . gmdate( 'Y-m-d' ) . '.csv' );

		$output = fopen( 'php://output', 'w' );
		fputcsv( $output, [ 'ID', 'Family', 'Period', 'Amount', 'Currency', 'Status', 'Due Date', 'Paid Date', 'Method', 'Reference' ] );

		foreach ( $ids as $id ) {
			$invoice = TR_Invoices::get( $id );
			if ( null === $invoice ) {
				continue;
			}

			$family = TR_Families::get( (int) $invoice->family_id );
			$user   = $family ? get_userdata( (int) $family->parent_user_id ) : null;

			fputcsv( $output, [
				$invoice->id,
				$user ? $user->display_name : '',
				$invoice->period,
				$invoice->amount,
				$invoice->currency,
				$invoice->status,
				$invoice->due_date,
				$invoice->paid_at,
				$invoice->payment_method,
				$invoice->payment_reference,
			] );
		}

		fclose( $output );
		exit;
	}

	private static function error_key(): string {
		return 'tr_invoice_form_errors_' . get_current_user_id();
	}

	private static function form_url( string $action, int $invoice_id ): string {
		return add_query_arg(
			[ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => $action, 'id' => $invoice_id ],
			admin_url( 'admin.php' )
		);
	}

	/**
	 * v0.12.0: the Camps screen reuses these handlers (record payment,
	 * reminders) and asks to come back to itself via tr_return=camps —
	 * the only value honoured, so this can never be turned into an open
	 * redirect.
	 */
	private static function redirect_with_notice( string $notice ): void {
		$pages  = [ 'camps' => TR_Camps::PAGE, 'online' => TR_Admin_Menu::PAGE_ONLINE, 'families' => TR_Admin_Menu::PAGE_FAMILIES ];
		$return = isset( $_REQUEST['tr_return'] ) && is_string( $_REQUEST['tr_return'] ) ? $_REQUEST['tr_return'] : '';

		wp_safe_redirect( add_query_arg( [
			'page'      => $pages[ $return ] ?? TR_Admin_Menu::PAGE_INVOICES,
			'tr_notice' => $notice,
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render_record_payment_form( int $invoice_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			wp_die( esc_html__( 'Invoice not found.', 'tangnest-robotics' ) );
		}

		$errors = get_transient( self::error_key() );
		if ( $errors ) {
			delete_transient( self::error_key() );
		}

		$family = TR_Families::get( (int) $invoice->family_id );
		$user   = $family ? get_userdata( (int) $family->parent_user_id ) : null;
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'title' => __( 'Record Payment', 'tangnest-robotics' ), 'here' => __( 'Record Payment', 'tangnest-robotics' ) ] ); ?>

			<?php if ( ! empty( $errors ) ) : ?>
				<div class="notice notice-error"><ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<p>
				<?php
				printf(
					/* translators: 1: parent name, 2: billing period, 3: amount */
					esc_html__( '%1$s — period %2$s — %3$s', 'tangnest-robotics' ),
					esc_html( $user ? $user->display_name : __( '(no user)', 'tangnest-robotics' ) ),
					esc_html( $invoice->period ),
					esc_html( number_format( (float) $invoice->amount, 2 ) . ' ' . $invoice->currency )
				);
				?>
			</p>

			<form method="post">
				<?php wp_nonce_field( 'tr_invoice_payment_' . $invoice_id, 'tr_invoice_payment_nonce' ); ?>
				<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice_id ); ?>">
				<?php if ( 'camps' === ( $_REQUEST['tr_return'] ?? '' ) ) : ?>
					<input type="hidden" name="tr_return" value="camps">
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-method"><?php esc_html_e( 'Method', 'tangnest-robotics' ); ?></label></th>
						<td>
							<select id="tr-method" name="payment_method" required>
								<option value=""><?php esc_html_e( '— Select —', 'tangnest-robotics' ); ?></option>
								<option value="cash"><?php esc_html_e( 'Cash', 'tangnest-robotics' ); ?></option>
								<option value="bank"><?php esc_html_e( 'Bank', 'tangnest-robotics' ); ?></option>
								<option value="mobile_money"><?php esc_html_e( 'Mobile Money', 'tangnest-robotics' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="tr-reference"><?php esc_html_e( 'Reference (optional)', 'tangnest-robotics' ); ?></label></th>
						<td><input type="text" id="tr-reference" name="payment_reference" class="regular-text" placeholder="<?php esc_attr_e( 'Receipt number, transaction ID…', 'tangnest-robotics' ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-paid-at"><?php esc_html_e( 'Date paid', 'tangnest-robotics' ); ?></label></th>
						<td><input type="date" id="tr-paid-at" name="paid_at" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Record Payment', 'tangnest-robotics' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES ) ); ?>"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></a>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	public static function render_waive_form( int $invoice_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			wp_die( esc_html__( 'Invoice not found.', 'tangnest-robotics' ) );
		}

		$errors = get_transient( self::error_key() );
		if ( $errors ) {
			delete_transient( self::error_key() );
		}

		$family = TR_Families::get( (int) $invoice->family_id );
		$user   = $family ? get_userdata( (int) $family->parent_user_id ) : null;
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'title' => __( 'Waive Invoice', 'tangnest-robotics' ), 'here' => __( 'Waive Invoice', 'tangnest-robotics' ) ] ); ?>

			<?php if ( ! empty( $errors ) ) : ?>
				<div class="notice notice-error"><ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<p>
				<?php
				printf(
					/* translators: 1: parent name, 2: billing period, 3: amount */
					esc_html__( '%1$s — period %2$s — %3$s', 'tangnest-robotics' ),
					esc_html( $user ? $user->display_name : __( '(no user)', 'tangnest-robotics' ) ),
					esc_html( $invoice->period ),
					esc_html( number_format( (float) $invoice->amount, 2 ) . ' ' . $invoice->currency )
				);
				?>
			</p>
			<p class="description"><?php esc_html_e( 'Waiving does not count as a payment — the child\'s progress will not advance.', 'tangnest-robotics' ); ?></p>

			<form method="post">
				<?php wp_nonce_field( 'tr_invoice_waive_' . $invoice_id, 'tr_invoice_waive_nonce' ); ?>
				<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice_id ); ?>">
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-waive-reason"><?php esc_html_e( 'Reason (required)', 'tangnest-robotics' ); ?></label></th>
						<td><textarea id="tr-waive-reason" name="waive_reason" rows="3" class="large-text" required></textarea></td>
					</tr>
				</table>
				<?php submit_button( __( 'Waive Invoice', 'tangnest-robotics' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES ) ); ?>"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></a>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	public static function render_edit_amount_form( int $invoice_id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			wp_die( esc_html__( 'Invoice not found.', 'tangnest-robotics' ) );
		}

		if ( ! in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ) {
			wp_die( esc_html__( 'Only a pending or overdue invoice\'s amount can be edited.', 'tangnest-robotics' ) );
		}

		$errors = get_transient( self::error_key() );
		if ( $errors ) {
			delete_transient( self::error_key() );
		}

		$family = TR_Families::get( (int) $invoice->family_id );
		$user   = $family ? get_userdata( (int) $family->parent_user_id ) : null;
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'title' => __( 'Edit Invoice Amount', 'tangnest-robotics' ), 'here' => __( 'Edit Invoice Amount', 'tangnest-robotics' ) ] ); ?>

			<?php if ( ! empty( $errors ) ) : ?>
				<div class="notice notice-error"><ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<p>
				<?php
				printf(
					/* translators: 1: parent name, 2: billing period, 3: current amount */
					esc_html__( '%1$s — period %2$s — currently %3$s', 'tangnest-robotics' ),
					esc_html( $user ? $user->display_name : __( '(no user)', 'tangnest-robotics' ) ),
					esc_html( $invoice->period ),
					esc_html( number_format( (float) $invoice->amount, 2 ) . ' ' . $invoice->currency )
				);
				?>
			</p>
			<p class="description"><?php esc_html_e( 'A deliberate manual override — a part-month credit or a goodwill adjustment, not a recalculation. Clears any existing IremboPay reference, so paying this invoice creates a fresh one at the new amount.', 'tangnest-robotics' ); ?></p>

			<form method="post">
				<?php wp_nonce_field( 'tr_invoice_edit_amount_' . $invoice_id, 'tr_invoice_edit_amount_nonce' ); ?>
				<input type="hidden" name="invoice_id" value="<?php echo esc_attr( $invoice_id ); ?>">
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-edit-amount"><?php esc_html_e( 'New amount (RWF)', 'tangnest-robotics' ); ?></label></th>
						<td><input type="number" id="tr-edit-amount" name="amount" step="0.01" min="0.01" required value="<?php echo esc_attr( $invoice->amount ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-edit-amount-reason"><?php esc_html_e( 'Reason (required)', 'tangnest-robotics' ); ?></label></th>
						<td><textarea id="tr-edit-amount-reason" name="amount_edit_reason" rows="3" class="large-text" required></textarea></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save New Amount', 'tangnest-robotics' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_INVOICES ) ); ?>"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></a>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}
}
