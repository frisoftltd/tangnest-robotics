<?php
/**
 * Standalone regression test for the online course registration (v0.13.0) -- run
 * directly with `php tests/test-online.php`, no WordPress bootstrap. Exits non-zero on
 * any failure. Runs the REAL TR_Online, TR_Online_Registration, TR_Families, TR_Programs,
 * TR_Invoices and TR_Students against a recording fake $wpdb and WordPress stand-ins.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'TANGNEST_ROBOTICS_PLUGIN_URL', 'http://example.test/wp-content/plugins/tangnest-robotics/' );
define( 'TANGNEST_ROBOTICS_VERSION', '0.13.0' );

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
	public $ID = 77; public $user_login = 'child1'; public $user_email = 'new@example.com'; public $display_name = 'Ada Lovelace'; public $first_name = 'Ada';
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
function add_query_arg( $k, $v = '', $url = '' ) { if ( is_array( $k ) ) { $url = (string) $v; $q = http_build_query( $k ); } else { $q = $k . '=' . $v; } return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $q; }
function wp_safe_redirect( $url ) { throw new RedirectCalled( $url ); }
function wp_die( $msg = '', $title = '', $args = [] ) { throw new DieCalled( (string) $msg ); }
function wp_verify_nonce( $n, $a ) { return 'good-nonce' === $n ? 1 : false; }
function update_user_meta( $id, $k, $v ) { $GLOBALS['USERMETA'][ $id ][ $k ] = $v; return true; }
function clean_user_cache( $id ) { $GLOBALS['CALLS']['clean_user_cache'][] = $id; }
function wp_set_current_user( $id ) { $GLOBALS['CALLS']['signed_in'][] = $id; }
function wp_set_auth_cookie( $id, $remember = false ) { $GLOBALS['CALLS']['auth_cookie'][] = $id; }
function is_user_logged_in() { return false; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['IS_ADMIN'] ); }
function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }
function esc_html( $t ) { return htmlspecialchars( (string) $t ); }
function esc_url( $t ) { return $t; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, (array) $args ); }
function add_shortcode() {}
function wp_nonce_field( $a, $n ) { echo '<input type="hidden" name="' . $n . '" value="good-nonce">'; }
function esc_attr( $t ) { return htmlspecialchars( (string) $t ); }
function esc_js( $t ) { return addslashes( (string) $t ); }
function esc_html_e( $t, $d = 'default' ) { echo htmlspecialchars( $t ); }
function esc_attr_e( $t, $d = 'default' ) { echo htmlspecialchars( $t ); }
function selected( $a, $b ) { echo (string) $a === (string) $b ? 'selected="selected"' : ''; }
function wp_enqueue_style() {}
function wp_register_style() {}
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
	public $posts  = 'wp_posts';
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
		if ( ! empty( $GLOBALS['TEST_QUERY_FN'] ) ) {
			$this->rows_affected = 1;
			return ( $GLOBALS['TEST_QUERY_FN'] )( $sql, $this );
		}
		return 1;
	}
	public function get_row( $sql ) { return $GLOBALS['TEST_ROW_FN'] ? ( $GLOBALS['TEST_ROW_FN'] )( $sql ) : null; }
	public function get_results( $sql ) {
		// The plugin's direct read of Tutor's enrollment rows: answered from the fake Tutor's own rows, never cached.
		if ( preg_match( "/FROM wp_posts WHERE post_type = 'tutor_enrolled' AND post_parent = (\d+) AND post_author = (\d+) ORDER BY ID DESC$/", $sql, $m ) ) {
			$rows = array_map( static fn( $r ) => (object) [ 'ID' => (string) $r['id'], 'post_status' => $r['status'] ], $GLOBALS['TUTOR']->db_rows( (int) $m[1], (int) $m[2] ) );
			usort( $rows, static fn( $a, $b ) => (int) $b->ID <=> (int) $a->ID );
			return $rows;
		}
		// v0.15.0: the invoice lines. Empty unless a test sets them (an invoice without lines covers the whole family).
		if ( false !== strpos( $sql, 'wp_tr_invoice_lines' ) ) { return $GLOBALS['LINES'] ?? []; }
		return $this->get_results_from_test( $sql );
	}
	private function get_results_from_test( $sql ) { return $GLOBALS['TEST_RESULTS_FN'] ? ( $GLOBALS['TEST_RESULTS_FN'] )( $sql ) : []; }
	public function get_var( $sql ) { return ! empty( $GLOBALS['TEST_VAR_FN'] ) ? ( $GLOBALS['TEST_VAR_FN'] )( $sql ) : 0; }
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


// --------------------------------------------------- v0.13.0 stand-ins
$GLOBALS['USERS']        = [];   // id => WP_User
$GLOBALS['NEXT_USER']    = 100;
$GLOBALS['FAIL_USER_AT'] = 0;    // fail the Nth wp_insert_user call (1-based); 0 = never
$GLOBALS['USERNAMES']    = [];
$GLOBALS['HOOKS']        = [];
$GLOBALS['FILTERS']      = [];
$GLOBALS['WP_MAIL']      = [];

function wp_insert_user( $data ) {
	$GLOBALS['CALLS']['wp_insert_user'][] = $data;
	if ( $GLOBALS['FAIL_USER_AT'] > 0 && count( $GLOBALS['CALLS']['wp_insert_user'] ) === $GLOBALS['FAIL_USER_AT'] ) {
		return new WP_Error( 'x', 'user failed' );
	}
	$id = $GLOBALS['NEXT_USER']++;
	$GLOBALS['LAST_INSERTED_USER'] = $id; // the parent is inserted first; the family row is read straight after
	$u  = new WP_User();
	$u->ID = $id; $u->user_email = $data['user_email']; $u->user_login = $data['user_login']; $u->display_name = $data['display_name'];
	$GLOBALS['USERS'][ $id ] = $u;
	$GLOBALS['USERNAMES'][ $data['user_login'] ] = true;
	return $id;
}
function get_userdata( $id ) { return $GLOBALS['USERS'][ (int) $id ] ?? false; }
function username_exists( $u ) { return isset( $GLOBALS['USERNAMES'][ $u ] ); }
function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['USERMETA'][ $id ][ $k ] ?? ''; }
function remove_accents( $s ) { return $s; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['FILTERS'][ $h ][] = $cb; }
function do_action( $h, ...$args ) { $GLOBALS['HOOKS'][ $h ][] = $args; }
function wp_mail( $to, $s, $m = '', $h = '', $a = [] ) { $GLOBALS['WP_MAIL'][] = [ 'to' => $to, 'subject' => $s ]; return true; }
function wp_login_url( $r = '' ) { return 'http://example.test/wp-login.php?redirect_to=' . $r; }
function get_post_type( $id ) { return 'courses'; }
function user_can( $u, $c ) { return false; }
function get_current_user_id() { return $GLOBALS['CURRENT_USER'] ?? 0; }
function check_admin_referer( $a, $n = '_wpnonce' ) { return true; }
function delete_user_meta( $id, $k ) { unset( $GLOBALS['USERMETA'][ $id ][ $k ] ); return true; }
function wp_set_password( $p, $id ) { $GLOBALS['CALLS']['wp_set_password'][] = $id; }
function esc_textarea( $t ) { return htmlspecialchars( (string) $t ); }
function checked( $a, $b = true ) { echo $a == $b ? 'checked="checked"' : ''; }
function has_shortcode() { return false; }
function is_page() { return false; }
function wp_get_current_user() { return (object) [ 'user_login' => 'tester' ]; }
function submit_button() {}
function wp_dropdown_pages() {}
function get_bloginfo() { return 'Tangnest'; }

// Tutor: deliberately NOT defined yet — the "Tutor inactive" case runs first.

require_once __DIR__ . '/../includes/class-tr-db.php';
require_once __DIR__ . '/../includes/class-tr-programs.php';
require_once __DIR__ . '/../includes/class-tr-families.php';
require_once __DIR__ . '/../includes/class-tr-students.php';
require_once __DIR__ . '/../includes/class-tr-invoices.php';
require_once __DIR__ . '/../includes/class-tr-family-events.php';
require_once __DIR__ . '/../includes/class-tr-camps.php';
require_once __DIR__ . '/../includes/class-tr-camp-registration.php';
require_once __DIR__ . '/../includes/class-tr-invoice-lines.php';
require_once __DIR__ . '/../includes/class-tr-child-passwords.php';
require_once __DIR__ . '/../includes/class-tr-online.php';
require_once __DIR__ . '/../includes/class-tr-course-gate.php';
require_once __DIR__ . '/../includes/class-tr-online-add-child.php';
require_once __DIR__ . '/../includes/class-tr-online-registration.php';
require_once __DIR__ . '/../includes/class-tr-online-trials.php';
require_once __DIR__ . '/../includes/class-tr-online-cards.php';
if ( ! class_exists( 'TR_Access_Tokens' ) ) { class TR_Access_Tokens { public static function is_link_session() { return false; } } }
/** The family's dashboard view: the line at the top and the cards. */
function online_view( array $students = [] ): string {
	$family   = (object) ( (array) $GLOBALS['FAM'] + [ 'program_start_date' => null, 'program_end_date' => null ] );
	$students = array_map( static fn( $s ) => (object) ( (array) $s + [ 'first_name' => 'Kid' . $s->id, 'last_name' => 'Test' ] ), $students );
	$GLOBALS['INVOICE']->currency = 'RWF';
	ob_start(); TR_Online_Cards::render( $family, $students, false ); return html_entity_decode( ob_get_clean(), ENT_QUOTES );
}

$failures = 0;
function check( bool $condition, string $label ): void {
	global $failures;
	if ( $condition ) { echo "PASS: {$label}\n"; } else { $failures++; echo "FAIL: {$label}\n"; }
}
function wpdb(): Fake_WPDB { return $GLOBALS['wpdb']; }
function reset_world(): void {
	wpdb()->reset();
	wpdb()->insert_id = 0;
	$GLOBALS['CALLS'] = []; $GLOBALS['LOG'] = []; $GLOBALS['TRANSIENTS'] = []; $GLOBALS['FAIL_USER_AT'] = 0;
	$GLOBALS['USERS'] = []; $GLOBALS['USERMETA'] = []; $GLOBALS['USERNAMES'] = []; $GLOBALS['NEXT_USER'] = 100; $GLOBALS['WP_MAIL'] = []; $GLOBALS['HOOKS'] = [];
}
function online_pkg( array $o = [] ): object {
	return (object) array_merge( [
		'id' => 41, 'name' => 'Robotics Online (TEST 50)', 'status' => 'active', 'duration_months' => 1,
		'show_on_registration' => 0, 'show_on_online_form' => 1, 'tutor_course_id' => 9001,
		'irembopay_product_code' => 'PC-TEST50', 'price_1_child' => '50.00', 'price_2_children' => '100.00', 'price_3_children' => '150.00', 'price_additional_child' => '50.00',
	], $o );
}

// ============================================================================
// 1. The online family type: billing_day NULL, absent from billing scopes
// ============================================================================
check( 'online' === TR_Families::online_type() && 'programme' === TR_Families::billing_type(), 'types: online is its own type, billing_type() unchanged' );

wpdb()->reset();
TR_Families::insert( [ 'parent_user_id' => 5, 'family_type' => 'online', 'package_id' => 41, 'monthly_amount' => 100, 'billing_day' => 9, 'status' => 'active' ] );
check( false !== strpos( wpdb()->queries[0], "'online'" ), 'insert(): family_type online is kept (whitelisted)' );
check( 1 === preg_match( '/, NULL, /', wpdb()->queries[0] ) && false === strpos( wpdb()->queries[0], ", 9," ), 'insert(): an online family is written with billing_day NULL whatever is passed' );
wpdb()->reset();
TR_Families::update( 5, [ 'monthly_amount' => 100, 'billing_day' => 3, 'status' => 'active' ] );
check( false !== strpos( wpdb()->queries[0], "family_type IN ('camp', 'online') THEN NULL" ), 'update(): an online family\'s billing_day can never be overwritten with a number' );
check( "family_type = 'programme'" === TR_Families::type_clause(), 'scope: default family scope is programme only' );
check( false !== strpos( TR_Families::family_id_in_type(), "family_type = 'programme'" ), 'scope: default invoice aggregates are programme only (online money never leaks into them)' );
$GLOBALS['LAST_SELECT'] = '';
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) { $GLOBALS['LAST_SELECT'] = $sql; return []; };
TR_Families::get_list( [ 'status' => 'active', 'family_type' => TR_Families::billing_type() ] );
check( false !== strpos( $GLOBALS['LAST_SELECT'], "family_type = 'programme'" ) && false === strpos( $GLOBALS['LAST_SELECT'], 'online' ), 'generator source: the billing list names programme — an online family is absent, not skipped' );

// ============================================================================
// 2. Package qualification: own flag, own blockers
// ============================================================================
check( true === TR_Programs::qualifies_for_online( online_pkg() ), 'package: fully priced, coded, course set, ticked => qualifies' );
check( false === TR_Programs::qualifies_for_online( online_pkg( [ 'show_on_online_form' => 0, 'show_on_registration' => 1 ] ) ), 'package: ticked for the CAMP form only does not qualify for the online form' );
check( false === TR_Programs::qualifies_for_online( online_pkg( [ 'tutor_course_id' => null ] ) ), 'package: no Tutor course => held back' );
check( false === TR_Programs::qualifies_for_online( online_pkg( [ 'price_additional_child' => null ] ) ), 'package: no 4th-child price => held back (must be priced for 1-4)' );
check( false === TR_Programs::qualifies_for_online( online_pkg( [ 'price_2_children' => null ] ) ), 'package: a missing price => held back' );
check( false === TR_Programs::qualifies_for_online( online_pkg( [ 'irembopay_product_code' => '' ] ) ), 'package: no product code => held back' );
check( false === TR_Programs::qualifies_for_online( online_pkg( [ 'status' => 'inactive' ] ) ), 'package: inactive => held back' );
check( in_array( 'no Tutor course set', TR_Programs::online_blockers( online_pkg( [ 'tutor_course_id' => 0 ] ) ), true ), 'package: the blocker names what is missing' );

// ============================================================================
// 3. Validation (server side) and pricing
// ============================================================================
$GLOBALS['TEST_RESULTS_FN'] = static fn( $sql ) => [ online_pkg() ];
$GLOBALS['TEST_ROW_FN']     = static function ( $sql ) {
	// What the real tables would hand back for the family we just inserted (the parent is always user 100 here).
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { return (object) [ 'id' => 1, 'family_type' => 'online', 'parent_user_id' => $GLOBALS['LAST_INSERTED_USER'] ?? 100, 'billing_day' => null, 'package_id' => 41 ]; }
	return online_pkg();
};
$GLOBALS['EMAILS']          = [ 'taken@example.com' => 3, 'kidtaken@example.com' => 4 ];

function good( array $o = [] ): array {
	return array_merge( [
		'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'phone' => '+250788123456', 'package_id' => 41, 'consent' => true,
		'children' => [ [ 'first_name' => 'Byron', 'last_name' => 'Lovelace', 'email' => '' ], [ 'first_name' => 'Anne', 'last_name' => 'Lovelace', 'email' => '' ] ],
	], $o );
}
function kids( int $n ): array { $k = []; for ( $i = 0; $i < $n; $i++ ) { $k[] = [ 'first_name' => 'Kid' . $i, 'last_name' => 'Test', 'email' => '' ]; } return $k; }

$v = TR_Online_Registration::validate( good() );
check( empty( $v['errors'] ) && 100.0 === $v['clean']['amount'], 'validate: 2 children on the 50 RWF package = 100 RWF, computed server-side' );
$v = TR_Online_Registration::validate( good( [ 'children' => kids( 1 ) ] ) );
check( 50.0 === $v['clean']['amount'], 'validate: 1 child = 50' );
$v = TR_Online_Registration::validate( good( [ 'children' => kids( 4 ) ] ) );
check( empty( $v['errors'] ) && 200.0 === $v['clean']['amount'], 'validate: 4 children = price_3 + additional (150 + 50 = 200)' );
$v = TR_Online_Registration::validate( good( [ 'children' => kids( 5 ) ] ) );
check( isset( $v['errors']['children'] ), 'validate: 5 children is rejected by the server' );
$v = TR_Online_Registration::validate( good( [ 'children' => [] ] ) );
check( isset( $v['errors']['children'] ), 'validate: no children is rejected' );
$v = TR_Online_Registration::validate( good( [ 'amount' => 1, 'total' => 1, 'price' => 1 ] ) );
check( 100.0 === $v['clean']['amount'], 'validate: an amount in the request is ignored — the price comes from the table' );
$v = TR_Online_Registration::validate( good( [ 'package_id' => 999 ] ) );
check( isset( $v['errors']['package_id'] ), 'validate: a package not on the form is rejected' );
$v = TR_Online_Registration::validate( good( [ 'consent' => false ] ) );
check( isset( $v['errors']['consent'] ), 'validate: consent is required' );
$v = TR_Online_Registration::validate( good( [ 'email' => 'taken@example.com' ] ) );
check( isset( $v['errors']['email'] ) && false !== strpos( $v['errors']['email'], 'This email already has an account. Please sign in to add a child.' ), 'validate: a repeat parent email is rejected with a clear message' );
$v = TR_Online_Registration::validate( good( [ 'email' => 'x@students.tangnest.invalid' ] ) );
check( isset( $v['errors']['email'] ), 'validate: a parent cannot use a .invalid address' );
$v = TR_Online_Registration::validate( good( [ 'phone' => '0788123456' ] ) );
check( isset( $v['errors']['phone'] ), 'validate: phone must be international' );
$v = TR_Online_Registration::validate( good( [ 'children' => [ [ 'first_name' => 'Zed', 'last_name' => 'Q', 'email' => 'kidtaken@example.com' ] ] ] ) );
check( isset( $v['errors']['children'] ), 'validate: a child email already used by another account is rejected' );
$v = TR_Online_Registration::validate( good( [ 'children' => [ [ 'first_name' => 'Zed', 'last_name' => 'Q', 'email' => 'zed@kids.invalid' ] ] ] ) );
check( isset( $v['errors']['children'] ), 'validate: a child cannot be given a .invalid address by hand' );
$v = TR_Online_Registration::validate( good( [ 'children' => [ [ 'first_name' => 'A', 'last_name' => 'Q', 'email' => 'same@example.com' ], [ 'first_name' => 'B', 'last_name' => 'Q', 'email' => 'SAME@example.com' ] ] ] ) );
check( isset( $v['errors']['children'] ), 'validate: two children cannot share one email' );
$v = TR_Online_Registration::validate( good( [ 'children' => [ [ 'first_name' => 'Zed', 'last_name' => 'Q', 'email' => 'zed@example.com' ], [ 'first_name' => 'Yan', 'last_name' => 'Q', 'email' => '' ] ] ] ) );
check( empty( $v['errors'] ), 'validate: one child with an email and one without is accepted' );

// ============================================================================
// 4. Creation: one transaction, child accounts, mail only to the parent, no secrets in the log
// ============================================================================
reset_world();
$values = good( [ 'children' => [ [ 'first_name' => 'Byron', 'last_name' => 'Lovelace', 'email' => 'byron@example.com' ], [ 'first_name' => 'Anne', 'last_name' => 'Lovelace', 'email' => '' ] ] ] );
$r = TR_Online_Registration::process( $values );
$q = wpdb()->queries;
check( empty( $r['errors'] ) && $r['family_id'] > 0 && $r['invoice_id'] > 0, 'process: succeeds and returns family + invoice' );
check( in_array( 'COMMIT', $q, true ) && ! in_array( 'ROLLBACK', $q, true ), 'process: one transaction, committed' );
$inserts = $GLOBALS['CALLS']['wp_insert_user'];
check( 3 === count( $inserts ), 'process: one parent + two child WordPress users' );
check( 'subscriber' === $inserts[1]['role'] && 'subscriber' === $inserts[2]['role'], 'process: children are plain subscribers (nothing with admin capability)' );
check( 'byron@example.com' === $inserts[1]['user_email'], 'process: a given child email is used' );
check( 1 === preg_match( '/^child-[0-9a-f]{12}@students\.tangnest\.invalid$/', $inserts[2]['user_email'] ), 'process: a missing child email becomes child-<id>@students.tangnest.invalid' );
check( 1 === preg_match( '/^[a-z]+[0-9]+$/', $inserts[1]['user_login'] ) && $inserts[1]['user_login'] !== $inserts[2]['user_login'], 'process: usernames are readable (first name + number) and unique' );
check( 1 === preg_match( '/^[a-z]{4,6}[0-9]{2}$/', $inserts[2]['user_pass'] ), 'process: child passwords are one short word and two digits' );
check( 1 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' ) ) && false !== strpos( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' )[0], "'100.00'" ), 'process: exactly one invoice, 100.00 (50 x 2 children)' );
check( false !== strpos( wpdb()->sql_matching( 'INSERT INTO wp_tr_families' )[0], "'online'" ), 'process: the family is written as online' );
check( 2 === count( wpdb()->sql_matching( 'SET wp_user_id' ) ), 'process: each child row is linked to its WordPress user' );
check( ! empty( $GLOBALS['USERMETA'][101][ TR_Online::META_CHILD_FAMILY ] ) && ! empty( $GLOBALS['USERMETA'][102][ TR_Online::META_CHILD_STUDENT ] ), 'process: child users carry the family/child marker meta' );
check( [ 100 ] === ( $GLOBALS['CALLS']['auth_cookie'] ?? [] ), 'process: only the PARENT is signed in' );

$mails = $GLOBALS['CALLS']['mail'] ?? [];
$to    = array_column( $mails, 0 );
check( in_array( 'ada@example.com', $to, true ), 'process: the credentials email goes to the parent' );
check( 0 === count( array_filter( $to, static fn( $a ) => TR_Online::is_placeholder_email( $a ) || 'byron@example.com' === $a ) ), 'process: no email is addressed to either child' );
$cred = array_values( array_filter( $mails, static fn( $m ) => false !== strpos( $m[1], 'learning accounts' ) ) )[0] ?? null;
check( null !== $cred && false !== strpos( $cred[2], $inserts[1]['user_pass'] ) && false !== strpos( $cred[2], $inserts[2]['user_pass'] ), 'process: the parent\'s email carries both passwords, once' );
$log_blob = json_encode( $GLOBALS['LOG'] );
check( false === strpos( $log_blob, $inserts[1]['user_pass'] ) && false === strpos( $log_blob, $inserts[2]['user_pass'] ), 'process: no password reaches the plugin log' );
check( false === strpos( json_encode( $GLOBALS['TRANSIENTS'] ) . json_encode( $GLOBALS['OPTIONS'] ), $inserts[2]['user_pass'] ), 'process: no password is stored in options or transients' );

// Rollback: a child user fails part-way — nothing remains, nobody is signed in or emailed.
reset_world();
$GLOBALS['FAIL_USER_AT'] = 3; // parent ok, first child ok, second child fails
$r = TR_Online_Registration::process( good() );
check( ! empty( $r['errors']['general'] ), 'rollback: a failed child account returns an error, not a half registration' );
check( in_array( 'ROLLBACK', wpdb()->queries, true ) && ! in_array( 'COMMIT', wpdb()->queries, true ), 'rollback: ROLLBACK issued, COMMIT never' );
check( 0 === count( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' ) ), 'rollback: no invoice is written' );
check( empty( $GLOBALS['CALLS']['auth_cookie'] ) && empty( $GLOBALS['CALLS']['mail'] ), 'rollback: nobody signed in, no email at all' );
check( [ 100, 101 ] === ( $GLOBALS['CALLS']['clean_user_cache'] ?? [] ), 'rollback: every created user\'s cache is dropped (parent and the one child)' );

reset_world();
wpdb()->fail_on = 'INSERT INTO wp_tr_invoices';
$r = TR_Online_Registration::process( good() );
check( ! empty( $r['errors']['general'] ) && in_array( 'ROLLBACK', wpdb()->queries, true ) && [ 100, 101, 102 ] === ( $GLOBALS['CALLS']['clean_user_cache'] ?? [] ), 'rollback: a failed invoice insert rolls back parent AND child users' );

// ============================================================================
// 5. Mail suppression
// ============================================================================
reset_world();
check( true === TR_Online::is_placeholder_email( 'child-abc@students.tangnest.invalid' ) && false === TR_Online::is_placeholder_email( 'a@tangnest.rw' ), 'mail: only .invalid is a placeholder' );
check( false === TR_Online::filter_pre_wp_mail( null, [ 'to' => 'child-abc@students.tangnest.invalid', 'subject' => 'Enrolled' ] ), 'mail: a message to a .invalid address is dropped (wp_mail never sends)' );
check( 0 === count( $GLOBALS['WP_MAIL'] ), 'mail: and nothing is re-sent' );
check( 'info' === ( end( $GLOBALS['LOG'] )[0] ?? '' ) && false !== strpos( end( $GLOBALS['LOG'] )[1], '.invalid' ), 'mail: the drop is logged' );
check( false === TR_Online::filter_pre_wp_mail( null, [ 'to' => [ 'a@students.tangnest.invalid', 'Kid <b@students.tangnest.invalid>' ], 'subject' => 'x' ] ), 'mail: a list of only placeholders (incl. "Name <addr>") is dropped' );
reset_world();
check( null === TR_Online::filter_pre_wp_mail( null, [ 'to' => 'parent@example.com', 'subject' => 'Hello' ] ), 'mail: a real recipient passes through untouched' );
check( true === TR_Online::filter_pre_wp_mail( null, [ 'to' => [ 'teacher@example.com', 'c@students.tangnest.invalid' ], 'subject' => 'Enrolled', 'message' => 'm' ] ) && 1 === count( $GLOBALS['WP_MAIL'] ) && [ 'teacher@example.com' ] === $GLOBALS['WP_MAIL'][0]['to'], 'mail: a mixed list is re-sent to the real recipient only' );
check( true === TR_Online::filter_pre_wp_mail( true, [ 'to' => 'c@students.tangnest.invalid' ] ), 'mail: an earlier filter\'s decision is never overridden' );

$child = new WP_User(); $child->ID = 150; $child->user_email = 'kid@example.com'; $GLOBALS['USERMETA'][150][ TR_Online::META_CHILD_FAMILY ] = 7;
$other = new WP_User(); $other->ID = 151; $other->user_email = 'parent@example.com';
check( false === TR_Online::filter_child_notification( true, $child ) && true === TR_Online::filter_child_notification( true, $other ), 'mail: new-user notification suppressed for a child account only' );
check( false === TR_Online::filter_child_user_email( true, $child ) && true === TR_Online::filter_child_user_email( true, $other ), 'mail: password/email-change notices suppressed for a child account only' );

// ============================================================================
// 6. Passwords and usernames
// ============================================================================
$seen = [];
for ( $i = 0; $i < 2000; $i++ ) { $seen[] = TR_Online::generate_password(); }
check( 2000 === count( preg_grep( '/^[a-z]{4,6}[0-9]{2}$/', $seen ) ), 'password: always a word of 4 to 6 letters and two digits' );
$words = array_unique( array_map( static fn( $p ) => substr( $p, 0, -2 ), $seen ) ); $ends = array_unique( array_map( static fn( $p ) => substr( $p, -2 ), $seen ) );
check( [] === array_diff( $words, ( new ReflectionClassConstant( TR_Online::class, 'WORDS' ) )->getValue() ) && count( $words ) > 70 && count( $ends ) > 90, 'password: words from the plugin\'s own list, and the whole range is used' );
check( 1 === preg_match( '/^student[0-9]+$/', TR_Online::generate_username( '!!!' ) ), 'username: an unusable first name falls back to "student"' );
check( 1 === preg_match( '/^[a-z]{1,14}[0-9]+$/', TR_Online::generate_username( 'Byron-Alexander The Great' ) ), 'username: lower case, letters only, capped' );

// ============================================================================
// 7. Enrollment on payment
// ============================================================================
reset_world();
$GLOBALS['INVOICE']  = (object) [ 'id' => 900, 'family_id' => 60, 'status' => 'paid', 'amount' => '100.00' ];
$GLOBALS['FAMILY']   = (object) [ 'id' => 60, 'family_type' => 'online', 'package_id' => 41, 'parent_user_id' => 100, 'billing_day' => null ];
$GLOBALS['STUDENTS'] = [ (object) [ 'id' => 1, 'family_id' => 60, 'wp_user_id' => 201, 'status' => 'active' ], (object) [ 'id' => 2, 'family_id' => 60, 'wp_user_id' => 202, 'status' => 'active' ] ];
foreach ( [ 201, 202 ] as $uid ) { $u = new WP_User(); $u->ID = $uid; $GLOBALS['USERS'][ $uid ] = $u; }
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { return $GLOBALS['FAMILY']; }
	if ( false !== strpos( $sql, 'wp_tr_programs' ) ) { return online_pkg(); }
	return null;
};
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_students' ) ) { return $GLOBALS['STUDENTS']; }
	return [];
};

// 7a. Tutor inactive: no fatal, a visible failure.
$res = TR_Online::enroll_for_invoice( 900, 'payment' );
check( false === $res['ok'] && false !== strpos( $res['message'], 'Tutor LMS is not active' ), 'enroll: with Tutor inactive it fails cleanly (no fatal)' );
check( isset( TR_Online::failures()[900] ), 'enroll: and records an admin-visible failure' );
check( 'error' === ( $GLOBALS['LOG'][0][0] ?? '' ), 'enroll: and logs an error' );

// Tutor appears.
class Fake_Tutor {
	public array $enrolled = []; public array $do_enroll_calls = []; public bool $fail = false;
	public function is_enrolled( $course, $user ) { return ! empty( $this->enrolled[ $course ][ $user ] ); }
	public function db_rows( int $c, int $u ): array { return empty( $this->enrolled[ $c ][ $u ] ) ? [] : [ [ 'id' => 5000 + $u, 'status' => 'completed' ] ]; }
	public function do_enroll( $course, $order, $user, $fire = true ) {
		$this->do_enroll_calls[] = [ $course, $order, $user, $fire ];
		if ( $this->fail ) { return 0; }
		$this->enrolled[ $course ][ $user ] = true; return 5000 + $user;
	}
}
$GLOBALS['TUTOR'] = new Fake_Tutor();
if ( ! function_exists( 'tutor_utils' ) ) { function tutor_utils() { return $GLOBALS['TUTOR']; } } // conditional: defined only now, not hoisted

$res = TR_Online::enroll_for_invoice( 900, 'payment' );
check( true === $res['ok'] && 2 === $res['enrolled'] && 0 === $res['already'], 'enroll: both children enrolled' );
check( [ [ 9001, 0, 201, true ], [ 9001, 0, 202, true ] ] === $GLOBALS['TUTOR']->do_enroll_calls, 'enroll: do_enroll( course, 0, child user ) — never our invoice id as a Tutor order — with the hook left firing' );
check( empty( TR_Online::failures() ), 'enroll: a clean run clears the failure' );
check( 900 === $GLOBALS['USERMETA'][201][ TR_Online::META_ENROLLED_VIA ], 'enroll: each enrolled child is marked with the invoice' );
$res = TR_Online::enroll_for_invoice( 900, 'payment' );
check( true === $res['ok'] && 0 === $res['enrolled'] && 2 === $res['already'] && 2 === count( $GLOBALS['TUTOR']->do_enroll_calls ), 'enroll: a replay (webhook retry) enrolls nobody twice' );
$res = TR_Online::enroll_for_invoice( 900, 'admin' );
check( 0 === $res['enrolled'] && 2 === count( $GLOBALS['TUTOR']->do_enroll_calls ), 'enroll: the admin/CLI re-run is idempotent too' );

$GLOBALS['TUTOR'] = new Fake_Tutor();
$GLOBALS['INVOICE']->status = 'pending';
$res = TR_Online::enroll_for_invoice( 900, 'admin' );
check( false === $res['ok'] && empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'enroll: an unpaid invoice is refused' );
$GLOBALS['INVOICE']->status = 'waived';
$res = TR_Online::enroll_for_invoice( 900, 'cli' );
check( false === $res['ok'] && empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'enroll: a WAIVED invoice is refused by the re-run' );
$GLOBALS['INVOICE']->status = 'paid';
$GLOBALS['FAMILY']->family_type = 'programme';
$res = TR_Online::enroll_for_invoice( 900, 'cli' );
check( false === $res['ok'] && empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'enroll: a programme family\'s invoice is never touched' );
$GLOBALS['FAMILY']->family_type = 'online';

// The hook: waived/cancelled-before-paid does not auto-enroll; failure to enroll is a failure, not silence.
$GLOBALS['TUTOR'] = new Fake_Tutor();
TR_Online::on_invoice_paid( 900, 'waived' );
check( empty( $GLOBALS['TUTOR']->do_enroll_calls ) && isset( TR_Online::failures()[900] ), 'hook: an invoice that was waived before it was paid does NOT auto-enroll, and tells an admin' );
TR_Online::clear_failure( 900 );
TR_Online::on_invoice_paid( 900, 'pending' );
check( 2 === count( $GLOBALS['TUTOR']->do_enroll_calls ), 'hook: a normal pending->paid enrolls the children' );
$GLOBALS['TUTOR'] = new Fake_Tutor(); $GLOBALS['TUTOR']->fail = true;
TR_Online::on_invoice_paid( 900, 'pending' );
check( isset( TR_Online::failures()[900] ), 'hook: do_enroll failing leaves an admin-visible failure' );
$GLOBALS['FAMILY']->family_type = 'programme';
$GLOBALS['TUTOR'] = new Fake_Tutor();
TR_Online::on_invoice_paid( 900, 'pending' );
check( empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'hook: a payment on a programme/camp family does nothing at all' );
$GLOBALS['FAMILY']->family_type = 'online';

// The payment hook is fired by TR_Invoices::mark_paid itself — so admin "Record payment" and the webhook both enroll.
reset_world();
$GLOBALS['INVOICE'] = (object) [ 'id' => 901, 'family_id' => 60, 'status' => 'pending', 'amount' => '100.00' ];
wpdb()->rows_affected = 1;
TR_Invoices::mark_paid( 901, [ 'payment_method' => 'cash' ] );
check( [ [ 901, 'pending' ] ] === ( $GLOBALS['HOOKS']['tr_invoice_paid'] ?? [] ), 'mark_paid: fires tr_invoice_paid once, with the previous status' );
$GLOBALS['INVOICE']->status = 'paid';
$GLOBALS['HOOKS'] = [];
TR_Invoices::mark_paid( 901, [] );
check( empty( $GLOBALS['HOOKS']['tr_invoice_paid'] ?? [] ), 'mark_paid: already paid => no second event (webhook replay)' );
$GLOBALS['INVOICE']->status = 'waived';
TR_Invoices::mark_paid( 901, [] );
check( [ [ 901, 'waived' ] ] === ( $GLOBALS['HOOKS']['tr_invoice_paid'] ?? [] ), 'mark_paid: previous status waived is passed along, so the listener can refuse it' );

// ============================================================================
// 8. Parent dashboard: reset a child's password (ownership rules)
// ============================================================================
$src = file_get_contents( __DIR__ . '/../includes/class-tr-online.php' );
check( false !== strpos( $src, 'TR_Families::get_online_by_user( get_current_user_id() )' ) && false !== strpos( $src, '(int) $student->family_id !== (int) $family->id' ), 'reset: the family comes from the signed-in user and the child must belong to it' );
check( false !== strpos( $src, 'META_CHILD_FAMILY, true ) !== (int) $family->id' ), 'reset: the account must be a child account of THIS family' );
check( 1 === preg_match( '/wp_set_password\( \$password, \$child->ID \);/', $src ) && 0 === preg_match( '/TR_Logger::[a-z]+\([^;]*\$password/s', $src ), 'reset: sets the password via wp_set_password (no email) and never logs it' );
check( 0 === preg_match( '/(set_transient|update_option|update_user_meta)\([^;]*\$password/s', $src ), 'reset: never written anywhere by this class; only TR_Child_Passwords keeps an (encrypted) copy' );

// ============================================================================
// 9. Settings: the checkbox saves, on its own option
// ============================================================================
require_once __DIR__ . '/../includes/admin/class-tr-settings-page.php';
$GLOBALS['IS_ADMIN'] = true;
$post_online = static function ( array $post ): array {
	$GLOBALS['LOG'] = [];
	$_POST = array_merge( [ 'tr_online_settings_nonce' => 'good-nonce', 'online_registration_page_id' => '20600', 'online_notify_email' => 'info.tangnest@gmail.com', 'online_consent_text' => '' ], $post );
	try { TR_Settings_Page::maybe_handle_submit(); } catch ( RedirectCalled $e ) {}
	$_POST = [];
	return $GLOBALS['OPTIONS'][ TR_Online::OPTION ];
};
$saved = $post_online( [ 'online_registration_enabled' => '1' ] );
check( true === $saved['enabled'] && 20600 === $saved['page_id'], 'settings: ticked box saves enabled => true' );
$saved = $post_online( [ 'online_registration_enabled' => '0' ] );
check( false === $saved['enabled'], 'settings: unticked box (hidden 0) saves enabled => false' );
$saved = $post_online( [] );
check( false === $saved['enabled'] && false === ( end( $GLOBALS['LOG'] )[2]['field_present'] ?? null ), 'settings: field absent saves false and the log says the field never arrived' );
$saved = $post_online( [ 'online_registration_enabled' => '1' ] );
check( true === $saved['enabled'] && true === ( end( $GLOBALS['LOG'] )[2]['field_present'] ?? null ) && '1' === ( end( $GLOBALS['LOG'] )[2]['raw_value'] ?? null ), 'settings: ticking again turns it on; the log records field_present and the raw value' );
check( ! isset( $GLOBALS['OPTIONS'][ TR_Camp_Registration::OPTION ] ), 'settings: the camp form\'s option is never touched' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true, 'consent_text' => '' ];
check( TR_Online::default_consent_text() === TR_Online::settings()['consent_text'], 'settings: blank consent text falls back to the default' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true, 'consent_text' => 'My own words.' ];
check( 'My own words.' === TR_Online::settings()['consent_text'], 'settings: the consent wording is editable' );
$settings_src = file_get_contents( __DIR__ . '/../includes/admin/class-tr-settings-page.php' );
check( 1 === preg_match( '/<input type="hidden" name="online_registration_enabled" value="0">\s*<input type="checkbox" name="online_registration_enabled" value="1"/', $settings_src ), 'settings: rendered input name matches the key the handler reads, hidden 0 first' );

// ============================================================================
// 10. The submit handler: off switch, honeypot, rate limit; and the form
// ============================================================================
function post_online( array $o = [], ?string $token = null ): array {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REMOTE_ADDR']    = $o['__ip'] ?? '203.0.113.9';
	unset( $o['__ip'] );
	$_POST = array_merge( [
		'tr_online_register' => '1', 'tr_online_nonce' => 'good-nonce', 'tr_online_ts' => $token ?? TR_Camp_Registration::make_time_token( time() - 30 ),
		'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'new@example.com', 'phone' => '+250788123456', 'package_id' => 41, 'consent' => '1',
		'children' => [ [ 'first_name' => 'Byron', 'last_name' => 'Lovelace', 'email' => '' ] ],
	], $o );
	try { ( new TR_Online_Registration() )->maybe_handle_submit(); return [ 'result' => 'returned' ]; }
	catch ( RedirectCalled $r ) { return [ 'result' => 'redirect', 'url' => $r->url ]; }
	catch ( DieCalled $d ) { return [ 'result' => 'die' ]; }
}
$GLOBALS['TEST_ROW_FN']     = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { return (object) [ 'id' => 1, 'family_type' => 'online', 'parent_user_id' => $GLOBALS['LAST_INSERTED_USER'] ?? 100, 'billing_day' => null, 'package_id' => 41 ]; }
	return online_pkg();
};
$GLOBALS['TEST_RESULTS_FN'] = static fn( $sql ) => [ online_pkg() ];

reset_world();
unset( $GLOBALS['OPTIONS'][ TR_Online::OPTION ] );
check( false === TR_Online::settings()['enabled'] && 0 === TR_Online::settings()['page_id'], 'default: a fresh install / upgrade has online registration OFF and no page' );
check( false !== strpos( ( new TR_Online_Registration() )->render_shortcode(), 'Registration is not open' ) && 'die' === post_online()['result'], 'default: with no setting saved the shortcode is closed and a POST is refused' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => false ];
$r = post_online();
check( 'die' === $r['result'] && empty( $GLOBALS['CALLS']['wp_insert_user'] ), 'handler: disabled => refused, nothing written' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true, 'page_id' => 12 ];
reset_world();
$r = post_online( [ 'company_website' => 'http://spam.example' ] );
check( 'redirect' === $r['result'] && false !== strpos( $r['url'], 'tr_online_received' ) && empty( $GLOBALS['CALLS']['wp_insert_user'] ), 'handler: honeypot => silent "received" redirect, nothing written' );
reset_world();
$r = post_online( [], TR_Camp_Registration::make_time_token( time() - 1 ) );
check( 'redirect' === $r['result'] && empty( $GLOBALS['CALLS']['wp_insert_user'] ), 'handler: a form submitted in under 3 seconds is silently discarded' );
reset_world();
$r = post_online( [ 'tr_online_nonce' => 'bad' ] );
check( 'returned' === $r['result'] && empty( $GLOBALS['CALLS']['wp_insert_user'] ), 'handler: a bad nonce is refused' );
reset_world();
$r = post_online( [ 'children' => kids( 5 ), '__ip' => '198.51.100.1' ] );
check( 'returned' === $r['result'] && empty( $GLOBALS['CALLS']['wp_insert_user'] ) && ! wpdb()->sql_matching( 'INSERT' ), 'handler: 5 children => rejected, nothing written' );
reset_world();
$r = post_online( [ 'email' => 'taken@example.com', '__ip' => '198.51.100.2' ] );
check( 'returned' === $r['result'] && empty( $GLOBALS['CALLS']['wp_insert_user'] ), 'handler: a repeat parent email => rejected, nothing written' );
$ok = null;
reset_world();
$results = [];
for ( $i = 0; $i < 7; $i++ ) { $results[] = post_online( [ '__ip' => '198.51.100.77', 'email' => "p{$i}@example.com" ] )['result']; } // the rate-limit bucket must persist between these
check( [ 'redirect', 'redirect', 'redirect', 'redirect', 'redirect', 'returned', 'returned' ] === $results, 'handler: 5 accepted from one IP in an hour, the 6th and 7th refused (rate limit)' );
reset_world();
$r = post_online( [ '__ip' => '198.51.100.88' ] );
check( 'redirect' === $r['result'] && 'http://example.test/dashboard/' === $r['url'], 'handler: success redirects to the parent dashboard' );

$GLOBALS['IS_ADMIN'] = false; $_GET = [];
$prop = new ReflectionProperty( TR_Online_Registration::class, 'state' ); $prop->setAccessible( true ); $prop->setValue( null, [] );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true, 'page_id' => 12 ];
$html = ( new TR_Online_Registration() )->render_shortcode();
check( false !== strpos( $html, 'Register for an online course' ) && false !== strpos( $html, 'name="consent"' ) && false !== strpos( $html, 'name="children[0][email]"' ), 'form: heading, consent box and the optional child email field render' );
check( false === strpos( $html, 'name="amount"' ) && false === strpos( $html, 'name="price"' ), 'form: there is no amount field to tamper with' );
check( false !== strpos( $html, 'data-max="4"' ), 'form: the child-row limit shown to the browser is 4' );
check( false !== strpos( $html, 'name="tr_online_nonce"' ) && false !== strpos( $html, 'name="tr_online_ts"' ) && false !== strpos( $html, 'name="company_website"' ), 'form: nonce, time token and honeypot present' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => false ];
check( false !== strpos( ( new TR_Online_Registration() )->render_shortcode(), 'Registration is not open at the moment.' ), 'form: disabled => a plain closed message, never blank' );

// The camp form's own behaviour is unchanged by all of this.
check( 8 === TR_Programs::REGISTRATION_MAX_CHILDREN && 4 === TR_Online::MAX_CHILDREN, 'camp form: still limited by its own constant (8); online uses its own (4)' );


// ============================================================================
// 11. v0.14.0 — free trials
// ============================================================================
// An in-memory family/invoice/Tutor model so the compare-and-set SQL, the
// reminder flags and the enrollment status changes are exercised for real.
class Tutor2 {
	public array $rows = [];          // [ course ][ user ] => [ id, status ]
	public array $do_enroll_calls = [];
	public int $max = 25;
	private int $next = 7000;
	private function row( $c, $u ) { return $this->rows[ $c ][ $u ] ?? null; }
	public function db_rows( int $c, int $u ): array { return array_filter( [ $this->row( $c, $u ) ] ); }
	public function is_enrolled( $c, $u, bool $complete = true ) {
		$r = $this->row( $c, $u );
		if ( ! $r || ( $complete && 'completed' !== $r['status'] ) ) { return false; }
		return (object) [ 'ID' => $r['id'] ];
	}
	/** This site sells through WooCommerce: monetize_by = wc and a PAID course. Live and staging run free Tutor LMS 4.2.5 (section 13 models its is_enrolled()). */
	public bool $paid_wc = false;
	/** Users for whom Tutor blows up (any other error). */
	public array $explode_for = [];
	public function do_enroll( $c, $order, $u, $fire = true ) {
		$this->do_enroll_calls[] = [ $c, $order, $u, $fire ];
		if ( in_array( $u, $this->explode_for, true ) ) { throw new RuntimeException( 'Tutor exploded for user ' . $u ); }
		if ( $r = $this->row( $c, $u ) and 'completed' === $r['status'] ) { return $r['id']; }
		// Tutor looks for a COMPLETED enrollment only, so a cancelled/pending one is NOT reused: a second row.
		$id = $this->next++;
		$this->rows[ $c ][ $u ] = [ 'id' => $id, 'status' => $this->paid_wc ? 'pending' : 'completed' ]; // a paid course => 'pending'
		$this->all[] = $id;
		if ( $this->paid_wc && $order ) {
			// wc_get_order( $order ) is false for our invoice id; Tutor then calls ->update_meta_data() on it.
			throw new Error( 'Call to a member function update_meta_data() on bool' );
		}
		return $id;
	}
	public array $all = [];
	public function cancel_course_enrol( $c, $u, $status = 'canceled' ) {
		if ( 'cancel' === $status ) { throw new RuntimeException( 'Tutor die()s on "cancel"' ); }
		if ( $this->row( $c, $u ) && 'completed' === $this->rows[ $c ][ $u ]['status'] ) { $this->rows[ $c ][ $u ]['status'] = $status; }
	}
	public function update_enrollments( string $status, array $ids, bool $hook = true ) {
		foreach ( $this->rows as $c => $users ) { foreach ( $users as $u => $r ) { if ( in_array( $r['id'], $ids, true ) ) { $this->rows[ $c ][ $u ]['status'] = $status; } } }
		return true;
	}
	public function get_course_settings( $c, $k ) { return 'maximum_students' === $k ? $this->max : 0; }
	public function count_enrolled_users_by_course( $c ) {
		$n = 0; foreach ( $this->rows[ $c ] ?? [] as $r ) { if ( 'completed' === $r['status'] ) { $n++; } } return $n;
	}
	public function status_of( $c, $u ) { return $this->rows[ $c ][ $u ]['status'] ?? 'none'; }
	public function count_records( $c ) { return count( $this->rows[ $c ] ?? [] ); }
}

function _n( $s, $p, $n, $d = '' ) { return 1 === (int) $n ? $s : $p; }
function current_datetime() { return new DateTimeImmutable( '2026-12-16 10:00:00', new DateTimeZone( 'Africa/Kigali' ) ); }
function wp_timezone() { return new DateTimeZone( 'Africa/Kigali' ); }
if ( ! class_exists( 'TR_IremboPay_Settings' ) ) { class TR_IremboPay_Settings {
	public static function is_enabled(): bool { return true; }
	public static function test_label_html(): string { return ''; }
} }
if ( ! class_exists( 'TR_Payment' ) ) { class TR_Payment {
	public static function payment_page_url( int $id ): string { return 'http://example.test/pay/' . $id; }
	public static function is_payable( object $invoice ): bool { return true; }
	public static function parents_can_pay( object $invoice ): bool { return true; }
	public static function can_check( object $invoice ): bool { return false; }
	public static function check_messages(): array { return []; }
} }

$GLOBALS['TUTOR'] = new Tutor2();
$GLOBALS['TV']    = [ 'phones' => [], 'active' => 0 ]; // get_var model

function fam_reset( array $o = [] ): void {
	$GLOBALS['FAM'] = (object) array_merge( [
		'id' => 60, 'family_type' => 'online', 'package_id' => 41, 'parent_user_id' => 100, 'billing_day' => null,
		'trial_status' => 'active', 'trial_days' => 8, 'trial_ends_at' => '2026-12-24 23:59:59', 'trial_phone' => '250788123456',
		'trial_reminded_early' => 0, 'trial_reminded_last' => 0,
	], $o );
	$GLOBALS['INVOICE'] = (object) [ 'id' => 900, 'family_id' => 60, 'status' => 'pending', 'amount' => '100.00', 'due_date' => '2026-12-24' ];
	$GLOBALS['STUDENTS'] = [ (object) [ 'id' => 1, 'family_id' => 60, 'wp_user_id' => 201, 'status' => 'active' ], (object) [ 'id' => 2, 'family_id' => 60, 'wp_user_id' => 202, 'status' => 'active' ] ];
	$GLOBALS['TUTOR'] = new Tutor2();
	$GLOBALS['TUTOR']->rows[9001] = [ 201 => [ 'id' => 1, 'status' => 'completed' ], 202 => [ 'id' => 2, 'status' => 'completed' ] ];
	reset_world();
	foreach ( [ 100, 201, 202 ] as $uid ) { $u = new WP_User(); $u->ID = $uid; $u->user_email = 100 === $uid ? 'ada@example.com' : "child-$uid@students.tangnest.invalid"; $u->display_name = 'Ada'; $GLOBALS['USERS'][ $uid ] = $u; }
	$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true, 'trial_grace_days' => 2, 'trial_reminder_days' => 3, 'max_active_trials' => 20 ];
	unset( $GLOBALS['OPTIONS'][ TR_Online::FAILURES_OPTION ] ); // a clean slate: failures persist across tests otherwise
}
// The compare-and-set SQL the class issues, interpreted against $GLOBALS['FAM'].
$GLOBALS['TEST_QUERY_FN'] = static function ( $sql, $db ) {
	$f = $GLOBALS['FAM'] ?? null;
	if ( ! $f ) { return 1; }
	if ( preg_match( "/SET trial_status = '(\w+)'(.*) WHERE id = (\d+) AND trial_status IN \((.*)\)/s", $sql, $m ) && false === strpos( $sql, 'trial_ends_at = \'' ) ) {
		preg_match_all( "/'(\w+)'/", $m[4], $in );
		$ok = in_array( $f->trial_status, $in[1], true );
		$db->rows_affected = $ok ? 1 : 0;
		if ( $ok ) { $f->trial_status = $m[1]; if ( false !== strpos( $m[2], 'trial_ends_at = NULL' ) ) { $f->trial_ends_at = null; } }
		return 1;
	}
	if ( preg_match( '/SET (trial_reminded_\w+) = 1 WHERE id = \d+ AND \1 = 0 AND trial_status = \'active\'/', $sql, $m ) ) {
		$ok = 0 === (int) $f->{ $m[1] } && 'active' === $f->trial_status;
		$db->rows_affected = $ok ? 1 : 0;
		if ( $ok ) { $f->{ $m[1] } = 1; }
		return 1;
	}
	if ( preg_match( "/SET trial_status = 'active', trial_ends_at = '([^']+)', trial_reminded_early = 0, trial_reminded_last = 0 WHERE id/", $sql, $m ) ) {
		$f->trial_status = 'active'; $f->trial_ends_at = $m[1]; $f->trial_reminded_early = 0; $f->trial_reminded_last = 0; $db->rows_affected = 1; return 1;
	}
	if ( preg_match( "/SET due_date = '([^']+)'.*wp_tr_invoices|wp_tr_invoices SET due_date = '([^']+)'/", $sql, $m ) ) {
		$GLOBALS['INVOICE']->due_date = $m[1] ?: $m[2]; return 1;
	}
	if ( false !== strpos( $sql, 'SET trial_status = \'active\', trial_days' ) && preg_match( "/trial_days = (\d+), trial_ends_at = '([^']+)', trial_phone = '([^']*)'/", $sql, $m ) ) {
		$GLOBALS['FAM'] = (object) array_merge( (array) $GLOBALS['FAM'], [ 'trial_status' => 'active', 'trial_days' => (int) $m[1], 'trial_ends_at' => $m[2], 'trial_phone' => $m[3] ] );
		return 1;
	}
	return 1;
};

// ---- the decision ---------------------------------------------------------
reset_world();
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true ];
check( 2 === TR_Online::settings()['trial_grace_days'] && 3 === TR_Online::settings()['trial_reminder_days'] && 20 === TR_Online::settings()['max_active_trials'], 'trial settings: defaults are grace 2, reminder 3, max 20 trials' );
check( false !== strpos( TR_Online::settings()['trial_terms_text'], '{days}' ), 'trial settings: default terms wording carries {days} and {date}' );
check( 0 === TR_Online_Trials::package_trial_days( online_pkg() ) && 8 === TR_Online_Trials::package_trial_days( online_pkg( [ 'trial_days' => 8 ] ) ) && 60 === TR_Online_Trials::package_trial_days( online_pkg( [ 'trial_days' => 500 ] ) ), 'trial days: NULL = none, and the hard maximum (60) is enforced on read' );
check( '250788123456' === TR_Online_Trials::phone_digits( '+250 788 123 456' ) && '250788123456' === TR_Online_Trials::phone_digits( '+250788123456' ), 'phone: compared as digits with the country code' );
check( '2026-12-24' === TR_Online_Trials::end_date_for( 8 ) && '2026-12-18' === TR_Online_Trials::end_date_for( 2 ), 'dates: a trial ends on the last local day (today + N)' );

$GLOBALS['TUTOR'] = new Tutor2();
$GLOBALS['TEST_VAR_FN'] = static function ( $sql ) { return false !== strpos( $sql, 'trial_phone' ) ? ( $GLOBALS['TV']['phone_used'] ?? 0 ) : ( $GLOBALS['TV']['active'] ?? 0 ); };
$GLOBALS['TV'] = [];
$pkg8 = online_pkg( [ 'trial_days' => 8 ] );
check( [ true, '' ] === [ ( $d = TR_Online_Trials::decide( $pkg8, '+250788123456', 2 ) )['grant'], $d['reason'] ] && '2026-12-24' === $d['end_date'] && 8 === $d['days'], 'decide: package with a trial, new phone, room => granted, ends 24 Dec' );
check( 'none' === TR_Online_Trials::decide( online_pkg(), '+250788123456', 2 )['reason'], 'decide: package without trial => no trial (v0.13.0 behaviour)' );
$GLOBALS['TV']['phone_used'] = 1;
check( 'phone' === TR_Online_Trials::decide( $pkg8, '+250788123456', 2 )['reason'], 'decide: a phone that already had a trial => refused (pay-first)' );
$GLOBALS['TV'] = [ 'active' => 20 ];
check( 'cap' === TR_Online_Trials::decide( $pkg8, '+250788123456', 2 )['reason'] && true === TR_Online_Trials::cap_reached(), 'decide: max_active_trials reached => refused' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ] = [ 'enabled' => true, 'max_active_trials' => 0 ];
check( 'cap' !== TR_Online_Trials::decide( $pkg8, '+250788123456', 2 )['reason'], 'decide: max_active_trials 0 = unlimited' );
$GLOBALS['TV'] = [];
$GLOBALS['TUTOR']->rows[9001] = [ 1 => [ 'id' => 1, 'status' => 'completed' ] ]; $GLOBALS['TUTOR']->max = 2;
check( 'seats' === TR_Online_Trials::decide( $pkg8, '+250788123456', 2 )['reason'], 'decide: course without enough free places => refused, never over-enrolled' );
$GLOBALS['TUTOR']->rows[9001][1]['status'] = 'cancelled';
check( 'seats' !== TR_Online_Trials::decide( $pkg8, '+250788123456', 2 )['reason'], 'seats: a suspended (cancelled) trial frees its place' );

// ---- registration with a trial -------------------------------------------
fam_reset();
$GLOBALS['TUTOR'] = new Tutor2();
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { $f = $GLOBALS['FAM']; $f->parent_user_id = 100; return $f; }
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
	return online_pkg( [ 'trial_days' => 8 ] );
};
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return [ $GLOBALS['INVOICE'] ]; }
	if ( false !== strpos( $sql, 'wp_tr_students' ) ) { return $GLOBALS['STUDENTS']; }
	return [ online_pkg( [ 'trial_days' => 8 ] ) ];
};
$GLOBALS['FAM']->trial_status = 'none';
$v = TR_Online_Registration::validate( good() );
check( isset( $v['errors']['trial_terms'] ), 'trial form: the separate trial tickbox is required when a trial is on offer' );
$v = TR_Online_Registration::validate( good( [ 'trial_terms' => true ] ) );
check( empty( $v['errors'] ) && ! empty( $v['clean']['trial'] ) && 100.0 === $v['clean']['amount'], 'trial form: ticked => trial granted; the amount is unchanged (only WHEN it is due moves)' );
$GLOBALS['TV'] = [ 'active' => 20 ];
$v = TR_Online_Registration::validate( good() );
check( empty( $v['errors'] ) && empty( $v['clean']['trial'] ) && 'cap' === $v['clean']['trial_declined'], 'trial form: trials full => no promise, no tickbox needed, registers pay-first' );
$GLOBALS['TV'] = [ 'phone_used' => 1 ];
$v = TR_Online_Registration::validate( good( [ 'trial_terms' => true ] ) );
check( empty( $v['errors'] ) && empty( $v['clean']['trial'] ) && 'phone' === $v['clean']['trial_declined'], 'trial form: same phone again => NOT rejected, falls back to pay-first' );
$GLOBALS['TV'] = [];

reset_world();
$GLOBALS['FAM']->trial_status = 'none';
$GLOBALS['TUTOR'] = new Tutor2();
$GLOBALS['STUDENTS'] = [ (object) [ 'id' => 1, 'family_id' => 60, 'wp_user_id' => 101, 'status' => 'active' ], (object) [ 'id' => 2, 'family_id' => 60, 'wp_user_id' => 102, 'status' => 'active' ] ];
$r = TR_Online_Registration::process( good( [ 'trial_terms' => true ] ) );
check( empty( $r['errors'] ) && 'active' === $GLOBALS['FAM']->trial_status && 8 === (int) $GLOBALS['FAM']->trial_days && '2026-12-24 23:59:59' === $GLOBALS['FAM']->trial_ends_at, 'trial register: family stamped active, trial_days stored on the family, ends 24 Dec' );
check( '250788123456' === $GLOBALS['FAM']->trial_phone, 'trial register: the normalised phone is stored for the one-trial-per-phone rule' );
check( false !== strpos( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' )[0], "'2026-12-24'" ), 'trial register: the invoice is due on the last trial day' );
check( [ [ 9001, 0, 101, true ], [ 9001, 0, 102, true ] ] === $GLOBALS['TUTOR']->do_enroll_calls, 'trial register: children enrolled at once through do_enroll( course, 0, child ) with the hook left firing' );
$mails = $GLOBALS['CALLS']['mail'] ?? [];
$started = array_values( array_filter( $mails, static fn( $m ) => false !== strpos( $m[1], 'free trial has started' ) ) );
check( 1 === count( $started ) && 'ada@example.com' === $started[0][0] && false !== strpos( $started[0][2], '24 December 2026' ), 'trial register: one "trial started" email to the parent with the end date' );
check( 0 === count( array_filter( $mails, static fn( $m ) => TR_Online::is_placeholder_email( $m[0] ) ) ), 'trial register: nothing is emailed to a placeholder address' );
$cred = array_values( array_filter( $mails, static fn( $m ) => false !== strpos( $m[1], 'learning accounts' ) ) )[0] ?? null;
check( null !== $cred && false !== strpos( $cred[2], 'free trial runs until 24 December 2026' ), 'trial register: the credentials email says the course is open now' );
check( false === strpos( $started[0][2], $GLOBALS['CALLS']['wp_insert_user'][1]['user_pass'] ), 'trial register: the trial email never contains a child password' );

// regression: no trial => nothing is enrolled before payment (v0.13.0)
reset_world();
$GLOBALS['FAM']->trial_status = 'none';
$GLOBALS['TUTOR'] = new Tutor2();
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { $f = $GLOBALS['FAM']; $f->parent_user_id = 100; return $f; }
	return online_pkg();
};
$GLOBALS['TEST_RESULTS_FN'] = static fn( $sql ) => [ online_pkg() ];
$r = TR_Online_Registration::process( good() );
check( empty( $r['errors'] ) && empty( $GLOBALS['TUTOR']->do_enroll_calls ) && 'none' === $GLOBALS['FAM']->trial_status, 'regression: a package with no trial enrolls NOBODY at registration' );
check( false !== strpos( wpdb()->sql_matching( 'INSERT INTO wp_tr_invoices' )[0], "'" . current_time( 'Y-m-d' ) . "'" ), 'regression: a no-trial invoice is still due today' );
check( ! array_filter( $GLOBALS['CALLS']['mail'] ?? [], static fn( $m ) => false !== strpos( $m[1], 'free trial' ) ), 'regression: no trial email for a no-trial registration' );

// pay-first fallback: no "trial started" email, a clear message on the dashboard
reset_world();
$GLOBALS['FAM']->trial_status = 'none';
$GLOBALS['TUTOR'] = new Tutor2();
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { $f = $GLOBALS['FAM']; $f->parent_user_id = 100; return $f; }
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
	return online_pkg( [ 'trial_days' => 8 ] );
};
$GLOBALS['TEST_RESULTS_FN'] = static fn( $sql ) => false !== strpos( $sql, 'wp_tr_invoices' ) ? [ $GLOBALS['INVOICE'] ] : [ online_pkg( [ 'trial_days' => 8 ] ) ];
$GLOBALS['TV'] = [ 'phone_used' => 1 ];
$r = TR_Online_Registration::process( good( [ 'trial_terms' => true ] ) );
check( empty( $r['errors'] ) && empty( $GLOBALS['TUTOR']->do_enroll_calls ) && 'none' === $GLOBALS['FAM']->trial_status, 'fallback: repeat phone => registered pay-first, nobody enrolled' );
check( ! array_filter( $GLOBALS['CALLS']['mail'] ?? [], static fn( $m ) => false !== strpos( $m[1], 'free trial' ) ), 'fallback: no "trial started" email' );
check( 'phone' === ( $GLOBALS['USERMETA'][100][ TR_Online_Trials::META_DECLINED ] ?? '' ), 'fallback: the refusal reason is remembered for the dashboard' );
$GLOBALS['TV'] = [];
fam_reset( [ 'trial_status' => 'none' ] );
$GLOBALS['USERMETA'][100][ TR_Online_Trials::META_DECLINED ] = 'phone';
$b = online_view( $GLOBALS['STUDENTS'] ?? [] );
check( false !== strpos( $b, 'already used a free trial' ) && false !== strpos( $b, 'as soon as your payment is confirmed' ), 'fallback: the dashboard says plainly that the trial is not available and why' );

// ---- the daily job ---------------------------------------------------------
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { return $GLOBALS['FAM']; }
	if ( false !== strpos( $sql, 'wp_tr_programs' ) ) { return online_pkg( [ 'trial_days' => 8 ] ); }
	return null;
};
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'FROM wp_tr_families' ) ) { return 'active' === $GLOBALS['FAM']->trial_status ? [ $GLOBALS['FAM'] ] : []; }
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return [ $GLOBALS['INVOICE'] ]; }
	if ( false !== strpos( $sql, 'wp_tr_students' ) ) { return $GLOBALS['STUDENTS']; }
	return [];
};
$mail_count = static fn( string $needle ) => count( array_filter( $GLOBALS['CALLS']['mail'] ?? [], static fn( $m ) => false !== strpos( $m[1], $needle ) ) );

fam_reset();
$r = TR_Online_Trials::run( '2026-12-20' );
check( 0 === $r['reminded_early'] && 0 === $mail_count( 'ending soon' ), 'job: 4 days left (window 3) => nothing yet' );
$r = TR_Online_Trials::run( '2026-12-21' );
check( 1 === $r['reminded_early'] && 1 === $mail_count( 'ending soon' ), 'job: 3 days before the end => one reminder' );
TR_Online_Trials::run( '2026-12-21' ); TR_Online_Trials::run( '2026-12-22' );
check( 1 === $mail_count( 'ending soon' ), 'job: run twice / again next day => still ONE early reminder (flag)' );
$r = TR_Online_Trials::run( '2026-12-24' );
check( 1 === $r['reminded_last'] && 1 === $mail_count( 'Last day' ), 'job: last day => one last-day reminder' );
TR_Online_Trials::run( '2026-12-24' );
check( 1 === $mail_count( 'Last day' ) && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'job: last-day reminder not repeated; access still open' );
TR_Online_Trials::run( '2026-12-26' );
check( 'active' === $GLOBALS['FAM']->trial_status && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'job: inside the 2-day grace => still active, still open' );
$r = TR_Online_Trials::run( '2026-12-27' );
check( 1 === $r['suspended'] && 'suspended' === $GLOBALS['FAM']->trial_status, 'job: past trial end + grace => suspended' );
check( 'cancelled' === $GLOBALS['TUTOR']->status_of( 9001, 201 ) && 'cancelled' === $GLOBALS['TUTOR']->status_of( 9001, 202 ) && 2 === $GLOBALS['TUTOR']->count_records( 9001 ), 'suspend: enrollments are CANCELLED, not deleted (records still there)' );
check( 1 === $mail_count( 'Course access paused' ), 'suspend: one "access paused" email' );
TR_Online_Trials::run( '2026-12-27' ); TR_Online_Trials::run( '2026-12-30' );
check( 1 === $mail_count( 'Course access paused' ), 'suspend: running the job again sends nothing more' );

// pay after suspension: same enrollment re-approved, no duplicate, no do_enroll
$GLOBALS['INVOICE']->status = 'paid';
TR_Online::on_invoice_paid( 900, 'pending' );
check( 'converted' === $GLOBALS['FAM']->trial_status && null === $GLOBALS['FAM']->trial_ends_at, 'convert: payment after suspension => converted, trial clock cleared' );
check( 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ) && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 202 ), 'convert: access restored' );
check( 2 === $GLOBALS['TUTOR']->count_records( 9001 ) && empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'convert: the existing enrollment was re-approved — no duplicate, do_enroll not called' );
check( 1 === $mail_count( 'Payment received' ), 'convert: one "payment received" email' );
TR_Online::on_invoice_paid( 900, 'pending' );
check( 1 === $mail_count( 'Payment received' ), 'convert: a replayed payment event sends nothing more' );

// pay during the trial
fam_reset();
$GLOBALS['INVOICE']->status = 'paid';
TR_Online::on_invoice_paid( 900, 'pending' );
check( 'converted' === $GLOBALS['FAM']->trial_status && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'convert: paying during the trial converts it, access untouched' );
$r = TR_Online_Trials::run( '2026-12-30' );
check( 0 === $r['suspended'] && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'convert: a converted family is never suspended later' );

// a family left "active" whose invoice was paid without the hook (healing)
fam_reset(); $GLOBALS['INVOICE']->status = 'paid';
$r = TR_Online_Trials::run( '2026-12-21' );
check( 1 === $r['converted'] && 'converted' === $GLOBALS['FAM']->trial_status, 'job: an unconverted family whose invoice is paid is converted, not reminded' );

// waived / cancelled: a human decides
foreach ( [ 'waived', 'cancelled' ] as $st ) {
	fam_reset(); $GLOBALS['INVOICE']->status = $st;
	$r = TR_Online_Trials::run( '2026-12-30' );
	check( 0 === $r['suspended'] && 'active' === $GLOBALS['FAM']->trial_status && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ) && 0 === $mail_count( 'paused' ), "job: a $st invoice during a trial => no auto-suspend, no email" );
}
fam_reset(); $GLOBALS['INVOICE']->status = 'waived';
TR_Online::on_invoice_paid( 900, 'waived' );
check( 'active' === $GLOBALS['FAM']->trial_status && empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'hook: "paid" after waived does not convert or enroll automatically' );

// short trial: only the last-day reminder
fam_reset( [ 'trial_days' => 3, 'trial_ends_at' => '2026-12-19 23:59:59' ] );
TR_Online_Trials::run( '2026-12-16' ); TR_Online_Trials::run( '2026-12-17' ); TR_Online_Trials::run( '2026-12-18' );
check( 0 === $mail_count( 'ending soon' ), 'job: a trial no longer than the reminder window gets no early reminder' );
TR_Online_Trials::run( '2026-12-19' );
check( 1 === $mail_count( 'Last day' ), 'job: ...only the last-day one' );
fam_reset();
$GLOBALS['OPTIONS'][ TR_Online::OPTION ]['trial_grace_days'] = 0;
TR_Online_Trials::run( '2026-12-24' );
check( 'active' === $GLOBALS['FAM']->trial_status, 'grace 0: the last day itself is still open' );
TR_Online_Trials::run( '2026-12-25' );
check( 'suspended' === $GLOBALS['FAM']->trial_status, 'grace 0: suspended the day after' );

// a running trial keeps its own length when the package changes
fam_reset();
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
	if ( false !== strpos( $sql, 'wp_tr_programs' ) ) { return online_pkg( [ 'trial_days' => 30 ] ); }
	return $GLOBALS['FAM'];
};
TR_Online_Trials::run( '2026-12-25' );
check( 'active' === $GLOBALS['FAM']->trial_status && '2026-12-24 23:59:59' === $GLOBALS['FAM']->trial_ends_at, 'package change: package now says 30 days; the running trial still ends 24 Dec' );

// ---- admin: extend / end now ---------------------------------------------
fam_reset();
TR_Online_Trials::run( '2026-12-21' ); TR_Online_Trials::run( '2026-12-24' );
check( 1 === $mail_count( 'ending soon' ) && 1 === $mail_count( 'Last day' ), 'extend setup: both reminders sent' );
$res = TR_Online_Trials::extend( 60, 3, 'admin:test' );
check( $res['ok'] && '2026-12-27' === $res['new_end'] && '2026-12-27 23:59:59' === $GLOBALS['FAM']->trial_ends_at && '2026-12-27' === $GLOBALS['INVOICE']->due_date, 'extend: end date and invoice due date move by 3 days' );
check( 0 === (int) $GLOBALS['FAM']->trial_reminded_early && 0 === (int) $GLOBALS['FAM']->trial_reminded_last, 'extend: both reminders are re-armed' );
TR_Online_Trials::run( '2026-12-27' );
check( 2 === $mail_count( 'Last day' ), 'extend: the last-day reminder fires again on the new last day' );
fam_reset(); check( '2026-12-25' === TR_Online_Trials::extend( 60, 0 )['new_end'], 'extend: days are clamped to at least 1' );

fam_reset();
$res = TR_Online_Trials::end_now( 60, 'admin:test' );
check( $res['ok'] && 'suspended' === $GLOBALS['FAM']->trial_status && 'cancelled' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'end now: suspends immediately, enrollment cancelled (no grace)' );
check( false === TR_Online_Trials::end_now( 60 )['ok'], 'end now: a second click does nothing' );
$res = TR_Online_Trials::extend( 60, 5, 'admin:test' );
check( $res['ok'] && 'active' === $GLOBALS['FAM']->trial_status && '2026-12-21' === $res['new_end'] && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ) && 2 === $GLOBALS['TUTOR']->count_records( 9001 ), 'extend a suspended trial: reactivated from today, same enrollment restored' );
fam_reset( [ 'trial_status' => 'converted' ] );
check( false === TR_Online_Trials::extend( 60, 3 )['ok'], 'extend: a converted family cannot be extended' );
fam_reset(); $GLOBALS['INVOICE']->status = 'waived';
check( false === TR_Online_Trials::extend( 60, 3 )['ok'], 'extend: refused when the invoice is not open' );

// Tutor API use
$src = file_get_contents( __DIR__ . '/../includes/class-tr-online-trials.php' ) . file_get_contents( __DIR__ . '/../includes/class-tr-online.php' );
check( false !== strpos( $src, "cancel_course_enrol( \$course, \$user_id, 'cancelled' )" ) && false === strpos( $src, "'cancel' )" ) && false === strpos( $src, 'DELETE' ) && false === strpos( $src, "'delete'" ), 'suspend: uses Tutor\'s cancel_course_enrol with "cancelled" (never "cancel" which die()s, never "delete")' );
check( 1 === substr_count( $src, 'wpdb->posts' ) && false !== strpos( $src, 'SELECT ID, post_status FROM {$wpdb->posts}' ), 'suspend: wp_posts is only ever READ directly (one SELECT), never written' );

// what the dashboard says
fam_reset();
$b = online_view( $GLOBALS['STUDENTS'] ?? [] );
check( false !== strpos( $b, 'Free trial until 24 December. Pay 100 RWF before then to keep the course.' ) && false !== strpos( $b, 'Trial until 24 December</span>' ) && false !== strpos( $b, 'Pay now' ) && false !== strpos( $b, '/pay/900' ), 'dashboard: a running trial says until when, on top and on the card, with the pay link' );
$GLOBALS['FAM']->trial_status = 'suspended';
$b = online_view( $GLOBALS['STUDENTS'] ?? [] );
check( false !== strpos( $b, 'The free trial is over. Pay 100 RWF to open the course again.' ) && 2 === substr_count( $b, '>Paused</span>' ), 'dashboard: suspended => "The free trial is over", both children Paused' );
$GLOBALS['FAM']->trial_status = 'converted';
$b = online_view( $GLOBALS['STUDENTS'] ?? [] );
check( false === stripos( $b, 'trial' ) && false !== strpos( $b, 'You have 2 children. 100 RWF is still to pay.' ), 'dashboard: converted => no word about a trial' );

// overdue logic: the programme sweep and reminders never see an online invoice
$gen = file_get_contents( __DIR__ . '/../includes/class-tr-invoices.php' );
check( 1 === preg_match( '/function mark_overdue_due_before.*?family_id_in_type\( \'family_id\' \)/s', $gen ), 'overdue: the nightly overdue sweep is programme-scoped (an online invoice is never flagged by it)' );
$rem = file_get_contents( __DIR__ . '/../includes/class-tr-reminder-scheduler.php' );
check( false !== strpos( $rem, 'TR_Invoices::get_list(' ) && false !== strpos( $gen, "TR_Families::family_id_in_type( 'family_id', \$args['family_type'] ?? null )" ), 'overdue: programme reminders read get_list(), which defaults to programme families only' );


// ============================================================================
// 12. v0.14.1 — the enrollment call, against the REAL failure mode
// ============================================================================
// A paid Tutor course on a WooCommerce site: do_enroll() inserts a 'pending'
// row, and a non-zero order id makes it call update_meta_data() on false.
function live_tutor(): Tutor2 { $t = new Tutor2(); $t->paid_wc = true; return $t; }
function kids_students( array $uids ): array { $o = []; foreach ( $uids as $i => $u ) { $o[] = (object) [ 'id' => $i + 1, 'family_id' => 60, 'wp_user_id' => $u, 'status' => 'active' ]; } return $o; }
function live_state( array $o = [] ): void {
	fam_reset( $o );
	$GLOBALS['TUTOR'] = live_tutor();
	$GLOBALS['STUDENTS'] = kids_students( [ 201, 202, 203 ] );
	$u = new WP_User(); $u->ID = 203; $u->user_email = 'child-203@students.tangnest.invalid'; $GLOBALS['USERS'][203] = $u;
	$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
		if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
		if ( false !== strpos( $sql, 'wp_tr_families' ) ) { return $GLOBALS['FAM']; }
		if ( false !== strpos( $sql, 'wp_tr_programs' ) ) { return online_pkg( [ 'trial_days' => 7 ] ); }
		return null;
	};
	$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) {
		if ( false !== strpos( $sql, 'FROM wp_tr_families' ) ) { return 'active' === $GLOBALS['FAM']->trial_status ? [ $GLOBALS['FAM'] ] : []; }
		if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return [ $GLOBALS['INVOICE'] ]; }
		if ( false !== strpos( $sql, 'wp_tr_students' ) ) { return $GLOBALS['STUDENTS']; }
		return [];
	};
	$GLOBALS['TUTOR']->rows = []; // nothing enrolled yet
}
$statuses = static fn() => [ $GLOBALS['TUTOR']->status_of( 9001, 201 ), $GLOBALS['TUTOR']->status_of( 9001, 202 ), $GLOBALS['TUTOR']->status_of( 9001, 203 ) ];

// trial at registration, paid WooCommerce course
live_state();
$res = TR_Online::enroll_trial( 60 );
check( $res['ok'] && 3 === $res['enrolled'] && [ 'completed', 'completed', 'completed' ] === $statuses(), 'live mode, trial: all three children end up COMPLETED (not pending, not left half-done)' );
check( 0 === array_sum( array_map( static fn( $c ) => (int) $c[1], $GLOBALS['TUTOR']->do_enroll_calls ) ), 'live mode, trial: our invoice id is never handed to Tutor as an order' );
check( 3 === $GLOBALS['TUTOR']->count_records( 9001 ), 'live mode, trial: exactly one enrollment row per child' );

// pay-first: enrollment on payment
live_state( [ 'trial_status' => 'none', 'trial_days' => null, 'trial_ends_at' => null ] );
$GLOBALS['INVOICE']->status = 'paid';
TR_Online::on_invoice_paid( 900, 'pending' );
check( [ 'completed', 'completed', 'completed' ] === $statuses() && empty( TR_Online::failures() ), 'live mode, pay-first: enrollment on payment completes all three children' );

// the exact repair state from the live site
live_state();
$GLOBALS['TUTOR']->rows[9001][201] = [ 'id' => 20515, 'status' => 'pending' ]; // left behind by the failed run
$GLOBALS['TUTOR']->rows[9001][203] = [ 'id' => 20600, 'status' => 'completed' ]; // already fine
( new ReflectionMethod( TR_Online::class, 'record_failure' ) )->invoke( null, 900, 'Unexpected error' );
check( true === TR_Online::enrollment_failed( 60 ) && 'failed' === TR_Online::enrollment_state( $GLOBALS['FAM'], $GLOBALS['INVOICE'] ), 'repair setup: the family reads as "enrollment failed"' );
$res = TR_Online::enroll_for_invoice( 900, 'admin' );
check( $res['ok'] && [ 'completed', 'completed', 'completed' ] === $statuses(), 'repair: pending approved, missing created, completed left alone' );
check( 20515 === $GLOBALS['TUTOR']->rows[9001][201]['id'] && 20600 === $GLOBALS['TUTOR']->rows[9001][203]['id'] && 3 === $GLOBALS['TUTOR']->count_records( 9001 ), 'repair: the pending row was approved in place (same id), no duplicates' );
check( 1 === count( $GLOBALS['TUTOR']->do_enroll_calls ) && 202 === $GLOBALS['TUTOR']->do_enroll_calls[0][2], 'repair: do_enroll ran ONLY for the child with no row' );
check( ! TR_Online::enrollment_failed( 60 ) && 'enrolled' === TR_Online::enrollment_state( $GLOBALS['FAM'], $GLOBALS['INVOICE'] ), 'repair: the failure is cleared once all children are in' );
$again = TR_Online::enroll_for_invoice( 900, 'cli' );
check( $again['ok'] && 0 === $again['enrolled'] && 3 === $again['already'] && 1 === count( $GLOBALS['TUTOR']->do_enroll_calls ), 'repair: running it again changes nothing (idempotent)' );

// refusals stay in force
foreach ( [ 'waived', 'cancelled' ] as $st ) {
	live_state(); $GLOBALS['INVOICE']->status = $st;
	$res = TR_Online::enroll_for_invoice( 900, 'admin' );
	check( ! $res['ok'] && empty( $GLOBALS['TUTOR']->do_enroll_calls ), "repair: a $st invoice is still refused" );
}
live_state( [ 'trial_status' => 'suspended' ] );
check( ! TR_Online::enroll_for_invoice( 900, 'admin' )['ok'] && empty( $GLOBALS['TUTOR']->do_enroll_calls ), 'repair: a SUSPENDED trial is not re-enrolled by the re-run' );
live_state( [ 'trial_status' => 'none' ] );
check( ! TR_Online::enroll_for_invoice( 900, 'admin' )['ok'], 'repair: an unpaid pay-first family is still refused' );

// one failing child does not stop the others
live_state();
$GLOBALS['TUTOR']->explode_for = [ 202 ];
$res = TR_Online::enroll_trial( 60 );
check( ! $res['ok'] && 2 === $res['enrolled'] && 1 === $res['failed'], 'per child: one child failing leaves the other two enrolled' );
check( [ 'completed', 'none', 'completed' ] === $statuses(), 'per child: the failing child has nothing half-made, the others are completed' );
check( true === TR_Online::enrollment_failed( 60 ) && 'failed' === TR_Online::enrollment_state( $GLOBALS['FAM'], $GLOBALS['INVOICE'] ), 'per child: the family is flagged, not shown as healthy' );
$errs = array_values( array_filter( $GLOBALS['LOG'], static fn( $l ) => 'error' === $l[0] && false !== strpos( $l[1], 'Tutor call threw' ) ) );
check( 1 === count( $errs ) && 202 === $errs[0][2]['user_id'], 'per child: the failure is logged with the child\'s user id' );
$GLOBALS['TUTOR']->explode_for = [];
check( TR_Online::enroll_for_invoice( 900, 'admin' )['ok'] && [ 'completed', 'completed', 'completed' ] === $statuses(), 'per child: once the cause is gone, the re-run finishes the job' );

// an unexpected Error (the exact live one) inside Tutor is caught, never fatal
live_state();
$GLOBALS['TUTOR']->paid_wc = true; // order id 0 is fine, so force the old behaviour through a direct call
$threw = false;
try { tutor_utils()->do_enroll( 9001, 900, 201 ); } catch ( Error $e ) { $threw = 'Call to a member function update_meta_data() on bool' === $e->getMessage(); }
check( $threw, 'stand-in: reproduces the live error when an invoice id is passed as the order id' );
check( 'pending' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'stand-in: ...and leaves a PENDING row behind, exactly as on the live site' );
check( 'restored' === TR_Online::ensure_course_access( 9001, 201, 900 ) && 'completed' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'repair: that pending row is approved by ensure_course_access' );

// honest state at registration: when enrollment fails, nothing claims access
live_state( [ 'trial_status' => 'none' ] );
$GLOBALS['TUTOR']->explode_for = [ 101 ];
$GLOBALS['STUDENTS'] = kids_students( [ 101, 102 ] );
$GLOBALS['TEST_ROW_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_families' ) ) { $f = $GLOBALS['FAM']; $f->parent_user_id = 100; return $f; }
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return $GLOBALS['INVOICE']; }
	return online_pkg( [ 'trial_days' => 7 ] );
};
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) {
	if ( false !== strpos( $sql, 'wp_tr_invoices' ) ) { return [ $GLOBALS['INVOICE'] ]; }
	if ( false !== strpos( $sql, 'wp_tr_students' ) ) { return $GLOBALS['STUDENTS']; }
	return [ online_pkg( [ 'trial_days' => 7 ] ) ];
};
$r = TR_Online_Registration::process( good( [ 'trial_terms' => true ] ) );
$mails = $GLOBALS['CALLS']['mail'] ?? [];
check( empty( $r['errors'] ) && 'active' === $GLOBALS['FAM']->trial_status, 'honest: the registration itself still succeeds and the trial dates are recorded' );
check( 0 === count( array_filter( $mails, static fn( $m ) => false !== strpos( $m[1], 'free trial has started' ) ) ), 'honest: NO "trial started" email when the children could not be enrolled' );
$cred = array_values( array_filter( $mails, static fn( $m ) => false !== strpos( $m[1], 'learning accounts' ) ) )[0] ?? null;
check( null !== $cred && false === strpos( $cred[2], 'The course is open now' ) && false !== strpos( $cred[2], 'could not open the course' ), 'honest: the credentials email does not say the course is open' );
check( true === TR_Online::enrollment_failed( 60 ), 'honest: the failure is recorded for the admin notice and the Online screen' );
$b = online_view( $GLOBALS['STUDENTS'] ?? [] );
check( false === strpos( $b, 'days left' ) && false !== strpos( $b, 'could not be opened automatically' ), 'honest: the parent banner says access is not open yet, not "N days left"' );
check( '2026-12-23 23:59:59' === $GLOBALS['FAM']->trial_ends_at, 'honest: trial dates are unchanged by the failure (7 days from 16 Dec)' );

// delete tool removes enrollments of every status
live_state();
$GLOBALS['TUTOR']->rows[9001][201] = [ 'id' => 20515, 'status' => 'pending' ];
$deleted_posts = [];
function wp_delete_post( $id, $force = false ) { if ( $GLOBALS['TUTOR'] instanceof Tutor425 ) { return $GLOBALS['TUTOR']->delete_row( $id ); } $GLOBALS['DELETED_POSTS'][] = [ $id, $force ]; foreach ( $GLOBALS['TUTOR']->rows as $c => $us ) { foreach ( $us as $u => $r ) { if ( $r['id'] === $id ) { unset( $GLOBALS['TUTOR']->rows[ $c ][ $u ] ); } } } return (object) []; }
$GLOBALS['DELETED_POSTS'] = [];
$n = TR_Online::delete_child_enrollments( $GLOBALS['FAM'], 201 );
check( 1 === $n && [ [ 20515, true ] ] === $GLOBALS['DELETED_POSTS'] && 'none' === $GLOBALS['TUTOR']->status_of( 9001, 201 ), 'delete tool: a PENDING enrollment row is removed (wp_delete_post, no raw SQL)' );
$GLOBALS['TUTOR']->rows[9001][202] = [ 'id' => 20516, 'status' => 'cancelled' ];
check( 1 === TR_Online::delete_child_enrollments( $GLOBALS['FAM'], 202 ) && 'none' === $GLOBALS['TUTOR']->status_of( 9001, 202 ), 'delete tool: a cancelled (suspended) row is removed too' );
check( 0 === TR_Online::delete_child_enrollments( $GLOBALS['FAM'], 203 ), 'delete tool: a child with no row is a clean no-op' );
$page_src = file_get_contents( __DIR__ . '/../includes/admin/class-tr-online-page.php' );
check( strpos( $page_src, 'delete_child_enrollments' ) < strpos( $page_src, 'wp_delete_user( $user_id )' ), 'delete tool: enrollments are removed BEFORE the user account' );
check( false === strpos( file_get_contents( __DIR__ . '/../includes/class-tr-online.php' ), 'do_enroll( $course_id, $anchor_invoice_id' ), 'source: the invoice id is no longer passed to Tutor\'s do_enroll' );

// ============================================================================
// 13. v0.14.2 — Tutor LMS 4
// ============================================================================
// Modelled on Tutor 4.2.5 (Tutor\Models\EnrollmentModel): is_enrolled() keeps
// its FIRST answer for the rest of the request, "no" included, and with
// $complete = false it finds only completed and pending rows. With $v3 = true it
// behaves like 3.9.5: a "no" is asked again, and any status is found.
class Tutor425 {
	public array $list = [];            // flat rows: id, c, u, status — several per child are possible
	public bool $paid = true;
	public bool $refuse = false;        // do_enroll() returns 0
	public bool $approve_fails = false; // update_enrollments() changes nothing
	public array $do_enroll_calls = [];
	public array $approved = [];
	private array $cache = [];
	private int $next = 8000;
	private bool $v3;
	public function __construct( bool $v3 = false ) { $this->v3 = $v3; }
	public function new_request(): void { $this->cache = []; }
	public function add( int $id, int $c, int $u, string $status ): void { $this->list[] = compact( 'id', 'c', 'u', 'status' ); }
	public function db_rows( int $c, int $u ): array { return array_values( array_filter( $this->list, static fn( $r ) => $r['c'] === $c && $r['u'] === $u ) ); }
	public function statuses( int $c, int $u ): array { return array_column( $this->db_rows( $c, $u ), 'status', 'id' ); }
	public function delete_row( int $id ) { $before = count( $this->list ); $this->list = array_values( array_filter( $this->list, static fn( $r ) => $r['id'] !== $id ) ); return $before > count( $this->list ) ? (object) [] : false; }
	public function is_enrolled( $c, $u, bool $complete = true ) {
		$key = "$c-$u-" . (int) $complete;
		if ( array_key_exists( $key, $this->cache ) && ( ! $this->v3 || $this->cache[ $key ] ) ) { return $this->cache[ $key ]; }
		$found = false;
		foreach ( $this->db_rows( $c, $u ) as $r ) {
			if ( 'completed' === $r['status'] || ( ! $complete && ( $this->v3 || 'pending' === $r['status'] ) ) ) { $found = (object) [ 'ID' => $r['id'] ]; break; }
		}
		return $this->cache[ $key ] = $found;
	}
	public function do_enroll( $c, $order, $u, $fire = true ) {
		$this->do_enroll_calls[] = [ $c, $order, $u, $fire ];
		if ( $this->refuse ) { return 0; }
		if ( $e = $this->is_enrolled( $c, $u ) ) { return $e->ID; }
		$this->add( $id = $this->next++, $c, $u, $this->paid ? 'pending' : 'completed' );
		return $id;
	}
	public function update_enrollments( string $status, array $ids, bool $hook = true ) {
		$this->approved[] = $ids;
		foreach ( $this->list as $i => $r ) { if ( ! $this->approve_fails && in_array( $r['id'], $ids, true ) ) { $this->list[ $i ]['status'] = $status; } }
		return true;
	}
	public function cancel_course_enrol( $c, $u, $status = 'canceled' ) {
		if ( ! $this->is_enrolled( $c, $u ) ) { return; }
		foreach ( $this->list as $i => $r ) { if ( $r['c'] === $c && $r['u'] === $u ) { $this->list[ $i ]['status'] = $status; } }
	}
	public function get_course_settings( $c, $k ) { return 0; }
}

// The stand-in really shows the two Tutor 4 behaviours.
$t = new Tutor425();
$t->is_enrolled( 9001, 201 ); $t->add( 1, 9001, 201, 'completed' );
check( false === $t->is_enrolled( 9001, 201 ), 'Tutor 4 stand-in: "not enrolled" is remembered for the rest of the request' );
$t = new Tutor425(); $t->add( 1, 9001, 201, 'cancelled' );
check( false === $t->is_enrolled( 9001, 201, false ), 'Tutor 4 stand-in: a cancelled row is not reported' );

foreach ( [ 'Tutor 4.2.5' => false, 'Tutor 3.9.5' => true ] as $ver => $v3 ) {
	$mk = static function ( bool $paid = true ) use ( $v3 ): Tutor425 { $GLOBALS['TUTOR'] = new Tutor425( $v3 ); $GLOBALS['TUTOR']->paid = $paid; return $GLOBALS['TUTOR']; };

	foreach ( [ 'paid' => true, 'free' => false ] as $kind => $paid ) {
		$t = $mk( $paid );
		$t->is_enrolled( 9001, 201 ); // something else on the page already asked Tutor, and got "no"
		check( 'enrolled' === TR_Online::ensure_course_access( 9001, 201, 900 ) && [ 'completed' ] === array_values( $t->statuses( 9001, 201 ) ), "$ver: new child, $kind course => enrolled, one completed row" );
		check( 'already' === TR_Online::ensure_course_access( 9001, 201, 900 ) && 1 === count( $t->do_enroll_calls ) && 1 === count( $t->list ), "$ver: $kind course, asked again in the same request => already, nothing added" );
	}

	$t = $mk(); $t->add( 50, 9001, 201, 'cancelled' );
	check( 'restored' === TR_Online::ensure_course_access( 9001, 201, 900 ) && [ 50 => 'completed' ] === $t->statuses( 9001, 201 ) && empty( $t->do_enroll_calls ), "$ver: paused child => the same row is restored, still only one row" );

	$t = $mk(); $t->add( 51, 9001, 201, 'pending' );
	check( 'restored' === TR_Online::ensure_course_access( 9001, 201, 900 ) && [ 51 => 'completed' ] === $t->statuses( 9001, 201 ) && empty( $t->do_enroll_calls ), "$ver: a pending row is approved in place" );

	$t = $mk(); $t->add( 52, 9001, 201, 'completed' );
	check( 'already' === TR_Online::ensure_course_access( 9001, 201, 900 ) && empty( $t->do_enroll_calls ) && empty( $t->approved ), "$ver: child already enrolled => nothing is called" );

	$t = $mk(); $t->add( 60, 9001, 201, 'completed' ); $t->add( 61, 9001, 201, 'cancelled' );
	check( 'already' === TR_Online::ensure_course_access( 9001, 201, 900 ) && [ 60 => 'completed', 61 => 'cancelled' ] === $t->statuses( 9001, 201 ), "$ver: several rows, one completed => already, nothing touched" );

	$t = $mk(); $t->add( 71, 9001, 201, 'cancelled' ); $t->add( 70, 9001, 201, 'pending' );
	check( 'restored' === TR_Online::ensure_course_access( 9001, 201, 900 ) && [ 71 => 'completed', 70 => 'pending' ] === $t->statuses( 9001, 201 ), "$ver: several rows, none completed => only the newest is approved, none deleted" );

	$t = $mk(); $t->add( 80, 9001, 202, 'completed' ); $t->add( 81, 9002, 201, 'completed' );
	check( 'enrolled' === TR_Online::ensure_course_access( 9001, 201, 900 ), "$ver: another child's row, or another course's row, is never mistaken for this one" );

	// real failures are still failures
	$t = $mk(); $t->refuse = true;
	check( 'failed' === TR_Online::ensure_course_access( 9001, 201, 900 ) && empty( $t->list ), "$ver: Tutor refusing the enrollment => failed" );
	$t = $mk(); $t->approve_fails = true;
	check( 'failed' === TR_Online::ensure_course_access( 9001, 201, 900 ), "$ver: a new row that stays pending => failed" );
	$t = $mk(); $t->approve_fails = true; $t->add( 90, 9001, 201, 'cancelled' );
	check( 'failed' === TR_Online::ensure_course_access( 9001, 201, 900 ), "$ver: a paused row that cannot be restored => failed" );

	// the whole flow: trial -> end -> payment
	live_state();
	$t = $mk();
	$res = TR_Online::enroll_trial( 60 );
	check( $res['ok'] && 3 === $res['enrolled'] && 0 === $res['failed'] && ! TR_Online::enrollment_failed( 60 ), "$ver: trial registration of 3 children => enrolled, no false failure recorded" );
	$t->new_request();
	TR_Online_Trials::end_now( 60 );
	check( 3 === count( $t->list ) && [ 'cancelled' ] === array_values( array_unique( array_column( $t->list, 'status' ) ) ), "$ver: trial ended => all three paused, rows kept" );
	$t->new_request();
	$GLOBALS['INVOICE']->status = 'paid';
	TR_Online::on_invoice_paid( 900, 'pending' );
	check( 3 === count( $t->list ) && [ 'completed' ] === array_values( array_unique( array_column( $t->list, 'status' ) ) ) && ! TR_Online::enrollment_failed( 60 ), "$ver: payment => the same three rows restored, none added, no failure" );

	// family delete
	$t = $mk(); $t->add( 95, 9001, 201, 'cancelled' );
	check( 1 === TR_Online::delete_child_enrollments( $GLOBALS['FAM'], 201 ) && empty( $t->list ), "$ver: family delete removes a cancelled row" );
	$t = $mk(); $t->add( 96, 9001, 201, 'cancelled' ); $t->add( 97, 9001, 201, 'completed' ); $t->add( 98, 9001, 202, 'completed' );
	check( 2 === TR_Online::delete_child_enrollments( $GLOBALS['FAM'], 201 ) && [ 98 ] === array_column( $t->list, 'id' ), "$ver: family delete removes every row of that child and no one else's" );
}

// ============================================================================
// 14. v0.14.2 — a payment never advances or completes an online family
// ============================================================================
function advance( string $type, int $package_months, ?string $start = null, ?string $end = null ): array {
	$fam = (object) [ 'id' => 60, 'family_type' => $type, 'status' => 'active', 'months_paid' => 0, 'package_id' => 41, 'billing_day' => 9, 'program_start_date' => $start, 'program_end_date' => $end ];
	$GLOBALS['TEST_ROW_FN']   = static fn( $sql ) => false !== strpos( $sql, 'wp_tr_families' ) ? $fam : online_pkg( [ 'duration_months' => $package_months ] );
	$GLOBALS['TEST_QUERY_FN'] = null;
	wpdb()->reset();
	TR_Families::increment_months_paid( 60 );
	return wpdb()->queries;
}
check( [] === advance( 'online', 1 ), 'months: a 1-month online family is not advanced and stays active (was: completed)' );
check( [] === advance( 'online', 3 ), 'months: a 3-month online family is not advanced either' );
check( [] === advance( 'camp', 1 ), 'months: a camp family is still never advanced' );
$q = advance( 'programme', 8 );
check( 1 === count( $q ) && false !== strpos( $q[0], 'SET months_paid = 1' ), 'months: a programme family still counts one month and stays active' );
$q = advance( 'programme', 1 );
check( 2 === count( $q ) && false !== strpos( $q[1], "SET status = 'completed'" ), 'months: a programme family still completes on its last month' );

// The read-only list of families already marked completed.
$GLOBALS['TEST_RESULTS_FN'] = static function ( $sql ) { $GLOBALS['LAST_SELECT'] = $sql; return [ (object) [ 'family_id' => '999', 'package_name' => 'Robotics <Online>', 'last_paid_at' => '2026-12-12 08:00:00' ] ]; };
wpdb()->reset();
$list = TR_Online::completed_with_payment();
$sql  = $GLOBALS['LAST_SELECT'];
check( 1 === count( $list ) && false !== strpos( $sql, "f.family_type = 'online'" ) && false !== strpos( $sql, "f.status = 'completed'" ) && false !== strpos( $sql, "INNER JOIN wp_tr_invoices i ON i.family_id = f.id AND i.status = 'paid'" ), 'completed list: online families only, status completed, at least one PAID invoice' );
check( [] === wpdb()->queries, 'completed list: read only, no write query' );
require_once __DIR__ . '/../includes/admin/class-tr-online-page.php';
$render = new ReflectionMethod( TR_Online_Page::class, 'render_completed_list' );
$render->setAccessible( true );
ob_start(); $render->invoke( null, $list ); $html = ob_get_clean();
check( false !== strpos( $html, '<td>999</td>' ) && false !== strpos( $html, 'Robotics &lt;Online&gt;' ) && false !== strpos( $html, '<td>2026-12-12</td>' ) && 3 === substr_count( $html, '<td>' ), 'completed list: shows family number, package and date only' );
check( 0 === preg_match( '/<(a|form|button|input)\b/', $html ), 'completed list: no link or button, nothing can be repaired from it' );
ob_start(); $render->invoke( null, [] ); $html = ob_get_clean();
check( false !== strpos( $html, 'None.' ), 'completed list: says "None." when empty' );

// ============================================================================
// 15. v0.14.3 — the form's introduction follows the chosen course
// ============================================================================
$render = new ReflectionMethod( TR_Online_Registration::class, 'render_form' );
$render->setAccessible( true );
$GLOBALS['TEST_ROW_FN'] = null; $GLOBALS['TEST_RESULTS_FN'] = static fn( $sql ) => []; $GLOBALS['TEST_VAR_FN'] = null;
$lead = static function ( array $packages, array $values = [] ) use ( $render ): array {
	ob_start(); $render->invoke( null, $packages, [ 'values' => $values ] ); $html = ob_get_clean();
	preg_match( '#<p class="tr-camp-reg__lead"[^>]*>(.*?)</p>#s', $html, $m );
	return [ $m[1] ?? '', $html ];
};
$with = online_pkg( [ 'trial_days' => 7 ] ); $without = online_pkg( [ 'id' => 42, 'trial_days' => 0 ] );
[ $text, $html ] = $lead( [ $with ] );
check( false !== strpos( $text, 'the course opens at once and your invoice is due on the last trial day' ), 'intro: a course with a trial says it opens at once' );
check( 1 === preg_match( '/<legend>Parent.*<legend>Course.*<legend>Children.*<legend>Free trial.*<legend>Consent/s', $html ) && 5 === substr_count( $html, '<fieldset' ) && false !== strpos( $html, 'class="tr-camp-reg tr-online-reg"' ), 'intro: the five fieldsets, their order and the class names are unchanged' );
[ $text ] = $lead( [ $without ] );
check( false !== strpos( $text, 'The course opens when your payment is confirmed.' ), 'intro: a course without a trial keeps today\'s words' );
[ $text ] = $lead( [ $with, $without ] );
check( false !== strpos( $text, 'when your payment is confirmed' ), 'intro: nothing chosen yet => today\'s words' );
[ $text ] = $lead( [ $with, $without ], [ 'package_id' => 41 ] );
check( false !== strpos( $text, 'opens at once' ), 'intro: a form shown again after a mistake keeps the chosen course\'s words' );

echo "\n" . ( $failures > 0 ? "{$failures} failure(s).\n" : "All tests passed.\n" );
exit( $failures > 0 ? 1 : 0 );
