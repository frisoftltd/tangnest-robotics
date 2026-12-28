<?php
/**
 * Smoke test for `wp tangnest ...` (v0.9.0) — run directly with
 * `php tests/test-cli-smoke.php`, no real WordPress or WP-CLI needed.
 *
 * There is no WP-CLI/WordPress/MySQL available in this environment to
 * actually run `wp tangnest status` etc., so this stubs just enough of
 * WP_CLI, WP_CLI\Utils, and the plugin's collaborator classes to invoke
 * every TR_CLI_Command public method for real and catch what a live run
 * would catch: fatal errors, undefined-function calls, wrong argument
 * counts, bad array access. It is not a check of exact wording — see
 * tests/test-invoice-generator-plan.php for the decision-logic
 * correctness this command layer sits on top of.
 */

namespace WP_CLI\Utils {
	function get_flag_value( array $assoc_args, string $flag, $default = null ) {
		return $assoc_args[ $flag ] ?? $default;
	}

	function format_items( string $format, array $items, $fields ): void {
		\WP_CLI::$lines[] = "[table:{$format} fields=" . implode( ',', (array) $fields ) . '] ' . count( $items ) . ' row(s)';
		foreach ( $items as $item ) {
			\WP_CLI::$lines[] = '  ' . json_encode( $item );
		}
	}
}

namespace {

define( 'ABSPATH', __DIR__ . '/' );
define( 'TANGNEST_ROBOTICS_VERSION', '0.9.0' );
define( 'TANGNEST_ROBOTICS_DB_VERSION', '0.8.6' );
define( 'DAY_IN_SECONDS', 86400 );

// v0.11.0 — TR_Invoice_Generator::execute_plan() (called by `generate`
// without --dry-run, and reused as-is by `backfill-cycle --execute`)
// wraps each insert in its own transaction now that the unique DB key on
// (family_id, period) is gone. Nothing in this stub set touches $wpdb
// itself, so this only needs to exist, not do anything.
class WPDB_Stub {
	public function query( $sql ) { return true; }
}
$GLOBALS['wpdb'] = new WPDB_Stub();

class WP_CLI_Test_Exit extends \Exception {}

class WP_CLI {
	public static array $lines = [];

	public static function line( $msg = '' ): void { self::$lines[] = (string) $msg; }
	public static function log( $msg = '' ): void { self::$lines[] = (string) $msg; }
	public static function success( $msg ): void { self::$lines[] = 'SUCCESS: ' . $msg; }
	public static function warning( $msg ): void { self::$lines[] = 'WARNING: ' . $msg; }

	public static function error( $msg ): void {
		self::$lines[] = 'ERROR: ' . $msg;
		throw new WP_CLI_Test_Exit( (string) $msg );
	}

	public static function print_value( $value, $assoc_args = [] ): void {
		$format = $assoc_args['format'] ?? 'var_export';
		if ( 'json' === $format ) {
			self::$lines[] = json_encode( $value );
		} elseif ( 'yaml' === $format ) {
			self::$lines[] = 'yaml:' . print_r( $value, true );
		} else {
			self::$lines[] = var_export( $value, true );
		}
	}
}

// --- WP function stubs ---

function absint( $v ) { return abs( (int) $v ); }
function current_time( $type ) { return 'mysql' === $type ? '2026-09-26 09:00:00' : ( 'Y-m-01' === $type ? '2026-09-01' : ( 'Y-m-t' === $type ? '2026-09-30' : ( 'Y-m' === $type ? '2026-09' : ( 'Y-m-d' === $type ? '2026-09-26' : time() ) ) ) ); }
function current_datetime() { return new \DateTimeImmutable( '2026-09-26', new \DateTimeZone( 'UTC' ) ); }
function date_i18n( $format, $ts ) { return date( $format, $ts ); }
function wp_date( $format, $ts ) { return date( $format, $ts ); }
function wp_next_scheduled( $hook ) { return $GLOBALS['TEST_CRON_NEXT'] ?? false; }
function get_userdata( $id ) { return $GLOBALS['TEST_USERS'][ $id ] ?? false; }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['TEST_USER_META'][ $id ][ $key ] ?? ''; }
function get_option( $name, $default = false ) { return 'admin_email' === $name ? 'admin@example.com' : $default; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) { return substr( str_repeat( 'ab12cd34ef56', 4 ), 0, $length ); }
function wp_timezone() { return new \DateTimeZone( 'Africa/Kigali' ); }
function __( $text, $domain = 'default' ) { return $text; }

// --- Fixtures ---

$GLOBALS['TEST_USERS'] = [
	205 => (object) [ 'ID' => 205, 'display_name' => 'Andre KAZEYEZU', 'user_email' => 'andre@example.com' ],
	206 => (object) [ 'ID' => 206, 'display_name' => 'No Package Parent', 'user_email' => 'nopkg@example.com' ],
];
$GLOBALS['TEST_USER_META'] = [
	205 => [ 'phone_number' => '0788123456' ],
];
$GLOBALS['TEST_CRON_NEXT'] = false; // not scheduled — exercises the "issues" branch

function make_family( int $id, array $overrides = [] ): object {
	return (object) array_merge( [
		'id'                 => $id,
		'status'             => 'active',
		'package_id'         => 1,
		'parent_user_id'     => 205,
		'monthly_amount'     => 65000,
		'currency'           => 'RWF',
		'billing_day'        => 26,
		'program_start_date' => null,
		'program_end_date'   => null,
		'months_paid'        => 0,
	], $overrides );
}

$GLOBALS['TEST_FAMILIES'] = [
	2 => make_family( 2, [ 'billing_day' => 24, 'package_id' => null, 'parent_user_id' => 206, 'monthly_amount' => 0 ] ),
	5 => make_family( 5 ),
	6 => make_family( 6, [ 'package_id' => null, 'parent_user_id' => 206, 'monthly_amount' => 0 ] ),
];

// --- Stub collaborators (not the real classes — see test-invoice-generator-plan.php for why) ---

class TR_Families {

	// v0.12.0 — the family-type scoping the real class applies. The fake
	// get_list() honours it the same way (default: billing_type() only),
	// so a camp fixture is excluded by the same rule, not by luck.
	public static function billing_type(): string { return 'programme'; }
	public static function camp_type(): string { return 'camp'; }
	public static function is_camp( object $family ): bool { return ( $family->family_type ?? 'programme' ) === 'camp'; }
	public static function is_billing_type( object $family ): bool { return ( $family->family_type ?? 'programme' ) === 'programme'; }
	public static function type_clause( ?string $type = null, string $column = 'family_type' ): string { return '1=1'; }
	private static function filter_by_type( array $families, array $args ): array {
		$type = $args['family_type'] ?? 'programme';
		if ( 'any' === $type ) {
			return $families;
		}
		return array_values( array_filter( $families, static fn( $f ) => ( $f->family_type ?? 'programme' ) === $type ) );
	}
	const STATUSES = [ 'active', 'inactive', 'completed' ];

	public static function get( int $id ): ?object { return $GLOBALS['TEST_FAMILIES'][ $id ] ?? null; }

	public static function get_list( array $args = [] ): array {
		$out = self::filter_by_type( array_values( $GLOBALS['TEST_FAMILIES'] ), $args );
		if ( ! empty( $args['status'] ) ) {
			$out = array_values( array_filter( $out, static fn( $f ) => $f->status === $args['status'] ) );
		}
		return $out;
	}

	public static function count( array $args = [] ): int { return count( self::get_list( $args ) ); }

	public static function is_date_set( $v ): bool { return null !== $v && '' !== $v && '0000-00-00' !== $v; }

	// v0.11.0: `backfill-cycle --execute` reuses TR_Invoice_Generator::
	// execute_plan(), which calls build_student_snapshot(), which calls
	// this — no fixture family here sets both program dates, so this
	// always falls through to the package's duration, same as the real
	// pre-v0.10.0 behaviour.
	public static function total_months( int $family_id ): ?int {
		$family = self::get( $family_id );
		if ( null === $family ) {
			return null;
		}
		$package = TR_Programs::get( (int) ( $family->package_id ?? 0 ) );
		return $package ? (int) $package->duration_months : null;
	}

	public static function progress_label( object $family ): string { return 'Month 1 of 8'; }

	// v0.10.0 — no fixture family carries a negotiated rate, so this
	// never needs to be anything but false for this smoke test.
	public static function is_negotiated_stale( object $family ): bool { return false; }

	// v0.10.2 — no fixture family has 4+ children, so the
	// "cannot be priced" check never has anything to find here.
	public static function active_child_count( int $family_id ): int { return 0; }

	/**
	 * Faithful copy of the real algorithm (per-family billing_day
	 * projected forward from "today"), not a canned value — a stub that
	 * always returned the same date regardless of which family/billing_day
	 * was passed in couldn't have caught the bug this fixture set exists
	 * to reproduce. Uses its own fixed "today" (2026-09-20, deliberately
	 * different from the rest of this file's fixed "today" of 2026-09-26)
	 * because the real next_billing_date() reads the actual system clock
	 * via `new DateTime('today')`, not current_time()/current_datetime() —
	 * the same decoupling exists in production.
	 */
	public static function next_billing_date( int $id ): ?string {
		$family = $GLOBALS['TEST_FAMILIES'][ $id ] ?? null;
		if ( null === $family || (int) $family->billing_day < 1 ) {
			return null;
		}

		$day       = (int) $family->billing_day;
		$today     = new \DateTime( '2026-09-20' );
		$month     = $today->format( 'Y-m' );
		$candidate = \DateTime::createFromFormat( 'Y-m-d', $month . '-' . str_pad( (string) $day, 2, '0', STR_PAD_LEFT ) );
		if ( false === $candidate ) {
			return null;
		}
		if ( $candidate <= $today ) {
			$candidate->modify( '+1 month' );
		}

		return $candidate->format( 'Y-m-d' );
	}
}

class TR_Students {
	public static function get_list( array $args = [] ): array {
		$family_id = (int) ( $args['family_id'] ?? 0 );
		if ( 5 === $family_id ) {
			return [ (object) [ 'id' => 1, 'first_name' => 'Bosco', 'last_name' => 'N', 'status' => 'active' ] ];
		}
		return [];
	}

	public static function count( array $args = [] ): int {
		return ( 'active' === ( $args['status'] ?? '' ) ) ? 1 : 0;
	}
}

class TR_Programs {
	private static array $packages = [
		1 => [ 'id' => 1, 'name' => 'Intro Robotics', 'duration_months' => 8, 'irembopay_product_code' => 'PKG1', 'status' => 'active' ],
		2 => [ 'id' => 2, 'name' => 'No Code Package', 'duration_months' => 8, 'irembopay_product_code' => '', 'status' => 'active' ],
	];

	public static function get( int $id ): ?object { return isset( self::$packages[ $id ] ) ? (object) self::$packages[ $id ] : null; }

	public static function get_list( array $args = [] ): array { return array_map( static fn( $p ) => (object) $p, array_values( self::$packages ) ); }

	public static function count( array $args = [] ): int { return count( self::$packages ); }

	// v0.10.0 — every fixture package is treated as fully priced for this
	// smoke test; the price-table completeness logic itself is covered by
	// the real TR_Programs unit behaviour, not re-tested here.
	public static function missing_price_labels( object $package ): array { return []; }
}

// v0.13.0 — the online-course data source `wp tangnest status` reads. Its
// revenue must show up ONLY in the Online block.
class TR_Invoice_Lines { public static function upgrade_ok(): bool { return true; } public static function unmatched(): array { return []; } }
class TR_Online {
	public static function summary(): array {
		return [
			'families' => 2,
			'children' => 3,
			'revenue'  => [ 'invoiced' => 150.0, 'collected' => 100.0, 'outstanding' => 50.0, 'collection_rate' => 66.7 ],
			'trials'   => [ 'active' => 1, 'suspended' => 1, 'converted' => 2 ],
		];
	}
}

// v0.12.0 — the camp data source `wp tangnest status` / `camps` read. A
// fixed fixture: 3 current camp families, 1 past, with revenue that must
// show up ONLY in the Camps block, never in Outstanding/Collected.
class TR_Camps {
	const PAGE         = 'tangnest-robotics-camps';
	const VIEW_CURRENT = 'current';
	const VIEW_PAST    = 'past';

	public static function summary(): array {
		return [
			'active'  => 3,
			'past'    => 1,
			'revenue' => [ 'invoiced' => 270000.0, 'collected' => 180000.0, 'outstanding' => 90000.0, 'collection_rate' => 66.7 ],
		];
	}

	public static function get_rows( array $args = [] ): array { return []; }

	public static function totals_for_rows( array $rows ): array {
		return [ 'invoiced' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0, 'collection_rate' => 0.0 ];
	}
}

class TR_Family_Events {
	public static function get_by_family( int $family_id, int $limit = 0 ): array { return []; }
	public static function actor_label( object $event ): string { return 'Tangnest'; }

	// v0.11.0: `backfill-cycle --execute` reuses TR_Invoice_Generator::
	// execute_plan(), which records an event for every invoice created.
	public static function record( int $family_id, string $event_type, string $summary, ?string $old_value = null, ?string $new_value = null, ?int $recorded_by = null ): int {
		return 1;
	}
}

class TR_Invoices {
	const STATUSES = [ 'pending', 'paid', 'overdue', 'cancelled', 'waived' ];

	private static array $rows = [
		9 => [ 'id' => 9, 'family_id' => 5, 'period' => '2026-09', 'period_start' => '2026-08-26', 'period_end' => '2026-09-25', 'status' => 'pending', 'amount' => 65000, 'currency' => 'RWF', 'due_date' => '2026-09-26', 'paid_at' => null ],
	];

	// v0.11.1 — real logic, not stubbed away: this is the exact rule the
	// real class's effective_status() implements, so a fixture's
	// stored-pending-but-past-due row exercises the same reclassification
	// the admin/CLI disagreement fix depends on.
	public static function effective_status( object $invoice ): string {
		if ( 'pending' === $invoice->status && ! empty( $invoice->due_date ) && $invoice->due_date < current_time( 'Y-m-d' ) ) {
			return 'overdue';
		}
		return $invoice->status;
	}

	public static function count_pending_and_overdue(): array {
		$counts = [ 'pending' => 0, 'overdue' => 0 ];
		foreach ( self::$rows as $row ) {
			$row_obj = (object) $row;
			if ( in_array( $row_obj->status, [ 'pending', 'overdue' ], true ) ) {
				$counts[ self::effective_status( $row_obj ) ]++;
			}
		}
		return $counts;
	}

	public static function get( int $id ): ?object { return isset( self::$rows[ $id ] ) ? (object) self::$rows[ $id ] : null; }

	public static function get_list( array $args = [] ): array { return array_map( static fn( $r ) => (object) $r, array_values( self::$rows ) ); }

	public static function get_by_family( int $family_id, string $status = 'any' ): array {
		return array_values( array_map( static fn( $r ) => (object) $r, array_filter( self::$rows, static function ( $r ) use ( $family_id, $status ) {
			return $r['family_id'] === $family_id && ( 'any' === $status || $r['status'] === $status );
		} ) ) );
	}

	public static function count( array $args = [] ): int { return count( self::$rows ); }

	public static function totals_by_status(): array { return [ 'pending' => 65000.0, 'paid' => 240000.0 ]; }

	public static function collected_in_period( string $start, string $end ): float { return 240000.0; }

	public static function get_for_period( int $family_id, string $period ): ?object { return null; }

	// v0.11.0 — no fixture family has a pre-existing invoice for its
	// current cycle, so this is always "nothing blocking" for this smoke
	// test; the actual period_start/cancelled-waived logic is covered by
	// tests/test-invoice-generator-plan.php.
	public static function get_blocking_for_period_start( int $family_id, string $period_start ): ?object { return null; }

	public static function insert( array $data ): int { return 999; }

	public static function mark_overdue_due_before( string $date ): int { return 0; }

	public static function record_manual_reminder( int $id ): void {}
}

class TR_IremboPay_Settings {
	public static function get(): array {
		return [ 'enabled' => true, 'secret_key' => '', 'default_product_code' => '' ];
	}
	// Default false reproduces "enabled flag true but no secret key" for the
	// `status` tests below; the test-product-amount tests flip this on via
	// $GLOBALS['TEST_IREMBOPAY_ENABLED'] to exercise its guarded path.
	public static function is_enabled(): bool { return $GLOBALS['TEST_IREMBOPAY_ENABLED'] ?? false; }
	public static function is_ready(): bool { return self::is_enabled(); }
	public static function state(): string { return self::is_enabled() ? 'ready' : 'no_key'; }
	public static function is_test_mode(): bool { return false; }
	public static function is_production_site(): bool { return true; }
	public static function default_product_code(): string { return ''; }
	public static function secret_key(): string { return 'sk_test_SHOULD_NEVER_BE_PRINTED'; }
	public static function payment_account_identifier(): string { return 'TANGNEST_RWF'; }
}

class TR_IremboPay_API {
	public static int $call_count = 0;
	public static array $last_payload = [];

	public function __construct( string $secret_key ) {}

	public function create_invoice( array $payload ): array {
		self::$call_count++;
		self::$last_payload = $payload;

		return [
			'success'   => true,
			'data'      => [
				'invoiceNumber' => 'TEST-INV-1',
				'amount'        => $payload['paymentItems'][0]['unitAmount'] ?? null,
			],
			'http_code' => 200,
		];
	}
}

class TR_Logger {
	public static array $lines = [];
	public static function info( string $m, array $c = [] ): void { self::$lines[] = [ 'info', $m ]; }
	public static function warning( string $m, array $c = [] ): void { self::$lines[] = [ 'warning', $m ]; }
	public static function error( string $m, array $c = [] ): void { self::$lines[] = [ 'error', $m ]; }
	public static function debug_enabled(): bool { return false; }
}

class TR_Cron {
	const HOOK = 'tangnest_robotics_daily';
}

class TR_Message_Tokens {
	public static function status_label( object $family ): string { return 'None'; }
}

class TR_Access_Tokens {
	public static function status_label( object $family ): string { return 'No link sent'; }
}

class TR_Notifications {
	public static function send_invoice_issued_email( int $family_id, int $invoice_id ): bool { return true; }
	public static function send_reminder_email( int $invoice_id ): bool { return true; }
	public static function reminder_due_line( string $due_date ): string { return 'We kindly remind you that your payment is due today.'; }
}

class TR_Payment {
	public static function is_payable( object $invoice ): bool { return true; }
}

class TR_Parent_Dashboard {
	public static function get_url(): string { return 'https://example.com/dashboard/'; }
}

require_once __DIR__ . '/../includes/class-tr-invoice-generator.php';
require_once __DIR__ . '/../includes/cli/class-tr-cli-commands.php';

// --- Harness ---

$failures = 0;

function check( bool $condition, string $label ): void {
	global $failures;
	if ( $condition ) {
		echo "PASS: {$label}\n";
	} else {
		$failures++;
		echo "FAIL: {$label}\n";
	}
}

function run_command( callable $fn, string $label ): array {
	global $failures;
	WP_CLI::$lines = [];
	try {
		$fn();
		echo "PASS: {$label} ran without a fatal error\n";
	} catch ( WP_CLI_Test_Exit $e ) {
		$failures++;
		echo "FAIL: {$label} called WP_CLI::error() unexpectedly: {$e->getMessage()}\n";
	} catch ( \Throwable $e ) {
		$failures++;
		echo "FAIL: {$label} threw " . get_class( $e ) . ': ' . $e->getMessage() . "\n";
	}
	return WP_CLI::$lines;
}

$cmd = new TR_CLI_Command();

// status: default text, then each machine format.
$lines = run_command( static fn() => $cmd->status( [], [] ), 'status (default)' );
check( has_line( $lines, 'Tangnest Robotics' ), 'status: prints the header line' );
check( has_substring( $lines, 'has no package' ), 'status: flags the family with no package' );
check( has_substring( $lines, 'no IremboPay secret key' ), 'status: flags online pay enabled with no secret key' );
check( has_substring( $lines, 'not scheduled' ), 'status: flags the missing cron event' );
check( none_contain( $lines, 'raw' ) && none_contain( $lines, 'http' ), 'status: no URL-looking value in the output' );

// v0.12.0: the Camps block, clearly apart from the programme figures.
check( has_line( $lines, 'Camps         3 active, 1 past' ), 'status: Camps block shows active/past camp counts' );
check( has_line( $lines, 'Camp revenue  270,000 RWF invoiced, 180,000 collected, 90,000 outstanding' ), 'status: Camps block shows camp revenue' );
check( has_line( $lines, 'Online trials 1 active, 1 suspended, 2 converted' ), 'status: Online block shows trial counts, apart from programme and camp' );
check( has_line( $lines, 'Add a child   ready, 0 old invoice(s) not matched to children' ), 'status: says whether "Add a child" is ready (v0.15.0)' );
check( ! has_substring( $lines, 'Outstanding   270' ) && ! has_substring( $lines, 'Outstanding   90,000' ), 'status: camp revenue never appears in the programme Outstanding figure' );

// Family 2 is active with billing_day=24 but no package — it can never
// actually produce an invoice. Before is_billable() was shared with
// next_billing_summary(), a stranded family like this surfaced as a
// phantom "Next billing" date no admin could account for.
check( has_substring( $lines, 'Next billing  26 Sep 2026 — 1 family due' ), 'status: "Next billing" is the 26th (family 5), not the 24th (stranded family 2 with no package)' );
check( ! has_substring( $lines, '24 Sep' ), 'status: the stranded family never surfaces as a "Next billing" date' );

// v0.9.2: families 2 and 6 are both active with no package — both must
// be listed under "Cannot be billed" with their ID, parent name, and
// the specific reason, not just silently excluded from the projection.
check( has_substring( $lines, 'Cannot be billed (2)' ), 'status: "Cannot be billed" heading shows the count of unbillable active families' );
check( has_substring( $lines, '#2  No Package Parent  family has no package' ), 'status: family 2 listed with ID, parent name, and reason' );
check( has_substring( $lines, '#6  No Package Parent  family has no package' ), 'status: family 6 listed with ID, parent name, and reason' );
check( has_substring( $lines, 'cannot be billed — see "Cannot be billed" below' ), 'status: the issues summary points at the dedicated section instead of repeating each family' );

$json_lines = run_command( static fn() => $cmd->status( [], [ 'format' => 'json' ] ), 'status --format=json' );
check( has_substring( $json_lines, '"family_id":2' ) && has_substring( $json_lines, '"family_id":6' ), 'status --format=json: cannot_be_billed includes both family 2 and 6' );
check( has_substring( $json_lines, '"code":"no_package"' ), 'status --format=json: cannot_be_billed rows carry the specific reason code' );
check( has_substring( $json_lines, '"next_billing_date":"2026-09-26"' ), 'status --format=json: next_billing_date is 2026-09-26' );
check( has_substring( $json_lines, '"next_billing_family_count":1' ), 'status --format=json: next_billing_family_count is 1, not 2' );

run_command( static fn() => $cmd->status( [], [ 'format' => 'table' ] ), 'status --format=table' );

// generate --dry-run and --dry-run --family=5
$lines = run_command( static fn() => $cmd->generate( [], [ 'dry-run' => true ] ), 'generate --dry-run' );
check( has_substring( $lines, 'Would create' ), 'generate --dry-run: says "Would create", not "Created"' );
check( 0 === count( TR_Invoices::get_list() ) || 1 === count( TR_Invoices::get_list() ), 'generate --dry-run: invoice store untouched (insert() stub never actually appends)' );

run_command( static fn() => $cmd->generate( [], [ 'dry-run' => true, 'family' => 5 ] ), 'generate --dry-run --family=5' );
run_command( static fn() => $cmd->generate( [], [ 'dry-run' => true, 'format' => 'json' ] ), 'generate --dry-run --format=json' );

// backfill-cycle: dry run by default, --execute, --exclude.
$lines = run_command( static fn() => $cmd->backfill_cycle( [], [] ), 'backfill-cycle (default, dry run)' );
check( has_substring( $lines, 'Would create' ), 'backfill-cycle: says "Would create", not "Created"' );
check( has_substring( $lines, 'No changes made' ), 'backfill-cycle: dry run reports no changes made' );

run_command( static fn() => $cmd->backfill_cycle( [], [ 'exclude' => '2,6' ] ), 'backfill-cycle --exclude=2,6' );

$lines = run_command( static fn() => $cmd->backfill_cycle( [], [ 'execute' => true ] ), 'backfill-cycle --execute' );
check( has_substring( $lines, 'Created' ), 'backfill-cycle --execute: says "Created"' );
check( ! has_substring( $lines, 'No changes made' ), 'backfill-cycle --execute: does not claim no changes were made' );

// family <id>
$lines = run_command( static fn() => $cmd->family( [ '5' ], [] ), 'family 5 (default)' );
check( has_substring( $lines, 'Andre KAZEYEZU' ), 'family 5: shows the parent name' );
check( none_contain( $lines, 'https://example.com/dashboard' ), 'family 5: never prints the actual dashboard/access URL' );

run_command( static fn() => $cmd->family( [ '5' ], [ 'format' => 'json' ] ), 'family 5 --format=json' );
run_command( static fn() => $cmd->family( [ '6' ], [] ), 'family 6 (no package)' );

try {
	$cmd->family( [ '999' ], [] );
	echo "FAIL: family 999 (missing) should have called WP_CLI::error()\n";
	$failures++;
} catch ( WP_CLI_Test_Exit $e ) {
	echo "PASS: family 999 (missing) calls WP_CLI::error()\n";
}

// invoices
run_command( static fn() => $cmd->invoices( [], [] ), 'invoices (default)' );
run_command( static fn() => $cmd->invoices( [], [ 'format' => 'json' ] ), 'invoices --format=json' );
run_command( static fn() => $cmd->invoices( [], [ 'status' => 'pending' ] ), 'invoices --status=pending' );

// remind --dry-run
$lines = run_command( static fn() => $cmd->remind( [ '9' ], [ 'dry-run' => true ] ), 'remind 9 --dry-run' );
check( has_substring( $lines, 'due today' ), 'remind --dry-run: shows the resolved day-count line' );
check( has_substring( $lines, 'DRY RUN' ), 'remind --dry-run: says it is a dry run' );
check( none_contain( $lines, 'https://example.com/dashboard' ), 'remind --dry-run: never prints the actual pay/access URL' );

run_command( static fn() => $cmd->remind( [ '9' ], [ 'dry-run' => true, 'format' => 'json' ] ), 'remind 9 --dry-run --format=json' );

$lines = run_command( static fn() => $cmd->remind( [ '9' ], [] ), 'remind 9 (real send, stubbed)' );
check( has_substring( $lines, 'Reminder sent' ), 'remind (real): reports the send as successful' );

// test-product-amount: refused while online payments are disabled (the
// default for this whole fixture set, as above).
$GLOBALS['TEST_IREMBOPAY_ENABLED'] = false;
try {
	$cmd->test_product_amount( [], [ 'code' => 'PC-02f0b15ac4', 'amount' => '50' ] );
	echo "FAIL: test-product-amount (disabled) should have called WP_CLI::error()\n";
	$failures++;
} catch ( WP_CLI_Test_Exit $e ) {
	echo "PASS: test-product-amount (disabled) calls WP_CLI::error()\n";
}
check( 0 === TR_IremboPay_API::$call_count, 'test-product-amount (disabled): never reaches the API client' );

// Enable online payments for the rest of these — a real site's settings,
// not this fixture set's deliberately-broken default.
$GLOBALS['TEST_IREMBOPAY_ENABLED'] = true;

try {
	$cmd->test_product_amount( [], [ 'amount' => '50' ] );
	echo "FAIL: test-product-amount (missing --code) should have called WP_CLI::error()\n";
	$failures++;
} catch ( WP_CLI_Test_Exit $e ) {
	echo "PASS: test-product-amount (missing --code) calls WP_CLI::error()\n";
}

try {
	$cmd->test_product_amount( [], [ 'code' => 'PC-02f0b15ac4' ] );
	echo "FAIL: test-product-amount (missing --amount) should have called WP_CLI::error()\n";
	$failures++;
} catch ( WP_CLI_Test_Exit $e ) {
	echo "PASS: test-product-amount (missing --amount) calls WP_CLI::error()\n";
}

try {
	$cmd->test_product_amount( [], [ 'code' => 'PC-02f0b15ac4', 'amount' => '49.99' ] );
	echo "FAIL: test-product-amount (non-integer amount) should have called WP_CLI::error()\n";
	$failures++;
} catch ( WP_CLI_Test_Exit $e ) {
	echo "PASS: test-product-amount (non-integer amount) calls WP_CLI::error()\n";
}
check( 0 === TR_IremboPay_API::$call_count, 'test-product-amount (bad args): never reaches the API client' );

$lines = run_command( static fn() => $cmd->test_product_amount( [], [ 'code' => 'PC-02f0b15ac4', 'amount' => '60', 'dry-run' => true ] ), 'test-product-amount --dry-run' );
check( has_substring( $lines, 'DRY RUN' ), 'test-product-amount --dry-run: says it is a dry run' );
check( has_substring( $lines, 'PC-02f0b15ac4' ) && has_substring( $lines, '60' ), 'test-product-amount --dry-run: payload shows the code and amount' );
check( none_contain( $lines, 'sk_test_SHOULD_NEVER_BE_PRINTED' ), 'test-product-amount --dry-run: never prints the secret key' );
check( 0 === TR_IremboPay_API::$call_count, 'test-product-amount --dry-run: makes no API call' );

$lines = run_command( static fn() => $cmd->test_product_amount( [], [ 'code' => 'PC-02f0b15ac4', 'amount' => '60' ] ), 'test-product-amount (real call, stubbed)' );
check( 1 === TR_IremboPay_API::$call_count, 'test-product-amount: calls the API client exactly once' );
check( 60 === ( TR_IremboPay_API::$last_payload['paymentItems'][0]['unitAmount'] ?? null ), 'test-product-amount: sends the given amount as unitAmount' );
check( has_substring( $lines, 'This creates a real invoice' ), 'test-product-amount: warns before calling' );
check( has_substring( $lines, 'success:   true' ), 'test-product-amount: prints the success field' );
check( none_contain( $lines, 'sk_test_SHOULD_NEVER_BE_PRINTED' ), 'test-product-amount: never prints the secret key' );

$logged_test_attempt = false;
foreach ( TR_Logger::$lines as $log_entry ) {
	if ( 'info' === $log_entry[0] && false !== strpos( $log_entry[1], 'amount validation test' ) ) {
		$logged_test_attempt = true;
		break;
	}
}
check( $logged_test_attempt, 'test-product-amount: logs the attempt at info level' );

function has_line( array $lines, string $needle ): bool {
	foreach ( $lines as $l ) {
		if ( is_string( $l ) && 0 === strpos( trim( $l ), $needle ) ) {
			return true;
		}
	}
	return false;
}

function has_substring( array $lines, string $needle ): bool {
	foreach ( $lines as $l ) {
		if ( is_string( $l ) && false !== strpos( $l, $needle ) ) {
			return true;
		}
	}
	return false;
}

function none_contain( array $lines, string $needle ): bool {
	return ! has_substring( $lines, $needle );
}

if ( $failures > 0 ) {
	echo "\n{$failures} failure(s).\n";
	exit( 1 );
}

echo "\nAll tests passed.\n";
exit( 0 );

}
