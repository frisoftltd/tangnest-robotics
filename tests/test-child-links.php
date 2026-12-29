<?php
/**
 * Standalone test for v0.15.2: the one-card-per-child dashboard, the children's
 * sign-in links and the limits -- run directly with
 * `php tests/test-child-links.php`, no WordPress bootstrap. Exits non-zero on
 * any failure. The made-up site and its helpers are in online-site.php.
 */

require __DIR__ . '/online-site.php';

/** The visible words, tags out, one space between. */
function words( string $h ): string { return trim( preg_replace( '/\s+/', ' ', html_entity_decode( preg_replace( [ '#<script.*?</script>|<span class="tr-dashboard__login-both" hidden>.*?</span>#s', '#<[^>]*>#' ], ' ', $h ), ENT_QUOTES ) ) ); }
/** Child's first name => that card's words. */
function cards( string $h ): array { $o = []; foreach ( array_slice( explode( ' id="tr-child-', explode( 'tr-dashboard__add-child', $h )[0] ), 1 ) as $c ) { preg_match( '#<h3>(\S+)#', $c, $m ); $o[ $m[1] ] = words( '<x' . $c ); } return $o; }
function top( string $h ): string { return preg_match( '#<div class="tr-dashboard__summary">(.*?)</div>#s', $h, $m ) ? words( $m[1] ) : ''; }
function link_on( string $h ): string { return preg_match( '#tr-dashboard__open" href="([^"]*)"#', $h, $m ) ? html_entity_decode( $m[1] ) : ''; }
function token_of( string $url ): string { return substr( (string) strrchr( $url, '/' ), 1 ); }
/** Somebody opens a child link. Returns where they end up ('' = the page is shown as usual). */
function open_link( string $token, int $as = 0 ): string {
	$GLOBALS['ME'] = $as; $GLOBALS['SESSION'] = $as ? [] : null; $GLOBALS['LOGOUTS'] = $GLOBALS['COOKIES'] = []; $GLOBALS['QUERY'] = [ 'tr_child' => $token ]; $to = '';
	try { TR_Child_Links::maybe_open(); } catch ( DieCalled $e ) { $to = $e->getMessage(); }
	$GLOBALS['QUERY'] = []; return $to;
}
function same_parent( int $me ): string { $GLOBALS['ME'] = $me; return dashboard(); }
function reset_state(): void { $p = new ReflectionProperty( 'TR_Online', 'just_reset' ); $p->setAccessible( true ); $p->setValue( null, null ); }
const OLD    = 'http://example.test/dashboard/?tr_child_link=old';
const COURSE = 'http://example.test/dashboard/'; // get_permalink() of anything on the made-up site.
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$GLOBALS['OPTIONS'] = [];

// ============================================================================
// 1. Without the key: no link
// ============================================================================
start( 1 ); pay( 1 ); $h = dashboard();
check( '' === link_on( $h ) && false === strpos( $h, 'wa.me' ) && false === strpos( $h, 'Copy link' ) && '' === TR_Child_Links::url_for( get_userdata( child_id() ) ), 'no key: no link, and the three buttons are hidden' );
check( '' === get_user_meta( child_id(), TR_Child_Links::META_HASH ) && false !== strpos( cards( $h )['Kid1'], 'Get a new password' ), 'no key: nothing stored, "Get a new password" is still there' );
define( 'TR_CHILD_PASSWORD_KEY', base64_encode( random_bytes( 32 ) ) );

// ============================================================================
// 2. The cards and the line at the top
// ============================================================================
$me = start( 2 ); $h = dashboard(); $c = cards( $h );
check( 'You have 2 children. 85,000 RWF is still to pay. Pay now' === top( $h ), 'two children, one payment: the top line and its Pay now' );
check( 2 === substr_count( $h, ' id="tr-child-' ) && 2 === substr_count( $h, 'class="tr-dashboard__card"' ) && 1 === substr_count( $h, 'Kid1 Test' ), 'each child is on the page once' );
check( false !== strpos( $c['Kid1'], 'Waiting for payment' ) && false !== strpos( $c['Kid1'], 'To pay for Kid1 and Kid2: 85,000 RWF Pay now The course opens when you have paid.' ), 'shared payment: the first card has the amount for both and the button' );
check( false !== strpos( $c['Kid2'], "Included in Kid1's payment above." ) && false === strpos( $c['Kid2'], 'Pay now' ) && false === strpos( $c['Kid2'], 'RWF' ), 'shared payment: the other card points to it, no second amount or button' );
check( strpos( $c['Kid1'], 'To pay for' ) < strpos( $c['Kid1'], 'Username' ), 'something due: the money line is above the login box' );
check( '' === link_on( $h ) && false === strpos( $h, 'wa.me' ) && false === strpos( $h, 'Copy link' ) && '' === get_user_meta( child_id(), TR_Child_Links::META_HASH ), 'course closed: no link buttons, and no link is made' );
$seq = static function ( string $h, array $needles ): bool { $at = -1; foreach ( $needles as $n ) { $p = strpos( $h, $n ); if ( false === $p || $p <= $at ) { return false; } $at = $p; } return true; };
check( 1 === preg_match( '#<div class="tr-dashboard__child-head">\s*<span class="tr-dashboard__child-icon" aria-hidden="true">K</span>#', $h ), 'the circle with the first letter is the first thing in the card\'s head' );
pay( 1 ); $h = dashboard(); $c = cards( $h );
check( 'You have 2 children. Everything is paid. Courses are open.' === top( $h ), 'all paid: the top line, no button' );
check( 1 === preg_match( '/Paid\. Course: [^.]+ to [^.]+\./', $c['Kid1'] ) && false !== strpos( $c['Kid2'], 'Paid together with Kid1.' ) && 0 === strpos( substr( $c['Kid1'], strpos( $c['Kid1'], 'Kid1 Test' ) + 10 ), 'Active' ), 'all paid: Active, "Paid. Course: ..." and "Paid together with"' );
check( $seq( words( $h ), [ 'Username', 'Password', 'Copy username and password', 'Send the link to my child', 'Open the course', 'Opens in a new tab and signs this browser in as Kid1; to come back as parent, sign in again.', 'Copy link', 'Get a new password', 'Paid.' ] ), 'the login box is in the agreed order, the paid line below it' );
check( 1 === preg_match( '#</div>\s*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a></div>#', $h ), 'the "Add another child" tile is the last one in the same grid' );
foreach ( [ 'learning accounts', 'Course fee', 'tr-dashboard__due-card', 'tr-online-trial-banner', 'tr-dashboard__section-title', 'My details' ] as $gone ) { check( false === strpos( $h, $gone ), "gone from the online view: $gone" ); }
check( false !== strpos( $h, '<div class="tr-dashboard tr-dashboard--online">' ), 'the wide page is on for an online family' );
$plain = static fn( string $h ) => ! preg_match( '/invoice|credential|token/i', words( $h ) );
check( $plain( $h ), 'no system words on the page' );

start( 1 ); $h = dashboard(); check( 'You have 1 child. 47,500 RWF is still to pay. Pay now' === top( $h ) && $plain( $h ), 'one child: singular' );
TR_Invoices::edit_amount( 1, 40000, 'Goodwill' ); $h = dashboard(); check( 0 === strpos( top( $h ), 'You have 1 child. 40,000 RWF' ) && false !== strpos( cards( $h )['Kid1'], 'To pay for Kid1: 40,000 RWF' ), 'a staff discount shows in both amounts' );
a_minute_later(); page( yes( page( ask( 'Newkid' ) ), 'Newkid' ) ); open_tab(); $h = dashboard(); $c = cards( $h );
check( 'You have 2 children. 77,500 RWF is still to pay. See what to pay' === top( $h ) && false !== strpos( $h, 'href="#tr-child-1"' ) && 2 === substr_count( $h, '>Pay now</a>' ), 'two payments: the top button goes to the first card with a Pay button' );
pay( 1 ); $h = dashboard(); $c = cards( $h );
check( 'You have 2 children. 37,500 RWF is still to pay. Pay now' === top( $h ) && false !== strpos( $c['Kid1'], 'Active' ) && false !== strpos( $c['Newkid'], 'Waiting for payment' ) && false !== strpos( $c['Kid1'], 'Open the course' ) && false === strpos( $c['Newkid'], 'Open the course' ), 'one paid, one not: each card shows its own state and only the open one has the link' );
db()->t['wp_tr_students'][2]->status = 'withdrawn'; $h = dashboard(); $c = cards( $h );
check( false !== strpos( $c['Newkid'], 'Paused' ) && false !== strpos( $c['Newkid'], 'Pay now' ) && 0 === strpos( top( $h ), 'You have 1 child. 37,500 RWF' ), 'a withdrawn child: Paused, not counted, but what is still to pay does not disappear' );

start( 1 ); db()->t['wp_tr_invoices'][1]->status = 'waived'; $h = dashboard();
check( 'You have 1 child. Everything is paid.' === top( $h ) && false !== strpos( cards( $h )['Kid1'], 'Not open yet' ) && false !== strpos( cards( $h )['Kid1'], 'No payment needed. Tangnest will open the course.' ), 'fee dropped by staff, course not opened: no promise that it is open' );
update_user_meta( child_id(), TR_Online::META_ENROLLED_VIA, 1 ); $h = dashboard(); check( false !== strpos( cards( $h )['Kid1'], 'Active' ) && '' !== link_on( $h ), 'fee dropped after the course was opened: Active, with the link' );
db()->t['wp_tr_invoices'][1]->status = 'cancelled'; $h = dashboard(); check( 'You have 1 child.' === top( $h ) && false !== strpos( cards( $h )['Kid1'], 'This registration has been cancelled. Please contact Tangnest.' ), 'cancelled: said on the card' );
start( 1 ); $GLOBALS['OPTIONS'][ TR_Online::FAILURES_OPTION ] = [ 1 => [ 'time' => 'x', 'message' => 'made up' ] ]; db()->t['wp_tr_invoices'][1]->status = 'paid'; $h = dashboard();
check( false !== strpos( cards( $h )['Kid1'], 'We are fixing this' ) && false !== strpos( cards( $h )['Kid1'], 'Tangnest has been told and will fix it' ) && '' === link_on( $h ) && 'You have 1 child. Everything is paid.' === top( $h ), 'opening the course failed: said plainly, no link, no "Courses are open"' );

// Trials. "Today" on the made-up site is 11 December 2026.
site( [ 'trial_days' => 8 ] ); new TR_Child_Passwords(); $me = family( 2, true ); $h = dashboard(); $c = cards( $h );
check( 'Free trial until 19 December. Pay 85,000 RWF before then to keep the course. Pay now' === top( $h ) && false !== strpos( $c['Kid2'], 'Trial until 19 December' ), 'trial: until when, on top and on every card' );
check( '' !== link_on( $h ) && false !== strpos( $c['Kid1'], 'Pay now' ) && false === strpos( $c['Kid1'], 'The course opens when' ), 'trial: the course is open, so the link is there, next to Pay now' );
foreach ( db()->t['wp_tr_students'] as $s ) { $s->trial_ends_at = '2026-12-10 23:59:59'; } $h = dashboard(); check( 'The free trial is over. Pay 85,000 RWF now to keep the course. Pay now' === top( $h ) && false !== strpos( $h, '>Trial is over</span>' ), 'trial: the days between the end and the pause' );
foreach ( db()->t['wp_tr_students'] as $s ) { $s->trial_status = 'suspended'; } $h = dashboard(); check( 'The free trial is over. Pay 85,000 RWF to open the course again. Pay now' === top( $h ) && 2 === substr_count( $h, '>Paused</span>' ) && '' === link_on( $h ), 'trial over and unpaid: Paused, no link' );
start( 1 ); update_user_meta( $GLOBALS['ME'], TR_Online_Trials::META_DECLINED, 'cap' ); check( false !== strpos( dashboard(), 'places are full' ), 'why there is no trial: said while it matters' ); pay( 1 ); check( false === strpos( dashboard(), 'places are full' ), 'and gone once paid' );
start( 1 ); update_user_meta( $GLOBALS['ME'], TR_Online_Trials::META_DECLINED, 'phone' ); check( false === strpos( dashboard(), 'free trial' ), 'the line about the phone number is gone' );

// ============================================================================
// 3. The link: made, shown, stored
// ============================================================================
$me = start( 2 ); pay( 1 ); $kid = child_id(); $h = dashboard(); $url = link_on( $h ); $token = token_of( $url );
$OPTIONS_PRETTY = static function () { $GLOBALS['OPTIONS']['permalink_structure'] = '/%postname%/'; };
check( 1 === preg_match( '#^http://example\.test/dashboard/\?tr_child=[A-Za-z0-9_-]{22}$#', $url ), 'plain addresses: ?tr_child=<22 characters>' );
$OPTIONS_PRETTY(); $h = dashboard(); $url = link_on( $h ); $token = token_of( $url );
check( 1 === preg_match( '#^http://example\.test/p/c/[A-Za-z0-9_-]{22}$#', $url ), 'pretty addresses: /p/c/<22 characters>' );
check( $url === link_on( dashboard() ) && $url === link_on( dashboard() ), 'the same link on every visit' );
check( false !== strpos( $h, 'https://wa.me/?text=' . rawurlencode( "Hello Kid1! Tap this link to open your robotics course: $url Keep this link for yourself." ) ), 'WhatsApp: the agreed message with the link, no phone number' );
check( false !== strpos( $h, '<span class="tr-dashboard__login-both" hidden>' . $url . '</span><button type="button" class="tr-dashboard__text-button tr-dashboard__copy"' ), '"Copy link" copies the link' );
$links = []; foreach ( [ 0, 1 ] as $n ) { $links[] = TR_Child_Links::url_for( get_userdata( child_id( $n ) ) ); } check( $links[0] !== $links[1] && $links[0] === $url, 'every child has another link' );
$stored = json_encode( $GLOBALS['USERMETA'] ) . json_encode( db()->t ) . json_encode( $GLOBALS['OPTIONS'] ) . json_encode( $GLOBALS['TRANSIENTS'] ) . implode( '', $GLOBALS['LOG'] ) . json_encode( $GLOBALS['MAIL'] );
check( false === strpos( $stored, $token ) && false !== strpos( $stored, hash( 'sha256', $token ) ), 'stored: the hash only; the link is in no table, log or email' );
check( '2027-03-11' === get_user_meta( $kid, TR_Child_Links::META_EXPIRES ), 'good until 90 days from today' );
$callers = []; foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ROOT, FilesystemIterator::SKIP_DOTS ) ) as $f ) { $path = str_replace( '\\', '/', (string) $f ); if ( 'php' === $f->getExtension() && false === strpos( $path, '/tests/' ) && false !== strpos( file_get_contents( $path ), 'TR_Child_Links::url_for' ) ) { $callers[] = basename( $path ); } }
check( [ 'class-tr-online-cards.php' ] === $callers, 'only the parent dashboard card asks for a link: no staff screen, email or command' );

// ============================================================================
// 4. Opening it
// ============================================================================
check( COURSE === open_link( $token ) && $kid === $GLOBALS['ME'] && [ [ $kid, true, 90 * DAY_IN_SECONDS ] ] === $GLOBALS['COOKIES'], 'opens: this child is signed in, for 90 days on this device, and goes to the course' );
wp_set_auth_cookie( 5, true ); check( 14 * 86400 === end( $GLOBALS['COOKIES'] )[2], 'other sign-ins keep WordPress\'s own length' );
check( COURSE === open_link( $token, $me ) && $kid === $GLOBALS['ME'] && [ $me ] === $GLOBALS['LOGOUTS'], 'on the parent\'s phone: the parent is signed out, the child is in' );
check( COURSE === open_link( $token, $kid ) && [] === $GLOBALS['LOGOUTS'] && [] === $GLOBALS['COOKIES'], 'already signed in as this child: straight to the course' );
check( COURSE === open_link( $token, child_id( 1 ) ) && $kid === $GLOBALS['ME'], 'signed in as a brother or sister: changes to this child' );
$GLOBALS['ME'] = $kid; $h = dashboard();
check( 0 === strpos( words( $h ), 'You are signed in as Kid1. Sign in as parent' ) && false !== strpos( $h, 'http://example.test/logout?to=http://example.test/"' ) && false === strpos( $h, 'tr-dashboard__card' ) && false === strpos( $h, 'could not find' ), 'a child on the dashboard page: who they are and "Sign in as parent", nothing else' );
$staff = parent_account( 'teacher' ); $GLOBALS['USERS'][ $staff ]->role = 'editor';
check( 'http://example.test/dashboard/?tr_child_link=staff' === open_link( $token, $staff ) && $staff === $GLOBALS['ME'] && [] === $GLOBALS['COOKIES'], 'staff: their session is never replaced' );
$GLOBALS['PREVIEW'] = true; check( '' === open_link( $token ) && 0 === $GLOBALS['ME'], 'a chat app fetching a preview signs nobody in' ); $GLOBALS['PREVIEW'] = false;
foreach ( [ 'HTTP_SEC_PURPOSE' => 'prefetch;prerender', 'HTTP_PURPOSE' => 'prefetch', 'HTTP_X_MOZ' => 'prefetch' ] as $k => $v ) { $_SERVER[ $k ] = $v; check( '' === open_link( $token, $me ) && $me === $GLOBALS['ME'], "a browser loading ahead does not sign the parent out ($k)" ); unset( $_SERVER[ $k ] ); }

$works = static function () use ( $token ): bool { $r = open_link( $token ); $GLOBALS['TRANSIENTS'] = []; return COURSE === $r; };
$meta  = $GLOBALS['USERMETA'];
update_user_meta( $kid, TR_Child_Links::META_EXPIRES, '2026-12-11' ); check( $works() && '2027-03-11' === get_user_meta( $kid, TR_Child_Links::META_EXPIRES ), 'the last day still works, and opening it gives 90 new days' );
update_user_meta( $kid, TR_Child_Links::META_EXPIRES, '2026-12-10' ); check( ! $works() && OLD === open_link( $token ) && 0 === $GLOBALS['ME'], 'one day later it does not: back to the page with the message' );
check( $url === link_on( same_parent( $me ) ) && $works(), 'the parent opens the dashboard: the same link works again' );
$_GET['tr_child_link'] = 'old'; $GLOBALS['ME'] = 0; $h = dashboard(); check( false !== strpos( $h, 'This link does not work any more. Ask your parent to open the dashboard and send it again.' ) && false !== strpos( $h, 'LOGIN FORM' ), 'the message for the child' );
$_GET['tr_child_link'] = '<b>x'; check( false === strpos( dashboard(), '<b>x' ), 'anything else in that parameter shows nothing' ); $_GET = [];
foreach ( [ 'nothing', str_repeat( 'A', 22 ), $token . 'x', $token . "\n", strtolower( $token ), hash( 'sha256', $token ) ] as $bad ) { $r = open_link( $bad ); if ( sanitize_text_field( $bad ) !== $token ) { check( OLD === $r && 0 === $GLOBALS['ME'], 'wrong link refused: ' . json_encode( substr( $bad, 0, 24 ) === substr( $token, 0, 22 ) ? 'one character too many' : substr( $bad, 0, 8 ) . '...' ) ); } }
$GLOBALS['TRANSIENTS'] = [];

$s = db()->t['wp_tr_students'][1]; $f = db()->t['wp_tr_families'][1];
$s->status = 'withdrawn'; check( ! $works() && '' === TR_Child_Links::url_for( get_userdata( $kid ) ), 'withdrawn child: stops, and no new one is made' ); $s->status = 'active';
$f->status = 'completed'; check( ! $works(), 'closed family: stops' ); $f->status = 'active';
$s->wp_user_id = 999; check( ! $works(), 'child linked to another account: stops' ); $s->wp_user_id = $kid;
$GLOBALS['USERS'][ $kid ]->role = 'editor'; check( ! $works(), 'an account with staff rights: never by link' ); $GLOBALS['USERS'][ $kid ]->role = 'subscriber';
$row = db()->t['wp_tr_students'][1]; unset( db()->t['wp_tr_students'][1] ); check( ! $works(), 'child deleted: stops' ); db()->t['wp_tr_students'] = [ 1 => $row ] + db()->t['wp_tr_students'];
update_user_meta( $me, TR_Child_Links::META_HASH, hash( 'sha256', str_repeat( 'B', 22 ) ) ); update_user_meta( $me, TR_Child_Links::META_NONCE, 'x' ); update_user_meta( $me, TR_Child_Links::META_EXPIRES, '2030-01-01' );
check( OLD === open_link( str_repeat( 'B', 22 ) ) && 0 === $GLOBALS['ME'] && '' === TR_Child_Links::url_for( get_userdata( $me ) ), 'a parent account can never be opened by a child link' );
update_user_meta( $kid, TR_Child_Links::META_HASH, hash( 'sha256', str_repeat( 'C', 22 ) ) ); check( OLD === open_link( str_repeat( 'C', 22 ) ), 'a hash written into the database by hand opens nothing without the key' );
$GLOBALS['USERMETA'] = $meta; $GLOBALS['TRANSIENTS'] = []; check( $works(), 'control: everything back in place, the link works' );
update_user_meta( $kid, TR_Child_Links::META_NONCE, 'from another key' ); check( ! $works() && $url !== link_on( same_parent( $me ) ), 'another key: the old link stops and the dashboard makes a new one' );

// Stopped on purpose.
$me = start( 2 ); $OPTIONS_PRETTY(); pay( 1 ); $kid = child_id(); $a = token_of( link_on( dashboard() ) ); $b = token_of( TR_Child_Links::url_for( get_userdata( child_id( 1 ) ) ) ); $GLOBALS['SIGNED_OUT'] = [];
press_reset( 1 ); check( OLD === open_link( $a ) && [ $kid ] === $GLOBALS['SIGNED_OUT'] && COURSE === open_link( $b ), '"Get a new password": the old link stops, the child is signed out, the other child is not touched' );
$h = same_parent( $me ); check( $a !== token_of( link_on( $h ) ) && COURSE === open_link( token_of( link_on( $h ) ) ), 'and the card has a new link that works' );
$a = token_of( link_on( same_parent( $me ) ) ); $pw = $GLOBALS['PASSWORDS']; $GLOBALS['SIGNED_OUT'] = [];
check( 2 === TR_Child_Links::stop_family( TR_Families::get( 1 ), 1 ) && OLD === open_link( $a ) && OLD === open_link( $b ) && [ $kid, child_id( 1 ) ] === $GLOBALS['SIGNED_OUT'] && $pw === $GLOBALS['PASSWORDS'], 'staff stop all links of a family: both stop, both signed out, passwords unchanged' );
$e = rows( 'family_events' ); check( 'child_links_stopped' === end( $e )->event_type, 'and it is in the family\'s history' );
check( 2 === count( array_filter( [ 0, 1 ], static fn( $n ) => ! in_array( token_of( TR_Child_Links::url_for( get_userdata( child_id( $n ) ) ) ), [ $a, $b ], true ) ) ), 'the parent then gets new ones' );

// ============================================================================
// 5. Limits
// ============================================================================
$token = token_of( TR_Child_Links::url_for( get_userdata( $kid ) ) ); $GLOBALS['TRANSIENTS'] = []; $r = [];
for ( $i = 1; $i <= 31; $i++ ) { $r[] = open_link( sprintf( 'wrong%017d', $i ) ); }
check( OLD === $r[28] && 0 === strpos( $r[29], 'die 429 This link does not work any more.' ) && 0 === strpos( $r[30], 'die 429' ), 'wrong links: from the 30th on, a bare answer' );
check( COURSE === open_link( $token ), 'a correct link from the same address still works' );
check( ! TR_Access_Tokens::is_rate_limited(), 'the parents\' access links are not blocked by it' );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10'; check( OLD === open_link( 'x' ), 'another address is not affected' );

/** As wp_authenticate(): the password check, the filter, then 'wp_login_failed'. Returns 'in', 'wrong' or 'wait'. */
function sign_in_as( string $name, string $password ): string {
	$u = get_user_by( 'login', $name ) ?: get_user_by( 'email', $name );
	$r = TR_Child_Links::hold_back( $u && wp_check_password( $password, $u->user_pass ) ? $u : new WP_Error( 'incorrect_password' ), $name );
	if ( $r instanceof WP_User ) { return 'in'; }
	TR_Child_Links::count_wrong_password( $name, $r ); return TR_Child_Links::WAIT_CODE === $r->get_error_code() ? 'wait' : 'wrong';
}
function later( int $id, int $seconds ): void { $GLOBALS['TRANSIENTS'][ 'tr_cpw_' . $id ]['until'] -= $seconds; }
$login = get_userdata( $kid )->user_login; $pw = $GLOBALS['PASSWORDS'][ $kid ];
$five = static function () use ( $login ) { $o = []; for ( $i = 0; $i < 5; $i++ ) { $o[] = sign_in_as( $login, "bad$i" ); } return array_unique( $o ); };
for ( $i = 0; $i < 4; $i++ ) { sign_in_as( $login, 'bad' ); } check( 'in' === sign_in_as( $login, $pw ) && 'wrong' === sign_in_as( $login, 'bad' ), 'passwords: four wrong ones, then the right one, starts the count again' );
$GLOBALS['TRANSIENTS'] = [];
check( [ 'wrong' ] === $five() && 'wait' === sign_in_as( $login, $pw ) && 'wait' === sign_in_as( get_userdata( $kid )->user_email, $pw ), 'passwords: after five wrong ones even the right one has to wait, by username or email' );
check( COURSE === open_link( $token ), 'the link still works while waiting' );
later( $kid, 899 ); check( 'wait' === sign_in_as( $login, $pw ), 'not yet after 14:59' ); later( $kid, 2 ); check( 'in' === sign_in_as( $login, $pw ), 'after 15 minutes the right one works' );
$GLOBALS['TRANSIENTS'] = []; for ( $i = 0; $i < 4; $i++ ) { $five(); if ( $i < 3 ) { later( $kid, 901 ); } }
check( strtotime( '2026-12-12 00:00:00 UTC' ) === $GLOBALS['TRANSIENTS'][ 'tr_cpw_' . $kid ]['until'], 'passwords: after 20 wrong ones in a day the wait ends at midnight' );
$GLOBALS['TRANSIENTS'][ 'tr_cpw_' . $kid ]['until'] = time() + 3600; // The made-up site's clock stands still on 11 December.
check( 'wait' === sign_in_as( $login, $pw ) && false !== strpos( TR_Child_Links::hold_back( null, $login )->get_error_message(), 'tomorrow' ), 'passwords: until then the right one waits too, and the message says tomorrow' );
$GLOBALS['TRANSIENTS'][ 'tr_cpw_' . $kid ]['day'] = '2026-12-10'; $GLOBALS['TRANSIENTS'][ 'tr_cpw_' . $kid ]['until'] = time() - 1; check( 'wrong' === sign_in_as( $login, 'bad' ) && 'in' === sign_in_as( $login, $pw ), 'the next day the count starts again' );
$GLOBALS['TRANSIENTS'] = []; $five(); $GLOBALS['ME'] = $me; press_reset( 1 ); check( 'in' === sign_in_as( $login, $GLOBALS['PASSWORDS'][ $kid ] ), '"Get a new password" ends the wait' );
$GLOBALS['TRANSIENTS'] = []; $p = get_userdata( $me ); for ( $i = 0; $i < 25; $i++ ) { sign_in_as( $p->user_login, 'bad' ); sign_in_as( 'teacher', 'bad' ); sign_in_as( 'nobody', 'bad' ); }
check( 'in' === sign_in_as( $p->user_login, $GLOBALS['PASSWORDS'][ $me ] ) && [] === $GLOBALS['TRANSIENTS'], 'parents, staff and unknown names are not counted' );

// ============================================================================
// 6. Only one's own, and the other families
// ============================================================================
start( 1 ); $OPTIONS_PRETTY(); pay( 1 ); $mine = link_on( dashboard() ); family( 1 ); pay( 2 ); $h = dashboard();
check( '' !== link_on( $h ) && $mine !== link_on( $h ) && false === strpos( $h, token_of( $mine ) ), 'another parent sees only their own child\'s link' );
$row = db()->t['wp_tr_students'][2]; $own = $row->wp_user_id; $row->wp_user_id = child_id(); $h = dashboard(); check( '' === link_on( $h ) && false === strpos( $h, 'wa.me' ) && false === strpos( $h, 'tr_online_reset_student' ), 'an account of another family linked by mistake: no link, no reset' ); $row->wp_user_id = $own;
$GLOBALS['ME'] = 0; check( false === strpos( dashboard(), '/p/c/' ), 'signed out: no link' );
TR_Child_Links::register_rewrite(); $rule = end( $GLOBALS['REWRITES'] ); check( 1 === preg_match( '#' . $rule[0] . '#', 'p/c/' . $token ) && 0 === preg_match( '#' . $rule[0] . '#', 'p/' . $token ), 'the address rule matches child links and not the parents\' access links' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
