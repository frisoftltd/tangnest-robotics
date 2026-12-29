<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class TR_DB {
	const DB_VERSION_OPTION = 'tangnest_robotics_db_version';

	public static function table_families(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_families';
	}

	public static function table_students(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_students';
	}

	public static function table_programs(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_programs';
	}

	public static function table_enrollments(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_enrollments';
	}

	public static function table_invoices(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_invoices';
	}

	public static function table_family_events(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_family_events';
	}

	/** v0.15.0 — which child each online invoice is for. */
	public static function table_invoice_lines(): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_invoice_lines';
	}

	public static function maybe_upgrade(): void {
		self::cleanup_legacy_access_token_cache();

		$previous_version = get_option( self::DB_VERSION_OPTION );
		if ( $previous_version === TANGNEST_ROBOTICS_DB_VERSION ) {
			return;
		}

		// v0.12.0: snapshot what the migration below must leave untouched,
		// BEFORE create_tables() alters anything. Only meaningful on a site
		// that already had families.
		$pre_0120_snapshot = ( $previous_version && version_compare( $previous_version, '0.12.0', '<' ) )
			? self::families_amount_snapshot()
			: null;

		// v0.15.0: the same idea — count before anything is altered.
		$pre_0150_counts = ( $previous_version && version_compare( $previous_version, '0.15.0', '<' ) && version_compare( $previous_version, '0.13.0', '>=' ) )
			? TR_Invoice_Lines::counts()
			: null;

		self::create_tables();

		// A brand new install has no rows to protect — only run this against
		// a site that already had families before amount_is_custom existed.
		if ( $previous_version && version_compare( $previous_version, '0.6.0', '<' ) ) {
			self::migrate_existing_family_amounts_to_custom();
		}

		// A brand new install has no families yet — nothing to match to a
		// package that doesn't exist until the admin enters one by hand.
		if ( $previous_version && version_compare( $previous_version, '0.8.0', '<' ) ) {
			self::migrate_families_to_packages();
		}

		// A brand new install has no invoices to backfill — period_start/
		// period_end are only ever left NULL by a row that predates this
		// column existing at all.
		if ( $previous_version && version_compare( $previous_version, '0.8.1', '<' ) ) {
			self::migrate_backfill_invoice_period_dates();
		}

		// A brand new install writes dates through the fixed insert()/
		// update() from the start (v0.8.6), so it can never have picked up
		// the 0000-00-00 artifact this backfills away.
		if ( $previous_version && version_compare( $previous_version, '0.8.6', '<' ) ) {
			self::migrate_zero_program_dates_to_null();
		}

		// A brand new install has no package-name data to migrate — course/
		// child_count are only ever backfilled on a site upgrading from
		// before this column existed.
		if ( $previous_version && version_compare( $previous_version, '0.9.3', '<' ) ) {
			self::migrate_backfill_course_and_child_count();
		}

		// A brand new install has no default_monthly_fee to copy anywhere —
		// every package starts with its price-by-child-count columns empty,
		// filled in by hand on the Packages screen.
		if ( $previous_version && version_compare( $previous_version, '0.10.0', '<' ) ) {
			self::migrate_package_prices_to_price_table();
		}

		// A brand new install has no 07XXXXXXXX numbers to convert — every
		// phone number is entered in full international format from the
		// start under the validation this version ships.
		if ( $previous_version && version_compare( $previous_version, '0.10.5', '<' ) ) {
			self::migrate_phone_numbers_to_international_format();
		}

		// A brand new install's invoices table is created straight from
		// create_tables() below, which already has the non-unique
		// (family_id, period_start) index and nothing keyed on period — so
		// there is no old unique index to drop and no stale label to
		// recompute.
		if ( $previous_version && version_compare( $previous_version, '0.11.0', '<' ) ) {
			self::migrate_invoice_period_key();
			self::migrate_recompute_invoice_period_labels();
		}

		// A brand new install has every family/package created with the
		// type it should have from the start, and a nullable billing_day
		// straight from create_tables() below.
		if ( null !== $pre_0120_snapshot ) {
			self::migrate_family_and_package_types( $pre_0120_snapshot );
		}

		// v0.15.0: a new site, or one too old to have online families, has
		// nothing to match — the counts are then taken here, after create_tables().
		if ( ! $previous_version || version_compare( $previous_version, '0.15.0', '<' ) ) {
			self::migrate_to_invoice_lines( $pre_0150_counts );
		}

		// v0.18.0: the free trial is kept per child. Only families that had one
		// (0.14.0 and later) have anything to copy.
		if ( $previous_version && version_compare( $previous_version, '0.18.0', '<' ) ) {
			TR_Online_Trials::copy_from_families();
		}

		update_option( self::DB_VERSION_OPTION, TANGNEST_ROBOTICS_DB_VERSION );
	}

	/**
	 * v0.15.0 — one family per parent AND TYPE instead of one per parent, and
	 * lines for the online invoices that already exist. create_tables() has
	 * just added the new rule and the new table; only then is the old rule
	 * removed (dbDelta() never removes a key). Safe to run again: staff can,
	 * from the Online screen.
	 */
	public static function migrate_to_invoice_lines( ?array $before = null ): array {
		global $wpdb;
		$families = self::table_families();
		$before   = $before ?? TR_Invoice_Lines::counts();

		if ( self::has_unique_key( $families, 'parent_type' ) && self::has_unique_key( $families, 'parent_user_id' ) ) {
			$wpdb->query( "ALTER TABLE {$families} DROP INDEX parent_user_id" );
		}

		$rule_ok = self::has_unique_key( $families, 'parent_type' )
			&& ! self::has_unique_key( $families, 'parent_user_id' )
			&& self::table_invoice_lines() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', [ $wpdb->esc_like( self::table_invoice_lines() ) ] ) );

		return TR_Invoice_Lines::finish_upgrade( $before, $rule_ok );
	}

	private static function has_unique_key( string $table, string $key ): bool {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", [ $key ] ) );

		return ! empty( $rows ) && 0 === (int) $rows[0]->Non_unique;
	}

	/**
	 * Row count and total monthly_amount across every family, for the
	 * v0.12.0 before/after check.
	 */
	private static function families_amount_snapshot(): array {
		global $wpdb;
		$families_table = self::table_families();

		$row = $wpdb->get_row( "SELECT COUNT(*) AS families, COALESCE(SUM(monthly_amount), 0) AS total FROM {$families_table}" );

		return [
			'families' => $row ? (int) $row->families : 0,
			'total'    => $row ? round( (float) $row->total, 2 ) : 0.0,
		];
	}

	/**
	 * v0.12.0 adds family_type to families and package_type (plus the
	 * camp columns) to packages. dbDelta() has already added each column
	 * with DEFAULT 'programme', so every existing row is a programme row
	 * by construction; this makes that explicit anyway (an empty or NULL
	 * value from any older half-applied state becomes 'programme' too),
	 * and relaxes billing_day to nullable — a camp family has NO billing
	 * day, and dbDelta() never changes a column's nullability on its own.
	 * MODIFY keeps every existing value as-is.
	 *
	 * Nothing here may move a family's monthly_amount or billing
	 * behaviour: the row count and total are compared against the
	 * snapshot taken before create_tables() ran, and a mismatch is logged
	 * as an error. Runs once, as part of the version-gated upgrade above.
	 */
	private static function migrate_family_and_package_types( array $before ): void {
		global $wpdb;
		$families_table = self::table_families();
		$programs_table = self::table_programs();

		$billing_day_column = $wpdb->get_row( "SHOW COLUMNS FROM {$families_table} LIKE 'billing_day'" );
		$billing_day_made_nullable = false;
		if ( $billing_day_column && 'NO' === $billing_day_column->Null ) {
			$wpdb->query( "ALTER TABLE {$families_table} MODIFY billing_day TINYINT(3) UNSIGNED DEFAULT NULL" );
			$billing_day_made_nullable = true;
		}

		$programme = TR_Families::billing_type();

		$families_fixed = $wpdb->query( $wpdb->prepare(
			"UPDATE {$families_table} SET family_type = %s WHERE family_type IS NULL OR family_type = ''",
			[ $programme ]
		) );
		$families_programme = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$families_table} WHERE family_type = %s",
			[ $programme ]
		) );

		$packages_fixed = $wpdb->query( $wpdb->prepare(
			"UPDATE {$programs_table} SET package_type = %s WHERE package_type IS NULL OR package_type = ''",
			[ TR_Programs::TYPE_PROGRAMME ]
		) );
		$packages_programme = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$programs_table} WHERE package_type = %s",
			[ TR_Programs::TYPE_PROGRAMME ]
		) );

		$after = self::families_amount_snapshot();

		TR_Logger::info( 'v0.12.0 migration: families marked as programme', [
			'families_programme'     => $families_programme,
			'rows_explicitly_set'    => false !== $families_fixed ? (int) $families_fixed : 0,
			'billing_day_nullable'   => $billing_day_made_nullable,
		] );
		TR_Logger::info( 'v0.12.0 migration: packages marked as programme', [
			'packages_programme'  => $packages_programme,
			'rows_explicitly_set' => false !== $packages_fixed ? (int) $packages_fixed : 0,
		] );

		$context = [
			'families_before' => $before['families'],
			'families_after'  => $after['families'],
			'total_before'    => $before['total'],
			'total_after'     => $after['total'],
		];

		if ( $before['families'] === $after['families'] && abs( $before['total'] - $after['total'] ) < 0.005 ) {
			TR_Logger::info( 'v0.12.0 migration: family amounts verified unchanged', $context );
		} else {
			TR_Logger::error( 'v0.12.0 migration: family count or total monthly_amount CHANGED — investigate immediately', $context );
		}
	}

	/**
	 * v0.8.0 repurposes wp_tr_programs as the packages table and moves
	 * pricing/progress onto the family. The 18 real tiered packages don't
	 * exist yet at the moment this runs — the admin enters those by hand
	 * afterward — so this can only match each family to whichever program
	 * row its children were already enrolled in (that row simply becomes
	 * one of the packages going forward). A family whose children span more
	 * than one program, or has none, is left with package_id NULL and
	 * flagged via the existing composition-review mechanism rather than
	 * guessed at — the live site only has two families, so a partial
	 * migration with clear flags beats a wrong guess.
	 */
	private static function migrate_families_to_packages(): void {
		global $wpdb;
		$families_table = self::table_families();

		$families  = $wpdb->get_results( "SELECT id FROM {$families_table}" );
		$migrated  = 0;
		$to_review = 0;

		foreach ( $families as $row ) {
			$family_id   = (int) $row->id;
			$enrollments = TR_Enrollments::get_active_by_family( $family_id );

			$program_ids = array_values( array_unique( array_map( static function ( $e ) {
				return (int) $e->program_id;
			}, $enrollments ) ) );

			$months_paid = 0;
			foreach ( $enrollments as $enrollment ) {
				$months_paid = max( $months_paid, (int) $enrollment->months_paid );
			}

			$package_id = 1 === count( $program_ids ) ? $program_ids[0] : null;

			if ( null !== $package_id ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$families_table} SET package_id = %d, months_paid = %d, updated_at = %s WHERE id = %d",
					[ $package_id, $months_paid, current_time( 'mysql' ), $family_id ]
				) );
				$migrated++;
			} else {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$families_table} SET package_id = NULL, months_paid = %d, updated_at = %s WHERE id = %d",
					[ $months_paid, current_time( 'mysql' ), $family_id ]
				) );
				TR_Families::flag_composition_change( $family_id );
				$to_review++;
			}
		}

		TR_Logger::info( 'v0.8.0 migration: families matched to packages', [
			'migrated'  => $migrated,
			'to_review' => $to_review,
		] );
	}

	/**
	 * v0.8.1 gives an admin control over the dates each invoice covers.
	 * Every invoice created before this ran was implicitly "the whole
	 * period month" — this backfills that assumption into real dates so
	 * existing invoices display a sensible range instead of none at all.
	 * Runs once, as part of the version-gated upgrade above.
	 */
	private static function migrate_backfill_invoice_period_dates(): void {
		global $wpdb;
		$invoices_table = self::table_invoices();

		$rows = $wpdb->get_results( "SELECT id, period FROM {$invoices_table} WHERE period_start IS NULL OR period_end IS NULL" );

		$updated = 0;
		foreach ( $rows as $row ) {
			$timestamp = strtotime( $row->period . '-01' );
			if ( false === $timestamp ) {
				continue;
			}

			$wpdb->update(
				$invoices_table,
				[
					'period_start' => gmdate( 'Y-m-01', $timestamp ),
					'period_end'   => gmdate( 'Y-m-t', $timestamp ),
				],
				[ 'id' => $row->id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
			$updated++;
		}

		TR_Logger::info( 'v0.8.1 migration: invoice period dates backfilled', [
			'rows_updated' => $updated,
		] );
	}

	/**
	 * v0.8.6 fixes TR_Families::insert()/update() passing a null program
	 * date through a %s placeholder, which $wpdb->prepare() silently turns
	 * into an empty string — and which a DATE column then just as silently
	 * stores as '0000-00-00' instead of NULL. TR_Invoice_Generator read that
	 * zero date as a real, long-past end date and permanently skipped the
	 * family. This backfills every existing zero date to NULL so those
	 * families bill again; new writes can no longer produce one. Runs once,
	 * as part of the version-gated upgrade above.
	 */
	private static function migrate_zero_program_dates_to_null(): void {
		global $wpdb;
		$families_table = self::table_families();

		$start_updated = $wpdb->query(
			"UPDATE {$families_table} SET program_start_date = NULL WHERE program_start_date = '0000-00-00'"
		);
		$end_updated = $wpdb->query(
			"UPDATE {$families_table} SET program_end_date = NULL WHERE program_end_date = '0000-00-00'"
		);

		TR_Logger::info( 'v0.8.6 migration: zero program dates converted to NULL', [
			'program_start_date_rows' => false !== $start_updated ? (int) $start_updated : 0,
			'program_end_date_rows'   => false !== $end_updated ? (int) $end_updated : 0,
		] );
	}

	/**
	 * v0.9.3 adds course/child_count so a family's package can be matched
	 * automatically when its active child count changes. Every package
	 * created before this ran only has a free-text name like "Applied
	 * Robotics & Coding – 2 siblings" — this parses what it can out of that
	 * name and leaves the rest NULL for an admin to fill in by hand (see
	 * `wp tangnest status`). Runs once, as part of the version-gated
	 * upgrade above.
	 */
	private static function migrate_backfill_course_and_child_count(): void {
		global $wpdb;
		$programs_table = self::table_programs();

		$rows = $wpdb->get_results( "SELECT id, name, course, child_count FROM {$programs_table} WHERE course IS NULL OR course = '' OR child_count IS NULL" );

		$matched      = 0;
		$needs_review = [];

		foreach ( $rows as $row ) {
			$parsed = TR_Programs::parse_name_into_course_and_child_count( $row->name );

			$course      = ( null !== $row->course && '' !== $row->course ) ? $row->course : $parsed['course'];
			$child_count = null !== $row->child_count ? (int) $row->child_count : $parsed['child_count'];

			if ( null === $course || null === $child_count ) {
				$needs_review[] = (int) $row->id;
				continue;
			}

			$wpdb->update(
				$programs_table,
				[ 'course' => $course, 'child_count' => $child_count ],
				[ 'id' => $row->id ],
				[ '%s', '%d' ],
				[ '%d' ]
			);
			$matched++;
		}

		TR_Logger::info( 'v0.9.3 migration: course/child_count backfill', [
			'matched'          => $matched,
			'needs_review'     => count( $needs_review ),
			'needs_review_ids' => $needs_review,
		] );
	}

	/**
	 * v0.10.0 moves pricing off the single default_monthly_fee figure onto
	 * a price-by-child-count table (price_1_child / price_2_children /
	 * price_3_children / price_additional_child — see
	 * TR_Families::calculate_amount()). Every package created before this
	 * ran has exactly one real price, default_monthly_fee, and — for most —
	 * a child_count backfilled by the v0.9.3 migration above; this copies
	 * that one price into the column matching its own child_count and
	 * leaves the other three columns NULL for an admin to fill in by hand.
	 * It never guesses a price a package doesn't already hold, and it
	 * never writes a second time into a column that already has one (safe
	 * to re-run). A package whose child_count is still NULL or 0 — the
	 * v0.9.3 name parser failed on it — is inferred as 1 child (every one
	 * on the live site is, in fact, a single-child package, confirmed by
	 * hand against the real data, not guessed per row) and logged
	 * individually by ID and name so that can be checked by eye.
	 *
	 * Deliberately never touches wp_tr_families — monthly_amount on every
	 * existing family is a frozen snapshot (v0.8.0) and this migration
	 * must never move it, whether or not its package was itself migrated.
	 * Runs once, as part of the version-gated upgrade above.
	 */
	private static function migrate_package_prices_to_price_table(): void {
		global $wpdb;
		$programs_table = self::table_programs();

		$rows = $wpdb->get_results( "SELECT id, name, child_count, default_monthly_fee, price_1_child, price_2_children, price_3_children FROM {$programs_table}" );

		$price_column_by_count = [ 1 => 'price_1_child', 2 => 'price_2_children', 3 => 'price_3_children' ];

		$migrated = 0;
		$inferred = [];
		$skipped  = 0;

		foreach ( $rows as $row ) {
			$child_count = (int) $row->child_count;

			if ( $child_count < 1 || $child_count > 3 ) {
				$child_count = 1;
				$inferred[]  = [ 'id' => (int) $row->id, 'name' => $row->name ];
			}

			$column = $price_column_by_count[ $child_count ];

			if ( null !== $row->$column ) {
				// Already has a price in that slot (safe to re-run) — never
				// overwrite a value that might by now differ from
				// default_monthly_fee.
				$skipped++;
				continue;
			}

			$wpdb->update(
				$programs_table,
				[ 'child_count' => $child_count, $column => $row->default_monthly_fee ],
				[ 'id' => $row->id ],
				[ '%d', '%s' ],
				[ '%d' ]
			);
			$migrated++;
		}

		foreach ( $inferred as $package ) {
			TR_Logger::info( 'v0.10.0 migration: child count inferred as 1', [
				'package_id' => $package['id'],
				'name'       => $package['name'],
			] );
		}

		$incomplete = [];
		foreach ( TR_Programs::get_list( [ 'status' => 'active', 'per_page' => 10000 ] ) as $package ) {
			$missing = TR_Programs::missing_price_labels( $package );
			if ( ! empty( $missing ) ) {
				$incomplete[] = [ 'id' => (int) $package->id, 'name' => $package->name, 'missing' => $missing ];
			}
		}

		TR_Logger::info( 'v0.10.0 migration: package prices copied to price table', [
			'migrated_count'   => $migrated,
			'inferred_count'   => count( $inferred ),
			'already_set_count' => $skipped,
			'incomplete_active_packages' => count( $incomplete ),
			'incomplete_detail' => $incomplete,
		] );
	}

	/**
	 * v0.10.5 replaces the Rwanda-only 07XXXXXXXX phone field with a
	 * plain international one — every number already on file was entered
	 * under the old format and must become the E.164 form the rest of the
	 * code now expects (TR_Notifications::msisdn(), the IremboPay
	 * customer payload, the WhatsApp builders). Converts `0XXXXXXXXX` to
	 * `+250XXXXXXXXX`; a number that already starts with `+` is left
	 * alone (already migrated, or already entered correctly since this
	 * version went live); anything matching neither shape is left alone
	 * and logged by family ID — guessing at a malformed number is worse
	 * than leaving it for the admin to fix by hand. Runs once, as part of
	 * the version-gated upgrade above.
	 */
	private static function migrate_phone_numbers_to_international_format(): void {
		global $wpdb;
		$families_table = self::table_families();

		$families = $wpdb->get_results( "SELECT id, parent_user_id FROM {$families_table}" );

		$converted    = 0;
		$needs_review = [];

		foreach ( $families as $row ) {
			$family_id = (int) $row->id;
			$user_id   = (int) $row->parent_user_id;

			$phone = get_user_meta( $user_id, 'phone_number', true );
			if ( ! is_string( $phone ) || '' === $phone ) {
				continue;
			}

			if ( 0 === strpos( $phone, '+' ) ) {
				continue;
			}

			if ( preg_match( '/^0\d{9}$/', $phone ) ) {
				update_user_meta( $user_id, 'phone_number', '+250' . substr( $phone, 1 ) );
				$converted++;
				continue;
			}

			$needs_review[] = $family_id;
		}

		TR_Logger::info( 'v0.10.5 migration: phone numbers converted to international format', [
			'converted_count'  => $converted,
			'needs_review'     => count( $needs_review ),
			'needs_review_ids' => $needs_review,
		] );
	}

	/**
	 * v0.11.0 — period was never a safe uniqueness key: the daily
	 * generator labels an invoice by the month it happens to run in, a
	 * manually-created one by the month of service, and those two
	 * conventions collided on 26 October, silently blocking thirteen
	 * families' November billing under the old UNIQUE KEY (family_id,
	 * period). dbDelta() never drops an index on its own, so the old
	 * unique key needs its own explicit ALTER TABLE here. Its replacement
	 * is a non-unique index on (family_id, period_start) — non-unique
	 * because family #11 legitimately holds two invoices sharing one
	 * period_start (#28 cancelled, #50 paid), which a unique constraint
	 * could never allow. Runs once, as part of the version-gated upgrade
	 * above.
	 */
	private static function migrate_invoice_period_key(): void {
		global $wpdb;
		$invoices_table = self::table_invoices();

		$indexes     = $wpdb->get_results( "SHOW INDEX FROM {$invoices_table}" );
		$index_names = array_unique( array_map( static function ( $row ) {
			return $row->Key_name;
		}, $indexes ) );

		$had_unique_key   = in_array( 'family_period', $index_names, true );
		$needs_new_index  = ! in_array( 'family_period_start', $index_names, true );

		if ( $had_unique_key ) {
			$wpdb->query( "ALTER TABLE {$invoices_table} DROP INDEX family_period" );
		}

		if ( $needs_new_index ) {
			$wpdb->query( "ALTER TABLE {$invoices_table} ADD INDEX family_period_start (family_id, period_start)" );
		}

		TR_Logger::info( 'v0.11.0 migration: invoice period key replaced', [
			'dropped_unique_family_period'    => $had_unique_key,
			'added_family_period_start_index' => $needs_new_index,
		] );
	}

	/**
	 * v0.11.0 — period is now derived from the month period_end falls in
	 * (an invoice covering 26 Nov – 25 Dec reads "2026-12"), not the month
	 * generation happened to run in. Recomputes every existing row so old
	 * and new invoices read consistently under the new convention.
	 * Deliberately touches only the period column — amount, status,
	 * dates and payment data are never written here. A row with no
	 * period_end (pre-0.8.1, already backfilled by
	 * migrate_backfill_invoice_period_dates()) is left alone rather than
	 * guessed at. Runs once, as part of the version-gated upgrade above.
	 */
	private static function migrate_recompute_invoice_period_labels(): void {
		global $wpdb;
		$invoices_table = self::table_invoices();

		$rows = $wpdb->get_results( "SELECT id, period, period_end FROM {$invoices_table}" );

		$changed = 0;
		foreach ( $rows as $row ) {
			if ( empty( $row->period_end ) ) {
				continue;
			}

			$new_period = gmdate( 'Y-m', strtotime( $row->period_end ) );
			if ( $new_period === $row->period ) {
				continue;
			}

			$wpdb->update(
				$invoices_table,
				[ 'period' => $new_period ],
				[ 'id' => $row->id ],
				[ '%s' ],
				[ '%d' ]
			);
			$changed++;
		}

		TR_Logger::info( 'v0.11.0 migration: invoice period labels recomputed from period_end', [
			'rows_changed' => $changed,
			'rows_total'   => count( $rows ),
		] );
	}

	/**
	 * v0.6.0 makes monthly_amount a calculated figure by default. Every
	 * family that existed before this ran had its amount hand-typed under
	 * the old model — those figures must not be silently overwritten by a
	 * calculation the admin never asked for, so they're all marked custom.
	 * Runs once, as part of the version-gated upgrade above.
	 */
	private static function migrate_existing_family_amounts_to_custom(): void {
		global $wpdb;
		$families_table = self::table_families();

		$updated = $wpdb->query( "UPDATE {$families_table} SET amount_is_custom = 1 WHERE amount_is_custom = 0" );

		TR_Logger::info( 'v0.6.0 migration: existing family amounts marked as custom', [
			'rows_updated' => false !== $updated ? (int) $updated : 0,
		] );
	}

	/**
	 * One-time cleanup, independent of the DB_VERSION gate above since
	 * this isn't a schema change. v0.3.1 cached raw access tokens for 7
	 * days; a site already on 0.3.1+ before upgrading to the fix in 0.3.3
	 * can be carrying a stale tr_access_raw_* transient whose value no
	 * longer matches the family's current token hash. Runs once, guarded
	 * by its own option flag, then never again.
	 */
	private static function cleanup_legacy_access_token_cache(): void {
		$flag = 'tangnest_robotics_legacy_token_cache_cleaned';
		if ( get_option( $flag ) ) {
			return;
		}

		global $wpdb;

		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( '_transient_tr_access_raw_' ) . '%'
		) );
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( '_transient_timeout_tr_access_raw_' ) . '%'
		) );

		update_option( $flag, current_time( 'mysql' ), false );
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$families = self::table_families();
		dbDelta( "CREATE TABLE {$families} (
			id                       BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			parent_user_id           BIGINT(20) UNSIGNED NOT NULL,
			family_type              VARCHAR(20)  NOT NULL DEFAULT 'programme',
			package_id               BIGINT(20) UNSIGNED DEFAULT NULL,
			monthly_amount           DECIMAL(12,2) NOT NULL DEFAULT '0.00',
			months_paid              TINYINT(3)   UNSIGNED NOT NULL DEFAULT 0,
			currency                 VARCHAR(10)  NOT NULL DEFAULT 'RWF',
			billing_day              TINYINT(3)   UNSIGNED DEFAULT NULL,
			program_start_date       DATE         DEFAULT NULL,
			program_end_date         DATE         DEFAULT NULL,
			negotiated_amount            DECIMAL(12,2) DEFAULT NULL,
			negotiated_for_child_count   TINYINT(3)   UNSIGNED DEFAULT NULL,
			negotiated_note               TEXT         DEFAULT NULL,
			status                   VARCHAR(20)  NOT NULL DEFAULT 'active',
			notes                    TEXT         DEFAULT NULL,
			access_token_hash        CHAR(64)     DEFAULT NULL,
			access_token_created     DATETIME     DEFAULT NULL,
			access_token_first_used  DATETIME     DEFAULT NULL,
			access_token_last_used   DATETIME     DEFAULT NULL,
			access_token_use_count   TINYINT(3)   UNSIGNED NOT NULL DEFAULT 0,
			access_token_status      VARCHAR(20)  NOT NULL DEFAULT 'unused',
			access_token_expires     DATETIME     DEFAULT NULL,
			message_token_hash       CHAR(64)     DEFAULT NULL,
			message_token_created    DATETIME     DEFAULT NULL,
			message_token_expires    DATETIME     DEFAULT NULL,
			message_token_last_used  DATETIME     DEFAULT NULL,
			message_token_use_count  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			trial_status             VARCHAR(12)  NOT NULL DEFAULT 'none',
			trial_days               SMALLINT(5)  UNSIGNED DEFAULT NULL,
			trial_ends_at            DATETIME     DEFAULT NULL,
			trial_phone              VARCHAR(20)  DEFAULT NULL,
			trial_reminded_early     TINYINT(1)   NOT NULL DEFAULT 0,
			trial_reminded_last      TINYINT(1)   NOT NULL DEFAULT 0,
			created_at               DATETIME     NOT NULL,
			updated_at               DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY parent_type (parent_user_id, family_type),
			UNIQUE KEY access_token_hash (access_token_hash),
			UNIQUE KEY message_token_hash (message_token_hash),
			KEY status (status),
			KEY package_id (package_id),
			KEY family_type (family_type),
			KEY trial_status (trial_status),
			KEY trial_phone (trial_phone)
		) {$charset};" );

		$students = self::table_students();
		dbDelta( "CREATE TABLE {$students} (
			id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			family_id     BIGINT(20) UNSIGNED NOT NULL,
			first_name    VARCHAR(100) NOT NULL,
			last_name     VARCHAR(100) NOT NULL,
			date_of_birth DATE         DEFAULT NULL,
			school        VARCHAR(150) DEFAULT NULL,
			status        VARCHAR(20)  NOT NULL DEFAULT 'active',
			notes         TEXT         DEFAULT NULL,
			wp_user_id    BIGINT(20) UNSIGNED DEFAULT NULL,
			trial_status         VARCHAR(12) NOT NULL DEFAULT 'none',
			trial_days           SMALLINT(5) UNSIGNED DEFAULT NULL,
			trial_ends_at        DATETIME    DEFAULT NULL,
			trial_reminded_early TINYINT(1)  NOT NULL DEFAULT 0,
			trial_reminded_last  TINYINT(1)  NOT NULL DEFAULT 0,
			created_at    DATETIME     NOT NULL,
			updated_at    DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			KEY family_id (family_id),
			KEY status (status),
			KEY wp_user_id (wp_user_id),
			KEY trial_status (trial_status)
		) {$charset};" );

		$programs = self::table_programs();
		dbDelta( "CREATE TABLE {$programs} (
			id                     BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			name                   VARCHAR(150) NOT NULL,
			duration_months        TINYINT(3)   UNSIGNED NOT NULL DEFAULT 8,
			default_monthly_fee    DECIMAL(12,2) NOT NULL DEFAULT '0.00',
			irembopay_product_code VARCHAR(60)  DEFAULT NULL,
			course                 VARCHAR(150) DEFAULT NULL,
			child_count            TINYINT(3)   UNSIGNED DEFAULT NULL,
			price_1_child          DECIMAL(12,2) DEFAULT NULL,
			price_2_children       DECIMAL(12,2) DEFAULT NULL,
			price_3_children       DECIMAL(12,2) DEFAULT NULL,
			price_additional_child DECIMAL(12,2) DEFAULT NULL,
			start_date             DATE         DEFAULT NULL,
			notes                  TEXT         DEFAULT NULL,
			status                 VARCHAR(20)  NOT NULL DEFAULT 'active',
			package_type           VARCHAR(20)  NOT NULL DEFAULT 'programme',
			show_on_registration   TINYINT(1)   NOT NULL DEFAULT 0,
			camp_start_date        DATE         DEFAULT NULL,
			camp_end_date          DATE         DEFAULT NULL,
			tutor_course_id        BIGINT(20) UNSIGNED DEFAULT NULL,
			show_on_online_form    TINYINT(1)   NOT NULL DEFAULT 0,
			trial_days             SMALLINT(5)  UNSIGNED DEFAULT NULL,
			created_at             DATETIME     NOT NULL,
			updated_at             DATETIME     NOT NULL,
			PRIMARY KEY  (id)
		) {$charset};" );

		$enrollments = self::table_enrollments();
		dbDelta( "CREATE TABLE {$enrollments} (
			id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			student_id   BIGINT(20) UNSIGNED NOT NULL,
			program_id   BIGINT(20) UNSIGNED NOT NULL,
			enrolled_on  DATE         NOT NULL,
			months_total TINYINT(3)   UNSIGNED NOT NULL DEFAULT 8,
			months_paid  TINYINT(3)   UNSIGNED NOT NULL DEFAULT 0,
			status       VARCHAR(20)  NOT NULL DEFAULT 'active',
			created_at   DATETIME     NOT NULL,
			updated_at   DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			KEY student_id (student_id),
			KEY program_id (program_id),
			KEY status (status)
		) {$charset};" );

		$invoices = self::table_invoices();
		dbDelta( "CREATE TABLE {$invoices} (
			id                        BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			family_id                 BIGINT(20) UNSIGNED NOT NULL,
			period                    VARCHAR(7)   NOT NULL,
			period_start              DATE         DEFAULT NULL,
			period_end                DATE         DEFAULT NULL,
			amount                    DECIMAL(12,2) NOT NULL,
			currency                  VARCHAR(10)  NOT NULL DEFAULT 'RWF',
			status                    VARCHAR(20)  NOT NULL DEFAULT 'pending',
			due_date                  DATE         NOT NULL,
			issued_at                 DATETIME     NOT NULL,
			paid_at                   DATETIME     DEFAULT NULL,
			payment_method            VARCHAR(50)  DEFAULT NULL,
			payment_reference         VARCHAR(120) DEFAULT NULL,
			recorded_by               BIGINT(20) UNSIGNED DEFAULT NULL,
			waive_reason              TEXT         DEFAULT NULL,
			student_snapshot          TEXT         DEFAULT NULL,
			irembopay_invoice_number  VARCHAR(120) DEFAULT NULL,
			irembopay_transaction_id  VARCHAR(120) DEFAULT NULL,
			irembopay_expires_at      DATETIME     DEFAULT NULL,
			original_amount           DECIMAL(12,2) DEFAULT NULL,
			amount_edit_reason        TEXT         DEFAULT NULL,
			last_reminder_sent        DATETIME     DEFAULT NULL,
			reminder_count            TINYINT(3)   UNSIGNED NOT NULL DEFAULT 0,
			reminder_stages_sent      VARCHAR(100) DEFAULT NULL,
			created_at                DATETIME     NOT NULL,
			updated_at                DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			KEY family_period_start (family_id, period_start),
			KEY status (status),
			KEY due_date (due_date),
			KEY irembopay_invoice_number (irembopay_invoice_number)
		) {$charset};" );

		$family_events = self::table_family_events();
		dbDelta( "CREATE TABLE {$family_events} (
			id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			family_id    BIGINT(20) UNSIGNED NOT NULL,
			event_type   VARCHAR(40)  NOT NULL,
			summary      VARCHAR(255) NOT NULL,
			old_value    VARCHAR(100) DEFAULT NULL,
			new_value    VARCHAR(100) DEFAULT NULL,
			recorded_by  BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at   DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			KEY family_id (family_id),
			KEY created_at (created_at)
		) {$charset};" );

		$invoice_lines = self::table_invoice_lines();
		dbDelta( "CREATE TABLE {$invoice_lines} (
			id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			invoice_id   BIGINT(20) UNSIGNED NOT NULL,
			student_id   BIGINT(20) UNSIGNED NOT NULL,
			package_id   BIGINT(20) UNSIGNED NOT NULL,
			course_id    BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			description  VARCHAR(255) NOT NULL,
			amount       DECIMAL(12,2) NOT NULL,
			is_trial     TINYINT(1)   NOT NULL DEFAULT 0,
			created_at   DATETIME     NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY invoice_child_package (invoice_id, student_id, package_id),
			KEY student_id (student_id)
		) {$charset};" );
	}
}
