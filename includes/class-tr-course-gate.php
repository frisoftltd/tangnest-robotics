<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * One way into a Robotics course (v0.18.0): the registration form of this
 * plugin. A "Robotics course" is every Tutor course that a package points to.
 *
 * Two jobs, both only for those courses:
 *  - the course page and the course cards show the package's price and
 *    "Enroll your child" in place of Tutor's own price and buttons;
 *  - nobody can enrol themselves. Every enrolment Tutor makes, whatever asked
 *    for it (form, AJAX, sign-in, cart, checkout, WooCommerce, page builder),
 *    goes through EnrollmentModel::do_enroll() and its filter
 *    tutor_allow_course_enrollment. That filter is the lock. The other hooks
 *    here are only there to answer earlier, in plain words.
 *
 * Tutor's is_course_purchasable is left alone on purpose: the lock does not
 * depend on Tutor calling a course free or paid, and forcing "paid" would send
 * Tutor's templates looking for a shop product that may not exist.
 *
 * All filter names were read in Tutor 4.2.5. A filter that another version does
 * not have is simply never called.
 */
class TR_Course_Gate {
	/** The parameter that chooses the course on the registration form. */
	const PACKAGE_ARG = 'tr_package';

	const PUBLIC_META = '_tutor_is_public_course';

	/** @var array<int, object[]>|null Course id => its packages. */
	private static ?array $courses = null;

	/** True only while this plugin itself enrols a child. */
	private static bool $ours = false;

	public function __construct() {
		// The lock, and the places that answer before it.
		add_filter( 'tutor_allow_course_enrollment', [ __CLASS__, 'filter_enrollment' ], 9999, 2 );
		add_filter( 'tutor_allow_guest_attempt_enrollment', [ __CLASS__, 'filter_guest_attempt' ], 9999, 2 );
		add_filter( 'tutor_can_purchase_course', [ __CLASS__, 'filter_purchase' ], 9999, 2 );
		add_action( 'wp_ajax_tutor_course_enrollment', [ __CLASS__, 'refuse_ajax' ], 1 );
		add_action( 'template_redirect', [ __CLASS__, 'refuse_form' ], 5 ); // Tutor's enroll_now() is at 10.
		add_filter( 'woocommerce_is_purchasable', [ __CLASS__, 'filter_product' ], 9999, 2 );
		add_filter( 'woocommerce_cart_product_cannot_be_purchased_message', [ __CLASS__, 'filter_product_message' ], 9999, 2 );
		add_filter( 'get_post_metadata', [ __CLASS__, 'filter_public_course' ], 10, 4 );

		// What is shown.
		foreach ( [ 'free', 'purchasable', 'is_public' ] as $case ) {
			add_filter( 'tutor/course/single/entry-box/' . $case, [ __CLASS__, 'filter_entry_box' ], 9999, 2 );
		}
		add_filter( 'tutor_course_loop_price', [ __CLASS__, 'filter_card' ], 9999, 2 );
		add_filter( 'tutor_enrollment_buttons', [ __CLASS__, 'filter_buttons' ], 9999, 2 );
	}

	// ----------------------------------------------------------- which courses

	/** @return object[] The packages that point to this course, by name. Empty: not a Robotics course. */
	private static function packages( int $course_id ): array {
		if ( null === self::$courses ) {
			self::$courses = [];
			// Every package, archived ones too: a course does not become free because its package is put away.
			foreach ( TR_Programs::get_list( [ 'orderby' => 'name', 'per_page' => 500 ] ) as $package ) {
				if ( (int) ( $package->tutor_course_id ?? 0 ) > 0 ) {
					self::$courses[ (int) $package->tutor_course_id ][] = $package;
				}
			}
		}

		return self::$courses[ $course_id ] ?? [];
	}

	/** After a package was changed. */
	public static function forget(): void {
		self::$courses = null;
	}

	public static function is_managed( int $course_id ): bool {
		return $course_id > 0 && ! empty( self::packages( $course_id ) );
	}

	/** The package a new family would get for this course now, or NULL when registration is closed. */
	public static function open_package( int $course_id ): ?object {
		foreach ( self::packages( $course_id ) as $package ) {
			if ( TR_Programs::qualifies_for_online( $package ) ) {
				return $package;
			}
		}

		return null;
	}

	/** The registration form with this package chosen, or '' when the form is not open. */
	private static function enroll_url( int $course_id ): string {
		$package = self::open_package( $course_id );
		$page    = TR_Online_Registration::open_url();

		return null === $package || '' === $page ? '' : add_query_arg( self::PACKAGE_ARG, (int) $package->id, $page );
	}

	// ---------------------------------------------------------------- the lock

	/** Runs $enroll with the lock open: only for this plugin's own enrolments. */
	public static function as_plugin( callable $enroll ) {
		$before     = self::$ours;
		self::$ours = true;
		try {
			return $enroll();
		} finally {
			self::$ours = $before;
		}
	}

	/** This plugin, WP-CLI, or staff working in the WordPress admin. */
	private static function may_enroll(): bool {
		return self::$ours || ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( is_admin() && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_tutor' ) ) );
	}

	private static function is_locked( int $course_id ): bool {
		return self::is_managed( $course_id ) && ! self::may_enroll();
	}

	private static function message(): string {
		return __( 'Only a parent can enroll a child in this course, with the Tangnest registration form.', 'tangnest-robotics' );
	}

	/** The same words with the address, for places that show plain text only. */
	private static function message_with_address( int $course_id ): string {
		$url = self::enroll_url( $course_id );

		return self::message() . ( '' === $url ? '' : ' ' . $url );
	}

	public static function filter_enrollment( $allow, $course_id = 0 ) {
		if ( is_wp_error( $allow ) || ! $allow || ! self::is_locked( (int) $course_id ) ) {
			return $allow;
		}
		TR_Logger::info( 'Self-enrolment refused', [ 'course_id' => (int) $course_id, 'user_id' => get_current_user_id() ] );

		return new WP_Error( 'tr_course_gate', self::message() );
	}

	public static function filter_guest_attempt( $allow, $course_id = 0 ) {
		return self::is_managed( (int) $course_id ) ? false : $allow;
	}

	/** Tutor's own cart and checkout. */
	public static function filter_purchase( $can, $course_id = 0 ) {
		return self::is_managed( (int) $course_id ) ? new WP_Error( 'tr_course_gate', self::message_with_address( (int) $course_id ) ) : $can;
	}

	/** Answers Tutor's "enroll" AJAX request in words; the lock would only give "Enrollment failed". */
	public static function refuse_ajax(): void {
		$course_id = isset( $_POST['course_id'] ) && is_scalar( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		if ( self::is_locked( $course_id ) ) {
			wp_send_json_error( self::message_with_address( $course_id ) );
		}
	}

	/** The same for the form of Tutor's "Enroll Now" button. */
	public static function refuse_form(): void {
		$course_id = isset( $_POST['tutor_course_id'] ) && is_scalar( $_POST['tutor_course_id'] ) ? absint( $_POST['tutor_course_id'] ) : 0;
		if ( '_tutor_course_enroll_now' !== ( $_POST['tutor_course_action'] ?? '' ) || ! self::is_locked( $course_id ) ) {
			return;
		}
		$url  = self::enroll_url( $course_id );
		$link = '' !== $url ? $url : get_permalink( $course_id );
		wp_die(
			'<p>' . esc_html( self::message() ) . '</p><p><a href="' . esc_url( $link ) . '">' . ( '' !== $url ? esc_html__( 'Enroll your child', 'tangnest-robotics' ) : esc_html__( 'Back to the course', 'tangnest-robotics' ) ) . '</a></p>',
			esc_html__( 'Enroll your child', 'tangnest-robotics' ),
			[ 'response' => 403 ]
		);
	}

	/** The WooCommerce product of a Robotics course cannot be put in the cart: it would take money and open nothing. */
	public static function filter_product( $can, $product = null ) {
		return $can && self::is_managed( self::course_of_product( $product ) ) ? false : $can;
	}

	public static function filter_product_message( $message, $product = null ) {
		$course_id = self::course_of_product( $product );

		return self::is_managed( $course_id ) ? self::message_with_address( $course_id ) : $message;
	}

	private static function course_of_product( $product ): int {
		$product_id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : 0;
		if ( $product_id <= 0 ) {
			return 0;
		}
		self::packages( 0 ); // Fills the list.
		foreach ( array_keys( self::$courses ) as $course_id ) {
			if ( (int) get_post_meta( $course_id, '_tutor_course_product_id', true ) === $product_id ) {
				return $course_id;
			}
		}

		return 0;
	}

	/**
	 * Tutor's "Public course" shows every lesson to everybody. For a Robotics
	 * course the site reads it as off. Staff in the admin see the real value, so
	 * that saving a course never changes it; Robotics → Online tells them.
	 */
	public static function filter_public_course( $value, $post_id = 0, $key = '', $single = false ) {
		if ( self::PUBLIC_META !== $key || null !== $value || ! self::is_managed( (int) $post_id ) || ( is_admin() && current_user_can( 'edit_posts' ) ) ) {
			return $value;
		}

		return [ 'no' ];
	}

	// ------------------------------------------------------------ what is shown

	private static function price( int $course_id ): string {
		$package = self::open_package( $course_id );
		$price   = null === $package ? null : TR_Programs::price_for_count( $package, 1 );

		/* translators: %s: price, e.g. "47,500 RWF" */
		return null === $price ? '' : sprintf( __( '%s per child', 'tangnest-robotics' ), TR_App_Data::amount( $price, 'RWF' ) );
	}

	/** The signed-in parent has an active child in an online family on this course. */
	private static function is_family_parent( int $user_id, int $course_id ): bool {
		foreach ( $user_id > 0 ? TR_Families::get_all_by_user( $user_id ) : [] as $family ) {
			$package = TR_Families::is_online( $family ) && ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
			if ( null !== $package && (int) ( $package->tutor_course_id ?? 0 ) === $course_id && TR_Students::count( [ 'family_id' => (int) $family->id, 'status' => 'active' ] ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * In place of price and "Enroll Now" / "Add to cart". Whoever has the course
	 * never gets here: Tutor shows them "Continue learning".
	 */
	public static function filter_entry_box( $html, $course_id = 0 ) {
		$course_id = (int) $course_id;
		if ( ! self::is_managed( $course_id ) ) {
			return $html;
		}

		return '<div class="tr-course-box">' . self::box( $course_id, 'tutor-btn tutor-btn-primary tutor-btn-lg tutor-btn-block tutor-mt-24', true ) . '</div>';
	}

	/** The course card in lists. Tutor's own "Continue learning" stays for those who have the course. */
	public static function filter_card( $html, $course_id = 0 ) {
		$course_id = (int) $course_id;
		if ( ! self::is_managed( $course_id ) || ! TR_Online::tutor_available() || tutor_utils()->is_enrolled( $course_id, get_current_user_id() )
			|| ( is_callable( [ tutor_utils(), 'has_user_course_content_access' ] ) && tutor_utils()->has_user_course_content_access( get_current_user_id(), $course_id ) ) ) {
			return $html;
		}

		return '<div class="tr-course-box tr-course-box--card">' . self::box( $course_id, 'tutor-btn tutor-btn-outline-primary tutor-btn-md tutor-btn-block tutor-mt-12', false ) . '</div>';
	}

	private static function box( int $course_id, string $button, bool $full ): string {
		$user      = wp_get_current_user();
		$dashboard = TR_Parent_Dashboard::get_url();
		$link      = static function ( string $url, string $class, string $words ): string {
			return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $words ) . '</a>';
		};

		if ( is_user_logged_in() && TR_Online::is_child_user( $user ) ) {
			return '<p class="tutor-fs-6">' . esc_html__( 'This course is not open for you yet. Please ask your parent.', 'tangnest-robotics' ) . '</p>';
		}
		if ( is_user_logged_in() && '' !== $dashboard && self::is_family_parent( (int) $user->ID, $course_id ) ) {
			return '<p class="tutor-fs-6">' . esc_html__( 'Your children are enrolled.', 'tangnest-robotics' ) . '</p>' . $link( $dashboard, $button, __( 'Open the parent dashboard', 'tangnest-robotics' ) );
		}

		$price = self::price( $course_id );
		$url   = self::enroll_url( $course_id );
		$html  = '' === $price ? '' : '<p class="tr-course-box__price tutor-fs-4 tutor-fw-bold tutor-color-black">' . esc_html( $price ) . '</p>';
		$html .= '' !== $url
			? $link( $url, $button, __( 'Enroll your child', 'tangnest-robotics' ) )
			: '<p class="tutor-fs-6">' . esc_html__( 'Registration is not open at the moment.', 'tangnest-robotics' ) . '</p>';
		if ( $full && '' !== $dashboard ) {
			$html .= '<p class="tutor-fs-7 tutor-mt-20">' . esc_html__( 'Already registered?', 'tangnest-robotics' ) . ' ' . $link( $dashboard, 'tr-course-box__dashboard', __( 'Open your parent dashboard', 'tangnest-robotics' ) ) . '</p>';
		}

		return $html;
	}

	/** Pages made with Tutor's page builder blocks: no enrol, cart or "public" buttons. */
	public static function filter_buttons( $buttons, $course_id = 0 ) {
		if ( is_object( $buttons ) && self::is_managed( (int) $course_id ) ) {
			$buttons->show_enroll_btn      = false;
			$buttons->show_add_to_cart_btn = false;
			$buttons->show_view_cart_btn   = false;
		}

		return $buttons;
	}

	// --------------------------------------------------------------- for staff

	/** @return string[] What staff should put right in Tutor. Shown on Robotics → Online only, never to parents. */
	public static function staff_notices(): array {
		if ( ! TR_Online::tutor_available() ) {
			return [];
		}
		self::packages( 0 );
		$notices = [];
		foreach ( array_keys( self::$courses ) as $course_id ) {
			$title   = get_the_title( $course_id );
			$package = self::open_package( $course_id );
			$ours    = null === $package ? null : TR_Programs::price_for_count( $package, 1 );
			$tutors  = self::tutor_price( $course_id );
			if ( null !== $ours && null !== $tutors && abs( $ours - $tutors ) >= 0.01 ) {
				/* translators: 1: course, 2: price in Tutor, 3: price of the package, 4: package */
				$notices[] = sprintf( __( '"%1$s" costs %2$s in Tutor, but the package "%4$s" costs %3$s for one child. Parents see and pay the package price. Make the two prices the same.', 'tangnest-robotics' ), $title, TR_App_Data::amount( $tutors, 'RWF' ), TR_App_Data::amount( $ours, 'RWF' ), $package->name );
			}
			if ( 'yes' === get_post_meta( $course_id, self::PUBLIC_META, true ) ) {
				/* translators: %s: course */
				$notices[] = sprintf( __( '"%s" is a "Public course" in Tutor, which would show its lessons to everybody. This plugin blocks that. Please switch "Public course" off in Tutor.', 'tangnest-robotics' ), $title );
			}
		}

		return $notices;
	}

	/** What Tutor asks for the course, or NULL: free, or not known (for example with WooCommerce off). */
	private static function tutor_price( int $course_id ): ?float {
		$tutor = tutor_utils();
		if ( 'paid' !== get_post_meta( $course_id, '_tutor_course_price_type', true ) || ! is_callable( [ $tutor, 'get_raw_course_price' ] ) ) {
			return null;
		}
		$price = $tutor->get_raw_course_price( $course_id );
		$now   = (float) ( $price->sale_price ?? 0 ) > 0 ? $price->sale_price : ( $price->regular_price ?? 0 );

		return (float) $now > 0 ? (float) $now : null;
	}
}
