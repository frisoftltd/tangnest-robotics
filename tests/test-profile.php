<?php
/**
 * Standalone test for v0.18.1: the parent changes phone, password and email on
 * the Profile screen; Log out; the course opens in a new tab. Run directly with
 * `php tests/test-profile.php`, no WordPress bootstrap. Exits non-zero on any
 * failure. The made-up site is in online-site.php.
 */

require __DIR__ . '/online-site.php';

function language_attributes() {} function bloginfo( $x ) {} function current_theme_supports( $x ) { return true; } function wp_head() {} function wp_footer() {}
define( 'TR_CHILD_PASSWORD_KEY', base64_encode( random_bytes( 32 ) ) );

function forget_errors(): void { foreach ( [ 'errors', 'typed' ] as $n ) { $p = new ReflectionProperty( 'TR_Profile', $n ); $p->setAccessible( true ); $p->setValue( null, [] ); } }
function see( array $get = [ 'tr_view' => 'profile' ] ): string { open_tab(); $_GET = $get; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; ob_start(); include ROOT . 'templates/app/shell.php'; $h = ob_get_clean(); $_GET = []; return $h; }
function text_of( string $h ): string { return trim( preg_replace( '/\s+/', ' ', html_entity_decode( preg_replace( '#<script.*?</script>|<[^>]*>#s', ' ', $h ), ENT_QUOTES ) ) ); }
/** Sends one of the forms. The note of the redirect, or '' when the page comes back with errors. */
function send_form( string $what, array $fields = [], string $nonce = 'good' ): string {
	forget_errors(); $_POST = $fields + [ 'tr_profile' => $what, 'tr_profile_nonce' => $nonce ]; $_SERVER['REQUEST_METHOD'] = 'POST'; $to = '';
	try { TR_Profile::maybe_save(); } catch ( DieCalled $e ) { $to = '' === $e->getMessage() ? 'stopped' : ltrim( (string) strrchr( $to = $e->getMessage(), '=' ), '=' ); }
	$_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; return $to;
}
function open_mail( string $value ): string { $_GET = [ 'tr_email_ok' => $value ]; $to = ''; try { TR_Profile::maybe_confirm_email(); } catch ( DieCalled $e ) { $to = $e->getMessage(); } $_GET = []; return $to; }
function link_in( string $to ): string { foreach ( array_reverse( $GLOBALS['MAIL'] ) as $m ) { if ( $to === $m[0] && preg_match( '/tr_email_ok=([0-9a-f-]+)/', $m[2], $x ) ) { return $x[1]; } } return ''; }
function mails_to( string $to ): array { return array_column( array_filter( $GLOBALS['MAIL'], static fn( $m ) => $to === $m[0] ), 1 ); }
function events( string $type ): array { return array_values( array_filter( rows( 'family_events' ), static fn( $e ) => $type === $e->event_type ) ); }
const RIGHT = 'my old password';
/** A parent with one child, signed in with a password. */
function signed_in(): int { $me = start( 1 ); new TR_Profile(); wp_set_password( RIGHT, $me ); $GLOBALS['SESSION'] = []; $GLOBALS['MAIL'] = $GLOBALS['COOKIES'] = $GLOBALS['SIGNED_OUT'] = []; $GLOBALS['AUTH'] = false; return $me; }
$tries = static function (): void { $GLOBALS['TRANSIENTS'] = []; };

// ============================================================================
// 1. Phone
// ============================================================================
$me = signed_in(); $old = get_user_meta( $me, 'phone_number' );
check( 'phone_ok' === send_form( 'phone', [ 'tr_phone' => ' +250 788 555 111 ' ] ) && '+250788555111' === get_user_meta( $me, 'phone_number' ), 'phone: saved at once, in the plugin\'s own form' );
$e = events( 'phone_changed' ); check( 1 === count( $e ) && [ $old, '+250788555111', (string) $me ] === [ $e[0]->old_value, $e[0]->new_value, (string) $e[0]->recorded_by ], 'phone: one line in the family history, by the parent' );
check( 'phone_ok' === send_form( 'phone', [ 'tr_phone' => '+250788555111' ] ) && 1 === count( events( 'phone_changed' ) ), 'phone: the same number again is no change' );
foreach ( [ '0788555222', 'abc', '', '+0788555222' ] as $bad ) { check( '' === send_form( 'phone', [ 'tr_phone' => $bad ] ) && '+250788555111' === get_user_meta( $me, 'phone_number' ) && false !== strpos( $h = see(), 'Phone must be the full international number' ) && false !== strpos( $h, 'value="' . $bad . '"' ), 'phone refused, and what was typed stays: "' . $bad . '"' ); }
check( 'stopped' === send_form( 'phone', [ 'tr_phone' => '+250788555333' ], 'bad' ) && '+250788555111' === get_user_meta( $me, 'phone_number' ), 'phone: not without the form\'s own key' );
check( '' === send_form( 'phone', [ 'tr_phone' => [ '+250788555333' ] ] ) && '' === send_form( 'other' ), 'phone: a list instead of a text, and an unknown form: nothing' );
forget_errors();

// ============================================================================
// 2. Password
// ============================================================================
$me = signed_in(); $u = get_userdata( $me ); $new = 'a new secret';
$form = static fn( string $now, string $a, ?string $b = null ) => send_form( 'password', [ 'tr_current' => $now, 'tr_new' => $a, 'tr_again' => $b ?? $a ] );
check( '' === $form( RIGHT, 'short12' ) && false !== strpos( see(), 'needs at least 8 characters' ) && '' === $form( RIGHT, $new, 'other secret' ) && false !== strpos( see(), 'are not the same' ) && [] === $GLOBALS['TRANSIENTS'], 'password: too short, or not twice the same (does not count as a try)' );
check( '' === $form( 'wrong', $new ) && false !== strpos( $h = see(), 'This is not your current password.' ) && RIGHT === $GLOBALS['PASSWORDS'][ $me ], 'password: a wrong current password changes nothing' );
check( false === strpos( $h, $new ) && false === strpos( json_encode( $GLOBALS['LOG'] ), $new ), 'password: never back on the page or in the log' );
check( 'pass_ok' === $form( RIGHT, $new ) && $new === $GLOBALS['PASSWORDS'][ $me ], 'password: changed' );
check( [ $me ] === $GLOBALS['SIGNED_OUT'] && [ [ $me, false ] ] === array_map( static fn( $c ) => array_slice( $c, 0, 2 ), $GLOBALS['COOKIES'] ), 'password: signed in here, signed out everywhere else' );
check( [ 'Your Tangnest password was changed' ] === mails_to( $u->user_email ) && false === strpos( json_encode( $GLOBALS['MAIL'] ), $new ), 'password: the email notice, without the password' );
$e = events( 'password_changed' ); check( 1 === count( $e ) && '' === (string) $e[0]->old_value && '' === (string) $e[0]->new_value, 'password: one line in the history, without any password' );
$GLOBALS['AUTH'] = [ 'expiration' => time() + 14 * DAY_IN_SECONDS ]; $GLOBALS['COOKIES'] = []; $form( $new, RIGHT ); check( true === $GLOBALS['COOKIES'][0][1], 'password: "Remember me" stays as it was' );

$tries(); for ( $i = 1; $i <= 5; $i++ ) { $form( 'wrong', $new ); } check( '' === $form( RIGHT, $new ) && RIGHT === $GLOBALS['PASSWORDS'][ $me ] && false !== strpos( see(), 'Too many tries. Please wait 15 minutes' ), 'password: after 5 tries also the right one has to wait' );
check( '' === send_form( 'email', [ 'tr_email' => 'x@example.test', 'tr_current' => RIGHT ] ) && null === TR_Profile::pending( $me ), 'the email form counts with it' );
$k = TR_Profile::TRIES_KEY . $me; $GLOBALS['TRANSIENTS'][ $k ]['until'] = time() - 1; check( 'pass_ok' === $form( RIGHT, $new ), '15 minutes later it works again' );
$tries(); $q = 'it\\\'s a "secret"'; check( 'pass_ok' === $form( $new, $q ) && $q === $GLOBALS['PASSWORDS'][ $me ] && 'pass_ok' === $form( $q, RIGHT ), 'password: quotes are kept as WordPress\'s own sign-in form sends them' );

// ============================================================================
// 3. Email
// ============================================================================
$me = signed_in(); $u = get_userdata( $me ); $old = $u->user_email; $to = 'new-address@example.test';
$ask = static fn( string $mail, string $pw = RIGHT ) => send_form( 'email', [ 'tr_email' => $mail, 'tr_current' => $pw ] );
check( '' === $ask( 'no address' ) && '' === $ask( strtoupper( $old ) ) && [] === $GLOBALS['TRANSIENTS'] && '' === $ask( $to, 'wrong' ) && null === TR_Profile::pending( $me ) && [] === $GLOBALS['MAIL'], 'email: a bad address, the same one or a wrong password: nothing is sent' );
$other = parent_account( 'other' ); check( '' === $ask( 'other@example.test' ) && '' === $ask( 'kid@child.invalid' ) && [] === $GLOBALS['MAIL'], 'email: one that somebody else has, or a child\'s made-up one: refused' );
$tries(); check( 'mail_wait' === $ask( $to ) && $old === get_userdata( $me )->user_email, 'email: asked for, not changed yet' );
check( [ 'Confirm your new email address — Tangnest' ] === mails_to( $to ) && [ 'Your Tangnest email address is about to change' ] === mails_to( $old ), 'email: the link to the new address, a notice to the old one' );
$code = link_in( $to ); $token = explode( '-', $code )[1] ?? ''; check( 32 === strlen( $token ) && false === strpos( json_encode( $GLOBALS['USERMETA'][ $me ] ), $token ) && '' === link_in( $old ) && false === strpos( json_encode( $GLOBALS['LOG'] ), $token ), 'email: only a hash of the token is stored; the old address and the log do not get it' );
$h = see(); check( false !== strpos( text_of( $h ), 'Waiting for confirmation of ' . $to ) && false !== strpos( $h, 'value="email_cancel"' ) && false === strpos( $h, 'name="tr_email"' ), 'profile: waiting, with "Cancel"' );
check( false !== strpos( open_mail( $me . '-' . str_repeat( '0', 32 ) ), 'mail_bad' ) && false !== strpos( open_mail( $other . '-' . $token ), 'mail_bad' ) && false !== strpos( open_mail( "' OR 1=1" ), 'mail_bad' ) && $old === get_userdata( $me )->user_email, 'email: a wrong link does nothing' );
$GLOBALS['PREVIEW'] = true; check( '' === open_mail( $code ) && $old === get_userdata( $me )->user_email, 'email: a chat app that looks at the link does not confirm it' ); $GLOBALS['PREVIEW'] = false;
$GLOBALS['ME'] = 0; check( 'http://example.test/dashboard/?tr_note=mail_ok' === open_mail( $code ) && $to === get_userdata( $me )->user_email && 0 === $GLOBALS['ME'] && [] === $GLOBALS['COOKIES'], 'email: the link works signed out, and signs nobody in' );
check( false !== strpos( text_of( see( [ 'tr_note' => 'mail_ok' ] ) ), 'Your new email address is confirmed.' ), 'email: the answer above the sign-in form' );
$e = events( 'email_changed' ); check( 1 === count( $e ) && [ $old, $to ] === [ $e[0]->old_value, $e[0]->new_value ], 'email: one line in the history' );
check( false !== strpos( open_mail( $code ), 'mail_bad' ), 'email: the link works once' );
$GLOBALS['ME'] = $me; $tries(); $ask( $old ); $code = link_in( $old ); check( 'mail_cancel' === send_form( 'email_cancel' ) && null === TR_Profile::pending( $me ) && false !== strpos( open_mail( $code ), 'mail_bad' ) && $to === get_userdata( $me )->user_email, 'email: cancelled, the link is dead' );
$tries(); $ask( $old ); $code = link_in( $old ); $GLOBALS['USERMETA'][ $me ]['tr_email_change']['expires'] = time() - 1; check( false !== strpos( open_mail( $code ), 'mail_bad' ) && false === strpos( see(), 'Waiting for confirmation' ), 'email: over after 24 hours' );
$ask( $old ); check( abs( $GLOBALS['USERMETA'][ $me ]['tr_email_change']['expires'] - time() - 86400 ) < 5, 'email: 24 hours exactly' );
$code = link_in( $old ); get_userdata( $other )->user_email = $old; check( false !== strpos( open_mail( $code ), 'mail_bad' ) && $to === get_userdata( $me )->user_email, 'email: somebody took the address meanwhile: no change' ); get_userdata( $other )->user_email = 'other@example.test';
$tries(); $ask( $old ); wp_set_password( 'from a reset email', $me ); check( null === TR_Profile::pending( $me ), 'a new password ends a waiting email change' );

// ============================================================================
// 4. Who may
// ============================================================================
$me = signed_in(); $phone = get_user_meta( $me, 'phone_number' ); $GLOBALS['SESSION'] = [ 'tr_access_link' => 1 ];
$h = see(); check( 3 === substr_count( $h, 'Sign in with your password to change this.' ) && 3 === substr_count( $h, '<fieldset disabled>' ) && false === strpos( $h, 'tr_profile_nonce' ), 'through an access link: three forms, read only, with the line' );
check( false !== strpos( $h, 'Reset password' ), 'through an access link: a password can still be asked for by email' );
foreach ( [ 'phone' => [ 'tr_phone' => '+250788555999' ], 'password' => [ 'tr_current' => RIGHT, 'tr_new' => 'a new secret', 'tr_again' => 'a new secret' ], 'email' => [ 'tr_email' => 'z@example.test', 'tr_current' => RIGHT ], 'email_cancel' => [] ] as $what => $f ) { check( 'edit_no' === send_form( $what, $f ), "through an access link: refused also when it is sent by hand ($what)" ); }
check( $phone === get_user_meta( $me, 'phone_number' ) && RIGHT === $GLOBALS['PASSWORDS'][ $me ] && [] === $GLOBALS['MAIL'] && [] === $GLOBALS['TRANSIENTS'], 'nothing was changed or sent' );
$GLOBALS['SESSION'] = []; $kid = child_id(); $kid_pw = $GLOBALS['PASSWORDS'][ $kid ]; $GLOBALS['ME'] = $kid; check( 'edit_no' === send_form( 'password', [ 'tr_current' => $kid_pw, 'tr_new' => 'a new secret', 'tr_again' => 'a new secret' ] ) && $kid_pw === $GLOBALS['PASSWORDS'][ $kid ] && false === strpos( see(), 'tr-app-form' ), 'a child\'s account: no forms, and nothing is changed' );
$GLOBALS['ME'] = parent_account( 'nobody' ); check( 'edit_no' === send_form( 'phone', [ 'tr_phone' => '+250788555999' ] ) && false === strpos( $h = see(), 'tr-app-form' ) && false !== strpos( $h, 'please contact Tangnest' ), 'an account without a family: no forms' );
$GLOBALS['ME'] = 0; check( '' === send_form( 'phone', [ 'tr_phone' => '+250788555999' ] ), 'signed out: nothing' );
$GLOBALS['ME'] = $me; $h = see( [] ); check( 3 === preg_match_all( '#<a class="tr-app__btn tr-app__btn--second" href="http://example.test/dashboard/\?tr_view=profile\#tr-(email|phone|password)" aria-label="Edit [a-z ]+">Edit</a>#', $h ) && false === strpos( $h, 'tr-app-form' ), 'overview: "Edit" leads to the Profile' );

// ============================================================================
// 5. Log out, and the course in a new tab
// ============================================================================
$out = 'http://example.test/logout?to=http://example.test/"'; $h = see(); check( 2 === substr_count( $h, $out ) && 2 === substr_count( $h, 'http://example.test/logout?to=' ), 'Log out: twice, to the home page' );
$GLOBALS['ME'] = child_id(); check( 1 === substr_count( $h = see( [] ), $out ) && 1 === substr_count( $h, 'http://example.test/logout?to=' ), '"Sign in as parent" logs out to the home page' );
$GLOBALS['ME'] = 0; check( false !== strpos( see( [] ), 'LOGIN FORM' ), 'the dashboard\'s address, signed out: the sign-in card' );
$GLOBALS['ME'] = $me; pay( 1 ); $hint = 'Opens in a new tab and signs this browser in as Kid1; to come back as parent, sign in again.';
foreach ( [ [], [ 'tr_view' => 'children' ], [ 'tr_view' => 'child', 'tr_kid' => '1' ] ] as $get ) { $h = see( $get ); preg_match_all( '#<a class="tr-app__btn tr-app__open"[^>]*>#', $h, $m ); check( count( $m[0] ) > 0 && [ 'target="_blank" rel="nofollow noopener"' ] === array_values( array_unique( array_map( static fn( $a ) => preg_match( '/target="[^"]*" rel="[^"]*"/', $a, $x ) ? $x[0] : '', $m[0] ) ) ) && count( $m[0] ) === substr_count( text_of( $h ), $hint ), 'the course opens in a new tab, with the hint: ' . json_encode( $get ) ); }

// ============================================================================
// 6. A password through the access link (v0.19.1)
// ============================================================================
$NEW = 'my first secret'; $line = 'Sign in with your password to change this.'; $set = static fn( int $id ) => (string) get_user_meta( $id, TR_Profile::META_SET );
/** A parent who never chose a password, here through an access link. */
$by_link = static function (): int { $me = signed_in(); unset( $GLOBALS['USERMETA'][ $me ][ TR_Profile::META_SET ] ); $GLOBALS['SESSION'] = [ 'tr_access_link' => 1 ]; $GLOBALS['AUTH'] = [ 'expiration' => time() + 14 * DAY_IN_SECONDS ]; $GLOBALS['TRANSIENTS'] = []; return $me; };
$create = static fn( string $a, ?string $b = null, string $nonce = 'good' ) => send_form( 'create', [ 'tr_new' => $a, 'tr_again' => $b ?? $a ], $nonce );

$me = $by_link(); $u = get_userdata( $me ); $h = see(); $t = text_of( $h );
check( false !== strpos( $t, 'Create a password' ) && 1 === substr_count( $h, 'value="create"' ) && 1 === substr_count( $h, 'name="tr_new"' ) && 1 === substr_count( $h, 'name="tr_again"' ), 'link, no password yet: the form is there, once' );
check( 2 === substr_count( $h, '<fieldset disabled>' ) && 2 === substr_count( $h, $line ) && false === strpos( $t, 'Change your password' ) && 1 === substr_count( $h, 'name="tr_current"' ), 'link, no password yet: phone and email stay read only, and no current password is asked for' );
foreach ( [ 'phone' => [ 'tr_phone' => '+250788555999' ], 'password' => [ 'tr_current' => RIGHT, 'tr_new' => $NEW, 'tr_again' => $NEW ], 'email' => [ 'tr_email' => 'z@example.test', 'tr_current' => RIGHT ] ] as $what => $f ) { check( 'edit_no' === send_form( $what, $f ), "link, no password yet: $what is still refused" ); }
check( 'stopped' === $create( $NEW, null, 'bad' ) && '' === $set( $me ), 'create: not without the form\'s own key' );
check( '' === $create( 'short12' ) && false !== strpos( see(), 'needs at least 8 characters' ) && '' === $create( $NEW, 'other secret' ) && false !== strpos( $h = see(), 'are not the same' ) && false === strpos( $h, $NEW ) && '' === $set( $me ) && RIGHT === $GLOBALS['PASSWORDS'][ $me ], 'create: too short or not twice the same: nothing is saved' );
check( 'pass_new' === $create( $NEW ) && $NEW === $GLOBALS['PASSWORDS'][ $me ] && '1' === $set( $me ), 'create: saved, and remembered that there is one' );
check( [ $me ] === $GLOBALS['SIGNED_OUT'] && [ [ $me, true ] ] === array_map( static fn( $c ) => array_slice( $c, 0, 2 ), $GLOBALS['COOKIES'] ) && ! TR_Access_Tokens::is_link_session(), 'create: signed in with an ordinary session, the link session is over' );
check( [ 'Your Tangnest password was changed' ] === mails_to( $u->user_email ) && false === strpos( json_encode( [ $GLOBALS['MAIL'], $GLOBALS['LOG'], rows( 'family_events' ) ] ), $NEW ), 'create: the usual email; the password is not in it, in the log or in the history' );
$e = events( 'password_changed' ); check( 1 === count( $e ) && 'Password created through access link' === $e[0]->summary && (string) $me === (string) $e[0]->recorded_by, 'create: one line in the history, by the parent' );
$h = see( [ 'tr_view' => 'profile', 'tr_note' => 'pass_new' ] ); check( false !== strpos( text_of( $h ), 'Your password is saved. From now on sign in with your email and this password.' ) && 0 === substr_count( $h, '<fieldset disabled>' ) && false !== strpos( $h, 'Change your password' ) && false === strpos( $h, 'value="create"' ), 'afterwards: the notice, and the three forms as for everybody' );
check( 'edit_no' === $create( 'another secret' ) && $NEW === $GLOBALS['PASSWORDS'][ $me ], 'signed in with a password: "create" is refused' );
$GLOBALS['SESSION'] = [ 'tr_access_link' => 1 ]; $h = see(); check( false === strpos( $h, 'value="create"' ) && 3 === substr_count( $h, $line ) && 'edit_no' === $create( 'another secret' ) && $NEW === $GLOBALS['PASSWORDS'][ $me ], 'through a link again: no form, read only, and refused also when it is sent by hand' );

$me = $by_link(); $GLOBALS['SESSION'] = []; check( false === strpos( $h = see(), 'value="create"' ) && false !== strpos( $h, 'Change your password' ) && 'edit_no' === $create( $NEW ) && RIGHT === $GLOBALS['PASSWORDS'][ $me ], 'no link: no form, although it is not known that there is a password' );
$me = $by_link(); for ( $i = 1; $i <= 5; $i++ ) { $create( 'short12' ); } check( '' === $create( $NEW ) && RIGHT === $GLOBALS['PASSWORDS'][ $me ] && '' === $set( $me ) && false !== strpos( see(), 'Too many tries. Please wait 15 minutes' ), 'create: the 6th try has to wait' );
$GLOBALS['TRANSIENTS'][ TR_Profile::TRIES_KEY . $me ]['until'] = time() - 1; check( 'pass_new' === $create( $NEW ), 'create: 15 minutes later it works' );
$me = $by_link(); $GLOBALS['ME'] = child_id(); check( 'edit_no' === $create( $NEW ) && false === strpos( see(), 'value="create"' ), 'create: never for a child\'s account' );
$GLOBALS['ME'] = parent_account( 'nobody2' ); check( 'edit_no' === $create( $NEW ), 'create: not for an account without a family' );

$me = $by_link(); $fam = (object) [ 'parent_user_id' => (string) $me ]; check( 'Password: not set' === TR_Profile::password_label( $fam ), 'staff: not set' );
wp_set_password( $NEW, $me ); check( '1' === $set( $me ) && 'Password: set' === TR_Profile::password_label( $fam ), 'staff: set, after a password set in whatever way' );
$me = $by_link(); do_action( 'after_password_reset', get_userdata( $me ), $NEW ); check( '1' === $set( $me ), 'the email of WordPress was used: remembered' );
$me = $by_link(); $was = clone get_userdata( $me ); TR_Profile::on_profile_update( $me, $was ); check( '' === $set( $me ), 'an account saved without a new password: not a guess' ); $was->user_pass = 'other'; TR_Profile::on_profile_update( $me, $was ); check( '1' === $set( $me ), 'a new password on an account page: remembered' );
$kid = child_id(); wp_set_password( 'kid12345', $kid ); check( '' === $set( $kid ), 'a child\'s password is not a parent\'s' );

// ============================================================================
// 7. The password email could not be sent
// ============================================================================
$me = signed_in(); $fail = static fn() => see( [ 'tr_view' => 'profile', 'tr_note' => 'pw_fail' ] ); $words = 'The email could not be sent. Please contact Tangnest.';
unset( $GLOBALS['OPTIONS'][ TR_App_Data::CONTACT_OPTION ] ); check( false !== strpos( $h = $fail(), $words . '</p>' ), 'no phone in the settings: the sentence only' );
update_option( TR_App_Data::CONTACT_OPTION, [ 'phone' => '+250 788 000 001', 'whatsapp' => '+250788000002', 'email' => 'help@example.test' ] );
$h = $fail(); check( false !== strpos( text_of( $h ), $words . ' Phone: +250 788 000 001 . WhatsApp: +250788000002 .' ) && false !== strpos( $h, 'href="tel:+250788000001"' ) && false !== strpos( $h, 'href="https://wa.me/250788000002"' ), 'the Help phone and WhatsApp behind it, as links' );
update_option( TR_App_Data::CONTACT_OPTION, [ 'phone' => '', 'whatsapp' => '+250788000002', 'email' => '' ] ); check( false !== strpos( $h = $fail(), 'WhatsApp:' ) && false === strpos( $h, 'Phone:' ), 'only what is set' );
check( false === strpos( see( [ 'tr_view' => 'profile', 'tr_note' => 'pw_sent' ] ), 'WhatsApp:' ), 'and not behind the other notices' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
