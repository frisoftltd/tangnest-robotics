<?php
/**
 * Standalone test for safe payments (v0.14.3) -- run directly with
 * `php tests/test-payments.php`, no WordPress bootstrap. Exits non-zero on any failure.
 * Runs the REAL settings, API, payment, webhook, invoices, admin and CLI classes and the REAL
 * templates against a small in-memory invoice table. The API client talks real HTTP, but only
 * to a PHP server this file starts on 127.0.0.1. Every key below is made up.
 */

namespace WP_CLI\Utils {
	function get_flag_value( array $a, string $f, $d = null ) { return $a[ $f ] ?? $d; }
}

namespace {

if ( 'cli-server' === PHP_SAPI ) { // The stand-in for IremboPay's sandbox and for a proxy.
	$path = $_SERVER['HTTP_X_TARGET_PATH'] ?? $_SERVER['REQUEST_URI'];
	file_put_contents( getenv( 'TR_SEEN' ), json_encode( [ 'method' => $_SERVER['REQUEST_METHOD'], 'uri' => $_SERVER['REQUEST_URI'], 'target' => $_SERVER['HTTP_X_TARGET_PATH'] ?? '', 'key' => $_SERVER['HTTP_IREMBOPAY_SECRETKEY'] ?? '', 'body' => file_get_contents( 'php://input' ) ] ) );
	header( 'Content-Type: application/json' );
	$n = basename( $path );
	if ( 'SLOW' === $n ) { sleep( 3 ); }
	if ( 'NOGET' === $n ) { http_response_code( 405 ); header( 'Content-Type: text/plain' ); echo 'Method not allowed'; return; }
	if ( 'UNKNOWN' === $n ) { http_response_code( 404 ); echo '{"success":false,"message":"Invoice not found"}'; return; }
	if ( 'BADKEY' === $n ) { http_response_code( 401 ); echo '{"success":false}'; return; }
	if ( 'invoices' === $n ) { http_response_code( 201 ); echo '{"success":true,"data":{"invoiceNumber":"SBX-NEW","paymentStatus":"NEW"}}'; return; }
	$status = 'ISNEW' === $n ? 'NEW' : 'PAID';
	$amount = 'WRONG' === $n ? 1 : 47500;
	echo json_encode( [ 'success' => true, 'data' => [ 'invoiceNumber' => $n, 'transactionId' => 'TRT-1-X', 'amount' => $amount, 'currency' => 'RWF', 'paymentStatus' => $status ] ] );
	return;
}

error_reporting( E_ALL );
$GLOBALS['PHP_NOTICES'] = [];
set_error_handler( static function ( $no, $msg, $file, $line ) { if ( ! ( error_reporting() & $no ) ) { return true; } $GLOBALS['PHP_NOTICES'][] = "$msg at " . basename( $file ) . ":$line"; return true; } );

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', false );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'TANGNEST_ROBOTICS_VERSION', '0.14.3' );
define( 'TANGNEST_ROBOTICS_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
const ROOT = __DIR__ . '/../';

// Made-up keys, joined here so no scanner mistakes them for real ones.
define( 'LIVE_SECRET', 'sk' . '_live_' . 'madeup-secret-AAAA' );
define( 'LIVE_PUBLIC', 'pk' . '_live_' . 'madeup-public-BBBB' );
define( 'BOX_SECRET', 'sk' . '_test_' . 'madeup-secret-CCCC' );
define( 'BOX_PUBLIC', 'pk' . '_test_' . 'madeup-public-DDDD' );
define( 'HOOK_SECRET', 'madeup-webhook-secret-EEEE' );

// ------------------------------------------------------------ WP stand-ins
class RedirectCalled extends Exception {}
class DieCalled extends Exception {}
class WP_Error { private $m; public function __construct( $c = '', $m = '' ) { $this->m = $m; } public function get_error_message() { return $this->m; } }
class WP_User { public $ID = 77; public $user_email = 'madeup@example.com'; public $display_name = 'Made Up'; public $first_name = 'Made'; public $user_login = 'tester'; }
class WP_List_Table { public function __construct( $a = [] ) {} }
class WP_REST_Response { private $d; private $s; public function __construct( $d = null, $s = 200 ) { $this->d = $d; $this->s = $s; } public function get_status() { return $this->s; } public function get_data() { return $this->d; } }
class WP_REST_Request {
	private $m; private $r; private $b; private $h;
	public function __construct( $m, $r, $b, $h = [] ) { $this->m = $m; $this->r = $r; $this->b = $b; $this->h = array_change_key_case( $h ); }
	public function get_method() { return $this->m; } public function get_route() { return $this->r; } public function get_body() { return $this->b; }
	public function get_header( $k ) { return $this->h[ strtolower( $k ) ] ?? null; }
}

function wp_get_environment_type() { return $GLOBALS['ENV']; }
function get_option( $n, $d = false ) { return $GLOBALS['OPTIONS'][ $n ] ?? $d; }
function update_option( $n, $v, $a = null ) { $GLOBALS['OPTIONS'][ $n ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['TRANSIENTS'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['TRANSIENTS'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['TRANSIENTS'][ $k ] ); }
function wp_parse_args( $a, $d = [] ) { return array_merge( $d, (array) $a ); }
function current_time( $t ) { return 'timestamp' === $t ? time() : ( 'mysql' === $t ? gmdate( 'Y-m-d H:i:s' ) : gmdate( $t ) ); }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_textarea_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $v ) ); }
function wp_unslash( $v ) { return $v; }
function wp_strip_all_tags( $v ) { return strip_tags( $v ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_generate_password( $n = 12, $a = true, $b = false ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function __( $t, $d = '' ) { return $t; }
function _n( $a, $b, $n, $d = '' ) { return 1 === $n ? $a : $b; }
function esc_html__( $t, $d = '' ) { return htmlspecialchars( $t ); }
function esc_html_e( $t, $d = '' ) { echo htmlspecialchars( $t ); }
function esc_attr_e( $t, $d = '' ) { echo htmlspecialchars( $t ); }
function esc_attr__( $t, $d = '' ) { return htmlspecialchars( $t ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t ); }
function esc_js( $t ) { return addslashes( (string) $t ); }
function esc_url( $t ) { return $t; }
function esc_textarea( $t ) { return htmlspecialchars( (string) $t ); }
function checked( $a, $b = true, $e = true ) { echo $a == $b ? 'checked="checked"' : ''; }
function selected( $a, $b = true ) { echo (string) $a === (string) $b ? 'selected="selected"' : ''; }
function submit_button( $t = '' ) { echo '<button>' . $t . '</button>'; }
function wp_dropdown_pages() {}
function wp_nonce_field( $a, $n ) { echo '<input type="hidden" name="' . $n . '" value="nonce-' . $a . '">'; }
function wp_nonce_url( $u, $a ) { return $u . '&_wpnonce=nonce-' . $a; }
function check_admin_referer( $a, $n = '_wpnonce' ) { if ( ( $_REQUEST[ $n ] ?? '' ) !== 'nonce-' . $a ) { throw new DieCalled( 'bad nonce' ); } return true; }
function wp_die( $m = '' ) { throw new DieCalled( (string) $m ); }
function wp_safe_redirect( $u ) { throw new RedirectCalled( $u ); }
function admin_url( $p = '' ) { return 'https://lms.example/wp-admin/' . $p; }
function rest_url( $p = '' ) { return 'https://lms.example/wp-json/' . $p; }
function get_permalink( $id = 0 ) { return 'https://lms.example/dashboard/'; }
function add_query_arg( $k, $v = '', $u = '' ) { if ( is_array( $k ) ) { $u = (string) $v; $q = http_build_query( $k ); } else { $q = "$k=$v"; } return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . $q; }
function current_user_can( $c ) { return ! empty( $GLOBALS['IS_ADMIN'] ); }
function is_user_logged_in() { return true; }
function get_current_user_id() { return 77; }
function wp_get_current_user() { return new WP_User(); }
function get_userdata( $id ) { return new WP_User(); }
function get_user_meta( $i, $k, $s = false ) { return '+250780000000'; }
function get_bloginfo() { return 'Tangnest'; }
function date_i18n( $f, $t ) { return gmdate( $f ?: 'Y-m-d', $t ); }
function get_current_screen() { return (object) [ 'id' => $GLOBALS['SCREEN'] ]; }
function add_action() {}
function add_shortcode() {}
function wp_enqueue_style() {}
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['FILTERS'][ $h ][] = $cb; }
function register_rest_route( $ns, $r, $a ) { $GLOBALS['ROUTES'][ '/' . $ns . $r ] = $a; }
function do_action( $h, ...$a ) { $GLOBALS['ACTIONS'][ $h ][] = $a; if ( 'tr_invoice_paid' === $h ) { TR_Payment::clear_hold( $a[0] ); } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_post( $url, $args ) { $GLOBALS['POSTED'][] = [ $url, $args ]; $res = rest( explode( '/wp-json', $url )[1], $args['body'], $args['headers'] ); return [ 'response' => [ 'code' => $res->get_status() ], 'body' => json_encode( $res->get_data() ) ]; }

/** WordPress's own order of work: the rest_pre_dispatch filter first, then the routes that exist, then 404. */
function rest( string $route, string $body, array $headers = [], string $method = 'POST' ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $route, $body, $headers );
	$result  = null;
	foreach ( $GLOBALS['FILTERS']['rest_pre_dispatch'] ?? [] as $cb ) { $result = $cb( $result, null, $request ); }
	if ( null !== $result ) { return $result; }
	if ( isset( $GLOBALS['ROUTES'][ $route ] ) ) { return ( $GLOBALS['ROUTES'][ $route ]['callback'] )( $request ); }
	return new WP_REST_Response( [ 'code' => 'rest_no_route' ], 404 );
}

// ------------------------------------------------------ plugin stand-ins
class TR_Logger {
	const DEBUG_OPTION = 'tangnest_robotics_debug_logging';
	public static function log( $m, $l = 'info', $c = [] ) { $GLOBALS['LOG'][] = [ $l, $m, $c ]; $GLOBALS['LOG_ALL'][] = "$l $m " . json_encode( $c ); }
	public static function debug( $m, $c = [] ) { self::log( $m, 'debug', $c ); } // debug logging counts as ON here
	public static function info( $m, $c = [] ) { self::log( $m, 'info', $c ); }
	public static function warning( $m, $c = [] ) { self::log( $m, 'warning', $c ); }
	public static function error( $m, $c = [] ) { self::log( $m, 'error', $c ); }
	public static function debug_enabled() { return true; }
}
class TR_DB { public static function table_invoices() { return 'wp_tr_invoices'; } public static function table_families() { return 'wp_tr_families'; } }
class TR_Families {
	public static function get( int $id ) { return (object) [ 'id' => $id, 'package_id' => $GLOBALS['PACKAGE_ID'], 'parent_user_id' => 77, 'months_paid' => 0, 'family_type' => 'online', 'program_start_date' => null, 'program_end_date' => null ]; }
	public static function get_by_user( int $u ) { return self::get( 999 ); }
	public static function get_all_by_user( int $u ) { return [ self::get( 999 ) ]; }
	public static function increment_months_paid( int $id ) { $GLOBALS['MONTHS'] = ( $GLOBALS['MONTHS'] ?? 0 ) + 1; }
	public static function is_online( $f ) { return true; } public static function is_camp( $f ) { return false; }
	public static function total_months( $i ) { return null; }
	public static function family_id_in_type( $c, $t = null ) { return '1=1'; }
}
class TR_Family_Events { public static function record( ...$a ) { $GLOBALS['EVENTS'][] = $a; } }
class TR_Programs {
	public static function get( int $id ) { return (object) [ 'id' => $id, 'name' => 'Online (made up)', 'irembopay_product_code' => 'PC-LIVEPACKAGE' ]; }
	public static function format_date_range( ...$a ) { return ''; }
	public static function has_active_without_product_code() { return false; }
}
class TR_Students { public static function get_list( $a ) { return []; } }
class TR_Online {
	const OPTION = 'x'; const ADMIN_PAGE = 'tangnest-robotics-online';
	public static function settings() { return array_fill_keys( [ 'enabled', 'page_id', 'notify_email', 'consent_text', 'trial_grace_days', 'trial_reminder_days', 'max_active_trials', 'trial_terms_text' ], '' ); }
	public static function open_children( $f, $s ) { return []; } public static function is_child_user( $u ) { return false; }
	public static function is_placeholder_email( $e ) { return false; }
	public static function enrollment_failed( $i ) { return false; }
	public static function invoices_for_family( int $id ) { return array_values( array_filter( [ TR_Invoices::get( 1 ) ] ) ); }
	public static function has_enrolled_children( $i ) { return false; } public static function enrollment_state( $r, $i ) { return ''; } public static function failures() { return []; }
}
class TR_Child_Passwords { public static function render_settings_notice() {} public static function is_ready() { return true; } }
class TR_Admin_Shell { public static function open( array $a ): void { echo '<h1>' . $a['title'] . '</h1>'; } public static function close(): void {} public static function icon( $n ) { return ''; } public static function has_screen( string $id ): bool { return 0 === strpos( $id, 'robotics_page_' ); } } // The real has_screen(): test-admin-screens.php.
class TR_Access_Tokens { public static function is_link_session() { return false; } public static function status_label( $f ) { return ''; } } class TR_Child_Links { public static function render_notice() {} }
class TR_Camp_Registration { const OPTION = 'y'; public static function settings() { return array_fill_keys( [ 'enabled', 'page_id', 'notify_email' ], '' ); } }
class TR_Camps { const PAGE = 'tangnest-robotics-camps'; public static function invoice_for_family( int $id ) { return TR_Invoices::get( 1 ); } }
class TR_Online_Add_Child {
	public static function user_may_add( $u ) { return true; } public static function render_tile( $f ) {} public static function render_panel( $f, $first ) {} public static function is_open() { return false; }
}
class TR_Invoice_Lines {
	public static function is_trial_invoice( $i ) { return true; } public static function students_for_invoice( $f, $i, $s ) { return $s; } public static function child_name( $s ) { return ''; } public static function render_upgrade_box() {}
}
class TR_Reminder_Scheduler { const STAGE_LABELS = []; const STAGES = []; public static function enabled_stages() { return []; } }
class TR_Message_Tokens { public static function get_or_generate_url( $i ) { return 'https://lms.example/p/tok'; } public static function status_label( $f ) { return ''; } }
class TR_Parent_Dashboard { const OPTION_PAGE_ID = 'z'; public static function get_url() { return 'https://lms.example/dashboard/'; } public static function consume_token_login_notice( $i ) { return false; } public static function just_paid() { return false; } public static function build_access_url( $t ) { return 'https://lms.example/p/' . $t; } }
class TR_Notifications {
	public static function send( string $to, string $s, string $b ): bool { $GLOBALS['MAIL'][] = $s . "\n" . $b; $GLOBALS['OUTPUT'][] = $s . $b; return true; }
	public static function send_receipt_email( int $id ): bool {
		$user = new WP_User(); $invoice = TR_Invoices::get( $id ); $students = []; $access_url = 'https://lms.example/p/tok';
		ob_start(); include ROOT . 'templates/emails/receipt.php'; $GLOBALS['RECEIPTS'][] = $id; return self::send( 'x', 'Receipt', ob_get_clean() );
	}
	public static function msisdn( $p ) { return '250780000000'; }
	public static function reminder_due_line( $d ) { return 'due soon'; }
}
class WP_CLI {
	public static function line( $m = '' ) { $GLOBALS['CLI'][] = $m; $GLOBALS['OUTPUT'][] = $m; }
	public static function warning( $m ) { self::line( $m ); }
	public static function confirm( $m, $a = [] ) { self::line( $m ); $GLOBALS['CONFIRMED'] = true; }
	public static function error( $m ) { self::line( 'ERROR: ' . $m ); throw new DieCalled( $m ); }
}

/** An invoice table that understands exactly the statements used here, WHERE clause included. */
class Invoice_DB {
	public $prefix = 'wp_'; public $rows_affected = 0; public $rows = []; public $before_paid_update = null; public $fail_paid_update = false;
	public function prepare( $q, $args = [] ) { $i = 0; $args = (array) $args; return preg_replace_callback( '/%[sd]/', static function ( $m ) use ( $args, &$i ) { $v = $args[ $i++ ] ?? null; return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'"; }, $q ); }
	public function get_row( $sql ) {
		foreach ( $this->rows as $r ) {
			if ( preg_match( '/WHERE id = (\d+)/', $sql, $m ) && (int) $m[1] === $r->id ) { return clone $r; }
			if ( preg_match( "/WHERE irembopay_invoice_number = '([^']*)'/", $sql, $m ) && $m[1] === $r->irembopay_invoice_number ) { return clone $r; }
		}
		return null;
	}
	public function get_results( $sql ) { return array_map( static fn( $r ) => clone $r, array_values( $this->rows ) ); }
	public function get_var( $sql ) { return 0; }
	public function query( $sql ) {
		$paying = false !== strpos( $sql, "status = 'paid', paid_at" );
		if ( $paying && $this->before_paid_update ) { $other = $this->before_paid_update; $this->before_paid_update = null; $other(); } // another request gets in first
		if ( $paying && $this->fail_paid_update ) { $this->rows_affected = 0; return false; }
		preg_match( '/UPDATE \S+ SET (.*) WHERE id = (\d+)( AND status <> \'paid\')?$/s', $sql, $m );
		$row = $this->rows[ (int) ( $m[2] ?? 0 ) ] ?? null;
		if ( ! $row || ( ! empty( $m[3] ) && 'paid' === $row->status ) ) { $this->rows_affected = 0; return 0; }
		preg_match_all( "/(\w+) = (?:'([^']*)'|(\d+))/", $m[1], $sets, PREG_SET_ORDER );
		foreach ( $sets as $s ) { $row->{$s[1]} = $s[3] ?? $s[2]; }
		$this->rows_affected = 1;
		return 1;
	}
}

foreach ( [ 'app-data', 'irembopay-settings', 'irembopay-api', 'invoices', 'payment', 'webhook', 'online-trials', 'online-cards', 'profile' ] as $f ) { require_once ROOT . "includes/class-tr-$f.php"; }
foreach ( [ 'admin-menu', 'settings-page', 'invoice-actions', 'online-page', 'admin-table', 'invoices-table', 'online-table' ] as $f ) { require_once ROOT . "includes/admin/class-tr-$f.php"; }
require_once ROOT . 'includes/cli/class-tr-cli-commands.php';

$failures = 0; $passes = 0;
function check( bool $ok, string $label ): void { global $failures, $passes; if ( $ok ) { $passes++; echo "PASS: $label\n"; } else { $failures++; echo "FAIL: $label\n"; } }
function db(): Invoice_DB { return $GLOBALS['wpdb']; }

/** A clean site. $env production|staging. Settings hold BOTH sets of keys, as a copy of the live site would. */
function site( string $env, array $settings = [], array $invoice = [] ): void {
	$GLOBALS['ENV'] = $env; $GLOBALS['wpdb'] = new Invoice_DB(); $GLOBALS['PACKAGE_ID'] = 41; $GLOBALS['IS_ADMIN'] = true; $GLOBALS['SCREEN'] = 'robotics_page_tangnest-robotics-invoices';
	foreach ( [ 'LOG', 'MAIL', 'RECEIPTS', 'EVENTS', 'ACTIONS', 'TRANSIENTS', 'CLI', 'POSTED' ] as $k ) { $GLOBALS[ $k ] = []; }
	$GLOBALS['MONTHS'] = 0; $GLOBALS['CONFIRMED'] = false; $_POST = []; $_REQUEST = []; $_GET = [ 'tab' => 'irembopay' ]; // Settings has tabs (v0.20.2): what is tested here is on this one.
	$GLOBALS['OPTIONS'] = [ 'home' => 'https://lms.example', TR_IremboPay_Settings::OPTION => array_merge( [
		'enabled' => true, 'secret_key' => LIVE_SECRET, 'public_key' => LIVE_PUBLIC, 'default_product_code' => 'PC-LIVEDEFAULT',
		'sandbox_secret_key' => BOX_SECRET, 'sandbox_public_key' => BOX_PUBLIC, 'sandbox_payment_account' => 'BOX_ACCOUNT', 'sandbox_product_code' => 'PI-BOX',
	], $settings ) ];
	TR_IremboPay_Settings::remember_address_once();
	$test = 'production' !== $env;
	db()->rows[1] = (object) array_merge( [ 'id' => 1, 'family_id' => 999, 'status' => 'pending', 'amount' => '47500.00', 'currency' => 'RWF', 'period' => '2026-12', 'period_start' => null, 'period_end' => null, 'due_date' => '2099-01-01', 'paid_at' => null, 'payment_method' => null, 'payment_reference' => null, 'student_snapshot' => null,
		'irembopay_invoice_number' => $test ? 'BOX1' : 'LIVE1', 'irembopay_transaction_id' => $test ? 'TRT-1-AAA' : 'TR-1-AAA', 'irembopay_expires_at' => '2099-01-01 00:00:00' ], $invoice );
}
function notice( array $o = [] ): string { return json_encode( [ 'success' => true, 'data' => array_filter( array_merge( [ 'invoiceNumber' => db()->rows[1]->irembopay_invoice_number, 'transactionId' => 'T1', 'amount' => 47500, 'currency' => 'RWF', 'paymentStatus' => 'PAID' ], $o ), static fn( $v ) => null !== $v ) ] ); }
function signed( string $body, string $key, $ts = null ): string { $ts = $ts ?? (int) round( microtime( true ) * 1000 ); return "t=$ts, s=" . hash_hmac( 'sha256', $ts . '#' . $body, $key ); }
function hook( string $body, array $headers = [] ): WP_REST_Response { return rest( '/irembopay/v1/webhook', $body, $headers ); }
function status(): string { return db()->rows[1]->status; }
function sig_log(): array { foreach ( array_reverse( $GLOBALS['LOG'] ) as $l ) { if ( 'IremboPay webhook signature' === $l[1] ) { return $l[2]; } } return []; }
function keep( string $html ): string { $GLOBALS['OUTPUT'][] = $html; return $html; }
function render( callable $f ): string { ob_start(); try { $f(); } finally { $h = ob_get_clean(); } return keep( $h ); }
function dashboard(): string { return render( static function () { include ROOT . 'templates/parent-dashboard.php'; } ); }
function email( string $name ): string { return render( static function () use ( $name ) { $user = new WP_User(); $invoice = TR_Invoices::get( 1 ); $students = []; $days_overdue = 0; $access_url = 'https://lms.example/p/tok'; $pay_url = 'https://lms.example/p/tok?tr_pay=1'; include ROOT . "templates/emails/$name.php"; } ); }
function pay_page(): string { return render( static function () { $payment_result = TR_Payment::initiate( 1 ); include ROOT . 'templates/payment-page.php'; } ); }
function menu(): TR_Admin_Menu { return ( new ReflectionClass( TR_Admin_Menu::class ) )->newInstanceWithoutConstructor(); }
function call( string $class, string $method, ...$args ) { $m = new ReflectionMethod( $class, $method ); $m->setAccessible( true ); return $m->invoke( null, ...$args ); }
function settings_form( array $post ): string {
	$_POST = array_merge( [ 'tr_irembopay_nonce' => 'nonce-' . TR_Settings_Page::IREMBOPAY_NONCE, 'irembopay_enabled' => '1' ], $post ); $_REQUEST = $_POST;
	try { TR_Settings_Page::maybe_handle_submit(); } catch ( RedirectCalled $e ) { $_POST = []; return false !== strpos( $e->getMessage(), 'irembopay_updated' ) ? 'saved' : keep( implode( ' ', (array) end( $GLOBALS['TRANSIENTS'] ) ) ); }
	return 'no redirect';
}
new TR_Webhook();
( new ReflectionClass( TR_Webhook::class ) )->newInstanceWithoutConstructor()->register_routes();

// ============================================================================
// 1. The three locks
// ============================================================================
foreach ( [ 'staging', 'development', 'local' ] as $env ) {
	site( $env );
	check( TR_IremboPay_Settings::is_test_mode() && BOX_SECRET === TR_IremboPay_Settings::secret_key() && BOX_PUBLIC === TR_IremboPay_Settings::public_key(), "lock 1: $env is always in test mode and uses the sandbox keys" );
}
site( 'staging', [ 'sandbox_secret_key' => '', 'sandbox_public_key' => '' ] );
check( '' === TR_IremboPay_Settings::secret_key() && '' === TR_IremboPay_Settings::public_key() && ! TR_IremboPay_Settings::is_enabled(), 'lock 1: with no sandbox keys staging gets nothing, never the live keys' );
site( 'staging' );
check( 'BOX_ACCOUNT' === TR_IremboPay_Settings::payment_account_identifier() && 'PI-BOX' === TR_Payment::product_code_for_invoice( db()->rows[1] ), 'test mode: sandbox account, and one sandbox code for every package' );

site( 'production' );
check( ! TR_IremboPay_Settings::is_test_mode() && LIVE_SECRET === TR_IremboPay_Settings::secret_key() && TR_IremboPay_Settings::is_enabled() && 'PC-LIVEPACKAGE' === TR_Payment::product_code_for_invoice( db()->rows[1] ), 'live: unchanged — live keys, the package\'s own code, parents can pay' );
$stored = $GLOBALS['OPTIONS'][ TR_IremboPay_Settings::ADDRESS_OPTION ];
check( 64 === strlen( $stored ) && false === strpos( $stored, 'lms' ), 'lock 2: the first run remembers the address, as a hash a site-copy tool cannot rewrite' );
foreach ( [ 'http://lms.example', 'https://www.lms.example/', 'https://LMS.example' ] as $same ) {
	$GLOBALS['OPTIONS']['home'] = $same;
	check( ! TR_IremboPay_Settings::is_live_paused(), "lock 2: $same is the same site" );
}
$GLOBALS['OPTIONS']['home'] = 'https://copy.example';
TR_IremboPay_Settings::remember_address_once();
check( TR_IremboPay_Settings::is_live_paused() && '' === TR_IremboPay_Settings::secret_key() && '' === TR_IremboPay_Settings::public_key() && ! TR_IremboPay_Settings::is_enabled(), 'lock 2: a copy at another address is paused and gets no live key, and does not remember itself' );
check( false === TR_Payment::initiate( 1 )['success'], 'lock 2: a payment cannot be started on the copy, even by its direct address' );
check( 'held' === hook( notice() )->get_data()['status'] && 'pending' === status(), 'lock 2: a live notice on the copy does not pay the invoice' );
$html = render( [ menu(), 'render_payment_mode_notice' ] );
check( false !== strpos( $html, 'notice-error' ) && false !== strpos( $html, 'different address' ), 'lock 2: staff see why, in red' );
$html = render( [ 'TR_Settings_Page', 'render' ] );
check( 1 === substr_count( $html, 'tr_irembopay_address_nonce' ) && false !== strpos( $html, 'A copy must never take real money' ), 'lock 2: Settings explains it and has one button with a nonce' );
$_POST = $_REQUEST = [ 'tr_irembopay_address_nonce' => 'wrong' ];
try { TR_Settings_Page::maybe_handle_submit(); $r = 'ran'; } catch ( DieCalled $e ) { $r = 'refused'; }
check( 'refused' === $r && TR_IremboPay_Settings::is_live_paused(), 'lock 2: a wrong nonce confirms nothing' );
$_POST = $_REQUEST = [ 'tr_irembopay_address_nonce' => 'nonce-' . TR_Settings_Page::ADDRESS_NONCE ];
$GLOBALS['IS_ADMIN'] = false;
try { TR_Settings_Page::maybe_handle_submit(); $r = 'ran'; } catch ( DieCalled $e ) { $r = 'refused'; }
check( 'refused' === $r && TR_IremboPay_Settings::is_live_paused(), 'lock 2: only an administrator can confirm' );
$GLOBALS['IS_ADMIN'] = true;
try { TR_Settings_Page::maybe_handle_submit(); } catch ( RedirectCalled $e ) {}
$_POST = [];
check( ! TR_IremboPay_Settings::is_live_paused() && TR_IremboPay_Settings::is_enabled(), 'lock 2: after the confirmation live payments work again' );
site( 'production' ); unset( $GLOBALS['OPTIONS'][ TR_IremboPay_Settings::ADDRESS_OPTION ] ); $GLOBALS['OPTIONS']['home'] = 'https://staging-lms.example';
TR_IremboPay_Settings::remember_address_once();
check( TR_IremboPay_Settings::is_live_paused() && ! isset( $GLOBALS['OPTIONS'][ TR_IremboPay_Settings::ADDRESS_OPTION ] ), 'lock 2: staging-... is never remembered as the live site, even when the environment type is missing' );

foreach ( [ 'sandbox_address', 'sandbox_proxy_address', 'sandbox_secret_key', 'sandbox_public_key', 'sandbox_payment_account', 'sandbox_product_code' ] as $field ) {
	site( 'staging' ); $before = $GLOBALS['OPTIONS'];
	$r = settings_form( [ 'irembopay_' . $field => 'x' . strtoupper( '_live_' ) . 'y' ] );
	check( false !== strpos( $r, 'Nothing was saved' ) && $before === $GLOBALS['OPTIONS'], "lock 3: a live value in $field is refused and nothing is saved" );
}
site( 'staging', [ 'sandbox_secret_key' => LIVE_SECRET, 'sandbox_public_key' => LIVE_PUBLIC ] );
check( '' === TR_IremboPay_Settings::secret_key() && '' === TR_IremboPay_Settings::public_key(), 'lock 3: a live key that got into a sandbox field some other way is not used either' );

// ============================================================================
// 2. Settings form
// ============================================================================
site( 'production' );
check( 'saved' === settings_form( [ 'irembopay_test_mode' => '1', 'irembopay_default_product_code' => 'PI-3e5f' ] ), 'settings: PI- codes are accepted for live' );
$o = TR_IremboPay_Settings::get();
check( LIVE_SECRET === $o['secret_key'] && LIVE_PUBLIC === $o['public_key'] && BOX_SECRET === $o['sandbox_secret_key'] && BOX_PUBLIC === $o['sandbox_public_key'], 'settings: a blank key field keeps the saved key, all four' );
check( true === $o['test_mode'] && TR_IremboPay_Settings::SANDBOX_API === $o['sandbox_address'] && 'observe' === $o['signature_mode'], 'settings: test mode saved, sandbox address falls back to the default, signature check defaults to Observe' );
site( 'production' );
check( 'saved' === settings_form( [ 'irembopay_default_product_code' => 'PC-02f0', 'irembopay_sandbox_product_code' => 'PC-abc' ] ), 'settings: PC- codes are accepted in both fields' );
check( 'saved' !== settings_form( [ 'irembopay_default_product_code' => 'XX-1' ] ) && 'saved' !== settings_form( [ 'irembopay_sandbox_product_code' => 'XX-1' ] ), 'settings: any other code is refused' );
foreach ( [ 'http://x.example', 'https://api.irembopay.com', TR_IremboPay_API::PROXY_URL, 'https://api.irembopay.com:443/x' ] as $bad ) {
	check( 'saved' !== settings_form( [ 'irembopay_sandbox_proxy_address' => $bad ] ), "settings: $bad is refused as a sandbox address" );
}
check( false !== strpos( settings_form( [ 'irembopay_signature_mode' => 'enforce' ] ), 'only when a webhook secret is saved' ), 'settings: Enforce needs a saved webhook secret' );
check( 'saved' === settings_form( [ 'irembopay_signature_mode' => 'enforce', 'irembopay_webhook_secret' => HOOK_SECRET ] ) && TR_IremboPay_Settings::enforces_signatures(), 'settings: Enforce is accepted with one' );
site( 'staging', [ 'test_mode' => false ] ); settings_form( [] );
check( false === TR_IremboPay_Settings::get()['test_mode'] && TR_IremboPay_Settings::is_test_mode(), 'settings: saving on staging does not change the stored live choice' );
$html = render( [ 'TR_Settings_Page', 'render' ] );
check( false !== strpos( $html, 'Webhook secret: not set' ) && false !== strpos( $html, 'IremboPay signs notices with the secret set in the IremboPay portal for the callback address, which is the WooCommerce plugin&#039;s. Observe mode shows in the log whether the saved secret matches.' ), 'settings: webhook secret set / not set, with the agreed note' );
check( false === stripos( implode( '', array_map( 'file_get_contents', glob( ROOT . 'includes/{,admin/}*.php', GLOB_BRACE ) ) ), 'secret_mismatch' ), 'settings: the old mismatch warning is gone' );

// ============================================================================
// 3. What parents and staff see
// ============================================================================
function parent_views(): array { return [ 'dashboard' => dashboard(), 'invoice email' => email( 'invoice-issued' ), 'reminder email' => email( 'reminder' ) ]; }
function trial_views(): array {
	$fam = (object) [ 'id' => 999, 'parent_user_id' => 77 ];
	$kid = (object) [ 'id' => 5, 'family_id' => 999, 'first_name' => 'Made', 'last_name' => 'Up', 'status' => 'active', 'wp_user_id' => 78, 'trial_status' => 'suspended', 'trial_ends_at' => '2026-12-01', 'trial_days' => 7 ];
	$GLOBALS['MAIL'] = [];
	call( 'TR_Online_Trials', 'send_suspended_email', $fam, [ $kid ], [ $kid ] );
	return [ 'trial email' => $GLOBALS['MAIL'][0], 'trial dashboard' => render( static fn() => TR_Online_Cards::render( $fam, [], false ) ) ];
}
site( 'production' );
foreach ( parent_views() + trial_views() as $name => $html ) { check( false !== strpos( $html, 'Pay now' ) && false === strpos( $html, 'TEST MODE' ), "live: $name shows Pay now, no TEST MODE" ); }
check( '' === render( [ menu(), 'render_payment_mode_notice' ] ), 'live: no red notice' );
$page = pay_page();
check( false !== strpos( $page, 'https://dashboard.irembopay.com/assets' ) && false !== strpos( $page, LIVE_PUBLIC ) && false !== strpos( $page, 'LIVE1' ), 'live: the payment page is as before (live widget, live public key, same number)' );
array_pop( $GLOBALS['OUTPUT'] ); // The one page that must carry the live PUBLIC key. Left out of the leak check below.

site( 'production', [ 'test_mode' => true ] );
foreach ( parent_views() + trial_views() as $name => $html ) { check( false === strpos( $html, 'Pay now' ) && false === strpos( $html, 'TEST MODE' ), "test mode on the live site: $name has no Pay button" ); }
check( false !== strpos( dashboard(), 'Please contact Tangnest to pay.' ), 'test mode on the live site: the dashboard says how to pay instead' );
check( false === TR_Payment::initiate( 1 )['success'], 'test mode on the live site: the direct payment address is refused' );
foreach ( [ 'families', 'invoices', 'online', 'settings', 'packages' ] as $screen ) {
	$GLOBALS['SCREEN'] = 'robotics_page_tangnest-robotics-' . $screen;
	$html = render( [ menu(), 'render_payment_mode_notice' ] );
	check( false !== strpos( $html, 'notice-error' ) && false !== strpos( $html, 'TEST MODE is on' ) && false === strpos( $html, 'dismissible' ), "test mode on the live site: red notice on the $screen screen" );
}
$GLOBALS['SCREEN'] = 'dashboard';
check( '' === render( [ menu(), 'render_payment_mode_notice' ] ), 'red notice: only on the plugin\'s own screens' );

// v0.20.1: where the top bar has the "Sandbox Test Mode" pill, the red bar does not say it again.
site( 'staging' );
foreach ( [ 'families', 'camps', 'online', 'students', 'packages', 'invoices' ] as $screen ) {
	$GLOBALS['SCREEN'] = 'robotics_page_tangnest-robotics-' . $screen;
	check( TR_IremboPay_Settings::show_test_label() && '' === render( [ menu(), 'render_payment_mode_notice' ] ), "staging: the pill and no red bar on the $screen screen" );
}
$_GET['tab'] = 'camp'; $GLOBALS['SCREEN'] = 'robotics_page_tangnest-robotics-settings'; check( '' === render( [ menu(), 'render_payment_mode_notice' ] ), 'staging: the pill and no red bar on the other tabs of Settings' ); $_GET['tab'] = 'irembopay';
foreach ( [ 'robotics_page_tangnest-robotics-settings' => 'on the IremboPay tab of Settings, where test mode is switched', 'tools_page_tangnest-robotics-other' => 'on a screen without the pill' ] as $screen => $where ) {
	$GLOBALS['SCREEN'] = $screen; $html = render( [ menu(), 'render_payment_mode_notice' ] );
	check( false !== strpos( $html, '<strong>TEST MODE is on.</strong> This is not the live site' ), "staging: the red bar stays $where" );
}
$GLOBALS['SCREEN'] = 'dashboard';

site( 'staging' );
foreach ( parent_views() + trial_views() as $name => $html ) { if ( 'trial dashboard' !== $name ) { check( false !== strpos( $html, 'TEST MODE' ) && false !== strpos( $html, 'Pay now' ), "staging: $name says TEST MODE and can be paid" ); } }
$page = pay_page();
check( false !== strpos( $page, 'https://dashboard.sandbox.irembopay.com/assets' ) && false !== strpos( $page, BOX_PUBLIC ) && false !== strpos( $page, 'TEST MODE' ), 'staging: the payment page uses the sandbox widget and key, and says TEST MODE' );

// ============================================================================
// 4. The API client, over real HTTP to this file on 127.0.0.1
// ============================================================================
$seen_file = tempnam( sys_get_temp_dir(), 'tr' ); $err_file = tempnam( sys_get_temp_dir(), 'tr' );
$probe = stream_socket_server( 'tcp://127.0.0.1:0' ); $port = (int) substr( strrchr( stream_socket_get_name( $probe, false ), ':' ), 1 ); fclose( $probe );
putenv( 'TR_SEEN=' . $seen_file );
$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", __FILE__ ], [ [ 'pipe', 'r' ], [ 'file', $err_file, 'w' ], [ 'file', $err_file, 'w' ] ], $pipes );
register_shutdown_function( static function () use ( $server, $seen_file, $err_file ) { proc_terminate( $server ); proc_close( $server ); @unlink( $seen_file ); @unlink( $err_file ); } );
for ( $i = 0; $i < 50 && ! ( $c = @fsockopen( '127.0.0.1', $port, $e1, $e2, 0.2 ) ); $i++ ) { usleep( 100000 ); }
if ( $c ) { fclose( $c ); }
$base = "http://127.0.0.1:$port";
$seen = static fn() => json_decode( file_get_contents( $seen_file ), true );

site( 'staging', [ 'sandbox_address' => $base ], [ 'irembopay_invoice_number' => 'LIVE1', 'irembopay_transaction_id' => 'TR-1-OLD' ] );
$r = TR_Payment::initiate( 1 ); $s = $seen(); $sent = json_decode( $s['body'], true );
check( true === $r['success'] && 'SBX-NEW' === $r['irembopay_invoice_number'], 'modes: a live number still valid on a staging copy is NOT reused, a new sandbox one is made' );
check( BOX_SECRET === $s['key'] && '/payments/invoices' === $s['uri'] && '' === $s['target'] && 'POST' === $s['method'], 'api: sandbox address used directly, with the sandbox key' );
check( 0 === strpos( $sent['transactionId'], 'TRT-1-' ) && 'BOX_ACCOUNT' === $sent['paymentAccountIdentifier'] && 'PI-BOX' === $sent['paymentItems'][0]['code'] && 47500 === $sent['paymentItems'][0]['unitAmount'], 'api: test reference, sandbox account and code, integer amount' );
check( TR_Payment::is_current_mode( db()->rows[1] ), 'modes: the new number is remembered as a test number' );

site( 'staging', [ 'sandbox_address' => 'https://unused.invalid', 'sandbox_proxy_address' => $base . '/' ], [ 'irembopay_invoice_number' => 'ISNEW' ] );
check( 'check_not_paid' === TR_Payment::check_with_irembopay( 1 ) && 'pending' === status(), 'check: NEW changes nothing' );
$s = $seen();
check( 'GET' === $s['method'] && '/' === $s['uri'] && '/payments/invoices/ISNEW' === $s['target'] && '' === $s['body'], 'api: a filled sandbox proxy address is used instead, with the real path in X-Target-Path' );

$on = [ 'sandbox_address' => $base ];
foreach ( [ 'NOGET' => 'check_proxy_refused', 'UNKNOWN' => 'check_not_found', 'BADKEY' => 'check_refused' ] as $number => $expect ) {
	site( 'staging', $on, [ 'irembopay_invoice_number' => $number ] );
	check( $expect === TR_Payment::check_with_irembopay( 1 ) && 'pending' === status() && 0 === $GLOBALS['MONTHS'], "check: $number gives $expect, nothing changes" );
}
check( 'The proxy does not allow this check yet' === TR_Payment::check_messages()['check_proxy_refused'][1], 'check: a refused GET uses the agreed words' );
site( 'staging', $on, [ 'irembopay_invoice_number' => 'GOOD' ] );
check( 'check_paid' === TR_Payment::check_with_irembopay( 1 ) && 'paid' === status() && 1 === $GLOBALS['MONTHS'] && [ 1 ] === $GLOBALS['RECEIPTS'] && 1 === count( $GLOBALS['ACTIONS']['tr_invoice_paid'] ), 'check: PAID pays the invoice, sends one receipt and starts enrollment, exactly as a notice does' );
check( false !== strpos( end( $GLOBALS['MAIL'] ), 'TEST MODE' ), 'check: the receipt of a test payment says TEST MODE' );
site( 'staging', $on, [ 'irembopay_invoice_number' => 'WRONG' ] );
check( 'check_held' === TR_Payment::check_with_irembopay( 1 ) && 'pending' === status(), 'check: a wrong amount is held, as for a notice' );
site( 'staging', $on, [ 'irembopay_transaction_id' => 'TR-1-LIVE' ] ); file_put_contents( $seen_file, '' );
check( 'check_not_possible' === TR_Payment::check_with_irembopay( 1 ) && '' === file_get_contents( $seen_file ), 'check: a live number is never looked up in test mode, no request is sent' );
site( 'production', [], [ 'irembopay_transaction_id' => 'TRT-1-BOX' ] );
check( ! TR_Payment::can_check( db()->rows[1] ), 'check: a test number is never looked up on the live site' );
foreach ( [ 'paid', 'cancelled', 'waived' ] as $st ) { site( 'production', [], [ 'status' => $st ] ); check( ! TR_Payment::can_check( db()->rows[1] ), "check: not offered on a $st invoice" ); }
site( 'production' );
check( TR_Payment::can_check( db()->rows[1] ), 'check: offered on an unpaid invoice with a number' );
check( [ TR_IremboPay_API::PROXY_URL, [ 'X-Target-Path: /payments/invoices/N' ] ] === call( 'TR_IremboPay_API', 'target', '/payments/invoices/N' ), 'api: live calls still go through the live proxy, unchanged' );
check( 20 === TR_IremboPay_API::TIMEOUT, 'api: the limit is 20 seconds' );
class Impatient_API extends TR_IremboPay_API { const TIMEOUT = 1; }
site( 'staging', $on ); $t0 = microtime( true ); $r = ( new Impatient_API( 'k' ) )->get_invoice( 'SLOW' ); $took = microtime( true ) - $t0;
check( 0 === $r['http_code'] && $took < 2.5, 'api: a silent server is given up on when the limit is reached' );

// The staff button, through the real handler.
site( 'staging', $on, [ 'irembopay_invoice_number' => 'GOOD' ] );
usleep( 2200000 ); // the one-request test server is still finishing SLOW
$_GET = [ 'tr_row_action' => 'check_irembopay', 'id' => '1', 'page' => 'tangnest-robotics-invoices' ]; $_REQUEST = $_GET + [ '_wpnonce' => 'wrong' ];
try { TR_Invoice_Actions::maybe_handle_row_actions(); $r = 'ran'; } catch ( DieCalled $e ) { $r = 'refused'; }
check( 'refused' === $r && 'pending' === status(), 'button: a wrong nonce does nothing' );
$_REQUEST['_wpnonce'] = 'nonce-tr_invoice_row_action_1'; $GLOBALS['IS_ADMIN'] = false;
try { TR_Invoice_Actions::maybe_handle_row_actions(); $r = 'ran'; } catch ( DieCalled $e ) { $r = 'refused'; }
check( 'refused' === $r && 'pending' === status(), 'button: only an administrator' );
$GLOBALS['IS_ADMIN'] = true;
try { TR_Invoice_Actions::maybe_handle_row_actions(); $r = ''; } catch ( RedirectCalled $e ) { $r = $e->getMessage(); }
check( false !== strpos( $r, 'tr_notice=check_paid' ) && 'paid' === status(), 'button: checks, pays and comes back with the result' );
$_GET = [ 'tr_notice' => 'check_proxy_refused' ];
check( false !== strpos( render( [ menu(), 'render_action_notices' ] ), 'The proxy does not allow this check yet' ), 'button: the result is shown on the Invoices screen' );
// The same on the Online screen.
site( 'staging', $on, [ 'irembopay_invoice_number' => 'GOOD' ] );
$row  = (object) [ 'id' => 999, 'parent_user_id' => 999, 'invoices' => [ TR_Invoices::get( 1 ) ], 'display_name' => 'Made Up', 'user_email' => 'madeup@example.com', 'active_students' => 1, 'package_name' => 'P', 'monthly_amount' => 47500, 'trial_status' => 'none', 'trial_ends_at' => null, 'trial_days' => null, 'created_at' => '2026-12-01 00:00:00' ];
$online = static function ( object $row ): string { return ( new TR_Online_Table() )->column_actions( $row ); };
$html = $online( $row );
check( false !== strpos( $html, 'Check with IremboPay' ) && false !== strpos( $html, 'tr_row_action=check&' ), 'button: offered on the Online screen' );
$table = ( new ReflectionClass( 'TR_Invoices_Table' ) )->newInstanceWithoutConstructor(); $m = new ReflectionMethod( $table, 'row_actions_for' ); $m->setAccessible( true );
check( isset( $m->invoke( $table, TR_Invoices::get( 1 ) )['check_irembopay'] ), 'button: offered on the Invoices screen' );
$row->invoices[0]->irembopay_transaction_id = 'TR-1-LIVE';
check( false === strpos( $online( $row ), 'Check with IremboPay' ) && ! isset( $m->invoke( $table, $row->invoices[0] )['check_irembopay'] ), 'button: not offered for a number from the other mode' );
$_GET = [ 'tr_row_action' => 'check', 'id' => '1', 'page' => 'tangnest-robotics-online' ]; $_REQUEST = $_GET + [ '_wpnonce' => 'wrong' ];
try { TR_Online_Page::maybe_handle_actions(); $r = 'ran'; } catch ( DieCalled $e ) { $r = 'refused'; }
check( 'refused' === $r && 'pending' === status(), 'button: on the Online screen a wrong nonce does nothing' );
$_REQUEST['_wpnonce'] = 'nonce-tr_online_row_action_check_1';
try { TR_Online_Page::maybe_handle_actions(); $r = ''; } catch ( RedirectCalled $e ) { $r = $e->getMessage(); }
check( false !== strpos( $r, 'tr_online_notice=check_paid' ) && 'paid' === status(), 'button: works from the Online screen' );
$_GET = $_REQUEST = [];

// ============================================================================
// 5. Notices, with the WooCommerce plugins inactive
// ============================================================================
check( ! class_exists( 'WooCommerce' ) && ! class_exists( 'IremboPay_Webhook' ) && ! isset( $GLOBALS['ROUTES']['/irembopay/v1/webhook'] ), 'WooCommerce off: no WooCommerce class and no route of its own exists in this test' );
site( 'production' );
$r = rest( '/tangnest-robotics/v1/webhook', notice() );
check( 200 === $r->get_status() && 'processed' === $r->get_data()['status'] && 'paid' === status(), 'WooCommerce off: a notice to the plugin\'s own route pays the invoice' );
site( 'production' );
$r = hook( notice() );
check( 200 === $r->get_status() && 'paid' === status(), 'WooCommerce off: a notice to the WooCommerce address is caught and pays the invoice' );
check( 404 === hook( notice( [ 'invoiceNumber' => 'NOT-OURS' ] ) )->get_status(), 'WooCommerce off: a number that is not ours is left alone' );
$GLOBALS['ROUTES']['/irembopay/v1/webhook'] = [ 'callback' => static fn() => new WP_REST_Response( 'woo', 200 ) ];
check( 'woo' === hook( notice( [ 'invoiceNumber' => 'NOT-OURS' ] ) )->get_data() && 'woo' === hook( '{broken' )->get_data() && 'woo' === hook( '{"data":"text"}' )->get_data(), 'WooCommerce on: its own notices and unreadable ones still reach it' );
unset( $GLOBALS['ROUTES']['/irembopay/v1/webhook'] );

site( 'production' ); hook( notice() ); $r = hook( notice() );
check( 'already_processed' === $r->get_data()['status'] && 1 === $GLOBALS['MONTHS'] && 1 === count( $GLOBALS['RECEIPTS'] ), 'notice: the same notice twice counts once' );
site( 'production' );
check( 'acknowledged' === hook( notice( [ 'paymentStatus' => 'FAILED' ] ) )->get_data()['status'] && 'pending' === status(), 'notice: a status other than PAID changes nothing' );

foreach ( [ 'wrong amount' => [ 'amount' => 100 ], 'text as amount' => [ 'amount' => '<b>x</b>' ], 'list as amount' => [ 'amount' => [ 1 ] ], 'wrong currency' => [ 'currency' => 'USD' ] ] as $name => $bad ) {
	site( 'production' ); $r = hook( notice( $bad ) );
	check( 200 === $r->get_status() && 'held' === $r->get_data()['status'] && 'pending' === status() && 0 === $GLOBALS['MONTHS'] && [] === $GLOBALS['RECEIPTS'], "held: $name stays unpaid, no receipt, answered with 200" );
	$html = render( [ menu(), 'render_held_payments_notice' ] );
	check( false !== strpos( $html, 'Invoice #1 is still unpaid' ) && false !== strpos( $html, '47,500 RWF' ) && false === strpos( $html, '<b>x' ) && in_array( 'error', array_column( $GLOBALS['LOG'], 0 ), true ), "held: $name is logged and shown to staff" );
}
hook( notice() );
check( 'paid' === status() && [] === TR_Payment::holds() && '' === render( [ menu(), 'render_held_payments_notice' ] ), 'held: a correct payment afterwards clears the message' );
site( 'production' );
check( 'processed' === hook( notice( [ 'amount' => '47500.00', 'currency' => 'rwf' ] ) )->get_data()['status'], 'notice: "47500.00" and "rwf" are the same amount and currency' );
site( 'production' );
check( 'processed' === hook( notice( [ 'amount' => null ] ) )->get_data()['status'] && in_array( 'warning', array_column( $GLOBALS['LOG'], 0 ), true ), 'notice: no amount at all is accepted as today, with a warning in the log' );
site( 'production', [ 'test_mode' => true ] );
check( 'held' === hook( notice() )->get_data()['status'] && 'pending' === status() && false !== strpos( render( [ menu(), 'render_held_payments_notice' ] ), 'belongs to a live payment' ), 'modes: a live payment arriving while test mode is on is not lost: held and shown' );
site( 'production', [], [ 'irembopay_transaction_id' => 'TRT-1-BOX' ] );
check( 'held' === hook( notice() )->get_data()['status'] && 'pending' === status(), 'modes: a test number never pays an invoice on the live site' );
site( 'production' ); db()->fail_paid_update = true;
check( 500 === hook( notice() )->get_status() && 0 === $GLOBALS['MONTHS'] && [] === $GLOBALS['RECEIPTS'], 'notice: if the payment cannot be saved nothing is counted, and IremboPay is asked to repeat (500)' );

// ============================================================================
// 6. A notice and the button at the same moment
// ============================================================================
site( 'staging', $on, [ 'irembopay_invoice_number' => 'GOOD' ] );
// Both have read the invoice as unpaid. The notice completes just before the button's own UPDATE.
db()->before_paid_update = static function () { $GLOBALS['OTHER'] = hook( notice() )->get_data()['status']; };
$r = TR_Payment::check_with_irembopay( 1 );
check( 'processed' === $GLOBALS['OTHER'] && 'check_already_paid' === $r, 'same moment: the first one pays, the second is told it is already paid' );
check( 1 === $GLOBALS['MONTHS'] && 1 === count( $GLOBALS['RECEIPTS'] ) && 1 === count( $GLOBALS['EVENTS'] ) && 1 === count( $GLOBALS['ACTIONS']['tr_invoice_paid'] ), 'same moment: one month, one receipt, one history line, one enrollment' );
site( 'production' );
db()->before_paid_update = static function () { hook( notice() ); };
$_POST = $_REQUEST = [ 'tr_invoice_payment_nonce' => 'nonce-tr_invoice_payment_1', 'invoice_id' => '1', 'payment_method' => 'cash', 'payment_reference' => '' ];
try { call( 'TR_Invoice_Actions', 'handle_record_payment_submit' ); $r = 'no redirect'; } catch ( RedirectCalled $e ) { $r = $e->getMessage(); } catch ( Throwable $e ) { $r = get_class( $e ) . $e->getMessage(); }
check( false !== strpos( $r, 'payment_recorded' ) && 1 === $GLOBALS['MONTHS'] && 1 === count( $GLOBALS['EVENTS'] ) && 'irembopay' === db()->rows[1]->payment_method, 'same moment: "Record payment" by staff and a notice also count once' );
site( 'production' );
$_POST = $_REQUEST = [ 'tr_invoice_payment_nonce' => 'nonce-tr_invoice_payment_1', 'invoice_id' => '1', 'payment_method' => 'cash', 'payment_reference' => '' ];
try { call( 'TR_Invoice_Actions', 'handle_record_payment_submit' ); } catch ( RedirectCalled $e ) {}
check( 'paid' === status() && 'cash' === db()->rows[1]->payment_method && 1 === $GLOBALS['MONTHS'] && 1 === count( $GLOBALS['EVENTS'] ), 'record payment: a normal cash payment works exactly as before' );
$_POST = $_REQUEST = [];

// ============================================================================
// 7. Signatures
// ============================================================================
$cases = [
	// name => [ settings, headers(body), expected parts of the log line ]
	'documented, webhook secret'      => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => signed( $b, HOOK_SECRET ) ], [ 'valid' => true, 'header' => 'irembopay-signature', 'method' => 'documented', 'key' => 'webhook_secret', 'timestamp_unit' => 'milliseconds', 'fresh' => true ] ],
	'documented, no space, seconds'   => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => str_replace( ' ', '', signed( $b, HOOK_SECRET, time() ) ) ], [ 'valid' => true, 'timestamp_unit' => 'seconds', 'fresh' => true ] ],
	'documented, API secret key'      => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => signed( $b, LIVE_SECRET ) ], [ 'valid' => true, 'key' => 'api_secret_key' ] ],
	'documented, old header name'     => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'x-irembopay-signature' => signed( $b, HOOK_SECRET ) ], [ 'valid' => true, 'header' => 'x-irembopay-signature', 'method' => 'documented' ] ],
	'old way'                         => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'x-irembopay-signature' => hash_hmac( 'sha256', $b, HOOK_SECRET ) ], [ 'valid' => true, 'method' => 'old', 'fresh' => null ] ],
	'wrong key'                       => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => signed( $b, 'other' ) ], [ 'valid' => false, 'reason' => 'no_match', 'arrived' => true ] ],
	'changed body'                    => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => signed( $b . ' ', HOOK_SECRET ) ], [ 'valid' => false, 'reason' => 'no_match' ] ],
	'missing'                         => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [], [ 'valid' => false, 'reason' => 'no_signature', 'arrived' => false ] ],
	'rubbish'                         => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => 't=, s=,,,=' ], [ 'valid' => false, 'reason' => 'no_match' ] ],
	'too old'                         => [ [ 'webhook_secret' => HOOK_SECRET ], static fn( $b ) => [ 'irembopay-signature' => signed( $b, HOOK_SECRET, ( time() - 3600 ) * 1000 ) ], [ 'valid' => true, 'reason' => 'too_old', 'fresh' => false ] ],
	'nothing saved'                   => [ [ 'webhook_secret' => '', 'secret_key' => '' ], static fn( $b ) => [ 'irembopay-signature' => signed( $b, 'x' ) ], [ 'arrived' => true, 'valid' => false, 'reason' => 'no_key_saved' ] ],
];
$enforce_accepts = [ 'documented, webhook secret', 'documented, no space, seconds', 'documented, API secret key', 'documented, old header name', 'old way' ];
foreach ( $cases as $name => [ $set, $headers, $expect ] ) {
	site( 'production', $set ); $b = notice(); $r = hook( $b, $headers( $b ) ); $log = sig_log();
	check( 'paid' === status() && 200 === $r->get_status() && $expect === array_intersect_key( array_merge( $expect, array_intersect_key( $log, $expect ) ), $expect ) && 'observe' === $log['mode'] && false === $log['refused'], "observe: $name — logged correctly and accepted" );
	if ( 'nothing saved' === $name ) { continue; }
	site( 'production', $set + [ 'signature_mode' => 'enforce' ] ); $b = notice(); $r = hook( $b, $headers( $b ) );
	$ok = in_array( $name, $enforce_accepts, true );
	check( ( $ok ? 200 : 401 ) === $r->get_status() && ( $ok ? 'paid' : 'pending' ) === status(), "enforce: $name — " . ( $ok ? 'accepted' : 'refused with 401, invoice untouched' ) );
}
site( 'production', [ 'signature_mode' => 'enforce', 'webhook_secret' => '' ] );
check( 200 === hook( notice() )->get_status(), 'enforce: without a saved webhook secret it behaves as Observe' );

// ============================================================================
// 8. wp tangnest test-notice
// ============================================================================
function test_notice( array $args, array $assoc = [] ): string { $GLOBALS['CLI'] = []; try { ( new TR_CLI_Command() )->test_notice( $args, $assoc ); } catch ( DieCalled $e ) {} return implode( "\n", $GLOBALS['CLI'] ); }
site( 'production' );
check( false !== strpos( test_notice( [ '1' ] ), 'Refused' ) && 'pending' === status() && [] === $GLOBALS['POSTED'], 'test-notice: refuses on the live site, sends nothing' );
site( 'production', [ 'test_mode' => true ] );
check( false !== strpos( test_notice( [ '1' ] ), 'Refused' ) && [] === $GLOBALS['POSTED'], 'test-notice: refuses on the live site in test mode too' );
site( 'staging', [ 'webhook_secret' => HOOK_SECRET ], [ 'irembopay_invoice_number' => 'LIVE1', 'irembopay_transaction_id' => 'TR-1-LIVE' ] );
$out = test_notice( [ '1' ] ); $log = sig_log();
check( 'paid' === status() && $GLOBALS['CONFIRMED'] && false !== strpos( $out, 'HTTP 200' ) && 'https://lms.example/wp-json/irembopay/v1/webhook' === $GLOBALS['POSTED'][0][0], 'test-notice: asks first, posts to the WooCommerce address, the invoice becomes paid' );
check( true === $log['valid'] && 'documented' === $log['method'] && 'milliseconds' === $log['timestamp_unit'] && true === $log['fresh'], 'test-notice: signed the documented way' );
site( 'staging', [ 'sandbox_secret_key' => '' ] );
$out = test_notice( [ '1' ] );
check( 'paid' === status() && false !== strpos( $out, 'no_key_saved' ) && 'no_key_saved' === sig_log()['reason'], 'test-notice: works before any sandbox key exists' );
site( 'staging' );
check( false !== strpos( test_notice( [ '1' ], [ 'amount' => '1' ] ), '"held"' ) && 'pending' === status(), 'test-notice: --amount shows a mismatch being held' );
check( false !== strpos( sig_log()['address'], '/irembopay/v1/webhook' ), 'two addresses: the log says "old"' );
site( 'staging', [ 'webhook_secret' => HOOK_SECRET ] ); $out = test_notice( [ '1' ], [ 'address' => 'own' ] );
check( 'paid' === status() && 'https://lms.example/wp-json/tangnest-robotics/v1/webhook' === $GLOBALS['POSTED'][0][0] && false !== strpos( $out, 'HTTP 200' ) && false !== strpos( sig_log()['address'], '/tangnest-robotics/v1/webhook' ) && true === sig_log()['valid'], 'two addresses: --address=own goes to our own, same handling, and the log says so' );
$b = (string) $GLOBALS['POSTED'][0][1]['body']; $again = rest( '/irembopay/v1/webhook', $b, $GLOBALS['POSTED'][0][1]['headers'] ); check( 200 === $again->get_status() && 1 === $GLOBALS['MONTHS'], 'two addresses: the same notice at both counts once' );
site( 'staging' ); check( false !== strpos( test_notice( [ '1' ], [ 'address' => 'http://evil.test' ] ), 'ERROR' ) && [] === $GLOBALS['POSTED'], 'two addresses: only "old" or "own"' );
$h = render( [ 'TR_Settings_Page', 'render' ] ); check( false !== strpos( $h, '/tangnest-robotics/v1/webhook' ) && false !== strpos( $h, '/irembopay/v1/webhook' ) && false !== strpos( $h, 'Set this address in your IremboPay portal. Until you do, notices still arrive at the old address' ), 'two addresses: both on the settings page' );
site( 'staging', [], [ 'status' => 'paid' ] );
check( false !== strpos( test_notice( [ '1' ] ), 'ERROR' ) && [] === $GLOBALS['POSTED'], 'test-notice: refuses an invoice that is not due' );

// ============================================================================
// 9. No key, secret or live value anywhere
// ============================================================================
site( 'production', [ 'webhook_secret' => HOOK_SECRET ] ); render( [ 'TR_Settings_Page', 'render' ] );
site( 'staging', [ 'webhook_secret' => HOOK_SECRET ] ); $html = render( [ 'TR_Settings_Page', 'render' ] );
check( false === strpos( $html, 'AAAA' ) && false === strpos( $html, 'BBBB' ) && false !== strpos( $html, 'never used on this site' ) && false !== strpos( $html, 'Webhook secret: set' ) && false === strpos( $html, 'EEEE' ), 'leaks: on staging Settings shows not even the last letters of a live key' );
$pages = implode( "\n", $GLOBALS['OUTPUT'] ); $logs = implode( "\n", $GLOBALS['LOG_ALL'] );
check( count( $GLOBALS['OUTPUT'] ) > 60 && count( $GLOBALS['LOG_ALL'] ) > 200, 'leaks: the check below covers every page, email, command output and log line of this whole run' );
foreach ( [ 'live secret key' => LIVE_SECRET, 'live public key' => LIVE_PUBLIC, 'sandbox secret key' => BOX_SECRET, 'webhook secret' => HOOK_SECRET ] as $name => $value ) {
	check( false === strpos( $pages, $value ), "leaks: the $name is on no page, email or command output" );
	check( false === strpos( $logs, $value ), "leaks: the $name is in no log line, debug lines included" );
}
$pages_without_words = str_replace( '(&quot;_live_&quot;)', '', str_replace( '("_live_")', '', $pages ) ); // the refusal message names the marker itself
check( false === stripos( $pages_without_words, '_live_' ) && false === stripos( $logs, '_live_' ), 'leaks: no "_live_" value on any page, email or log line' );
check( 0 === preg_match( '/[0-9a-f]{64}/', $logs ), 'leaks: no signature is logged either' );

check( [] === $GLOBALS['PHP_NOTICES'], 'php: no warning or notice in the whole run' . ( $GLOBALS['PHP_NOTICES'] ? ' — ' . implode( ' | ', array_unique( $GLOBALS['PHP_NOTICES'] ) ) : '' ) );

echo "\n" . ( $failures > 0 ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures > 0 ? 1 : 0 );
}
