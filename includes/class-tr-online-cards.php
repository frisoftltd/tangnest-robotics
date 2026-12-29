<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The parent dashboard of an online family (v0.15.2): one line that says what
 * to do, then one card per child with everything about that child.
 *
 * Nothing is said twice, every status is a word and a colour, and the words are
 * plain: no "invoice", "credentials" or "token". Payment is per invoice, and
 * one invoice can be for several children: the first of them carries the Pay
 * button, the others point to it.
 *
 * Programme and camp families do not use this class. The app (TR_App, v0.16.0)
 * takes its facts, words and login details from here.
 */
class TR_Online_Cards {

	// ------------------------------------------------------------------- facts

	public static function name( object $student ): string {
		return trim( (string) $student->first_name );
	}

	/** "Ada", "Ada and Ben", "Ada, Ben and Cleo". @param object[] $students */
	public static function names( array $students ): string {
		$names = array_map( [ self::class, 'name' ], $students );
		$last  = array_pop( $names );

		/* translators: 1: one or more names, 2: the last name */
		return empty( $names ) ? (string) $last : sprintf( __( '%1$s and %2$s', 'tangnest-robotics' ), implode( ', ', $names ), $last );
	}

	private static function amount( float $amount, string $currency ): string {
		return number_format( $amount, 0 ) . ' ' . $currency;
	}

	/**
	 * What each card and the top line are built from.
	 *
	 * state: active | trial | waiting | paused | problem | closed (nothing to pay, but not open either)
	 * money: one entry per invoice of the child: kind due | paid | waived | cancelled,
	 *        invoice, children (all it is for), lead (this card carries the button)
	 *
	 * @param object[] $students In the order of the cards.
	 * @return array{cards:array, due:object[]}
	 */
	public static function facts( object $family, array $students ): array {
		$open     = TR_Online::open_children( $family, $students );
		$failures = TR_Online::failures();
		$cards    = [];
		$due      = [];

		foreach ( $students as $student ) {
			$cards[ (int) $student->id ] = [ 'student' => $student, 'state' => 'closed', 'money' => [] ];
		}

		$problem = [];
		$on_hold = [];
		foreach ( TR_Online::invoices_for_family( (int) $family->id ) as $invoice ) {
			$kind = in_array( $invoice->status, [ 'paid', 'waived', 'cancelled' ], true ) ? $invoice->status : 'due';
			if ( 'due' === $kind ) {
				$due[] = $invoice;
			}

			$children = TR_Invoice_Lines::students_for_invoice( (int) $family->id, (int) $invoice->id, $students );
			$active   = array_values( array_filter( $children, static function ( $student ) {
				return 'active' === $student->status;
			} ) );
			// Something to pay is always on a card, even when its children have left.
			$children = ! empty( $active ) ? $active : ( 'due' !== $kind ? [] : ( ! empty( $children ) ? $children : array_slice( $students, 0, 1 ) ) );

			foreach ( $children as $n => $student ) {
				$id = (int) $student->id;
				$cards[ $id ]['money'][] = [ 'kind' => $kind, 'invoice' => $invoice, 'children' => $children, 'lead' => 0 === $n ];
				if ( isset( $failures[ (int) $invoice->id ] ) && ( 'paid' === $kind || TR_Online_Trials::is_running( $student ) ) ) {
					$problem[ $id ] = true;
				}
				if ( 'due' === $kind && TR_Online_Trials::STATUS_SUSPENDED === TR_Online_Trials::status( $student ) ) {
					$on_hold[ $id ] = true;
				}
			}
		}

		foreach ( $cards as $id => &$card ) {
			$kinds = array_column( $card['money'], 'kind' );
			$child = (int) ( $card['student']->wp_user_id ?? 0 );
			if ( 'active' !== $card['student']->status ) {
				$card['state'] = 'paused';
			} elseif ( isset( $problem[ $id ] ) ) {
				$card['state'] = 'problem';
			} elseif ( isset( $open[ $id ] ) ) {
				$card['state'] = in_array( 'due', $kinds, true ) && ! in_array( 'paid', $kinds, true ) ? 'trial' : 'active';
			} elseif ( isset( $on_hold[ $id ] ) ) {
				$card['state'] = 'paused';
			} elseif ( in_array( 'due', $kinds, true ) ) {
				$card['state'] = 'waiting';
			} elseif ( in_array( 'waived', $kinds, true ) && $child > 0 && (int) get_user_meta( $child, TR_Online::META_ENROLLED_VIA, true ) > 0 ) {
				$card['state'] = 'active'; // Staff cancelled the fee after the course was opened: access is kept.
			}
		}
		unset( $card );

		return [ 'cards' => $cards, 'due' => $due ];
	}

	public static function status_word( string $state, object $student ): string {
		switch ( $state ) {
			case 'active':
				return __( 'Active', 'tangnest-robotics' );
			case 'trial':
				return TR_Online_Trials::days_left( $student ) < 0
					? __( 'Trial is over', 'tangnest-robotics' )
					/* translators: %s: date */
					: sprintf( __( 'Trial until %s', 'tangnest-robotics' ), date_i18n( 'j F', strtotime( TR_Online_Trials::end_date( $student ) ) ) );
			case 'waiting':
				return __( 'Waiting for payment', 'tangnest-robotics' );
			case 'paused':
				return __( 'Paused', 'tangnest-robotics' );
			case 'problem':
				return __( 'We are fixing this', 'tangnest-robotics' );
			default:
				return __( 'Not open yet', 'tangnest-robotics' );
		}
	}

	// ---------------------------------------------------------------- the page

	/** @param object[] $students */
	public static function render( object $family, array $students, bool $may_add ): void {
		$facts = self::facts( $family, $students );

		self::render_summary( $family, $facts );
		if ( TR_Access_Tokens::is_link_session() ) {
			echo '<p class="tr-dashboard__due-sub tr-dashboard__link-note">' . esc_html__( 'You are viewing this page through your access link. Do not forward the link.', 'tangnest-robotics' ) . '</p>';
		}
		self::render_declined( $family, $facts );

		if ( empty( $students ) ) {
			echo '<div class="tr-dashboard__empty"><p>' . esc_html__( 'No children are enrolled yet.', 'tangnest-robotics' ) . '</p></div>';
			if ( ! $may_add ) {
				return;
			}
		}

		$package = ! empty( $family->package_id ) ? TR_Programs::get( (int) $family->package_id ) : null;
		echo '<div class="tr-dashboard__cards">';
		foreach ( $facts['cards'] as $card ) {
			self::render_card( $family, $card, $package->name ?? __( 'Online course', 'tangnest-robotics' ) );
		}
		if ( $may_add ) {
			TR_Online_Add_Child::render_tile( $family );
		}
		echo '</div>';
		self::render_script();
	}

	/** Why there is no free trial, while that still matters. */
	public static function render_declined( object $family, array $facts ): void {
		$declined = (string) get_user_meta( (int) $family->parent_user_id, TR_Online_Trials::META_DECLINED, true );
		// 'phone': the rule "one trial per phone number" of before v0.18.0. The note is kept, and no longer shown.
		if ( ! in_array( $declined, [ '', 'phone' ], true ) && 1 === count( $facts['due'] ) && [ 'waiting' ] === array_values( array_unique( array_column( $facts['cards'], 'state' ) ) ) && 1 === count( TR_Online::invoices_for_family( (int) $family->id ) ) ) {
			echo '<p class="tr-dashboard__notice" role="status">' . esc_html( TR_Online_Trials::declined_message( $declined ) ) . '</p>';
		}
	}

	/**
	 * One sentence about the free trial that ends first, with what has to be
	 * paid for it. When there is more to pay than that, the children are named
	 * and the total follows. '' when nothing unpaid is about a trial.
	 * $short (v0.19.0): a few words, for the tile that already shows the amount.
	 */
	public static function trial_sentence( array $facts, bool $short = false ): string {
		$groups = [];
		foreach ( $facts['cards'] as $card ) {
			$student = $card['student'];
			$status  = TR_Online_Trials::status( $student );
			$due     = array_filter( $card['money'], static fn( $m ) => 'due' === $m['kind'] );
			if ( empty( $due ) || 'active' !== $student->status || ! in_array( $status, [ TR_Online_Trials::STATUS_ACTIVE, TR_Online_Trials::STATUS_SUSPENDED ], true ) ) {
				continue;
			}
			$end  = TR_Online_Trials::end_date( $student );
			$kind = TR_Online_Trials::STATUS_SUSPENDED === $status ? 'paused' : ( TR_Online_Trials::days_left( $student ) < 0 ? 'over' : 'running' );
			// Most urgent first: over but still open, then running by date, then closed.
			$key  = [ 'over' => '0', 'running' => '1' . $end, 'paused' => '2' ][ $kind ];

			$groups[ $key ]['kind']       = $kind;
			$groups[ $key ]['end']        = $end;
			$groups[ $key ]['students'][] = $student;
			foreach ( $due as $money ) {
				$groups[ $key ]['due'][ (int) $money['invoice']->id ] = $money['invoice'];
			}
		}
		if ( empty( $groups ) ) {
			return '';
		}
		ksort( $groups, SORT_STRING );
		$first = reset( $groups );
		$total = static fn( array $invoices ): string => self::amount( array_sum( array_map( static fn( $i ) => (float) $i->amount, $invoices ) ), (string) reset( $invoices )->currency );
		$rest  = count( $facts['due'] ) > count( $first['due'] );
		$pay   = $total( $first['due'] );
		$date  = '' !== $first['end'] ? date_i18n( 'j F', strtotime( $first['end'] ) ) : '';

		if ( $short ) {
			$texts = [
				/* translators: %s: date */
				'running' => sprintf( __( 'Trial until %s. Pay before then.', 'tangnest-robotics' ), $date ),
				'over'    => __( 'The trial is over. Pay now.', 'tangnest-robotics' ),
				'paused'  => __( 'Trial over. Pay to open the course.', 'tangnest-robotics' ),
			];

			return $texts[ $first['kind'] ];
		}

		if ( ! $rest && 1 === count( $groups ) ) {
			$texts = [
				/* translators: 1: date, 2: amount */
				'running' => sprintf( __( 'Free trial until %1$s. Pay %2$s before then to keep the course.', 'tangnest-robotics' ), $date, $pay ),
				/* translators: %s: amount */
				'over'    => sprintf( __( 'The free trial is over. Pay %s now to keep the course.', 'tangnest-robotics' ), $pay ),
				/* translators: %s: amount */
				'paused'  => sprintf( __( 'The free trial is over. Pay %s to open the course again.', 'tangnest-robotics' ), $pay ),
			];

			return $texts[ $first['kind'] ];
		}

		$names = self::names( $first['students'] );
		$texts = [
			/* translators: 1: children's names, 2: date, 3: amount */
			'running' => sprintf( __( 'Free trial for %1$s until %2$s. Pay %3$s before then to keep the course.', 'tangnest-robotics' ), $names, $date, $pay ),
			/* translators: 1: children's names, 2: amount */
			'over'    => sprintf( __( 'The free trial for %1$s is over. Pay %2$s now to keep the course.', 'tangnest-robotics' ), $names, $pay ),
			/* translators: 1: children's names, 2: amount */
			'paused'  => sprintf( __( 'The free trial for %1$s is over. Pay %2$s to open the course again.', 'tangnest-robotics' ), $names, $pay ),
		];

		/* translators: %s: amount */
		return $texts[ $first['kind'] ] . ( $rest ? ' ' . sprintf( __( 'In all, %s is still to pay.', 'tangnest-robotics' ), $total( $facts['due'] ) ) : '' );
	}

	/** One sentence, and at most one button. */
	private static function render_summary( object $family, array $facts ): void {
		$active = array_filter( $facts['cards'], static function ( $card ) {
			return 'active' === $card['student']->status;
		} );
		$count  = count( $active );
		/* translators: %d: number of children */
		$have   = $count > 0 ? sprintf( _n( 'You have %d child.', 'You have %d children.', $count, 'tangnest-robotics' ), $count ) . ' ' : '';
		$button = [];

		if ( ! empty( $facts['due'] ) ) {
			$total = self::amount( array_sum( array_map( static fn( $i ) => (float) $i->amount, $facts['due'] ) ), (string) $facts['due'][0]->currency );
			$text  = self::trial_sentence( $facts );
			if ( '' === $text ) {
				/* translators: %s: amount */
				$text = $have . sprintf( __( '%s is still to pay.', 'tangnest-robotics' ), $total );
			}

			$payable = array_values( array_filter( $facts['due'], [ 'TR_Payment', 'parents_can_pay' ] ) );
			if ( empty( $payable ) ) {
				$text .= ' ' . __( 'Please contact Tangnest to pay.', 'tangnest-robotics' );
			} elseif ( 1 === count( $facts['due'] ) ) {
				$button = [ TR_Payment::payment_page_url( (int) $payable[0]->id ), __( 'Pay now', 'tangnest-robotics' ) ];
			} else {
				$button = [ '#tr-child-' . self::first_card_to_pay( $facts['cards'] ), __( 'See what to pay', 'tangnest-robotics' ) ];
			}
		} elseif ( 0 === $count ) {
			return;
		} else {
			$paid = array_filter( $active, static function ( $card ) {
				return ! empty( array_intersect( [ 'paid', 'waived' ], array_column( $card['money'], 'kind' ) ) );
			} );
			$open = array_filter( $active, static function ( $card ) {
				return 'active' === $card['state'];
			} );
			$text = $have;
			$text .= count( $paid ) === $count ? __( 'Everything is paid.', 'tangnest-robotics' ) . ' ' : '';
			$text .= count( $paid ) === $count && count( $open ) === $count ? _n( 'The course is open.', 'Courses are open.', $count, 'tangnest-robotics' ) : '';
		}

		echo '<div class="tr-dashboard__summary"><p>' . esc_html( trim( $text ) ) . '</p>';
		if ( ! empty( $button ) ) {
			echo '<a class="tr-payment-button tr-payment-button--dashboard" href="' . esc_url( $button[0] ) . '">' . esc_html( $button[1] ) . '</a>';
		}
		echo '</div>';
	}

	private static function first_card_to_pay( array $cards ): int {
		foreach ( $cards as $id => $card ) {
			foreach ( $card['money'] as $money ) {
				if ( 'due' === $money['kind'] && $money['lead'] && TR_Payment::parents_can_pay( $money['invoice'] ) ) {
					return (int) $id;
				}
			}
		}

		return 0;
	}

	private static function render_card( object $family, array $card, string $course ): void {
		$student = $card['student'];
		$state   = $card['state'];
		$dates   = TR_Programs::format_date_range( $family->program_start_date, $family->program_end_date );
		$due     = array_filter( $card['money'], static fn( $m ) => 'due' === $m['kind'] );
		$other   = array_filter( $card['money'], static fn( $m ) => 'due' !== $m['kind'] );
		?>
		<div class="tr-dashboard__card<?php echo 'active' !== $student->status ? ' tr-dashboard__card--inactive' : ''; ?>" id="tr-child-<?php echo esc_attr( (int) $student->id ); ?>">
			<div class="tr-dashboard__child-head">
				<span class="tr-dashboard__child-icon" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( self::name( $student ), 0, 1 ) ) ); ?></span>
				<h3><?php echo esc_html( TR_Invoice_Lines::child_name( $student ) ); ?></h3>
				<span class="tr-dashboard__status tr-dashboard__status--<?php echo esc_attr( $state ); ?>"><?php echo esc_html( self::status_word( $state, $student ) ); ?></span>
			</div>
			<p class="tr-dashboard__program"><?php echo esc_html( $course ); ?></p>
			<?php if ( '' !== $dates ) : ?>
				<p class="tr-dashboard__dates"><?php echo esc_html( $dates ); ?></p>
			<?php endif; ?>
			<?php
			if ( 'problem' === $state ) {
				echo '<p class="tr-dashboard__hint">' . esc_html__( 'The course could not be opened automatically. Tangnest has been told and will fix it. You do not need to do anything.', 'tangnest-robotics' ) . '</p>';
			}
			foreach ( $due as $money ) {
				self::render_due( $money, $state );
			}
			self::render_login_box( $family, $student, in_array( $state, [ 'active', 'trial' ], true ) );
			foreach ( $other as $money ) {
				self::render_settled( $money, $state, $dates );
			}
			if ( empty( $card['money'] ) && 'active' === $student->status ) {
				echo '<p class="tr-dashboard__money">' . esc_html__( 'Please contact Tangnest to open the course.', 'tangnest-robotics' ) . '</p>';
			}
			?>
		</div>
		<?php
	}

	public static function render_due( array $money, string $state ): void {
		$invoice = $money['invoice'];
		echo '<div class="tr-dashboard__money tr-dashboard__money--due">';
		if ( ! $money['lead'] ) {
			/* translators: %s: name of the child whose card has the Pay button */
			echo '<p>' . esc_html( sprintf( __( 'Included in %s\'s payment above.', 'tangnest-robotics' ), self::name( $money['children'][0] ) ) ) . '</p></div>';
			return;
		}

		/* translators: %s: children's names */
		echo '<p>' . esc_html( sprintf( __( 'To pay for %s:', 'tangnest-robotics' ), self::names( $money['children'] ) ) ) . ' <strong>' . esc_html( self::amount( (float) $invoice->amount, (string) $invoice->currency ) ) . '</strong></p>';
		if ( TR_Payment::parents_can_pay( $invoice ) ) {
			echo '<a class="tr-payment-button tr-payment-button--dashboard" href="' . esc_url( TR_Payment::payment_page_url( (int) $invoice->id ) ) . '">' . esc_html__( 'Pay now', 'tangnest-robotics' ) . '</a>';
		}
		if ( 'waiting' === $state ) {
			echo '<p class="tr-dashboard__hint">' . esc_html__( 'The course opens when you have paid.', 'tangnest-robotics' ) . '</p>';
		}
		echo '</div>';
	}

	public static function render_settled( array $money, string $state, string $dates ): void {
		if ( 'cancelled' === $money['kind'] ) {
			$text = __( 'This registration has been cancelled. Please contact Tangnest.', 'tangnest-robotics' );
		} elseif ( 'waived' === $money['kind'] ) {
			$text = 'closed' === $state ? __( 'No payment needed. Tangnest will open the course.', 'tangnest-robotics' ) : __( 'No payment needed.', 'tangnest-robotics' );
		} elseif ( ! $money['lead'] ) {
			/* translators: %s: child's name */
			$text = sprintf( __( 'Paid together with %s.', 'tangnest-robotics' ), self::name( $money['children'][0] ) );
		} else {
			/* translators: %s: dates, e.g. "28 Dec 2026 to 28 Aug 2027" */
			$text = '' !== $dates ? sprintf( __( 'Paid. Course: %s.', 'tangnest-robotics' ), $dates ) : __( 'Paid.', 'tangnest-robotics' );
		}
		echo '<p class="tr-dashboard__money' . ( 'cancelled' === $money['kind'] ? '' : ' tr-dashboard__money--paid' ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * The child's username, password and link, for the parent. NULL: no account.
	 * The link only while the course is open for this child.
	 *
	 * @return array{user:WP_User, ours:bool, password:?string, is_new:bool, link:string, message:string}|null
	 */
	public static function access( object $family, object $student, bool $is_open ): ?array {
		$child = ! empty( $student->wp_user_id ) ? get_userdata( (int) $student->wp_user_id ) : false;
		if ( ! $child ) {
			return null;
		}

		// Ownership again, right where a password is shown: a child account of THIS family.
		$is_ours  = (int) get_user_meta( $child->ID, TR_Online::META_CHILD_FAMILY, true ) === (int) $family->id;
		$password = $is_ours ? TR_Child_Passwords::readable( $child ) : null;
		$is_new   = null === $password && null !== TR_Online::just_reset_password( (int) $student->id );
		$password = $is_new ? TR_Online::just_reset_password( (int) $student->id ) : $password;
		$link     = $is_ours && $is_open ? TR_Child_Links::url_for( $child ) : '';
		/* translators: 1: child's first name, 2: link */
		$message  = '' !== $link ? sprintf( __( 'Hello %1$s! Tap this link to open your robotics course: %2$s Keep this link for yourself.', 'tangnest-robotics' ), self::name( $student ), $link ) : '';

		return [ 'user' => $child, 'ours' => $is_ours, 'password' => $password, 'is_new' => $is_new, 'link' => $link, 'message' => $message ];
	}

	/** What "Copy" puts on the clipboard, on two lines. */
	public static function login_text( array $access ): string {
		return __( 'Username:', 'tangnest-robotics' ) . ' ' . $access['user']->user_login . "\n" . __( 'Password:', 'tangnest-robotics' ) . ' ' . $access['password'];
	}

	private static function render_login_box( object $family, object $student, bool $is_open ): void {
		$access = self::access( $family, $student, $is_open );
		if ( null === $access ) {
			return;
		}
		[ 'user' => $child, 'ours' => $is_ours, 'password' => $password, 'is_new' => $is_new, 'link' => $link, 'message' => $message ] = $access;
		$name = self::name( $student );
		?>
			<div class="tr-dashboard__login-box">
				<p class="tr-dashboard__login-row"><span><?php esc_html_e( 'Username', 'tangnest-robotics' ); ?></span> <strong class="tr-dashboard__login-value"><?php echo esc_html( $child->user_login ); ?></strong></p>
				<?php if ( null !== $password ) : ?>
					<p class="tr-dashboard__login-row"><span><?php esc_html_e( 'Password', 'tangnest-robotics' ); ?></span> <strong class="tr-dashboard__login-value"><?php echo esc_html( $password ); ?></strong></p>
					<?php if ( $is_new ) : ?>
						<p class="tr-dashboard__hint"><?php esc_html_e( 'Save this password now.', 'tangnest-robotics' ); ?></p>
					<?php endif; ?>
					<?php self::copy_button( __( 'Copy username and password', 'tangnest-robotics' ), self::login_text( $access ), 'tr-dashboard__button' ); ?>
				<?php else : ?>
					<p class="tr-dashboard__login-row"><span><?php esc_html_e( 'Password', 'tangnest-robotics' ); ?></span> <?php esc_html_e( 'Press "Get a new password" once.', 'tangnest-robotics' ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $link ) : ?>
					<a class="tr-dashboard__button tr-dashboard__send" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $message ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Send the link to my child', 'tangnest-robotics' ); ?></a>
					<a class="tr-dashboard__button tr-dashboard__open" href="<?php echo esc_url( $link ); ?>" target="_blank" rel="nofollow noopener"><?php esc_html_e( 'Open the course', 'tangnest-robotics' ); ?></a>
					<p class="tr-dashboard__hint"><?php echo esc_html( self::open_hint( $student ) ); ?></p>
					<?php self::copy_button( __( 'Copy link', 'tangnest-robotics' ), $link, 'tr-dashboard__text-button' ); ?>
				<?php endif; ?>
				<?php if ( $is_ours ) : ?>
					<form method="post" action="">
						<?php wp_nonce_field( 'tr_online_reset_' . (int) $student->id, 'tr_online_reset_nonce' ); ?>
						<input type="hidden" name="tr_online_reset_student" value="<?php echo esc_attr( (int) $student->id ); ?>">
						<button type="submit" class="tr-dashboard__text-button"><?php esc_html_e( 'Get a new password', 'tangnest-robotics' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		<?php
	}

	/** Under the button that opens the child's course. A new tab shares the browser's sign-in, so the parent is signed out in every tab. */
	public static function open_hint( object $student ): string {
		/* translators: %s: child's first name */
		return sprintf( __( 'Opens in a new tab and signs this browser in as %s; to come back as parent, sign in again.', 'tangnest-robotics' ), self::name( $student ) );
	}

	/** The text to copy sits, hidden, right before its button. */
	public static function copy_button( string $label, string $text, string $class ): void {
		echo '<span class="tr-dashboard__login-both" hidden>' . esc_html( $text ) . '</span>'
			. '<button type="button" class="' . esc_attr( $class ) . ' tr-dashboard__copy" aria-live="polite" data-copied="' . esc_attr__( 'Copied', 'tangnest-robotics' ) . '">' . esc_html( $label ) . '</button>';
	}

	/** A child who opens the parent dashboard, for example after "Open the course" on the parent's phone. */
	public static function render_child_view( WP_User $child ): void {
		?>
		<div class="tr-dashboard__empty">
			<p><?php echo esc_html( sprintf( /* translators: %s: child's first name */ __( 'You are signed in as %s.', 'tangnest-robotics' ), $child->first_name ? $child->first_name : $child->display_name ) ); ?></p>
			<a class="tr-dashboard__button" href="<?php echo esc_url( TR_App::logout_url() ); ?>"><?php esc_html_e( 'Sign in as parent', 'tangnest-robotics' ); ?></a>
		</div>
		<?php
	}

	public static function render_script(): void {
		?>
		<script>
		(function () {
			document.querySelectorAll('.tr-dashboard__copy').forEach(function (button) {
				var value = button.previousElementSibling, label = button.textContent, timer;
				function copied() {
					button.textContent = button.getAttribute('data-copied');
					clearTimeout(timer);
					timer = setTimeout(function () { button.textContent = label; }, 2000);
				}
				// No clipboard (old or in-app browser): select the text, so it can be copied by hand.
				function select() {
					var range = document.createRange(), selection = window.getSelection(), ok = false;
					value.hidden = false;
					range.selectNodeContents(value);
					selection.removeAllRanges();
					selection.addRange(range);
					try { ok = document.execCommand('copy'); } catch (e) {}
					if (ok) { value.hidden = true; copied(); }
				}
				button.addEventListener('click', function () {
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(value.textContent).then(copied, select);
					} else {
						select();
					}
				});
			});
		})();
		</script>
		<?php
	}
}
