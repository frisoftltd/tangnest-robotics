<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Robotics → Online (v0.13.0). Lists online-course families only
 * (TR_Online::get_rows() always names online_type()), shows their money as
 * its own four tiles — kept apart from the programme's monthly figures and
 * from camp revenue — and hosts "Re-run enrollment" and Delete.
 * The rows are TR_Online_Table (v0.20.1).
 *
 * Record payment / Waive reuse the existing Invoices-screen forms rather
 * than carrying a second copy.
 */
class TR_Online_Page {
	const PAGE = TR_Online::ADMIN_PAGE;

	public static function maybe_handle_actions(): void {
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

	public static function row_action_url( string $action, int $id ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => self::PAGE, 'tr_row_action' => $action, 'id' => $id ], admin_url( 'admin.php' ) ),
			'tr_online_row_action_' . $action . '_' . $id
		);
	}

	/** The reminders of the Invoices screen, which come back here. */
	public static function reminder_url( int $invoice_id, string $action ): string {
		return wp_nonce_url(
			add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_INVOICES, 'tr_row_action' => $action, 'id' => $invoice_id, 'tr_return' => 'online' ], admin_url( 'admin.php' ) ),
			'tr_invoice_row_action_' . $invoice_id
		);
	}

	public static function render(): void {
		if ( ! current_user_can( TR_Admin_Menu::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$table = new TR_Online_Table();
		$table->prepare_items();
		$now    = TR_Admin_Stats::online();
		$notice = isset( $_GET['tr_online_notice'] ) ? sanitize_key( wp_unslash( $_GET['tr_online_notice'] ) ) : '';
		$msg    = isset( $_GET['tr_online_msg'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['tr_online_msg'] ) ) ) : '';

		$notices = TR_Payment::check_messages() + [
			'rerun_ok'       => [ 'success', __( 'Enrollment re-run:', 'tangnest-robotics' ) . ' ' . $msg ],
			'match_ok'       => [ 'success', __( 'The check has run again. The numbers are the same before and after.', 'tangnest-robotics' ) ],
			'match_failed'   => [ 'error', __( 'The check has run again and something still differs. See the numbers below and the plugin log.', 'tangnest-robotics' ) ],
			'rerun_failed'   => [ 'error', __( 'Enrollment could not be completed:', 'tangnest-robotics' ) . ' ' . $msg ],
			'deleted'        => [ 'success', __( 'Online family and its children\'s accounts permanently deleted.', 'tangnest-robotics' ) ],
			'delete_has_paid' => [ 'error', __( 'That family could not be deleted — it has a paid invoice, which is the financial record and must never be removed.', 'tangnest-robotics' ) ],
			'not_found'      => [ 'error', __( 'That online family could not be found.', 'tangnest-robotics' ) ],
		];
		?>
		<?php
		TR_Admin_Shell::open( [
			'page'     => TR_Admin_Menu::PAGE_ONLINE,
			'title'    => __( 'Online Courses & Registrations', 'tangnest-robotics' ),
			'subtitle' => __( 'Manage online course enrollments, free trials, access links, and IremboPay invoices.', 'tangnest-robotics' ),
			'search'   => __( 'Search parents, children, or courses…', 'tangnest-robotics' ),
			'buttons'  => [ TR_Csv::button( TR_Admin_Menu::PAGE_ONLINE ) ],
			'tiles'    => [
				[ 'blue', 'invoices', __( 'Invoiced', 'tangnest-robotics' ), number_format( $now['invoiced'] ) . ' RWF', __( 'All online invoices', 'tangnest-robotics' ), $now['at'] ],
				/* translators: %d: number of invoices */
				[ 'turquoise', 'paid', __( 'Collected', 'tangnest-robotics' ), number_format( $now['collected'] ) . ' RWF', sprintf( _n( '%d paid invoice', '%d paid invoices', $now['paid'], 'tangnest-robotics' ), $now['paid'] ), $now['at'] ],
				/* translators: %d: number of invoices */
				[ 'orange', 'clock', __( 'Outstanding', 'tangnest-robotics' ), number_format( $now['outstanding'] ) . ' RWF', sprintf( _n( '%d unpaid invoice', '%d unpaid invoices', $now['unpaid'], 'tangnest-robotics' ), $now['unpaid'] ), $now['at'] ],
				[ 'purple', 'chart', __( 'Paid Rate', 'tangnest-robotics' ), number_format( $now['collection_rate'], 1 ) . '%', __( 'Collected of invoiced', 'tangnest-robotics' ), $now['at'] ],
			],
		] );
		?>

			<?php if ( isset( $notices[ $notice ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
			<?php endif; ?>

			<?php TR_Admin_Menu::render_copy_link_box(); ?>

			<?php if ( ! TR_Online::tutor_available() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Tutor LMS is not active on this site. Registration still works, but paid children cannot be enrolled until it is (then use "Re-run enrollment").', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php foreach ( TR_Course_Gate::staff_notices() as $tr_words ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html( $tr_words ); ?></p></div>
			<?php endforeach; ?>

			<form method="get" id="<?php echo esc_attr( TR_Admin_Shell::FORM ); ?>" class="tr-list">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<?php
				$table->keep_view();
				$table->views();
				$table->display();
				?>
			</form>

			<p class="description">
				<?php esc_html_e( 'Online-course revenue is reported here, separately from the programme\'s monthly figures on the Invoices screen and from camps. A package with no free trial enrolls the children in Tutor only when the invoice is paid; a package with a trial enrolls them at registration, and access is paused if the invoice is not paid in time.', 'tangnest-robotics' ); ?>
			</p>

			<?php TR_Invoice_Lines::render_upgrade_box(); ?>
			<?php self::render_completed_list( TR_Online::completed_with_payment() ); ?>
		<?php TR_Admin_Shell::close(); ?>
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
}
