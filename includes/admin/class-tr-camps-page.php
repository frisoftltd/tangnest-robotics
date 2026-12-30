<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Robotics → Camps (v0.12.0). Lists camp-type families only
 * (TR_Camps::get_rows() always names camp_type() explicitly), shows camp
 * revenue as its own four cards — kept apart from the programme's
 * monthly collection figures on the Invoices screen — and hosts Move to
 * programme, the conversion the whole camp design exists for.
 *
 * Money actions (record payment, reminders) deliberately reuse the
 * existing invoice handlers on the Invoices screen rather than carrying a
 * second copy; they come back here via tr_return=camps.
 */
class TR_Camps_Page {
	const MOVE_NONCE = 'tr_camp_move';

	public static function maybe_handle_actions(): void {
		if ( isset( $_POST['tr_camp_move_nonce'] ) ) {
			self::handle_move_submit();
			return;
		}

		if ( ! isset( $_GET['tr_row_action'], $_GET['id'], $_GET['page'] ) || TR_Camps::PAGE !== $_GET['page'] ) {
			return;
		}

		$row_action = sanitize_key( wp_unslash( $_GET['tr_row_action'] ) );
		$family_id  = absint( $_GET['id'] );

		if ( ! in_array( $row_action, [ 'copy_link', 'delete' ], true ) || $family_id <= 0 ) {
			return;
		}

		check_admin_referer( 'tr_camp_row_action_' . $family_id );

		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$family = TR_Families::get( $family_id );

		// Every action here is for camp families only — a tampered ID for a
		// programme family does nothing.
		if ( null === $family || ! TR_Families::is_camp( $family ) ) {
			self::redirect( [ 'tr_notice' => 'camp_not_found' ] );
		}

		if ( 'copy_link' === $row_action ) {
			$url = TR_Access_Tokens::get_or_generate_url( $family_id );
			if ( '' !== $url ) {
				set_transient( 'tr_copy_link_' . get_current_user_id(), [ 'url' => $url, 'regenerated' => false ], MINUTE_IN_SECONDS );
			}
			self::redirect( [ 'tr_show_link' => 1 ] );
		}

		if ( 'delete' === $row_action ) {
			if ( TR_Invoices::count( [ 'family_id' => $family_id, 'status' => 'paid' ] ) > 0 ) {
				self::redirect( [ 'tr_notice' => 'camp_delete_has_paid_invoices' ] );
			}

			$user        = get_userdata( (int) $family->parent_user_id );
			$child_count = TR_Families::delete_with_dependents( $family_id );

			TR_Logger::info( 'Camp family permanently deleted', [
				'family_id'   => $family_id,
				'parent_name' => $user ? $user->display_name : '(unknown)',
				'child_count' => $child_count,
				'deleted_by'  => wp_get_current_user()->user_login,
			] );

			self::redirect( [ 'tr_notice' => 'camp_deleted' ] );
		}
	}

	private static function redirect( array $args ): void {
		wp_safe_redirect( add_query_arg( array_merge( [ 'page' => TR_Camps::PAGE ], $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function row_action_url( int $family_id, string $action ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => TR_Camps::PAGE, 'tr_row_action' => $action, 'id' => $family_id ], admin_url( 'admin.php' ) ),
			'tr_camp_row_action_' . $family_id
		);
	}

	private static function invoice_row_action_url( int $invoice_id, string $action ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => $action, 'id' => $invoice_id, 'tr_return' => 'camps' ], admin_url( 'admin.php' ) ),
			'tr_invoice_row_action_' . $invoice_id
		);
	}

	// ------------------------------------------------------------------ routing

	public static function render(): void {
		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( 'move' === $action && $id > 0 ) {
			self::render_move_form( $id );
			return;
		}

		self::render_list();
	}

	// --------------------------------------------------------------------- list

	private static function render_list(): void {
		$view       = isset( $_GET['view'] ) && TR_Camps::VIEW_PAST === $_GET['view'] ? TR_Camps::VIEW_PAST : TR_Camps::VIEW_CURRENT;
		$package_id = isset( $_GET['package_id'] ) ? absint( $_GET['package_id'] ) : 0;

		$rows    = TR_Camps::get_rows( [ 'view' => $view, 'package_id' => $package_id ] );
		$totals  = TR_Camps::totals_for_rows( $rows );
		$packages = TR_Camps::camp_packages();

		$copy_link = null;
		if ( isset( $_GET['tr_show_link'] ) ) {
			$key       = 'tr_copy_link_' . get_current_user_id();
			$copy_link = get_transient( $key );
			if ( $copy_link ) {
				delete_transient( $key );
			}
		}

		$base_url    = add_query_arg( [ 'page' => TR_Camps::PAGE ], admin_url( 'admin.php' ) );
		$current_url = $package_id > 0 ? add_query_arg( 'package_id', $package_id, $base_url ) : $base_url;
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_CAMPS, 'title' => __( 'Camps', 'tangnest-robotics' ) ] ); ?>

			<?php if ( $copy_link ) : ?>
				<div class="notice notice-warning">
					<p><strong><?php esc_html_e( 'Here is the family\'s current access link.', 'tangnest-robotics' ); ?></strong></p>
					<p>
						<input type="text" readonly value="<?php echo esc_attr( $copy_link['url'] ); ?>" id="tr-copy-link-field" class="large-text" onclick="this.select();" style="max-width:480px;">
						<button type="button" class="button" onclick="var f=document.getElementById('tr-copy-link-field'); f.select(); f.setSelectionRange(0,99999); document.execCommand('copy');"><?php esc_html_e( 'Copy', 'tangnest-robotics' ); ?></button>
					</p>
				</div>
			<?php elseif ( isset( $_GET['tr_show_link'] ) ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Could not generate a link — check that a dashboard page is configured under Robotics → Settings.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<p class="description">
				<?php esc_html_e( 'Camp revenue is reported here, separately from the programme\'s monthly figures on the Invoices screen. The cards below cover the camps currently listed.', 'tangnest-robotics' ); ?>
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

			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $current_url ); ?>" class="<?php echo TR_Camps::VIEW_CURRENT === $view ? 'current' : ''; ?>"><?php esc_html_e( 'Current &amp; upcoming', 'tangnest-robotics' ); ?></a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'view', TR_Camps::VIEW_PAST, $current_url ) ); ?>" class="<?php echo TR_Camps::VIEW_PAST === $view ? 'current' : ''; ?>"><?php esc_html_e( 'Past camps', 'tangnest-robotics' ); ?></a></li>
			</ul>

			<form method="get" style="clear:both;margin:8px 0;">
				<input type="hidden" name="page" value="<?php echo esc_attr( TR_Camps::PAGE ); ?>">
				<?php if ( TR_Camps::VIEW_PAST === $view ) : ?>
					<input type="hidden" name="view" value="<?php echo esc_attr( TR_Camps::VIEW_PAST ); ?>">
				<?php endif; ?>
				<label class="screen-reader-text" for="tr-camp-filter"><?php esc_html_e( 'Filter by camp', 'tangnest-robotics' ); ?></label>
				<select name="package_id" id="tr-camp-filter">
					<option value="0"><?php esc_html_e( 'All camps', 'tangnest-robotics' ); ?></option>
					<?php foreach ( $packages as $package ) : ?>
						<option value="<?php echo esc_attr( $package->id ); ?>" <?php selected( $package_id, (int) $package->id ); ?>>
							<?php echo esc_html( $package->name ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'Filter', 'tangnest-robotics' ), '', 'filter_action', false ); ?>
			</form>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Parent', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Email', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Phone', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Children', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Camp', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Amount', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Invoice', 'tangnest-robotics' ); ?></th>
						<th><?php esc_html_e( 'Registered', 'tangnest-robotics' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="8"><?php echo esc_html( TR_Camps::VIEW_PAST === $view ? __( 'No past camps.', 'tangnest-robotics' ) : __( 'No camp registrations yet.', 'tangnest-robotics' ) ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<?php self::render_row( $row ); ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}

	private static function render_row( object $row ): void {
		$family_id = (int) $row->id;
		$invoice   = $row->invoice;
		$unpaid    = $invoice && in_array( TR_Invoices::effective_status( $invoice ), [ 'pending', 'overdue' ], true );

		$edit_url = add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'action' => 'edit', 'id' => $family_id ], admin_url( 'admin.php' ) );
		$move_url = add_query_arg( [ 'page' => TR_Camps::PAGE, 'action' => 'move', 'id' => $family_id ], admin_url( 'admin.php' ) );

		$actions = [ '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'tangnest-robotics' ) . '</a>' ];

		if ( $unpaid ) {
			$pay_url = add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'action' => 'record_payment', 'id' => (int) $invoice->id, 'tr_return' => 'camps' ], admin_url( 'admin.php' ) );
			$actions[] = '<a href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Record payment', 'tangnest-robotics' ) . '</a>';
			$actions[] = esc_html__( 'Send reminder:', 'tangnest-robotics' )
				. ' <a href="' . esc_url( self::invoice_row_action_url( (int) $invoice->id, 'send_reminder_email' ) ) . '">' . esc_html__( 'Email', 'tangnest-robotics' ) . '</a>'
				. ' / <a href="' . esc_url( self::invoice_row_action_url( (int) $invoice->id, 'send_reminder_whatsapp' ) ) . '">' . esc_html__( 'WhatsApp', 'tangnest-robotics' ) . '</a>';
		}

		$actions[] = '<a href="' . esc_url( self::row_action_url( $family_id, 'copy_link' ) ) . '">' . esc_html__( 'Copy access link', 'tangnest-robotics' ) . '</a>';
		$actions[] = '<a href="' . esc_url( $move_url ) . '">' . esc_html__( 'Move to programme', 'tangnest-robotics' ) . '</a>';
		$actions[] = '<a href="' . esc_url( self::row_action_url( $family_id, 'delete' ) ) . '" class="submitdelete" onclick="return confirm(\'' . esc_js( __( 'Permanently delete this camp family, its children and unpaid invoice? This cannot be undone.', 'tangnest-robotics' ) ) . '\');">' . esc_html__( 'Delete', 'tangnest-robotics' ) . '</a>';
		?>
		<tr>
			<td>
				<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $row->display_name ?? __( '(no user)', 'tangnest-robotics' ) ); ?></a></strong>
				<div class="row-actions" style="position:static;"><?php echo implode( ' | ', $actions ); // Every fragment is escaped where it is built; wp_kses would strip the delete confirm. ?></div>
			</td>
			<td><?php echo esc_html( $row->user_email ?? '' ); ?></td>
			<td><?php echo esc_html( $row->phone ?? '' ); ?></td>
			<td><?php echo esc_html( (string) $row->active_students ); ?></td>
			<td>
				<?php echo esc_html( $row->camp_name ?? __( '(deleted camp)', 'tangnest-robotics' ) ); ?>
				<br><span class="tr-invoice-meta"><?php echo esc_html( TR_Programs::format_date_range( $row->program_start_date, $row->program_end_date ) ); ?></span>
			</td>
			<td><?php echo esc_html( number_format( (float) $row->monthly_amount, 0 ) ); ?> RWF</td>
			<td>
				<?php if ( $invoice ) : ?>
					<?php $status = TR_Invoices::effective_status( $invoice ); ?>
					<span class="tr-badge tr-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span>
				<?php else : ?>
					&#8212;
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( substr( (string) $row->created_at, 0, 10 ) ); ?></td>
		</tr>
		<?php
	}

	// --------------------------------------------------------- Move to programme

	private static function move_error_key(): string {
		return 'tr_camp_move_errors_' . get_current_user_id();
	}

	private static function handle_move_submit(): void {
		$family_id = isset( $_POST['family_id'] ) ? absint( $_POST['family_id'] ) : 0;

		check_admin_referer( self::MOVE_NONCE . '_' . $family_id, 'tr_camp_move_nonce' );

		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$result = TR_Camps::move_to_programme(
			$family_id,
			isset( $_POST['package_id'] ) ? absint( $_POST['package_id'] ) : 0,
			isset( $_POST['program_start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['program_start_date'] ) ) : '',
			isset( $_POST['program_end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['program_end_date'] ) ) : '',
			isset( $_POST['billing_day'] ) ? absint( $_POST['billing_day'] ) : 0,
			get_current_user_id()
		);

		if ( ! $result['ok'] ) {
			set_transient( self::move_error_key(), $result['errors'], MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( [ 'page' => TR_Camps::PAGE, 'action' => 'move', 'id' => $family_id ], admin_url( 'admin.php' ) ) );
			exit;
		}

		// The family now belongs to the Families screen — land there.
		wp_safe_redirect( add_query_arg( [
			'page'      => TR_Admin_Menu::PAGE_FAMILIES,
			'action'    => 'edit',
			'id'        => $family_id,
			'tr_notice' => 'camp_moved',
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function render_move_form( int $family_id ): void {
		$family = TR_Families::get( $family_id );

		if ( null === $family || ! TR_Families::is_camp( $family ) ) {
			TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_CAMPS, 'title' => __( 'Move to programme', 'tangnest-robotics' ), 'here' => __( 'Move to programme', 'tangnest-robotics' ) ] );
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'That camp family could not be found — it may already have been moved to the programme.', 'tangnest-robotics' )
				. '</p></div><p><a href="' . esc_url( admin_url( 'admin.php?page=' . TR_Camps::PAGE ) ) . '">' . esc_html__( '← Back to Camps', 'tangnest-robotics' ) . '</a></p>';
			TR_Admin_Shell::close();
			return;
		}

		$errors = get_transient( self::move_error_key() );
		if ( $errors ) {
			delete_transient( self::move_error_key() );
		}

		$user        = get_userdata( (int) $family->parent_user_id );
		$children    = TR_Families::active_child_count( $family_id );
		$camp        = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$packages    = TR_Programs::get_list( [ 'status' => 'active', 'per_page' => 200 ] );
		$billing_day = min( 28, (int) current_time( 'j' ) );

		// The amount each package would bill, computed server-side by the
		// same function the Families form saves with — the page's script
		// only displays it.
		$amounts = [];
		foreach ( $packages as $package ) {
			$preview = TR_Camps::preview_programme_amount( $family_id, (int) $package->id );
			$amounts[ (int) $package->id ] = [
				'amount' => $preview['amount'],
				'error'  => $preview['error'],
			];
		}
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_CAMPS, 'title' => __( 'Move to programme', 'tangnest-robotics' ), 'here' => __( 'Move to programme', 'tangnest-robotics' ) ] ); ?>

			<?php if ( ! empty( $errors ) && is_array( $errors ) ) : ?>
				<div class="notice notice-error"><ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<p>
				<?php
				printf(
					/* translators: 1: parent name, 2: camp name, 3: number of children */
					esc_html__( '%1$s — registered for %2$s with %3$d active child(ren).', 'tangnest-robotics' ),
					'<strong>' . esc_html( $user ? $user->display_name : __( '(no user)', 'tangnest-robotics' ) ) . '</strong>',
					esc_html( $camp->name ?? __( '(deleted camp)', 'tangnest-robotics' ) ),
					(int) $children
				);
				?>
			</p>
			<p class="description"><?php esc_html_e( 'This moves the family onto the 8-month programme: they leave the Camps screen, appear under Families, and are billed monthly from their next billing day. Their camp invoice stays exactly as it is, as history.', 'tangnest-robotics' ); ?></p>

			<form method="post">
				<?php wp_nonce_field( self::MOVE_NONCE . '_' . $family_id, 'tr_camp_move_nonce' ); ?>
				<input type="hidden" name="family_id" value="<?php echo esc_attr( $family_id ); ?>">
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="tr-move-package"><?php esc_html_e( 'Programme package', 'tangnest-robotics' ); ?></label></th>
						<td>
							<select id="tr-move-package" name="package_id" required>
								<option value=""><?php esc_html_e( '— Select —', 'tangnest-robotics' ); ?></option>
								<?php foreach ( $packages as $package ) : ?>
									<option value="<?php echo esc_attr( $package->id ); ?>"><?php echo esc_html( $package->name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p id="tr-move-amount" class="description" aria-live="polite" style="font-weight:600;"></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-move-start"><?php esc_html_e( 'Programme start date', 'tangnest-robotics' ); ?></label></th>
						<td><input type="date" id="tr-move-start" name="program_start_date"></td>
					</tr>
					<tr>
						<th><label for="tr-move-end"><?php esc_html_e( 'Programme end date', 'tangnest-robotics' ); ?></label></th>
						<td><input type="date" id="tr-move-end" name="program_end_date"></td>
					</tr>
					<tr>
						<th><label for="tr-move-day"><?php esc_html_e( 'Billing day', 'tangnest-robotics' ); ?></label></th>
						<td>
							<input type="number" id="tr-move-day" name="billing_day" min="1" max="28" required value="<?php echo esc_attr( $billing_day ); ?>">
							<p class="description"><?php esc_html_e( 'Day of the month (1–28) invoices are raised on. Defaults to today\'s day of the month. If that is today, the next daily run can invoice them today.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Move to programme', 'tangnest-robotics' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TR_Camps::PAGE ) ); ?>"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></a>
			</form>
		<?php TR_Admin_Shell::close(); ?>

		<script>
		(function () {
			var amounts = <?php echo wp_json_encode( $amounts ); ?>;
			var select = document.getElementById('tr-move-package');
			var out = document.getElementById('tr-move-amount');
			function show() {
				var a = amounts[select.value];
				if (!a) { out.textContent = ''; return; }
				if (a.amount === null) { out.textContent = a.error; out.style.color = '#b32d2e'; return; }
				out.style.color = '';
				out.textContent = '<?php echo esc_js( __( 'This family will be billed', 'tangnest-robotics' ) ); ?> ' + Number(a.amount).toLocaleString('en-US') + ' RWF <?php echo esc_js( __( 'a month', 'tangnest-robotics' ) ); ?> (' + <?php echo (int) $children; ?> + ' <?php echo esc_js( __( 'active child(ren)', 'tangnest-robotics' ) ); ?>).';
			}
			select.addEventListener('change', show);
			show();
		})();
		</script>
		<?php
	}
}
