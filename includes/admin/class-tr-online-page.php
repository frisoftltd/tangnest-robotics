<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Robotics → Online (v0.13.0). Lists online-course families only
 * (TR_Online::get_rows() always names online_type()), shows their money as
 * its own four cards — kept apart from the programme's monthly figures and
 * from camp revenue — and hosts "Re-run enrollment" and Delete.
 *
 * Record payment / Waive reuse the existing Invoices-screen forms rather
 * than carrying a second copy.
 */
class TR_Online_Page {
	const PAGE = TR_Online::ADMIN_PAGE;

	/** POST: extend or end a family's free trial. Nonce, capability and the family type are all checked; both actions are logged by TR_Online_Trials. */
	private static function maybe_handle_trial_post(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['tr_online_trial_action'], $_POST['family_id'] ) ) {
			return;
		}

		$action    = sanitize_key( wp_unslash( $_POST['tr_online_trial_action'] ) );
		$family_id = absint( $_POST['family_id'] );
		if ( ! in_array( $action, [ 'extend', 'end' ], true ) || $family_id <= 0 ) {
			return;
		}

		check_admin_referer( 'tr_online_trial_' . $action . '_' . $family_id, 'tr_online_trial_nonce' );
		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$by     = 'admin:' . wp_get_current_user()->user_login;
		$result = 'extend' === $action
			? TR_Online_Trials::extend( $family_id, isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 0, $by )
			: TR_Online_Trials::end_now( $family_id, $by );

		self::redirect( [ 'tr_online_notice' => $result['ok'] ? 'trial_ok' : 'trial_failed', 'tr_online_msg' => rawurlencode( (string) $result['message'] ) ] );
	}

	public static function maybe_handle_actions(): void {
		self::maybe_handle_trial_post();

		if ( ! isset( $_GET['tr_row_action'], $_GET['id'], $_GET['page'] ) || self::PAGE !== $_GET['page'] ) {
			return;
		}

		$row_action = sanitize_key( wp_unslash( $_GET['tr_row_action'] ) );
		$id         = absint( $_GET['id'] );

		if ( ! in_array( $row_action, [ 'rerun', 'delete', 'check', 'match' ], true ) || $id <= 0 ) {
			return;
		}

		check_admin_referer( 'tr_online_row_action_' . $row_action . '_' . $id );

		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		if ( 'match' === $row_action ) {
			// v0.15.0: the upgrade check again. Safe at any time: it only adds what is missing.
			TR_DB::create_tables();
			$result = TR_DB::migrate_to_invoice_lines();
			self::redirect( [ 'tr_online_notice' => $result['ok'] ? 'match_ok' : 'match_failed' ] );
		}

		if ( 'check' === $row_action ) {
			// $id is an INVOICE id.
			self::redirect( [ 'tr_online_notice' => TR_Payment::check_with_irembopay( $id ) ] );
		}

		if ( 'rerun' === $row_action ) {
			// $id is an INVOICE id. enroll_for_invoice() itself refuses anything not paid / not online.
			$result = TR_Online::enroll_for_invoice( $id, 'admin' );
			self::redirect( [ 'tr_online_notice' => $result['ok'] ? 'rerun_ok' : 'rerun_failed', 'tr_online_msg' => rawurlencode( $result['message'] ) ] );
		}

		// delete — $id is a FAMILY id.
		$family = TR_Families::get( $id );
		if ( null === $family || ! TR_Families::is_online( $family ) ) {
			self::redirect( [ 'tr_online_notice' => 'not_found' ] );
		}
		if ( TR_Invoices::count( [ 'family_id' => $id, 'status' => 'paid' ] ) > 0 ) {
			self::redirect( [ 'tr_online_notice' => 'delete_has_paid' ] );
		}

		// The children's WordPress accounts go with an unpaid registration — otherwise they are orphans.
		// Only accounts this module made for THIS family, and never one with real capabilities.
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$deleted_users = 0;
		foreach ( TR_Students::get_list( [ 'family_id' => $id, 'per_page' => 50 ] ) as $student ) {
			$user_id = (int) ( $student->wp_user_id ?? 0 );
			if ( $user_id <= 0 || (int) get_user_meta( $user_id, TR_Online::META_CHILD_FAMILY, true ) !== $id || user_can( $user_id, 'edit_posts' ) ) {
				continue;
			}
			// The Tutor enrollment goes first (any status) — deleting the user alone does not reliably remove it.
			TR_Online::delete_child_enrollments( $family, $user_id );
			if ( wp_delete_user( $user_id ) ) {
				$deleted_users++;
			}
		}

		$parent      = get_userdata( (int) $family->parent_user_id );
		$child_count = TR_Families::delete_with_dependents( $id );

		TR_Logger::info( 'Online family permanently deleted', [
			'family_id'     => $id,
			'parent_name'   => $parent ? $parent->display_name : '(unknown)',
			'child_count'   => $child_count,
			'child_users'   => $deleted_users,
			'deleted_by'    => wp_get_current_user()->user_login,
		] );

		self::redirect( [ 'tr_online_notice' => 'deleted' ] );
	}

	private static function redirect( array $args ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => self::PAGE ], $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function row_action_url( string $action, int $id ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => self::PAGE, 'tr_row_action' => $action, 'id' => $id ], admin_url( 'admin.php' ) ),
			'tr_online_row_action_' . $action . '_' . $id
		);
	}

	public static function render(): void {
		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$rows   = TR_Online::get_rows();
		$totals = TR_Online::totals_for_rows( $rows );
		$notice = isset( $_GET['tr_online_notice'] ) ? sanitize_key( wp_unslash( $_GET['tr_online_notice'] ) ) : '';
		$msg    = isset( $_GET['tr_online_msg'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['tr_online_msg'] ) ) ) : '';

		$notices = TR_Payment::check_messages() + [
			'rerun_ok'       => [ 'success', __( 'Enrollment re-run:', 'tangnest-robotics' ) . ' ' . $msg ],
			'match_ok'       => [ 'success', __( 'The check has run again. The numbers are the same before and after.', 'tangnest-robotics' ) ],
			'match_failed'   => [ 'error', __( 'The check has run again and something still differs. See the numbers below and the plugin log.', 'tangnest-robotics' ) ],
			'trial_ok'       => [ 'success', $msg ],
			'trial_failed'   => [ 'error', $msg ],
			'rerun_failed'   => [ 'error', __( 'Enrollment could not be completed:', 'tangnest-robotics' ) . ' ' . $msg ],
			'deleted'        => [ 'success', __( 'Online family and its children\'s accounts permanently deleted.', 'tangnest-robotics' ) ],
			'delete_has_paid' => [ 'error', __( 'That family could not be deleted — it has a paid invoice, which is the financial record and must never be removed.', 'tangnest-robotics' ) ],
			'not_found'      => [ 'error', __( 'That online family could not be found.', 'tangnest-robotics' ) ],
		];
		?>
		<div class="wrap tr-admin-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Online', 'tangnest-robotics' ); ?></h1>
			<hr class="wp-header-end">

			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! TR_Online::tutor_available() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Tutor LMS is not active on this site. Registration still works, but paid children cannot be enrolled until it is (then use "Re-run enrollment").', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php foreach ( TR_Course_Gate::staff_notices() as $tr_words ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html( $tr_words ); ?></p></div>
			<?php endforeach; ?>

			<p class="description">
				<?php esc_html_e( 'Online-course revenue is reported here, separately from the programme\'s monthly figures on the Invoices screen and from camps. A package with no free trial enrolls the children in Tutor only when the invoice is paid; a package with a trial enrolls them at registration, and access is paused if the invoice is not paid in time.', 'tangnest-robotics' ); ?>
			</p>

			<div class="tr-invoice-summary">
				<div class="tr-invoice-summary__item">
					<span class="tr-invoice-summary__label"><?php esc_html_e( 'Invoiced', 'tangnest-robotics' ); ?></span>
					<span class="tr-invoice-summary__value"><?php echo esc_html( number_format( $totals['invoiced'], 0 ) ); ?> RWF</span>
				</div>
				<div class="tr-invoice-summary__item">
					<span class="tr-invoice-summary__label"><?php esc_html_e( 'Collected', 'tangnest-robotics' ); ?></span>
					<span class="tr-invoice-summary__value tr-invoice-summary__value--good"><?php echo esc_html( number_format( $totals['collected'], 0 ) ); ?> RWF</span>
				</div>
				<div class="tr-invoice-summary__item">
					<span class="tr-invoice-summary__label"><?php esc_html_e( 'Outstanding', 'tangnest-robotics' ); ?></span>
					<span class="tr-invoice-summary__value tr-invoice-summary__value--bad"><?php echo esc_html( number_format( $totals['outstanding'], 0 ) ); ?> RWF</span>
				</div>
				<div class="tr-invoice-summary__item">
					<span class="tr-invoice-summary__label"><?php esc_html_e( 'Paid rate', 'tangnest-robotics' ); ?></span>
					<span class="tr-invoice-summary__value"><?php echo esc_html( number_format( $totals['collection_rate'], 1 ) ); ?>%</span>
				</div>
			</div>

			<table class="wp-list-table widefat fixed striped" style="clear:both;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Parent', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Children', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Course', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Amount', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Invoice', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Enrollment', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Trial', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Trial ends', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Days left', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Registered', 'tangnest-robotics' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="11"><?php esc_html_e( 'No online-course registrations yet.', 'tangnest-robotics' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) { self::render_row( $row ); } ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php TR_Invoice_Lines::render_upgrade_box(); ?>
			<?php self::render_completed_list( TR_Online::completed_with_payment() ); ?>
		</div>
		<?php
	}

	/** Read-only (v0.14.2): family number, package and date — no names, no actions. */
	private static function render_completed_list( array $families ): void {
		?>
		<h2><?php esc_html_e( 'Paid families marked "completed"', 'tangnest-robotics' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Before version 0.14.2, a payment could mark an online family as completed by mistake. This list is for checking only. Nothing is changed automatically.', 'tangnest-robotics' ); ?></p>
		<?php if ( empty( $families ) ) : ?>
			<p><?php esc_html_e( 'None.', 'tangnest-robotics' ); ?></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:640px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Family number', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Package', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Last payment', 'tangnest-robotics' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $families as $f ) : ?>
						<tr>
							<td><?php echo esc_html( (string) (int) $f->family_id ); ?></td>
							<td><?php echo esc_html( (string) ( $f->package_name ?: '—' ) ); ?></td>
							<td><?php echo esc_html( $f->last_paid_at ? substr( (string) $f->last_paid_at, 0, 10 ) : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/** What the children on one invoice can do now. */
	private static function render_enrollment( object $row, ?object $invoice, bool $many ): void {
		$status   = $invoice ? TR_Invoices::effective_status( $invoice ) : '';
		$enrolled = TR_Online::has_enrolled_children( (int) $row->id, $invoice ? (int) $invoice->id : 0 );
		$state    = TR_Online::enrollment_state( $row, $invoice );
		$failures = TR_Online::failures();
		?>
		<div style="margin-bottom:6px;">
			<?php if ( $many ) : ?>#<?php echo esc_html( (string) (int) $invoice->id ); ?>: <?php endif; ?>
			<?php if ( 'failed' === $state ) : ?>
				<span class="tr-warning-flag"><?php esc_html_e( '⚠ Enrollment failed — access NOT granted', 'tangnest-robotics' ); ?></span>
				<?php if ( $invoice && isset( $failures[ (int) $invoice->id ] ) ) : ?>
					<br><span class="tr-invoice-meta"><?php echo esc_html( (string) ( $failures[ (int) $invoice->id ]['message'] ?? '' ) ); ?></span>
				<?php endif; ?>
				<br><span class="tr-invoice-meta"><?php esc_html_e( 'Use "Re-run enrollment" to repair it.', 'tangnest-robotics' ); ?></span>
			<?php elseif ( 'suspended' === $state ) : ?>
				<strong><?php esc_html_e( 'Suspended', 'tangnest-robotics' ); ?></strong>
				<br><span class="tr-invoice-meta"><?php esc_html_e( 'Access paused; the enrollment is kept and comes back on payment.', 'tangnest-robotics' ); ?></span>
			<?php elseif ( 'not_enrolled' === $state ) : ?>
				<span class="tr-warning-flag"><?php esc_html_e( '⚠ Not enrolled', 'tangnest-robotics' ); ?></span>
				<br><span class="tr-invoice-meta"><?php esc_html_e( 'Use "Re-run enrollment".', 'tangnest-robotics' ); ?></span>
			<?php elseif ( $enrolled ) : ?>
				<strong><?php esc_html_e( 'Enrolled', 'tangnest-robotics' ); ?></strong>
				<?php if ( in_array( $status, [ 'cancelled', 'waived' ], true ) ) : ?>
					<br><span class="tr-warning-flag"><?php
					/* translators: %s: invoice status */
					printf( esc_html__( '⚠ Invoice is %s but the children are still enrolled — access is kept; revoke it in Tutor yourself if you want to.', 'tangnest-robotics' ), esc_html( $status ) ); ?></span>
				<?php endif; ?>
			<?php elseif ( $invoice && 'paid' === $invoice->status ) : ?>
				<span class="tr-warning-flag"><?php esc_html_e( '⚠ Paid, not enrolled', 'tangnest-robotics' ); ?></span>
				<?php if ( isset( $failures[ (int) $invoice->id ] ) ) : ?>
					<br><span class="tr-invoice-meta"><?php echo esc_html( (string) ( $failures[ (int) $invoice->id ]['message'] ?? '' ) ); ?></span>
				<?php endif; ?>
			<?php else : ?>
				<?php esc_html_e( 'Waiting for payment', 'tangnest-robotics' ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_row( object $row ): void {
		$family_id  = (int) $row->id;
		// v0.15.0: one invoice per time children were added. With a single one the row looks as it always did.
		$invoices   = $row->invoices;
		$many       = count( $invoices ) > 1;
		$students   = $many ? TR_Students::get_list( [ 'family_id' => $family_id, 'orderby' => 'id', 'per_page' => 50 ] ) : [];
		$trial_open = TR_Online_Trials::open_invoices( $row );

		$edit_url = add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $family_id ], admin_url( 'admin.php' ) );

		$actions = [ '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'tangnest-robotics' ) . '</a>' ];

		foreach ( $invoices as $invoice ) {
			$number = $many ? ' #' . (int) $invoice->id : '';
			$unpaid = in_array( $invoice->status, [ 'pending', 'overdue' ], true );
			if ( $unpaid ) {
				$pay_url   = add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'record_payment', 'id' => (int) $invoice->id ], admin_url( 'admin.php' ) );
				if ( TR_Payment::can_check( $invoice ) ) {
					$actions[] = '<a href="' . esc_url( self::row_action_url( 'check', (int) $invoice->id ) ) . '">' . esc_html__( 'Check with IremboPay', 'tangnest-robotics' ) . $number . '</a>';
				}
				$waive_url = add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'waive', 'id' => (int) $invoice->id ], admin_url( 'admin.php' ) );
				$actions[] = '<a href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Record payment', 'tangnest-robotics' ) . $number . '</a>';
				$actions[] = '<a href="' . esc_url( $waive_url ) . '">' . esc_html__( 'Waive', 'tangnest-robotics' ) . $number . '</a>';
			}
			if ( 'paid' === $invoice->status || ( TR_Online_Trials::STATUS_ACTIVE === TR_Online_Trials::status( $row ) && in_array( $invoice, $trial_open, false ) ) ) {
				$actions[] = '<a href="' . esc_url( self::row_action_url( 'rerun', (int) $invoice->id ) ) . '">' . esc_html__( 'Re-run enrollment', 'tangnest-robotics' ) . $number . '</a>';
			}
		}
		$actions[] = '<a href="' . esc_url( self::row_action_url( 'delete', $family_id ) ) . '" class="submitdelete" onclick="return confirm(\'' . esc_js( __( 'Permanently delete this online family, its children, their learning accounts and the unpaid invoice? This cannot be undone.', 'tangnest-robotics' ) ) . '\');">' . esc_html__( 'Delete', 'tangnest-robotics' ) . '</a>';
		?>
		<tr>
			<td>
				<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $row->display_name ?? __( '(no user)', 'tangnest-robotics' ) ); ?></a></strong>
				<div class="row-actions" style="position:static;"><?php echo implode( ' | ', $actions ); // Every fragment is escaped where it is built; wp_kses would strip the delete confirm. ?></div>
			</td>
			<td><?php echo esc_html( $row->user_email ?? '' ); ?></td>
			<td><?php echo esc_html( (string) $row->active_students ); ?></td>
			<td><?php echo esc_html( $row->package_name ?? __( '(deleted package)', 'tangnest-robotics' ) ); ?></td>
			<td><?php echo esc_html( number_format( (float) $row->monthly_amount, 0 ) ); ?> RWF</td>
			<td>
				<?php foreach ( $invoices as $invoice ) : ?>
					<?php $status = TR_Invoices::effective_status( $invoice ); ?>
					<?php if ( $many ) : ?>
						<div style="margin-bottom:6px;">
							#<?php echo esc_html( (string) (int) $invoice->id ); ?> &middot; <?php echo esc_html( number_format( (float) $invoice->amount, 0 ) ); ?> RWF<br>
							<span class="tr-invoice-meta"><?php echo esc_html( implode( ', ', array_map( [ 'TR_Invoice_Lines', 'child_name' ], TR_Invoice_Lines::students_for_invoice( $family_id, (int) $invoice->id, $students ) ) ) ); ?></span><br>
					<?php endif; ?>
					<span class="tr-badge tr-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span>
					<?php if ( $many ) : ?></div><?php endif; ?>
				<?php endforeach; ?>
				<?php if ( empty( $invoices ) ) : ?>
					&#8212;
				<?php endif; ?>
			</td>
			<td>
				<?php foreach ( ! empty( $invoices ) ? $invoices : [ null ] as $invoice ) { self::render_enrollment( $row, $invoice, $many ); } ?>
			</td>
			<td>
				<?php
				$trial_status = TR_Online_Trials::status( $row );
				echo esc_html( 'none' === $trial_status ? '—' : ucfirst( $trial_status ) );
				$status = ! empty( $invoices ) ? TR_Invoices::effective_status( $invoices[0] ) : '';
				if ( TR_Online_Trials::STATUS_ACTIVE === $trial_status && empty( $trial_open ) && in_array( $status, [ 'cancelled', 'waived' ], true ) ) :
					?>
					<br><span class="tr-warning-flag"><?php
					/* translators: %s: invoice status */
					printf( esc_html__( '⚠ Invoice is %s during a trial — nothing happens automatically. Record payment, or end the trial.', 'tangnest-robotics' ), esc_html( $status ) ); ?></span>
				<?php endif; ?>
				<?php if ( in_array( $trial_status, [ TR_Online_Trials::STATUS_ACTIVE, TR_Online_Trials::STATUS_SUSPENDED ], true ) && ! empty( $trial_open ) ) : ?>
					<form method="post" style="margin-top:6px;">
						<?php wp_nonce_field( 'tr_online_trial_extend_' . $family_id, 'tr_online_trial_nonce' ); ?>
						<input type="hidden" name="tr_online_trial_action" value="extend">
						<input type="hidden" name="family_id" value="<?php echo esc_attr( $family_id ); ?>">
						<input type="number" name="days" min="1" max="<?php echo esc_attr( TR_Online_Trials::MAX_TRIAL_DAYS ); ?>" value="3" class="small-text" aria-label="<?php esc_attr_e( 'Days to extend by', 'tangnest-robotics' ); ?>">
						<button type="submit" class="button button-small"><?php esc_html_e( 'Extend', 'tangnest-robotics' ); ?></button>
					</form>
					<?php if ( TR_Online_Trials::STATUS_ACTIVE === $trial_status ) : ?>
						<form method="post" style="margin-top:4px;" onsubmit="return confirm('<?php echo esc_js( __( 'End this trial now? The children lose access immediately (nothing is deleted).', 'tangnest-robotics' ) ); ?>');">
							<?php wp_nonce_field( 'tr_online_trial_end_' . $family_id, 'tr_online_trial_nonce' ); ?>
							<input type="hidden" name="tr_online_trial_action" value="end">
							<input type="hidden" name="family_id" value="<?php echo esc_attr( $family_id ); ?>">
							<button type="submit" class="button button-small"><?php esc_html_e( 'End trial now', 'tangnest-robotics' ); ?></button>
						</form>
					<?php endif; ?>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( '' !== TR_Online_Trials::end_date( $row ) ? TR_Online_Trials::end_date( $row ) : '—' ); ?></td>
			<td><?php echo esc_html( TR_Online_Trials::STATUS_ACTIVE === TR_Online_Trials::status( $row ) ? (string) TR_Online_Trials::days_left( $row ) : '—' ); ?></td>
			<td><?php echo esc_html( substr( (string) $row->created_at, 0, 10 ) ); ?></td>
		</tr>
		<?php
	}
}
