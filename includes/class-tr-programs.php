<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thin $wpdb wrapper over wp_tr_programs — the packages table (v0.8.0).
 * Each row is a course and tier carrying a price table by child count
 * (v0.10.0: price_1_child / price_2_children / price_3_children /
 * price_additional_child), not a single fixed fee for one family size —
 * IremboPay was confirmed not to enforce the registered product amount
 * (`wp tangnest test-product-amount`, v0.9.4), so a package now covers
 * any number of children and pricing lives entirely here, in WordPress.
 * duration_months is only a default for a new family (v0.10.0 — a
 * family's own programme dates are authoritative) and irembopay_
 * product_code is the real, required code for an active package.
 * default_monthly_fee is legacy (pre-v0.10.0) — kept in the schema, no
 * longer read for billing. course and child_count are labels only
 * (v0.10.0 retires the v0.9.3 package-matching they used to drive); a
 * family selects one package and TR_Families::calculate_amount()
 * resolves the live price for its active child count, snapshotting the
 * result into monthly_amount — a later price change here never
 * retroactively alters an existing family's billing.
 */
class TR_Programs {
	const STATUSES = [ 'active', 'inactive' ];

	/**
	 * v0.12.0 — package_type. A 'camp' package is a one-off holiday camp:
	 * its price table is the TOTAL fee for that many children (not a
	 * monthly rate), duration_months is ignored, and camp_start_date /
	 * camp_end_date define it. Same four price columns, same lookup.
	 */
	const TYPE_PROGRAMME = 'programme';
	const TYPE_CAMP      = 'camp';
	const TYPES          = [ self::TYPE_PROGRAMME, self::TYPE_CAMP ];

	/**
	 * Child counts the public registration form can offer a price for —
	 * and so how many child rows it allows. A camp package only has to be
	 * priced for 1–3 to qualify; a 4th+ child needs price_additional_child
	 * or the submission is refused as unpriceable.
	 */
	const REGISTRATION_MAX_CHILDREN = 8;

	/**
	 * child_count 1-3 to its own price column — 4+ is price_3_children
	 * plus price_additional_child per extra child beyond 3, which has no
	 * column of its own (see TR_Families::price_for_child_count()).
	 */
	const PRICE_COLUMN_BY_COUNT = [
		1 => 'price_1_child',
		2 => 'price_2_children',
		3 => 'price_3_children',
	];

	private static function table(): string {
		return TR_DB::table_programs();
	}

	/**
	 * $wpdb->prepare() turns a null against a %s placeholder into an empty
	 * string, not SQL NULL, which a DECIMAL column then rejects or mangles
	 * — same issue TR_Families::date_fragment() exists to avoid for dates.
	 * A price column left blank on the form must land as a real NULL
	 * ("no price set for this count"), never as 0.00 ("free").
	 */
	private static function price_fragment( ?string $value, array &$args ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		$args[] = $value;
		return '%s';
	}

	private static function sanitize_price( $value ): ?string {
		if ( null === $value || '' === trim( (string) $value ) ) {
			return null;
		}
		return number_format( max( 0, (float) $value ), 2, '.', '' );
	}

	public static function insert( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql' );

		$args = [
			sanitize_text_field( $data['name'] ),
			absint( $data['duration_months'] ?? 0 ),
			number_format( (float) ( $data['default_monthly_fee'] ?? 0 ), 2, '.', '' ),
			( $data['irembopay_product_code'] ?? '' ) !== '' ? sanitize_text_field( $data['irembopay_product_code'] ) : null,
			( $data['course'] ?? '' ) !== '' ? sanitize_text_field( $data['course'] ) : null,
			! empty( $data['child_count'] ) ? absint( $data['child_count'] ) : null,
		];

		$price_1_sql = self::price_fragment( self::sanitize_price( $data['price_1_child'] ?? null ), $args );
		$price_2_sql = self::price_fragment( self::sanitize_price( $data['price_2_children'] ?? null ), $args );
		$price_3_sql = self::price_fragment( self::sanitize_price( $data['price_3_children'] ?? null ), $args );
		$price_4_sql = self::price_fragment( self::sanitize_price( $data['price_additional_child'] ?? null ), $args );

		$args[] = ( $data['start_date'] ?? '' ) !== '' ? $data['start_date'] : null;
		$args[] = ( $data['notes'] ?? '' ) !== '' ? sanitize_textarea_field( $data['notes'] ) : null;
		$args[] = in_array( $data['status'] ?? 'active', self::STATUSES, true ) ? $data['status'] : 'active';

		$package_type = $data['package_type'] ?? self::TYPE_PROGRAMME;
		$package_type = in_array( $package_type, self::TYPES, true ) ? $package_type : self::TYPE_PROGRAMME;
		$args[]       = $package_type;
		$args[]       = ! empty( $data['show_on_registration'] ) ? 1 : 0;

		$camp_start_sql = self::date_fragment( self::camp_date( $data['camp_start_date'] ?? null ), $args );
		$camp_end_sql   = self::date_fragment( self::camp_date( $data['camp_end_date'] ?? null ), $args );

		$args[] = $now;
		$args[] = $now;

		$sql = $wpdb->prepare(
			"INSERT INTO " . self::table() . " (name, duration_months, default_monthly_fee, irembopay_product_code, course, child_count, price_1_child, price_2_children, price_3_children, price_additional_child, start_date, notes, status, package_type, show_on_registration, camp_start_date, camp_end_date, created_at, updated_at)
			 VALUES (%s, %d, %s, %s, %s, %d, {$price_1_sql}, {$price_2_sql}, {$price_3_sql}, {$price_4_sql}, %s, %s, %s, %s, %d, {$camp_start_sql}, {$camp_end_sql}, %s, %s)",
			$args
		);
		$wpdb->query( $sql );

		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;
		$now = current_time( 'mysql' );

		$args = [
			sanitize_text_field( $data['name'] ),
			absint( $data['duration_months'] ?? 0 ),
			number_format( (float) ( $data['default_monthly_fee'] ?? 0 ), 2, '.', '' ),
			( $data['irembopay_product_code'] ?? '' ) !== '' ? sanitize_text_field( $data['irembopay_product_code'] ) : null,
			( $data['course'] ?? '' ) !== '' ? sanitize_text_field( $data['course'] ) : null,
			! empty( $data['child_count'] ) ? absint( $data['child_count'] ) : null,
		];

		$price_1_sql = self::price_fragment( self::sanitize_price( $data['price_1_child'] ?? null ), $args );
		$price_2_sql = self::price_fragment( self::sanitize_price( $data['price_2_children'] ?? null ), $args );
		$price_3_sql = self::price_fragment( self::sanitize_price( $data['price_3_children'] ?? null ), $args );
		$price_4_sql = self::price_fragment( self::sanitize_price( $data['price_additional_child'] ?? null ), $args );

		$args[] = ( $data['start_date'] ?? '' ) !== '' ? $data['start_date'] : null;
		$args[] = ( $data['notes'] ?? '' ) !== '' ? sanitize_textarea_field( $data['notes'] ) : null;
		$args[] = in_array( $data['status'] ?? 'active', self::STATUSES, true ) ? $data['status'] : 'active';

		// The v0.12.0 fields keep their stored value when a caller doesn't
		// pass them (the archive row action and the CLI both rebuild a
		// package from a fixed list of keys that predates these columns).
		$existing     = self::get( $id );
		$package_type = $data['package_type'] ?? ( $existing->package_type ?? self::TYPE_PROGRAMME );
		$package_type = in_array( $package_type, self::TYPES, true ) ? $package_type : self::TYPE_PROGRAMME;
		$args[]       = $package_type;
		$args[]       = (int) ( array_key_exists( 'show_on_registration', $data ) ? ! empty( $data['show_on_registration'] ) : ! empty( $existing->show_on_registration ) );

		$camp_start     = array_key_exists( 'camp_start_date', $data ) ? $data['camp_start_date'] : ( $existing->camp_start_date ?? null );
		$camp_end       = array_key_exists( 'camp_end_date', $data ) ? $data['camp_end_date'] : ( $existing->camp_end_date ?? null );
		$camp_start_sql = self::date_fragment( self::camp_date( $camp_start ), $args );
		$camp_end_sql   = self::date_fragment( self::camp_date( $camp_end ), $args );

		$args[] = $now;
		$args[] = $id;

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET name = %s, duration_months = %d, default_monthly_fee = %s, irembopay_product_code = %s, course = %s, child_count = %d,
			 price_1_child = {$price_1_sql}, price_2_children = {$price_2_sql}, price_3_children = {$price_3_sql}, price_additional_child = {$price_4_sql},
			 start_date = %s, notes = %s, status = %s, package_type = %s, show_on_registration = %d, camp_start_date = {$camp_start_sql}, camp_end_date = {$camp_end_sql},
			 updated_at = %s WHERE id = %d",
			$args
		);

		return false !== $wpdb->query( $sql );
	}

	/**
	 * Same NULL-keyword approach as price_fragment() — a DATE column fed
	 * an empty string through %s stores '0000-00-00', not NULL.
	 */
	private static function date_fragment( ?string $value, array &$args ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		$args[] = $value;
		return '%s';
	}

	private static function camp_date( $value ): ?string {
		return ( null !== $value && '' !== $value && '0000-00-00' !== $value ) ? (string) $value : null;
	}

	/**
	 * "15 to 26 Dec" (same month), "28 Dec to 8 Jan" (across months),
	 * "28 Dec 2026 to 8 Jan 2027" (across years). Empty when either date
	 * is unset.
	 */
	public static function format_date_range( $start, $end, bool $long_month = false ): string {
		if ( empty( $start ) || empty( $end ) || '0000-00-00' === $start || '0000-00-00' === $end ) {
			return '';
		}

		$s = strtotime( $start );
		$e = strtotime( $end );
		if ( false === $s || false === $e ) {
			return '';
		}

		$month = $long_month ? 'F' : 'M';
		$to    = ' ' . __( 'to', 'tangnest-robotics' ) . ' ';

		if ( gmdate( 'Y', $s ) !== gmdate( 'Y', $e ) ) {
			return date_i18n( "j {$month} Y", $s ) . $to . date_i18n( "j {$month} Y", $e );
		}

		if ( gmdate( 'm', $s ) === gmdate( 'm', $e ) ) {
			return date_i18n( 'j', $s ) . $to . date_i18n( "j {$month}", $e );
		}

		return date_i18n( "j {$month}", $s ) . $to . date_i18n( "j {$month}", $e );
	}

	/**
	 * v0.12.2 — the ONE place that decides whether a package is offered on
	 * the public registration form. Returns the reasons it is NOT (empty
	 * array = it qualifies), so the Packages screen can tell admin exactly
	 * what is missing instead of leaving a ticked box silently inert.
	 *
	 * A package qualifies when it is active, ticked for the form, fully
	 * priced for 1–3 children, and carries its own IremboPay product code.
	 * Not read any more: package_type and the camp_* date columns (a camp
	 * is a label on a family, not a kind of product — they stay in the
	 * table, untouched, but nothing consults them here).
	 */
	public static function registration_blockers( object $package ): array {
		$blockers = [];

		if ( 'active' !== ( $package->status ?? '' ) ) {
			$blockers[] = __( 'package is not active', 'tangnest-robotics' );
		}

		$missing = self::missing_price_labels( $package );
		if ( ! empty( $missing ) ) {
			/* translators: %s: comma-separated list of missing counts */
			$blockers[] = sprintf( __( 'price missing for %s', 'tangnest-robotics' ), implode( ', ', $missing ) );
		}

		if ( empty( $package->irembopay_product_code ) ) {
			$blockers[] = __( 'no IremboPay product code', 'tangnest-robotics' );
		}

		return $blockers;
	}

	public static function qualifies_for_registration( object $package ): bool {
		return ! empty( $package->show_on_registration ) && empty( self::registration_blockers( $package ) );
	}

	/**
	 * Every package currently on the public form, by name. The one list
	 * both the form's dropdown and the submit handler's re-check use — a
	 * submitted package ID is never trusted on its own.
	 */
	public static function get_registration_packages(): array {
		$packages = self::get_list( [
			'status'   => 'active',
			'orderby'  => 'name',
			'per_page' => 200,
		] );

		return array_values( array_filter( $packages, [ __CLASS__, 'qualifies_for_registration' ] ) );
	}

	// ------------------------------------------------- online course form (v0.13.0)

	/**
	 * Stores the two online-form columns. Separate from insert()/update() on
	 * purpose: those two never touch these columns, so every existing caller
	 * (the archive row action, the CLI) keeps whatever is stored. The flag is
	 * its OWN column — show_on_registration belongs to the camp form.
	 */
	public static function set_online_settings( int $id, bool $show_on_online_form, int $tutor_course_id, int $trial_days = 0 ): bool {
		global $wpdb;

		$args = [ $show_on_online_form ? 1 : 0 ];
		$course_sql = 'NULL';
		if ( $tutor_course_id > 0 ) {
			$course_sql = '%d';
			$args[]     = $tutor_course_id;
		}
		// v0.14.0: NULL (not 0) means "no trial"; anything over the ceiling is clamped, never stored.
		$trial_sql = 'NULL';
		if ( $trial_days > 0 ) {
			$trial_sql = '%d';
			$args[]    = min( $trial_days, TR_Online_Trials::MAX_TRIAL_DAYS );
		}
		$args[] = current_time( 'mysql' );
		$args[] = $id;
		TR_Course_Gate::forget();

		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE " . self::table() . " SET show_on_online_form = %d, tutor_course_id = {$course_sql}, trial_days = {$trial_sql}, updated_at = %s WHERE id = %d",
			$args
		) );
	}

	/**
	 * Why a package is NOT offered on the online course form (empty = it
	 * qualifies). Active, product code, fully priced for 1–4 children
	 * (price_additional_child is the 4th), and a Tutor course set.
	 */
	public static function online_blockers( object $package ): array {
		$blockers = [];

		if ( 'active' !== ( $package->status ?? '' ) ) {
			$blockers[] = __( 'package is not active', 'tangnest-robotics' );
		}

		$missing = self::missing_price_labels( $package );
		if ( null === ( $package->price_additional_child ?? null ) ) {
			$missing[] = __( '4 children (the additional-child price)', 'tangnest-robotics' );
		}
		if ( ! empty( $missing ) ) {
			/* translators: %s: comma-separated list of missing counts */
			$blockers[] = sprintf( __( 'price missing for %s', 'tangnest-robotics' ), implode( ', ', $missing ) );
		}

		if ( empty( $package->irembopay_product_code ) ) {
			$blockers[] = __( 'no IremboPay product code', 'tangnest-robotics' );
		}

		if ( empty( $package->tutor_course_id ) ) {
			$blockers[] = __( 'no Tutor course set', 'tangnest-robotics' );
		}

		return $blockers;
	}

	public static function qualifies_for_online( object $package ): bool {
		return ! empty( $package->show_on_online_form ) && empty( self::online_blockers( $package ) );
	}

	/** Every package on the online course form — the form's list and the submit handler's re-check. */
	public static function get_online_packages(): array {
		$packages = self::get_list( [
			'status'   => 'active',
			'orderby'  => 'name',
			'per_page' => 200,
		] );

		return array_values( array_filter( $packages, [ __CLASS__, 'qualifies_for_online' ] ) );
	}

	/**
	 * The dates a self-registered family gets: today, to today plus the
	 * package's duration — one month when the package has none (duration
	 * is optional since v0.10.0). Month arithmetic clamps to the last day
	 * of a shorter month (31 Jan + 1 month = 28/29 Feb, not 3 March).
	 *
	 * @return array{0:string,1:string} [ start, end ] as Y-m-d.
	 */
	public static function registration_dates( object $package, string $today ): array {
		$months = self::has_duration( $package ) ? (int) $package->duration_months : 1;

		return [ $today, self::add_months( $today, $months ) ];
	}

	public static function add_months( string $date, int $months ): string {
		$d      = new DateTimeImmutable( $date );
		$day    = (int) $d->format( 'j' );
		$first  = $d->modify( 'first day of this month' )->modify( '+' . $months . ' months' );
		$target = min( $day, (int) $first->format( 't' ) );

		return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $target )->format( 'Y-m-d' );
	}

	public static function has_duration( object $package ): bool {
		return (int) $package->duration_months > 0;
	}

	/**
	 * The price for 1, 2 or 3 children, straight from the matching column —
	 * NULL when that slot was never filled in. 4+ is handled by the caller
	 * (TR_Families::price_for_child_count()), which also needs
	 * price_additional_child and the 3-child base together.
	 */
	public static function price_for_count( object $package, int $child_count ): ?float {
		if ( $child_count < 1 || $child_count > 3 ) {
			return null;
		}

		$column = self::PRICE_COLUMN_BY_COUNT[ $child_count ];
		return null !== $package->$column ? (float) $package->$column : null;
	}

	/**
	 * Which of the three required price slots are empty, in a form fit
	 * to print — "1 child", "2 children", "3 children". Used by the
	 * Packages screen, `wp tangnest status`'s "incomplete pricing"
	 * section, and the v0.10.0 migration's own log line.
	 *
	 * price_additional_child is deliberately NOT one of these three
	 * (v0.10.2) — it's optional, not missing: plenty of packages
	 * legitimately never see a fourth child, and flagging every one of
	 * them as "incomplete" would be noise. A family that actually needs
	 * it and doesn't have one is a real problem, but a package-level one,
	 * not this one — see TR_CLI_Command's "Families that cannot be
	 * priced" section in `wp tangnest status`, which only fires when it
	 * actually bites.
	 */
	public static function missing_price_labels( object $package ): array {
		$missing = [];

		if ( null === $package->price_1_child ) {
			$missing[] = __( '1 child', 'tangnest-robotics' );
		}
		if ( null === $package->price_2_children ) {
			$missing[] = __( '2 children', 'tangnest-robotics' );
		}
		if ( null === $package->price_3_children ) {
			$missing[] = __( '3 children', 'tangnest-robotics' );
		}

		return $missing;
	}

	/**
	 * "65,000 / 120,000 / 155,000 / +30,000" — the compact price-table
	 * column on the Packages list. A missing slot shows as "—" rather than
	 * being skipped, so the position (which count it's for) is never
	 * ambiguous.
	 */
	public static function price_table_summary( object $package ): string {
		$fmt = static function ( $value ) {
			return null !== $value ? number_format( (float) $value, 0 ) : '—';
		};

		return sprintf(
			'%s / %s / %s / +%s',
			$fmt( $package->price_1_child ),
			$fmt( $package->price_2_children ),
			$fmt( $package->price_3_children ),
			$fmt( $package->price_additional_child )
		);
	}

	/**
	 * Refused by the caller (TR_Packages_Page) whenever family_count() is
	 * non-zero — this method itself does not re-check, same as every other
	 * delete primitive in this codebase leaves its precondition to the
	 * caller. Archiving (status = inactive) is the recommended action for
	 * a package that already has families on it.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM " . self::table() . " WHERE id = %d", [ $id ] ) );
	}

	/**
	 * Every family on the package, programme or camp alike — this guards
	 * package deletion, so it must not let a camp package with camp
	 * families look unused.
	 */
	public static function family_count( int $id ): int {
		return TR_Families::count( [ 'package_id' => $id, 'family_type' => TR_Families::TYPE_ANY ] );
	}

	/**
	 * family_count() of all packages in one statement, and how many of those
	 * families are active. @return array<int, array{all:int, active:int}> by package id.
	 */
	public static function family_counts(): array {
		global $wpdb;

		$out = [];
		foreach ( (array) $wpdb->get_results( 'SELECT package_id, status, COUNT(*) AS n FROM ' . TR_DB::table_families() . ' WHERE package_id IS NOT NULL GROUP BY package_id, status' ) as $row ) {
			$id                    = (int) $row->package_id;
			$out[ $id ]            = $out[ $id ] ?? [ 'all' => 0, 'active' => 0 ];
			$out[ $id ]['all']    += (int) $row->n;
			$out[ $id ]['active'] += 'active' === $row->status ? (int) $row->n : 0;
		}

		return $out;
	}

	/** id => row, only while a CSV file is made: see TR_Admin_Table::export(). */
	public static ?array $at_hand = null;

	public static function get( int $id ): ?object {
		if ( isset( self::$at_hand[ $id ] ) ) {
			return self::$at_hand[ $id ];
		}

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table() . " WHERE id = %d", [ $id ] ) );

		return $row ?: null;
	}

	/** The packages that families of this type are on, by name. */
	public static function used_by( string $family_type ): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			'SELECT DISTINCT p.* FROM ' . TR_DB::table_programs() . ' p
			 INNER JOIN ' . TR_DB::table_families() . ' f ON f.package_id = p.id
			 WHERE ' . TR_Families::type_clause( $family_type, 'f.family_type' ) . '
			 ORDER BY p.name ASC'
		);
	}

	public static function get_list( array $args = [] ): array {
		global $wpdb;

		$args = wp_parse_args( $args, [
			'status'   => '',
			'search'   => '',
			'orderby'  => 'name',
			'order'    => 'ASC',
			'per_page' => 20,
			'page'     => 1,
		] );

		$allowed_orderby = [ 'name', 'duration_months', 'default_monthly_fee', 'start_date', 'status', 'created_at', 'id', 'camp_start_date' ];
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'name';
		$order           = 'DESC' === strtoupper( $args['order'] ) ? 'DESC' : 'ASC';

		[ $where_sql, $params ] = self::build_where( $args );

		$per_page = max( 1, absint( $args['per_page'] ) );
		$offset   = ( max( 1, absint( $args['page'] ) ) - 1 ) * $per_page;
		$params[] = $per_page;
		$params[] = $offset;

		$sql = "SELECT * FROM " . self::table() . " WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	public static function count( array $args = [] ): int {
		global $wpdb;

		[ $where_sql, $params ] = self::build_where( $args );
		$sql = "SELECT COUNT(*) FROM " . self::table() . " WHERE {$where_sql}";

		return (int) $wpdb->get_var( empty( $params ) ? $sql : $wpdb->prepare( $sql, $params ) );
	}

	private static function build_where( array $args ): array {
		global $wpdb;

		$where  = [ '1=1' ];
		$params = [];

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['package_type'] ) && in_array( $args['package_type'], self::TYPES, true ) ) {
			$where[]  = 'package_type = %s';
			$params[] = $args['package_type'];
		}

		if ( ! empty( $args['search'] ) ) {
			$where[]  = 'name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
		}

		return [ implode( ' AND ', $where ), $params ];
	}

	/**
	 * Used to warn on both the Programs screen (per row) and the Settings
	 * screen (a single summary notice) — an active program with no code of
	 * its own can only take online payments if the global default is set.
	 */
	public static function has_active_without_product_code(): bool {
		global $wpdb;

		$count = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . self::table() . " WHERE status = %s AND (irembopay_product_code IS NULL OR irembopay_product_code = '')",
			[ 'active' ]
		) );

		return (int) $count > 0;
	}

	/**
	 * Parses a free-text package name like "Applied Robotics & Coding – 2
	 * siblings" into its course and child count (v0.9.3). Course is
	 * whatever precedes the first dash (em, en, or plain hyphen); child
	 * count comes from "one child" (→ 1) or a leading digit before
	 * "sibling(s)". Either half that doesn't match is left null so the
	 * caller can flag the package for manual review rather than guess.
	 */
	public static function parse_name_into_course_and_child_count( string $name ): array {
		$course    = null;
		$remainder = $name;

		if ( preg_match( '/^(.*?)\s*[\x{2013}\x{2014}-]\s*(.*)$/u', $name, $matches ) ) {
			$course    = '' !== trim( $matches[1] ) ? trim( $matches[1] ) : null;
			$remainder = $matches[2];
		}

		$child_count = null;
		if ( preg_match( '/\bone\s+child\b/i', $remainder ) ) {
			$child_count = 1;
		} elseif ( preg_match( '/(\d+)\s*sibling/i', $remainder, $count_matches ) ) {
			$child_count = (int) $count_matches[1];
		}

		return [ 'course' => $course, 'child_count' => $child_count ];
	}
}
