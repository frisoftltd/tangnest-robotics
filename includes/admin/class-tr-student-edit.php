<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Student add/edit form. A child is just a person attached to a family
 * now (v0.8.0) — no program, no enrollment date, no fee. Pricing,
 * duration and progress all live on the family's package instead; see
 * TR_Family_Edit for where those are actually set.
 */
class TR_Student_Edit {
	const NONCE = 'tr_student_save';

	private static function state_key(): string {
		return 'tr_student_form_state_' . get_current_user_id();
	}

	public static function maybe_handle_submit(): void {
		if ( ! isset( $_POST['tr_student_nonce'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE, 'tr_student_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ) );
		}

		$errors      = [];
		$student_id  = isset( $_POST['student_id'] ) ? absint( $_POST['student_id'] ) : 0;
		$family_mode = isset( $_POST['family_mode'] ) && 'new' === $_POST['family_mode'] ? 'new' : 'existing';

		$family_id = 0;
		$new_email = $new_first = $new_last = $new_phone = '';

		if ( 'new' === $family_mode ) {
			$new_email = isset( $_POST['new_email'] ) ? sanitize_email( wp_unslash( $_POST['new_email'] ) ) : '';
			$new_first = isset( $_POST['new_first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['new_first_name'] ) ) : '';
			$new_last  = isset( $_POST['new_last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['new_last_name'] ) ) : '';
			// v0.10.5: international, not Rwanda-only — see TR_Family_Edit
			// for the identical cleaning + E.164 check.
			$new_phone = isset( $_POST['new_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['new_phone'] ) ) : '';
			$new_phone = preg_replace( '/[\s\-().]/', '', $new_phone );

			if ( ! is_email( $new_email ) ) {
				$errors[] = __( 'Please enter a valid email for the new parent.', 'tangnest-robotics' );
			} elseif ( email_exists( $new_email ) ) {
				$errors[] = __( 'A WordPress user with that email already exists — pick their family from the existing list instead.', 'tangnest-robotics' );
			}

			if ( '' === $new_first || '' === $new_last ) {
				$errors[] = __( 'First and last name are required for a new parent.', 'tangnest-robotics' );
			}

			if ( ! preg_match( '/^\+[1-9]\d{7,14}$/', $new_phone ) ) {
				$errors[] = __( 'Phone must be the full international number, starting with + and the country code — e.g. +250788123456.', 'tangnest-robotics' );
			}
		} else {
			$family_id = isset( $_POST['family_id'] ) ? absint( $_POST['family_id'] ) : 0;
			if ( $family_id <= 0 || ! TR_Families::get( $family_id ) ) {
				$errors[] = __( 'Please select a family.', 'tangnest-robotics' );
			}
		}

		$first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last_name  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		if ( '' === $first_name || '' === $last_name ) {
			$errors[] = __( 'First and last name are required.', 'tangnest-robotics' );
		}

		// v0.15.0: a new child of an ONLINE family goes through the same code
		// as the parent's "Add a child": account, invoice, email to the parent.
		$online_family = 0 === $student_id && $family_id > 0 && empty( $errors ) ? TR_Families::get( $family_id ) : null;
		if ( null !== $online_family && TR_Families::is_online( $online_family ) ) {
			$child  = [ 'first_name' => $first_name, 'last_name' => $last_name ];
			$errors = array_values( array_filter( [ TR_Online_Add_Child::staff_consent_error(), TR_Online_Add_Child::staff_error( $online_family, [ $child ] ) ] ) );
			if ( empty( $errors ) ) {
				$added = TR_Online_Add_Child::staff_add( $online_family, [ $child ], get_current_user_id() );
				if ( '' === $added['error'] ) {
					// The family screen: it has the notice with "Send access link".
					wp_safe_redirect( add_query_arg( [
						'page'             => TR_Admin_Menu::PAGE_FAMILIES,
						'action'           => 'edit',
						'id'               => $family_id,
						'tr_child_invoice' => $added['invoice_id'],
					], admin_url( 'admin.php' ) ) );
					exit;
				}
				$errors[] = $added['error'];
			}
		}

		if ( ! empty( $errors ) ) {
			set_transient( self::state_key(), [ 'errors' => $errors, 'values' => wp_unslash( $_POST ) ], MINUTE_IN_SECONDS );
			wp_safe_redirect( self::edit_url( $student_id ) );
			exit;
		}

		if ( 'new' === $family_mode ) {
			$user_id = wp_insert_user( [
				'user_login'   => self::generate_username( $new_email ),
				'user_email'   => $new_email,
				'user_pass'    => wp_generate_password( 20, true, true ),
				'first_name'   => $new_first,
				'last_name'    => $new_last,
				'display_name' => trim( $new_first . ' ' . $new_last ),
				'role'         => 'subscriber',
			] );

			if ( is_wp_error( $user_id ) ) {
				set_transient( self::state_key(), [ 'errors' => [ $user_id->get_error_message() ], 'values' => wp_unslash( $_POST ) ], MINUTE_IN_SECONDS );
				wp_safe_redirect( self::edit_url( $student_id ) );
				exit;
			}

			update_user_meta( $user_id, 'phone_number', $new_phone );
			$user = get_userdata( $user_id );
			update_user_meta( $user_id, 'parent_name', $user->display_name );
			update_user_meta( $user_id, 'parent_email', $user->user_email );

			// No package yet — the admin picks one on the Family screen
			// afterward (prompted by the "family has no package" notice).
			$family_id = TR_Families::insert( [
				'parent_user_id' => $user_id,
				'monthly_amount' => 0,
				'currency'       => 'RWF',
				'billing_day'    => 0,
				'status'         => 'active',
			] );
		}

		$existing_student = $student_id > 0 ? TR_Students::get( $student_id ) : null;

		// v0.8.1: a student record is name-only in the UI now — date of
		// birth, school and notes are no longer asked for, but an existing
		// row's values are carried through unchanged rather than wiped by a
		// save that never mentions them. Both DB columns stay in place with
		// their data intact; only the form stopped reading/writing them.
		$student_data = [
			'family_id'     => $family_id,
			'first_name'    => $first_name,
			'last_name'     => $last_name,
			'date_of_birth' => $existing_student->date_of_birth ?? '',
			'school'        => $existing_student->school ?? '',
			'status'        => $existing_student->status ?? 'active',
			'notes'         => $existing_student->notes ?? '',
		];

		if ( $existing_student ) {
			TR_Students::update( $student_id, $student_data );
		} else {
			$student_id = TR_Students::insert( $student_data );

			// v0.10.0: a child added here (not via the Family screen's own
			// inline Add child section) must recompute the family's
			// billed amount too — this is the other route a family's
			// active child count can change through. No-op when the
			// family has no package yet (e.g. the "new family" branch
			// above), same as every other recompute call site.
			TR_Family_Events::record(
				$family_id,
				'child_added',
				sprintf(
					/* translators: %s: child's full name */
					__( '%s added', 'tangnest-robotics' ),
					trim( $first_name . ' ' . $last_name )
				),
				null,
				null,
				get_current_user_id()
			);

			TR_Families::recompute_and_save_amount( $family_id, get_current_user_id() );
			TR_Families::flag_composition_change( $family_id );
		}

		if ( 'new' === $family_mode ) {
			TR_Notifications::maybe_send_welcome_email( $user_id, $family_id );
		}

		wp_safe_redirect( add_query_arg( [
			'page'    => TR_Admin_Menu::PAGE_STUDENTS,
			'action'  => 'edit',
			'id'      => $student_id,
			'updated' => 1,
		], admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function generate_username( string $email ): string {
		$base = sanitize_user( current( explode( '@', $email ) ), true );
		if ( '' === $base ) {
			$base = 'parent';
		}

		$username = $base;
		$i        = 1;
		while ( username_exists( $username ) ) {
			$username = $base . $i;
			$i++;
		}

		return $username;
	}

	private static function edit_url( int $student_id ): string {
		$args = [ 'page' => TR_Admin_Menu::PAGE_STUDENTS, 'action' => $student_id > 0 ? 'edit' : 'add' ];
		if ( $student_id > 0 ) {
			$args['id'] = $student_id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'tangnest-robotics' ) );
		}

		$student_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$student    = $student_id > 0 ? TR_Students::get( $student_id ) : null;

		$state = get_transient( self::state_key() );
		if ( $state ) {
			delete_transient( self::state_key() );
		}
		$errors = $state['errors'] ?? [];
		$posted = $state['values'] ?? [];

		$family_mode = $posted['family_mode'] ?? 'existing';
		$families    = TR_Families::get_list( [ 'per_page' => 200, 'family_type' => TR_Families::TYPE_ANY ] ); // deliberately both types: a camp child's family must stay selectable

		$selected_family_id = isset( $posted['family_id'] ) ? absint( $posted['family_id'] ) : ( $student->family_id ?? 0 );
		$screen_title = $student ? __( 'Edit Student', 'tangnest-robotics' ) : __( 'Add Student', 'tangnest-robotics' );
		?>
		<?php TR_Admin_Shell::open( [ 'page' => TR_Admin_Menu::PAGE_STUDENTS, 'title' => $screen_title, 'here' => $screen_title ] ); ?>

			<?php if ( isset( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Student saved.', 'tangnest-robotics' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $errors ) ) : ?>
				<div class="notice notice-error">
					<ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul>
				</div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( self::NONCE, 'tr_student_nonce' ); ?>
				<input type="hidden" name="student_id" value="<?php echo esc_attr( $student->id ?? 0 ); ?>">

				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Family', 'tangnest-robotics' ); ?></th>
						<td>
							<p>
								<label><input type="radio" name="family_mode" value="existing" <?php checked( $family_mode, 'existing' ); ?>> <?php esc_html_e( 'Existing family', 'tangnest-robotics' ); ?></label>
								<select name="family_id">
									<option value="0"><?php esc_html_e( '— Select family —', 'tangnest-robotics' ); ?></option>
									<?php foreach ( $families as $family ) : ?>
										<?php $parent = get_userdata( (int) $family->parent_user_id ); ?>
										<option value="<?php echo esc_attr( $family->id ); ?>" <?php selected( $selected_family_id, (int) $family->id ); ?>>
											<?php echo esc_html( ( $parent ? $parent->display_name : __( '(no user)', 'tangnest-robotics' ) ) . ' — ' . $family->monthly_amount . ' RWF/mo' ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</p>
							<p>
								<label><input type="radio" name="family_mode" value="new" <?php checked( $family_mode, 'new' ); ?>> <?php esc_html_e( 'Create new family', 'tangnest-robotics' ); ?></label>
							</p>
							<table class="form-table" role="presentation">
								<tr>
									<th><label for="tr-new-email"><?php esc_html_e( 'Parent email', 'tangnest-robotics' ); ?></label></th>
									<td><input type="email" id="tr-new-email" name="new_email" class="regular-text" value="<?php echo esc_attr( $posted['new_email'] ?? '' ); ?>"></td>
								</tr>
								<tr>
									<th><label for="tr-new-first"><?php esc_html_e( 'First name', 'tangnest-robotics' ); ?></label></th>
									<td><input type="text" id="tr-new-first" name="new_first_name" class="regular-text" value="<?php echo esc_attr( $posted['new_first_name'] ?? '' ); ?>"></td>
								</tr>
								<tr>
									<th><label for="tr-new-last"><?php esc_html_e( 'Last name', 'tangnest-robotics' ); ?></label></th>
									<td><input type="text" id="tr-new-last" name="new_last_name" class="regular-text" value="<?php echo esc_attr( $posted['new_last_name'] ?? '' ); ?>"></td>
								</tr>
								<tr>
									<th><label for="tr-new-phone"><?php esc_html_e( 'Phone', 'tangnest-robotics' ); ?></label></th>
									<td>
										<input type="text" id="tr-new-phone" name="new_phone" placeholder="+250788123456" value="<?php echo esc_attr( $posted['new_phone'] ?? '' ); ?>">
										<p class="description"><?php esc_html_e( 'Full number including country code, starting with +', 'tangnest-robotics' ); ?></p>
									</td>
								</tr>
							</table>
							<p class="description"><?php esc_html_e( 'A new family has no package yet — assign one on the Families screen afterward so it can be billed.', 'tangnest-robotics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="tr-first-name"><?php esc_html_e( 'First name', 'tangnest-robotics' ); ?></label></th>
						<td><input type="text" id="tr-first-name" name="first_name" class="regular-text" required value="<?php echo esc_attr( $posted['first_name'] ?? ( $student->first_name ?? '' ) ); ?>"></td>
					</tr>
					<tr>
						<th><label for="tr-last-name"><?php esc_html_e( 'Last name', 'tangnest-robotics' ); ?></label></th>
						<td><input type="text" id="tr-last-name" name="last_name" class="regular-text" required value="<?php echo esc_attr( $posted['last_name'] ?? ( $student->last_name ?? '' ) ); ?>"></td>
					</tr>
				</table>
				<?php if ( ! $student ) { TR_Online_Add_Child::render_staff_consent( false ); } ?>

				<?php submit_button( $student ? __( 'Update Student', 'tangnest-robotics' ) : __( 'Add Student', 'tangnest-robotics' ) ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TR_Admin_Menu::PAGE_STUDENTS ) ); ?>"><?php esc_html_e( 'Cancel', 'tangnest-robotics' ); ?></a>
			</form>
		<?php TR_Admin_Shell::close(); ?>
		<?php
	}
}
