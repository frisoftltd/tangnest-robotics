<?php
/**
 * Standalone regression test for holiday camps (v0.12.0) — run directly
 * with `php tests/test-camps.php`, no WordPress bootstrap needed. Exits
 * non-zero on any failure.
 *
 * Unlike the other tests this one runs the REAL TR_Families, TR_Programs,
 * TR_Invoices, TR_Students, TR_Family_Events, TR_Camps and
 * TR_Camp_Registration against a recording fake $wpdb, so what it asserts
 * on is the SQL and the control flow the plugin actually produces:
 *
 *   - the structural separation: every family list/count and every
 *     invoice aggregate is scoped through billing_type() by default, and
 *     a camp family is written with billing_day NULL and never touched
 *     by months_paid / billing-anchor logic;
 *   - which camp packages qualify for the public form;
 *   - the abuse protections (honeypot, time check, nonce, rate limit)
 *     and what each does;
 *   - validation, including the "existing email" refusal;
 *   - one transaction, committed once, or rolled back entirely.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'TANGNEST_ROBOTICS_PLUGIN_URL', 'http://example.test/wp-content/plugins/tangnest-robotics/' );
define( 'TANGNEST_ROBOTICS_VERSION', '0.12.0' );

// ------------------------------------------------------------ WP stand-ins

$GLOBALS['OPTIONS']    = [];
$GLOBALS['TRANSIENTS'] = [];
$GLOBALS['USERMETA']   = [];
$GLOBALS['EMAILS']     = [ 'taken@example.com' => 3 ];
$GLOBALS['CALLS']      = [];

class RedirectCalled extends Exception {
	public string $url;
	public function __construct( string $url ) { $this->url = $url; parent::__construct( $url ); }
}
class DieCalled extends Exception {}
class WP_Error {
	private string $m;
	public function __construct( $code = '', $message = '' ) { $this->m = $message; }
	public function get_error_message() { return $this->m; }
}
class WP_User {
	public $ID = 77; public $user_email = 'new@example.com'; public $display_name = 'Ada Lovelace'; public $first_name = 'Ada';
}

function current_time( $type ) {
	return [ 'mysql' => '2026-12-11 09:00:00', 'Y-m-d' => '2026-12-11', 'Y-m' => '2026-12', 'j' => '11' ][ $type ] ?? time();
}
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_textarea_field( $v ) { return trim( (string) $v ); }
function sanitize_email( $v ) { return trim( (string) $v ); }
function sanitize_user( $v, $strict = false ) { return preg_replace( '/[^a-z0-9_]/i', '', (string) $v ); }
function wp_unslash( $v ) { return $v; }
function is_email( $v ) { return (bool) filter_var( $v, FILTER_VALIDATE_EMAIL ) ? $v : false; }
function email_exists( $e ) { return $GLOBALS['EMAILS'][ $e ] ?? false; }
function username_exists( $u ) { return false; }
function wp_generate_password( $n = 12, $a = true, $b = false ) { return str_repeat( 'x', $n ); }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function __( $t, $d = 'default' ) { return $t; }
function esc_html__( $t, $d = 'default' ) { return $t; }
function date_i18n( $fmt, $ts ) { return gmdate( $fmt, $ts ); }
function get_option( $n, $d = false ) { return $GLOBALS['OPTIONS'][ $n ] ?? $d; }
function update_option( $n, $v, $a = true ) { $GLOBALS['OPTIONS'][ $n ] = $v; return true; }
function get_transient( $k ) { $t = $GLOBALS['TRANSIENTS'][ $k ] ?? null; return $t ? $t[0] : false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['TRANSIENTS'][ $k ] = [ $v, $ttl ]; return true; }
function get_permalink( $id = 0 ) { return 'http://example.test/camps/'; }
function home_url( $p = '' ) { return 'http://example.test' . $p; }
function add_query_arg( $k, $v, $url = '' ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $k . '=' . $v; }
function wp_safe_redirect( $url ) { throw new RedirectCalled( $url ); }
function wp_die( $msg = '', $title = '', $args = [] ) { throw new DieCalled( (string) $msg ); }
function wp_verify_nonce( $n, $a ) { return 'good-nonce' === $n ? 1 : false; }
function wp_insert_user( $data ) {
	$GLOBALS['CALLS']['wp_insert_user'][] = $data;
	return $GLOBALS['FAIL_USER'] ?? false ? new WP_Error( 'x', 'user failed' ) : 77;
}
function update_user_meta( $id, $k, $v ) { $GLOBALS['USERMETA'][ $id ][ $k ] = $v; return true; }
function clean_user_cache( $id ) { $GLOBALS['CALLS']['clean_user_cache'][] = $id; }
function get_userdata( $id ) { return new WP_User(); }
function wp_set_current_user( $id ) { $GLOBALS['CALLS']['signed_in'][] = $id; }
function wp_set_auth_cookie( $id, $remember = false ) { $GLOBALS['CALLS']['auth_cookie'][] = $id; }
function is_user_logged_in() { return false; }
function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }
function esc_html( $t ) { return htmlspecialchars( (string) $t ); }
function esc_url( $t ) { return $t; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, (array) $args ); }
function add_shortcode() {}
function add_action() {}

class TR_Logger {
	public static function info( $m, $c = [] ) { $GLOBALS['LOG'][] = [ 'info', $m, $c ]; }
	public static function warning( $m, $c = [] ) { $GLOBALS['LOG'][] = [ 'warning', $m, $c ]; }
	public static function error( $m, $c = [] ) { $GLOBALS['LOG'][] = [ 'error', $m, $c ]; }
	public static function debug( $m, $c = [] ) {}
}
class TR_Message_Tokens { public static function get_or_generate( int $id ): string { return 'tok'; } }
class TR_Notifications {
	public static function maybe_send_welcome_email( int $u, int $f ): bool {
		if ( ! empty( $GLOBALS['NOTIFY_THROWS'] ) ) { throw new RuntimeException( 'mail template exploded' ); }
		$GLOBALS['CALLS']['welcome'][] = [ $u, $f ]; return true;
	}
	public static function send( string $to, string $s, string $b ): bool {
		if ( ! empty( $GLOBALS['NOTIFY_THROWS'] ) ) { throw new RuntimeException( 'admin mail exploded' ); }
		$GLOBALS['CALLS']['mail'][] = [ $to, $s, $b ]; return true;
	}
}
class TR_Parent_Dashboard { public static function get_url(): string { return 'http://example.test/dashboard/'; } }

class Fake_WPDB {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $rows_affected = 1;
	public $queries = [];
	/** Set to a substring: any query containing it fails (returns false). */
	public $fail_on = '';

	public function prepare( $query, $args = [] ) {
		$args = is_array( $args ) ? $args : [ $args ];
		$i    = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( $args, &$i ) {
			$value = $args[ $i++ ] ?? null;
			return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
		}, $query );
	}
	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( '' !== $this->fail_on && false !== strpos( $sql, $this->fail_on ) ) {
			return false;
		}
		if ( 0 === strpos( $sql, 'INSERT' ) ) {
			$this->insert_id++;
		}
		return 1;
	}
	public function get_row( $sql ) { return $GLOBALS['TEST_ROW_FN'] ? ( $GLOBALS['TEST_ROW_FN'] )( $sql ) : null; }
	public function get_results( $sql ) { return $GLOBALS['TEST_RESULTS_FN'] ? ( $GLOBALS['TEST_RESULTS_FN'] )( $sql ) : []; }
	public function get_var( $sql ) { return 0; }
	public function esc_like( $s ) { return $s; }
	public function sql_matching( string $needle ): array {
		return array_values( array_filter( $this->queries, static fn( $q ) => false !== strpos( $q, $needle ) ) );
	}
	public function reset(): void { $this->queries = []; $this->fail_on = ''; }
}
$GLOBALS['wpdb']            = new Fake_WPDB();
$GLOBALS['TEST_ROW_FN']     = null;
$GLOBALS['TEST_RESULTS_FN'] = null;
$GLOBALS['LOG']             = [];

require_once __DIR__ . '/../includes/class-tr-db.php';
require_once __DIR__ . '/../includes/class-tr-programs.php';
require_once __DIR__ . '/../includes/class-tr-families.php';
require_once __DIR__ . '/../includes/class-tr-students.php';
require_once __DIR__ . '/../includes/class-tr-invoices.php';
require_once __DIR__ . '/../includes/class-tr-family-events.php';
require_once __DIR__ . '/../includes/class-tr-camps.php';
require_once __DIR__ . '/../includes/class-tr-camp-registration.php';

// ----------------------------------------------------------------- harness

$failures = 0;
function check( bool $condition, string $label ): void {
	global $failures;
	if ( $condition ) { echo "PASS: {$label}\n"; } else { $failures++; echo "FAIL: {$label}\n"; }
}
function wpdb(): Fake_WPDB { return $GLOBALS['wpdb']; }

function camp_package( array $o = [] ): object {
	return (object) array_merge( [
		'id' => 31, 'name' => 'Robotics Holiday Camp', 'status' => 'active', 'package_type' => 'camp',
		'show_on_registration' => 1, 'irembopay_product_code' => 'PC-CAMP1',
		'price_1_child' => '45000.00', 'price_2_children' => '90000.00', 'price_3_children' => '120000.00', 'price_additional_child' => null,
		'camp_start_date' => '2026-12-15', 'camp_end_date' => '2026-12-26', 'duration_months' => 0,
	], $o );
}

// ============================================================================
// 1. Which camp packages qualify for the public form
// ============================================================================

$today = '2026-12-11';
check( true === TR_Programs::qualifies_for_registration( camp_package() ), 'qualifies: an active, flagged, fully priced, coded, future camp' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'status' => 'inactive' ] ) ), 'qualifies: inactive is omitted' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'show_on_registration' => 0 ] ) ), 'qualifies: not flagged is omitted' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'package_type' => 'programme' ] ) ), 'qualifies: a programme package never qualifies' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'price_2_children' => null ] ) ), 'qualifies: a missing 2-children price is omitted' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'price_1_child' => null ] ) ), 'qualifies: a missing 1-child price is omitted' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'price_3_children' => null ] ) ), 'qualifies: a missing 3-children price is omitted' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'irembopay_product_code' => '' ] ) ), 'qualifies: no product code is omitted' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'irembopay_product_code' => null ] ) ), 'qualifies: NULL product code is omitted' );
check( true === TR_Programs::qualifies_for_registration( camp_package( [ 'camp_start_date' => '2020-01-01', 'camp_end_date' => '2020-01-10' ] ) ), 'qualifies: dates in the past do not close a camp — only the checkbox does' );
check( true === TR_Programs::qualifies_for_registration( camp_package( [ 'camp_end_date' => '2026-12-11' ] ) ), 'qualifies: a camp ending today still qualifies' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'camp_end_date' => null ] ) ), 'qualifies: no end date is omitted (dates are needed for the family programme dates)' );
check( false === TR_Programs::qualifies_for_registration( camp_package( [ 'camp_start_date' => null ] ) ), 'qualifies: no start date is omitted' );
check( true === TR_Programs::qualifies_for_registration( camp_package( [ 'price_additional_child' => null ] ) ), 'qualifies: price_additional_child is optional' );

check( '15 to 26 Dec' === TR_Programs::format_date_range( '2026-12-15', '2026-12-26' ), 'format_date_range: same month reads "15 to 26 Dec"' );
check( '15 to 26 December' === TR_Programs::format_date_range( '2026-12-15', '2026-12-26', true ), 'format_date_range: long month reads "15 to 26 December"' );
check( '28 Nov to 8 Dec' === TR_Programs::format_date_range( '2026-11-28', '2026-12-08' ), 'format_date_range: across months reads "28 Nov to 8 Dec"' );
check( '28 Dec 2026 to 8 Jan 2027' === TR_Programs::format_date_range( '2026-12-28', '2027-01-08' ), 'format_date_range: across years carries the years' );
check( '' === TR_Programs::format_date_range( null, '2026-12-26' ), 'format_date_range: empty when a date is missing' );

// ============================================================================
// 2. Structural separation — SQL the real classes build
// ============================================================================

check( 'programme' === TR_Families::billing_type(), 'billing_type() is programme' );

$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) { $GLOBALS['LAST_SELECT'] = $sql; return []; };
TR_Families::get_list( [ 'status' => 'active', 'per_page' => 10 ] );
check( false !== strpos( $GLOBALS['LAST_SELECT'], "family_type = 'programme'" ), 'get_list() defaults to programme families only' );
TR_Families::get_list( [ 'family_type' => 'camp', 'per_page' => 10 ] );
check( false !== strpos( $GLOBALS['LAST_SELECT'], "family_type = 'camp'" ) && false === strpos( $GLOBALS['LAST_SELECT'], "'programme'" ), 'get_list(camp) lists camps only when asked by name' );
TR_Families::get_list( [ 'family_type' => 'any', 'per_page' => 10 ] );
check( false === strpos( $GLOBALS['LAST_SELECT'], 'family_type' ), "get_list('any') applies no type restriction" );
TR_Families::get_list( [ 'family_type' => 'bogus', 'per_page' => 10 ] );
check( false !== strpos( $GLOBALS['LAST_SELECT'], "family_type = 'programme'" ), 'get_list(): an unknown type falls back to programme, never to everything' );

// Invoices: every list/aggregate is scoped to billing families by default.
$captured = [];
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) use ( &$captured ) { $captured[] = $sql; return []; };
TR_Invoices::get_list( [ 'status' => 'pending' ] );
TR_Invoices::totals_by_status();
TR_Invoices::count_pending_and_overdue();
TR_Invoices::get_outstanding();
$all_scoped = true;
foreach ( $captured as $q ) {
	if ( false === strpos( $q, "family_id IN ( SELECT id FROM wp_tr_families WHERE family_type = 'programme' )" ) ) { $all_scoped = false; echo "  unscoped: {$q}\n"; }
}
check( $all_scoped && 4 === count( $captured ), 'TR_Invoices list/aggregates are all scoped to programme families by default' );

$captured = [];
TR_Invoices::totals_by_status( TR_Families::camp_type() );
check( false !== strpos( $captured[0], "family_type = 'camp'" ), 'TR_Invoices::totals_by_status(camp) scopes to camps when asked by name' );

$captured = [];
TR_Invoices::get_list( [ 'family_id' => 5 ] );
check( false === strpos( $captured[0], 'family_type' ), "TR_Invoices::get_list(family_id) is never type-scoped — a family's own invoices are its own" );

wpdb()->reset();
TR_Invoices::mark_overdue_due_before( '2026-12-11' );
check( false !== strpos( wpdb()->queries[0], "family_type = 'programme'" ), 'the overdue sweep touches programme invoices only' );

// The four headline figures: one definition, cancelled and waived excluded.
$t = TR_Invoices::totals_from_status_map( [ 'paid' => 180000.0, 'pending' => 60000.0, 'overdue' => 30000.0, 'cancelled' => 500000.0, 'waived' => 40000.0 ] );
check( 270000.0 === $t['invoiced'] && 180000.0 === $t['collected'] && 90000.0 === $t['outstanding'] && 66.7 === $t['collection_rate'], 'totals_from_status_map: cancelled and waived excluded; invoiced = collected + outstanding' );

// Families write path: camp billing_day is NULL, a programme's is a number.
wpdb()->reset();
TR_Families::insert( [ 'parent_user_id' => 77, 'family_type' => 'camp', 'package_id' => 31, 'monthly_amount' => 90000, 'billing_day' => null, 'program_start_date' => '2026-12-15', 'program_end_date' => '2026-12-26', 'status' => 'active' ] );
$ins = wpdb()->queries[0];
check( false !== strpos( $ins, "'camp'" ) && false !== strpos( $ins, "'RWF', NULL, '2026-12-15', '2026-12-26'" ), 'insert(camp): family_type camp and billing_day is a literal NULL' );

wpdb()->reset();
TR_Families::insert( [ 'parent_user_id' => 78, 'package_id' => 4, 'monthly_amount' => 65000, 'billing_day' => 15, 'status' => 'active' ] );
check( false !== strpos( wpdb()->queries[0], "'programme'" ) && false !== strpos( wpdb()->queries[0], "'RWF', 15, NULL, NULL" ), 'insert(): defaults to programme and writes the billing day as a number' );

wpdb()->reset();
TR_Families::insert( [ 'parent_user_id' => 79, 'family_type' => 'nonsense', 'billing_day' => 9, 'status' => 'active' ] );
check( false !== strpos( wpdb()->queries[0], "'programme'" ), 'insert(): an unknown family_type becomes programme' );

wpdb()->reset();
TR_Families::update( 5, [ 'monthly_amount' => 90000, 'package_id' => 31, 'billing_day' => 0, 'status' => 'active' ] );
check( false !== strpos( wpdb()->queries[0], "billing_day = CASE WHEN family_type = 'camp' THEN NULL ELSE 0 END" ), 'update(): a camp family\'s billing_day can never be overwritten with a number' );
check( false === strpos( wpdb()->queries[0], 'SET family_type' ) && false === strpos( wpdb()->queries[0], ', family_type =' ), 'update(): never changes family_type' );

// months_paid / anchor logic never touches a camp family.
$GLOBALS['TEST_ROW_FN'] = static fn( $sql ) => (object) [ 'id' => 5, 'family_type' => 'camp', 'status' => 'active', 'months_paid' => 0, 'billing_day' => null, 'program_start_date' => '2026-12-15', 'program_end_date' => '2026-12-26', 'package_id' => 31 ];
wpdb()->reset();
TR_Families::increment_months_paid( 5 );
check( 0 === count( wpdb()->sql_matching( 'months_paid' ) ), 'increment_months_paid(): a camp family is never advanced (so paying it can\'t auto-complete it)' );
wpdb()->reset();
TR_Families::set_billing_anchor( 5, '2026-12-11' );
check( 0 === count( wpdb()->sql_matching( 'UPDATE' ) ), 'set_billing_anchor(): a camp family never gets a billing day' );

// Move to programme: one guarded UPDATE.
wpdb()->reset();
$ok = TR_Families::convert_to_programme( 5, [ 'package_id' => 4, 'monthly_amount' => 120000, 'billing_day' => 31, 'program_start_date' => '2027-01-05', 'program_end_date' => '2027-08-30' ] );
$up = wpdb()->queries[0];
check( true === $ok, 'convert_to_programme(): succeeds for a camp family' );
check( false !== strpos( $up, "family_type = 'programme'" ) && false !== strpos( $up, "billing_day = 28" ) && false !== strpos( $up, "'120000.00'" ) && false !== strpos( $up, "WHERE id = 5 AND family_type = 'camp'" ), 'convert_to_programme(): sets type, amount, billing day (clamped to 28) and only matches a camp row' );

$GLOBALS['TEST_ROW_FN'] = static fn( $sql ) => (object) [ 'id' => 6, 'family_type' => 'programme', 'status' => 'active' ];
wpdb()->reset();
check( false === TR_Families::convert_to_programme( 6, [ 'package_id' => 4, 'monthly_amount' => 1, 'billing_day' => 1 ] ) && 0 === count( wpdb()->queries ), 'convert_to_programme(): refuses a family that is already a programme family, writing nothing' );

check( '2026-12-11' === TR_Camps::first_billing_date( 11 ), 'first_billing_date: billing day = today means today' );
check( '2027-01-11' === TR_Camps::first_billing_date( 11, '2026-12-20' ), 'first_billing_date: starts from the programme start when later than today' );
check( '2026-12-28' === TR_Camps::first_billing_date( 28 ), 'first_billing_date: a later day this month' );
check( '2027-01-05' === TR_Camps::first_billing_date( 5 ), 'first_billing_date: an earlier day rolls to next month' );

// ============================================================================
// 3. Abuse protection primitives
// ============================================================================

$now   = 1800000000;
$token = TR_Camp_Registration::make_time_token( $now - 10 );
check( 10 === TR_Camp_Registration::time_token_age( $token, $now ), 'time token: a genuine token reports its true age' );
check( null === TR_Camp_Registration::time_token_age( ( $now - 100 ) . '.' . substr( $token, strpos( $token, '.' ) + 1 ), $now ), 'time token: rewriting the timestamp breaks the signature' );
check( null === TR_Camp_Registration::time_token_age( '', $now ) && null === TR_Camp_Registration::time_token_age( 'abc', $now ) && null === TR_Camp_Registration::time_token_age( [], $now ), 'time token: missing / malformed is null' );
check( '203.0.113.0' === TR_Camp_Registration::truncate_ip( '203.0.113.77' ), 'truncate_ip(): last IPv4 octet zeroed' );
check( '2001:db8:85a3:8d3::' === TR_Camp_Registration::truncate_ip( '2001:db8:85a3:8d3:1319:8a2e:370:7348' ), 'truncate_ip(): IPv6 keeps only the first four groups' );

foreach ( [ '+250788123456', '+250 788-123 456', '+1 (415) 555.2671' ] as $good ) {
	check( TR_Camp_Registration::is_valid_phone( TR_Camp_Registration::normalize_phone( $good ) ), "phone accepts {$good}" );
}
foreach ( [ '0788123456', '250788123456', '+0788123456', '+25078', '+2507881234567890' ] as $bad ) {
	check( ! TR_Camp_Registration::is_valid_phone( TR_Camp_Registration::normalize_phone( $bad ) ), "phone rejects {$bad}" );
}

// ============================================================================
// 4. Validation
// ============================================================================

// get_registration_camps() reads packages via get_list() — return fixtures.
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) {
	return [ camp_package(), camp_package( [ 'id' => 32, 'name' => 'Unflagged', 'show_on_registration' => 0 ] ), camp_package( [ 'id' => 33, 'name' => 'No code', 'irembopay_product_code' => '' ] ) ];
};
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	// TR_Families::price_for_child_count() → TR_Programs::get( id ).
	return camp_package();
};

function good_values( array $o = [] ): array {
	return array_merge( [
		'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'new@example.com', 'phone' => '+250788123456', 'camp_id' => 31,
		'children' => [ [ 'first_name' => 'Byron', 'last_name' => 'Lovelace' ], [ 'first_name' => 'Anne', 'last_name' => 'Lovelace' ] ],
	], $o );
}

$v = TR_Camp_Registration::validate( good_values() );
check( empty( $v['errors'] ), 'validate(): a complete submission is valid' );
check( 90000.0 === $v['clean']['amount'], 'validate(): two children price at the table\'s 2-child total (90,000), computed server-side' );

$v = TR_Camp_Registration::validate( good_values( [ 'email' => 'taken@example.com' ] ) );
check( isset( $v['errors']['email'] ) && "An account already exists for this email. Please contact Tangnest and we'll add your children to it." === $v['errors']['email'], 'validate(): an existing WordPress email gets the exact refusal copy' );
check( false === stripos( $v['errors']['email'], 'parent' ) && false === stripos( $v['errors']['email'], 'admin' ) && false === stripos( $v['errors']['email'], 'subscriber' ), 'validate(): the refusal does not reveal what kind of account it is' );

$v = TR_Camp_Registration::validate( good_values( [ 'camp_id' => 32 ] ) );
check( isset( $v['errors']['camp_id'] ), 'validate(): a package that exists but is not flagged is rejected server-side' );
$v = TR_Camp_Registration::validate( good_values( [ 'camp_id' => 33 ] ) );
check( isset( $v['errors']['camp_id'] ), 'validate(): a camp with no product code is rejected server-side' );
$v = TR_Camp_Registration::validate( good_values( [ 'camp_id' => 999 ] ) );
check( isset( $v['errors']['camp_id'] ), 'validate(): a package ID outside the qualifying list is rejected' );
$v = TR_Camp_Registration::validate( good_values( [ 'camp_id' => 0 ] ) );
check( isset( $v['errors']['camp_id'] ), 'validate(): no camp chosen is rejected' );

$v = TR_Camp_Registration::validate( good_values( [ 'children' => [ [ 'first_name' => '', 'last_name' => '' ] ] ] ) );
check( isset( $v['errors']['children'] ), 'validate(): at least one child is required' );
$v = TR_Camp_Registration::validate( good_values( [ 'children' => [ [ 'first_name' => 'Byron', 'last_name' => '' ] ] ] ) );
check( isset( $v['errors']['children'] ), 'validate(): a child needs both names' );
$v = TR_Camp_Registration::validate( good_values( [ 'phone' => '0788123456' ] ) );
check( isset( $v['errors']['phone'] ), 'validate(): a local-format phone is rejected' );
$v = TR_Camp_Registration::validate( good_values( [ 'email' => 'not-an-email' ] ) );
check( isset( $v['errors']['email'] ), 'validate(): an invalid email is rejected' );
$v = TR_Camp_Registration::validate( good_values( [ 'first_name' => '' ] ) );
check( isset( $v['errors']['parent_name'] ), 'validate(): the parent needs a first name' );

// 4 children, no price_additional_child → cannot be priced online.
$four = [];
for ( $i = 0; $i < 4; $i++ ) { $four[] = [ 'first_name' => "K{$i}", 'last_name' => 'L' ]; }
$v = TR_Camp_Registration::validate( good_values( [ 'children' => $four ] ) );
check( isset( $v['errors']['children'] ) && null === $v['clean']['amount'], 'validate(): a child count the table cannot price is refused, never guessed' );

// ============================================================================
// 5. The submit handler: off switch, silent discards, nonce, rate limit
// ============================================================================

function post_submission( array $o = [], ?string $time_token = null ): array {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REMOTE_ADDR']    = $o['__ip'] ?? '203.0.113.77';
	unset( $o['__ip'] );
	$_POST = array_merge( [
		'tr_camp_register' => '1',
		'tr_camp_nonce'    => 'good-nonce',
		'tr_camp_ts'       => $time_token ?? TR_Camp_Registration::make_time_token( time() - 30 ),
		'first_name'       => 'Ada', 'last_name' => 'Lovelace', 'email' => 'new@example.com', 'phone' => '+250788123456', 'camp_id' => 31,
		'children'         => [ [ 'first_name' => 'Byron', 'last_name' => 'Lovelace' ], [ 'first_name' => 'Anne', 'last_name' => 'Lovelace' ] ],
	], $o );

	$handler = new TR_Camp_Registration();
	try {
		$handler->maybe_handle_submit();
		return [ 'result' => 'returned' ];
	} catch ( RedirectCalled $r ) {
		return [ 'result' => 'redirect', 'url' => $r->url ];
	} catch ( DieCalled $d ) {
		return [ 'result' => 'die' ];
	}
}

function reset_world(): void {
	wpdb()->reset();
	wpdb()->insert_id = 0;
	$GLOBALS['CALLS']     = [];
	$GLOBALS['LOG']       = [];
	$GLOBALS['TRANSIENTS'] = [];
	$GLOBALS['FAIL_USER'] = false;
}
function last_log_outcome(): ?string {
	$line = end( $GLOBALS['LOG'] );
	return $line ? ( $line[2]['outcome'] ?? null ) : null;
}
function wrote_anything(): bool {
	return count( wpdb()->sql_matching( 'INSERT' ) ) > 0 || ! empty( $GLOBALS['CALLS']['wp_insert_user'] );
}

// 5a. Off by default: the handler refuses.
reset_world();
$r = post_submission();
check( 'die' === $r['result'] && ! wrote_anything(), 'handler: with registration disabled (the default) it refuses and writes nothing' );
check( 'refused_disabled' === last_log_outcome(), 'handler: a refused submission is logged' );

$GLOBALS['OPTIONS']['admin_email'] = 'admin@example.com';
update_option( TR_Camp_Registration::OPTION, [ 'enabled' => true, 'page_id' => 12, 'notify_email' => '' ] );

// The family row the post-insert sanity check reads back.
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'tr_families' ) ) {
		return (object) [ 'id' => 1, 'parent_user_id' => 77, 'family_type' => 'camp', 'billing_day' => null, 'status' => 'active', 'package_id' => 31 ];
	}
	return camp_package();
};

// 5b. Honeypot: silent discard, looks like success, nothing written.
reset_world();
$r = post_submission( [ 'company_website' => 'http://spam.example' ] );
check( 'redirect' === $r['result'] && false !== strpos( $r['url'], 'tr_camp_received=1' ), 'honeypot: a filled honeypot gets the normal "received" page' );
check( ! wrote_anything(), 'honeypot: creates nothing' );
check( 'discarded_honeypot' === last_log_outcome(), 'honeypot: logged with its outcome' );

// 5c. Time check: under 3 seconds is discarded the same silent way.
reset_world();
$r = post_submission( [], TR_Camp_Registration::make_time_token( time() - 1 ) );
check( 'redirect' === $r['result'] && false !== strpos( $r['url'], 'tr_camp_received=1' ) && ! wrote_anything(), 'time check: a submission 1 second after render is silently discarded' );
check( 'discarded_too_fast' === last_log_outcome(), 'time check: logged with its outcome' );
reset_world();
$r = post_submission( [], 'forged-timestamp' );
check( 'redirect' === $r['result'] && ! wrote_anything() && 'discarded_bad_time_token' === last_log_outcome(), 'time check: a forged or missing token is silently discarded' );

// 5d. Nonce.
reset_world();
$r = post_submission( [ 'tr_camp_nonce' => 'bad' ] );
check( 'returned' === $r['result'] && ! wrote_anything(), 'nonce: a bad nonce writes nothing' );

// 5e. Rate limit: 5 per hour per IP; the 6th is refused and logged at warning.
reset_world();
$outcomes = [];
for ( $i = 1; $i <= 6; $i++ ) {
	wpdb()->reset();
	wpdb()->insert_id = 0;
	$GLOBALS['CALLS']['wp_insert_user'] = [];
	$r = post_submission( [ 'email' => "p{$i}@example.com" ] );
	$outcomes[] = $r['result'] . ':' . ( wrote_anything() ? 'wrote' : 'none' );
}
check( [ 'redirect:wrote', 'redirect:wrote', 'redirect:wrote', 'redirect:wrote', 'redirect:wrote', 'returned:none' ] === $outcomes, 'rate limit: five registrations accepted, the sixth is refused and writes nothing' );
$warned = array_filter( $GLOBALS['LOG'], static fn( $l ) => 'warning' === $l[0] && 'rejected_rate_limited' === ( $l[2]['outcome'] ?? '' ) );
check( 1 === count( $warned ), 'rate limit: the refusal is logged at warning level' );
check( 'rejected_rate_limited' === last_log_outcome() && '203.0.113.0' === end( $GLOBALS['LOG'] )[2]['ip'], 'rate limit: the log line carries the TRUNCATED ip' );

// Validation failures and failed creations do NOT use the allowance.
reset_world();
for ( $i = 1; $i <= 8; $i++ ) {
	post_submission( [ '__ip' => '198.51.100.20', 'phone' => '0788123456' ] );
}
check( 'rejected_validation' === last_log_outcome(), 'rate limit: eight validation failures are never rate limited' );
$r = post_submission( [ '__ip' => '198.51.100.20', 'email' => 'finally@example.com' ] );
check( 'redirect' === $r['result'] && wrote_anything(), 'rate limit: a parent who mistyped repeatedly can still register' );

reset_world();
wpdb()->fail_on = 'INSERT INTO wp_tr_invoices';
for ( $i = 1; $i <= 6; $i++ ) {
	post_submission( [ '__ip' => '198.51.100.21', 'email' => "rb{$i}@example.com" ] );
}
check( 'rejected_rate_limited' !== last_log_outcome(), 'rate limit: rolled-back creations do not use the allowance either' );

// Bots (honeypot, too fast) DO count: five discards, then a real submission is refused.
reset_world();
for ( $i = 1; $i <= 5; $i++ ) {
	post_submission( [ '__ip' => '198.51.100.22', 'company_website' => 'spam' ] );
}
$r = post_submission( [ '__ip' => '198.51.100.22', 'email' => 'real@example.com' ] );
check( 'returned' === $r['result'] && 'rejected_rate_limited' === last_log_outcome() && ! wrote_anything(), 'rate limit: honeypot discards count toward the limit' );
reset_world();
for ( $i = 1; $i <= 5; $i++ ) {
	post_submission( [ '__ip' => '198.51.100.23' ], TR_Camp_Registration::make_time_token( time() - 1 ) );
}
$r = post_submission( [ '__ip' => '198.51.100.23', 'email' => 'real2@example.com' ] );
check( 'returned' === $r['result'] && 'rejected_rate_limited' === last_log_outcome(), 'rate limit: too-fast discards count toward the limit' );

reset_world();
$r = post_submission( [ '__ip' => '198.51.100.9', 'email' => 'other@example.com' ] );
check( 'redirect' === $r['result'] && wrote_anything(), 'rate limit: a different IP is unaffected' );

// ============================================================================
// 6. The transaction
// ============================================================================

reset_world();
$r = post_submission( [ '__ip' => '192.0.2.50' ] );
$q = wpdb()->queries;
check( 'redirect' === $r['result'] && 'http://example.test/dashboard/' === $r['url'], 'success: redirects to the dashboard' );
check( 'START TRANSACTION' === $q[0] && 'COMMIT' === end( $q ) && 0 === count( array_filter( $q, static fn( $x ) => 'ROLLBACK' === $x ) ), 'success: one transaction, committed' );
check( 1 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' ) ), 'success: exactly ONE invoice is created' );
check( 2 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_students' ) ), 'success: both children are created' );
check( 1 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_families' ) ), 'success: exactly one family' );
$fam = wpdb()->sql_matching( 'INSERT INTO wp_tr_families' )[0];
check( false !== strpos( $fam, "'camp'" ) && false !== strpos( $fam, "'90000.00'" ) && false !== strpos( $fam, "'RWF', NULL, '2026-12-15', '2026-12-26'" ), 'success: camp family, camp total as the amount, billing_day NULL, camp dates copied' );
$inv = wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' )[0];
check( false !== strpos( $inv, "'2026-12'" ) && false !== strpos( $inv, "'2026-12-15'" ) && false !== strpos( $inv, "'2026-12-26'" ) && false !== strpos( $inv, "'90000.00'" ) && false !== strpos( $inv, "'pending'" ) && false !== strpos( $inv, "'2026-12-11'" ), 'success: invoice spans the camp dates, is for the total, pending, due today' );
check( [ 77 ] === ( $GLOBALS['CALLS']['auth_cookie'] ?? [] ), 'success: the parent is signed in' );
check( 1 === count( $GLOBALS['CALLS']['welcome'] ?? [] ), 'success: the welcome email is sent' );
check( 1 === count( $GLOBALS['CALLS']['mail'] ?? [] ) && 'admin@example.com' === $GLOBALS['CALLS']['mail'][0][0], 'success: the admin is notified, at the site admin email by default' );
check( 'subscriber' === $GLOBALS['CALLS']['wp_insert_user'][0]['role'], 'success: the new user is a subscriber' );
check( '+250788123456' === $GLOBALS['USERMETA'][77]['phone_number'] && 'Ada Lovelace' === $GLOBALS['USERMETA'][77]['parent_name'] && 'new@example.com' === $GLOBALS['USERMETA'][77]['parent_email'], 'success: phone_number, parent_name and parent_email meta are set' );
check( 'accepted' === last_log_outcome(), 'success: logged as accepted' );

// A failure after the user and family exist must roll EVERYTHING back.
reset_world();
wpdb()->fail_on = 'INSERT INTO wp_tr_invoices';
$r = post_submission( [ '__ip' => '192.0.2.51', 'email' => 'fail1@example.com' ] );
$q = wpdb()->queries;
check( 'returned' === $r['result'], 'rollback: a failed invoice insert returns the form with an error, not a redirect' );
check( in_array( 'ROLLBACK', $q, true ) && ! in_array( 'COMMIT', $q, true ), 'rollback: ROLLBACK issued, COMMIT never' );
check( empty( $GLOBALS['CALLS']['auth_cookie'] ) && empty( $GLOBALS['CALLS']['welcome'] ) && empty( $GLOBALS['CALLS']['mail'] ), 'rollback: nobody is signed in, no welcome email, no admin notification' );
check( [ 77 ] === ( $GLOBALS['CALLS']['clean_user_cache'] ?? [] ), 'rollback: the rolled-back user\'s cache is dropped' );
check( 'error' === ( end( $GLOBALS['LOG'] )[0] ?? '' ) || count( array_filter( $GLOBALS['LOG'], static fn( $l ) => 'error' === $l[0] ) ) > 0, 'rollback: logged at error level' );

reset_world();
$GLOBALS['FAIL_USER'] = true;
$r = post_submission( [ '__ip' => '192.0.2.52', 'email' => 'fail2@example.com' ] );
check( 'returned' === $r['result'] && in_array( 'ROLLBACK', wpdb()->queries, true ) && 0 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_families' ) ), 'rollback: if the user cannot be created, no family is written' );

reset_world();
wpdb()->fail_on = 'INSERT INTO wp_tr_students';
$r = post_submission( [ '__ip' => '192.0.2.53', 'email' => 'fail3@example.com' ] );
check( 'returned' === $r['result'] && in_array( 'ROLLBACK', wpdb()->queries, true ) && 0 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' ) ), 'rollback: a failed child insert stops before any invoice and rolls back' );

echo "\n";
if ( $failures > 0 ) {
	echo "{$failures} failure(s).\n";
	exit( 1 );
}
echo "All tests passed.\n";
