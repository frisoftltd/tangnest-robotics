<?php
/**
 * Standalone test for v0.20.0: the staff screens in the look of the design. The
 * tiles and when they are counted again, the look of WordPress's menu, the monthly summary, and every
 * action of the Families and Students lists. Run directly with
 * `php tests/test-admin-screens.php`, no WordPress bootstrap. Exits non-zero on
 * any failure. The made-up site is in online-site.php.
 */

set_error_handler( static function ( $no, $msg, $file, $line ) { $GLOBALS['PHP_NOTICES'][] = "$msg at " . basename( $file ) . ":$line"; return true; } );
require __DIR__ . '/online-site.php';

// What WordPress has only on staff screens.
class WP_List_Table {
	public $items = []; protected $_args = []; protected $_pagination_args = []; protected $_column_headers = []; public $page = 1;
	public function __construct( $a = [] ) { $this->_args = $a; }
	public function get_pagenum() { return $this->page; }
	public function set_pagination_args( $a ) { $this->_pagination_args = $a; }
}
function wp_date( $f, $t = null ) { return gmdate( $f, $t ?? time() ); }
function number_format_i18n( $n ) { return number_format( $n ); }
function wp_roles() { return (object) [ 'role_names' => [ 'administrator' => 'Administrator' ] ]; }
function translate_user_role( $r ) { return $r; }
function get_avatar( $id, $s ) { return '<img alt="" src="avatar">'; }
function wp_get_referer() { return false; }
function wp_removable_query_args() { return [ 'updated' ]; }
function remove_query_arg( $k, $u = '' ) { return 'admin.php?page=x&status=active'; }
function esc_url_raw( $u ) { return $u; }
function paginate_links( $a ) { $GLOBALS['LINKS'] = $a; return '[pages]'; }
function update_meta_cache( $t, $ids ) { return []; }
function wp_trim_words( $t, $n ) { return implode( ' ', array_slice( explode( ' ', $t ), 0, $n ) ); }
function submit_button( ...$a ) { echo '<input type="submit">'; }
function tiles( string $method ): array { return array_diff_key( TR_Admin_Stats::$method(), [ 'at' => 1 ] ); }

foreach ( [ 'admin-stats', 'admin-shell', 'admin-look', 'admin-table', 'csv', 'analytics-page', 'families-table', 'students-table', 'admin-menu', 'invoice-actions', 'invoices-table', 'online-page', 'online-table', 'camps-page', 'camps-table', 'packages-table', 'packages-page', 'settings-page' ] as $f ) { require_once ROOT . "includes/admin/class-tr-$f.php"; }
$GLOBALS['CAPS'] = [ 'manage_options', 'list_users' ];

/** Answers the statements of the tiles; counts them. */
class Tile_DB {
	public $posts = 'wp_posts'; public $prefix = 'wp_'; public $users = 'wp_users'; public $usermeta = 'wp_usermeta'; public array $asked = []; public array $answers = [];
	public function prepare( $q, ...$a ) { $a = is_array( $a[0] ?? null ) ? $a[0] : $a; return vsprintf( str_replace( '%s', "'%s'", $q ), $a ); }
	public function get_results( $q ) { $this->asked[] = $q; foreach ( $this->answers as $part => $rows ) { if ( false !== strpos( $q, $part ) ) { return array_map( static fn( $r ) => (object) $r, $rows ); } } return []; }
	public function get_var( $q ) { $this->asked[] = $q; return 0; }
}

// ---------------------------------------------------------------- the tiles
$db = $GLOBALS['wpdb'] = new Tile_DB();
$db->answers = [
	'FROM wp_tr_invoices'       => [ [ 'status' => 'paid', 'n' => 3, 'total' => 180000 ], [ 'status' => 'pending', 'n' => 1, 'total' => 47500 ], [ 'status' => 'overdue', 'n' => 2, 'total' => 132500 ], [ 'status' => 'waived', 'n' => 1, 'total' => 47500 ], [ 'status' => 'cancelled', 'n' => 4, 'total' => 1 ] ],
	'FROM wp_tr_families WHERE' => [ [ 'status' => 'active', 'n' => 36 ], [ 'status' => 'inactive', 'n' => 6 ] ],
	'p.name'                    => [ [ 'name' => 'Package A', 'children' => 5, 'families' => 3 ], [ 'name' => 'Package B', 'children' => 4, 'families' => 4 ] ],
	'FROM wp_tr_students GROUP' => [ [ 'status' => 'active', 'n' => 23 ], [ 'status' => 'withdrawn', 'n' => 1 ] ],
];
TR_Admin_Stats::forget();
$t = tiles( 'families' );
check( [ 'active' => 36, 'inactive' => 6 ] === $t['status'] && 3 === $t['unpaid'], 'families by status, and the unpaid invoices' );
check( 180000.0 === (float) $t['collected'] && 180000.0 === (float) $t['outstanding'] && TR_Invoices::totals_from_status_map( [ 'paid' => 180000.0, 'pending' => 47500.0, 'overdue' => 132500.0, 'waived' => 47500.0, 'cancelled' => 1.0 ] )['invoiced'] === $t['invoiced'], 'the money: the rule of the Invoices screen' );
check( false !== strpos( implode( $db->asked ), "period = '2026-12'" ) && 2 === substr_count( implode( $db->asked ), "family_type = 'programme'" ), 'this month, by invoice month; programme families only' );
$n = count( $db->asked ); tiles( 'families' ); tiles( 'families' );
check( count( $db->asked ) === $n, 'kept: the second look asks the database nothing' );
$t = tiles( 'students' ); check( 24 === array_sum( $t['status'] ) && [ 'Package A', 5, 3 ] === array_values( $t['packages'][0] ) && 2 === count( $t['packages'] ), 'students by status and the two largest packages' );
$t = tiles( 'progress' ); check( null === $t['percent'] && 0 === $t['children'], 'no child with a Tutor course: no percentage, no error' );

$db->answers = [ 'GROUP BY status' => [ [ 'status' => 'paid', 'n' => 2, 'total' => 100000 ], [ 'status' => 'pending', 'n' => 1, 'total' => 47500 ], [ 'status' => 'overdue', 'n' => 1, 'total' => 2500 ], [ 'status' => 'cancelled', 'n' => 3, 'total' => 9 ] ] ] + $db->answers; $db->asked = [];
$t = tiles( 'online' ); check( [ 2, 2, 150000.0, 100000.0, 50000.0 ] === [ $t['paid'], $t['unpaid'], $t['invoiced'], $t['collected'], $t['outstanding'] ] && false !== strpos( implode( $db->asked ), "family_type = 'online'" ) && false === strpos( implode( $db->asked ), 'period' ), 'Online: all online invoices, every month' ); array_shift( $db->answers );
$camp = static fn( $id, $p, $now, $kids ) => [ 'id' => $id, 'package_id' => $p, 'is_current' => $now, 'children' => $kids ]; $bill = static fn( $id, $f, $s, $a ) => [ 'id' => $id, 'family_id' => $f, 'status' => $s, 'amount' => $a ];
$db->answers = [ 'is_current' => [ $camp( 1, 7, 1, 2 ), $camp( 2, 7, 1, 1 ), $camp( 3, 8, 1, 1 ), $camp( 4, 8, 0, 3 ), $camp( 5, 9, null, 1 ) ], 'family_id IN' => [ $bill( 1, 1, 'cancelled', 5 ), $bill( 2, 1, 'paid', 1000 ), $bill( 3, 2, 'pending', 3000 ), $bill( 4, 4, 'paid', 700 ), $bill( 5, 3, 'waived', 900 ) ] ] + $db->answers;
$t = TR_Admin_Stats::camps( 'current' ); check( [ 2, 3, 4, 4000.0, 1000.0, 3000.0, 25.0, 1 ] === [ $t['camps'], $t['families'], $t['children'], $t['invoiced'], $t['collected'], $t['outstanding'], $t['collection_rate'], $t['unpaid'] ], 'Camps: the current ones; a cancelled invoice does not hide the live one' );
$t = TR_Admin_Stats::camps( 'past' ); check( [ 2, 2, 700.0 ] === [ $t['camps'], $t['families'], $t['invoiced'] ], 'past camps, also one without an end date' ); $t = TR_Admin_Stats::camps( 'current', 7 ); check( [ 1, 2, 3 ] === [ $t['camps'], $t['families'], $t['children'] ], 'one camp' ); check( 0 === TR_Admin_Stats::camps( 'current', 99 )['families'], 'an unknown camp: nothing' );
TR_Admin_Stats::watch( "UPDATE wp_tr_invoices SET status = 'paid'" ); TR_Admin_Stats::forget_if_changed(); check( false === get_transient( TR_Admin_Stats::PREFIX . 'online' ) && false === get_transient( TR_Admin_Stats::PREFIX . 'camps' ), 'a payment: the numbers of Online and Camps are forgotten too' ); $db->answers = array_slice( $db->answers, 2, null, true );

$old = TR_Admin_Stats::families(); $old['at'] = time() - 299; set_transient( TR_Admin_Stats::PREFIX . 'families', $old, 300 ); $n = count( $db->asked ); TR_Admin_Stats::families(); $young = count( $db->asked ) === $n;
$old['at'] = time() - 301; set_transient( TR_Admin_Stats::PREFIX . 'families', $old, 300 ); $again = TR_Admin_Stats::families(); check( $young && count( $db->asked ) > $n && time() - $again['at'] < 5, 'older than five minutes: counted again' );

// ------------------------------------------------- forgotten at once by a write
/** Is the number counted again after this statement? */
function clears( string $sql ): bool {
	TR_Admin_Stats::families(); $same = TR_Admin_Stats::watch( $sql ) === $sql; TR_Admin_Stats::forget_if_changed();
	return $same && false === get_transient( TR_Admin_Stats::PREFIX . 'families' );
}
foreach ( [
	'a family is created'              => 'INSERT INTO `wp_tr_families` (`status`) VALUES (1)',
	'a family is edited'               => "UPDATE wp_tr_families SET status = 'inactive' WHERE id = 3",
	'a family is deleted'              => 'DELETE FROM wp_tr_families WHERE id = 3',
	'a student is created'             => "\n\t\tINSERT INTO wp_tr_students (first_name) VALUES ('x')",
	'a student is deactivated'         => "UPDATE `wp_tr_students` SET `status` = 'withdrawn' WHERE `id` = 1",
	'an invoice is created'            => 'INSERT IGNORE INTO wp_tr_invoices (amount) VALUES (1)',
	'an invoice is paid'               => "UPDATE wp_tr_invoices SET status = 'paid' WHERE id = 1",
	'an invoice is waived'             => "update wp_tr_invoices set status = 'waived' where id = 1",
	'an invoice is cancelled'          => "UPDATE wp_tr_invoices SET status = 'cancelled' WHERE id = 1",
	'an invoice is deleted'            => 'DELETE FROM `wp_tr_invoices` WHERE `id` = 1',
	'a package is renamed'             => "UPDATE wp_tr_programs SET name = 'y' WHERE id = 1",
	'a family that has a token'        => "UPDATE wp_tr_families SET status = 'active', access_token_hash = 'x' WHERE id = 1",
] as $what => $sql ) { check( clears( $sql ), "counted again: $what" ); }
foreach ( [
	'a look at the list'               => 'SELECT * FROM wp_tr_families',
	'a parent opens an access link'    => "UPDATE wp_tr_families SET access_token_use_count = 2 WHERE id = 1",
	'a parent opens a message link'    => "UPDATE wp_tr_families SET message_token_last_used = 'x' WHERE id = 1",
	'another table'                    => 'INSERT INTO wp_tr_family_events (family_id) VALUES (1)',
	'a table with a longer name'       => 'INSERT INTO wp_tr_families_old (id) VALUES (1)',
	'an option'                        => "UPDATE wp_options SET option_value = 'x'",
] as $what => $sql ) { check( ! clears( $sql ), "kept: $what" ); }
TR_Admin_Stats::families(); TR_Admin_Stats::watch( "UPDATE wp_tr_invoices SET status = 'paid'" ); $n = count( $db->asked ); TR_Admin_Stats::families();
check( count( $db->asked ) > $n, 'the same request already sees the new number' );
set_transient( TR_Admin_Stats::PREFIX . 'families', [ 'at' => 1 ], 9 ); TR_Admin_Stats::families(); check( [ 'at' => 1 ] === get_transient( TR_Admin_Stats::PREFIX . 'families' ), 'and keeps nothing before the end of the request (the write can still be undone)' ); TR_Admin_Stats::forget();

// --------------------------------------------------------- the shell and menu
site(); $GLOBALS['ME'] = $staff = wp_insert_user( [ 'user_login' => 'staff', 'user_email' => 'staff@example.test', 'user_pass' => 'x', 'display_name' => 'Staff <b>' ] ); get_userdata( $staff )->roles = [ 'administrator' ]; $GLOBALS['wpdb'] = $db;
function screen( array $more = [] ): string {
	ob_start(); TR_Admin_Shell::open( $more + [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'title' => 'Families <x>', 'search' => 'Search here', 'tiles' => [ [ 'blue', 'families', 'Total <i>', '42', 'Active: 36', 14 * 3600 + 5 * 60 ] ] ] ); TR_Admin_Shell::close(); return ob_get_clean();
}
$h = screen(); check( false === strpos( $h, 'tr-admin__bell' ), 'nothing waits: no bell' ); $GLOBALS['HELD'] = [ 'Held <b>' ]; $x = screen(); check( 1 === preg_match( '#<details class="tr-admin__drop tr-admin__bell".*<b>1</b></summary>#s', $x ) && false !== strpos( $x, 'Held &lt;b&gt;' ), 'a held payment: the bell, without JavaScript' ); $GLOBALS['HELD'] = [];
check( substr_count( $h, '<div' ) === substr_count( $h, '</div>' ) && false === strpos( $h, '<x>' ) && false === strpos( $h, 'Total <i>' ) && false === strpos( $h, 'Staff <b>' ), 'closed and escaped' );
check( false !== strpos( $h, 'updated 14:05' ), 'every tile says when it was counted' );
check( TR_Admin_Shell::has_screen( 'toplevel_page_tangnest-robotics-families' ) && TR_Admin_Shell::has_screen( 'robotics_page_tangnest-robotics-online' ) && ! TR_Admin_Shell::has_screen( 'tools_page_tangnest-robotics-other' ) && ! TR_Admin_Shell::has_screen( 'dashboard' ), 'which screens stand in the shell' );
check( false !== strpos( $h, 'form="' . TR_Admin_Shell::FORM . '"' ) && false === strpos( screen( [ 'search' => '' ] ), 'type="search"' ), 'the search box belongs to the list; a form has none' );

// ------------------------------------------ WordPress's menu in our look (v0.21.1)
check( false === strpos( $h, '<nav' . ' class="tr-admin__menu' ) && false === strpos( $h, 'is-here' ) && false === strpos( $h, 'tr-admin-open' ) && false === strpos( $h, 'name="collapsed"' ), 'one menu: the screens have none of their own' );
function get_current_screen() { return isset( $GLOBALS['SCREEN'] ) ? (object) [ 'id' => $GLOBALS['SCREEN'] ] : null; }
class Bar { public array $nodes = []; public function add_node( $n ) { $this->nodes[] = $n; } }
function look( string $screen ): array { $GLOBALS['SCREEN'] = $screen; $bar = new Bar(); TR_Admin_Look::crumbs( $bar ); ob_start(); TR_Admin_Look::logo(); return [ TR_Admin_Look::body_class( 'x' ), ob_get_clean(), $bar->nodes ]; }
$GLOBALS['ADMIN'] = true; $ours = 'robotics_page_tangnest-robotics-invoices';
[ $class, $logo, $bar ] = look( 'edit-post' ); check( false !== strpos( $class, ' tr-navy ' ) && 1 === substr_count( $logo, '<li' ) && false !== strpos( $logo, 'STEM ACADEMY' ) && false === strpos( $logo, '<script' ) && [] === $bar, 'on by default, also on Posts: the look and the logo; the way to the screen only on ours' );
[ , , $bar ] = look( $ours ); check( 1 === count( $bar ) && 'Admin PortalRoboticsInvoices' === strip_tags( $bar[0]['title'] ) && false !== strpos( $bar[0]['title'], '<span aria-current="page">Invoices</span>' ), 'Admin Portal > Robotics > Invoices in the bar' );
$_GET['action'] = 'edit'; [ , , $bar ] = look( 'toplevel_page_tangnest-robotics-families' ); unset( $_GET['action'] ); check( 3 === substr_count( $bar[0]['title'], '<a ' ), 'on a form the list is a link' );
$GLOBALS['CAPS'] = [ 'edit_posts', 'edit_others_posts' ]; check( [ 'x', '', [] ] === look( $ours ) && ! TR_Admin_Look::applies(), 'an editor or an instructor: WordPress unchanged' ); $GLOBALS['CAPS'] = [ 'manage_options', 'list_users' ];
$GLOBALS['ADMIN'] = false; check( [ 'x', '', [] ] === look( $ours ), 'nothing on the website itself' ); $GLOBALS['ADMIN'] = true;
$look = static function ( array $post ): string { $m = new ReflectionMethod( 'TR_Settings_Page', 'handle_look_save' ); $m->setAccessible( true ); $_POST = $post; try { $m->invoke( null ); return 'no answer'; } catch ( DieCalled $e ) { return $e->getMessage(); } finally { $_POST = []; } };
$look( [ 'tr_look_nonce' => 'bad', 'navy_menu' => '0' ] ); check( TR_Admin_Look::is_on(), 'the switch: not without the key of the form' );
$GLOBALS['CAPS'] = []; $look( [ 'tr_look_nonce' => 'good', 'navy_menu' => '0' ] ); check( TR_Admin_Look::is_on(), 'nor without permission' ); $GLOBALS['CAPS'] = [ 'manage_options', 'list_users' ];
$look( [ 'tr_look_nonce' => 'good', 'navy_menu' => '0' ] ); check( ! TR_Admin_Look::is_on() && [ 'x', '', [] ] === look( $ours ), 'switched off: WordPress unchanged' );
$look( [ 'tr_look_nonce' => 'good', 'navy_menu' => '1' ] ); check( TR_Admin_Look::is_on(), 'and on again' );
check( 1 + count( TR_Admin_Shell::SCREENS ) === substr_count( TR_Admin_Look::icons(), '--tr-i:url(' ) && array_keys( TR_Admin_Shell::SCREENS ) === array_keys( TR_Admin_Shell::names() ), 'an icon for Robotics and for each of its screens' );
$css = preg_replace( '#/\*.*?\*/#s', '', file_get_contents( ROOT . 'assets/css/admin-menu.css' ) ); preg_match_all( '/([^{}@]+)\{[^{}]*\}/', $css, $m ); $all = []; foreach ( $m[1] as $x ) { $all = array_merge( $all, array_map( 'trim', explode( ',', preg_replace( '/\([^()]*\)/', '', $x ) ) ) ); }
check( count( $all ) > 60 && [] === array_filter( $all, static fn( $x ) => 1 !== preg_match( '/^(?:body)?\.tr-navy|^font-face$/', $x ) ), 'every rule of the look begins with .tr-navy: without that class nothing changes' );
$GLOBALS['ADMIN'] = false; unset( $GLOBALS['SCREEN'] );

// ----------------------------------------------------- the rows of Families
/** The links of a cell: key => [ words, address, whole link ]. */
function links( string $html ): array { preg_match_all( '#tr-row-action--(\w+)">(<a [^>]*href="([^"]*)"[^>]*>(.*?)</a>)#s', $html, $m, PREG_SET_ORDER ); $o = []; foreach ( $m as $x ) { $o[ $x[1] ] = [ trim( strip_tags( $x[4] ) ), html_entity_decode( $x[3] ), $x[2] ]; } return $o; }
function family_row( array $over = [], array $invoices = [], array $children = [] ): array {
	$row = (object) ( $over + (array) db()->t['wp_tr_families'][1] + [ 'display_name' => "O'Parent <b>", 'user_email' => 'p@example.test', 'phone' => '+250788000001', 'active_students' => count( $children ) ] ); $row->display_name = $over['display_name'] ?? "O'Parent <b>";
	$t = new TR_Families_Table(); foreach ( [ 'invoices' => $invoices, 'children' => $children ] as $k => $v ) { $p = new ReflectionProperty( $t, $k ); $p->setAccessible( true ); $p->setValue( $t, [ (int) $row->id => array_map( static fn( $x ) => (object) $x, $v ) ] ); }
	$o = []; foreach ( array_keys( $t->get_columns() ) as $c ) { $m = "column_$c"; $o[ $c ] = method_exists( $t, $m ) ? $t->$m( $row ) : $t->column_default( $row, $c ); } return $o;
}
start( 1 ); $GLOBALS['ME'] = $staff = wp_insert_user( [ 'user_login' => 'staff', 'user_email' => 'staff@example.test', 'user_pass' => 'x', 'display_name' => 'Staff' ] );
$late = [ 'id' => 9, 'family_id' => 1, 'status' => 'pending', 'amount' => 47500, 'due_date' => '2020-01-01', 'paid_at' => null ]; $soon = [ 'id' => 10, 'due_date' => '2099-01-01', 'amount' => 1000 ] + $late; $paid = [ 'id' => 8, 'status' => 'paid', 'paid_at' => '2026-11-03 10:00:00' ] + $late;
db()->t['wp_tr_families'][1]->access_token_hash = 'x'; db()->t['wp_tr_families'][1]->access_token_status = 'unused'; db()->t['wp_tr_families'][1]->access_token_expires = '2099-01-01 00:00:00';
$r = family_row( [], [ $late, $soon ], [ [ 'id' => 1, 'first_name' => 'Ana' ], [ 'id' => 2, 'first_name' => 'Ben' ], [ 'id' => 3, 'first_name' => 'Cy' ] ] ); $l = links( implode( $r ) );
$all = [ 'copy_link', 'regenerate_link', 'revoke_link', 'send_link_whatsapp', 'send_link_email', 'resend_welcome', 'edit', 'create_invoice', 'delete' ]; // The list before v0.20.0.
check( [] === array_diff( $all, array_keys( $l ) ), 'every action of the old list is there: ' . implode( ', ', array_diff( $all, array_keys( $l ) ) ) );
check( [ 'send_reminder_email', 'invoices', 'send_reminder_whatsapp' ] === array_values( array_diff( array_keys( $l ), $all ) ), 'new on the row: the two reminders and Invoices' );
foreach ( [ 'delete', 'revoke_link' ] as $k ) { check( false !== strpos( $l[ $k ][2], 'onclick="return confirm(' ), "asks first: $k" ); }
foreach ( array_diff( $all, [ 'edit', 'create_invoice' ] ) as $k ) { check( false !== strpos( $l[ $k ][1], '_wpnonce=' ), "has its key: $k" ); }
check( false !== strpos( $l['send_reminder_email'][1], 'id=9' ) && false !== strpos( $l['send_reminder_email'][1], 'tr_return=families' ) && 'Send Overdue Notice' === $l['send_reminder_email'][0], 'the notice is for the invoice that was due first, and comes back to Families' );
check( false !== strpos( $l['invoices'][1], 'page=tangnest-robotics-invoices&family_id=1' ), 'Invoices of this family' );
$more = substr( $r['actions'], (int) strpos( $r['actions'], '<details' ) );
check( 1 === substr_count( $r['actions'], '<details class="tr-more" name="tr-more"><summary>' ) && [ 'create_invoice', 'resend_welcome', 'send_reminder_whatsapp', 'regenerate_link', 'revoke_link', 'delete' ] === array_keys( links( $more ) ) && false === strpos( $r['actions'], '<button' ), '"More..." is a details element with links: no JavaScript needed, and the keyboard opens it' );
check( false === strpos( implode( $r ), '<b>"' ) && false === strpos( implode( $r ), "O'Parent <b>" ), 'the name is escaped' );
check( false !== strpos( $r['invoice'], 'tr-pill--bad">Overdue' ) && false !== strpos( $r['invoice'], 'Balance: 48,500 RWF' ) && false !== strpos( $r['invoice'], 'Last payment: Never' ), 'overdue, the whole balance' );
check( false !== strpos( $r['parent_name'], 'Ana, Ben &amp; Cy' ) && 3 === substr_count( $r['parent_name'], 'tr-face--small' ) && false !== strpos( $r['link_status'], 'Password: ' ), 'the children with their pictures, and the password line' );
$r = family_row( [], [ $soon, $paid ] ); check( false !== strpos( $r['invoice'], 'tr-pill--wait">Pending' ) && false !== strpos( $r['invoice'], 'Last payment: 2026-11-03' ) && 'Send Reminder' === links( $r['link_status'] )['send_reminder_email'][0], 'pending' );
$r = family_row( [], [ $paid ] ); check( false !== strpos( $r['invoice'], 'tr-pill--good">Paid' ) && ! isset( links( implode( $r ) )['send_reminder_email'], links( implode( $r ) )['send_reminder_whatsapp'] ), 'paid: no reminder' );
$r = family_row( [ 'status' => 'inactive', 'package_id' => null ] ); check( false !== strpos( $r['invoice'], 'No invoice' ) && false !== strpos( $r['package'], 'No package' ) && false !== strpos( $r['package'], '>Inactive<' ), 'no invoice, no package, inactive' );

// ----------------------------------------------------- the rows of Students
function student_row( array $over = [] ): array {
	$row = (object) ( $over + [ 'id' => 5, 'first_name' => 'Ana', 'last_name' => "D'Arc", 'status' => 'active', 'family_id' => 1, 'package_id' => null, 'months_paid' => 0, 'family_status' => 'active', 'family_type' => 'online', 'parent_name' => 'P <b>', 'wp_user_id' => 0 ] );
	$t = new TR_Students_Table(); $o = []; foreach ( array_keys( $t->get_columns() ) as $c ) { $m = "column_$c"; $o[ $c ] = method_exists( $t, $m ) ? $t->$m( $row ) : $t->column_default( $row, $c ); } return $o;
}
$l = links( ( $r = student_row() )['actions'] ); check( [ 'edit', 'deactivate' ] === array_keys( $l ) && false !== strpos( $l['deactivate'][2], 'onclick="return confirm(' ) && false !== strpos( $l['deactivate'][1], '_wpnonce=' ), 'an active student: Edit, and Deactivate that asks first' );
check( false !== strpos( $r['status'], 'tr-pill--good">Active' ) && false === strpos( $r['family'], '<b>' ), 'the status pill; the parent\'s name escaped' );
$l = links( ( $r = student_row( [ 'status' => 'withdrawn' ] ) )['actions'] ); check( [ 'edit', 'reactivate' ] === array_keys( $l ) && false !== strpos( $r['status'], 'tr-pill--off">Withdrawn' ), 'a withdrawn student: Edit and Reactivate' );
check( [ 'edit' ] === array_keys( links( student_row( [ 'status' => 'archived' ] )['actions'] ) ) && false === strpos( student_row( [ 'status' => 'archived' ] )['actions'], '<details' ), 'an archived student: Edit only, as before, without an empty "More..."' );

// ------------------------------------------------------- the rows of Online
function cells( WP_List_Table $t, object $row ): array { $o = []; foreach ( array_keys( $t->get_columns() ) as $c ) { $o[ $c ] = $t->{"column_$c"}( $row ); } return $o; }
function online_row( array $invoices, array $over = [] ): array { return cells( new TR_Online_Table(), (object) ( $over + [ 'invoices' => array_map( static fn( $x ) => (object) $x, $invoices ), 'display_name' => "O'Parent <b>", 'user_email' => 'p@example.test', 'active_students' => 1, 'package_name' => 'Course <i>' ] + (array) db()->t['wp_tr_families'][1] ) ); }
$always = [ 'copy_link', 'regenerate_link', 'revoke_link', 'send_link_whatsapp', 'send_link_email', 'resend_welcome', 'edit', 'delete' ];
$r = online_row( [ $late ] ); $l = links( implode( $r ) );
check( [] === array_diff( array_merge( $always, [ 'record_payment', 'waive_9', 'send_reminder_email', 'send_reminder_whatsapp_9' ] ), array_keys( $l ) ), 'Online, unpaid: every action of the old list' );
check( false !== strpos( $r['invoice'], 'tr-pill--bad">Overdue' ) && 'Send Overdue Notice' === $l['send_reminder_email'][0] && [ 'edit', 'record_payment' ] === array_keys( links( substr( $r['actions'], 0, strpos( $r['actions'], '<details' ) ) ) ), 'Overdue; Edit and Record payment stand in the row' );
foreach ( [ 'delete', 'revoke_link', 'regenerate_link' ] as $k ) { check( false !== strpos( $l[ $k ][2], 'onclick="return confirm(' ), "Online asks first: $k" ); }
foreach ( array_diff( array_keys( $l ), [ 'edit', 'record_payment', 'waive_9' ] ) as $k ) { check( false !== strpos( $l[ $k ][1], '_wpnonce=' ), "Online has its key: $k" ); }
check( false === strpos( implode( $r ), "O'Parent <b>" ) && false === strpos( implode( $r ), '<i>' ), 'Online: names and courses are escaped' );
$r = online_row( [ $paid, $late, $soon ] ); $l = links( implode( $r ) );
check( 'Record Payment #9' === $l['record_payment'][0] && false !== strpos( $l['record_payment'][2], 'title="Record payment #9"' ) && 'Record payment #10' === $l['record_payment_10'][0] && isset( $l['waive_9'], $l['waive_10'], $l['send_reminder_email_10'], $l['send_reminder_whatsapp_9'], $l['send_reminder_whatsapp_10'] ), 'several invoices: each has its actions, with its number' );
check( 3 === substr_count( $r['invoice'], 'tr-part' ) && false !== strpos( $r['invoice'], '#10 · 1,000 RWF' ) && 3 === substr_count( $r['enrollment'], 'tr-part' ), 'several invoices: each with its own state' );
check( isset( links( $r['actions'] )['rerun'] ) || isset( links( $r['actions'] )['rerun_8'] ), 'a paid invoice: Re-run enrollment' );
$l = links( implode( online_row( [ $paid ] ) ) ); check( [] === preg_grep( '/reminder|waive|record/', array_keys( $l ) ), 'paid: no reminder, no payment to record' );
check( '—' === substr( online_row( [] )['invoice'], 0, 3 ), 'no invoice: a dash' );

// -------------------------------------------------------- the rows of Camps
function camp_row( ?array $invoice ): array { return cells( new TR_Camps_Table(), (object) ( [ 'invoice' => $invoice ? (object) $invoice : null, 'display_name' => "O'Parent <b>", 'user_email' => 'p@example.test', 'phone' => '+250788000001', 'active_students' => 2, 'camp_name' => 'Camp <i>' ] + (array) db()->t['wp_tr_families'][1] ) ); }
$r = camp_row( $late ); $l = links( implode( $r ) );
check( [] === array_diff( [ 'edit', 'record_payment', 'send_reminder_email', 'send_reminder_whatsapp', 'copy_link', 'move', 'delete' ], array_keys( $l ) ) && 7 === count( $l ), 'Camps, unpaid: every action of the old list, and no other' );
check( false !== strpos( $l['delete'][2], 'onclick="return confirm(' ) && false !== strpos( $l['delete'][1], '_wpnonce=' ) && false !== strpos( $l['copy_link'][1], '_wpnonce=' ) && false !== strpos( $l['record_payment'][1], 'tr_return=camps' ), 'Delete asks first and has its key' );
check( false === strpos( implode( $r ), '<i>' ) && false !== strpos( $r['parent_name'], '+250788000001' ) && false !== strpos( $r['camp'], '2 children' ), 'the camp with its children, the phone number; escaped' );
check( [ 'copy_link', 'edit', 'move', 'delete' ] === array_keys( links( implode( camp_row( $paid ) ) ) ) && '—' === camp_row( null )['invoice'], 'Camps, paid: no reminder, no payment to record' );

// ----------------------------------------------------- the rows of Packages
function package_row( array $over = [], array $families = [] ): array {
	$t = new TR_Packages_Table(); $p = new ReflectionProperty( $t, 'families' ); $p->setAccessible( true ); $p->setValue( $t, $families );
	return cells( $t, (object) ( $over + [ 'id' => 4, 'name' => 'Pack <b>', 'course' => 'Course <i>', 'status' => 'active', 'irembopay_product_code' => 'PC-1', 'price_1_child' => '47500.00', 'price_2_children' => '95000.00', 'price_3_children' => '142500.00', 'price_additional_child' => '47500.00', 'show_on_online_form' => 0, 'show_on_registration' => 0, 'tutor_course_id' => null, 'trial_days' => 0, 'duration_months' => 8, 'start_date' => null, 'notes' => 'Note <u>', 'package_type' => 'programme' ] ) );
}
$r = package_row( [], [ 4 => [ 'all' => 3, 'active' => 2 ] ] ); $l = links( implode( $r ) );
check( [ 'edit', 'pricing', 'archive', 'delete' ] === array_keys( $l ) && [ 'archive', 'delete' ] === array_keys( links( substr( $r['actions'], strpos( $r['actions'], '<details' ) ) ) ), 'Packages: Edit and Pricing in the row; Archive and Delete under "More..."' );
check( false !== strpos( $l['delete'][2], 'onclick="return confirm(' ) && false !== strpos( $l['delete'][1], '_wpnonce=' ) && false !== strpos( $l['archive'][1], '_wpnonce=' ) && '#tr-prices' === strrchr( $l['pricing'][1], '#' ), 'Delete asks first; both have their key; Pricing opens at the prices' );
check( 1 !== preg_match( "/<[biu]>/", $r["name"] . $r["course"] ) && '3 families' === $r['families'], 'Packages: escaped; the families' );
check( 2 === substr_count( $r['form'], 'tr-form-state--no' ) && false !== strpos( $r['form'], 'Online: Hidden' ), 'on no form' );
$r = package_row( [ 'show_on_registration' => 1, 'irembopay_product_code' => '' ] ); check( false !== strpos( $r['form'], 'Camp: Ticked, but not showing' ) && false !== strpos( $r['form'], 'tr-warning-flag' ) && false !== strpos( $r['code'], 'No product code' ), 'ticked but held back: it says why' );
$r = package_row( [ 'show_on_registration' => 1 ] ); check( false !== strpos( $r['form'], 'Camp: Visible' ), 'on the camp form' );
$r = package_row( [ 'price_2_children' => null ] ); check( false !== strpos( $r['price'], 'Incomplete pricing' ), 'a missing price is said' );
$r = package_row( [ 'status' => 'inactive' ] ); check( [ 'edit', 'pricing', 'delete' ] === array_keys( links( $r['actions'] ) ) && false !== strpos( $r['status'], 'tr-pill--off">Inactive' ) && '0 families' === $r['families'], 'inactive: no Archive, as before' );

// v0.20.2: a package saved without a type is a programme, without a PHP warning (it was stored empty).
db()->t['wp_tr_programs'] = $keep = db()->t['wp_tr_programs'] ?? []; $n = count( $GLOBALS['PHP_NOTICES'] ?? [] );
$id = TR_Programs::insert( [ 'name' => 'New', 'status' => 'active' ] ); check( $id > 0 && 'programme' === db()->t['wp_tr_programs'][ $id ]->package_type && $n === count( $GLOBALS['PHP_NOTICES'] ?? [] ), 'a new package without a type: programme, no warning' );
$id = TR_Programs::insert( [ 'name' => 'New', 'status' => 'active', 'package_type' => 'camp' ] ); check( 'camp' === db()->t['wp_tr_programs'][ $id ]->package_type, 'a given type is kept' ); db()->t['wp_tr_programs'] = $keep;

// ----------------------------------------------------- the rows of Invoices
function invoice_row( array $over = [] ): array {
	$row = (object) ( $over + [ 'id' => 9, 'family_id' => 1, 'period' => '2026-12', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'amount' => '47500.00', 'original_amount' => null, 'amount_edit_reason' => null, 'currency' => 'RWF', 'status' => 'pending', 'due_date' => '2099-01-01', 'paid_at' => null, 'payment_method' => null, 'payment_reference' => null, 'irembopay_invoice_number' => null, 'reminder_count' => 0, 'last_reminder_sent' => null, 'parent_user_id' => 0, 'display_name' => "O'Parent <b>" ] );
	$t = new TR_Invoices_Table(); $p = new ReflectionProperty( $t, 'children' ); $p->setAccessible( true ); $p->setValue( $t, [ 1 => [ (object) [ 'id' => 1, 'first_name' => 'Ana' ], (object) [ 'id' => 2, 'first_name' => 'Ben' ] ] ] );
	$o = []; foreach ( array_keys( $t->get_columns() ) as $c ) { $m = "column_$c"; $o[ $c ] = method_exists( $t, $m ) ? $t->$m( $row ) : $t->column_default( $row, $c ); } return $o;
}
$r = invoice_row(); $l = links( implode( $r ) ); $m = array_keys( links( substr( $r['actions'], strpos( $r['actions'], '<details' ) ) ) );
check( [ 'send_reminder_email', 'send_reminder_whatsapp', 'record_payment', 'edit_amount', 'waive', 'cancel', 'view_family' ] === array_keys( $l ) && [ 'waive', 'cancel', 'view_family' ] === $m, 'Invoices, unpaid: every action of the old list; Record Payment and Edit in the row' );
check( false !== strpos( $l['cancel'][2], 'onclick="return confirm(' ) && [] === array_filter( [ 'cancel', 'send_reminder_email', 'send_reminder_whatsapp' ], static fn( $k ) => false === strpos( $l[ $k ][1], '_wpnonce=' ) ), 'Cancel asks first; the actions have their key' );
check( false !== strpos( $r['family'], 'Ana &amp; Ben' ) && false === strpos( implode( $r ), '<b>' ) && false !== strpos( $r['amount'], '47,500 RWF' ) && false !== strpos( $r['cb'], 'name="invoice_ids[]"' ), 'the children under the parent, escaped; the amount; the tick box' );
$GLOBALS['CAN_CHECK'] = true; $l = links( implode( invoice_row( [ 'irembopay_invoice_number' => '880000001' ] ) ) ); check( isset( $l['check_irembopay'] ), 'started at IremboPay: Check with IremboPay' ); $GLOBALS['CAN_CHECK'] = false;
$r = invoice_row( [ 'due_date' => '2020-01-01' ] ); check( false !== strpos( $r['status'], 'tr-pill--bad">Overdue' ), 'pending and past its date: Overdue' );
$r = invoice_row( [ 'status' => 'paid', 'paid_at' => '2026-12-03 10:00:00', 'payment_method' => 'irembopay', 'payment_reference' => 'REF1' ] ); check( [ 'view_family' ] === array_keys( links( implode( $r ) ) ) && false === strpos( $r['actions'], '<details' ) && '2026-12-03' === $r['paid_at'] && false !== strpos( $r['payment_method'], 'IremboPay' ) && false !== strpos( $r['status'], 'Paid 2026-12-03' ), 'paid: View family only, as before; date and method, also for a narrow screen' );
$l = links( implode( invoice_row( [ 'status' => 'cancelled' ] ) ) ); check( [ 'view_family', 'delete' ] === array_keys( $l ) && false !== strpos( $l['delete'][2], 'onclick="return confirm(' ), 'cancelled: Delete, that asks first' );
$r = invoice_row( [ 'original_amount' => '65000.00', 'amount' => '40000.50', 'amount_edit_reason' => 'why "x"' ] ); check( false !== strpos( $r['amount'], '<del><span class="tr-nowrap">65,000 RWF</span></del>' ) && false !== strpos( $r['amount'], '40,000.50 RWF' ) && false !== strpos( $r['amount'], 'why &quot;x&quot;' ), 'an edited amount: the old one struck through, with the reason' );

// ------------------------------------------------------------------ Settings
$tabs = []; foreach ( TR_Settings_Page::TABS as $k ) { $_GET['tab'] = $k; $tabs[] = TR_Settings_Page::current_tab(); }
$_GET['tab'] = 'x"y'; $x = TR_Settings_Page::current_tab(); $_GET['tab'] = [ 'camp' ]; $y = TR_Settings_Page::current_tab(); unset( $_GET['tab'] );
check( TR_Settings_Page::TABS === $tabs && [ 'general', 'general', 'general' ] === [ $x, $y, TR_Settings_Page::current_tab() ], 'Settings: six tabs; anything else opens General' );
$src = file_get_contents( ROOT . 'includes/admin/class-tr-settings-page.php' ); $on = [];
foreach ( [ 'general', 'registration', 'irembopay', 'messaging', 'camp', 'access' ] as $k ) { $a = strpos( $src, "function render_$k(" ); $b = strpos( $src, "\n\tprivate static function", $a ); $part = substr( $src, $a, ( $b ?: strlen( $src ) ) - $a ); preg_match_all( "/(?:name=\"([\w\[\]]+)\"|'name' +=> '(\w+)')/", $part, $m ); foreach ( array_unique( array_filter( array_merge( $m[1], $m[2] ) ) ) as $f ) { $on[ $f ][] = $k; } }
check( [] === array_filter( $on, static fn( $x ) => count( $x ) > 1 ) && 25 <= count( $on ), 'Settings: every field is on one tab only (' . count( $on ) . ' fields)' );

// ----------------------------------------------------------- page numbers
$t = new TR_Families_Table(); $p = new ReflectionMethod( $t, 'pagination' ); $p->setAccessible( true );
$pages = static function ( int $page, int $total ) use ( $t, $p ): string { $t->page = $page; $t->set_pagination_args( [ 'total_items' => $total, 'per_page' => 20, 'total_pages' => (int) ceil( $total / 20 ) ] ); ob_start(); $p->invoke( $t, 'bottom' ); return ob_get_clean(); };
check( false !== strpos( $pages( 1, 42 ), 'Showing 1–20 of 42' ) && false !== strpos( $pages( 3, 42 ), 'Showing 41–42 of 42' ) && '' === $pages( 1, 0 ), 'Showing 1–20 of 42' );
check( 'admin.php?page=x&status=active&paged=%#%' === $LINKS['base'], 'a page number keeps the tab' );

// ------------------------------------------- one family on the Invoices screen
$_GET = [ 'family_id' => '7' ]; $_REQUEST = $_GET; check( 7 === TR_Invoices_Table::family_filter(), 'the family of the "Invoices" button' ); $_GET = [ 'family_id' => 'x' ]; $_REQUEST = $_GET; check( 0 === TR_Invoices_Table::family_filter(), 'anything else: all families' ); $_GET = $_REQUEST = [];

// ------------------------------------------------------------------ Analytics
$pay = static fn( $ym, $type, $status, $n, $total, $method = '' ) => [ 'ym' => $ym, 'type' => $type, 'status' => $status, 'method' => $method, 'n' => $n, 'total' => $total ];
$mem = $GLOBALS['wpdb']; $db = $GLOBALS['wpdb'] = new Tile_DB();
$db->answers = [
	'COUNT( DISTINCT i.family_id ) AS n' => [ [ 'ym' => '2026-11', 'n' => 3 ], [ 'ym' => '2026-12', 'n' => 2 ] ],
	'AS ym, f.family_type' => [ $pay( '2026-12', 'programme', 'paid', 2, 95000, 'cash' ), $pay( '2026-12', 'online', 'overdue', 1, 5000 ), $pay( '2026-12', 'online', 'cancelled', 4, 999 ), $pay( '2026-11', 'programme', 'paid', 1, 60000, 'irembopay' ), $pay( '2026-11', 'camp', 'waived', 1, 777 ), $pay( '2026-11', 'camp', 'pending', 1, 20000 ), $pay( '2026-08', 'programme', 'paid', 1, 40000, '' ), $pay( '2027-01', 'programme', 'pending', 1, 47500 ), $pay( '0000-00', 'programme', 'paid', 1, 1, 'cash' ) ],
	'LEFT( created_at, 7 )' => [ [ 'ym' => '2026-12', 'n' => 4 ], [ 'ym' => '2026-01', 'n' => 9 ] ],
	's.status = \'active\' GROUP BY f.family_type' => [ [ 'type' => 'programme', 'n' => 6 ], [ 'type' => 'online', 'n' => 2 ] ],
	'trial_status, COUNT' => [ [ 'trial_status' => 'none', 'n' => 5 ], [ 'trial_status' => 'converted', 'n' => 3 ], [ 'trial_status' => 'suspended', 'n' => 1 ], [ 'trial_status' => 'active', 'n' => 2 ] ],
]; $db->asked = []; TR_Admin_Stats::forget();
$screen = static function ( array $get = [] ): string { $_GET = $get; ob_start(); TR_Analytics_Page::render(); $_GET = []; return ob_get_clean(); };
$all = TR_Admin_Stats::analytics(); $sql = implode( "\n", $db->asked ); $n = count( $db->asked );
check( [ '2026-12', '2026-11', '2026-08', '2027-01' ] === array_keys( $all['months'] ), 'Analytics: a month that is none (0000-00) is left out' );
check( 2 === substr_count( $sql, "( CASE WHEN f.family_type = 'programme' THEN i.period ELSE LEFT( i.issued_at, 7 ) END )" ), 'programme: the invoice month, as on Invoices; camps and online: the month issued' );
TR_Admin_Stats::analytics(); check( $n === count( $db->asked ), 'kept for five minutes' );
$range = static function ( array $get ) use ( $all ): array { $_GET = $get; $r = TR_Analytics_Page::range( $all ); $_GET = []; return $r; };
check( [ [ '2026-10', '2026-12', 3 ], [ '2026-12', '2026-12', 1 ], [ '2026-07', '2026-12', 6 ], [ '2026-01', '2026-12', 12 ], [ '2026-10', '2026-12', 3 ] ] === [ $range( [] ), $range( [ 'range' => '1' ] ), $range( [ 'range' => '6' ] ), $range( [ 'range' => '12' ] ), $range( [ 'range' => '99' ] ) ], '1, 3, 6 and 12 months, up to this month; three when nothing is chosen' );
check( [ [ '2026-08', '2026-11', 0 ], [ '2026-08', '2026-11', 0 ], [ '2026-01', '2027-01', 0 ], [ '2026-10', '2026-12', 3 ], [ '2026-10', '2026-12', 3 ] ] === [ $range( [ 'from' => '2026-08', 'to' => '2026-11' ] ), $range( [ 'from' => '2026-11', 'to' => '2026-08' ] ), $range( [ 'from' => '0001-01', 'to' => '9999-12' ] ), $range( [ 'from' => '2026-13', 'to' => '2026-12' ] ), $range( [ 'from' => [ 'x' ], 'to' => '<b>' ] ) ], 'a range of one\'s own: turned round, held to the months there are, or refused' );
$h = $screen(); $t = html_entity_decode( strip_tags( $h ) );
check( false !== strpos( $t, '180,000 RWF' ) && false !== strpos( $t, '155,000 RWF' ) && false !== strpos( $t, '86.1% collection rate' ) && false !== strpos( $t, '25,000 RWF' ) && false !== strpos( $t, '2 unpaid invoices' ) && false !== strpos( $t, '+350.0% vs the 3 months before' ), 'tiles: three months added up, waived and cancelled out, against the three before' );
check( false !== strpos( $t, '4 children added in these months' ) && false !== strpos( $t, '6 students (75.0%)' ) && false !== strpos( $t, '0 students (0.0%)' ) && false !== strpos( $t, '2 students (25.0%)' ), 'children now, by kind of family' );
check( false !== strpos( $t, '3 of 4 children paid · 2 trials still running, not counted' ) && false !== strpos( $t, '75%' ), 'trials: paid / (paid + ended unpaid), per child' );
check( false !== strpos( $t, '95,000 RWF (61.3%)' ) && false !== strpos( $t, 'IremboPay' ) && false !== strpos( $t, '60,000 RWF (38.7%)' ), 'payments by method, of what was collected' );
check( false !== strpos( $t, '1 invoice for a later month (47,500 RWF) is not in the chosen months.' ) && false !== strpos( $h, 'from=2026-10&to=2027-01' ) && false === strpos( strip_tags( $screen( [ 'from' => '2026-10', 'to' => '2026-12' ] ) ), 'later month' ), 'an invoice after this month is told about, with a link' );
check( false !== strpos( $t, 'In-Person Programme: 155,000 invoiced, 155,000 collected · Camp: 20,000 invoiced, 0 collected · Online: 5,000 invoiced, 0 collected' ), 'the part of each kind: the programme alone is the Invoices screen' );
check( 3 === substr_count( $h, 'class="is-chosen"' ) && 1 === preg_match( '#<tbody>.*Jan 2027.*Dec 2026.*Nov 2026.*Oct 2026.*Aug 2026.*</tbody>.*Chosen months.*All months#s', $h ) && false === strpos( substr( $h, strpos( $h, '<tbody>' ) ), 'Sep 2026</th>' ), 'the table: every month there is, newest first, the chosen ones marked, both sums at the foot' );
check( 3 === substr_count( $h, 'tr-chart__month' ) && 4 === substr_count( $h, '<rect class="tr-is-' ) && 4 === preg_match_all( '#<line class="tr-is-#', $h ) && false === strpos( $h, 'NAN' ) && false === strpos( $h, 'INF' ), 'chart: three months, a bar only where there is money, two lines' );
check( false === strpos( $h, 'tr-admin__search' ) && false === strpos( $h, '<script' ), 'no search box and no script on Analytics' );
$h = $screen( [ 'from' => '2026-09', 'to' => '2026-09' ] ); check( false !== strpos( $h, 'No invoices in these months.' ) && false !== strpos( $h, 'No payments in these months.' ) && false !== strpos( $h, '<td class="tr-num">—</td>' ), 'a month without anything: words instead of a picture, no made-up percentage' );
check( false === strpos( $screen( [ 'range' => '1' ] ), 'tr-chart__wash' ) && 13 === substr_count( $screen( [ 'from' => '2026-01', 'to' => '2027-01' ] ), 'tr-chart__month' ), 'one month without a line; thirteen months fit' );
$b = new ReflectionMethod( 'TR_Analytics_Page', 'brief' ); $b->setAccessible( true ); check( [ '0', '950', '1K', '9.5K', '100K', '925K', '1M', '1.41M', '10M' ] === array_map( static fn( $x ) => $b->invoke( null, (float) $x ), [ 0, 950, 1000, 9500, 100000, 925050, 999600, 1410000, 10000000 ] ), 'short amounts' );
$_GET = [ 'from' => '2026-11', 'to' => '2026-12' ]; $x = TR_Analytics_Page::export(); $_GET = [];
check( 'months-2026-11-to-2026-12' === $x[0] && [ '2026-11', 3, 2 + 1, 80000.0, 60000.0, 20000.0, 75.0, 60000.0, 60000.0, 20000.0, 0.0, 0.0, 0.0 ] === $x[2][0] && count( $x[1] ) === count( $x[2][0] ), 'the file of the months, with the programme, camps and online apart' );
$db->answers = [ 'AS ym, f.family_type' => [] ]; TR_Admin_Stats::forget(); $h = $screen(); check( false !== strpos( $h, 'No free trial has ended yet' ) && false !== strpos( $h, 'No invoices in these months.' ), 'a new site: no error' );

$GLOBALS['wpdb'] = $mem;

// --------------------------------------------- Invoices: the monthly summary (v0.21.1)
class Month_DB extends Tile_DB { public array $periods = []; public function get_col( $q ) { $this->asked[] = $q; return $this->periods; } }
$was = $GLOBALS['wpdb']; $GLOBALS['wpdb'] = $mdb = new Month_DB(); $box = [];
foreach ( [ 0, 1, 5, 30 ] as $n ) {
	$mdb->periods = []; $rows = [];
	for ( $i = 0; $i < $n; $i++ ) { $mdb->periods[] = $p = gmdate( 'Y-m', strtotime( "2026-12-01 -$i months" ) ); $rows[] = [ 'period' => $p, 'status' => 'paid', 'cnt' => 1, 'total' => 1000 ]; $rows[] = [ 'period' => $p, 'status' => 'overdue', 'cnt' => 2, 'total' => 3000 ]; }
	$mdb->answers = [ 'SELECT period, status' => $rows ]; TR_Admin_Stats::forget(); $t = new TR_Invoices_Table(); ob_start(); $t->render_month_box(); $box[ $n ] = ob_get_clean();
	$body = substr( $box[ $n ], (int) strpos( $box[ $n ], '<tbody>' ), (int) strpos( $box[ $n ], '</tbody>' ) - (int) strpos( $box[ $n ], '<tbody>' ) );
	if ( $n ) { preg_match_all( '/>(\d{4}-\d\d)</', $body, $m ); check( $mdb->periods === $m[1] && 1 === preg_match( '#<tfoot>.*Total.*' . number_format( 4000 * $n ) . '.*' . number_format( 1000 * $n ) . '.*' . number_format( 3000 * $n ) . '.*25\.0%.*</tfoot>#s', $box[ $n ] ), "$n month(s): every one, newest first, and the sum of all of them at the foot" ); }
}
check( false !== strpos( $box[0], 'No invoices yet.' ) && false === strpos( $box[0], '<table' ), 'no month at all: a sentence' );
check( false === strpos( implode( $box ), 'Show more' ) && false === strpos( implode( $box ), 'longer list' ) && false !== strpos( $box[30], 'class="tr-scroll" tabindex="0"' ), 'no "Show more months"; the box can be scrolled with the keyboard' );
ob_start(); ( new TR_Invoices_Table() )->render_overview(); $x = ob_get_clean(); check( 4 === substr_count( $x, 'tr-chart__month' ) && false !== strpos( $x, 'Sep 2026' ) && false !== strpos( $x, 'Dec 2026' ) && 6 === preg_match_all( '#<line class="tr-is-#', $x ) && false === strpos( $x, '<rect class="tr-is-' ), 'Collection Overview: the last four months, two lines, no bars' );
ob_start(); TR_Invoices_Table::render_quick_actions(); $x = html_entity_decode( ob_get_clean() ); preg_match_all( '#<a href="([^"]*)"#', $x, $m );
check( 4 === count( $m[1] ) && false !== strpos( $m[1][0], 'families&tr_for=invoice' ) && false !== strpos( $m[1][1], 'status=overdue&period=' ) && false !== strpos( $m[1][2], 'status=pending&period=' ) && false !== strpos( $m[1][3], 'tr_csv=1' ) && false !== strpos( $m[1][3], '_wpnonce=' ), 'four quick actions, each leading to a real one' );
$GLOBALS['wpdb'] = $was; TR_Admin_Stats::forget();

// ------------------------------------------------------------------ CSV files
check( [ "'=1+1", "'+250788000001", "'-5", "'@x", "' =1", "'\t=1", "'\tx", "'\r\n=1", "'＝1", "'\xC2\xA0=1", "'\xE2\x80\x8B=1" ] === array_map( [ 'TR_Csv', 'cell' ], [ '=1+1', '+250788000001', '-5', '@x', ' =1', "\t=1", "\tx", "\r\n=1", '＝1', "\xC2\xA0=1", "\xE2\x80\x8B=1" ] ), 'CSV: a formula becomes plain text, also behind a space that cannot be seen' );
check( [ 'Aimée O\'Neil', 'a=b', '0788-123-456', '', '47500', '-5', '47500.5' ] === array_map( [ 'TR_Csv', 'cell' ], [ 'Aimée O\'Neil', 'a=b', '0788-123-456', null, 47500.0, -5, '47500.5' ] ) && '47500.50' === TR_Csv::cell( 47500.5 ), 'names and our own numbers stay as they are' );
check( [ '0788-123-456', '0788-123-456', '+256701234567', '' ] === array_map( [ 'TR_Csv', 'phone' ], [ '+250788123456', '0788123456', '+256701234567', '' ] ), 'phones keep their 0' );
$f = fopen( 'php://memory', 'w+' ); $hard = [ 'a,b', 'say "hi"', "two\nlines", 'back\\', '\\"x', 'é' ]; TR_Csv::write( $f, [ 'ID', '=x' ], [ $hard ] ); rewind( $f ); $raw = stream_get_contents( $f ); rewind( $f ); fread( $f, 3 ); $one = fgetcsv( $f, 0, ',', '"', '' ); $two = fgetcsv( $f, 0, ',', '"', '' );
check( "\xEF\xBB\xBF" === substr( $raw, 0, 3 ) && [ 'ID', "'=x" ] === $one && $hard === $two, 'the file: UTF-8 mark, and commas, quotes, new lines and \\ come back unchanged' );
$_GET = [ 's' => 'a&b=c', 'status' => 'active', 'paged' => '3', 'tr_notice' => 'x', 'view' => [ 'x' ] ]; $u = TR_Csv::button( 'tangnest-robotics-families' )[1]; $_GET = [];
check( false !== strpos( $u, '_wpnonce=' ) && false !== strpos( $u, 'status=active' ) && false === strpos( $u, 'paged' ) && false === strpos( $u, 'tr_notice' ) && false === strpos( $u, 'a&b=c' ), 'the button keeps the tab and the search, not the page number' );
$die = static function ( array $get, array $caps ): bool { $_GET = $get; $was = $GLOBALS['CAPS']; $GLOBALS['CAPS'] = $caps; try { TR_Csv::maybe_send(); return false; } catch ( DieCalled $e ) { return true; } finally { $_GET = []; $GLOBALS['CAPS'] = $was; } };
$ask = [ 'page' => 'tangnest-robotics-families', 'tr_csv' => '1' ];
check( $die( $ask, [ 'manage_options' ] ) && $die( $ask + [ '_wpnonce' => 'good' ], [ 'edit_posts' ] ) && ! $die( [ 'page' => 'tangnest-robotics-families' ], [] ) && ! $die( [ 'page' => 'tangnest-robotics-settings', 'tr_csv' => '1' ], [ 'manage_options' ] ), 'no key, or not an administrator: refused; other screens: nothing' );
$secret = '/pass|token|link|url|user ?name|login/i';
foreach ( [ 'TR_Families_Table', 'TR_Students_Table', 'TR_Online_Table', 'TR_Camps_Table', 'TR_Invoices_Table' ] as $class ) { $m = new ReflectionMethod( $class, 'csv_header' ); $m->setAccessible( true ); $head = $m->invoke( new $class() ); check( [] === preg_grep( $secret, $head ) && count( $head ) === count( array_unique( $head ) ) && count( $head ) >= 10, "$class: no password, username or link among the columns" ); }

// ------------------------------------------------ an invoice without its dates
class Insert_DB extends Tile_DB { public $insert_id = 0; public string $did = ''; public function query( $q ) { $this->did = $q; $this->insert_id = 5; return 1; } }
$was = $GLOBALS['wpdb']; $GLOBALS['wpdb'] = $i = new Insert_DB(); $new = [ 'family_id' => 1, 'period' => '2027-02', 'amount' => 1, 'status' => 'pending', 'due_date' => '2027-02-01' ];
TR_Invoices::insert( $new ); $a = $i->did; TR_Invoices::insert( $new + [ 'period_start' => '0000-00-00', 'period_end' => null ] ); $b = $i->did; TR_Invoices::insert( $new + [ 'period_start' => '2027-01-31', 'period_end' => '2027-02-27' ] ); $c = $i->did; $i->did = '';
check( false !== strpos( $a, "'2027-02-01', '2027-02-28'" ) && $a === $b && false !== strpos( $c, "'2027-01-31', '2027-02-27'" ), 'an invoice without start and end covers its month; given dates are not touched' );
check( 0 === TR_Invoices::insert( [ 'period' => 'x' ] + $new ) && '' === $i->did, 'without dates and without a month: not saved' ); $GLOBALS['wpdb'] = $was;
$x = static fn( $a, $b ) => (object) [ 'period' => '2026-12', 'period_start' => $a, 'period_end' => $b ];
check( [ '', '', '1 Dec – 31 Dec' ] === [ TR_Invoices::period_range_short( $x( '0000-00-00', '0000-00-00' ) ), TR_Invoices::period_range_short( $x( null, '2026-12-31' ) ), TR_Invoices::period_range_short( $x( '2026-12-01', '2026-12-31' ) ) ] && '2026-12' === TR_Invoices::period_label_with_range( $x( '0000-00-00', '0000-00-00' ) ), 'no "30 Nov – 30 Nov": without dates only the month is shown' );

check( [] === ( $GLOBALS['PHP_NOTICES'] ?? [] ), 'no PHP notice ' . implode( ', ', array_unique( $GLOBALS['PHP_NOTICES'] ?? [] ) ) );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
