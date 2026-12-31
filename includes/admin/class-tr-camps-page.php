<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Robotics → Camps (v0.12.0). Lists camp-type families only
 * (TR_Camps::get_rows() always names camp_type() explicitly), shows camp
 * revenue as its own tiles — kept apart from the programme's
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

	public static function row_action_url( int $family_id, string $action ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => TR_Camps::PAGE, 'tr_row_action' => $action, 'id' => $family_id ], admin_url( 'admin.php' ) ),
			'tr_camp_row_action_' . $family_id
		);
	}

	public static function invoice_row_action_url( int $invoice_id, string $action ): string {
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
		$table = new TR_Camps_Table();
		$table->prepare_items();

		$past = TR_Camps::VIEW_PAST === $table->view();
		$now  = TR_Admin_Stats::camps( $table->view(), $table->package_id() );
		TR_Admin_Shell::open( [
			'page'     => TR_Admin_Menu::PAGE_CAMPS,
			'title'    => __( 'Camps & Registrations', 'tangnest-robotics' ),
			'subtitle' => __( 'Manage camp families, their invoices and access links, and move them to the programme.', 'tangnest-robotics' ),
			'search'   => __( 'Search parents, children, or camps…', 'tangnest-robotics' ),
			'buttons'  => [ TR_Csv::button( TR_Admin_Menu::PAGE_CAMPS ) ],
			'tiles'    => [
				/* translators: %d: number of families */
				[ 'blue', 'camps', $past ? __( 'Past Camps', 'tangnest-robotics' ) : __( 'Current Camps', 'tangnest-robotics' ), number_format_i18n( $now['camps'] ), sprintf( _n( '%d family', '%d families', $now['families'], 'tangnest-robotics' ), $now['families'] ), $now['at'] ],
				[ 'turquoise', 'families', __( 'Children', 'tangnest-robotics' ), number_format_i18n( $now['children'] ), __( 'Active, on these camps', 'tangnest-robotics' ), $now['at'] ],
				/* translators: %s: amount */
				[ 'purple', 'invoices', __( 'Invoiced', 'tangnest-robotics' ), number_format( $now['invoiced'] ) . ' RWF', sprintf( __( 'Outstanding: %s', 'tangnest-robotics' ), number_format( $now['outstanding'] ) . ' RWF' ), $now['at'] ],
				/* translators: %s: percentage */
				[ 'green', 'paid', __( 'Collected', 'tangnest-robotics' ), number_format( $now['collected'] ) . ' RWF', sprintf( __( 'Paid rate: %s%%', 'tangnest-robotics' ), number_format( $now['collection_rate'], 1 ) ), $now['at'] ],
			],
		] );
		TR_Admin_Menu::render_copy_link_box();
		?>
			<form method="get" id="<?php echo esc_attr( TR_Admin_Shell::FORM ); ?>" class="tr-list">
				<input type="hidden" name="page" value="<?php echo esc_attr( TR_Camps::PAGE ); ?>">
				<?php
				$table->keep_view();
				$table->views();
				$table->display();
				?>
			</form>

			<p class="description">
				<?php esc_html_e( 'Camp revenue is reported here, separately from the programme\'s monthly figures on the Invoices screen. The numbers at the top cover the chosen tab and camp, on all its pages.', 'tangnest-robotics' ); ?>
			</p>
		<?php
		TR_Admin_Shell::close();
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
