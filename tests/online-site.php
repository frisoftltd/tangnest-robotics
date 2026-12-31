<?php
/**
 * A made-up site for the online-family tests (test-add-child.php,
 * test-child-links.php and test-app.php): WordPress stand-ins, a small in-memory database that
 * understands the plugin's own statements (and stops on any it does not know),
 * and the REAL plugin classes. Not a test by itself.
 * Every name, email and phone number here is made up.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ROOT', dirname( __DIR__ ) . '/' );
define( 'TANGNEST_ROBOTICS_PLUGIN_DIR', ROOT );
define( 'DAY_IN_SECONDS', 86400 ); define( 'HOUR_IN_SECONDS', 3600 ); define( 'MINUTE_IN_SECONDS', 60 );
define( 'TANGNEST_ROBOTICS_PLUGIN_URL', 'http://example.test/plugin/' );
define( 'TANGNEST_ROBOTICS_VERSION', '0.15.0' ); define( 'TANGNEST_ROBOTICS_DB_VERSION', '0.15.0' );

// ------------------------------------------------------------ WP stand-ins
class DieCalled extends Exception {}
class WP_Error { private string $m; private string $c; public function __construct( $c = '', $m = '' ) { $this->m = $m; $this->c = $c; } public function get_error_code() { return $this->c; } public function get_error_message() { return $this->m; } }
class WP_User { public $ID = 0; public $user_email = ''; public $user_login = ''; public $display_name = ''; public $first_name = ''; public $last_name = ''; public $user_pass = ''; public $role = 'subscriber'; public $roles = []; }

defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 604800 );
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
function get_permalink( $id = 0 ) { return $GLOBALS['PAGES'][ $id ] ?? 'http://example.test/dashboard/'; }
function home_url( $p = '' ) { return 'http://example.test' . $p; } function admin_url( $p = '' ) { return 'http://example.test/wp-admin/' . $p; }
function add_query_arg( $k, $v = '', $u = '' ) { if ( is_array( $k ) ) { $u = (string) $v; $q = http_build_query( $k ); } else { $q = "$k=$v"; } return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . $q; }
function wp_login_url( $r = '' ) { return 'http://example.test/wp-login.php?redirect_to=' . rawurlencode( $r ); }
function wp_lostpassword_url( $r = '' ) { return 'http://example.test/wp-login.php?action=lostpassword&redirect_to=' . rawurlencode( $r ); }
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
	$GLOBALS['USERS'][ $u->ID ] = $u; $GLOBALS['PASSWORDS'][ $u->ID ] = $d['user_pass']; $u->user_pass = password_hash( $d['user_pass'], PASSWORD_BCRYPT, [ 'cost' => 4 ] );
	return $u->ID;
}
function get_userdata( $id ) { return $GLOBALS['USERS'][ (int) $id ] ?? false; }
function get_user_meta( $id, $k, $s = false ) { return $GLOBALS['USERMETA'][ $id ][ $k ] ?? ''; }
function update_user_meta( $id, $k, $v ) { $GLOBALS['USERMETA'][ $id ][ $k ] = $v; return true; }
function delete_user_meta( $id, $k ) { unset( $GLOBALS['USERMETA'][ $id ][ $k ] ); return true; }
function clean_user_cache( $id ) {}
function wp_parse_auth_cookie( $c = '', $s = '' ) { return $GLOBALS['AUTH'] ?? false; }
/** As WordPress: an address that somebody else has is refused. */
function wp_update_user( $d ) { $o = email_exists( $d['user_email'] ); if ( $o && $o !== $d['ID'] ) { return new WP_Error( 'existing_user_email', 'taken' ); } $GLOBALS['USERS'][ $d['ID'] ]->user_email = $d['user_email']; return $d['ID']; }
function wp_check_password( $p, $hash, $id = '' ) { return '' !== $hash && password_verify( $p, $hash ); }
/** As WordPress 7.2: writes the hash, then says so with the plain password. */
function wp_set_password( $p, $id ) { $GLOBALS['PASSWORDS'][ $id ] = $p; $GLOBALS['USERS'][ $id ]->user_pass = password_hash( $p, PASSWORD_BCRYPT, [ 'cost' => 4 ] ); foreach ( $GLOBALS['ACTIONS']['wp_set_password'] ?? [] as $cb ) { $cb( $p, $id ); } }
function get_current_user_id() { return $GLOBALS['ME']; } function is_user_logged_in() { return $GLOBALS['ME'] > 0; }
function wp_get_current_user() { return get_userdata( $GLOBALS['ME'] ) ?: new WP_User(); }
function user_can( $u, $c ) { $u = $u instanceof WP_User ? $u : get_userdata( $u ); return $u && 'editor' === $u->role; }
function current_user_can( $c ) { return in_array( $c, $GLOBALS['CAPS'] ?? [], true ); }
function is_page( $id = 0 ) { return true; } function is_admin() { return ! empty( $GLOBALS['ADMIN'] ); }
function get_post_type( $id ) { return 'courses'; } function get_bloginfo() { return 'Tangnest'; } function has_shortcode() { return false; }
function wp_login_form( $a = [] ) { echo 'LOGIN FORM'; }
function nocache_headers() {}
function is_embed() { return false; } function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); } function get_post_status( $id ) { return $GLOBALS['COURSE_STATUS'] ?? 'publish'; }
function tutor() { return (object) [ 'course_post_type' => 'courses', 'lesson_post_type' => 'lesson' ]; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['ACTIONS'][ $h ][] = $cb; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['FILTERS'][ $h ][] = $cb; } function remove_filter( $h, $cb ) { $GLOBALS['FILTERS'][ $h ] = array_filter( $GLOBALS['FILTERS'][ $h ] ?? [], static fn( $x ) => $x !== $cb ); } function apply_filters( $h, $v ) { return $GLOBALS['ANSWERS'][ $h ] ?? $v; } function add_shortcode() {} function wp_enqueue_style() {} function wp_register_style() {}
function do_action( $h, ...$a ) { foreach ( $GLOBALS['ACTIONS'][ $h ] ?? [] as $cb ) { $cb( ...$a ); } }
function wp_mail( ...$a ) { return true; }

class TR_Logger {
	public static function info( $m, $c = [] ) { $GLOBALS['LOG'][] = $m . json_encode( $c ); }
	public static function warning( $m, $c = [] ) { self::info( $m, $c ); } public static function error( $m, $c = [] ) { self::info( $m, $c ); } public static function debug( $m, $c = [] ) { self::info( $m, $c ); }
}
class TR_Notifications { public static function send( string $to, string $s, string $b ): bool { $GLOBALS['MAIL'][] = [ $to, $s, $b ]; return true; } public static function maybe_send_welcome_email( ...$a ) { return true; }
	public static function resend_welcome_email( ...$a ) { $GLOBALS['SENT'][] = [ 'welcome', $a ]; return true; } public static function send_access_link_email( $u, $f ) { $GLOBALS['SENT'][] = [ 'access', [ $u->ID, $f ] ]; return true; } public static function send_reminder_email( $i ) { $GLOBALS['SENT'][] = [ 'reminder', [ $i ] ]; return $GLOBALS['REMINDER_WORKS'] ?? true; }
	public static function reminder_due_line( $d ) { return 'Due ' . $d; } public static function pay_url_with_token( $i, $t ) { return "http://example.test/p/$t?tr_pay=$i"; } public static function build_whatsapp_message_url( $p, array $l ) { return '' === $p ? '' : 'WA ' . $p . "\n" . implode( "\n", $l ); } }
class TR_Message_Tokens { public static function get_or_generate_url( $i ) { return 'http://example.test/p/tok'; } public static function get_or_generate( $i ) { return 'tok'; } public static function status_label( $f ) { return 'Message link state'; } }
class TR_Parent_Dashboard {
	const OPTION_PAGE_ID = 'dash';
	public static function get_url(): string { return 'http://example.test/dashboard/'; } public static function generate_raw_token(): string { return rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' ); } public static function consume_token_login_notice( $i ) { return false; } public static function just_paid() { return false; } public static function consume_dead_token_notice( ...$a ) { return false; } public static function build_access_url( $t ) { return 'http://example.test/p/' . $t; }
	const SHORT_TOKEN_PATTERN = '[A-Za-z0-9_-]{22}'; public static function short_link_base() { return 'p'; } public static function is_link_previewer_request() { return ! empty( $GLOBALS['PREVIEW'] ); }
}
class TR_IremboPay_Settings { public static function is_enabled() { return true; } public static function parents_can_pay() { return true; } public static function test_label_html() { return $GLOBALS['TEST_LABEL'] ?? ''; } public static function show_test_label() { return '' !== ( $GLOBALS['TEST_LABEL'] ?? '' ); } public static function is_test_mode() { return false; } public static function is_live_paused() { return false; } }
class TR_Payment { public static function hold_messages(): array { return $GLOBALS['HELD'] ?? []; }
	public static function can_check( $i ) { return $GLOBALS["CAN_CHECK"] ?? false; } public static function is_payable( $i ) { return in_array( $i->status, [ 'pending', 'overdue' ], true ); } public static function parents_can_pay( $i ) { return self::is_payable( $i ); }
	public static function payment_page_url( int $id ) { return 'http://example.test/dashboard/?tr_pay=' . $id; } public static function clear_hold( $i ) {}
}

/** Only the enrollment calls the plugin makes. Rows live in the fake database's wp_posts. */
class Fake_Tutor {
	public int $max = 0; public array $contents = []; public array $done = [];
	public function get_course_contents_by_id( $c ) { return $this->contents[ $c ] ?? []; }
	public function is_completed_lesson( $l, $u ) { return $this->done[ $u ][ $l ] ?? false; }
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
	const DEFAULTS = [ 'wp_tr_families' => [ 'trial_status' => 'none', 'trial_ends_at' => null, 'trial_days' => null, 'trial_phone' => null, 'trial_reminded_early' => 0, 'trial_reminded_last' => 0, 'negotiated_amount' => null ], 'wp_tr_invoices' => [ 'original_amount' => null, 'reminder_count' => 0, 'last_reminder_sent' => null, 'paid_at' => null, 'payment_method' => null, 'irembopay_invoice_number' => null ], 'wp_tr_students' => [ 'wp_user_id' => null, 'trial_status' => 'none', 'trial_days' => null, 'trial_ends_at' => null, 'trial_reminded_early' => 0, 'trial_reminded_last' => 0 ] ];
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
		if ( preg_match( "/^SELECT user_id FROM wp_usermeta WHERE meta_key = '(\w+)' AND meta_value = '(\w+)' LIMIT 1$/", $sql, $m ) ) { foreach ( $GLOBALS['USERMETA'] as $id => $meta ) { if ( $m[2] === ( $meta[ $m[1] ] ?? '' ) ) { return [ (object) [ 'user_id' => $id ] ]; } } return []; }
		$sql = trim( preg_replace( '/\s+/', ' ', $sql ) );
		if ( preg_match( '/^SELECT l\.\*, i\.status AS invoice_status FROM .* WHERE i\.family_id = (\d+) ORDER BY l\.id ASC$/', $sql, $m ) ) {
			$out = [];
			foreach ( $this->t['wp_tr_invoice_lines'] ?? [] as $l ) { $i = $this->t['wp_tr_invoices'][ $l->invoice_id ] ?? null; if ( $i && $i->family_id == $m[1] ) { $c = clone $l; $c->invoice_status = $i->status; $out[] = $c; } }
			return $out;
		}
		if ( 0 === strpos( $sql, 'SELECT i.* FROM wp_tr_invoices i' ) && strpos( $sql, 'l.id IS NULL' ) ) {
			return array_values( array_filter( $this->t['wp_tr_invoices'] ?? [], fn( $i ) => 'online' === $this->t['wp_tr_families'][ $i->family_id ]->family_type && 'cancelled' !== $i->status && ! in_array( $i->id, array_map( static fn( $l ) => (int) $l->invoice_id, $this->t['wp_tr_invoice_lines'] ?? [] ), true ) ) );
		}
		if ( preg_match( "/^SELECT COUNT\(DISTINCT family_id\) FROM wp_tr_students WHERE trial_status = 'active'$/", $sql ) ) { return [ (object) [ 'n' => count( array_unique( array_map( static fn( $s ) => (int) $s->family_id, array_filter( $this->t['wp_tr_students'] ?? [], static fn( $s ) => 'active' === $s->trial_status ) ) ) ) ] ]; }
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

foreach ( [ 'db', 'programs', 'families', 'students', 'invoices', 'family-events', 'camps', 'camp-registration', 'invoice-lines', 'child-passwords', 'access-tokens', 'online', 'online-registration', 'online-trials', 'online-add-child', 'child-links', 'online-cards', 'tutor-progress', 'course-gate', 'child-pictures', 'parent-picture', 'app-data', 'app', 'profile' ] as $f ) { require_once ROOT . "includes/class-tr-$f.php"; }

$failures = 0; $passes = 0;
function check( bool $ok, string $label ): void { global $failures, $passes; if ( $ok ) { $passes++; echo "PASS: $label\n"; } else { $failures++; echo "FAIL: $label\n"; } }
function db(): Memory_DB { return $GLOBALS['wpdb']; }
function rows( string $t ): array { return array_values( db()->t[ "wp_tr_$t" ] ?? [] ); }

/** A clean site with one online package (47,500 / 85,000 / 120,000, further children 35,000). */
function site( array $package = [] ): void {
	$GLOBALS['wpdb'] = new Memory_DB(); $GLOBALS['TUTOR'] = new Fake_Tutor(); $GLOBALS['NEXT_USER'] = 100; $GLOBALS['ME'] = 0; $GLOBALS['ACTIONS'] = [];
	foreach ( [ 'USERS', 'USERMETA', 'PASSWORDS', 'MAIL', 'LOG', 'TRANSIENTS' ] as $k ) { $GLOBALS[ $k ] = []; }
	$GLOBALS['ROLLBACKS'] = 0; $GLOBALS['FAIL_USER'] = false; $_POST = []; $_GET = [];
	$GLOBALS['OPTIONS'] = [ 'permalink_structure' => '', 'dash' => 5, TR_Online::OPTION => [ 'enabled' => 1, 'page_id' => 6, 'notify_email' => 'office@example.test' ], TR_Camp_Registration::OPTION => [ 'enabled' => 1, 'notify_email' => 'camps@example.test' ], TR_Invoice_Lines::UPGRADE_OPTION => [ 'ok' => true ] ];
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
function wp_set_current_user( $id ) { $GLOBALS['ME'] = (int) $id; }
/** As WordPress: signing in starts a session, with whatever 'attach_session_information' adds. */
function wp_set_auth_cookie( $id, $r = false ) { $GLOBALS['COOKIES'][] = [ (int) $id, $r, array_reduce( $GLOBALS['FILTERS']['auth_cookie_expiration'] ?? [], static fn( $v, $cb ) => $cb( $v, $id, $r ), 14 * 86400 ) ]; $s = []; foreach ( $GLOBALS['FILTERS']['attach_session_information'] ?? [] as $cb ) { $s = $cb( $s, $id ); } $GLOBALS['SESSION'] = $s; }
function wp_logout() { $GLOBALS['LOGOUTS'][] = $GLOBALS['ME']; $GLOBALS['ME'] = 0; $GLOBALS['SESSION'] = null; } function wp_logout_url( $r = '' ) { return 'http://example.test/logout?to=' . $r; }
function wp_die( $m = '', $t = '', $a = [] ) { throw new DieCalled( 'die ' . ( $a['response'] ?? 500 ) . ' ' . $m ); }
function get_query_var( $k, $d = '' ) { return $GLOBALS['QUERY'][ $k ] ?? $d; } function get_post_field( $f, $id ) { return 'dashboard'; } function add_rewrite_rule( ...$a ) { $GLOBALS['REWRITES'][] = $a; }
function get_user_by( $by, $v ) { foreach ( $GLOBALS['USERS'] as $u ) { if ( strtolower( 'login' === $by ? $u->user_login : $u->user_email ) === strtolower( $v ) ) { return $u; } } return false; }
function wp_get_session_token() { return isset( $GLOBALS['SESSION'] ) ? 'token' : ''; }
class WP_Session_Tokens { public static function get_instance( $id ) { $x = new self(); $x->id = (int) $id; return $x; } public function get( $t ) { return $GLOBALS['SESSION']; } public function destroy_all() { $GLOBALS['SIGNED_OUT'][] = $this->id; } private $id = 0; }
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
/** The free trial per child, by first name. */
function trials(): array { $o = []; foreach ( rows( 'students' ) as $s ) { $o[ $s->first_name ] = $s->trial_status; } return $o; }
const CONTACT = 'We cannot add this child online. Please contact Tangnest';

function check_admin_referer( $a, $n = '' ) { if ( 'good' !== ( '' === $n ? $_GET['_wpnonce'] ?? '' : $_POST[ $n ] ?? '' ) ) { throw new DieCalled(); } return 1; }
function wp_safe_redirect( $u ) { throw new DieCalled( $u ); }
function start( int $children ): int { site(); new TR_Child_Passwords(); return family( $children ); }
function child_id( int $n = 0 ): int { return (int) rows( 'students' )[ $n ]->wp_user_id; }
/** The parent presses "Get a new password". Returns where the page redirects to ('' = it does not). */
function press_reset( int $student ): string {
	$_POST = [ 'tr_online_reset_student' => (string) $student, 'tr_online_reset_nonce' => 'good' ]; $_SERVER['REQUEST_METHOD'] = 'POST'; $to = '';
	try { TR_Online::maybe_handle_password_reset(); } catch ( DieCalled $e ) { $to = $e->getMessage(); }
	$_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; return $to;
}
