<?php
/**
 * Standalone test for v0.16.0 and v0.18.0: the parent app (which screen, every number and
 * badge, whose data, the Help details) -- run directly with
 * `php tests/test-app.php`, no WordPress bootstrap. Exits non-zero on any
 * failure. The made-up site and its helpers are in online-site.php.
 */

require __DIR__ . '/online-site.php';

function language_attributes() {} function bloginfo( $x ) {} function current_theme_supports( $x ) { return true; } function wp_head() { echo 'HEAD'; } function wp_footer() { echo 'FOOT'; }
function retrieve_password( $login ) { $GLOBALS['PASSWORD_MAILS'][] = $login; return $GLOBALS['MAIL_FAILS'] ?? true; }

/** One view of the app, as the browser gets it. */
function app( array $get = [], array $post = [] ): string {
	open_tab(); $_GET = $get; $_POST = $post; $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	TR_Online_Add_Child::maybe_handle();
	ob_start(); include ROOT . 'templates/app/shell.php'; $h = ob_get_clean(); $_GET = $_POST = []; return $h;
}
function words( string $h ): string { return trim( preg_replace( '/\s+/', ' ', html_entity_decode( preg_replace( [ '#<script.*?</script>|<svg.*?</svg>|<span class="tr-dashboard__login-both" hidden>.*?</span>#s', '#<[^>]*>#' ], ' ', $h ), ENT_QUOTES ) ) ); }
function main_of( string $h ): string { return explode( '</main>', explode( 'id="tr-app-main">', $h )[1] )[0]; }
/** Tile's title => its words. */
function tiles( string $h ): array { $o = []; foreach ( array_slice( preg_split( '/<(?:a|div) class="tr-app__tile[ "]/', preg_split( '/<article|tr-app__panels|<div class="tr-app__heading|<h2 class="tr-app__section|<div class="tr-dashboard__|<p class="tr-dashboard__c/', $h )[0] ), 1 ) as $t ) { preg_match( '#<h3>(.*?)</h3>(.*)#s', $t, $m ); $o[ words( $m[1] ) ] = words( $m[2] ); } return $o; }
/** Child's name => that card's words. */
function app_cards( string $h ): array { preg_match_all( '#<article class="tr-app__card".*?<h3[^>]*>(.*?)</h3>(.*?)</article>#s', $h, $m ); return array_combine( $m[1], array_map( 'words', $m[2] ) ); }
function screen_of( string $h ): string { return preg_match( '#<h1>(.*?)</h1>#', $h, $m ) ? html_entity_decode( $m[1] ) : ''; }
function lesson( int $id, string $title = 'Lesson', string $type = 'lesson' ): object { return (object) [ 'ID' => $id, 'post_title' => $title, 'post_type' => $type ]; }
function programme_family( string $type = 'programme', int $parent = 0 ): int {
	$GLOBALS['ME'] = $parent ?: parent_account( "p$type" );
	return db()->add( 'wp_tr_families', [ 'parent_user_id' => $GLOBALS['ME'], 'family_type' => $type, 'package_id' => 1, 'monthly_amount' => '85000.00', 'months_paid' => 1, 'currency' => 'RWF', 'status' => 'active', 'program_start_date' => '2026-10-05', 'program_end_date' => '2027-06-04' ] );
}
function bill( int $family, string $status, string $amount = '85000.00', string $due = '2027-01-05', array $o = [] ): int { return db()->add( 'wp_tr_invoices', $o + [ 'family_id' => $family, 'period' => substr( $due, 0, 7 ), 'period_start' => null, 'period_end' => null, 'amount' => $amount, 'currency' => 'RWF', 'status' => $status, 'due_date' => $due, 'issued_at' => '2026-12-01 08:00:00' ] ); }
$_SERVER['REMOTE_ADDR'] = '203.0.113.9'; $GLOBALS['OPTIONS'] = [];
define( 'TR_CHILD_PASSWORD_KEY', base64_encode( random_bytes( 32 ) ) );

// ============================================================================
// 1. Which page, which screen
// ============================================================================
$me = start( 2 );
check( TR_App::is_app() && false !== strpos( TR_App::template( 'theme.php' ), 'templates/app/shell.php' ), 'the dashboard page is the app' );
$_GET = [ 'tr_pay' => '1' ]; check( 'theme.php' === TR_App::template( 'theme.php' ), 'the payment page stays in the theme' );
$GLOBALS['ME'] = 0; check( TR_App::is_app(), 'signed out with a payment address: the app\'s sign-in' ); $GLOBALS['ME'] = $me; $_GET = [ 'tr_pay' => 'x' ]; check( TR_App::is_app(), 'a payment address without a number: the app' ); $_GET = [];
$GLOBALS['OPTIONS']['dash'] = 0; check( ! TR_App::is_app(), 'no dashboard page chosen: nothing changes' ); $GLOBALS['OPTIONS']['dash'] = 5;
foreach ( [ 'overview' => 'Parent dashboard', 'children' => 'My Children', 'payments' => 'Payments', 'profile' => 'My Profile', 'security' => 'My Profile', 'help' => 'Help & Support' ] as $v => $title ) { $h = app( [ 'tr_view' => $v ] ); check( $title === screen_of( $h ) && 1 === substr_count( $h, 'aria-current="page"' ), "screen: $v" ); }
check( 'Parent dashboard' === screen_of( app() ) && 'Parent dashboard' === screen_of( app( [ 'tr_view' => '../../wp-config' ] ) ) && 'Parent dashboard' === screen_of( app( [ 'tr_view' => [ 'x' ] ] ) ) && 'Parent dashboard' === screen_of( app( [ 'tr_view' => 'access' ] ) ), 'anything unknown: the Overview' );
$h = app(); $menu = explode( '</nav>', $h )[0];
preg_match_all( '#<span class="tr-app__long">(.*?)</span>#', $menu, $m );
check( [ 'Overview', 'My Children', 'Payments', 'My Profile', 'Security & Password', 'Help & Support' ] === array_map( 'html_entity_decode', $m[1] ) && 6 === substr_count( $menu, '<li ' ) && false === strpos( $h, 'Notifications' ) && false === strpos( $h, 'coming soon' ) && false === strpos( $h, 'type="search"' ), 'the menu has the six entries that exist, and no search or notifications' );
$h = app( [ 'tr_view' => 'security' ] ); check( false !== strpos( $menu, 'href="http://example.test/dashboard/?tr_view=security#tr-password"' ) && 1 === substr_count( $h, 'id="tr-password"' ) && 1 === preg_match( '#<li class="tr-app__to-security"><a href="[^"]*" class="is-here" aria-current="page">#', $h ), 'Security & Password: My Profile, at the password form, and it is the marked entry' );
$h = app();
check( 2 === substr_count( $h, 'tn-parent-logout' ) && 2 === substr_count( $h, 'http://example.test/logout?to=http://example.test/"' ), 'Log out: in the menu and under the name, to the website\'s home page' );
check( false !== strpos( $h, 'HEAD' ) && false !== strpos( $h, 'FOOT' ), 'wp_head and wp_footer run' );
foreach ( [ [], [ 'tr_view' => 'children' ], [ 'tr_view' => 'child', 'tr_kid' => '1' ], [ 'tr_add_child' => 'online' ] ] as $get ) { check( false === strpos( app( $get ), 'tr-camp-reg' ) && false === strpos( app( $get ), 'tr-online-reg' ), 'no class of the registration forms: ' . json_encode( $get ) ); }

// ============================================================================
// 2. The tiles and the cards
// ============================================================================
$t = tiles( app() ); $c = app_cards( app() );
check( '2 Both children are active on the platform.' === $t['Children enrolled'] && '85,000 RWF Pay now One payment is open.' === $t['Still to pay'] && 1 === preg_match( '#tile--yellow">.*?<h3><a class="tr-app__cover" href="[^"]*tr_view=payments">.*?<a class="tr-app__btn" href="http://example.test/dashboard/\?tr_pay=1">#s', app() ) && '0 0 of 2 children can open the course now' === $t['Active courses'], 'two children, one payment open' );
check( 'Payment pending Enrolled course Online (made up) The course opens when you have paid. View details Pay now' === $c['Kid1'] && 'Payment pending Enrolled course Online (made up) Included in the payment for Kid1. View details' === $c['Kid2'], 'cards: pending, and one Pay button for both' );
$k = app_cards( app( [ 'tr_view' => 'children' ] ) ); check( false !== strpos( $k['Kid1'], 'To pay for Kid1 and Kid2: 85,000 RWF Pay now' ) && false !== strpos( $k['Kid2'], "Included in Kid1's payment above." ), 'My children: what is to pay, as before' );
check( false === strpos( $c['Kid1'], 'Open learner dashboard' ) && false === strpos( $c['Kid1'], 'lesson' ), 'not open: no learner button, no progress' );
pay( 1 ); $t = tiles( app() ); $c = app_cards( app() );
check( 'Nothing to pay See payments' === $t['Still to pay'] && '2 Your children are learning and growing!' === $t['Active courses'], 'paid: nothing to pay, both open' );
check( false !== strpos( $c['Kid2'], 'Paid Enrolled course' ) && false !== strpos( $c['Kid2'], 'View details Open learner dashboard Opens in a new tab and signs this browser in as Kid2; to come back as parent, sign in again.' ), 'paid: badge, buttons and the hint' );
check( false === strpos( $c['Kid1'], 'lesson' ), 'a course without lessons: no bar, no "0 of 0"' );
foreach ( db()->t['wp_posts'] as $row ) { if ( (int) $row->post_author === child_id( 1 ) ) { $row->post_status = 'cancel'; } }
check( '1 1 of 2 children can open the course now' === tiles( app() )['Active courses'], 'Tutor does not have the child in the course: not counted as open' );
$GLOBALS['COURSE_STATUS'] = 'draft'; check( ! isset( tiles( app() )['Active courses'] ), 'the course is not published: no tile, not a 0' ); $GLOBALS['COURSE_STATUS'] = 'publish';
db()->t['wp_tr_programs'][1]->tutor_course_id = null; check( ! isset( tiles( app() )['Active courses'] ), 'no course chosen: no tile, not a 0' ); db()->t['wp_tr_programs'][1]->tutor_course_id = 9;

a_minute_later(); $h = app( [], yes( app( [], ask( 'Newkid' ) ), 'Newkid' ) );
check( 'My Children' === screen_of( $h ) && false !== strpos( $h, 'Newkid Kid has been added' ) && false !== strpos( $h, 'class="tr-app-form" id="tr-add-child"' ), 'add a child: the whole flow, on My children, with the app\'s own form classes' );
$h = app(); $t = tiles( $h ); check( '3 All of them are active on the platform.' === $t['Children enrolled'] && '35,000 RWF Pay now One payment is open.' === $t['Still to pay'] && '1 1 of 3 children can open the course now' === $t['Active courses'], 'the new child: counted, to pay, not open' );
$h = app( [], ask( 'tr-camp-reg__x', [ 'child_last_name' => '' ] ) ); check( false !== strpos( $h, 'value="tr-camp-reg__x"' ), 'what the parent typed is never changed by the class names' );
$id = bill( 1, 'pending', '10000.00' ); $t = tiles( app() ); check( '45,000 RWF See payments' === $t['Still to pay'], 'two payments open: the sum, See payments, and the whole tile is one link' );
db()->t['wp_tr_invoices'][ $id ]->currency = 'USD'; check( 'See payments' === tiles( app() )['Still to pay'], 'two currencies: no sum' ); unset( db()->t['wp_tr_invoices'][ $id ] );
db()->t['wp_tr_students'][3]->status = 'withdrawn'; $t = tiles( app() ); $c = app_cards( app() ); check( '2 Both children are active on the platform.' === $t['Children enrolled'] && '35,000 RWF Pay now One payment is open.' === $t['Still to pay'] && false !== strpos( $c['Newkid'], 'Paused' ), 'a withdrawn child: not counted, Paused, the open payment stays' );

start( 1 ); $GLOBALS['OPTIONS'][ TR_Online::FAILURES_OPTION ] = [ 1 => [ 'time' => 'x', 'message' => 'made up' ] ]; db()->t['wp_tr_invoices'][1]->status = 'paid';
check( false !== strpos( app_cards( app() )['Kid1'], 'We are fixing this' ) && '0 0 of 1 child can open the course now' === tiles( app() )['Active courses'] && false !== strpos( app( [ 'tr_view' => 'child', 'tr_kid' => '1' ] ), 'Tangnest has been told and will fix it' ), 'opening failed: said so, and not counted as open' );
start( 1 ); db()->t['wp_tr_invoices'][1]->status = 'waived'; check( false !== strpos( app_cards( app() )['Kid1'], 'Not open yet' ) && 'Nothing to pay See payments' === tiles( app() )['Still to pay'], 'fee dropped, course not opened yet' );
site( [ 'trial_days' => 8 ] ); new TR_Child_Passwords(); family( 1, true ); $h = app();
check( false !== strpos( app_cards( $h )['Kid1'], 'Trial until 19 December' ) && false !== strpos( tiles( $h )['Still to pay'], '47,500 RWF Pay now Trial until 19 December. Pay before then.' ) && false === strpos( explode( 'tr-app__tiles', main_of( $h ) )[0], 'rial' ) && false !== strpos( words( app( [ 'tr_view' => 'payments' ] ) ), 'Free trial until 19 December. Pay 47,500 RWF before then to keep the course.' ) && '1 Your child is learning and growing!' === tiles( $h )['Active courses'], 'trial: the pill, a short line in the tile and not in the strip, the whole sentence on Payments, open' );
db()->t['wp_tr_students'][1]->trial_ends_at = '2026-12-10 23:59:59'; check( false !== strpos( app_cards( app() )['Kid1'], 'Trial is over' ), 'trial over' );
db()->t['wp_tr_students'][1]->trial_status = 'suspended'; check( false !== strpos( app_cards( app() )['Kid1'], 'Paused' ) && false !== strpos( app(), 'Pay 47,500 RWF to open the course again' ), 'trial suspended' );
$s = db()->t['wp_tr_students'][1]; foreach ( [ '2017-12-12' => 'Age 8', '2017-12-11' => 'Age 9', '2025-12-11' => 'Age 1', '0000-00-00' => '', '2030-01-01' => '', '' => '' ] as $born => $age ) { $s->date_of_birth = $born; check( $age === TR_App_Data::age( $s ), "age: '$born' is '$age'" ); }

// ============================================================================
// 3. Lessons, one child's screen, passwords
// ============================================================================
$me = start( 2 ); pay( 1 ); $kid = child_id(); $T = $GLOBALS['TUTOR'];
$T->contents[9] = [ lesson( 21, 'Meet <b>your</b> robot' ), lesson( 22, 'Sensors' ), lesson( 23, 'Quiz 1', 'tutor_quiz' ), lesson( 24, 'Home work', 'tutor_assignments' ), lesson( 25, 'Live', 'tutor_zoom_meeting' ), lesson( 26, 'Motors' ) ];
$T->done[ $kid ] = [ 21 => '1765400000', 23 => '1', 24 => '1', 25 => '1', 999 => '1' ];
$c = app_cards( app() ); check( false !== strpos( $c['Kid1'], '1 of 3 lessons completed' ) && false !== strpos( $c['Kid2'], '0 of 3 lessons completed' ) && false !== strpos( app(), 'width:33%' ), 'only lessons count: no quiz, assignment, live class or lesson that is not in the course' );
$h = app( [ 'tr_view' => 'child', 'tr_kid' => '1' ] ); $w = words( main_of( $h ) );
check( 'Kid1 Test' === screen_of( $h ) && false !== strpos( $w, 'Lessons ✓ Meet your robot Completed Sensors Not yet Motors Not yet' ) && false === strpos( $w, 'Quiz 1' ), 'child\'s screen: the lessons in order, with ticks' );
check( false !== strpos( $w, 'Paid. Course: ' ) && false === strpos( $w, 'Paid together' ) && false === strpos( $w, 'above' ), 'child\'s screen: points to nothing that is not there' );
$pw = $GLOBALS['PASSWORDS'][ $kid ]; $pw2 = $GLOBALS['PASSWORDS'][ child_id( 1 ) ];
check( false !== strpos( $w, "Password $pw " ) && false === strpos( $h, $pw2 ), 'child\'s screen: the password in plain sight, and not a brother\'s or sister\'s' );
$h = app(); $w = words( main_of( $h ) ); check( false !== strpos( $w, "Password $pw " ) && false !== strpos( $w, "Password $pw2 " ) && false === strpos( $h, 'type="password"' ), 'Overview: the passwords in plain sight, no eye' );
check( false === strpos( words( app( [ 'tr_view' => 'children' ] ) ), $pw ), 'My children: the cards only' );
$ids = []; preg_match_all( '/ id="([^"]+)"/', $h, $m ); check( count( $m[1] ) === count( array_unique( $m[1] ) ), 'no id twice on the Overview' );
check( 'http://example.test/dashboard/#tr-child-1' === press_reset( 1 ), 'a new password from the old page: back to the card' );
foreach ( [ 'overview' => 'http://example.test/dashboard/#tr-access-1', 'child' => 'http://example.test/dashboard/?tr_view=child&tr_kid=1', 'http://evil.test' => 'http://example.test/dashboard/#tr-child-1' ] as $back => $to ) {
	$_POST = [ 'tr_online_reset_student' => '1', 'tr_online_reset_nonce' => 'good', 'tr_app_back' => $back ]; $_SERVER['REQUEST_METHOD'] = 'POST'; $got = '';
	try { TR_Online::maybe_handle_password_reset(); } catch ( DieCalled $e ) { $got = $e->getMessage(); } $_POST = [];
	check( $to === $got, "a new password from '$back': back to where it was pressed" );
}
$T->done[ $kid ] = []; db()->t['wp_tr_students'][1]->status = 'withdrawn'; check( false === strpos( app_cards( app() )['Kid1'], 'lesson' ), 'stopped and nothing done: no bar' );
$T->done[ $kid ] = [ 21 => '1' ]; check( false !== strpos( app_cards( app() )['Kid1'], '1 of 3 lessons completed' ), 'stopped, but something was done: it stays' );

// ============================================================================
// 4. Only one's own
// ============================================================================
$mine = start( 1 ); pay( 1 ); $pw = $GLOBALS['PASSWORDS'][ child_id() ]; $token = TR_Child_Links::url_for( get_userdata( child_id() ) );
$other = family( 1 ); pay( 2 );
foreach ( [ [], [ 'tr_view' => 'children' ], [ 'tr_view' => 'payments' ], [ 'tr_view' => 'child', 'tr_kid' => '1' ], [ 'tr_view' => 'child', 'tr_kid' => '1 OR 1=1' ], [ 'tr_view' => 'profile' ], [ 'tr_view' => 'help' ] ] as $get ) { $h = app( $get ); check( false === strpos( $h, $pw ) && false === strpos( $h, $token ) && false === strpos( $h, 'tr_pay=1"' ) && false === strpos( $h, get_userdata( $mine )->user_email ), 'nothing of the first family for the second parent: ' . json_encode( $get ) ); }
check( 'My Children' === screen_of( app( [ 'tr_view' => 'child', 'tr_kid' => '1' ] ) ) && 'My Children' === screen_of( app( [ 'tr_view' => 'child' ] ) ) && 'My Children' === screen_of( app( [ 'tr_view' => 'child', 'tr_kid' => [ '2' ] ] ) ) && 'Kid1 Test' === screen_of( app( [ 'tr_view' => 'child', 'tr_kid' => '2' ] ) ), 'another family\'s child: just My children' );
$GLOBALS['ME'] = 0; foreach ( [ [], [ 'tr_view' => 'child', 'tr_kid' => '1' ], [ 'tr_view' => 'payments' ], [ 'tr_view' => 'profile' ] ] as $get ) { $h = app( $get ); check( false !== strpos( $h, 'LOGIN FORM' ) && false === strpos( $h, 'Kid1' ) && false === strpos( $h, '<nav' ) && false === strpos( $h, 'tn-parent-logout' ), 'signed out: the sign-in form only: ' . json_encode( $get ) ); }
$GLOBALS['ME'] = child_id(); $h = app( [ 'tr_view' => 'profile' ] ); check( 0 === strpos( words( main_of( $h ) ), 'You are signed in as Kid1. Sign in as parent' ) && false === strpos( $h, '<nav' ) && false === strpos( $h, $pw ), 'a child on this page: only "Sign in as parent"' );
$GLOBALS['ME'] = parent_account( 'nobody' ); $h = app(); check( false !== strpos( $h, 'could not find a Tangnest Robotics family' ) || false !== strpos( $h, 'There are no children on your account yet.' ), 'signed in without a family: a sentence, no tiles' ); check( [] === tiles( $h ), 'and no numbers' );

// ============================================================================
// 5. Payments
// ============================================================================
start( 1 ); $row = static fn() => words( explode( 'tr-app__rows', app( [ 'tr_view' => 'payments' ] ) )[1] ?? '' );
check( 1 === preg_match( '/Kid1 Online \(made up\) · 11 December 2026 47,500 RWF Pay now/', $row() ), 'to pay: child, course, date, amount, button' );
$i = db()->t['wp_tr_invoices'][1]; $i->status = 'paid'; $i->paid_at = '2026-12-12 10:00:00'; $i->payment_method = 'irembopay'; check( false !== strpos( $row(), 'Paid on 12 December 2026, online' ), 'paid online: the receipt line' );
$i->payment_method = 'cash'; check( false !== strpos( $row(), 'Paid on 12 December 2026, in cash' ), 'paid in cash' ); $i->payment_method = 'bank_transfer'; check( false !== strpos( $row(), ', bank transfer' ), 'another way' );
$i->payment_method = null; $i->paid_at = null; check( 1 === preg_match( '/47,500 RWF Paid FOOT|47,500 RWF Paid\s*$/', trim( explode( '</main>', $row() )[0] ) ) || false !== strpos( $row(), '47,500 RWF Paid' ) && false === strpos( $row(), 'Paid on' ), 'date and way not known: only "Paid"' );
$i->status = 'waived'; check( false !== strpos( $row(), 'No payment needed' ), 'fee dropped' ); $i->status = 'cancelled'; check( false !== strpos( $row(), 'Cancelled' ), 'cancelled' );
check( '1,234.50 RWF' === TR_App_Data::amount( 1234.5, 'RWF' ) && '1,234 RWF' === TR_App_Data::amount( 1234.0, 'RWF' ), 'amounts: cents only when there are any' );

// ============================================================================
// 6. Programme and camp families
// ============================================================================
site(); $f = programme_family(); foreach ( [ 'Jean', 'Kelly' ] as $n ) { db()->add( 'wp_tr_students', [ 'family_id' => $f, 'first_name' => $n, 'last_name' => 'Prog', 'status' => 'active', 'date_of_birth' => null ] ); }
bill( $f, 'paid', '85000.00', '2026-11-05', [ 'paid_at' => '2026-11-04 08:00:00', 'payment_method' => 'cash' ] ); bill( $f, 'pending' ); bill( $f, 'overdue', '85000.00', '2026-12-05' );
$h = app(); $t = tiles( $h ); check( '2 Both children are active on the platform.' === $t['Children enrolled'] && '170,000 RWF See payments' === $t['Amount due'] && ! isset( $t['Active courses'] ) && ! isset( $t['Still to pay'] ), 'programme: the tiles, no course tile' );
check( false !== strpos( words( $h ), 'Jean Prog Online (made up) Month 2 of' ) && false === strpos( $h, 'Child account access' ) && false === strpos( $h, 'View details' ) && false === strpos( $h, 'lessons' ), 'programme: today\'s cards; no child accounts, no lessons' );
/** The same words and links as the page before 0.16.0. */
$same = static function () use ( $f ): bool {
	$old = dashboard(); $kids = app( [ 'tr_view' => 'children' ] ); $money = app( [ 'tr_view' => 'payments' ] );
	preg_match_all( '#<(?:p|h3|span|a) class="(?:tr-dashboard__(?!notice|footer|add-child)|tr-badge|tr-payment-button)[^>]*>[^<]*#', $old, $m ); $missing = array_filter( array_diff( $m[0], [] ), static fn( $x ) => false === strpos( $kids . $money, $x ) );
	return count( $m[0] ) >= 4 && [] === $missing;
};
check( $same(), 'programme: every line, amount, status and button of the old page is there' );
db()->t['wp_tr_invoices'][2]->status = 'paid'; db()->t['wp_tr_invoices'][3]->status = 'paid'; check( 'Nothing to pay See payments' === tiles( app() )['Amount due'] && $same(), 'programme: up to date' );
$online = $GLOBALS['ME']; site(); $f = programme_family( 'camp' ); db()->add( 'wp_tr_students', [ 'family_id' => $f, 'first_name' => 'Lea', 'last_name' => 'Camp', 'status' => 'active', 'date_of_birth' => '2017-02-02' ] );
check( false !== strpos( app( [ 'tr_view' => 'payments' ] ), 'No invoice yet. Please contact Tangnest.' ), 'camp without an invoice' );
bill( $f, 'pending', '47500.00' ); check( '47,500 RWF Pay now One payment is open.' === tiles( app() )['Amount due'] && $same(), 'camp: to pay, and every line of the old page' );
db()->t['wp_tr_invoices'][1]->status = 'paid'; check( 'Nothing to pay See payments' === tiles( app() )['Amount due'] && $same(), 'camp: paid' );
db()->t['wp_tr_invoices'][1]->status = 'cancelled'; check( 'Nothing to pay See payments' === tiles( app() )['Amount due'], 'camp: cancelled is not to pay' );
$me = start( 1 ); $f = programme_family( 'programme', $me ); db()->add( 'wp_tr_students', [ 'family_id' => $f, 'first_name' => 'Jean', 'last_name' => 'Prog', 'status' => 'active', 'date_of_birth' => null ] ); bill( $f, 'pending' );
$h = app(); $t = tiles( $h ); check( '2 Both children are active on the platform.' === $t['Children enrolled'] && '132,500 RWF See payments' === $t['Still to pay'] && '0 0 of 1 child can open the course now' === $t['Active courses'] && false !== strpos( $h, '>Online course</h2>' ) && false !== strpos( $h, '>Robotics programme</h2>' ), 'both kinds: one sum, one count, two headings' );

// ============================================================================
// 7. The password email, Help
// ============================================================================
function ask_email( string $nonce = 'good' ): string { $_POST = [ TR_App::PASSWORD_ACTION => '1', 'tr_app_password_nonce' => $nonce ]; $_SERVER['REQUEST_METHOD'] = 'POST'; $to = ''; try { TR_App::maybe_send_password_email(); } catch ( DieCalled $e ) { $to = $e->getMessage(); } $_POST = []; return (string) strrchr( $to, '=' ); }
$me = start( 1 ); $u = get_userdata( $me ); $GLOBALS['PASSWORD_MAILS'] = []; $before = $GLOBALS['PASSWORDS'];
check( '' === ask_email( 'bad' ) && [] === $GLOBALS['PASSWORD_MAILS'], 'password email: not without the form\'s own key' );
check( '=pw_sent' === ask_email() && [ $u->user_login ] === $GLOBALS['PASSWORD_MAILS'] && $before === $GLOBALS['PASSWORDS'], 'password email: sent to the account; nothing is changed' );
check( '=pw_wait' === ask_email() && 1 === count( $GLOBALS['PASSWORD_MAILS'] ), 'password email: not again within 5 minutes' );
check( false !== strpos( app( [ 'tr_view' => 'profile', 'tr_note' => 'pw_sent' ] ), 'We sent an email to ' . $u->user_email ) && false === strpos( app( [ 'tr_note' => '<b>x' ] ), '<b>x' ), 'password email: the answer on the page' );
$GLOBALS['TRANSIENTS'] = []; $GLOBALS['MAIL_FAILS'] = new WP_Error( 'x' ); check( '=pw_fail' === ask_email() && [] === $GLOBALS['TRANSIENTS'], 'password email: failed, may be tried again' ); $GLOBALS['MAIL_FAILS'] = true; $GLOBALS['PASSWORD_MAILS'] = [];
$GLOBALS['ME'] = child_id(); check( '=pw_fail' === ask_email() && [] === $GLOBALS['PASSWORD_MAILS'], 'password email: never for a child\'s account' ); $GLOBALS['ME'] = 0; check( '' === ask_email() && [] === $GLOBALS['PASSWORD_MAILS'], 'password email: never signed out' ); $GLOBALS['ME'] = $me;
$h = app( [ 'tr_view' => 'profile' ] ); check( false !== strpos( $h, $u->user_email ) && false !== strpos( $h, get_user_meta( $me, 'phone_number' ) ) && 3 === substr_count( $h, '<form class="tr-app-form"' ) && false === strpos( $h, 'Soon' ), 'profile: email, phone and the three forms' );
$h = app( [ 'tr_view' => 'help' ] ); check( false === strpos( $h, 'Contact Tangnest<' ) && false === strpos( $h, 'wa.me' ) && false === strpos( $h, 'tel:' ) && false === strpos( $h, 'mailto:' ), 'help: nothing entered, no lines' );
$GLOBALS['OPTIONS'][ TR_App_Data::CONTACT_OPTION ] = [ 'whatsapp' => '+250788000111' ]; $h = app( [ 'tr_view' => 'help' ] ); check( false !== strpos( $h, 'https://wa.me/250788000111' ) && false === strpos( $h, 'tel:' ) && false === strpos( $h, 'mailto:' ), 'help: only what was entered' );
$GLOBALS['OPTIONS'][ TR_App_Data::CONTACT_OPTION ] = [ 'phone' => '+250 788 000 222', 'email' => 'help@example.test' ]; $h = app( [ 'tr_view' => 'help' ] ); check( false !== strpos( $h, 'tel:+250788000222' ) && false !== strpos( $h, 'mailto:help@example.test' ) && false === strpos( $h, 'wa.me' ), 'help: phone and email' );

// ============================================================================
// 8. Ways out: lost password, registration, the website, Help under the name
// ============================================================================
/** Link's words => [ address, whole tag ]. */
function links( string $h ): array { preg_match_all( '#<a\b([^>]*)>(.*?)</a>#s', $h, $m, PREG_SET_ORDER ); $o = []; foreach ( $m as $x ) { preg_match( '/href="([^"]*)"/', $x[1], $u ); $o[ words( $x[2] ) ] = [ html_entity_decode( $u[1] ), $x[1] ]; } return $o; }
$h = app(); $brand = links( explode( '</nav>', $h )[0] )['Tangnest STEM ACADEMY']; $under = links( explode( '</details>', explode( '<details class="tr-app__user"', $h )[1] )[0] ); $foot = links( explode( '</details>', explode( '<details class="tr-app__account"', $h )[1] )[0] );
check( 'http://example.test/' === $brand[0] && false !== strpos( $brand[1], 'title="Back to the website"' ), 'the brand in the menu goes to the website' );
check( [ 'Profile', 'Log out' ] === array_keys( $foot ) && 'http://example.test/dashboard/?tr_view=profile' === $foot['Profile'][0], 'at the bottom of the menu: Profile and Log out' );
check( [ 'My profile', 'Back to the website', 'Help', 'Log out' ] === array_keys( $under ), 'under the name: Help just above Log out' );
check( 'http://example.test/' === $under['Back to the website'][0] && 'http://example.test/dashboard/?tr_view=help' === $under['Help'][0], 'under the name: the website and Help open the right pages' );
check( ! isset( links( $h )['Lost your password?'] ) && ! isset( links( $h )['Enroll your child'] ), 'signed in: no sign-in links' );
$GLOBALS['ME'] = 0; $GLOBALS['PAGES'][77] = 'http://example.test/register/'; $o = $GLOBALS['OPTIONS'][ TR_Online::OPTION ] ?? [];
$enroll = static function ( array $set ) use ( $o ) { $GLOBALS['OPTIONS'][ TR_Online::OPTION ] = $set + $o; $h = app(); $to = links( $h )['Enroll your child'][0] ?? ''; check( ( '' !== $to ) === ( false !== strpos( words( $h ), 'New to Tangnest?' ) ), 'the question and its link come and go together' ); return $to; };
check( 'http://example.test/register/' === $enroll( [ 'enabled' => 1, 'page_id' => 77 ] ), 'signed out: Enroll your child opens the registration page' );
$l = links( app() ); check( 'http://example.test/wp-login.php?action=lostpassword&redirect_to=http%3A%2F%2Fexample.test%2Fdashboard%2F%3Ftr_note%3Dpw_asked' === $l['Lost your password?'][0], 'signed out: lost password, and back to the dashboard' );
check( 'http://example.test/' === $l['Back to the website'][0], 'signed out: back to the website' );
$sent = 'We sent you an email. Open it and choose your password.'; $plain = app();
check( false === strpos( $plain, $sent ) && false !== strpos( app( [ 'tr_note' => 'pw_asked' ] ), 'role="status">' . $sent . '</p>' ), 'signed out: after asking for the password email the card says so, not before' );
check( $plain === app( [ 'tr_note' => 'someone@example.test<b>' ] ) && $plain === app( [ 'tr_note' => [ 'pw_asked' ] ] ) && $plain === app( [ 'tr_note' => 'pw_sent' ] ), 'signed out: any other note changes nothing on the page' );
$GLOBALS['ME'] = $me; check( false === strpos( app( [ 'tr_note' => 'pw_asked' ] ), $sent ), 'signed in: that line is not shown' ); $GLOBALS['ME'] = 0;
check( '' === $enroll( [ 'enabled' => 1, 'page_id' => 0 ] ) && '' === $enroll( [ 'enabled' => 0, 'page_id' => 77 ] ), 'no registration page, or registration is off: no line' );
$GLOBALS['COURSE_STATUS'] = 'draft'; check( '' === $enroll( [ 'enabled' => 1, 'page_id' => 77 ] ), 'the registration page is not published: no line' ); unset( $GLOBALS['COURSE_STATUS'] );
$GLOBALS['ANSWERS']['tangnest_theme_enroll_url'] = 'http://example.test/enroll/'; check( 'http://example.test/enroll/' === $enroll( [ 'enabled' => 1, 'page_id' => 0 ] ) && 'http://example.test/register/' === $enroll( [ 'enabled' => 1, 'page_id' => 77 ] ), 'the theme\'s address only when there is no page of our own' );
$GLOBALS['ANSWERS']['tangnest_theme_enroll_url'] = false; check( '' === $enroll( [ 'enabled' => 1, 'page_id' => 0 ] ), 'the theme answers with something else: no line' );

// ============================================================================
// 9. v0.18.0: age, the child's picture, the picture slots, what is new
// ============================================================================
$me = start( 2 ); pay( 1 ); $kid = db()->t['wp_tr_students'][1];
check( false === strpos( app(), 'tr-app__age' ), 'no birth date: no age chip' );
$year = (int) substr( current_time( 'Y-m-d' ), 0, 4 ); $kid->date_of_birth = ( $year - 9 ) . '-01-01'; $h = app();
check( 1 === preg_match( '#<h3[^>]*>Kid1</h3>\s*<span class="tr-app__age[^"]*">Age 9</span>#', $h ) && 2 === substr_count( $h, 'Age 9<' ), 'a birth date: the age, on the card and in the access panel, for that child only' );
foreach ( [ 'tomorrow' => ( $year + 1 ) . '-01-01', 'not a date' => 'x', 'zero date' => '0000-00-00', 'a grown-up slip' => '1890-01-01' ] as $what => $date ) { $kid->date_of_birth = $date; check( false === strpos( app(), 'tr-app__age' ), "no age chip for: $what" ); }
$kid->date_of_birth = null;

/** The parent presses a picture. Returns where the page goes, or the refusal. */
$press = static function ( $student, $number, string $nonce = 'good' ): string { $_POST = [ 'tr_child_picture' => $student, 'tr_picture' => $number, 'tr_child_picture_nonce' => $nonce ]; $_SERVER['REQUEST_METHOD'] = 'POST'; $to = ''; try { TR_Child_Pictures::maybe_save(); } catch ( DieCalled $e ) { $to = $e->getMessage(); } $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; return $to; };
$h = app( [ 'tr_view' => 'child', 'tr_kid' => '1' ] ); check( false !== strpos( $h, 'Choose a picture' ) && 9 === substr_count( $h, 'name="tr_picture"' ), 'child\'s page: eight pictures and "none"' );
check( 'http://example.test/dashboard/?tr_view=child&tr_kid=1' === $press( '1', '4' ) && 4 === TR_Child_Pictures::chosen( 1 ) && 3 === TR_Child_Pictures::chosen( 2 ) && ! isset( $GLOBALS['OPTIONS'][ TR_Child_Pictures::OPTION ][2] ), 'the parent chooses: kept for that child only' );
$h = app(); check( false !== strpos( $h, 'assets/img/avatars/avatar-4.' ) && 1 === substr_count( app( [ 'tr_view' => 'children' ] ), 'avatars/avatar-4' ), 'and shown on the cards' );
foreach ( [ '9', '-1', 'x', '', [ '2' ], '4.5' ] as $bad ) { check( 0 === strpos( $press( '1', $bad ), 'die 403' ) && 4 === TR_Child_Pictures::chosen( 1 ), 'not a picture: ' . json_encode( $bad ) ); }
check( '' === $press( '1', '5', 'bad' ) && 4 === TR_Child_Pictures::chosen( 1 ), 'not without the form\'s own key' );
$GLOBALS['ME'] = 0; $press( '1', '5' ); check( 4 === TR_Child_Pictures::chosen( 1 ), 'signed out: nothing' );
$GLOBALS['ME'] = child_id(); check( 0 === strpos( $press( '1', '5' ), 'die 403' ) && 4 === TR_Child_Pictures::chosen( 1 ), 'the child\'s own account: refused' );
$GLOBALS['ME'] = family( 1 ); check( 0 === strpos( $press( '1', '5' ), 'die 403' ) && 4 === TR_Child_Pictures::chosen( 1 ), 'another family\'s child: refused' );
TR_Child_Pictures::save_for_family( 1, [ 1 => '7', 2 => '2', 3 => '3', 'x' => '1' ] ); check( [ 7, 2, 4 ] === array_map( [ 'TR_Child_Pictures', 'chosen' ], [ 1, 2, 3 ] ), 'staff: the children of that family, nobody else' );
TR_Child_Pictures::save_for_family( 1, [ 1 => '12', 2 => [ '1' ] ] ); TR_Child_Pictures::save_for_family( 1, 'x' ); check( [ 7, 2 ] === array_map( [ 'TR_Child_Pictures', 'chosen' ], [ 1, 2 ] ), 'staff: a wrong number changes nothing' );
$GLOBALS['ME'] = $me; $press( '1', '0' ); check( 0 === TR_Child_Pictures::chosen( 1 ) && false !== strpos( TR_App::avatar( db()->t['wp_tr_students'][1] ), '>K</span>' ), 'the first letter can still be chosen, and it stays' );

$types = [ 'png', 'webp', 'jpg', 'svg' ]; for ( $i = 1, $all = true; $i <= 8; $i++ ) { $all = $all && '' !== TR_Child_Pictures::url( $i ); } check( $all && '' === TR_Child_Pictures::url( 0 ) && '' === TR_Child_Pictures::url( 9 ), 'the eight pictures are in the plugin' );
$slot = 'test-slot-' . getmypid(); $dir = ROOT . 'assets/img/'; check( '' === TR_Child_Pictures::image_url( $slot, $types ), 'an empty slot: nothing' );
file_put_contents( $dir . $slot . '.svg', 'x' ); $svg = TR_Child_Pictures::image_url( $slot, $types ); file_put_contents( $dir . $slot . '.png', 'x' ); $png = TR_Child_Pictures::image_url( $slot, $types ); unlink( $dir . $slot . '.svg' ); unlink( $dir . $slot . '.png' );
check( false !== strpos( $svg, "$slot.svg?ver=" ) && false !== strpos( $png, "$slot.png?ver=" ), 'a slot: the drawn one, until a real picture is there' );
check( ( '' === TR_Child_Pictures::image_url( 'welcome-family', [ 'png', 'webp', 'jpg' ] ) ) === ( false !== strpos( TR_App::welcome_picture(), 'tr-app__robot' ) ), 'welcome strip: the robot until there is a family picture' );

$h = app(); check( false !== strpos( words( $h ), 'Welcome back, ' ) && false !== strpos( words( $h ), 'Your children\'s learning, progress and account details in one place.' ) && false !== strpos( words( $h ), 'View all children' ), 'the words of the new Overview' );
$T = $GLOBALS['TUTOR']; $T->contents[9] = []; $T->done = []; for ( $i = 1; $i <= 7; $i++ ) { $T->contents[9][] = lesson( 30 + $i, "Step $i" ); $T->done[ child_id() ][ 30 + $i ] = (string) ( 1765400000 + $i * 60 ); }
$h = app(); $list = explode( '</ul>', explode( 'class="tr-app__events"', $h )[1] ?? '' )[0]; check( 4 === substr_count( $list, '<li' ) && false !== strpos( words( $list ), 'Step 7' ) && false === strpos( words( $list ), 'Step 3' ) && 4 === preg_match_all( '#<(img|span) class="tr-app__(avatar |initial")#', $list ), 'recent activity: the newest four, each with the child\'s picture' );
start( 1 ); $h = app(); check( false === strpos( $h, 'tr-app__events' ) && false !== strpos( $h, 'Nothing yet. Finished lessons' ), 'recent activity: nothing yet, one sentence' );

// ============================================================================
// 10. v0.19.0: automatic pictures, pills, the parent's picture, test mode, the info tip
// ============================================================================
$GLOBALS['OPTIONS'][ TR_Child_Pictures::OPTION ] = [];
check( [ 2, 3, 8, 1, 2, 1 ] === array_map( [ 'TR_Child_Pictures', 'chosen' ], [ 1, 2, 7, 8, 9, 800 ] ), 'nobody chose: one of the eight, by the child\'s number' );
$seen = array_unique( array_map( [ 'TR_Child_Pictures', 'automatic' ], range( 1, 100 ) ) ); sort( $seen ); check( range( 1, 8 ) === $seen, 'all eight are used, and no other number' );
$GLOBALS['OPTIONS'][ TR_Child_Pictures::OPTION ] = [ 1 => 'x', 2 => 99, 3 => 0 ]; check( [ 2, 3, 0 ] === array_map( [ 'TR_Child_Pictures', 'chosen' ], [ 1, 2, 3 ] ), 'nonsense in the option: automatic; a saved 0: the letter' );
$GLOBALS['OPTIONS'][ TR_Child_Pictures::OPTION ] = []; TR_Child_Pictures::save_for_family( 1, [ 1 => '2' ] ); check( [] === $GLOBALS['OPTIONS'][ TR_Child_Pictures::OPTION ], 'staff save the family without touching the picture: it stays automatic' );

$kid = db()->t['wp_tr_students'][1]; $pill = static fn( string $state, array $kinds ) => TR_App::pill( TR_App_Data::badge( [ 'student' => $kid, 'state' => $state, 'money' => array_map( static fn( $k ) => [ 'kind' => $k ], $kinds ) ] ) );
foreach ( [ [ 'active', [ 'paid' ], 'ok', 'Paid' ], [ 'active', [ 'waived' ], 'ok', 'No payment needed' ], [ 'active', [ 'paid', 'due' ], 'pay', 'Payment pending' ], [ 'waiting', [ 'due' ], 'pay', 'Payment pending' ], [ 'paused', [ 'due' ], 'paused', 'Paused' ], [ 'closed', [], 'closed', 'Not open yet' ] ] as [ $state, $kinds, $colour, $word ] ) { $h = $pill( $state, $kinds ); check( 0 === strpos( $h, '<span class="tr-app__badge tr-app__badge--' . $colour . '">' ) && $word === words( $h ), "pill: $state, " . implode( ' and ', $kinds ) . ": $word" ); }
$kid->trial_ends_at = '2099-12-19 23:59:59'; $kid->trial_status = 'active'; $h = $pill( 'trial', [ 'due' ] ); check( false !== strpos( $h, 'badge--trial' ) && 'Trial until 19 December' === words( $h ), 'pill: a trial, with its date' );

$me = start( 1 ); $u = get_userdata( $me );
$press = static function ( $choice, string $nonce = 'good' ): string { $_POST = [ TR_Parent_Picture::ACTION => $choice, TR_Parent_Picture::NONCE => $nonce ]; $_SERVER['REQUEST_METHOD'] = 'POST'; $to = ''; try { TR_Parent_Picture::maybe_save(); } catch ( DieCalled $e ) { $to = $e->getMessage(); } $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; return $to; };
$h = app(); check( 2 <= substr_count( $h, 'assets/img/parent-portrait.png' ), 'the parent: the portrait, in the bar and in the menu' );
$h = app( [ 'tr_view' => 'profile' ] ); check( 10 === substr_count( $h, 'name="tr_parent_picture" value=' ) && 1 === preg_match( '#value="portrait" aria-pressed="true"#', $h ), 'My Profile: portrait, eight pictures and the letter to choose from' );
check( 'http://example.test/dashboard/?tr_view=profile' === $press( '5' ) && '5' === TR_Parent_Picture::chosen( $me ) && false !== strpos( app(), 'avatars/avatar-5.png' ) && false === strpos( app(), 'parent-portrait' ), 'the parent chooses a picture' );
$press( 'letter' ); check( false !== strpos( app(), '<span class="tr-app__initial" aria-hidden="true">' ) && false === strpos( app(), 'parent-portrait' ), 'the parent chooses the letter' );
foreach ( [ '9', '0', '', 'x', [ '1' ] ] as $bad ) { check( 0 === strpos( $press( $bad ), 'die 403' ) && 'letter' === TR_Parent_Picture::chosen( $me ), 'not a parent picture: ' . json_encode( $bad ) ); }
check( '' === $press( '1', 'bad' ) && 'letter' === TR_Parent_Picture::chosen( $me ), 'parent picture: not without the form\'s own key' );
$GLOBALS['ME'] = child_id(); check( 0 === strpos( $press( '1' ), 'die 403' ) && 'portrait' === TR_Parent_Picture::chosen( child_id() ), 'parent picture: not for a child\'s account' ); $GLOBALS['ME'] = $me; $press( 'portrait' );

$full = 'TEST MODE: made-up sentence.'; $GLOBALS['TEST_LABEL'] = "<p>$full</p>";
foreach ( [ 'overview', 'children', 'profile', 'help' ] as $v ) { $h = app( [ 'tr_view' => $v ] ); check( 1 === preg_match( '#class="tr-app__test" title="' . $full . '"#', $h ) && false === strpos( main_of( $h ), 'TEST MODE' ), "test mode on $v: the pill only" ); }
foreach ( [ [ 'tr_view' => 'payments' ], [ 'tr_add_child' => 'online' ] ] as $get ) { check( false !== strpos( main_of( app( $get ) ), $full ), 'test mode, where a payment starts: the whole sentence: ' . json_encode( $get ) ); }
$GLOBALS['TEST_LABEL'] = ''; check( false === strpos( app(), 'tr-app__test' ), 'not in test mode: no pill' );

pay( 1 ); $h = app(); preg_match( '#aria-describedby="(tr-tip-\d+)"#', $h, $m ); check( false !== strpos( $h, '<details class="tr-app__tip"><summary aria-label="' ) && 1 === substr_count( $h, 'id="' . ( $m[1] ?? 'x' ) . '"' ), 'the info tip: opens with a key or a finger, and belongs to the button' );
check( 1 === substr_count( $h, 'tr-dashboard__add-child' ), 'one child: "Add another child" beside the card' ); start( 2 ); check( false === strpos( app(), 'tr-dashboard__add-child' ), 'two children: the row is full' );
start( 2 ); foreach ( [ 1, 2 ] as $n ) { db()->t['wp_tr_students'][ $n ]->first_name = 'Ada'; } check( [ 'Ada Test' ] === array_keys( app_cards( app() ) ), 'two children with one first name: the whole names' );
$now = strtotime( current_time( 'mysql' ) ); check( [ 'Just now', '1 minute ago', '2 hours ago', '1 day ago', '6 days ago', date_i18n( 'j F Y', $now - 7 * 86400 ) ] === array_map( [ 'TR_App_Data', 'ago' ], [ $now, $now - 61, $now - 7300, $now - 90000, $now - 6 * 86400, $now - 7 * 86400 ] ), 'activity: how long ago' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
