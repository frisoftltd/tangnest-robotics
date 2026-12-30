<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thin $wpdb wrapper over wp_tr_students.
 */
class TR_Students {
	const STATUSES = [ 'active', 'withdrawn', 'archived' ];

	private static function table(): string {
		return TR_DB::table_students();
	}

	public static function insert( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql' );

		$sql = $wpdb->prepare(
			"INSERT INTO " . self::table() . " (family_id, first_name, last_name, date_of_birth, school, status, notes, created_at, updated_at)
			 VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s)",
			[
				absint( $data['family_id'] ),
				sanitize_text_field( $data['first_name'] ),
				sanitize_text_field( $data['last_name'] ),
				( $data['date_of_birth'] ?? '' ) !== '' ? $data['date_of_birth'] : null,
				( $data['school'] ?? '' ) !== '' ? sanitize_text_field( $data['school'] ) : null,
				in_array( $data['status'] ?? 'active', self::STATUSES, true ) ? $data['status'] : 'active',
				( $data['notes'] ?? '' ) !== '' ? sanitize_textarea_field( $data['notes'] ) : null,
				$now,
				$now,
			]
		);
		$result = $wpdb->query( $sql );

		// A failed INSERT leaves insert_id at whatever the last successful
		// insert on this connection produced — report 0, never that stale id.
		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * v0.13.0 — links a child to their WordPress user (online-course
	 * registration). Its own method so update(), which rewrites a fixed list
	 * of columns, can never clear the link.
	 */
	public static function set_wp_user_id( int $id, int $wp_user_id ): bool {
		global $wpdb;

		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE " . self::table() . " SET wp_user_id = %d, updated_at = %s WHERE id = %d",
			[ $wp_user_id, current_time( 'mysql' ), $id ]
		) );
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;
		$now = current_time( 'mysql' );

		$sql = $wpdb->prepare(
			"UPDATE " . self::table() . " SET first_name = %s, last_name = %s, date_of_birth = %s, school = %s, status = %s, notes = %s, updated_at = %s WHERE id = %d",
			[
				sanitize_text_field( $data['first_name'] ),
				sanitize_text_field( $data['last_name'] ),
				( $data['date_of_birth'] ?? '' ) !== '' ? $data['date_of_birth'] : null,
				( $data['school'] ?? '' ) !== '' ? sanitize_text_field( $data['school'] ) : null,
				in_array( $data['status'] ?? 'active', self::STATUSES, true ) ? $data['status'] : 'active',
				( $data['notes'] ?? '' ) !== '' ? sanitize_textarea_field( $data['notes'] ) : null,
				$now,
				$id,
			]
		);

		return false !== $wpdb->query( $sql );
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table() . " WHERE id = %d", [ $id ] ) );

		return $row ?: null;
	}

	public static function get_list( array $args = [] ): array {
		global $wpdb;

		$args = wp_parse_args( $args, [
			'family_id' => 0,
			'status'    => '',
			'search'    => '',
			'orderby'   => 'first_name',
			'order'     => 'ASC',
			'per_page'  => 20,
			'page'      => 1,
		] );

		$allowed_orderby = [ 'first_name', 'last_name', 'family_id', 'status', 'created_at', 'id' ];
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'first_name';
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

	/**
	 * Part of TR_Families::delete_with_dependents() — called after
	 * TR_Enrollments::delete_by_family(), which still needs these rows in
	 * place to join against.
	 */
	public static function delete_by_family( int $family_id ): int {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM " . self::table() . " WHERE family_id = %d", [ $family_id ] ) );

		return (int) $wpdb->rows_affected;
	}

	private static function build_where( array $args ): array {
		global $wpdb;

		$where  = [ '1=1' ];
		$params = [];

		if ( ! empty( $args['family_id'] ) ) {
			$where[]  = 'family_id = %d';
			$params[] = absint( $args['family_id'] );
		}

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['search'] ) ) {
			$where[]  = '(first_name LIKE %s OR last_name LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		return [ implode( ' AND ', $where ), $params ];
	}
}
