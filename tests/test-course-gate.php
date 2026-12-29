<?php
/**
 * Standalone test for v0.18.0: one way into a Robotics course (the course page
 * box, the lock on enrolling oneself, the notices for staff, the chosen course
 * on the form) -- run directly with `php tests/test-course-gate.php`, no
 * WordPress bootstrap. Exits non-zero on any failure. The made-up site and its
 * helpers are in online-site.php. Course 9 is the Robotics course, course 8 is
 * somebody else's.
 */

require __DIR__ . '/online-site.php';

function get_post_meta( $id, $k = '', $s = false ) { $v = TR_Course_Gate::filter_public_course( null, $id, $k, $s ); return null !== $v ? $v[0] : ( $GLOBALS['POSTMETA'][ $id ][ $k ] ?? '' ); }
function get_the_title( $id ) { return "Course $id"; }
function wp_send_json_error( $m ) { throw new DieCalled( 'json ' . $m ); }
class Fake_Product { private int $id; public function __construct( int $id ) { $this->id = $id; } public function get_id() { return $this->id; } }

$_SERVER['REMOTE_ADDR'] = '203.0.113.9'; $GLOBALS['OPTIONS'] = [];
define( 'TR_CHILD_PASSWORD_KEY', base64_encode( random_bytes( 32 ) ) );

function fresh( array $package = [], int $children = 0, bool $trial = false ): int {
	site( $package ); TR_Course_Gate::forget(); $GLOBALS['POSTMETA'] = []; $GLOBALS['ADMIN'] = false; $GLOBALS['CAPS'] = []; $GLOBALS['ANSWERS'] = [];
	$GLOBALS['PAGES'] = [ 6 => 'http://example.test/register/', 9 => 'http://example.test/courses/robot/', 8 => 'http://example.test/courses/other/' ];
	new TR_Child_Passwords(); return $children ? family( $children, $trial ) : 0;
}
function plain( string $h ): string { return trim( preg_replace( '/\s+/', ' ', strip_tags( str_replace( '<', ' <', $h ) ) ) ); }
function box( int $course = 9 ): string { return TR_Course_Gate::filter_entry_box( 'TUTOR BOX', $course ); }
function refused( callable $f ): string { try { $f(); } catch ( DieCalled $e ) { return $e->getMessage(); } finally { $_POST = []; } return ''; }
const WAY = 'http://example.test/register/?tr_package=1';

// ============================================================================
// 1. The box on the course page
// ============================================================================
fresh(); $h = box();
check( 'TUTOR BOX' === box( 8 ), 'another course: Tutor\'s own box' );
check( '47,500 RWF per child Enroll your child Already registered? Open your parent dashboard' === plain( $h ) && false !== strpos( $h, 'href="' . WAY . '"' ) && false !== strpos( $h, 'href="http://example.test/dashboard/"' ), 'a visitor: price per child, Enroll your child with the course chosen, the dashboard link' );
$GLOBALS['ME'] = parent_account( 'stranger' ); check( $h === box(), 'signed in without a family: the same' );
$me = fresh( [], 2 ); $h = box(); check( 'Your children are enrolled. Open the parent dashboard' === plain( $h ) && false === strpos( $h, 'tr_package' ), 'the parent of this course: their dashboard, no second registration' );
$GLOBALS['ME'] = child_of( 0 ); check( 'This course is not open for you yet. Please ask your parent.' === plain( box() ), 'a child without the course yet: no price, no button' );
$GLOBALS['ME'] = $me; foreach ( db()->t['wp_tr_students'] as $s ) { $s->status = 'withdrawn'; } check( false !== strpos( box(), WAY ), 'a parent whose children have all left: may register again' );
fresh(); $GLOBALS['OPTIONS'][ TR_Online::OPTION ]['enabled'] = 0; check( '47,500 RWF per child Registration is not open at the moment. Already registered? Open your parent dashboard' === plain( box() ), 'registration is off: said so, no button that leads nowhere' );
fresh( [ 'show_on_online_form' => 0 ] ); check( false === strpos( box(), 'tr_package' ) && false !== strpos( box(), 'Registration is not open' ), 'the package is not on the form: closed, not free' );
fresh( [ 'status' => 'archived' ] ); check( false === strpos( box(), 'tr_package' ) && TR_Course_Gate::is_managed( 9 ), 'the package is put away: closed, and still not free' );
fresh( [ 'price_1_child' => '50000.00' ] ); check( false !== strpos( plain( box() ), '50,000 RWF per child' ), 'the price is the package\'s own' );

// ---- the card in lists
fresh(); $h = TR_Course_Gate::filter_card( 'TUTOR CARD', 9 );
check( '47,500 RWF per child Enroll your child' === plain( $h ) && false !== strpos( $h, WAY ) && 'TUTOR CARD' === TR_Course_Gate::filter_card( 'TUTOR CARD', 8 ), 'course card: the same price and button; other courses as Tutor has them' );
fresh( [], 1 ); pay( 1 ); $GLOBALS['ME'] = child_of( 0 ); check( 'TUTOR CARD' === TR_Course_Gate::filter_card( 'TUTOR CARD', 9 ), 'course card for a child who has the course: Tutor\'s "Continue learning"' );
$b = (object) [ 'show_enroll_btn' => true, 'show_add_to_cart_btn' => true, 'show_view_cart_btn' => true, 'show_continue_learning_btn' => true ];
$x = TR_Course_Gate::filter_buttons( clone $b, 9 ); check( ! $x->show_enroll_btn && ! $x->show_add_to_cart_btn && ! $x->show_view_cart_btn && $x->show_continue_learning_btn && $b == TR_Course_Gate::filter_buttons( clone $b, 8 ), 'Tutor\'s page builder buttons: only "continue" is left' );

// ============================================================================
// 2. The lock
// ============================================================================
fresh(); $try = static fn( $course = 9, $allow = true ) => TR_Course_Gate::filter_enrollment( $allow, $course );
check( is_wp_error( $try() ) && true === $try( 8 ), 'a guest: no; another course: as before' );
$GLOBALS['ME'] = parent_account( 'stranger' ); check( is_wp_error( $try() ) && is_wp_error( $try( '9' ) ) && false !== strpos( implode( $GLOBALS['LOG'] ), 'Self-enrolment refused' ), 'a signed-in stranger: no, and logged' );
check( false === $try( 9, false ) && false === $try( 8, false ), 'what somebody else refused stays refused' );
$GLOBALS['CAPS'] = [ 'manage_options' ]; check( is_wp_error( $try() ), 'staff on the front page: no, only in the admin' );
$GLOBALS['ADMIN'] = true; check( true === $try(), 'staff in the admin: yes' ); $GLOBALS['CAPS'] = [ 'manage_tutor' ]; check( true === $try(), 'Tutor\'s staff in the admin: yes' );
$GLOBALS['CAPS'] = [ 'edit_posts' ]; check( is_wp_error( $try() ), 'admin address without the right (as every AJAX request): no' ); $GLOBALS['ADMIN'] = false; $GLOBALS['CAPS'] = [];
check( true === TR_Course_Gate::as_plugin( $try ) && is_wp_error( $try() ), 'the plugin: yes, and shut again afterwards' );
try { TR_Course_Gate::as_plugin( static function () { throw new Exception( 'x' ); } ); } catch ( Exception $e ) {} check( is_wp_error( $try() ), 'shut again after an error too' );
check( true === TR_Course_Gate::as_plugin( static fn() => TR_Course_Gate::as_plugin( $try ) && true === $try() ), 'one inside the other: open until the outer one is done' );
check( false === TR_Course_Gate::filter_guest_attempt( true, 9 ) && true === TR_Course_Gate::filter_guest_attempt( true, 8 ), 'enrolment kept for after sign-in: not for this course' );
$no = TR_Course_Gate::filter_purchase( true, 9 ); check( is_wp_error( $no ) && false !== strpos( $no->get_error_message(), WAY ) && true === TR_Course_Gate::filter_purchase( true, 8 ), 'Tutor\'s cart and checkout: no, with the way in' );
$GLOBALS['POSTMETA'][9]['_tutor_course_product_id'] = '70'; $GLOBALS['POSTMETA'][8]['_tutor_course_product_id'] = '71';
check( false === TR_Course_Gate::filter_product( true, new Fake_Product( 70 ) ) && true === TR_Course_Gate::filter_product( true, new Fake_Product( 71 ) ) && false === TR_Course_Gate::filter_product( false, new Fake_Product( 71 ) ) && true === TR_Course_Gate::filter_product( true, null ), 'WooCommerce: the product of this course cannot be bought, others can' );
check( false !== strpos( TR_Course_Gate::filter_product_message( 'WOO', new Fake_Product( 70 ) ), WAY ) && 'WOO' === TR_Course_Gate::filter_product_message( 'WOO', new Fake_Product( 71 ) ), 'WooCommerce: and says why' );

$ajax = static fn( $c ) => refused( static function () use ( $c ) { $_POST = [ 'course_id' => $c ]; TR_Course_Gate::refuse_ajax(); } );
check( 0 === strpos( $ajax( '9' ), 'json Only a parent can enroll a child' ) && false !== strpos( $ajax( '9' ), WAY ) && '' === $ajax( '8' ) && '' === $ajax( [ '9' ] ) && '' === $ajax( '' ), 'AJAX: refused in words with the address; the rest goes on to Tutor' );
$form = static fn( $c, $a = '_tutor_course_enroll_now' ) => refused( static function () use ( $c, $a ) { $_POST = [ 'tutor_course_id' => $c, 'tutor_course_action' => $a ]; TR_Course_Gate::refuse_form(); } );
check( 0 === strpos( $form( '9' ), 'die 403' ) && false !== strpos( $form( '9' ), 'href="' . WAY . '"' ) && '' === $form( '8' ) && '' === $form( '9', 'other' ), 'the form of "Enroll Now": 403 with a link; other forms and courses untouched' );
$GLOBALS['OPTIONS'][ TR_Online::OPTION ]['enabled'] = 0; check( false !== strpos( $form( '9' ), 'http://example.test/courses/robot/' ) && false === strpos( $ajax( '9' ), 'http' ), 'registration closed: still refused, and no link to a form that is shut' );

fresh(); $GLOBALS['POSTMETA'] = [ 9 => [ '_tutor_is_public_course' => 'yes' ], 8 => [ '_tutor_is_public_course' => 'yes' ] ];
$pub = static fn( $c ) => get_post_meta( $c, '_tutor_is_public_course', true ); check( 'no' === $pub( 9 ) && 'yes' === $pub( 8 ), '"Public course": read as off for this course only' );
$GLOBALS['ADMIN'] = true; $GLOBALS['CAPS'] = [ 'edit_posts' ]; check( 'yes' === $pub( 9 ), '"Public course": staff in the admin see what is really saved' );

// ---- the plugin's own way through the lock
class Locked_Tutor extends Fake_Tutor { public function do_enroll( $c, $o, $u, $f = true ) { $a = TR_Course_Gate::filter_enrollment( true, $c ); return is_wp_error( $a ) || ! $a ? 0 : parent::do_enroll( $c, $o, $u, $f ); } }
fresh(); $GLOBALS['TUTOR'] = new Locked_Tutor(); family( 2 ); check( [ 'Kid1' => 'none', 'Kid2' => 'none' ] === access(), 'registered, not paid: nobody has the course' );
pay( 1 ); check( [ 'Kid1' => 'completed', 'Kid2' => 'completed' ] === access(), 'paid: the plugin opens the course through the lock' );
check( 0 === $GLOBALS['TUTOR']->do_enroll( 9, 0, 555 ) && 0 < $GLOBALS['TUTOR']->do_enroll( 8, 0, 555 ), 'and nobody else can, right after' );
fresh( [ 'trial_days' => 8 ] ); $GLOBALS['TUTOR'] = new Locked_Tutor(); family( 1, true ); check( [ 'Kid1' => 'completed' ] === access(), 'a trial: open at registration, through the lock' );

// ============================================================================
// 3. ?tr_package on the registration form
// ============================================================================
fresh(); db()->add( 'wp_tr_programs', [ 'name' => 'Second course' ] + (array) clone db()->t['wp_tr_programs'][1] );
foreach ( db()->t['wp_tr_programs'] as $id => $row ) { $row->id = $id; } $two = max( array_keys( db()->t['wp_tr_programs'] ) );
$asked = static function ( $v ) { $_GET = null === $v ? [] : [ 'tr_package' => $v ]; $m = new ReflectionMethod( 'TR_Online_Registration', 'asked_package' ); $m->setAccessible( true ); $r = $m->invoke( null, TR_Programs::get_online_packages() ); $_GET = []; return $r; };
check( [ 1, $two, 0, 0, 0, 0 ] === array_map( $asked, [ '1', (string) $two, '99', [ '1' ], 'x', null ] ), 'the course from the address is chosen; an unknown one chooses nothing' );
db()->t['wp_tr_programs'][ $two ]->show_on_online_form = 0; check( 0 === $asked( (string) $two ), 'a package that is not on the form cannot be chosen by its address' );

// ============================================================================
// 4. For staff
// ============================================================================
class Priced_Tutor extends Fake_Tutor { public $price; public function get_raw_course_price( $c ) { return $this->price; } }
$notes = static function ( $regular, $sale = 0, string $type = 'paid' ): array { fresh(); $t = new Priced_Tutor(); $t->price = (object) [ 'regular_price' => $regular, 'sale_price' => $sale ]; $GLOBALS['TUTOR'] = $t; $GLOBALS['POSTMETA'][9]['_tutor_course_price_type'] = $type; return TR_Course_Gate::staff_notices(); };
check( [] === $notes( '47500' ) && [] === $notes( '60000', '47500' ), 'the same price in Tutor: no notice' );
$n = $notes( '40000' ); check( 1 === count( $n ) && false !== strpos( $n[0], 'costs 40,000 RWF in Tutor' ) && false !== strpos( $n[0], 'costs 47,500 RWF for one child' ), 'another price in Tutor: staff are told both' );
$h = box(); check( false === strpos( $h, '40,000' ) && false !== strpos( $h, '47,500 RWF' ), 'parents see the package price, and nothing about the difference' );
check( [] === $notes( '40000', 0, 'free' ) && [] === $notes( null ) && [] === $notes( '' ), 'free in Tutor, or the price is not known: no notice' );
fresh(); $GLOBALS['POSTMETA'][9]['_tutor_is_public_course'] = 'yes'; $GLOBALS['ADMIN'] = true; $GLOBALS['CAPS'] = [ 'edit_posts' ]; $n = TR_Course_Gate::staff_notices(); check( 1 === count( $n ) && false !== strpos( $n[0], 'Public course' ), '"Public course" is on: staff are told' );

echo "\n" . ( $failures ? "{$failures} failure(s), {$passes} passed.\n" : "All {$passes} tests passed.\n" );
exit( $failures ? 1 : 0 );
function child_of( int $n ): int { return (int) rows( 'students' )[ $n ]->wp_user_id; }
