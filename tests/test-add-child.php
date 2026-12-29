<?php
/**
 * Standalone test for "Add a child" (v0.15.0) -- run directly with
 * `php tests/test-add-child.php`, no WordPress bootstrap. Exits non-zero on any
 * failure. The made-up site and its helpers are in online-site.php.
 */

require __DIR__ . '/online-site.php';

// ============================================================================
// 1. Price: the two worked examples, and when there is no price
// ============================================================================
site(); family( 1 ); $b = size();
$h = page( ask( 'Second' ) );
check( false !== strpos( $h, '37,500 RWF' ) && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'price: 2nd child 37,500 (total 85,000); showing it creates nothing' );
$h = page( yes( $h, 'Second' ) );
check( [ 1, 1, 1, 1, 0 ] === grew( $b ) && '37500.00' === rows( 'invoices' )[1]->amount, 'price: the 2nd child\'s invoice is 37,500' );
a_minute_later(); $h = page( yes( page( ask( 'Third' ) ), 'Third' ) );
check( '35000.00' === rows( 'invoices' )[2]->amount && 120000.0 === (float) array_sum( array_column( rows( 'invoices' ), 'amount' ) ), 'price: the 3rd child\'s invoice is 35,000 (total 120,000), with the earlier ones still unpaid' );
check( '120000.00' === number_format( (float) rows( 'families' )[0]->monthly_amount, 2, '.', '' ), 'the family\'s total follows' );
a_minute_later(); page( yes( page( ask( 'Fourth' ) ), 'Fourth' ) ); a_minute_later(); $b = size(); $h = page( [], [ 'tr_add_child' => 'online' ] );
check( 4 === $b[1] && false !== strpos( $h, CONTACT ) && false === strpos( $h, 'tr_add_child_nonce' ), 'limit: the 4th child works, for a 5th there is only the contact message' );
$h = page( ask( 'Fifth' ) ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false !== strpos( $h, CONTACT ), 'limit: a 5th child sent by hand creates nothing' );

site(); family( 2 ); TR_Invoices::edit_amount( 1, 60000, 'Goodwill' ); check( false !== strpos( page( ask() ), '35,000 RWF' ), 'price: a staff discount on the first invoice is ignored' );
site( [ 'price_2_children' => null ] ); db()->t['wp_tr_programs'][1]->price_2_children = '85000.00'; family( 1 ); db()->t['wp_tr_programs'][1]->price_2_children = null; $b = size();
check( false !== strpos( page( ask() ), CONTACT ) && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'no price for that many children: contact Tangnest, nothing created' );
site(); family( 1 ); db()->t['wp_tr_programs'][1]->price_2_children = '47500.00'; check( false !== strpos( page( ask() ), CONTACT ), 'a price of zero: contact Tangnest' );
site(); family( 1 ); db()->t['wp_tr_invoices'][1]->status = 'cancelled'; check( false !== strpos( page( ask() ), CONTACT ), 'a child on a cancelled invoice only: contact Tangnest' );
site(); family( 1 ); db()->t['wp_tr_invoices'][1]->status = 'waived'; check( false !== strpos( page( ask() ), '37,500 RWF' ), 'a waived invoice counts as invoiced' );
site(); family( 1 ); $GLOBALS['OPTIONS'][ TR_Invoice_Lines::UPGRADE_OPTION ] = [ 'ok' => false ]; check( false !== strpos( page( ask() ), CONTACT ), 'upgrade check not in order: "Add a child" is off' );

// ============================================================================
// 2. Confirm: once, together, or not at all
// ============================================================================
site(); family( 1 ); $GLOBALS['MAIL'] = []; $GLOBALS['LOG'] = []; $b = size(); $form = yes( page( ask() ) ); $h = page( $form ); $kid = max( array_keys( $GLOBALS['USERS'] ) ); $pw = $GLOBALS['PASSWORDS'][ $kid ];
check( false !== strpos( $h, $pw ) && false !== strpos( $h, $GLOBALS['USERS'][ $kid ]->user_login ) && false !== strpos( $h, 'Pay now' ), 'answer: username, password and Pay now' );
$to = array_column( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[2], $pw ) ), 0 );
check( [ get_userdata( $GLOBALS['ME'] )->user_email ] === array_values( $to ) && in_array( 'office@example.test', array_column( $GLOBALS['MAIL'], 0 ), true ), 'email: the password goes to the parent only; the office is told without it' );
check( false === strpos( implode( '', $GLOBALS['LOG'] ) . json_encode( $GLOBALS['USERMETA'] ) . json_encode( db()->t ), $pw ), 'the password is not in the log or the database' );
$consent = get_user_meta( $kid, TR_Online::META_CONSENT ); check( $consent['parent_user_id'] === $GLOBALS['ME'] && TR_Online::parent_consent_text() === $consent['text'] && '2026-12-11 09:00:00' === $consent['date'], 'consent: date, exact wording and parent are saved with the child' );
$h = page( $form ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ) && false !== strpos( $h, 'already sent' ) && false === strpos( $h, $pw ), 'double submission: the second creates nothing and does not show the password' );
a_minute_later(); $h = page( $form ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ) && false !== strpos( $h, 'already sent' ), 'refresh after more than a minute: still nothing' );
site(); family( 1 ); $one = yes( page( ask( 'One' ) ), 'One' ); $two = yes( page( ask( 'Two' ) ), 'Two' ); page( $one ); $b = size(); $h = page( $two );
check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'two tabs: the second is refused' );
$h = page( ask( 'Two' ) ); $h = page( yes( $h, 'Two' ) ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false !== strpos( $h, 'wait one minute' ), 'lock: a new form within the minute has to wait' );
a_minute_later(); page( yes( $h, 'Two' ) ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ), 'lock: after a minute it works' );
site(); family( 1 ); $b = size(); $f = yes( page( ask() ) );
page( [ 'tr_add_child_nonce' => 'bad' ] + $f ); page( [ 'tr_add_child_token' => 'x' ] + $f ); page( [ 'tr_add_child_token' => str_repeat( 'a', 32 ) . '.' . time() . '.' . str_repeat( 'b', 32 ) ] + $f ); page( [ 'consent' => '' ] + $f ); page( [ 'child_first_name' => '' ] + $f );
check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'wrong nonce, forged code, no consent or no name: nothing is created' );
db()->t['wp_tr_programs'][1]->price_2_children = '90000.00'; $h = page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false !== strpos( $h, '42,500 RWF' ) && false !== strpos( $h, 'have changed' ), 'the price changed in between: the new price is shown, nothing created' );
foreach ( [ 'INSERT IGNORE INTO wp_tr_invoice_lines', 'INSERT INTO wp_tr_invoices', 'INSERT INTO wp_tr_students' ] as $bad ) {
	site(); family( 1 ); $f = yes( page( ask() ) ); $b = size(); $GLOBALS['MAIL'] = []; db()->fail_on = $bad; $h = page( $f );
	check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && 1 === $GLOBALS['ROLLBACKS'] && [] === $GLOBALS['MAIL'] && false !== strpos( $h, 'nothing was saved' ), "failure at \"$bad\": everything is taken back, no email" );
}
db()->fail_on = ''; page( yes( $h ) ); check( [ 1, 1, 1, 1, 0 ] === grew( $b ), 'after a failure the parent can press Confirm again at once' );

// ============================================================================
// 3. Each invoice opens only its own children
// ============================================================================
site(); family( 2 ); page( yes( page( ask() ) ) );
pay( 1 ); check( [ 'Kid1' => 'completed', 'Kid2' => 'completed', 'New' => 'none' ] === access(), 'paying invoice 1 opens its two children only' );
site(); family( 2 ); page( yes( page( ask() ) ) );
pay( 2 ); check( [ 'Kid1' => 'none', 'Kid2' => 'none', 'New' => 'completed' ] === access(), 'paying invoice 2 opens the new child only' );
$h = page(); check( 2 === substr_count( $h, '?tr_pay=1"' ) && false === strpos( $h, '?tr_pay=2"' ) && false !== strpos( $h, 'To pay for Kid1 and Kid2:' ), 'dashboard: Pay now for the unpaid children only, at the top and on the first card' );

// ============================================================================
// 4. Free trial
// ============================================================================
function trial_ask( string $first = 'New', array $o = [] ): array { return ask( $first, $o + [ 'trial_terms' => '1' ] ); }
function add( string $first = 'New', array $o = [] ): string { a_minute_later(); $o += [ 'trial_terms' => '1' ]; return page( yes( page( trial_ask( $first, $o ) ), $first, $o ) ); }
function child( string $first ): object { foreach ( array_reverse( rows( 'students' ) ) as $s ) { if ( $s->first_name === $first ) { return $s; } } }
function history( string $type ): array { return array_values( array_map( static fn( $e ) => [ $e->summary, (int) $e->recorded_by ], array_filter( rows( 'family_events' ), static fn( $e ) => $type === $e->event_type ) ) ); }
function family_row(): object { return TR_Families::get( 1 ); }

// Every child who is new gets a trial, whatever the family has
site( [ 'trial_days' => 8 ] ); family( 1, true ); $kid1 = child( 'Kid1' );
check( [ 'Kid1' => 'active' ] === trials() && '2026-12-19 23:59:59' === $kid1->trial_ends_at && 'completed' === access()['Kid1'] && 'none' === rows( 'families' )[0]->trial_status && null === rows( 'families' )[0]->trial_phone, 'registration: the trial is on the child; nothing is written on the family, no phone number either' );
$kid1->trial_ends_at = '2026-12-13 23:59:59'; $h = page( ask() );
check( false !== strpos( $h, 'Please tick the box to confirm you understand the free trial terms' ) && 1 === count( rows( 'students' ) ), 'add a child: the trial terms have to be ticked' );
$h = page( trial_ask() ); check( false !== strpos( $h, 'The course opens for New Kid at once and is free for 8 days. The invoice is due on 19 December 2026.' ), 'before Confirm: what will happen' );
$h = page( yes( $h, 'New', [ 'trial_terms' => '1' ] ) );
check( false !== strpos( $h, 'The course is open for New Kid until 19 December 2026. Pay 37,500 RWF before then to keep it.' ), 'after Confirm: open until, and what to pay' );
check( [ 'Kid1' => 'active', 'New' => 'active' ] === trials() && 'completed' === access()['New'] && '2026-12-19' === rows( 'invoices' )[1]->due_date && '2026-12-19 23:59:59' === child( 'New' )->trial_ends_at && '2026-12-13 23:59:59' === child( 'Kid1' )->trial_ends_at, 'the new child has 8 days of their own; the first child keeps their date' );
check( [ [ 'Free trial started for Kid1 Test — 8 days, ends 2026-12-19', 0 ], [ 'Free trial started for New Kid — 8 days, ends 2026-12-19', 0 ] ] === history( 'online_trial_started' ) && 2 === count( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[1], 'free trial has started' ) ) ), 'family history and email: one per start, with the child\'s name' );
$h = dashboard(); check( false !== strpos( $h, 'Trial until 13 December' ) && false !== strpos( $h, 'Trial until 19 December' ) && false !== strpos( $h, 'Free trial for Kid1 until 13 December. Pay 47,500 RWF before then to keep the course. In all, 85,000 RWF is still to pay.' ), 'two dates: each badge has its own, the top line is about the first one to end' );
TR_Online_Trials::run( '2026-12-16' ); check( [ 'Kid1' => 'suspended', 'New' => 'active' ] === trials() && [ 'Kid1' => 'cancelled', 'New' => 'completed' ] === access(), 'an unpaid trial end closes only that child' );
$h = dashboard(); check( 1 === substr_count( $h, '>Paused</span>' ) && false !== strpos( $h, 'Free trial for New until 19 December. Pay 37,500 RWF' ), 'the dashboard after that: one Paused, the line is about the other' );
$mail = array_values( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[1], 'Course access paused' ) ) ); check( 1 === count( $mail ) && false !== strpos( $mail[0][2], 'This is about: Kid1 Test.' ) && false !== strpos( $mail[0][2], 'tr_pay=1"' ), 'the email names the child and leads to that payment' );
pay( 2 ); check( [ 'Kid1' => 'suspended', 'New' => 'converted' ] === trials() && [ 'Kid1' => 'cancelled', 'New' => 'completed' ] === access(), 'paying for one child changes nothing for the other' );
TR_Online_Trials::run( '2027-03-01' ); check( 'completed' === access()['New'], 'payment during the trial keeps access' );
pay( 1 ); check( [ 'Kid1' => 'converted', 'New' => 'converted' ] === trials() && 'completed' === access()['Kid1'] && 2 === count( db()->t['wp_posts'] ), 'paid after the end: open again, the same enrollment' );
add( 'Later' ); check( 'active' === trials()['Later'] && 'completed' === access()['Later'], 'a paid family: the next child gets a trial too' );
site( [ 'trial_days' => 8 ] ); family( 1, true ); TR_Online_Trials::run( '2027-01-15' ); add(); check( [ 'Kid1' => 'suspended', 'New' => 'active' ] === trials() && [ 'Kid1' => 'cancelled', 'New' => 'completed' ] === access(), 'a sibling whose trial is over does not matter either' );

// Two children on one invoice
site( [ 'trial_days' => 8 ] ); family( 2, true ); $r = TR_Online_Trials::give_days( 2, 5, 7 );
check( $r['ok'] && '2026-12-24 23:59:59' === child( 'Kid2' )->trial_ends_at && '2026-12-19 23:59:59' === child( 'Kid1' )->trial_ends_at && '2026-12-24' === rows( 'invoices' )[0]->due_date && [ [ 'Free trial of Kid2 Test extended by 5 day(s) — now ends 2026-12-24', 7 ] ] === history( 'online_trial_extended' ), 'staff extend one child: that child\'s date, the due date, the history with who did it' );
TR_Online_Trials::run( '2026-12-22' ); check( [ 'Kid1' => 'cancelled', 'Kid2' => 'completed' ] === access(), 'the sibling on the same invoice ends on their own day' );
$r = TR_Online_Trials::switch_off( 2, 7 ); check( $r['ok'] && 'cancelled' === access()['Kid2'] && [ 'Free trial of Kid2 Test switched off', 7 ] === history( 'online_trial_suspended' )[1] && ! TR_Online_Trials::switch_off( 2, 7 )['ok'], 'staff switch off: closed at once, in the history, once' );
$r = TR_Online_Trials::give_days( 2, 4, 7 ); check( $r['ok'] && 'completed' === access()['Kid2'] && 'cancelled' === access()['Kid1'] && '2026-12-15 23:59:59' === child( 'Kid2' )->trial_ends_at && 2 === count( db()->t['wp_posts'] ), 'staff extend after that: from today, open again, only that child' );
pay( 1 ); check( [ 'Kid1' => 'completed', 'Kid2' => 'completed' ] === access() && ! TR_Online_Trials::give_days( 1, 4, 7 )['ok'] && [] === TR_Online_Trials::staff_actions( child( 'Kid1' ) ), 'paid: both open, nothing left for staff to do' );

// One trial per child in their life
site( [ 'trial_days' => 8 ] ); family( 1, true ); child( 'Kid1' )->status = 'withdrawn'; $h = page( trial_ask( ' kid1', [ 'child_last_name' => 'TEST' ] ) );
check( false !== strpos( $h, 'there is no new free trial' ) && false !== strpos( $h, 'as soon as your payment is confirmed' ), 'the same child again: no second trial, and the reason' );
page( yes( $h, ' kid1', [ 'child_last_name' => 'TEST', 'trial_terms' => '1' ] ) ); $again = rows( 'students' )[1]; check( 'none' === $again->trial_status && '2026-12-11' === rows( 'invoices' )[1]->due_date && [] === TR_Online_Trials::staff_actions( $again ) && ! TR_Online_Trials::give_days( (int) $again->id, 5, 7 )['ok'], 'pay first; staff cannot give a second trial either' );
rows( 'students' )[0]->date_of_birth = '2015-01-01'; $again->date_of_birth = '2017-01-01'; check( [ 'grant' ] === TR_Online_Trials::staff_actions( $again ), 'another date of birth: another child' );
$again->date_of_birth = '2015-01-01'; check( [] === TR_Online_Trials::staff_actions( $again ), 'the same date of birth: the same child' );
site( [ 'trial_days' => 8 ] ); family( 1, true ); $me = parent_account( 'other' ); $GLOBALS['ME'] = $me; add( 'Kid1', [ 'child_last_name' => 'Test', 'package_id' => '1' ] ); check( 'active' === child( 'Kid1' )->trial_status && 2 === (int) child( 'Kid1' )->family_id, 'the same name with another parent: another child' );
site( [ 'trial_days' => 8 ] ); family( 1, true ); foreach ( $GLOBALS['USERS'] as $u ) { update_user_meta( $u->ID, 'phone_number', '+250788000111' ); } $GLOBALS['ME'] = parent_account( 'same' ); update_user_meta( $GLOBALS['ME'], 'phone_number', '+250788000111' ); add( 'Zoe', [ 'package_id' => '1' ] ); check( 'active' === trials()['Zoe'], 'the phone number no longer decides' );

// Staff add
site( [ 'trial_days' => 8 ] ); family( 1, true ); a_minute_later(); $r = TR_Online_Add_Child::staff_add( family_row(), [ [ 'first_name' => 'Kid1', 'last_name' => 'Test' ], [ 'first_name' => 'Uma', 'last_name' => 'Test' ] ], 7 );
check( '' === $r['error'] && [ 'none', 'active' ] === array_column( array_slice( rows( 'students' ), 1 ), 'trial_status' ) && 2 === count( db()->t['wp_posts'] ) && '2026-12-19' === rows( 'invoices' )[1]->due_date && [ 'Free trial started for Uma Test — 8 days, ends 2026-12-19', 7 ] === history( 'online_trial_started' )[1], 'staff add a known child and a new one together: only the new one gets a trial' );

// Limits
site( [ 'trial_days' => 8 ] ); family( 1, true ); $GLOBALS['TUTOR']->max = 1; $h = page( trial_ask() ); page( yes( $h, 'New', [ 'trial_terms' => '1' ] ) ); check( false !== strpos( $h, 'places are full' ) && 'none' === access()['New'] && 'none' === trials()['New'], 'a full course: pay first' );
site( [ 'trial_days' => 8 ] ); $GLOBALS['OPTIONS'][ TR_Online::OPTION ]['max_active_trials'] = 1; family( 2, true ); check( TR_Online_Trials::cap_reached() && 1 === TR_Online_Trials::active_trial_count(), 'the limit counts families' );
add(); check( 'active' === trials()['New'], 'the limit is not for a family that is already here' ); $GLOBALS['ME'] = 0; family( 1, false ); check( 'none' === rows( 'students' )[3]->trial_status, 'a new registration when the limit is reached: pay first' );
site(); family( 1 ); add( 'New' ); check( [ 'Kid1' => 'none', 'New' => 'none' ] === trials() && 'none' === access()['New'], 'a package without a trial: nobody gets one' );
db()->t['wp_tr_programs'][1]->trial_days = 8; check( [ 'grant' ] === TR_Online_Trials::staff_actions( child( 'New' ) ), 'staff can give one to a child who never had one' );
$r = TR_Online_Trials::give_days( (int) child( 'New' )->id, 6, 7 ); check( $r['ok'] && [ 'Kid1' => 'none', 'New' => 'active' ] === trials() && [ 'Kid1' => 'none', 'New' => 'completed' ] === access() && '2026-12-17' === rows( 'invoices' )[1]->due_date && '2026-12-11' === rows( 'invoices' )[0]->due_date && [ [ 'Free trial started for New Kid — 6 days, ends 2026-12-17', 7 ] ] === history( 'online_trial_started' ), 'given by staff: open at once, due date moved, in the history; the sibling is unchanged' );
$h = dashboard(); check( false !== strpos( $h, 'Free trial for New until 17 December. Pay 37,500 RWF before then to keep the course. In all, 85,000 RWF is still to pay.' ) && false !== strpos( $h, '>Waiting for payment</span>' ), 'the dashboard: one on trial, one waiting' );
db()->t['wp_tr_invoices'][2]->status = 'waived'; check( [ 'off' ] === TR_Online_Trials::staff_actions( child( 'New' ) ), 'the fee dropped during the trial: staff can only switch it off' );
$c = child( 'Kid1' ); $c->status = 'withdrawn'; check( [] === TR_Online_Trials::staff_actions( $c ), 'a child who has left: nothing to give' );
site( [ 'trial_days' => 8 ] ); family( 2, true ); db()->t['wp_tr_students'][1]->status = 'withdrawn'; TR_Online_Trials::run( '2027-01-15' ); check( [ 'Kid1' => 'cancelled', 'Kid2' => 'cancelled' ] === access(), 'a child who has left during the trial is closed at its end too' );

// The update from 0.16.0: the family's trial becomes each child's; nobody gets one
$old = static function ( int $kids, string $status, array $o = [] ): void { site(); family( $kids ); db()->t['wp_tr_programs'][1]->trial_days = 8; foreach ( $o + [ 'trial_status' => $status, 'trial_days' => 8, 'trial_ends_at' => '2026-12-19 23:59:59', 'trial_phone' => '250788123456' ] as $k => $v ) { db()->t['wp_tr_families'][1]->$k = $v; } if ( 'none' !== $status ) { foreach ( db()->t['wp_tr_invoice_lines'] as $l ) { $l->is_trial = 1; } } };
$old( 2, 'none', [ 'trial_ends_at' => null, 'trial_days' => null ] ); $b = serialize( [ db()->t, $GLOBALS['USERMETA'] ] ); TR_Online_Trials::copy_from_families(); check( $b === serialize( [ db()->t, $GLOBALS['USERMETA'] ] ) && [ 'Kid1' => 'none', 'Kid2' => 'none' ] === access(), 'update: unpaid children without a trial stay exactly as they are' );
TR_Online_Trials::run( '2027-01-15' ); check( $b === serialize( [ db()->t, $GLOBALS['USERMETA'] ] ) && false !== strpos( dashboard(), 'Waiting for payment' ), 'and the daily job does not touch them' );
$old( 1, 'active', [ 'trial_reminded_early' => 1 ] ); TR_Online_Trials::copy_from_families(); $k = child( 'Kid1' ); check( [ 'active', 8, '2026-12-19 23:59:59', 1, 0 ] === [ $k->trial_status, (int) $k->trial_days, $k->trial_ends_at, (int) $k->trial_reminded_early, (int) $k->trial_reminded_last ] && 'active' === rows( 'families' )[0]->trial_status && '250788123456' === rows( 'families' )[0]->trial_phone, 'update: a running trial goes on with the same day; what the family had stays stored' );
$k->trial_status = 'suspended'; TR_Online_Trials::copy_from_families(); check( 'suspended' === $k->trial_status, 'update twice: nothing more' );
$old( 1, 'suspended' ); TR_Online_Trials::copy_from_families(); check( 'suspended' === trials()['Kid1'], 'update: a paused child stays paused' );
$old( 1, 'active' ); db()->t['wp_tr_programs'][1]->trial_days = 0; a_minute_later(); add( 'Paid' ); add( 'First' ); db()->t['wp_tr_invoice_lines'][2]->is_trial = 1; db()->t['wp_tr_invoices'][2]->status = 'paid'; TR_Online_Trials::copy_from_families();
check( [ 'Kid1' => 'active', 'Paid' => 'converted', 'First' => 'none' ] === trials(), 'update: a paid child is finished, a pay-first child next to a trial stays pay-first' );
$old( 1, 'converted', [ 'trial_ends_at' => null ] ); TR_Online_Trials::copy_from_families(); check( [ 'converted', null ] === [ child( 'Kid1' )->trial_status, child( 'Kid1' )->trial_ends_at ], 'update: a finished trial stays finished' );

// ============================================================================
// 5. Who sees the button, and who may add
// ============================================================================
site(); $GLOBALS['ME'] = parent_account(); $h = page();
check( 1 === preg_match( '#<div class="tr-dashboard__cards">\s*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a>\s*</div>#', $h ), 'no family: the grid holds only the button' );
$b = size(); $h = page( ask( 'New', [ 'package_id' => '1' ] ) ); page( yes( $h, 'New', [ 'package_id' => '1' ] ) ); check( [ 1, 1, 1, 1, 1 ] === grew( $b ) && '47500.00' === rows( 'invoices' )[0]->amount, 'no family: online family, child and invoice (47,500) are created together' );
db()->t['wp_tr_students'] = []; $h = page(); check( 1 === preg_match( '#<div class="tr-dashboard__cards">\s*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a>\s*</div>#', $h ), 'a family with no children: the grid is printed with only the button' );
site(); family( 2 ); $h = page(); check( 1 === preg_match( '#<div class="tr-dashboard__cards">.*Kid2.*<a class="tr-dashboard__add-child"[^>]*>\+ Add another child</a>\s*</div>#s', $h ) && 1 === substr_count( $h, 'tr-dashboard__add-child' ), 'the button is the last item of the children list, once' );
$f = yes( page( ask() ) ); $b = size(); $me = $GLOBALS['ME'];
$GLOBALS['ME'] = (int) rows( 'students' )[0]->wp_user_id; $h = page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false === strpos( $h, 'add-child' ), 'a child\'s account: no button, and a sent form creates nothing' );
$GLOBALS['ME'] = wp_insert_user( [ 'user_login' => 'ed', 'user_email' => 'ed@example.test', 'user_pass' => 'x', 'role' => 'editor' ] ); $b = size(); $h = page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && false === strpos( $h, 'add-child' ), 'staff without a family: no button, nothing created' );
$GLOBALS['ME'] = parent_account( 'other' ); $b = size(); page( [ 'family_id' => '1', 'parent_user_id' => (string) $me, 'package_id' => '1' ] + $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'another parent cannot use the form, whatever family it names' );
$GLOBALS['ME'] = 0; page( $f ); check( [ 0, 0, 0, 0, 0 ] === grew( $b ), 'signed out: nothing' );

// ============================================================================
// 6. Programme and camp families: a request, nothing created
// ============================================================================
foreach ( [ 'programme' => 'office@example.test', 'camp' => 'camps@example.test' ] as $type => $office ) {
	site(); $GLOBALS['ME'] = parent_account(); $fid = TR_Families::insert( [ 'parent_user_id' => $GLOBALS['ME'], 'family_type' => $type, 'package_id' => 1, 'monthly_amount' => 85000, 'billing_day' => 5, 'status' => 'active' ] );
	TR_Students::insert( [ 'family_id' => $fid, 'first_name' => 'Here', 'last_name' => 'Kid', 'status' => 'active' ] ); $b = size(); $before = serialize( rows( 'families' ) );
	$h = page( [], [ 'tr_add_child' => 'request' ] ); check( false !== strpos( $h, 'name="notes"' ) && false === strpos( $h, 'name="consent"' ), "$type: the button opens the short request form" );
	$f = [ 'tr_add_child_form' => 'request', 'tr_add_child_nonce' => 'good', 'tr_add_child_token' => hidden( $h, 'tr_add_child_token' ), 'child_first_name' => 'Wish', 'child_last_name' => 'Kid', 'notes' => "Nine\nyears <b>old</b>" ]; $h = page( $f );
	check( [ 0, 0, 0, 0, 0 ] === grew( $b ) && $before === serialize( rows( 'families' ) ) && false !== strpos( $h, 'Thank you, Tangnest will contact you' ), "$type: nothing is created or changed, the parent is thanked" );
	check( 1 === count( $GLOBALS['MAIL'] ) && $office === $GLOBALS['MAIL'][0][0] && false !== strpos( $GLOBALS['MAIL'][0][2], 'Wish Kid' ) && false !== strpos( $GLOBALS['MAIL'][0][2], 'Nine years old' ), "$type: one email to the notification address" );
	check( [ 'child_requested' ] === array_column( rows( 'family_events' ), 'event_type' ), "$type: one family event" ); page( $f ); check( 1 === count( $GLOBALS['MAIL'] ), "$type: a refresh sends no second email" );
}

// ============================================================================
// 7. Staff
// ============================================================================
site(); family( 1 ); $GLOBALS['MAIL'] = []; $b = size(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'Staff', 'last_name' => 'Kid' ] ], 1 ); $kid = max( array_keys( $GLOBALS['USERS'] ) ); $pw = $GLOBALS['PASSWORDS'][ $kid ];
check( '' === $r['error'] && 2 === $r['invoice_id'] && [ 1, 1, 1, 1, 0 ] === grew( $b ) && '37500.00' === rows( 'invoices' )[1]->amount, 'staff: exactly one invoice, 37,500, one account, one line' );
$to = array_values( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[2], $pw ) ) ); check( 1 === count( $to ) && get_userdata( $GLOBALS['ME'] )->user_email === $to[0][0], 'staff: the credentials email goes to the parent, once' );
check( false === strpos( json_encode( $r ), $pw ) && 'staff, for the parent' === get_user_meta( $kid, TR_Online::META_CONSENT )['source'], 'staff: the password is not handed back; the consent says staff recorded it' );
$b = size(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'Staff', 'last_name' => 'Kid' ] ], 1 ); check( '' !== $r['error'] && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'staff: a double click creates nothing more' );
a_minute_later(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'S3', 'last_name' => 'Kid' ], [ 'first_name' => 'S4', 'last_name' => 'Kid' ] ], 1 ); check( [ 2, 2, 1, 2, 0 ] === grew( $b ) && '70000.00' === rows( 'invoices' )[2]->amount, 'staff: two children at once share one invoice (70,000) with two lines' );
$_POST = []; check( '' !== TR_Online_Add_Child::staff_consent_error() && '' !== TR_Online_Add_Child::staff_error( TR_Families::get( 1 ), [ [ 'first_name' => 'S5', 'last_name' => 'Kid' ] ] ), 'staff: the consent box is required, and a 5th child is refused' );

// ============================================================================
// 8. Returning parents, families per type, upgrade
// ============================================================================
site(); $me = family( 1 ); $b = size(); $r = TR_Online_Registration::process( [ 'first_name' => 'A', 'last_name' => 'B', 'email' => get_userdata( $me )->user_email, 'phone' => '+250788123999', 'package_id' => 1, 'consent' => true, 'children' => [ [ 'first_name' => 'K', 'last_name' => 'B', 'email' => '' ] ] ] );
check( true === $r['known_email'] && 'This email already has an account. Please sign in to add a child.' === $r['errors']['email'] && [ 0, 0, 0, 0, 0 ] === grew( $b ), 'signed out with a known email: clear message, nothing created' );
check( 0 === TR_Families::insert( [ 'parent_user_id' => $me, 'family_type' => 'online', 'monthly_amount' => 1, 'status' => 'active' ] ) || 1 === count( rows( 'families' ) ), 'one online family per parent' );
TR_Families::insert( [ 'parent_user_id' => $me, 'family_type' => 'programme', 'monthly_amount' => 1, 'billing_day' => 3, 'status' => 'active' ] );
check( [ 'online', 'programme' ] === array_column( TR_Families::get_all_by_user( $me ), 'family_type' ) && 'online' === TR_Families::get_by_user( $me )->family_type && 1 === (int) TR_Families::get_online_by_user( $me )->id, 'a parent may have a family of another type; get_by_user() still gives the first' );
site(); family( 2 ); family( 1 ); family( 1 ); db()->t['wp_tr_invoice_lines'] = []; db()->t['wp_tr_students'][3]->first_name = 'Renamed'; TR_Invoices::edit_amount( 1, 60000, 'Goodwill' );
$r = TR_Invoice_Lines::backfill(); $lines = array_map( static fn( $l ) => [ (int) $l->invoice_id, (float) $l->amount ], rows( 'invoice_lines' ) );
check( [ 'matched' => 2, 'unmatched' => 1, 'errors' => 0 ] === $r && [ [ 1, 47500.0 ], [ 1, 37500.0 ], [ 3, 47500.0 ] ] === $lines, 'upgrade: lines for clear cases, from the amount before discount; a changed name is left for staff' );
$again = TR_Invoice_Lines::backfill(); check( 0 === $again['matched'] && 3 === count( rows( 'invoice_lines' ) ) && [ 2 ] === array_column( TR_Invoice_Lines::unmatched(), 'id' ), 'upgrade: a second run changes nothing' );
pay( 2 ); check( 'completed' === access()['Renamed'], 'upgrade: paying an invoice without lines still opens the course, as before' );

// ============================================================================
// 9. v0.15.1 — children's passwords on the parent dashboard
//    Run also with "-d extension=sodium": the same checks with the other cipher.
// ============================================================================
function copy_of( int $id ): string { return get_user_meta( $id, TR_Child_Passwords::META ); }
function settings_notice(): string { ob_start(); TR_Child_Passwords::render_settings_notice(); return ob_get_clean(); }

// Without the key: as before.
start( 1 ); $kid = child_id(); $pw = $GLOBALS['PASSWORDS'][ $kid ]; $h = dashboard();
check( 'missing' === TR_Child_Passwords::state() && '' === copy_of( $kid ) && false === strpos( $h, $pw ), 'no key: nothing is stored and the dashboard does not show the password' );
check( '' === press_reset( 1 ) && $pw !== $GLOBALS['PASSWORDS'][ $kid ], 'no key: "Get a new password" works' );
$pw = $GLOBALS['PASSWORDS'][ $kid ]; $h = dashboard();
check( false !== strpos( $h, 'Save this password now.' ) && false === strpos( $h, 'tr-dashboard__notice' ) && false !== strpos( $h, $pw ) && '' === copy_of( $kid ), 'no key: the new password is shown once with one short line, no box, and not stored' );
( function () { $p = new ReflectionProperty( 'TR_Online', 'just_reset' ); $p->setAccessible( true ); $p->setValue( null, null ); } )();
check( false === strpos( dashboard(), $pw ), 'no key: gone on the next page view' );
$old_family = [ $GLOBALS['wpdb'], $GLOBALS['USERS'], $GLOBALS['USERMETA'], $GLOBALS['PASSWORDS'], $GLOBALS['ME'] ]; // a child from before the upgrade
check( '' === settings_notice(), 'settings: the notice is for administrators only' );

$made_up_key = base64_encode( random_bytes( 32 ) );
define( 'TR_CHILD_PASSWORD_KEY', $made_up_key );
echo 'Cipher in this run: ' . ( function_exists( 'sodium_crypto_secretbox' ) ? 'sodium' : 'openssl' ) . "\n";
check( TR_Child_Passwords::is_ready(), 'key: 32 random bytes in base64 are accepted' );
$bad = []; foreach ( [ 'short', base64_encode( 'too short' ), base64_encode( str_repeat( 'x', 33 ) ), str_repeat( '!', 44 ) ] as $value ) {
	$bad[] = shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( "define('ABSPATH',1);define('TR_CHILD_PASSWORD_KEY','$value');require '" . str_replace( '\\', '/', ROOT ) . "includes/class-tr-child-passwords.php';echo TR_Child_Passwords::state();" ) );
}
check( [ 'invalid' ] === array_unique( $bad ), 'key: anything else counts as not valid' );

// The upgrade.
[ $GLOBALS['wpdb'], $GLOBALS['USERS'], $GLOBALS['USERMETA'], $GLOBALS['PASSWORDS'], $GLOBALS['ME'] ] = $old_family; $kid = child_id(); $before = $GLOBALS['PASSWORDS'][ $kid ]; $h = dashboard();
check( $before === $GLOBALS['PASSWORDS'][ $kid ] && false !== strpos( $h, 'Get a new password' ) && false !== strpos( $h, 'Press &quot;Get a new password&quot; once.' ) && false === strpos( $h, 'Copy username' ), 'upgrade: a child without a copy sees "Get a new password"; nothing is reset by itself' );
check( 'http://example.test/dashboard/#tr-child-1' === press_reset( 1 ) && false !== strpos( dashboard(), $GLOBALS['PASSWORDS'][ $kid ] ), 'upgrade: pressed once, the password is there from then on' );

// Registration, and the card.
$me = start( 2 ); $kid = child_id(); $pw = $GLOBALS['PASSWORDS'][ $kid ]; $login = get_userdata( $kid )->user_login; $h = dashboard();
check( 1 === preg_match( '/^[a-z]{4,6}[0-9]{2}$/', $pw ) && false !== strpos( $h, $pw ) && false !== strpos( $h, $GLOBALS['PASSWORDS'][ child_id( 1 ) ] ) && false !== strpos( dashboard(), $pw ), 'dashboard: both children\'s passwords, on every view' );
check( 2 === substr_count( $h, '>Copy username and password</button>' ) && false !== strpos( $h, "Username: $login\nPassword: $pw</span><button" ), 'dashboard: one copy button per child, for two lines' );
check( 2 === substr_count( $h, '<div class="tr-dashboard__card" id="tr-child-' ) && 2 === substr_count( $h, 'name="tr_online_reset_student"' ), 'dashboard: the card and "Get a new password" are still there' );
check( [ '', '' ] === [ copy_of( $me ), copy_of( 99999 ) ] && 2 === count( array_filter( $GLOBALS['USERMETA'], static fn( $m ) => isset( $m[ TR_Child_Passwords::META ] ) ) ), 'stored: a copy for the children, none for the parent' );
check( false === strpos( json_encode( $GLOBALS['USERMETA'] ) . json_encode( db()->t ) . json_encode( $GLOBALS['OPTIONS'] ) . json_encode( $GLOBALS['TRANSIENTS'] ) . implode( '', $GLOBALS['LOG'] ), $pw ), 'stored: never readable in the database or the log' );
check( ! in_array( $made_up_key, $GLOBALS['OPTIONS'], true ) && false === strpos( json_encode( $GLOBALS['USERMETA'] ) . implode( '', $GLOBALS['LOG'] ) . $h, $made_up_key ), 'the key itself is in none of them, nor on the page' );

// The sentence about login details, and the access-link line.
$sentence = "Tangnest keeps your children's login details so that you can see them on your parent dashboard at any time.";
$label = static function ( string $h, string $id ): string { return preg_match( '#<legend>Consent</legend>.*<label for="' . $id . '">(.*?)</label>#s', $h, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : ''; };
$render = new ReflectionMethod( TR_Online_Registration::class, 'render_form' ); $render->setAccessible( true ); ob_start(); $render->invoke( null, [ TR_Programs::get( 1 ) ], [] ); $form = ob_get_clean();
$both = TR_Online::settings()['consent_text'] . ' ' . $sentence;
check( $both === $label( $form, 'tr-online-consent' ), 'consent: the sentence follows the consent text on the registration form' );
check( $both === $label( page( [], [ 'tr_add_child' => 'online' ] ), 'tr-add-consent' ), 'consent: and on the "Add a child" form' );
check( $both === get_user_meta( $kid, TR_Online::META_CONSENT )['text'], 'consent: what is recorded is what the parent saw' );
$cred = array_values( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[2], $pw ) ) ); check( 1 === count( $cred ) && false !== strpos( html_entity_decode( $cred[0][2], ENT_QUOTES ), "for each child there. $sentence" ), 'email: the sentence is there' );
$line = 'You are viewing this page through your access link. Do not forward the link.';
$GLOBALS['SESSION'] = null; wp_set_auth_cookie( $me ); check( false === strpos( dashboard(), $line ), 'signed in with a password: no access-link line' );
$sign_in = new ReflectionMethod( TR_Access_Tokens::class, 'sign_in' ); $sign_in->setAccessible( true ); $sign_in->invoke( null, get_userdata( $me ) ); $h = dashboard();
check( 1 === substr_count( $h, $line ) && strpos( $h, $line ) < strpos( $h, 'tr-dashboard__cards' ) && false !== strpos( $h, $pw ), 'access link: the line is above the children\'s accounts, and the passwords are still shown' );
wp_set_auth_cookie( $me ); check( false === strpos( dashboard(), $line ), 'signing in with a password afterwards: the line is gone' );

// Encryption.
$read = static fn( int $id ) => TR_Child_Passwords::readable( get_userdata( $id ) );
$first = copy_of( $kid ); TR_Child_Passwords::store( $kid, $pw );
check( $pw === $read( $kid ) && $first !== copy_of( $kid ), 'encryption: there and back; the same password never looks the same twice' );
$raw = base64_decode( substr( $first, 3 ) ); $raw[ strlen( $raw ) - 1 ] = chr( ord( $raw[ strlen( $raw ) - 1 ] ) ^ 1 );
update_user_meta( $kid, TR_Child_Passwords::META, substr( $first, 0, 3 ) . base64_encode( $raw ) ); check( null === $read( $kid ), 'encryption: a changed copy is refused' );
foreach ( [ 'x', 's1:', 'o1:', 'o1:!!', $pw ] as $junk ) { update_user_meta( $kid, TR_Child_Passwords::META, $junk ); if ( null !== $read( $kid ) ) { check( false, "encryption: junk accepted: $junk" ); } }
$GLOBALS['USERS'][ child_id( 1 ) ]->user_pass = get_userdata( $kid )->user_pass; update_user_meta( child_id( 1 ), TR_Child_Passwords::META, $first ); check( null === $read( child_id( 1 ) ), 'encryption: a copy moved to another account is refused, even with the same password' );
$iv = random_bytes( 12 ); $tag = ''; $c = openssl_encrypt( "$kid|$pw", 'aes-256-gcm', random_bytes( 32 ), OPENSSL_RAW_DATA, $iv, $tag ); update_user_meta( $kid, TR_Child_Passwords::META, 'o1:' . base64_encode( $iv . $tag . $c ) );
$h = dashboard(); check( false === strpos( $h, 'Password:' ) && false !== strpos( $h, 'Press &quot;Get a new password&quot; once.' ), 'another key: the card asks for a new password, no error' );

// Add a child, by the parent and by staff.
start( 1 ); $h = page( yes( page( ask() ) ) ); $kid = child_id( 1 ); $pw = $GLOBALS['PASSWORDS'][ $kid ];
check( $pw === $read( $kid ) && false === strpos( $h, 'shown only this once' ) && false !== strpos( dashboard(), $pw ), 'add a child: stored, and the page no longer says "only once"' );
check( 0 === count( array_filter( $GLOBALS['MAIL'], static fn( $m ) => false !== strpos( $m[2], 'do not store' ) ) ), 'email: no longer says that passwords are not stored' );
a_minute_later(); $r = TR_Online_Add_Child::staff_add( TR_Families::get( 1 ), [ [ 'first_name' => 'Staff', 'last_name' => 'Kid' ] ], 1 ); $kid = child_id( 2 ); $pw = $GLOBALS['PASSWORDS'][ $kid ];
check( $pw === $read( $kid ) && false === strpos( json_encode( $r ) . implode( '', $GLOBALS['LOG'] ), $pw ), 'staff add a child: stored for the parent; staff and the log get nothing' );

check( $both === get_user_meta( $kid, TR_Online::META_CONSENT )['text'], 'staff add a child: the recorded consent ends with the login-details sentence' );
$boxes = []; foreach ( [ true, false ] as $online_only ) { ob_start(); TR_Online_Add_Child::render_staff_consent( $online_only ); $boxes[] = html_entity_decode( ob_get_clean(), ENT_QUOTES ); }
check( 2 === count( array_filter( $boxes, static fn( $x ) => false !== strpos( $x, '“' . $both . '”' ) ) ), 'staff add a child: so does the text they tick, on both staff screens' );

// Only one's own children.
start( 1 ); $kid = child_id(); $pw = $GLOBALS['PASSWORDS'][ $kid ]; $sealed = copy_of( $kid ); family( 1 ); $h = dashboard();
check( false === strpos( $h, $pw ) && false !== strpos( $h, $GLOBALS['PASSWORDS'][ child_id( 1 ) ] ), 'another parent sees only their own child' );
check( '' === press_reset( 1 ) && $sealed === copy_of( $kid ) && $pw === $GLOBALS['PASSWORDS'][ $kid ], 'another parent cannot reset this child' );
$row = db()->t['wp_tr_students'][2]; $own = $row->wp_user_id; $row->wp_user_id = $kid; check( false === strpos( dashboard(), $pw ), 'a child account of another family linked by mistake shows no password' ); $row->wp_user_id = $own;
$GLOBALS['ME'] = $kid; check( false === strpos( dashboard(), $pw ), 'a signed-in child sees no password' );
$GLOBALS['ME'] = 0; check( false === strpos( dashboard(), $pw ), 'signed out: no password' );

// Changed somewhere else.
$me = start( 1 ); $kid = child_id(); wp_set_password( 'chosen by child', $kid );
check( 'chosen by child' === $read( $kid ), 'changed in Tutor or by a WordPress reset: the copy follows' );
wp_set_password( 'x', $me ); $staff = parent_account( 'teacher' ); $GLOBALS['USERS'][ $staff ]->role = 'editor'; update_user_meta( $staff, TR_Online::META_CHILD_FAMILY, 1 ); update_user_meta( $staff, TR_Online::META_CHILD_STUDENT, 1 ); wp_set_password( 'x', $staff );
check( '' === copy_of( $me ) && '' === copy_of( $staff ), 'a parent\'s or staff member\'s own password is never stored' );
$old = clone get_userdata( $kid ); $GLOBALS['USERS'][ $kid ]->user_pass = password_hash( 'unknown', PASSWORD_BCRYPT, [ 'cost' => 4 ] ); do_action( 'profile_update', $kid, $old );
check( '' === copy_of( $kid ), 'changed without telling us the new one: the wrong copy is deleted' );
press_reset( 1 ); $pw = $GLOBALS['PASSWORDS'][ $kid ]; $GLOBALS['USERS'][ $kid ]->user_pass = password_hash( 'unknown', PASSWORD_BCRYPT, [ 'cost' => 4 ] ); $h = dashboard();
check( false === strpos( $h, $pw ) && '' === copy_of( $kid ) && false !== strpos( $h, 'Get a new password' ), 'changed straight in the database: the wrong password is not shown either' );
press_reset( 1 ); $was = copy_of( $kid ); do_action( 'delete_user', $kid ); check( '' !== $was && '' === copy_of( $kid ), 'account deleted: the copy goes with it' );

// Nobody else reads it.
$users = []; foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ROOT, FilesystemIterator::SKIP_DOTS ) ) as $f ) { $path = str_replace( '\\', '/', (string) $f ); if ( 'php' === $f->getExtension() && false === strpos( $path, '/tests/' ) && preg_match( '/TR_Child_Passwords::(readable|META)|_tr_child_password/', file_get_contents( $path ) ) ) { $users[] = basename( $path ); } }
sort( $users ); check( [ 'class-tr-child-passwords.php', 'class-tr-online-cards.php' ] === $users && 1 === substr_count( file_get_contents( ROOT . 'includes/class-tr-online-cards.php' ), 'TR_Child_Passwords::readable(' ), 'only the parent dashboard card reads a copy: no staff screen, email or command' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
