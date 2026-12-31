<?php
/**
 * Standalone test for v0.18.1: Robotics > Online has the row actions of
 * Families, through the same code, and the payment reminder. Run directly with
 * `php tests/test-online-actions.php`, no WordPress bootstrap. Exits non-zero
 * on any failure. The made-up site is in online-site.php.
 */

require __DIR__ . '/online-site.php';
class WP_List_Table { protected $_args = []; public function __construct( $a = [] ) { $this->_args = $a; } }
foreach ( [ 'admin-menu', 'online-page', 'invoice-actions', 'admin-shell', 'admin-table', 'online-table' ] as $f ) { require_once ROOT . "includes/admin/class-tr-$f.php"; }

$GLOBALS['CAPS'] = [ 'manage_options' ];
define( 'TR_ACCESS_LINK_UNUSED_EXPIRY_DAYS', 7 ); define( 'TR_ACCESS_GRACE_WINDOW_MINUTES', 120 ); define( 'TR_ACCESS_MAX_DEVICES', 3 );
$menu = ( new ReflectionClass( 'TR_Admin_Menu' ) )->newInstanceWithoutConstructor();
/** The address in a link of the list, pressed. Returns where it goes. */
function press( string $url, callable $handler ): string {
	parse_str( (string) parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $_GET ); $_REQUEST = $_GET; $to = '';
	try { $handler(); } catch ( DieCalled $e ) { $to = $e->getMessage() ?: 'stopped'; }
	return $to;
}
/** One row of the Online screen. @return array<string, string> words of the link => address */
function online_row( int $family ): array {
	$row = clone db()->t['wp_tr_families'][ $family ]; $u = get_userdata( $row->parent_user_id );
	$row->display_name = $u->display_name; $row->user_email = $u->user_email; $row->package_name = 'Online (made up)'; $row->active_students = 1; $row->invoices = TR_Online::invoices_for_family( $family );
	$table = new TR_Online_Table(); $GLOBALS['ROW'] = ''; foreach ( array_keys( $table->get_columns() ) as $c ) { $GLOBALS['ROW'] .= $table->{"column_$c"}( $row ); }
	// The whole words are the title of a button that shows fewer.
	preg_match_all( '#<a (?:title="([^"]*)" )?[^>]*?href="([^"]*)"[^>]*>(.*?)</a>#s', $GLOBALS['ROW'], $x ); return array_combine( array_map( static fn( $t, $w ) => $t ?: strip_tags( $w ), $x[1], $x[3] ), $x[2] );
}
$me = start( 1 ); $GLOBALS['ME'] = $staff = wp_insert_user( [ 'user_login' => 'staff', 'user_email' => 'staff@example.test', 'user_pass' => 'x', 'display_name' => 'Staff' ] ); $GLOBALS['SENT'] = [];
$family = static fn() => [ $menu, 'maybe_handle_family_row_actions' ]; $invoice = [ 'TR_Invoice_Actions', 'maybe_handle_row_actions' ];
$ON = 'page=tangnest-robotics-online'; $event = static fn() => array_values( array_filter( rows( 'family_events' ), static fn( $e ) => 'payment_reminder' === $e->event_type ) );

$l = online_row( 1 ); $all = [ 'Edit', 'Resend welcome email', 'Send access link (WhatsApp)', 'Send access link (Email)', 'Record payment', 'Waive', 'Send payment reminder (Email)', 'Send payment reminder (WhatsApp)', 'Delete', 'Copy link' ];
check( [] === array_diff( $all, array_keys( $l ) ), 'an unpaid family: every action is there' );
check( ! isset( $l['Regenerate link'] ) && ! isset( $l['Revoke'] ) && false !== strpos( $ROW, 'No link sent' ) && false !== strpos( $ROW, 'in messages: ' ), 'both link columns; nothing to revoke before there is a link' );
check( 2 === substr_count( $ROW, 'target="_blank" rel="noopener"' ), 'WhatsApp opens in a new tab' );

check( false !== strpos( $to = press( $l['Resend welcome email'], $family() ), $ON ) && false !== strpos( $to, 'welcome_sent' ) && [ 'welcome', [ $me, 1 ] ] === end( $GLOBALS['SENT'] ), 'welcome email: sent, back to Online with the notice' );
check( false !== strpos( $to = press( $l['Send access link (Email)'], $family() ), $ON ) && false !== strpos( $to, 'access_email_sent' ) && [ 'access', [ $me, 1 ] ] === end( $GLOBALS['SENT'] ), 'access link by email: sent, back to Online' );
check( false !== strpos( press( str_replace( '&tr_return=online', '', html_entity_decode( $l['Resend welcome email'] ) ), $family() ), 'page=tangnest-robotics-families' ), 'from Families it goes back to Families' );
$sent = count( $GLOBALS['SENT'] ); check( 'stopped' === press( str_replace( '_wpnonce=good', '_wpnonce=bad', $l['Resend welcome email'] ), $family() ) && count( $GLOBALS['SENT'] ) === $sent, 'not without the link\'s own key' );
$GLOBALS['CAPS'] = []; check( 0 === strpos( press( $l['Resend welcome email'], $family() ), 'die' ) && 0 === strpos( press( $l['Send payment reminder (Email)'], $invoice ), 'die' ) && count( $GLOBALS['SENT'] ) === $sent, 'not for somebody who is not staff' ); $GLOBALS['CAPS'] = [ 'manage_options' ];

check( false !== strpos( $to = press( $l['Copy link'], $family() ), $ON ) && false !== strpos( $to, 'tr_show_link=1' ), 'copy link: back to Online' );
$_GET = [ 'tr_show_link' => '1' ]; ob_start(); TR_Admin_Menu::render_copy_link_box(); $box = ob_get_clean(); check( 1 === preg_match( '#value="http://example.test/p/[^"]{22}"#', $box, $m ) && false !== strpos( $box, 'current access link' ), 'the link is shown there' );
ob_start(); TR_Admin_Menu::render_copy_link_box(); check( false !== strpos( ob_get_clean(), 'Could not generate a link' ), 'only once' ); $_GET = []; ob_start(); TR_Admin_Menu::render_copy_link_box(); check( '' === ob_get_clean(), 'otherwise no box' );
$l = online_row( 1 ); check( isset( $l['Regenerate link'], $l['Revoke'] ) && false !== strpos( $ROW, 'Never opened' ), 'a link exists: Regenerate and Revoke' );
$hash = db()->t['wp_tr_families'][1]->access_token_hash; press( $l['Regenerate link'], $family() ); check( $hash !== db()->t['wp_tr_families'][1]->access_token_hash, 'regenerate: another link' );
check( false !== strpos( $to = press( $l['Revoke'], $family() ), $ON ) && false !== strpos( $to, 'link_revoked' ), 'revoke: back to Online' );

check( false !== strpos( $to = press( $l['Send payment reminder (Email)'], $invoice ), $ON ) && false !== strpos( $to, 'reminder_sent' ) && [ 'reminder', [ 1 ] ] === end( $GLOBALS['SENT'] ), 'payment reminder by email: the existing one, back to Online' );
$e = $event(); check( 1 === count( $e ) && 'Payment reminder sent by email (invoice #1)' === $e[0]->summary && $staff === (int) $e[0]->recorded_by, 'the reminder is in the family history, with who sent it' );
$GLOBALS['REMINDER_WORKS'] = false; check( false !== strpos( press( $l['Send payment reminder (Email)'], $invoice ), 'reminder_failed' ) && 1 === count( $event() ), 'not sent: said so, and not in the history' ); $GLOBALS['REMINDER_WORKS'] = true;
$wa = new ReflectionMethod( 'TR_Invoice_Actions', 'build_reminder_whatsapp_url' ); $wa->setAccessible( true ); $i = TR_Invoices::get( 1 );
check( [ 'WA ' . get_user_meta( $me, 'phone_number' ), 'Hello ' . get_userdata( $me )->display_name . ',', 'Due ' . $i->due_date, 'Amount: 47,500 RWF.', 'Pay here:', 'http://example.test/p/tok?tr_pay=1' ] === explode( "\n", $wa->invoke( null, $i ) ), 'WhatsApp: a short text with the payment link' );
update_user_meta( $me, 'phone_number', '' ); check( false !== strpos( $to = press( $l['Send payment reminder (WhatsApp)'], $invoice ), 'whatsapp_reminder_failed' ) && false !== strpos( $to, $ON ) && 1 === count( $event() ), 'WhatsApp without a phone number: said so' );

$url = $l['Send payment reminder (Email)']; $wurl = $l['Send payment reminder (WhatsApp)']; pay( 1 ); $n = count( $GLOBALS['SENT'] ); check( false !== strpos( press( $url, $invoice ), 'reminder_not_needed' ) && false !== strpos( press( $wurl, $invoice ), 'reminder_not_needed' ) && count( $GLOBALS['SENT'] ) === $n, 'paid meanwhile: no reminder goes out' );
$l = online_row( 1 ); check( [] === array_filter( array_keys( $l ), static fn( $w ) => false !== strpos( $w, 'reminder' ) || 'Waive' === $w ) && isset( $l['Re-run enrollment'], $l['Copy link'] ), 'a paid family: no reminder, the link actions stay' );

// A programme family's reminder stays as it was: its own words, no new history line.
db()->t['wp_tr_families'][1]->family_type = 'programme'; update_user_meta( $me, 'phone_number', '+250788000999' ); $i = db()->t['wp_tr_invoices'][1]; $i->status = 'pending'; $n = count( $event() );
check( false !== strpos( $w = $wa->invoke( null, $i ), 'You can view your payment schedule here:' ) && false === strpos( $w, 'Pay here' ), 'programme: the WhatsApp text of before' );
check( false !== strpos( press( str_replace( 'tr_return=online', 'tr_return=camps', html_entity_decode( $url ) ), $invoice ), 'page=tangnest-robotics-camps' ) && count( $event() ) === $n, 'programme and camp: sent as before' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
