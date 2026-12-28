<?php
/**
 * Standalone test for "Add a child" (v0.15.0) -- run directly with
 * `php tests/test-add-child.php`, no WordPress bootstrap. Exits non-zero on any
 * failure. Runs the REAL plugin classes against a small in-memory database that
 * understands the plugin's own statements, and stops on any statement it does not know.
 * Every name, email and phone number here is made up.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ROOT', dirname( __DIR__ ) . '/' );
define( 'DAY_IN_SECONDS', 86400 ); define( 'HOUR_IN_SECONDS', 3600 ); define( 'MINUTE_IN_SECONDS', 60 );
define( 'TANGNEST_ROBOTICS_PLUGIN_URL', 'http://example.test/plugin/' );
define( 'TANGNEST_ROBOTICS_VERSION', '0.15.0' ); define( 'TANGNEST_ROBOTICS_DB_VERSION', '0.15.0' );

// ------------------------------------------------------------ WP stand-ins
class DieCalled extends Exception {}
class WP_Error { private string $m; public function __construct( $c = '', $m = '' ) { $this->m = $m; } public function get_error_message() { return $this->m; } }
class WP_User { public $ID = 0; public $user_email = ''; public $user_login = ''; public $display_name = ''; public $first_name = ''; public $role = 'subscriber'; }

function current_time( $t ) { return [ 'mysql' => '2026-12-11 09:00:00', 'Y-m-d' => '2026-12-11', 'Y-m' => '2026-12' ][ $t ] ?? time(); }
function current_datetime() { return new DateTimeImmutable( '2026-12-11 09:00:00' ); }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_textarea_field( $v ) { return trim( (string) $v ); }
function sanitize_email( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_user( $v, $s = false ) { return preg_replace( '/[^a-z0-9_]/i', '', (string) $v ); }
function remove_accents( $s ) { return $s; }
function wp_unslash( $v ) { return $v; }
function is_email( $v ) { return filter_var( $v, FILTER_VALIDATE_EMAIL ) ? $v : false; }
function email_exists( $e ) { foreach ( $GLOBALS['USERS'] as $u ) { if ( strtolower( $u->user_email ) === strtolower( $e ) ) { return $u->ID; } } return false; }
function username_exists( $n ) { foreach ( $GLOBALS['USERS'] as $u ) { if ( $u->user_login === $n ) { return $u->ID; } } return false; }
function wp_salt( $s = '' ) { return 'test-salt-' . $s; }
function __( $t, $d = '' ) { return $t; } function _n( $a, $b, $n, $d = '' ) { return 1 === $n ? $a : $b; }
function esc_html__( $t, $d = '' ) { return htmlspecialchars( $t ); } function esc_html_e( $t, $d = '' ) { echo htmlspecialchars( $t ); }
function esc_attr__( $t, $d = '' ) { return htmlspecialchars( $t ); } function esc_attr_e( $t, $d = '' ) { echo htmlspecialchars( $t ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t ); } function esc_attr( $t ) { return htmlspecialchars( (string) $t ); }
function esc_url( $t ) { return $t; } function esc_js( $t ) { return addslashes( (string) $t ); }
function wp_kses_post( $t ) { return $t; }
function selected( $a, $b ) { echo (string) $a === (string) $b ? 'selected="selected"' : ''; }
function checked( $a, $b = true ) { echo $a == $b ? 'checked="checked"' : ''; }
function date_i18n( $f, $t ) { return gmdate( $f ?: 'Y-m-d', $t ); }
function get_option( $n, $d = false ) { return $GLOBALS['OPTIONS'][ $n ] ?? $d; }
function update_option( $n, $v, $a = true ) { $GLOBALS['OPTIONS'][ $n ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['TRANSIENTS'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['TRANSIENTS'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['TRANSIENTS'][ $k ] ); return true; }
function get_permalink( $id = 0 ) { return 'http://example.test/dashboard/'; }
function home_url( $p = '' ) { return 'http://example.test' . $p; } function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }
function add_query_arg( $k, $v = '', $u = '' ) { if ( is_array( $k ) ) { $u = (string) $v; $q = http_build_query( $k ); } else { $q = "$k=$v"; } return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . $q; }
function wp_login_url( $r = '' ) { return 'http://example.test/wp-login.php?redirect_to=' . rawurlencode( $r ); }
function wp_nonce_url( $u, $a ) { return $u . '&_wpnonce=good'; }
function wp_nonce_field( $a, $n ) { echo '<input type="hidden" name="' . $n . '" value="good">'; }
function wp_verify_nonce( $n, $a ) { return 'good' === $n ? 1 : false; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_parse_args( $a, $d = [] ) { return array_merge( $d, (array) $a ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_insert_user( $d ) {
	if ( ! empty( $GLOBALS['FAIL_USER'] ) ) { return new WP_Error( 'x', 'made-up failure' ); }
	$u = new WP_User(); $u->ID = ++$GLOBALS['NEXT_USER'];
	foreach ( [ 'user_email', 'user_login', 'display_name', 'first_name', 'role' ] as $k ) { $u->$k = $d[ $k ] ?? ''; }
	$GLOBALS['USERS'][ $u->ID ] = $u; $GLOBALS['PASSWORDS'][ $u->ID ] = $d['user_pass'];
	return $u->ID;
}
function get_userdata( $id ) { return $GLOBALS['USERS'][ (int) $id ] ?? false; }
function get_user_meta( $id, $k, $s = false ) { return $GLOBALS['USERMETA'][ $id ][ $k ] ?? ''; }
function update_user_meta( $id, $k, $v ) { $GLOBALS['USERMETA'][ $id ][ $k ] = $v; return true; }
function delete_user_meta( $id, $k ) { unset( $GLOBALS['USERMETA'][ $id ][ $k ] ); return true; }
function clean_user_cache( $id ) {}
function get_current_user_id() { return $GLOBALS['ME']; } function is_user_logged_in() { return $GLOBALS['ME'] > 0; }
function wp_get_current_user() { return get_userdata( $GLOBALS['ME'] ) ?: new WP_User(); }
function user_can( $u, $c ) { $u = $u instanceof WP_User ? $u : get_userdata( $u ); return $u && 'editor' === $u->role; }
function current_user_can( $c ) { return false; }
function is_page( $id = 0 ) { return true; } function is_admin() { return false; }
function get_post_type( $id ) { return 'courses'; } function get_bloginfo() { return 'Tangnest'; } function has_shortcode() { return false; }
function wp_login_form( $a = [] ) { echo 'LOGIN FORM'; }
function nocache_headers() {}
function add_action( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['ACTIONS'][ $h ][] = $cb; }
function add_filter() {} function apply_filters( $h, $v ) { return $v; } function add_shortcode() {} function wp_enqueue_style() {} function wp_register_style() {}
function do_action( $h, ...$a ) { foreach ( $GLOBALS['ACTIONS'][ $h ] ?? [] as $cb ) { $cb( ...$a ); } }
function wp_mail( ...$a ) { return true; }

class TR_Logger {
	public static function info( $m, $c = [] ) { $GLOBALS['LOG'][] = $m . json_encode( $c ); }
	public static function warning( $m, $c = [] ) { self::info( $m, $c ); } public static function error( $m, $c = [] ) { self::info( $m, $c ); } public static function debug( $m, $c = [] ) { self::info( $m, $c ); }
}
class TR_Notifications { public static function send( string $to, string $s, string $b ): bool { $GLOBALS['MAIL'][] = [ $to, $s, $b ]; return true; } public static function maybe_send_welcome_email( ...$a ) { return true; } }
class TR_Message_Tokens { public static function get_or_generate_url( $i ) { return 'http://example.test/p/tok'; } public static function get_or_generate( $i ) { return 'tok'; } }
class TR_Parent_Dashboard {
	const OPTION_PAGE_ID = 'dash';
	public static function get_url(): string { return 'http://example.test/dashboard/'; } public static function consume_token_login_notice( $i ) { return false; } public static function just_paid() { return false; } public static function consume_dead_token_notice( ...$a ) { return false; } public static function build_access_url( $t ) { return 'http://example.test/p/' . $t; }
}
class TR_IremboPay_Settings { public static function is_enabled() { return true; } public static function parents_can_pay() { return true; } public static function test_label_html() { return ''; } public static function is_test_mode() { return false; } public static function is_live_paused() { return false; } }
class TR_Payment {
	public static function is_payable( $i ) { return in_array( $i->status, [ 'pending', 'overdue' ], true ); } public static function parents_can_pay( $i ) { return self::is_payable( $i ); }
	public static function payment_page_url( int $id ) { return 'http://example.test/dashboard/?tr_pay=' . $id; } public static function clear_hold( $i ) {}
}

/** Only the enrollment calls the plugin makes. Rows live in the fake database's wp_posts. */
class Fake_Tutor {
	public int $max = 0;
	private function rows( $c ) { return array_filter( db()->t['wp_posts'] ?? [], static fn( $r ) => (int) $r->post_parent === (int) $c ); }
	public function get_course_settings( $c, $k ) { return $this->max; }
	public function count_enrolled_users_by_course( $c ) { return count( array_filter( $this->rows( $c ), static fn( $r ) => 'completed' === $r->post_status ) ); }
	public function is_enrolled( $c, $u, $done = true ) { foreach ( $this->rows( $c ) as $r ) { if ( (int) $r->post_author === (int) $u && ( ! $done || 'completed' === $r->post_status ) ) { return (object) [ 'ID' => $r->id ]; } } return false; }
	public function do_enroll( $c, $o, $u, $f = true ) { return db()->add( 'wp_posts', [ 'post_type' => 'tutor_enrolled', 'post_parent' => $c, 'post_author' => $u, 'post_status' => 'completed' ] ); }
	public function cancel_course_enrol( $c, $u, $s = '' ) { foreach ( $this->rows( $c ) as $r ) { if ( (int) $r->post_author === (int) $u ) { $r->post_status = $s; } } }
	public function update_enrollments( $s, array $ids, $h = true ) { foreach ( $ids as $id ) { db()->t['wp_posts'][ $id ]->post_status = $s; } return true; }
}
function tutor_utils() { return $GLOBALS['TUTOR']; }

/** Tables in memory. Reads the plugin's real statements; anything it cannot read is an error, never a silent pass. */
class Memory_DB {
	public $prefix = 'wp_'; public $posts = 'wp_posts'; public $options = 'wp_options'; public $users = 'wp_users'; public $usermeta = 'wp_usermeta';
	public $insert_id = 0; public $rows_affected = 0; public $t = []; public $next = []; public $fail_on = ''; private $saved = null;
	const DEFAULTS = [ 'wp_tr_families' => [ 'trial_status' => 'none', 'trial_ends_at' => null, 'trial_days' => null, 'trial_phone' => null, 'trial_reminded_early' => 0, 'trial_reminded_last' => 0, 'negotiated_amount' => null ], 'wp_tr_invoices' => [ 'original_amount' => null, 'paid_at' => null, 'payment_method' => null, 'irembopay_invoice_number' => null ], 'wp_tr_students' => [ 'wp_user_id' => null ] ];
	public function add( string $table, array $row ): int { $id = $this->next[ $table ] = ( $this->next[ $table ] ?? 0 ) + 1; $this->t[ $table ][ $id ] = (object) ( [ 'id' => $id ] + $row + ( self::DEFAULTS[ $table ] ?? [] ) ); return $id; }
	public function prepare( $q, $args = [] ) { $args = (array) $args; $i = 0; return preg_replace_callback( '/%[sd]/', static function ( $m ) use ( $args, &$i ) { $v = $args[ $i++ ] ?? null; return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'"; }, $q ); }
	public function esc_like( $s ) { return $s; }
	private static function value( string $v ) { $v = trim( $v ); return 'NULL' === $v ? null : ( "'" === $v[0] ? stripslashes( substr( $v, 1, -1 ) ) : ( is_numeric( $v ) ? $v : self::unknown( $v ) ) ); }
	private static function unknown( string $sql ) { throw new Error( 'The test database does not know: ' . $sql ); }
	private static function parts( string $s, string $by ): array { preg_match_all( "/(?:'(?:\\\\.|[^'\\\\])*'|\\([^()]*\\)|(?!{$by})[\\s\\S])+/", $s, $m ); return array_map( static fn( $p ) => preg_replace( '/^AND /', '', trim( $p ) ), $m[0] ); }
	private function where( string $where ): callable {
		$tests = [];
		foreach ( self::parts( $where, ' AND ' ) as $c ) {
			if ( '1=1' === str_replace( ' ', '', $c ) ) { continue; }
			if ( preg_match( '/^(?:\w+\.)?(\w+) (=|<>|<=) (.+)$/s', $c, $m ) ) { $v = self::value( $m[3] ); $tests[] = static fn( $r ) => [ '=' => (string) $r->{$m[1]} === (string) $v, '<>' => (string) $r->{$m[1]} !== (string) $v, '<=' => $r->{$m[1]} <= $v ][ $m[2] ]; }
			elseif ( preg_match( '/^(?:\w+\.)?(\w+) IN \((.+)\)$/s', $c, $m ) ) { $v = array_map( [ self::class, 'value' ], explode( ',', $m[2] ) ); $tests[] = static fn( $r ) => in_array( (string) $r->{$m[1]}, $v, true ); }
			else { self::unknown( $where ); }
		}
		return static function ( $r ) use ( $tests ) { foreach ( $tests as $t ) { if ( ! $t( $r ) ) { return false; } } return true; };
	}
	public function get_results( $sql ) {
		$sql = trim( preg_replace( '/\s+/', ' ', $sql ) );
		if ( preg_match( '/^SELECT l\.\*, i\.status AS invoice_status FROM .* WHERE i\.family_id = (\d+) ORDER BY l\.id ASC$/', $sql, $m ) ) {
			$out = [];
			foreach ( $this->t['wp_tr_invoice_lines'] ?? [] as $l ) { $i = $this->t['wp_tr_invoices'][ $l->invoice_id ] ?? null; if ( $i && $i->family_id == $m[1] ) { $c = clone $l; $c->invoice_status = $i->status; $out[] = $c; } }
			return $out;
		}
		if ( 0 === strpos( $sql, 'SELECT i.* FROM wp_tr_invoices i' ) && strpos( $sql, 'l.id IS NULL' ) ) {
			return array_values( array_filter( $this->t['wp_tr_invoices'] ?? [], fn( $i ) => 'online' === $this->t['wp_tr_families'][ $i->family_id ]->family_type && 'cancelled' !== $i->status && ! in_array( $i->id, array_map( static fn( $l ) => (int) $l->invoice_id, $this->t['wp_tr_invoice_lines'] ?? [] ), true ) ) );
		}
		if ( ! preg_match( '/^SELECT (.+?) FROM (\w+)(?: WHERE (.+?))?(?: ORDER BY (?:\w+\.)?(\w+)(?: (ASC|DESC))?(?:, .+?)?)?(?: LIMIT (\d+)(?: OFFSET (\d+))?)?( FOR UPDATE)?$/', $sql, $m ) || false !== strpos( $sql, 'JOIN' ) || false !== strpos( $sql, 'GROUP BY' ) ) { self::unknown( $sql ); }
		$rows = array_values( array_filter( $this->t[ $m[2] ] ?? [], empty( $m[3] ) ? static fn() => true : $this->where( $m[3] ) ) );
		if ( ! empty( $m[4] ) ) { $k = 'ID' === $m[4] ? 'id' : $m[4]; usort( $rows, static fn( $a, $b ) => ( 'DESC' === ( $m[5] ?? '' ) ? -1 : 1 ) * ( $a->$k <=> $b->$k ) ); }
		if ( ! empty( $m[6] ) ) { $rows = array_slice( $rows, (int) ( $m[7] ?? 0 ), (int) $m[6] ); }
		if ( 'COUNT(*)' === $m[1] ) { return [ (object) [ 'n' => count( $rows ) ] ]; }
		return array_map( static function ( $r ) { $r = clone $r; $r->ID = $r->id; return $r; }, $rows );
	}
	public function get_row( $sql ) { return $this->get_results( $sql )[0] ?? null; }
	public function get_var( $sql ) { $r = $this->get_row( $sql ); if ( null === $r ) { return null; } preg_match( '/^SELECT (\w+)/', $sql, $m ); return $r->n ?? $r->{$m[1]}; }
	public function query( $sql ) {
		$sql = trim( preg_replace( '/\s+/', ' ', $sql ) ); $this->rows_affected = 0;
		if ( 'START TRANSACTION' === $sql ) { $this->saved = unserialize( serialize( [ $this->t, $GLOBALS['USERS'], $GLOBALS['USERMETA'] ] ) ); return 1; }
		if ( 'COMMIT' === $sql ) { $this->saved = null; return 1; }
		if ( 'ROLLBACK' === $sql ) { [ $this->t, $GLOBALS['USERS'], $GLOBALS['USERMETA'] ] = $this->saved; $GLOBALS['ROLLBACKS'] = ( $GLOBALS['ROLLBACKS'] ?? 0 ) + 1; return 1; }
		if ( '' !== $this->fail_on && false !== strpos( $sql, $this->fail_on ) ) { return false; }
		if ( 0 === strpos( $sql, 'SELECT' ) ) { return count( $this->get_results( $sql ) ); }
		if ( preg_match( '/^INSERT (IGNORE )?INTO (\w+) \(([^)]+)\) VALUES \((.*)\)$/', $sql, $m ) ) {
			$row  = array_combine( array_map( 'trim', explode( ',', $m[3] ) ), array_map( [ self::class, 'value' ], self::parts( $m[4], ',' ) ) );
			$keys = [ 'wp_options' => [ 'option_name' ], 'wp_tr_families' => [ 'parent_user_id', 'family_type' ], 'wp_tr_invoice_lines' => [ 'invoice_id', 'student_id', 'package_id' ] ][ $m[2] ] ?? [];
			foreach ( $keys ? $this->t[ $m[2] ] ?? [] : [] as $r ) { if ( array_map( static fn( $k ) => (string) $r->$k, $keys ) === array_map( static fn( $k ) => (string) $row[ $k ], $keys ) ) { return $m[1] ? 0 : false; } }
			$this->insert_id = $this->add( $m[2], $row ); $this->rows_affected = 1; return 1;
		}
		if ( preg_match( '/^UPDATE wp_options SET option_value = (\d+) WHERE option_name = \'([^\']+)\' AND CAST\(option_value AS UNSIGNED\) <= (\d+)$/', $sql, $m ) ) {
			foreach ( $this->t['wp_options'] ?? [] as $r ) { if ( $r->option_name === $m[2] && (int) $r->option_value <= (int) $m[3] ) { $r->option_value = $m[1]; $this->rows_affected++; } } return $this->rows_affected;
		}
		if ( 0 === strpos( $sql, 'DELETE FROM wp_options WHERE (option_name LIKE' ) ) { return 0; }
		if ( preg_match( '/^UPDATE (\w+) SET (.+?) WHERE (.+)$/', $sql, $m ) ) {
			$test = $this->where( $m[3] );
			foreach ( $this->t[ $m[1] ] ?? [] as $r ) {
				if ( ! $test( $r ) ) { continue; }
				foreach ( self::parts( $m[2], ',' ) as $set ) { [ $k, $v ] = array_map( 'trim', explode( '=', $set, 2 ) ); $r->$k = preg_match( "/^{$k} \\+ (.+)$/", $v, $p ) ? (string) ( $r->$k + self::value( $p[1] ) ) : self::value( $v ); }
				$this->rows_affected++;
			}
			return $this->rows_affected;
		}
		if ( preg_match( '/^DELETE FROM (\w+) WHERE (.+)$/', $sql, $m ) ) { $test = $this->where( $m[2] ); foreach ( $this->t[ $m[1] ] ?? [] as $id => $r ) { if ( $test( $r ) ) { unset( $this->t[ $m[1] ][ $id ] ); $this->rows_affected++; } } return $this->rows_affected; }
		self::unknown( $sql );
	}
}

foreach ( [ 'db', 'programs', 'families', 'students', 'invoices', 'family-events', 'camps', 'camp-registration', 'invoice-lines', 'online', 'online-registration', 'online-trials', 'online-add-child' ] as $f ) { require_once ROOT . "includes/class-tr-$f.php"; }

$failures = 0; $passes = 0;
function check( bool $ok, string $label ): void { global $failures, $passes; if ( $ok ) { $passes++; echo "PASS: $label\n"; } else { $failures++; echo "FAIL: $label\n"; } }
function db(): Memory_DB { return $GLOBALS['wpdb']; }
function rows( string $t ): array { return array_values( db()->t[ "wp_tr_$t" ] ?? [] ); }

/** A clean site with one online package (47,500 / 85,000 / 120,000, further children 35,000). */
function site( array $package = [] ): void {
	$GLOBALS['wpdb'] = new Memory_DB(); $GLOBALS['TUTOR'] = new Fake_Tutor(); $GLOBALS['NEXT_USER'] = 100; $GLOBALS['ME'] = 0; $GLOBALS['ACTIONS'] = [];
	foreach ( [ 'USERS', 'USERMETA', 'PASSWORDS', 'MAIL', 'LOG', 'TRANSIENTS' ] as $k ) { $GLOBALS[ $k ] = []; }
	$GLOBALS['ROLLBACKS'] = 0; $GLOBALS['FAIL_USER'] = false; $_POST = []; $_GET = [];
	$GLOBALS['OPTIONS'] = [ 'dash' => 5, TR_Online::OPTION => [ 'enabled' => 1, 'page_id' => 6, 'notify_email' => 'office@example.test' ], TR_Camp_Registration::OPTION => [ 'enabled' => 1, 'notify_email' => 'camps@example.test' ], TR_Invoice_Lines::UPGRADE_OPTION => [ 'ok' => true ] ];
	db()->add( 'wp_tr_programs', $package + [ 'name' => 'Online (made up)', 'status' => 'active', 'duration_months' => 3, 'package_type' => 'programme', 'show_on_online_form' => 1, 'show_on_registration' => 0, 'tutor_course_id' => 9, 'trial_days' => 0, 'irembopay_product_code' => 'PC-1', 'price_1_child' => '47500.00', 'price_2_children' => '85000.00', 'price_3_children' => '120000.00', 'price_additional_child' => '35000.00' ] );
	add_action( 'tr_invoice_paid', [ 'TR_Online', 'on_invoice_paid' ] );
}
function parent_account( string $login = 'parent' ): int { $id = wp_insert_user( [ 'user_login' => $login, 'user_email' => "$login@example.test", 'user_pass' => 'x', 'display_name' => "Parent $login" ] ); update_user_meta( $id, 'phone_number', '+2507880000' . $id % 100 ); return $id; }
/** Goes through the public registration code. Returns the parent's user id, signed in. */
function family( int $children, bool $trial = false ): int {
	$kids = []; for ( $i = 1; $i <= $children; $i++ ) { $kids[] = [ 'first_name' => "Kid$i", 'last_name' => 'Test', 'email' => '' ]; }
	$n = $GLOBALS['NEXT_USER'];
	$r = TR_Online_Registration::process( [ 'first_name' => 'Ada', 'last_name' => 'Test', 'email' => "p$n@example.test", 'phone' => '+250788123' . $n, 'package_id' => 1, 'consent' => true, 'trial_terms' => $trial, 'children' => $kids ] );
	if ( $r['errors'] ) { throw new Error( json_encode( $r['errors'] ) ); }
	return $GLOBALS['ME'] = $r['user_id'];
}
function wp_set_current_user( $id ) {} function wp_set_auth_cookie( ...$a ) {}
function wp_generate_password( $n = 12, $a = true, $b = false ) { return str_repeat( 'x', $n ); }
function open_tab(): void { ( function () { $p = new ReflectionProperty( 'TR_Online_Add_Child', 'state' ); $p->setAccessible( true ); $p->setValue( null, [] ); } )(); }
function dashboard(): string { ob_start(); include ROOT . 'templates/parent-dashboard.php'; return ob_get_clean(); }
/** One page view as the parent: the handler, then the dashboard. */
function page( array $post = [], array $get = [] ): string { open_tab(); $_POST = $post; $_GET = $get; $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET'; TR_Online_Add_Child::maybe_handle(); $h = dashboard(); $_POST = $_GET = []; return $h; }
function hidden( string $html, string $name ): string { return preg_match( '/name="' . $name . '" value="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1] ) : ''; }
function ask( string $first = 'New', array $o = [] ): array { return $o + [ 'tr_add_child_form' => 'online', 'tr_add_child_step' => 'price', 'tr_add_child_nonce' => 'good', 'child_first_name' => $first, 'child_last_name' => 'Kid', 'consent' => '1' ]; }
function yes( string $html, string $first = 'New', array $o = [] ): array { return $o + [ 'tr_add_child_step' => 'confirm', 'tr_add_child_token' => hidden( $html, 'tr_add_child_token' ), 'tr_add_child_quote' => hidden( $html, 'tr_add_child_quote' ) ] + ask( $first ); }
function a_minute_later(): void { foreach ( db()->t['wp_options'] ?? [] as $r ) { if ( 0 === strpos( $r->option_name, 'tr_add_child_lock_' ) ) { $r->option_value = (string) ( time() - 61 ); } } }
function size(): array { return [ count( $GLOBALS['USERS'] ), count( rows( 'students' ) ), count( rows( 'invoices' ) ), count( rows( 'invoice_lines' ) ), count( rows( 'families' ) ) ]; }
function grew( array $before ): array { return array_map( static fn( $a, $b ) => $a - $b, size(), $before ); }
/** Course access per child, by first name. */
function access(): array { $o = []; foreach ( rows( 'students' ) as $s ) { $o[ $s->first_name ] = 'none'; foreach ( db()->t['wp_posts'] ?? [] as $p ) { if ( (int) $p->post_author === (int) $s->wp_user_id ) { $o[ $s->first_name ] = $p->post_status; } } } return $o; }
function pay( int $id ): void { TR_Invoices::mark_paid( $id, [ 'payment_method' => 'cash' ] ); }
function trial_status(): string { return rows( 'families' )[0]->trial_status; }
const CONTACT = 'We cannot add this child online. Please contact Tangnest';

// ============================================================================
// 1. Price: the two worked examples, and when there is no price
// ============================================================================
site(); family( 1 ); $b = size();
$h = page( ask( 'Second' ) );
check( false !== strpos( $h, '37,500 RWF' ) && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'price: 2nd child 37,500 (total 85,000); showing it creates nothing' );
$h = page( yes( $h, 'Second' ) );
check( [ 1, 1, 1, 1, 0 ] === grew( $b ) && '37500.00' === rows( 'invoices' )[1]->amount, 'price: the 2nd child\'s invoice is 37,500' );
a_minute_later(); $h = page( yes( page( ask( 'Third' ) ), 'Third' ) );
check( '35000.00' === rows( 'invoices' )[2]->amount && 120000.0 === (float) array_sum( array_column( rows( 'invoices' ), 'amount' ) ), 'price: the 3rd child\'s invoice is 35,000 (total 120,000), with the earlier ones still unpaid' );
check( '120000.00' === number_format( (float) rows( 'families' )[0]->monthly_amount, 2, '.', '' ), 'the family\'s total follows' );
a_minute_later(); page( yes( page( ask( 'Fourth' ) ), 'Fourth' ) ); a_minute_later(); $b = size(); $h = page( [], [ 'tr_add_child' => 'online' ] );
check( 4 === $b[1] && false !== strpos( $h, CONTACT ) && false === strpos( $h, 'tr_add_child_nonce' ), 'limit: the 4th child works, for a 5th there is only the contact message' );
$h = page( ask( 'Fifth' ) ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false !== strpos( $h, CONTACT ), 'limit: a 5th child sent by hand creates nothing' );

site(); family( 2 ); TR_Invoices::edit_amount( 1, 60000, 'Goodwill' ); check( false !== strpos( page( ask() ), '35,000 RWF' ), 'price: a staff discount on the first invoice is ignored' );
site( [ 'price_2_children' => null ] ); db()->t['wp_tr_programs'][1]->price_2_children = '85000.00'; family( 1 ); db()->t['wp_tr_programs'][1]->price_2_children = null; $b = size();
check( false !== strpos( page( ask() ), CONTACT ) && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'no price for that many children: contact Tangnest, nothing created' );
site(); family( 1 ); db()->t['wp_tr_programs'][1]->price_2_children = '47500.00'; check( false !== strpos( page( ask() ), CONTACT ), 'a price of zero: contact Tangnest' );
site(); family( 1 ); db()->t['wp_tr_invoices'][1]->status = 'cancelled'; check( false !== strpos( page( ask() ), CONTACT ), 'a child on a cancelled invoice only: contact Tangnest' );
site(); family( 1 ); db()->t['wp_tr_invoices'][1]->status = 'waived'; check( false !== strpos( page( ask() ), '37,500 RWF' ), 'a waived invoice counts as invoiced' );
site(); family( 1 ); $GLOBALS['OPTIONS'][ TR_Invoice_Lines::UPGRADE_OPTION ] = [ 'ok' => false ]; check( false !== strpos( page( ask() ), CONTACT ), 'upgrade check not in order: "Add a child" is off' );

// ============================================================================
// 2. Confirm: once, together, or not at all
// ============================================================================
site(); family( 1 ); $GLOBALS['MAIL'] = []; $GLOBALS['LOG'] = []; $b = size(); $form = yes( page( ask() ) ); $h = page( $form ); $kid = max( array_keys( $GLOBALS['USERS'] ) ); $pw = $GLOBALS['PASSWORDS'][ $kid ];
check( false !== strpos( $h, $pw ) && false !== strpos( $h, $GLOBALS['USERS'][ $kid ]->user_login ) && false !== strpos( $h, 'Pay now' ), 'answer: username, password and Pay now' );
$to = array_column( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[2], $pw ) ), 0 );
check( [ get_userdata( $GLOBALS['ME'] )->user_email ] === array_values( $to ) && in_array( 'office@example.test', array_column( $GLOBALS['MAIL'], 0 ), true ), 'email: the password goes to the parent only; the office is told without it' );
check( false === strpos( implode( '', $GLOBALS['LOG'] ) . json_encode( $GLOBALS['USERMETA'] ) . json_encode( db()->t ), $pw ), 'the password is not in the log or the database' );
$consent = get_user_meta( $kid, TR_Online::META_CONSENT ); check( $consent['parent_user_id'] === $GLOBALS['ME'] && TR_Online::settings()['consent_text'] === $consent['text'] && '2026-12-11 09:00:00' === $consent['date'], 'consent: date, exact wording and parent are saved with the child' );
$h = page( $form ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ) && false !== strpos( $h, 'already sent' ) && false === strpos( $h, $pw ), 'double submission: the second creates nothing and does not show the password' );
a_minute_later(); $h = page( $form ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ) && false !== strpos( $h, 'already sent' ), 'refresh after more than a minute: still nothing' );
site(); family( 1 ); $one = yes( page( ask( 'One' ) ), 'One' ); $two = yes( page( ask( 'Two' ) ), 'Two' ); page( $one ); $b = size(); $h = page( $two );
check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'two tabs: the second is refused' );
$h = page( ask( 'Two' ) ); $h = page( yes( $h, 'Two' ) ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false !== strpos( $h, 'wait one minute' ), 'lock: a new form within the minute has to wait' );
a_minute_later(); page( yes( $h, 'Two' ) ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ), 'lock: after a minute it works' );
site(); family( 1 ); $b = size(); $f = yes( page( ask() ) );
page( [ 'tr_add_child_nonce' => 'bad' ] + $f ); page( [ 'tr_add_child_token' => 'x' ] + $f ); page( [ 'tr_add_child_token' => str_repeat( 'a', 32 ) . '.' . time() . '.' . str_repeat( 'b', 32 ) ] + $f ); page( [ 'consent' => '' ] + $f ); page( [ 'child_first_name' => '' ] + $f );
check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'wrong nonce, forged code, no consent or no name: nothing is created' );
db()->t['wp_tr_programs'][1]->price_2_children = '90000.00'; $h = page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false !== strpos( $h, '42,500 RWF' ) && false !== strpos( $h, 'have changed' ), 'the price changed in between: the new price is shown, nothing created' );
foreach ( [ 'INSERT IGNORE INTO wp_tr_invoice_lines', 'INSERT INTO wp_tr_invoices', 'INSERT INTO wp_tr_students' ] as $bad ) {
	site(); family( 1 ); $f = yes( page( ask() ) ); $b = size(); $GLOBALS['MAIL'] = []; db()->fail_on = $bad; $h = page( $f );
	check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && 1 === $GLOBALS['ROLLBACKS'] && [] === $GLOBALS['MAIL'] && false !== strpos( $h, 'nothing was saved' ), "failure at \"$bad\": everything is taken back, no email" );
}
db()->fail_on = ''; page( yes( $h ) ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ), 'after a failure the parent can press Confirm again at once' );

// ============================================================================
// 3. Each invoice opens only its own children
// ============================================================================
site(); family( 2 ); page( yes( page( ask() ) ) );
pay( 1 ); check( [ 'Kid1' => 'completed', 'Kid2' => 'completed', 'New' => 'none' ] === access(), 'paying invoice 1 opens its two children only' );
site(); family( 2 ); page( yes( page( ask() ) ) );
pay( 2 ); check( [ 'Kid1' => 'none', 'Kid2' => 'none', 'New' => 'completed' ] === access(), 'paying invoice 2 opens the new child only' );
$h = page(); check( 1 === substr_count( $h, '?tr_pay=1"' ) && false === strpos( $h, '?tr_pay=2"' ) && false !== strpos( $h, 'Kid1 Test, Kid2 Test' ), 'dashboard: a card per invoice with its children, Pay now on the unpaid one only' );

// ============================================================================
// 4. Free trial
// ============================================================================
site( [ 'trial_days' => 8 ] ); family( 1, true ); $end = rows( 'families' )[0]->trial_ends_at; $h = page( ask() );
check( false !== strpos( $h, 'as part of your free trial' ), 'running trial: the parent is told the child joins' ); page( yes( $h ) );
check( 'completed' === access()['New'] && substr( $end, 0, 10 ) === rows( 'invoices' )[1]->due_date && '1' === (string) rows( 'invoice_lines' )[1]->is_trial, 'running trial: open at once, same last day' );
pay( 1 ); check( 'active' === trial_status(), 'one trial invoice paid, one not: the trial goes on' );
TR_Online_Trials::run( '2027-01-15' ); check( 'suspended' === trial_status() && [ 'Kid1' => 'completed', 'New' => 'cancelled' ] === access(), 'end of grace: only the child on the unpaid invoice is paused' );
pay( 2 ); check( 'converted' === trial_status() && 'completed' === access()['New'] && 2 === count( db()->t['wp_posts'] ), 'the last trial invoice paid: open again (the same enrollment), trial finished' );
$h = page( ask( 'Later' ) ); a_minute_later(); page( yes( $h, 'Later' ) ); check( 'none' === access()['Later'] && 'converted' === trial_status(), 'finished trial: the next child is pay-first' );
site( [ 'trial_days' => 8 ] ); family( 1, true ); page( yes( page( ask() ) ) ); pay( 2 ); check( 'active' === trial_status(), 'the other way round: paying only the 2nd does not end the trial either' ); pay( 1 ); check( 'converted' === trial_status(), 'both paid: finished' );
site( [ 'trial_days' => 8 ] ); family( 1, true ); $GLOBALS['TUTOR']->max = 1; $h = page( ask() ); page( yes( $h ) ); check( false !== strpos( $h, 'places are full' ) && 'none' === access()['New'] && '0' === (string) rows( 'invoice_lines' )[1]->is_trial, 'running trial, full course: pay first' );
pay( 1 ); check( 'converted' === trial_status() && 'none' === access()['New'], 'a pay-first invoice does not keep the trial open' );
site( [ 'trial_days' => 8 ] ); family( 1, true ); TR_Online_Trials::run( '2027-01-15' ); page( yes( page( ask() ) ) ); check( 'none' === access()['New'] && 'suspended' === trial_status(), 'paused trial: pay first' ); pay( 2 ); check( [ 'Kid1' => 'cancelled', 'New' => 'completed' ] === access() && 'suspended' === trial_status(), 'paused trial: paying for the new child opens the new child only' );

// ============================================================================
// 5. Who sees the button, and who may add
// ============================================================================
site(); $GLOBALS['ME'] = parent_account(); $h = page();
check( 1 === preg_match( '#<div class="tr-dashboard__cards">\s*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a>\s*</div>#', $h ), 'no family: the grid holds only the button' );
$b = size(); $h = page( ask( 'New', [ 'package_id' => '1' ] ) ); page( yes( $h, 'New', [ 'package_id' => '1' ] ) ); check( [ 1, 1, 1, 1, 1 ] === grew( $b ) && '47500.00' === rows( 'invoices' )[0]->amount, 'no family: online family, child and invoice (47,500) are created together' );
db()->t['wp_tr_students'] = []; $h = page(); check( 1 === preg_match( '#<div class="tr-dashboard__cards">\s*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a>\s*</div>#', $h ), 'a family with no children: the grid is printed with only the button' );
site(); family( 2 ); $h = page(); check( 1 === preg_match( '#<div class="tr-dashboard__cards">.*Kid2.*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a>\s*</div>#s', $h ) && 1 === substr_count( $h, 'tr-dashboard__add-child' ), 'the button is the last item of the children list, once' );
$f = yes( page( ask() ) ); $b = size(); $me = $GLOBALS['ME'];
$GLOBALS['ME'] = (int) rows( 'students' )[0]->wp_user_id; $h = page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false === strpos( $h, 'add-child' ), 'a child\'s account: no button, and a sent form creates nothing' );
$GLOBALS['ME'] = wp_insert_user( [ 'user_login' => 'ed', 'user_email' => 'ed@example.test', 'user_pass' => 'x', 'role' => 'editor' ] ); $b = size(); $h = page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false === strpos( $h, 'add-child' ), 'staff without a family: no button, nothing created' );
$GLOBALS['ME'] = parent_account( 'other' ); $b = size(); page( [ 'family_id' => '1', 'parent_user_id' => (string) $me, 'package_id' => '1' ] + $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'another parent cannot use the form, whatever family it names' );
$GLOBALS['ME'] = 0; page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'signed out: nothing' );

// ============================================================================
// 6. Programme and camp families: a request, nothing created
// ============================================================================
foreach ( [ 'programme' => 'office@example.test', 'camp' => 'camps@example.test' ] as $type => $office ) {
	site(); $GLOBALS['ME'] = parent_account(); $fid = TR_Families::insert( [ 'parent_user_id' => $GLOBALS['ME'], 'family_type' => $type, 'package_id' => 1, 'monthly_amount' => 85000, 'billing_day' => 5, 'status' => 'active' ] );
	TR_Students::insert( [ 'family_id' => $fid, 'first_name' => 'Here', 'last_name' => 'Kid', 'status' => 'active' ] ); $b = size(); $before = serialize( rows( 'families' ) );
	$h = page( [], [ 'tr_add_child' => 'request' ] ); check( false !== strpos( $h, 'name="notes"' ) && false === strpos( $h, 'name="consent"' ), "$type: the button opens the short request form" );
	$f = [ 'tr_add_child_form' => 'request', 'tr_add_child_nonce' => 'good', 'tr_add_child_token' => hidden( $h, 'tr_add_child_token' ), 'child_first_name' => 'Wish', 'child_last_name' => 'Kid', 'notes' => "Nine\nyears <b>old</b>" ]; $h = page( $f );
	check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && $before === serialize( rows( 'families' ) ) && false !== strpos( $h, 'Thank you, Tangnest will contact you' ), "$type: nothing is created or changed, the parent is thanked" );
	check( 1 === count( $GLOBALS['MAIL'] ) && $office === $GLOBALS['MAIL'][0][0] && false !== strpos( $GLOBALS['MAIL'][0][2], 'Wish Kid' ) && false !== strpos( $GLOBALS['MAIL'][0][2], 'Nine years old' ), "$type: one email to the notification address" );
	check( [ 'child_requested' ] === array_column( rows( 'family_events' ), 'event_type' ), "$type: one family event" ); page( $f ); check( 1 === count( $GLOBALS['MAIL'] ), "$type: a refresh sends no second email" );
}

// ============================================================================
// 7. Staff
// ============================================================================
site(); family( 1 ); $GLOBALS['MAIL'] = []; $b = size(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'Staff', 'last_name' => 'Kid' ] ], 1 ); $kid = max( array_keys( $GLOBALS['USERS'] ) ); $pw = $GLOBALS['PASSWORDS'][ $kid ];
check( '' === $r['error'] && 2 === $r['invoice_id'] && [ 1, 1, 1, 1, 0 ] === grew( $b ) && '37500.00' === rows( 'invoices' )[1]->amount, 'staff: exactly one invoice, 37,500, one account, one line' );
$to = array_values( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[2], $pw ) ) ); check( 1 === count( $to ) && get_userdata( $GLOBALS['ME'] )->user_email === $to[0][0], 'staff: the credentials email goes to the parent, once' );
check( false === strpos( json_encode( $r ), $pw ) && 'staff, for the parent' === get_user_meta( $kid, TR_Online::META_CONSENT )['source'], 'staff: the password is not handed back; the consent says staff recorded it' );
$b = size(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'Staff', 'last_name' => 'Kid' ] ], 1 ); check( '' !== $r['error'] && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'staff: a double click creates nothing more' );
a_minute_later(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'S3', 'last_name' => 'Kid' ], [ 'first_name' => 'S4', 'last_name' => 'Kid' ] ], 1 ); check( [ 2, 2, 1, 2, 0 ] === grew( $b ) && '70000.00' === rows( 'invoices' )[2]->amount, 'staff: two children at once share one invoice (70,000) with two lines' );
$_POST = []; check( '' !== TR_Online_Add_Child::staff_consent_error() && '' !== TR_Online_Add_Child::staff_error( TR_Families::get( 1 ), [ [ 'first_name' => 'S5', 'last_name' => 'Kid' ] ] ), 'staff: the consent box is required, and a 5th child is refused' );

// ============================================================================
// 8. Returning parents, families per type, upgrade
// ============================================================================
site(); $me = family( 1 ); $b = size(); $r = TR_Online_Registration::process( [ 'first_name' => 'A', 'last_name' => 'B', 'email' => get_userdata( $me )->user_email, 'phone' => '+250788123999', 'package_id' => 1, 'consent' => true, 'children' => [ [ 'first_name' => 'K', 'last_name' => 'B', 'email' => '' ] ] ] );
check( true === $r['known_email'] && 'This email already has an account. Please sign in to add a child.' === $r['errors']['email'] && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'signed out with a known email: clear message, nothing created' );
check( 0 === TR_Families::insert( [ 'parent_user_id' => $me, 'family_type' => 'online', 'monthly_amount' => 1, 'status' => 'active' ] ) || 1 === count( rows( 'families' ) ), 'one online family per parent' );
TR_Families::insert( [ 'parent_user_id' => $me, 'family_type' => 'programme', 'monthly_amount' => 1, 'billing_day' => 3, 'status' => 'active' ] );
check( [ 'online', 'programme' ] === array_column( TR_Families::get_all_by_user( $me ), 'family_type' ) && 'online' === TR_Families::get_by_user( $me )->family_type && 1 === (int) TR_Families::get_online_by_user( $me )->id, 'a parent may have a family of another type; get_by_user() still gives the first' );
site(); family( 2 ); family( 1 ); family( 1 ); db()->t['wp_tr_invoice_lines'] = []; db()->t['wp_tr_students'][3]->first_name = 'Renamed'; TR_Invoices::edit_amount( 1, 60000, 'Goodwill' );
$r = TR_Invoice_Lines::backfill(); $lines = array_map( static fn( $l ) => [ (int) $l->invoice_id, (float) $l->amount ], rows( 'invoice_lines' ) );
check( [ 'matched' => 2, 'unmatched' => 1, 'errors' => 0 ] === $r && [ [ 1, 47500.0 ], [ 1, 37500.0 ], [ 3, 47500.0 ] ] === $lines, 'upgrade: lines for clear cases, from the amount before discount; a changed name is left for staff' );
$again = TR_Invoice_Lines::backfill(); check( 0 === $again['matched'] && 3 === count( rows( 'invoice_lines' ) ) && [ 2 ] === array_column( TR_Invoice_Lines::unmatched(), 'id' ), 'upgrade: a second run changes nothing' );
pay( 2 ); check( 'completed' === access()['Renamed'], 'upgrade: paying an invoice without lines still opens the course, as before' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
