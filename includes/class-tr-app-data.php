<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Everything the parent app shows (v0.16.0), for ONE signed-in parent. The
 * families come only from the user id, so nothing here can belong to somebody
 * else. A number that cannot be known is NULL, never 0.
 */
class TR_App_Data {
	const CONTACT_OPTION = 'tangnest_robotics_contact';

	/** @var array[] One per family: family, students, type, and for an online family also facts, course, course_id. */
	public array $blocks = [];
	public bool $may_add = false;

	public function __construct( int $user_id ) {
		$this->may_add = TR_Online_Add_Child::user_may_add( $user_id );
		foreach ( TR_Families::get_all_by_user( $user_id ) as $family ) {
			$students = TR_Students::get_list( [ 'family_id' => (int) $family->id, 'per_page' => 200 ] );
			$type     = TR_Families::is_online( $family ) ? 'online' : ( TR_Families::is_camp( $family ) ? 'camp' : 'programme' );
			$block    = [ 'family' => $family, 'students' => $students, 'type' => $type ];
			if ( 'online' === $type ) {
				$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
				$block  += [
					'facts'     => TR_Online_Cards::facts( $family, $students ),
					'course'    => $package->name ?? __( 'Online course', 'tangnest-robotics' ),
					'course_id' => (int) ( $package->tutor_course_id ?? 0 ),
				];
			}
			$this->blocks[] = $block;
		}
	}

	public function has_type( string $type ): bool {
		return in_array( $type, array_column( $this->blocks, 'type' ), true );
	}

	/** Only online families: the wording and a few notices differ. */
	public function online_only(): bool {
		return ! empty( $this->blocks ) && ! $this->has_type( 'camp' ) && ! $this->has_type( 'programme' );
	}

	/** What templates/parts/ need for a programme or camp family. */
	public static function class_family_vars( array $block ): array {
		$family  = $block['family'];
		$is_camp = 'camp' === $block['type'];

		return [
			'family'          => $family,
			'students'        => $block['students'],
			'is_camp_family'  => $is_camp,
			'camp_package'    => $is_camp && ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null,
			'camp_dates'      => TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date ),
			'camp_dates_long' => TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date, true ),
		];
	}

	public static function type_label( string $type ): string {
		return 'online' === $type ? __( 'Online course', 'tangnest-robotics' ) : ( 'camp' === $type ? __( 'Holiday camp', 'tangnest-robotics' ) : __( 'Robotics programme', 'tangnest-robotics' ) );
	}

	public static function amount( float $amount, string $currency ): string {
		return number_format( $amount, abs( $amount - round( $amount ) ) < 0.005 ? 0 : 2 ) . ' ' . $currency;
	}

	// -------------------------------------------------------------- the tiles

	public function active_children(): int {
		$count = 0;
		foreach ( $this->blocks as $block ) {
			$count += count( array_filter( $block['students'], static fn( $s ) => 'active' === $s->status ) );
		}

		return $count;
	}

	/** @return object[] Everything unpaid, by the same rules as each family's own screen. */
	public static function unpaid( array $block ): array {
		if ( 'online' === $block['type'] ) {
			return $block['facts']['due'];
		}
		if ( 'camp' === $block['type'] ) {
			$invoice = TR_Camps::invoice_for_family( (int) $block['family']->id );

			return null !== $invoice && ! in_array( $invoice->status, [ 'paid', 'waived', 'cancelled' ], true ) ? [ $invoice ] : [];
		}

		return array_values( array_filter( TR_Invoices::get_by_family( (int) $block['family']->id ), static fn( $i ) => in_array( $i->status, [ 'pending', 'overdue' ], true ) ) );
	}

	/**
	 * total: words for the sum, '' when it cannot be one number (two currencies).
	 *
	 * @return array{count:int, total:string, pay:?object, can_pay:bool}
	 */
	public function to_pay(): array {
		$due = [];
		foreach ( $this->blocks as $block ) {
			$due = array_merge( $due, self::unpaid( $block ) );
		}
		$currencies = array_unique( array_map( static fn( $i ) => (string) $i->currency, $due ) );
		$payable    = array_values( array_filter( $due, [ 'TR_Payment', 'parents_can_pay' ] ) );

		return [
			'count'   => count( $due ),
			'total'   => 1 === count( $currencies ) ? self::amount( array_sum( array_map( static fn( $i ) => (float) $i->amount, $due ) ), reset( $currencies ) ) : '',
			'pay'     => 1 === count( $due ) && 1 === count( $payable ) ? $payable[0] : null,
			'can_pay' => ! empty( $payable ),
		];
	}

	/**
	 * Children who can open their course now, out of the active children of the
	 * online families. NULL (no tile) when Tutor or a course is missing.
	 *
	 * @return array{open:int, of:int}|null
	 */
	public function open_courses(): ?array {
		$open = 0;
		$of   = 0;
		foreach ( $this->blocks as $block ) {
			if ( 'online' !== $block['type'] ) {
				continue;
			}
			if ( ! TR_Tutor_Progress::course_ready( $block['course_id'] ) ) {
				return null;
			}
			foreach ( $block['facts']['cards'] as $card ) {
				if ( 'active' !== $card['student']->status ) {
					continue;
				}
				$of++;
				if ( self::is_open( $card ) && TR_Tutor_Progress::is_enrolled( $block['course_id'], (int) $card['student']->wp_user_id ) ) {
					$open++;
				}
			}
		}

		return $of > 0 ? [ 'open' => $open, 'of' => $of ] : null;
	}

	// --------------------------------------------------------------- one child

	public static function is_open( array $card ): bool {
		return in_array( $card['state'], [ 'active', 'trial' ], true );
	}

	/** @return array{0:string, 1:string} The words and the colour: ok | pay | trial | paused | problem | closed. */
	public static function badge( array $card ): array {
		if ( 'active' === $card['state'] ) {
			return in_array( 'due', array_column( $card['money'], 'kind' ), true )
				? [ __( 'Payment pending', 'tangnest-robotics' ), 'pay' ]
				: [ in_array( 'paid', array_column( $card['money'], 'kind' ), true ) ? __( 'Paid', 'tangnest-robotics' ) : __( 'No payment needed', 'tangnest-robotics' ), 'ok' ];
		}
		if ( 'waiting' === $card['state'] ) {
			return [ __( 'Payment pending', 'tangnest-robotics' ), 'pay' ];
		}

		return [ TR_Online_Cards::status_word( $card['state'], $card['student'] ), $card['state'] ];
	}

	/** Lessons, once the course is open or when something was done before it stopped. */
	public static function progress( array $block, array $card ): ?array {
		$progress = TR_Tutor_Progress::lessons( $block['course_id'], (int) ( $card['student']->wp_user_id ?? 0 ) );

		return null !== $progress && ( self::is_open( $card ) || $progress['done'] > 0 ) ? $progress : null;
	}

	/** "Age 9", or '' without a believable date of birth. */
	public static function age( object $student ): string {
		$born = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $student->date_of_birth ?? '' ) );
		if ( false === $born ) {
			return '';
		}
		$years = (int) $born->diff( new DateTimeImmutable( current_time( 'Y-m-d' ) ) )->format( '%r%y' );

		/* translators: %d: age in years */
		return $years > 0 && $years < 100 ? sprintf( __( 'Age %d', 'tangnest-robotics' ), $years ) : '';
	}

	/** A child of an online family of THIS parent. @return array{0:array, 1:array}|null The block and the card. */
	public function child( int $student_id ): ?array {
		foreach ( $this->blocks as $block ) {
			if ( isset( $block['facts']['cards'][ $student_id ] ) ) {
				return [ $block, $block['facts']['cards'][ $student_id ] ];
			}
		}

		return null;
	}

	/**
	 * The newest things that are known for certain: lessons with the time Tutor
	 * saved, and payments with their date. Programme and camp families have
	 * payments only.
	 *
	 * @return array<int, array{at:int, kind:string, text:string, about:string, student:?object}> Newest first. "at" is in the site's own time.
	 */
	public function activity( int $limit = 4 ): array {
		$events = [];
		foreach ( $this->blocks as $block ) {
			foreach ( $block['facts']['cards'] ?? [] as $card ) {
				foreach ( self::progress( $block, $card )['lessons'] ?? [] as $lesson ) {
					if ( $lesson['at'] > 0 ) {
						/* translators: 1: child's first name, 2: lesson */
						$events[] = [ 'at' => $lesson['at'], 'kind' => 'lesson', 'text' => sprintf( __( '%1$s completed "%2$s"', 'tangnest-robotics' ), TR_Online_Cards::name( $card['student'] ), $lesson['title'] ), 'about' => $block['course'], 'student' => $card['student'] ];
					}
				}
			}
			foreach ( TR_Invoices::get_by_family( (int) $block['family']->id ) as $invoice ) {
				if ( 'paid' === $invoice->status && ! empty( $invoice->paid_at ) ) {
					/* translators: %s: amount, e.g. "47,500 RWF" */
					$events[] = [ 'at' => (int) strtotime( (string) $invoice->paid_at ), 'kind' => 'payment', 'text' => sprintf( __( 'Payment of %s received', 'tangnest-robotics' ), self::amount( (float) $invoice->amount, (string) $invoice->currency ) ), 'about' => $block['course'] ?? self::type_label( $block['type'] ), 'student' => null ];
				}
			}
		}
		usort( $events, static fn( $a, $b ) => $b['at'] <=> $a['at'] );

		return array_slice( $events, 0, $limit );
	}

	/** "2 hours ago"; from a week on the date. $at is in the site's own time. */
	public static function ago( int $at ): string {
		$seconds = (int) strtotime( current_time( 'mysql' ) ) - $at;
		if ( $seconds >= WEEK_IN_SECONDS || $seconds < -DAY_IN_SECONDS ) {
			return date_i18n( 'j F Y', $at );
		}
		if ( $seconds < MINUTE_IN_SECONDS ) {
			return __( 'Just now', 'tangnest-robotics' );
		}
		if ( $seconds < HOUR_IN_SECONDS ) {
			$n = intdiv( $seconds, MINUTE_IN_SECONDS );
			/* translators: %d: number of minutes */
			return sprintf( _n( '%d minute ago', '%d minutes ago', $n, 'tangnest-robotics' ), $n );
		}
		if ( $seconds < DAY_IN_SECONDS ) {
			$n = intdiv( $seconds, HOUR_IN_SECONDS );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour ago', '%d hours ago', $n, 'tangnest-robotics' ), $n );
		}
		$n = intdiv( $seconds, DAY_IN_SECONDS );

		/* translators: %d: number of days */
		return sprintf( _n( '%d day ago', '%d days ago', $n, 'tangnest-robotics' ), $n );
	}

	/** On a card the first name is enough, unless two children of the family share it. @param object[] $students */
	public static function card_name( object $student, array $students ): string {
		$first = TR_Online_Cards::name( $student );
		$same  = array_filter( $students, static fn( $s ) => TR_Online_Cards::name( $s ) === $first );

		return '' === $first || count( $same ) > 1 ? TR_Invoice_Lines::child_name( $student ) : $first;
	}

	// ---------------------------------------------------------------- payments

	/** "Paid on 12 December 2026, online". What is not known is left out. */
	public static function receipt( object $invoice ): string {
		$text   = __( 'Paid', 'tangnest-robotics' );
		$method = (string) ( $invoice->payment_method ?? '' );
		if ( ! empty( $invoice->paid_at ) ) {
			/* translators: %s: date */
			$text = sprintf( __( 'Paid on %s', 'tangnest-robotics' ), date_i18n( 'j F Y', strtotime( substr( $invoice->paid_at, 0, 10 ) ) ) );
		}
		if ( '' === $method ) {
			return $text;
		}
		$words = [ 'irembopay' => __( 'online', 'tangnest-robotics' ), 'cash' => __( 'in cash', 'tangnest-robotics' ) ];

		return $text . ', ' . ( $words[ $method ] ?? str_replace( '_', ' ', $method ) );
	}

	// -------------------------------------------------------------------- help

	/** @return array{phone:string, whatsapp:string, email:string} '' = no line. */
	public static function contact(): array {
		return array_map( 'strval', array_intersect_key( (array) get_option( self::CONTACT_OPTION, [] ), [ 'phone' => 1, 'whatsapp' => 1, 'email' => 1 ] ) ) + [ 'phone' => '', 'whatsapp' => '', 'email' => '' ];
	}
}
