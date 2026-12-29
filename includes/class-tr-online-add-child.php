<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * "Add a child" on the parent dashboard, and the same thing done by staff
 * (v0.15.0).
 *
 *   Online family (or a signed-in parent without one): form → "Show price" →
 *   "Confirm" → account, invoice and invoice line, together or not at all.
 *   Programme or camp family: a short request that emails Tangnest. Nothing
 *   is created.
 *
 * Rules that matter:
 *   - the parent and the family come from the signed-in account, never from
 *     the form; a child's account can never add a child;
 *   - the price is worked out here, again, inside the transaction. If it is no
 *     longer what the parent was shown, nothing is created and the new price
 *     is shown;
 *   - a form works once (a refresh creates nothing), and one parent can add
 *     once a minute;
 *   - the child's password is on the page that answers "Confirm" and in one
 *     email to the parent. It is never logged or shown to staff; the encrypted
 *     copy for the parent's dashboard is TR_Child_Passwords (v0.15.1).
 */
class TR_Online_Add_Child {
	const QUERY_ARG    = 'tr_add_child';
	const NONCE_ACTION = 'tr_add_child';
	const ANCHOR       = 'tr-add-child';

	const LOCK_PREFIX  = 'tr_add_child_lock_';
	const USED_PREFIX  = 'tr_add_child_used_';
	const LOCK_SECONDS = MINUTE_IN_SECONDS;
	const TOKEN_AGE    = DAY_IN_SECONDS;

	/** Per-request state shared between the handler and the dashboard template. Holds the one-time passwords; never persisted. */
	private static array $state = [];

	public function __construct() {
		add_action( 'template_redirect', [ __CLASS__, 'maybe_handle' ], 8 );

		if ( is_admin() ) {
			add_action( 'admin_notices', [ 'TR_Invoice_Lines', 'render_upgrade_warning' ] );
		}
	}

	// ------------------------------------------------------------- who and what

	/** A child's login can never add a child. A staff account only when it is also a parent's: staff add children on the family screen. */
	public static function user_may_add( int $user_id ): bool {
		return $user_id > 0 && ! TR_Online::is_child_user( $user_id )
			&& ( ! user_can( $user_id, 'edit_posts' ) || null !== TR_Families::get_by_user( $user_id ) );
	}

	/** The parent's programme or camp family, for the request form. */
	private static function request_family( int $user_id ): ?object {
		foreach ( TR_Families::get_all_by_user( $user_id ) as $family ) {
			if ( ! TR_Families::is_online( $family ) ) {
				return $family;
			}
		}

		return null;
	}

	/** @param string $mode 'online' | 'request' */
	public static function url( string $mode = 'online' ): string {
		$dashboard = TR_Parent_Dashboard::get_url();

		return '' === $dashboard ? '' : add_query_arg( self::QUERY_ARG, $mode, $dashboard ) . '#' . self::ANCHOR;
	}

	/** The tile at the end of the children list. NULL: a signed-in parent with no family yet. */
	public static function render_tile( ?object $family ): void {
		$mode = null === $family || TR_Families::is_online( $family ) ? 'online' : 'request';
		echo '<a class="tr-dashboard__add-child" href="' . esc_url( self::url( $mode ) ) . '">' . esc_html__( '+ Add another child', 'tangnest-robotics' ) . '</a>';
	}

	public static function contact_message(): string {
		return __( 'We cannot add this child online. Please contact Tangnest and we will help.', 'tangnest-robotics' );
	}

	// -------------------------------------------------------------------- price

	/**
	 * What adding children costs and when the course opens.
	 *
	 * New invoice = price for all children together, minus what is already on
	 * the invoices of the children who are there now. The amounts on the
	 * invoice LINES are used, so a staff discount never changes the next price.
	 *
	 * @param object|null $family NULL: the parent has no online family yet.
	 * @return array{ok:bool, reason:string, amount:float, shares:float[], mode:string, due:string, days:int, declined:string, key:string}
	 *         mode: pay_first | trial_new | trial_join
	 */
	public static function quote( ?object $family, ?object $package, int $adding, string $phone = '', bool $by_staff = false ): array {
		$no = static function ( string $reason ): array {
			return [ 'ok' => false, 'reason' => $reason, 'amount' => 0.0, 'shares' => [], 'mode' => 'pay_first', 'due' => '', 'days' => 0, 'declined' => '', 'key' => '' ];
		};

		if ( ! TR_Invoice_Lines::upgrade_ok() ) {
			return $no( 'upgrade' );
		}
		if ( ! $by_staff && ! TR_Online_Registration::is_enabled() ) {
			return $no( 'closed' );
		}
		if ( null === $package || 'active' !== $package->status || (int) ( $package->tutor_course_id ?? 0 ) <= 0 ) {
			return $no( 'package' );
		}

		$students = [];
		if ( null !== $family ) {
			if ( 'active' !== $family->status ) {
				return $no( 'inactive' );
			}
			$students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'status' => 'active', 'orderby' => 'id', 'per_page' => 50 ] );
		}

		$total = count( $students ) + $adding;
		if ( $adding < 1 || $total > TR_Online::MAX_CHILDREN ) {
			return $no( 'limit' );
		}

		// What the current children's invoices add up to, before any discount. A cancelled invoice is not valid.
		$invoiced = [];
		if ( null !== $family ) {
			foreach ( TR_Invoice_Lines::get_by_family( (int) $family->id ) as $line ) {
				if ( 'cancelled' === $line->invoice_status ) {
					continue;
				}
				if ( (int) $line->package_id !== (int) $package->id ) {
					return $no( 'course_changed' );
				}
				$invoiced[ (int) $line->student_id ] = ( $invoiced[ (int) $line->student_id ] ?? 0.0 ) + (float) $line->amount;
			}
		}
		$already = 0.0;
		foreach ( $students as $student ) {
			if ( ! isset( $invoiced[ (int) $student->id ] ) ) {
				return $no( 'not_invoiced' );
			}
			$already += $invoiced[ (int) $student->id ];
		}

		$price = TR_Families::price_for_child_count( (int) $package->id, $total );
		if ( null === $price ) {
			return $no( 'no_price' );
		}
		$amount = round( $price - $already, 2 );
		if ( $amount <= 0 ) {
			return $no( 'zero' );
		}

		$out = [
			'ok'       => true,
			'reason'   => '',
			'amount'   => $amount,
			'shares'   => self::shares( (int) $package->id, count( $students ), $adding, $amount ),
			'mode'     => 'pay_first',
			'due'      => current_time( 'Y-m-d' ),
			'days'     => 0,
			'declined' => '',
		];

		if ( null === $family ) {
			$trial = TR_Online_Trials::decide( $package, $phone, $adding );
			if ( $trial['grant'] ) {
				$out = array_merge( $out, [ 'mode' => 'trial_new', 'due' => $trial['end_date'], 'days' => $trial['days'] ] );
			} elseif ( 'none' !== $trial['reason'] ) {
				$out['declined'] = $trial['reason'];
			}
		} elseif ( TR_Online_Trials::STATUS_ACTIVE === TR_Online_Trials::status( $family ) && TR_Online_Trials::days_left( $family ) >= 0 ) {
			// A running trial takes the new child in, with the same last day — if the course has a place.
			$seats = TR_Online_Trials::seats_left( (int) $package->tutor_course_id );
			if ( TR_Online::tutor_available() && ( null === $seats || $seats >= $adding ) ) {
				$out = array_merge( $out, [ 'mode' => 'trial_join', 'due' => TR_Online_Trials::end_date( $family ) ] );
			} else {
				$out['declined'] = 'seats';
			}
		}

		$out['key'] = implode( '|', [ number_format( $amount, 2, '.', '' ), $out['mode'], $out['due'], (int) $package->id ] );

		return $out;
	}

	/** One share per new child; they add up to the new invoice. @return float[] */
	private static function shares( int $package_id, int $current, int $adding, float $amount ): array {
		$all = TR_Invoice_Lines::split( $package_id, $current + $adding, (float) TR_Families::price_for_child_count( $package_id, $current + $adding ) );
		$new = array_slice( $all, $current );

		// The first new child takes any difference (for example when a sibling has left).
		$new[0] = round( $new[0] + $amount - array_sum( $new ), 2 );

		return $new[0] >= 0 ? $new : array_merge( [ $amount ], array_fill( 0, max( 0, $adding - 1 ), 0.0 ) );
	}

	// ----------------------------------------------------------------- creation

	/**
	 * Creates the children, their accounts, ONE invoice and its lines — or
	 * nothing. Parents and staff both end up here.
	 *
	 * @param object|null $family       NULL: an online family is created for this parent.
	 * @param array       $children     Validated: [ first_name, last_name, email ] each.
	 * @param array       $consent      text, source.
	 * @param string      $expected_key The quote the parent confirmed; '' = whatever it is now (staff).
	 * @return array{ok:bool, reason:string, family_id:int, invoice_id:int, credentials:array, quote:array, opened:bool, open_failed:bool}
	 */
	private static function create( int $parent_id, ?object $family, object $package, array $children, array $consent, string $expected_key, string $phone, int $recorded_by ): array {
		global $wpdb;

		$is_new      = null === $family;
		$family_id   = $is_new ? 0 : (int) $family->id;
		$child_users = [];
		$quote       = [];
		$fail        = static function ( string $reason, array $quote = [] ): array {
			return [ 'ok' => false, 'reason' => $reason, 'family_id' => 0, 'invoice_id' => 0, 'credentials' => [], 'quote' => $quote, 'opened' => false, 'open_failed' => false ];
		};

		$wpdb->query( 'START TRANSACTION' );

		try {
			if ( ! $is_new ) {
				// Holds the family's row, then reads it again: the price must be right for the children there are NOW.
				$wpdb->query( $wpdb->prepare( 'SELECT id FROM ' . TR_DB::table_families() . ' WHERE id = %d FOR UPDATE', [ $family_id ] ) );
				$family = TR_Families::get( $family_id );
				if ( null === $family || (int) $family->parent_user_id !== $parent_id || ! TR_Families::is_online( $family ) ) {
					throw new RuntimeException( 'family changed' );
				}
			}

			$quote = self::quote( $family, $package, count( $children ), $phone, $recorded_by > 0 );
			if ( ! $quote['ok'] || ( '' !== $expected_key && $expected_key !== $quote['key'] ) ) {
				$wpdb->query( 'ROLLBACK' );

				return $fail( $quote['ok'] ? 'price_changed' : $quote['reason'], $quote );
			}

			$today = current_time( 'Y-m-d' );
			if ( $is_new ) {
				[ $start, $end ] = TR_Programs::registration_dates( $package, $today );

				$family_id = TR_Families::insert( [
					'parent_user_id'     => $parent_id,
					'family_type'        => TR_Families::online_type(),
					'package_id'         => (int) $package->id,
					'monthly_amount'     => $quote['amount'],
					'months_paid'        => 0,
					'currency'           => 'RWF',
					'billing_day'        => null,
					'program_start_date' => $start,
					'program_end_date'   => $end,
					'status'             => 'active',
				] );
				$family = $family_id > 0 ? TR_Families::get( $family_id ) : null;
				if ( null === $family || (int) $family->parent_user_id !== $parent_id || ! TR_Families::is_online( $family ) ) {
					throw new RuntimeException( 'online family not created' );
				}
				if ( 'trial_new' === $quote['mode'] && ! TR_Online_Trials::start_trial( $family_id, $quote['days'], $quote['due'], TR_Online_Trials::phone_digits( $phone ) ) ) {
					throw new RuntimeException( 'trial not recorded' );
				}
			} else {
				$start = TR_Families::is_date_set( $family->program_start_date ) ? $family->program_start_date : $today;
				$end   = TR_Families::is_date_set( $family->program_end_date ) ? $family->program_end_date : $today;
				if ( ! TR_Families::add_to_amount( $family_id, $quote['amount'] ) ) {
					throw new RuntimeException( 'family amount not updated' );
				}
			}

			$made = TR_Online::create_children_with_invoice(
				$family_id,
				$package,
				$children,
				$quote['shares'],
				[ 'amount' => $quote['amount'], 'start' => $start, 'end' => $end, 'due' => $quote['due'], 'is_trial' => 'pay_first' !== $quote['mode'] ],
				[ 'text' => $consent['text'], 'source' => $consent['source'], 'parent_user_id' => $parent_id, 'recorded_by' => $recorded_by ],
				$child_users
			);

			if ( $is_new ) {
				TR_Family_Events::record( $family_id, 'online_registered', sprintf( /* translators: 1: course package name, 2: child count, 3: total */ __( 'Registered online for %1$s — %2$d child(ren), %3$s RWF', 'tangnest-robotics' ), $package->name, count( $children ), number_format( $quote['amount'], 0 ) ), null, (string) $package->id );
			}
			foreach ( $children as $child ) {
				TR_Family_Events::record( $family_id, 'child_added', sprintf( /* translators: %s: child's full name */ __( '%s added', 'tangnest-robotics' ), trim( $child['first_name'] . ' ' . $child['last_name'] ) ), null, null, $recorded_by );
			}
			TR_Family_Events::record( $family_id, 'invoice_created', sprintf( /* translators: 1: package name, 2: amount */ __( 'Course invoice created for %1$s (%2$s RWF)', 'tangnest-robotics' ), $package->name, number_format( $quote['amount'], 0 ) ), null, (string) $made['invoice_id'], $recorded_by );

			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'commit failed' );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			foreach ( array_keys( $child_users ) as $child_user_id ) {
				clean_user_cache( (int) $child_user_id );
			}
			TR_Logger::error( 'Add a child: rolled back, nothing was saved', [ 'parent_user_id' => $parent_id, 'family_id' => $family_id, 'reason' => $e->getMessage() ] );

			return $fail( 'error', $quote );
		}

		TR_Logger::info( 'Add a child: done', [ 'family_id' => $family_id, 'invoice_id' => $made['invoice_id'], 'children' => count( $children ), 'mode' => $quote['mode'], 'by' => $recorded_by > 0 ? 'staff' : 'parent' ] );

		// Saved. Nothing below may undo it.
		$opened      = false;
		$open_failed = false;
		if ( 'pay_first' !== $quote['mode'] ) {
			try {
				if ( $is_new ) {
					TR_Family_Events::record( $family_id, 'online_trial_started', sprintf( /* translators: 1: days, 2: end date */ __( 'Free trial started — %1$d days, ends %2$s', 'tangnest-robotics' ), $quote['days'], $quote['due'] ) );
				}
				$opened = ! empty( TR_Online::enroll_trial( $family_id, $made['invoice_id'] )['ok'] );
			} catch ( \Throwable $e ) {
				TR_Logger::error( 'Add a child: enrollment failed', [ 'family_id' => $family_id, 'reason' => $e->getMessage() ] );
			}
			$open_failed = ! $opened;
		} elseif ( $is_new && '' !== $quote['declined'] ) {
			update_user_meta( $parent_id, TR_Online_Trials::META_DECLINED, $quote['declined'] );
		}

		try {
			$parent = get_userdata( $parent_id );
			if ( $parent ) {
				TR_Online_Registration::send_credentials_email( $parent, $package, $made['credentials'], $opened ? $quote['due'] : '', $open_failed );
				if ( $is_new && $opened ) {
					TR_Online_Trials::send_started_email( TR_Families::get( $family_id ), TR_Invoices::get( $made['invoice_id'] ), (string) $package->name );
				}
				self::notify_office( $parent, $package, $children, $made['invoice_id'], $quote, $family_id, $recorded_by );
			}
		} catch ( \Throwable $e ) {
			TR_Logger::error( 'Add a child: an email failed after saving', [ 'family_id' => $family_id, 'reason' => $e->getMessage() ] );
		}

		return [ 'ok' => true, 'reason' => '', 'family_id' => $family_id, 'invoice_id' => $made['invoice_id'], 'credentials' => $made['credentials'], 'quote' => $quote, 'opened' => $opened, 'open_failed' => $open_failed ];
	}

	/** No usernames or passwords here. */
	private static function notify_office( WP_User $parent, object $package, array $children, int $invoice_id, array $quote, int $family_id, int $recorded_by ): void {
		$names = implode( ', ', array_map( static function ( $c ) {
			return trim( $c['first_name'] . ' ' . $c['last_name'] );
		}, $children ) );

		$body  = '<p>' . ( $recorded_by > 0 ? esc_html__( 'Staff added a child to an online family.', 'tangnest-robotics' ) : esc_html__( 'A parent added a child to the online course.', 'tangnest-robotics' ) ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Parent:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $parent->display_name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Email:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $parent->user_email ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Child:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $names ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Course:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $package->name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Invoice:', 'tangnest-robotics' ) . '</strong> #' . (int) $invoice_id . ', ' . esc_html( number_format( $quote['amount'], 0 ) ) . ' RWF, ' . esc_html( sprintf( /* translators: %s: date */ __( 'due %s', 'tangnest-robotics' ), $quote['due'] ) ) . '</p>';
		$body .= self::family_link( $family_id );

		TR_Notifications::send( TR_Online_Registration::notify_email(), __( 'A child was added to the online course', 'tangnest-robotics' ), $body );
	}

	private static function family_link( int $family_id ): string {
		// The page name is written out: TR_Admin_Menu is not loaded on the public side.
		$url = add_query_arg( [ 'page' => 'tangnest-robotics-families', 'action' => 'edit', 'id' => $family_id ], admin_url( 'admin.php' ) );

		return '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the family', 'tangnest-robotics' ) . '</a></p>';
	}

	// ----------------------------------------- once per form, once per minute

	/** A form's single-use code: random part, time and a signature that ties both to this parent. */
	private static function make_token( int $user_id ): string {
		$random = bin2hex( random_bytes( 16 ) );
		$time   = time();

		return $random . '.' . $time . '.' . self::sign( $random, $time, $user_id );
	}

	private static function sign( string $random, int $time, int $user_id ): string {
		return substr( hash_hmac( 'sha256', "tr_add_child|{$random}|{$time}|{$user_id}", wp_salt( 'nonce' ) ), 0, 32 );
	}

	/** The random part of a genuine, unexpired code, else ''. */
	private static function read_token( $token, int $user_id ): string {
		if ( ! is_string( $token ) || ! preg_match( '/^([a-f0-9]{32})\.(\d{9,11})\.([a-f0-9]{32})$/', $token, $m ) ) {
			return '';
		}
		$age = time() - (int) $m[2];

		return $age >= 0 && $age <= self::TOKEN_AGE && hash_equals( self::sign( $m[1], (int) $m[2], $user_id ), $m[3] ) ? $m[1] : '';
	}

	/**
	 * Writes a row only one request can write; the database decides which.
	 * With $ttl, a row older than that counts as gone.
	 */
	private static function claim( string $name, int $ttl = 0 ): bool {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", [ $name, time() ] ) );
		if ( 1 === (int) $wpdb->rows_affected ) {
			return true;
		}
		if ( $ttl <= 0 ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d", [ time(), $name, time() - $ttl ] ) );

		return 1 === (int) $wpdb->rows_affected;
	}

	private static function release( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", [ $name ] ) );
	}

	/** Codes and locks of forms that have long expired. */
	private static function sweep(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND CAST(option_value AS UNSIGNED) < %d",
			[ $wpdb->esc_like( self::USED_PREFIX ) . '%', $wpdb->esc_like( self::LOCK_PREFIX ) . '%', time() - 2 * self::TOKEN_AGE ]
		) );
	}

	// ---------------------------------------------------------- parent: handler

	public static function maybe_handle(): void {
		$is_post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['tr_add_child_form'] );
		if ( ! $is_post && ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		$page_id = (int) get_option( TR_Parent_Dashboard::OPTION_PAGE_ID, 0 );
		$user_id = get_current_user_id();
		if ( $page_id <= 0 || ! is_page( $page_id ) || $user_id <= 0 ) {
			return;
		}
		nocache_headers();

		if ( ! self::user_may_add( $user_id ) ) {
			if ( $is_post ) {
				TR_Logger::warning( 'Add a child refused: this account may not add children', [ 'user_id' => $user_id ] );
			}
			return;
		}

		$mode = sanitize_key( wp_unslash( $is_post ? $_POST['tr_add_child_form'] : $_GET[ self::QUERY_ARG ] ) );
		if ( 'request' === $mode ) {
			$family = self::request_family( $user_id );
			if ( null !== $family ) {
				self::$state = $is_post ? self::handle_request( $user_id, $family ) : [ 'mode' => 'request', 'step' => 'form' ];
				self::$state['family_id'] = (int) $family->id;
				return;
			}
		}

		$family      = TR_Families::get_online_by_user( $user_id );
		self::$state = self::handle_online( $user_id, $family, $is_post );
		if ( empty( self::$state['family_id'] ) ) {
			self::$state['family_id'] = null !== $family ? (int) $family->id : 0;
		}
	}

	private static function nonce_ok(): bool {
		return (bool) wp_verify_nonce( isset( $_POST['tr_add_child_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['tr_add_child_nonce'] ) ) : '', self::NONCE_ACTION );
	}

	private static function posted( string $key ): string {
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function expired_message(): string {
		return __( 'This form has expired. Please try again.', 'tangnest-robotics' );
	}

	private static function handle_online( int $user_id, ?object $family, bool $is_post ): array {
		$state = [ 'mode' => 'online', 'step' => 'form', 'errors' => [], 'general' => '', 'values' => [], 'family' => $family, 'packages' => [] ];

		// Is this possible at all? Then only the contact message is shown, never a form that cannot work.
		$package = null;
		if ( null !== $family ) {
			$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
			$first   = self::quote( $family, $package, 1 );
			$reason  = $first['ok'] ? '' : $first['reason'];
		} else {
			$state['packages'] = TR_Programs::get_online_packages();
			$reason            = ! TR_Invoice_Lines::upgrade_ok() ? 'upgrade' : ( ! TR_Online_Registration::is_enabled() || empty( $state['packages'] ) ? 'closed' : '' );
		}
		// A form sent twice must say "already added", even when that child was the last one possible.
		$token = $is_post ? self::read_token( self::posted( 'tr_add_child_token' ), $user_id ) : '';
		if ( '' !== $token && self::is_used( $token ) ) {
			return array_merge( $state, [ 'step' => 'message', 'message' => self::already_message() ] );
		}
		if ( '' !== $reason ) {
			TR_Logger::info( 'Add a child: not possible online', [ 'user_id' => $user_id, 'family_id' => $family ? (int) $family->id : 0, 'reason' => $reason ] );

			return array_merge( $state, [ 'step' => 'message', 'message' => self::contact_message() ] );
		}
		$state['package'] = $package;
		if ( ! $is_post ) {
			return $state;
		}

		$state['values'] = [
			'child_first_name' => self::posted( 'child_first_name' ),
			'child_last_name'  => self::posted( 'child_last_name' ),
			'child_email'      => isset( $_POST['child_email'] ) && is_string( $_POST['child_email'] ) ? sanitize_email( wp_unslash( $_POST['child_email'] ) ) : '',
			'phone'            => self::posted( 'phone' ),
			'package_id'       => absint( self::posted( 'package_id' ) ),
			'consent'          => '1' === self::posted( 'consent' ),
			'trial_terms'      => '1' === self::posted( 'trial_terms' ),
		];

		if ( ! self::nonce_ok() ) {
			return array_merge( $state, [ 'general' => self::expired_message() ] );
		}

		$step = self::posted( 'tr_add_child_step' );
		if ( 'edit' === $step ) {
			return $state;
		}

		// Everything is checked again at every step; hidden fields are not trusted either.
		$values = $state['values'];
		if ( null === $family ) {
			foreach ( $state['packages'] as $candidate ) {
				if ( (int) $candidate->id === $values['package_id'] ) {
					$package = $candidate;
				}
			}
			if ( null === $package ) {
				$state['errors']['package_id'] = __( 'Please choose one of the courses listed.', 'tangnest-robotics' );
			}
		}

		$phone = self::stored_phone( $user_id );
		if ( null === $family && '' === $phone ) {
			$phone = TR_Camp_Registration::normalize_phone( $values['phone'] );
			if ( ! TR_Camp_Registration::is_valid_phone( $phone ) ) {
				$state['errors']['phone'] = __( 'Phone must be the full international number, starting with + and the country code — e.g. +250788123456.', 'tangnest-robotics' );
			}
		}

		$parent = get_userdata( $user_id );
		[ $children, $child_error ] = TR_Online_Registration::clean_children(
			[ [ 'first_name' => $values['child_first_name'], 'last_name' => $values['child_last_name'], 'email' => $values['child_email'] ] ],
			[ strtolower( (string) $parent->user_email ) => true ]
		);
		if ( '' !== $child_error || empty( $children ) ) {
			$state['errors']['child'] = '' !== $child_error ? $child_error : __( 'Please enter the child\'s first and last name.', 'tangnest-robotics' );
		}
		if ( ! $values['consent'] ) {
			$state['errors']['consent'] = __( 'Please confirm you are the parent or guardian and consent to the account being created.', 'tangnest-robotics' );
		}

		$quote = null !== $package ? self::quote( $family, $package, 1, $phone ) : null;
		if ( null !== $quote && ! $quote['ok'] ) {
			return array_merge( $state, [ 'step' => 'message', 'message' => self::contact_message() ] );
		}
		if ( null !== $quote && 'trial_new' === $quote['mode'] && ! $values['trial_terms'] ) {
			$state['errors']['trial_terms'] = __( 'Please tick the box to confirm you understand the free trial terms.', 'tangnest-robotics' );
		}
		if ( ! empty( $state['errors'] ) ) {
			return $state;
		}

		$state = array_merge( $state, [ 'package' => $package, 'quote' => $quote, 'child' => $children[0], 'token' => self::make_token( $user_id ) ] );
		if ( 'confirm' !== $step ) {
			return array_merge( $state, [ 'step' => 'quote' ] );
		}

		// ---- Confirm
		if ( '' === $token ) {
			return array_merge( $state, [ 'step' => 'quote', 'general' => self::expired_message() ] );
		}
		if ( self::posted( 'tr_add_child_quote' ) !== $quote['key'] ) {
			return array_merge( $state, [ 'step' => 'quote', 'general' => self::changed_message() ] );
		}
		$blocked = self::take( $user_id, $token );
		if ( 'used' === $blocked ) {
			return array_merge( $state, [ 'step' => 'message', 'message' => self::already_message() ] );
		}
		if ( 'busy' === $blocked ) {
			return array_merge( $state, [ 'step' => 'quote', 'general' => __( 'A child was added a moment ago. Please wait one minute, then press Confirm again.', 'tangnest-robotics' ) ] );
		}

		$result = self::create( $user_id, $family, $package, $children, [ 'text' => TR_Online::parent_consent_text(), 'source' => 'parent dashboard' ], $quote['key'], $phone, 0 );
		if ( ! $result['ok'] ) {
			self::release( self::LOCK_PREFIX . $user_id );
			if ( 'price_changed' === $result['reason'] ) {
				return array_merge( $state, [ 'step' => 'quote', 'quote' => $result['quote'], 'general' => self::changed_message() ] );
			}

			return 'error' === $result['reason']
				? array_merge( $state, [ 'step' => 'quote', 'general' => __( 'Something went wrong on our side and nothing was saved. Please try again in a moment, or contact Tangnest.', 'tangnest-robotics' ) ] )
				: array_merge( $state, [ 'step' => 'message', 'message' => self::contact_message() ] );
		}
		if ( '' === self::stored_phone( $user_id ) && '' !== $phone ) {
			update_user_meta( $user_id, 'phone_number', $phone );
		}

		return array_merge( $state, [ 'step' => 'done', 'result' => $result, 'family_id' => $result['family_id'] ] );
	}

	/** @return string '' (go ahead) | 'used' (this form was already sent) | 'busy' (this parent added a child less than a minute ago) */
	private static function take( int $user_id, string $token ): string {
		self::sweep();
		if ( ! self::claim( self::USED_PREFIX . $token ) ) {
			return 'used';
		}
		if ( ! self::claim( self::LOCK_PREFIX . $user_id, self::LOCK_SECONDS ) ) {
			self::release( self::USED_PREFIX . $token );
			return 'busy';
		}

		return '';
	}

	private static function is_used( string $token ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", [ self::USED_PREFIX . $token ] ) );
	}

	private static function already_message(): string {
		return __( 'This form was already sent, and the child is only added once. The username and password were emailed to you. You can also get a new password below.', 'tangnest-robotics' );
	}

	private static function changed_message(): string {
		return __( 'The price or the dates have changed since you last saw them. Please check them and press Confirm again.', 'tangnest-robotics' );
	}

	private static function stored_phone( int $user_id ): string {
		$phone = TR_Camp_Registration::normalize_phone( (string) get_user_meta( $user_id, 'phone_number', true ) );

		return TR_Camp_Registration::is_valid_phone( $phone ) ? $phone : '';
	}

	/** Programme or camp family: tell Tangnest, create nothing. */
	private static function handle_request( int $user_id, object $family ): array {
		$state = [ 'mode' => 'request', 'step' => 'form', 'errors' => [], 'general' => '', 'values' => [
			'child_first_name' => self::posted( 'child_first_name' ),
			'child_last_name'  => self::posted( 'child_last_name' ),
			'notes'            => mb_substr( self::posted( 'notes' ), 0, 200 ),
		] ];
		$values = $state['values'];
		$thanks = [ 'step' => 'message', 'message' => __( 'Thank you, Tangnest will contact you.', 'tangnest-robotics' ) ];

		$token = self::read_token( self::posted( 'tr_add_child_token' ), $user_id );
		if ( ! self::nonce_ok() || '' === $token ) {
			return array_merge( $state, [ 'general' => self::expired_message() ] );
		}
		if ( '' === $values['child_first_name'] || '' === $values['child_last_name'] ) {
			$state['errors']['child'] = __( 'Please enter the child\'s first and last name.', 'tangnest-robotics' );
		} elseif ( mb_strlen( $values['child_first_name'] ) > 60 || mb_strlen( $values['child_last_name'] ) > 60 ) {
			$state['errors']['child'] = __( 'Names must be 60 characters or fewer.', 'tangnest-robotics' );
		}
		if ( ! empty( $state['errors'] ) ) {
			return $state;
		}

		$blocked = self::take( $user_id, $token );
		if ( 'used' === $blocked ) {
			return array_merge( $state, $thanks );
		}
		if ( 'busy' === $blocked ) {
			return array_merge( $state, [ 'general' => __( 'You sent a request a moment ago. Please wait one minute, then try again.', 'tangnest-robotics' ) ] );
		}

		$parent = get_userdata( $user_id );
		$name   = trim( $values['child_first_name'] . ' ' . $values['child_last_name'] );
		$is_camp = TR_Families::is_camp( $family );

		TR_Family_Events::record( (int) $family->id, 'child_requested', mb_substr( sprintf( /* translators: %s: child's full name */ __( 'The parent asked to add a child: %s', 'tangnest-robotics' ), $name ) . ( '' !== $values['notes'] ? ' — ' . $values['notes'] : '' ), 0, 250 ) );

		$body  = '<p>' . esc_html__( 'A parent asks to add a child. Nothing was created: please contact the parent.', 'tangnest-robotics' ) . '</p>';
		$body .= '<p><strong>' . esc_html__( 'Parent:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $parent->display_name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Email:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $parent->user_email ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Phone:', 'tangnest-robotics' ) . '</strong> ' . esc_html( (string) get_user_meta( $user_id, 'phone_number', true ) ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Family type:', 'tangnest-robotics' ) . '</strong> ' . ( $is_camp ? esc_html__( 'Camp', 'tangnest-robotics' ) : esc_html__( 'Programme', 'tangnest-robotics' ) ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Child:', 'tangnest-robotics' ) . '</strong> ' . esc_html( $name ) . '<br>';
		$body .= '<strong>' . esc_html__( 'Notes:', 'tangnest-robotics' ) . '</strong> ' . esc_html( '' !== $values['notes'] ? $values['notes'] : '—' ) . '</p>';
		$body .= self::family_link( (int) $family->id );

		$sent = TR_Notifications::send( $is_camp ? TR_Camp_Registration::notify_email() : TR_Online_Registration::notify_email(), __( 'A parent asks to add a child', 'tangnest-robotics' ), $body );
		TR_Logger::info( 'Add a child: request received', [ 'family_id' => (int) $family->id, 'emailed' => $sent ] );

		return array_merge( $state, $thanks );
	}

	// ----------------------------------------------------------- parent: display

	/** True when a form or an answer is on the page — the dashboard then loads the form styles. */
	public static function is_open(): bool {
		return ! empty( self::$state );
	}

	/**
	 * Called by the dashboard after each family's children list. Prints
	 * under the family it is about; under the first one when that family does
	 * not exist yet.
	 */
	public static function render_panel( ?object $family, bool $is_first, bool $in_app = false ): void {
		if ( $in_app ) {
			// The app has its own form classes: the website styles the registration forms' classes on every page.
			ob_start();
			self::render_panel( $family, $is_first );
			echo preg_replace_callback( '/ class="[^"]*"/', static function ( $m ) {
				return str_replace( [ 'tr-camp-reg tr-online-reg', 'tr-camp-reg__', 'tr-online-reg__' ], [ 'tr-app-form', 'tr-app-form__', 'tr-app-form__' ], $m[0] );
			}, (string) ob_get_clean() ); // Escaped where it is built.
			return;
		}
		if ( empty( self::$state ) ) {
			return;
		}
		$about = (int) ( self::$state['family_id'] ?? 0 );
		if ( $about > 0 ? null === $family || $about !== (int) $family->id : ! $is_first ) {
			return;
		}

		echo '<div class="tr-camp-reg tr-online-reg" id="' . esc_attr( self::ANCHOR ) . '"><div class="tr-camp-reg__card">';
		if ( 'message' === self::$state['step'] ) {
			echo '<p class="tr-camp-reg__notice tr-camp-reg__notice--ok" role="status">' . esc_html( self::$state['message'] ) . '</p>';
		} elseif ( 'done' === self::$state['step'] ) {
			self::render_done( self::$state );
		} elseif ( 'quote' === self::$state['step'] ) {
			self::render_quote( self::$state );
		} elseif ( 'request' === self::$state['mode'] ) {
			self::render_request_form( self::$state );
		} else {
			self::render_online_form( self::$state );
		}
		echo '</div></div>';
	}

	private static function form_open( string $mode ): void {
		// The page's own address, without the query: what was sent must not depend on it.
		echo '<form method="post" action="' . esc_url( TR_Parent_Dashboard::get_url() . '#' . self::ANCHOR ) . '" novalidate>';
		wp_nonce_field( self::NONCE_ACTION, 'tr_add_child_nonce' );
		echo '<input type="hidden" name="tr_add_child_form" value="' . esc_attr( $mode ) . '">';
	}

	private static function header( string $title, string $lead, string $general ): void {
		?>
		<header class="tr-camp-reg__header">
			<h2 class="tr-camp-reg__title"><?php echo esc_html( $title ); ?></h2>
			<?php if ( '' !== $lead ) : ?><p class="tr-camp-reg__lead"><?php echo esc_html( $lead ); ?></p><?php endif; ?>
		</header>
		<?php if ( '' !== $general ) : ?>
			<p class="tr-camp-reg__notice tr-camp-reg__notice--error" role="alert"><?php echo esc_html( $general ); ?></p>
		<?php endif;
	}

	private static function error( array $errors, string $key ): void {
		if ( isset( $errors[ $key ] ) ) {
			echo '<p class="tr-camp-reg__error" role="alert">' . esc_html( $errors[ $key ] ) . '</p>';
		}
	}

	private static function invalid( array $errors, string $key ): string {
		return isset( $errors[ $key ] ) ? ' aria-invalid="true"' : '';
	}

	private static function child_fieldset( array $values, array $errors ): void {
		?>
		<div class="tr-camp-reg__row">
			<p>
				<label for="tr-add-first"><?php esc_html_e( 'Child\'s first name', 'tangnest-robotics' ); ?></label>
				<input type="text" id="tr-add-first" name="child_first_name"<?php echo self::invalid( $errors, 'child' ); ?> required maxlength="60" autocomplete="off" value="<?php echo esc_attr( $values['child_first_name'] ?? '' ); ?>">
			</p>
			<p>
				<label for="tr-add-last"><?php esc_html_e( 'Child\'s last name', 'tangnest-robotics' ); ?></label>
				<input type="text" id="tr-add-last" name="child_last_name"<?php echo self::invalid( $errors, 'child' ); ?> required maxlength="60" autocomplete="off" value="<?php echo esc_attr( $values['child_last_name'] ?? '' ); ?>">
			</p>
		</div>
		<?php
	}

	/** Step 1. Fieldsets in the registration form's order: (parent), course, child, trial, consent. */
	private static function render_online_form( array $state ): void {
		$values   = $state['values'] ?? [];
		$errors   = $state['errors'] ?? [];
		$packages = $state['packages'];
		$is_new   = null === $state['family'];
		$selected = (int) ( $values['package_id'] ?? 0 );
		if ( 0 === $selected && 1 === count( $packages ) ) {
			$selected = (int) $packages[0]->id;
		}

		$phone     = self::stored_phone( get_current_user_id() );
		$ask_phone = $is_new && '' === $phone;
		// A trial is only shown while this parent can get one; the server decides again at every step.
		$offers = [];
		foreach ( $packages as $package ) {
			$trial = TR_Online_Trials::decide( $package, $phone, 1 );
			if ( $trial['grant'] ) {
				$offers[ (int) $package->id ] = $trial;
			}
		}

		self::header( __( 'Add a child', 'tangnest-robotics' ), __( 'We create a learning account for the child. You see the price before anything is saved.', 'tangnest-robotics' ), $state['general'] ?? '' );
		self::form_open( 'online' );
		?>
			<?php if ( $ask_phone ) : ?>
				<fieldset class="tr-camp-reg__group" data-tr-group="parent">
					<legend><?php esc_html_e( 'Parent / guardian', 'tangnest-robotics' ); ?></legend>
					<p>
						<label for="tr-add-phone"><?php esc_html_e( 'Phone (with country code)', 'tangnest-robotics' ); ?></label>
						<input type="tel" id="tr-add-phone" name="phone"<?php echo self::invalid( $errors, 'phone' ); ?> required placeholder="+250788123456" autocomplete="tel" value="<?php echo esc_attr( $values['phone'] ?? '' ); ?>">
						<?php self::error( $errors, 'phone' ); ?>
					</p>
				</fieldset>
			<?php endif; ?>

			<fieldset class="tr-camp-reg__group" data-tr-group="course">
				<legend><?php esc_html_e( 'Course', 'tangnest-robotics' ); ?></legend>
				<?php if ( $is_new ) : ?>
					<p>
						<label for="tr-add-course"><?php esc_html_e( 'Which course?', 'tangnest-robotics' ); ?></label>
						<select id="tr-add-course" name="package_id"<?php echo self::invalid( $errors, 'package_id' ); ?> required>
							<option value=""><?php esc_html_e( '— Select a course —', 'tangnest-robotics' ); ?></option>
							<?php foreach ( $packages as $package ) : ?>
								<option value="<?php echo esc_attr( $package->id ); ?>"<?php echo isset( $offers[ (int) $package->id ] ) ? ' data-trial-terms="' . esc_attr( TR_Online_Trials::terms_text( $offers[ (int) $package->id ]['days'], $offers[ (int) $package->id ]['end_date'] ) ) . '"' : ''; ?> <?php selected( $selected, (int) $package->id ); ?>><?php echo esc_html( $package->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php self::error( $errors, 'package_id' ); ?>
					</p>
				<?php else : ?>
					<p><strong><?php echo esc_html( $state['package']->name ); ?></strong></p>
				<?php endif; ?>
			</fieldset>

			<fieldset class="tr-camp-reg__group" data-tr-group="child">
				<legend><?php esc_html_e( 'Child', 'tangnest-robotics' ); ?></legend>
				<?php self::child_fieldset( $values, $errors ); ?>
				<p>
					<label for="tr-add-email"><?php esc_html_e( 'Child\'s email (optional — most children have none)', 'tangnest-robotics' ); ?></label>
					<input type="email" id="tr-add-email" name="child_email" autocomplete="off" value="<?php echo esc_attr( $values['child_email'] ?? '' ); ?>">
				</p>
				<?php self::error( $errors, 'child' ); ?>
			</fieldset>

			<?php if ( ! empty( $offers ) ) : ?>
				<?php $now = $offers[ $selected ] ?? null; ?>
				<fieldset class="tr-camp-reg__group" data-tr-group="trial" id="tr-add-trial"<?php echo null === $now ? ' hidden' : ''; ?>>
					<legend><?php esc_html_e( 'Free trial', 'tangnest-robotics' ); ?></legend>
					<p class="tr-online-reg__consent">
						<input type="checkbox" id="tr-add-trial-terms" name="trial_terms" value="1"<?php echo self::invalid( $errors, 'trial_terms' ); ?> <?php checked( ! empty( $values['trial_terms'] ) ); ?>>
						<label for="tr-add-trial-terms"><?php echo esc_html( null !== $now ? TR_Online_Trials::terms_text( $now['days'], $now['end_date'] ) : '' ); ?></label>
					</p>
					<?php self::error( $errors, 'trial_terms' ); ?>
				</fieldset>
			<?php endif; ?>

			<fieldset class="tr-camp-reg__group" data-tr-group="consent">
				<legend><?php esc_html_e( 'Consent', 'tangnest-robotics' ); ?></legend>
				<p class="tr-online-reg__consent">
					<input type="checkbox" id="tr-add-consent" name="consent" value="1"<?php echo self::invalid( $errors, 'consent' ); ?> required <?php checked( ! empty( $values['consent'] ) ); ?>>
					<label for="tr-add-consent"><?php echo esc_html( TR_Online::parent_consent_text() ); ?></label>
				</p>
				<?php self::error( $errors, 'consent' ); ?>
			</fieldset>

			<p class="tr-camp-reg__actions"><button type="submit" class="tr-camp-reg__submit" name="tr_add_child_step" value="price"><?php esc_html_e( 'Show price', 'tangnest-robotics' ); ?></button></p>
		</form>
		<?php if ( ! empty( $offers ) ) : ?>
			<script>
			(function () {
				var select = document.getElementById('tr-add-course'), box = document.getElementById('tr-add-trial');
				if (!select || !box) { return; }
				function update() {
					var terms = select.options[select.selectedIndex].getAttribute('data-trial-terms') || '';
					box.hidden = terms === '';
					box.querySelector('label').textContent = terms;
				}
				select.addEventListener('change', update);
				update();
			})();
			</script>
		<?php endif;
	}

	/** What happens after Confirm, in one or two plain sentences. */
	private static function next_steps( array $quote, string $child_name ): string {
		$date = TR_Online_Trials::format_date( $quote['due'] );

		if ( 'trial_join' === $quote['mode'] ) {
			/* translators: 1: child's name, 2: date */
			return sprintf( __( 'The course opens for %1$s at once, as part of your free trial. This invoice is due on %2$s, the last day of the trial. Access stops if it is not paid by then.', 'tangnest-robotics' ), $child_name, $date );
		}
		if ( 'trial_new' === $quote['mode'] ) {
			/* translators: 1: child's name, 2: number of days, 3: date */
			return sprintf( __( 'The course opens for %1$s at once and is free for %2$d days. The invoice is due on %3$s. Access stops if it is not paid by then.', 'tangnest-robotics' ), $child_name, $quote['days'], $date );
		}

		$why = '' !== $quote['declined'] ? TR_Online_Trials::declined_message( $quote['declined'] ) . ' ' : '';
		/* translators: %s: child's name */
		return $why . sprintf( __( 'The course opens for %s as soon as your payment is confirmed.', 'tangnest-robotics' ), $child_name );
	}

	/** Step 2: the price, what happens next, Confirm. */
	private static function render_quote( array $state ): void {
		$name = trim( $state['child']['first_name'] . ' ' . $state['child']['last_name'] );

		self::header( __( 'Check and confirm', 'tangnest-robotics' ), '', $state['general'] ?? '' );
		self::form_open( 'online' );
		foreach ( [ 'child_first_name', 'child_last_name', 'child_email', 'phone', 'package_id' ] as $key ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) ( $state['values'][ $key ] ?? '' ) ) . '">';
		}
		foreach ( [ 'consent', 'trial_terms' ] as $key ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . ( empty( $state['values'][ $key ] ) ? '' : '1' ) . '">';
		}
		?>
			<input type="hidden" name="tr_add_child_token" value="<?php echo esc_attr( $state['token'] ); ?>">
			<input type="hidden" name="tr_add_child_quote" value="<?php echo esc_attr( $state['quote']['key'] ); ?>">

			<fieldset class="tr-camp-reg__group" data-tr-group="price">
				<legend><?php esc_html_e( 'Price', 'tangnest-robotics' ); ?></legend>
				<div class="tr-camp-reg__price">
					<span class="tr-camp-reg__price-amount"><?php echo esc_html( number_format( $state['quote']['amount'], 0 ) ); ?> RWF</span>
					<span class="tr-camp-reg__price-sub"><?php echo esc_html( $name . ' · ' . $state['package']->name ); ?></span>
				</div>
				<p style="margin-top:16px;"><?php echo esc_html( self::next_steps( $state['quote'], $name ) ); ?></p>
			</fieldset>

			<p class="tr-camp-reg__actions"><button type="submit" class="tr-camp-reg__submit" name="tr_add_child_step" value="confirm"><?php esc_html_e( 'Confirm', 'tangnest-robotics' ); ?></button></p>
			<p style="margin:12px 0 0;"><button type="submit" class="tr-camp-reg__add" name="tr_add_child_step" value="edit"><?php esc_html_e( 'Change something', 'tangnest-robotics' ); ?></button></p>
		</form>
		<script>
		(function () {
			// A second click must not send the form again. The server refuses it anyway.
			var form = document.querySelector('#<?php echo esc_js( self::ANCHOR ); ?> form'), sent = false;
			if (!form) { return; }
			form.addEventListener('submit', function (e) { if (sent) { e.preventDefault(); } sent = true; });
			window.addEventListener('pageshow', function (e) { if (e.persisted) { sent = false; } });
		})();
		</script>
		<?php
	}

	/** The answer to "Confirm", with the new username and password. */
	private static function render_done( array $state ): void {
		$result  = $state['result'];
		$account = $result['credentials'][0];
		$invoice = TR_Invoices::get( $result['invoice_id'] );

		self::header( sprintf( /* translators: %s: child's name */ __( '%s has been added', 'tangnest-robotics' ), $account['name'] ), '', '' );
		?>
		<div class="tr-camp-reg__notice tr-camp-reg__notice--ok" role="status">
			<p><?php echo esc_html( TR_Child_Passwords::is_ready() ? __( 'Username and password — you can always see them on your dashboard. We also emailed them to you.', 'tangnest-robotics' ) : __( 'Username and password — shown only this once, please write them down. We also emailed them to you.', 'tangnest-robotics' ) ); ?></p>
			<p>
				<?php esc_html_e( 'Username:', 'tangnest-robotics' ); ?> <strong><?php echo esc_html( $account['username'] ); ?></strong><br>
				<?php esc_html_e( 'Password:', 'tangnest-robotics' ); ?> <strong><?php echo esc_html( $account['password'] ); ?></strong>
			</p>
		</div>
		<p>
			<?php
			echo esc_html( $result['open_failed']
				? __( 'The course could not be opened automatically. Tangnest has been told and will fix it — you do not need to do anything.', 'tangnest-robotics' )
				: self::next_steps( $result['quote'], $account['name'] ) );
			?>
		</p>
		<p>
			<strong><?php echo esc_html( number_format( $result['quote']['amount'], 0 ) ); ?> RWF</strong>
			<?php if ( $invoice && TR_Payment::parents_can_pay( $invoice ) ) : ?>
				<a class="tr-payment-button tr-payment-button--dashboard" href="<?php echo esc_url( TR_Payment::payment_page_url( (int) $invoice->id ) ); ?>"><?php esc_html_e( 'Pay now', 'tangnest-robotics' ); ?></a>
			<?php else : ?>
				— <?php esc_html_e( 'Please contact Tangnest to pay.', 'tangnest-robotics' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private static function render_request_form( array $state ): void {
		$values = $state['values'] ?? [];
		$errors = $state['errors'] ?? [];

		self::header( __( 'Add a child', 'tangnest-robotics' ), __( 'Tell us who you would like to add. Tangnest will contact you about the next steps.', 'tangnest-robotics' ), $state['general'] ?? '' );
		self::form_open( 'request' );
		?>
			<input type="hidden" name="tr_add_child_token" value="<?php echo esc_attr( self::make_token( get_current_user_id() ) ); ?>">

			<fieldset class="tr-camp-reg__group" data-tr-group="child">
				<legend><?php esc_html_e( 'Child', 'tangnest-robotics' ); ?></legend>
				<?php self::child_fieldset( $values, $errors ); ?>
				<?php self::error( $errors, 'child' ); ?>
			</fieldset>

			<fieldset class="tr-camp-reg__group" data-tr-group="notes">
				<legend><?php esc_html_e( 'Notes', 'tangnest-robotics' ); ?></legend>
				<p>
					<label for="tr-add-notes"><?php esc_html_e( 'Anything we should know? (optional)', 'tangnest-robotics' ); ?></label>
					<input type="text" id="tr-add-notes" name="notes" maxlength="200" autocomplete="off" value="<?php echo esc_attr( $values['notes'] ?? '' ); ?>">
				</p>
			</fieldset>

			<p class="tr-camp-reg__actions"><button type="submit" class="tr-camp-reg__submit"><?php esc_html_e( 'Send request', 'tangnest-robotics' ); ?></button></p>
		</form>
		<?php
	}

	// -------------------------------------------------------------------- staff

	/** Checked BEFORE a staff screen saves anything. '' = the children can be added. */
	public static function staff_error( object $family, array $children ): string {
		$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		foreach ( $children as $child ) {
			if ( mb_strlen( $child['first_name'] ) > 60 || mb_strlen( $child['last_name'] ) > 60 ) {
				return __( 'Names must be 60 characters or fewer.', 'tangnest-robotics' );
			}
		}
		$quote = self::quote( $family, $package, count( $children ), '', true );

		return $quote['ok'] ? '' : self::staff_reason( $quote['reason'] );
	}

	private static function staff_reason( string $reason ): string {
		$reasons = [
			'upgrade'        => __( 'The upgrade check of version 0.15.0 is not in order. See the Online screen.', 'tangnest-robotics' ),
			'package'        => __( 'The family\'s package is not active or has no Tutor course.', 'tangnest-robotics' ),
			'inactive'       => __( 'The family is not active.', 'tangnest-robotics' ),
			/* translators: %d: maximum number of children */
			'limit'          => sprintf( __( 'An online family can have up to %d children.', 'tangnest-robotics' ), TR_Online::MAX_CHILDREN ),
			'course_changed' => __( 'The family\'s package was changed after its first invoice, so the price of another child cannot be worked out.', 'tangnest-robotics' ),
			'not_invoiced'   => __( 'One of the children is not on a valid invoice, so the price of another child cannot be worked out. See the Online screen.', 'tangnest-robotics' ),
			'no_price'       => __( 'The package has no price for that many children. Add it on the Packages screen first.', 'tangnest-robotics' ),
			'zero'           => __( 'The price for another child comes to zero or less. Check the package\'s prices.', 'tangnest-robotics' ),
			'busy'           => __( 'A child was added to this family less than a minute ago. Please wait one minute, and check that the child is not already there.', 'tangnest-robotics' ),
		];

		return __( 'The child was not added.', 'tangnest-robotics' ) . ' ' . ( $reasons[ $reason ] ?? __( 'Something went wrong and nothing was saved. See the plugin log.', 'tangnest-robotics' ) );
	}

	/**
	 * Staff add children to an online family: the same code as the parent's
	 * form. The credentials go to the parent by email and are not returned.
	 *
	 * @return array{error:string, invoice_id:int}
	 */
	public static function staff_add( object $family, array $children, int $staff_id ): array {
		$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$lock    = self::LOCK_PREFIX . (int) $family->parent_user_id;

		if ( null === $package ) {
			return [ 'error' => self::staff_reason( 'package' ), 'invoice_id' => 0 ];
		}
		self::sweep();
		if ( ! self::claim( $lock, self::LOCK_SECONDS ) ) {
			return [ 'error' => self::staff_reason( 'busy' ), 'invoice_id' => 0 ];
		}

		$result = self::create( (int) $family->parent_user_id, $family, $package, $children, [ 'text' => TR_Online::parent_consent_text(), 'source' => 'staff, for the parent' ], '', '', max( 1, $staff_id ) );
		if ( ! $result['ok'] ) {
			self::release( $lock );
			return [ 'error' => self::staff_reason( $result['reason'] ), 'invoice_id' => 0 ];
		}

		return [ 'error' => '', 'invoice_id' => (int) $result['invoice_id'] ];
	}

	/** The box staff tick for the parent, on both screens. */
	public static function render_staff_consent( bool $online_only ): void {
		?>
		<p>
			<label>
				<input type="checkbox" name="online_child_consent" value="1">
				<?php echo esc_html( ( $online_only ? '' : __( 'Online families:', 'tangnest-robotics' ) . ' ' ) . __( 'the parent has agreed to this:', 'tangnest-robotics' ) . ' “' . TR_Online::parent_consent_text() . '”' ); ?>
			</label>
		</p>
		<?php
	}

	public static function staff_consent_error(): string {
		return empty( $_POST['online_child_consent'] ) ? __( 'Please tick the box that says the parent has agreed to the child\'s account.', 'tangnest-robotics' ) : '';
	}

	/** After staff added a child: which invoice was made, and the existing "Send access link" actions. */
	public static function render_staff_notice(): void {
		$invoice = isset( $_GET['tr_child_invoice'] ) ? TR_Invoices::get( absint( $_GET['tr_child_invoice'] ) ) : null;
		if ( null === $invoice || ! TR_Online::invoice_is_online( $invoice ) ) {
			return;
		}
		$link = static function ( string $action ) use ( $invoice ): string {
			return wp_nonce_url(
				add_query_arg( [ 'page' => TR_Admin_Menu::PAGE_FAMILIES, 'tr_row_action' => $action, 'id' => (int) $invoice->family_id ], admin_url( 'admin.php' ) ),
				'tr_family_row_action_' . (int) $invoice->family_id
			);
		};
		?>
		<div class="notice notice-success">
			<p>
				<?php
				echo esc_html( sprintf(
					/* translators: 1: invoice number, 2: amount, 3: due date */
					__( 'Child added. Invoice #%1$d was created (%2$s RWF, due %3$s): send the parent the access link so they can pay it. The username and password were emailed to the parent.', 'tangnest-robotics' ),
					(int) $invoice->id,
					number_format( (float) $invoice->amount, 0 ),
					$invoice->due_date
				) );
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $link( 'send_link_email' ) ); ?>"><?php esc_html_e( 'Send access link (Email)', 'tangnest-robotics' ); ?></a>
				<a class="button" href="<?php echo esc_url( $link( 'send_link_whatsapp' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Send access link (WhatsApp)', 'tangnest-robotics' ); ?></a>
			</p>
		</div>
		<?php
	}
}
