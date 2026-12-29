<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * All plugin email goes through send(). The welcome-email flow never puts a
 * password in the message — it hands out a one-time WP password-reset key
 * instead, and never extends the 24-hour expiry (that filter is global and
 * would weaken resets for every user on the LMS site).
 */
class TR_Notifications {
	const FROM_EMAIL       = 'info@tangnest.rw';
	const WELCOME_SENT_META = '_tr_welcome_sent';

	public static function send( string $to, string $subject, string $body_html ): bool {
		add_filter( 'wp_mail_from', [ __CLASS__, 'filter_from_email' ] );
		add_filter( 'wp_mail_from_name', [ __CLASS__, 'filter_from_name' ] );

		$sent = wp_mail( $to, $subject, $body_html, [ 'Content-Type: text/html; charset=UTF-8' ] );

		remove_filter( 'wp_mail_from', [ __CLASS__, 'filter_from_email' ] );
		remove_filter( 'wp_mail_from_name', [ __CLASS__, 'filter_from_name' ] );

		if ( $sent ) {
			TR_Logger::info( 'Email sent', [ 'to' => $to, 'subject' => $subject ] );
		} else {
			TR_Logger::error( 'Email failed to send', [ 'to' => $to, 'subject' => $subject ] );
		}

		return $sent;
	}

	public static function filter_from_email(): string {
		return self::FROM_EMAIL;
	}

	public static function filter_from_name(): string {
		return get_bloginfo( 'name' );
	}

	/**
	 * Sends (or re-sends) the welcome email unconditionally and records the
	 * timestamp on success. Used directly by the admin Resend row action.
	 */
	public static function send_welcome_email( WP_User $user, int $family_id ): bool {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			TR_Logger::error( 'Could not generate password reset key', [
				'user_id' => $user->ID,
				'error'   => $key->get_error_message(),
			] );
			return false;
		}

		// Message-token slot (spec v0.7.0) — separate from the device-bound
		// access token, so this automatic send can never invalidate a link
		// the admin explicitly sent by WhatsApp or email. Reused (not
		// reminted) while still valid, so a resend of this same email
		// doesn't kill the link an earlier send already delivered — see
		// TR_Message_Tokens::get_or_generate().
		$message_token = TR_Message_Tokens::get_or_generate( $family_id );

		// tr_access on this same URL is a fallback for once the one-time
		// reset key above has been used or has expired (e.g. this is a
		// resend) — TR_Parent_Dashboard::maybe_handle_reset_link_fallback()
		// validates it on login_init and, if still good, signs the parent
		// straight in and sends them to the dashboard regardless of what
		// the reset key on its own would have done.
		$reset_url  = network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $user->user_login ) . '&tr_access=' . rawurlencode( $message_token ), 'login' );
		$students   = self::get_family_students_for_email( $family_id );
		$access_url = TR_Message_Tokens::build_url( $message_token );

		$body = self::render_welcome_template( $user, $reset_url, $students, $access_url, self::account_line( TR_Families::get( $family_id ) ) );
		$sent = self::send(
			$user->user_email,
			__( 'Welcome to Tangnest Robotics — set up your account', 'tangnest-robotics' ),
			$body
		);

		if ( $sent ) {
			update_user_meta( $user->ID, self::WELCOME_SENT_META, time() );
		}

		return $sent;
	}

	/**
	 * Guarded version used by the automatic trigger on parent creation —
	 * never re-sends on a later save of the same family.
	 */
	public static function maybe_send_welcome_email( int $user_id, int $family_id ): bool {
		if ( get_user_meta( $user_id, self::WELCOME_SENT_META, true ) ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		return self::send_welcome_email( $user, $family_id );
	}

	/**
	 * Used by the admin Resend row action — bypasses the _tr_welcome_sent
	 * guard on purpose, since this is an explicit admin request.
	 */
	public static function resend_welcome_email( int $user_id, int $family_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		return self::send_welcome_email( $user, $family_id );
	}

	/** What the parent account is for, in the welcome and access-link messages. An online family has no INTYOZA LAB fees (v0.18.1). */
	public static function account_line( ?object $family, bool $no_password = false ): string {
		if ( null !== $family && TR_Families::is_online( $family ) ) {
			return $no_password
				? __( 'This is your Tangnest Robotics parent account. From here, you can follow your children’s course and pay for it — no password needed.', 'tangnest-robotics' )
				: __( 'This is your Tangnest Robotics parent account. From here, you can follow your children’s course and pay for it.', 'tangnest-robotics' );
		}

		return $no_password
			? __( 'This is your Tangnest Robotics parent account. From here, you’ll be able to manage and pay your child’s INTYOZA LAB access fees — no password needed.', 'tangnest-robotics' )
			: __( 'This is your Tangnest Robotics parent account. From here, you’ll be able to manage and pay your child’s INTYOZA LAB access fees.', 'tangnest-robotics' );
	}

	/**
	 * Every child shares the same package now (v0.8.0), so this is looked
	 * up once for the family rather than per child via an enrollment row.
	 */
	private static function get_family_students_for_email( int $family_id ): array {
		$students = TR_Students::get_list( [ 'family_id' => $family_id, 'per_page' => 200 ] );

		$family       = TR_Families::get( $family_id );
		$package      = ( $family && ! empty( $family->package_id ) ) ? TR_Programs::get( (int) $family->package_id ) : null;
		$package_name = $package->name ?? '';

		$rows = [];
		foreach ( $students as $student ) {
			$rows[] = (object) [
				'name'    => trim( $student->first_name . ' ' . $student->last_name ),
				'program' => $package_name,
			];
		}

		return $rows;
	}

	private static function render_welcome_template( WP_User $user, string $reset_url, array $students, string $access_url, string $account_line ): string {
		ob_start();
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/emails/welcome.php';
		return ob_get_clean();
	}

	/**
	 * Standalone "here's your link" email used by the admin Send access-link
	 * row action. Reuses the family's current token when it is still usable
	 * (see TR_Access_Tokens::get_or_generate_url()) so sending by email
	 * after already sending by WhatsApp doesn't kill the first link.
	 */
	public static function send_access_link_email( WP_User $user, int $family_id ): bool {
		if ( '' === TR_Parent_Dashboard::get_url() ) {
			TR_Logger::error( 'Could not send access-link email: no dashboard page configured', [ 'family_id' => $family_id ] );
			return false;
		}

		$access_url = TR_Access_Tokens::get_or_generate_url( $family_id );
		$body       = self::render_access_link_template( $user, $access_url, self::account_line( TR_Families::get( $family_id ), true ) );

		return self::send(
			$user->user_email,
			__( 'Your Tangnest Robotics parent page link', 'tangnest-robotics' ),
			$body
		);
	}

	private static function render_access_link_template( WP_User $user, string $access_url, string $account_line ): string {
		ob_start();
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/emails/access-link.php';
		return ob_get_clean();
	}

	/**
	 * Sent by TR_Invoice_Generator immediately after an invoice is created.
	 */
	public static function send_invoice_issued_email( int $family_id, int $invoice_id ): bool {
		$family = TR_Families::get( $family_id );
		if ( null === $family ) {
			return false;
		}

		$user = get_userdata( (int) $family->parent_user_id );
		if ( ! $user ) {
			return false;
		}

		if ( ! is_email( $user->user_email ) ) {
			TR_Logger::warning( 'Invoice created but no valid email on file — parent was not notified', [
				'family_id'  => $family_id,
				'invoice_id' => $invoice_id,
			] );
			return false;
		}

		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			return false;
		}

		$students      = self::decode_invoice_snapshot( $invoice );
		$message_token = TR_Message_Tokens::get_or_generate( $family_id );
		$access_url    = TR_Message_Tokens::build_url( $message_token );
		$pay_url       = self::pay_url_with_token( (int) $invoice->id, $message_token );

		$body = self::render_invoice_issued_template( $user, $invoice, $students, $access_url, $pay_url );

		return self::send(
			$user->user_email,
			sprintf(
				/* translators: %s: billing period, e.g. 2026-09 */
				__( 'Tangnest Robotics — invoice for %s', 'tangnest-robotics' ),
				$invoice->period
			),
			$body
		);
	}

	/**
	 * Used by the admin "Send reminder" row action on the Invoices screen.
	 * Works for a pending or an overdue invoice — $days_overdue is 0
	 * unless the invoice is actually overdue. v0.11.1: checked via
	 * TR_Invoices::effective_status(), not the stored column directly —
	 * a row still stored 'pending' whose due date has already passed
	 * must still read as overdue in the email, or a reminder sent between
	 * nightly sweeps would wrongly tell the parent nothing is due yet.
	 */
	public static function send_reminder_email( int $invoice_id ): bool {
		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			return false;
		}

		$family = TR_Families::get( (int) $invoice->family_id );
		if ( null === $family ) {
			return false;
		}

		$user = get_userdata( (int) $family->parent_user_id );
		if ( ! $user ) {
			return false;
		}

		$message_token = TR_Message_Tokens::get_or_generate( (int) $family->id );
		$access_url    = TR_Message_Tokens::build_url( $message_token );
		$pay_url       = self::pay_url_with_token( (int) $invoice->id, $message_token );

		$days_overdue = 0;
		if ( 'overdue' === TR_Invoices::effective_status( $invoice ) ) {
			$days_overdue = max( 0, (int) floor( ( current_time( 'timestamp' ) - strtotime( $invoice->due_date ) ) / DAY_IN_SECONDS ) );
		}

		$body = self::render_reminder_template( $user, $invoice, $days_overdue, $access_url, $pay_url );

		return self::send(
			$user->user_email,
			sprintf(
				/* translators: %s: billing period, e.g. 2026-09 */
				__( 'Reminder: Tangnest Robotics payment for %s', 'tangnest-robotics' ),
				$invoice->period
			),
			$body
		);
	}

	private static function decode_invoice_snapshot( object $invoice ): array {
		if ( empty( $invoice->student_snapshot ) ) {
			return [];
		}

		$decoded = json_decode( $invoice->student_snapshot, true );

		return is_array( $decoded ) ? $decoded : [];
	}

	private static function render_invoice_issued_template( WP_User $user, object $invoice, array $students, string $access_url, string $pay_url ): string {
		ob_start();
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/emails/invoice-issued.php';
		return ob_get_clean();
	}

	private static function render_reminder_template( WP_User $user, object $invoice, int $days_overdue, string $access_url, string $pay_url ): string {
		ob_start();
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/emails/reminder.php';
		return ob_get_clean();
	}

	/**
	 * Single-line reminder sentence shared by the reminder email and the
	 * reminder WhatsApp message. Day count comes from $due_date against
	 * current_time( 'Y-m-d' ) — whole days, not hours, so a reminder sent
	 * late at night doesn't undercount by comparing against the current
	 * timestamp instead of the calendar date.
	 */
	public static function reminder_due_line( string $due_date ): string {
		$today    = current_time( 'Y-m-d' );
		$due_ymd  = substr( $due_date, 0, 10 );
		$day_diff = (int) round( ( strtotime( $due_ymd ) - strtotime( $today ) ) / DAY_IN_SECONDS );

		if ( $day_diff > 1 ) {
			return sprintf(
				/* translators: %d: number of days until the payment is due */
				_n(
					'We kindly remind you that your payment is due in %d day.',
					'We kindly remind you that your payment is due in %d days.',
					$day_diff,
					'tangnest-robotics'
				),
				$day_diff
			);
		}

		if ( 1 === $day_diff ) {
			return __( 'We kindly remind you that your payment is due tomorrow.', 'tangnest-robotics' );
		}

		if ( 0 === $day_diff ) {
			return __( 'We kindly remind you that your payment is due today.', 'tangnest-robotics' );
		}

		$overdue_days = abs( $day_diff );

		return sprintf(
			/* translators: %d: number of days the payment is overdue */
			_n(
				'We kindly remind you that your payment is %d day overdue.',
				'We kindly remind you that your payment is %d days overdue.',
				$overdue_days,
				'tangnest-robotics'
			),
			$overdue_days
		);
	}

	/**
	 * TR_Payment::payment_page_url() builds the bare ?tr_pay=... URL used
	 * in-session from the dashboard, where no token is needed. A message
	 * carries no session, so its Pay now link must also carry the access
	 * token — TR_Parent_Dashboard::maybe_handle_access_token() signs the
	 * parent in from that token and preserves tr_pay across its redirect,
	 * landing them straight on the payment flow in one tap.
	 *
	 * v0.10.4: built from TR_Parent_Dashboard::build_access_url() (the
	 * short /p/<token> form, or the long ?tr_access= fallback on a
	 * plain-permalink site) with ?tr_pay=... appended on top — tr_pay
	 * always arrives as an ordinary query-string parameter regardless of
	 * which form the token itself takes, since a rewrite rule only ever
	 * matches the path portion of the URL.
	 */
	public static function pay_url_with_token( int $invoice_id, string $token ): string {
		$base = TR_Parent_Dashboard::build_access_url( $token );
		if ( '' === $base ) {
			return '';
		}

		return add_query_arg( 'tr_pay', $invoice_id, $base );
	}

	/**
	 * Sent by TR_Webhook once an IremboPay payment is confirmed PAID.
	 */
	public static function send_receipt_email( int $invoice_id ): bool {
		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice ) {
			return false;
		}

		$family = TR_Families::get( (int) $invoice->family_id );
		if ( null === $family ) {
			return false;
		}

		$user = get_userdata( (int) $family->parent_user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			TR_Logger::warning( 'Receipt not sent: no valid email on file', [
				'invoice_id' => $invoice_id,
				'family_id'  => $family->id,
			] );
			return false;
		}

		$students   = self::decode_invoice_snapshot( $invoice );
		$access_url = TR_Message_Tokens::get_or_generate_url( (int) $family->id );

		$body = self::render_receipt_template( $user, $invoice, $students, $access_url );

		return self::send(
			$user->user_email,
			sprintf(
				/* translators: %s: billing period, e.g. 2026-09 */
				__( 'Receipt — Tangnest Robotics payment for %s', 'tangnest-robotics' ),
				$invoice->period
			),
			$body
		);
	}

	private static function render_receipt_template( WP_User $user, object $invoice, array $students, string $access_url ): string {
		ob_start();
		include TANGNEST_ROBOTICS_PLUGIN_DIR . 'templates/emails/receipt.php';
		return ob_get_clean();
	}

	/**
	 * E.164 ("+250788308807") to the bare-digits MSISDN form
	 * ("250788308807") that WhatsApp's web.whatsapp.com/send and
	 * IremboPay's customer.phoneNumber both actually want (v0.10.5). The
	 * phone field itself always stores the E.164 form, with the +; this
	 * is the one place that strips it, for the two external APIs that
	 * don't want it. Returns '' — never a guess — if $phone isn't valid
	 * E.164 to begin with (no country-specific handling of any kind; the
	 * same check the phone field itself is validated against on save).
	 */
	public static function msisdn( string $phone ): string {
		if ( ! preg_match( '/^\+[1-9]\d{7,14}$/', $phone ) ) {
			return '';
		}

		return substr( $phone, 1 );
	}

	/**
	 * Shared by every WhatsApp send in the plugin (access links, payment
	 * reminders). Each line is esc_attr() + urlencode()'d individually,
	 * then joined with a lowercase "%0a" — urlencode()'ing the already-joined
	 * string would encode the "%0a" markers themselves and collapse every
	 * line break. Returns '' if the phone isn't a valid E.164 number.
	 *
	 * The caller must emit the result via a raw header() call, never
	 * wp_redirect()/wp_safe_redirect() (both run wp_sanitize_redirect(),
	 * which strips "%0d"/"%0a" as a CRLF-injection defense) or esc_url()
	 * (which uppercases any surviving "%0a" to "%0A") — either would delete
	 * the line breaks WhatsApp Web needs to render the message.
	 */
	public static function build_whatsapp_message_url( string $phone, array $lines ): string {
		$whatsapp_number = self::msisdn( $phone );
		if ( '' === $whatsapp_number ) {
			return '';
		}

		$encoded_lines = array_map( static function ( $line ) {
			return urlencode( esc_attr( $line ) );
		}, $lines );

		$text = implode( '%0a', $encoded_lines );

		return 'https://web.whatsapp.com/send?phone=' . $whatsapp_number . '&text=' . $text;
	}
}
