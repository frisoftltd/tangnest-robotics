<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Payment initiation. The family paying is always resolved from
 * get_current_user_id() — the invoice ID arriving in a URL is only ever
 * used to look up a candidate row, never trusted for authorization. A
 * mismatch between that row's family_id and the session's family is
 * treated identically to "invoice not found", so a tampered ID can never
 * distinguish "exists but isn't yours" from "doesn't exist".
 *
 * "Should we reuse the invoice already on this row" is decided entirely
 * from our own data: the irembopay_expires_at we stored when we created it,
 * plus our own invoice status. If that reuse window has passed, or the
 * invoice was never actually created remotely, a fresh IremboPay invoice is
 * created.
 *
 * v0.14.3: an IremboPay number belongs to the mode it was created in, told
 * by our own reference (TRT- = test, TR- = live). A number from the other
 * mode is never reused, paid or looked up. That is what makes a staging
 * copy of the live invoices harmless.
 */
class TR_Payment {
	const LIVE_PREFIX = 'TR-';
	const TEST_PREFIX = 'TRT-';

	/** invoice id => what arrived, for payments that could not be accepted. See hold(). */
	const HOLDS_OPTION = 'tangnest_robotics_payment_holds';

	/**
	 * @return array{success:bool, invoice:?object, irembopay_invoice_number:string, error:string}
	 */
	public static function initiate( int $invoice_id ): array {
		if ( ! TR_IremboPay_Settings::is_enabled() ) {
			return self::error( __( 'Online payments are not available right now.', 'tangnest-robotics' ) );
		}

		if ( ! is_user_logged_in() ) {
			return self::error( __( 'Please log in to pay.', 'tangnest-robotics' ) );
		}

		$current_user = wp_get_current_user();
		$families     = TR_Families::get_all_by_user( $current_user->ID );

		if ( empty( $families ) ) {
			return self::error( __( 'No family record was found for your account.', 'tangnest-robotics' ) );
		}

		$invoice = TR_Invoices::get( $invoice_id );

		// v0.15.0: a parent can have one family of each type. The invoice must
		// belong to one of THEIR families; that family is the one that pays.
		$family = null;
		foreach ( $families as $candidate ) {
			if ( null !== $invoice && (int) $invoice->family_id === (int) $candidate->id ) {
				$family = $candidate;
			}
		}

		// Same generic message whether the invoice doesn't exist at all or
		// simply belongs to a different family — never confirm or deny
		// that a given ID exists to someone who doesn't own it.
		if ( null === $invoice || null === $family ) {
			TR_Logger::warning( 'Payment initiation refused: invoice does not belong to this family', [
				'invoice_id' => $invoice_id,
				'user_id'    => $current_user->ID,
			] );
			return self::error( __( 'Invoice not found.', 'tangnest-robotics' ) );
		}

		if ( ! in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ) {
			return self::error( __( 'This invoice is not payable.', 'tangnest-robotics' ) );
		}

		if ( (float) $invoice->amount <= 0 ) {
			return self::error( __( 'This invoice has no amount due.', 'tangnest-robotics' ) );
		}

		if ( ! empty( $invoice->irembopay_invoice_number ) && self::is_current_mode( $invoice ) && self::is_reusable( $invoice ) ) {
			TR_Logger::info( 'Reusing existing IremboPay invoice', [
				'invoice_id'               => $invoice->id,
				'irembopay_invoice_number' => $invoice->irembopay_invoice_number,
			] );
			return [ 'success' => true, 'invoice' => $invoice, 'irembopay_invoice_number' => $invoice->irembopay_invoice_number, 'error' => '' ];
		}

		$api = new TR_IremboPay_API( TR_IremboPay_Settings::secret_key() );
		return self::create_new( $api, $invoice, $family, $current_user );
	}

	private static function is_reusable( object $invoice ): bool {
		if ( empty( $invoice->irembopay_expires_at ) ) {
			return false;
		}

		return strtotime( $invoice->irembopay_expires_at ) > current_time( 'timestamp' );
	}

	private static function error( string $message ): array {
		return [ 'success' => false, 'invoice' => null, 'irembopay_invoice_number' => '', 'error' => $message ];
	}

	/** True when this invoice's IremboPay number was created in the mode the site is in now. */
	public static function is_current_mode( object $invoice ): bool {
		$is_test = 0 === strpos( (string) ( $invoice->irembopay_transaction_id ?? '' ), self::TEST_PREFIX );

		return TR_IremboPay_Settings::is_test_mode() === $is_test;
	}

	/**
	 * The one place that decides what a "PAID" answer from IremboPay does
	 * (v0.14.3), whether it arrived as a notice or because staff asked.
	 * Same amount check, payment, receipt and enrollment for both.
	 *
	 * @param array  $data   IremboPay's "data" block.
	 * @param string $source "notice" or "check", for the log.
	 * @return string paid | already_paid | not_paid | held | not_saved
	 */
	public static function confirm( object $invoice, array $data, string $source ): string {
		$context = [
			'invoice_id'               => (int) $invoice->id,
			'irembopay_invoice_number' => $invoice->irembopay_invoice_number,
			'source'                   => $source,
		];

		if ( 'paid' === $invoice->status ) {
			TR_Logger::info( 'IremboPay: invoice already paid, no action taken', $context );
			return 'already_paid';
		}

		$status = $data['paymentStatus'] ?? '';
		if ( 'PAID' !== $status ) {
			// An expired or failed IremboPay invoice does not mean the
			// family stopped owing money — never mark anything failed here.
			TR_Logger::info( 'IremboPay: non-PAID status, nothing changed', $context + [ 'status' => is_scalar( $status ) ? substr( (string) $status, 0, 20 ) : '' ] );
			return 'not_paid';
		}

		if ( ! self::is_current_mode( $invoice ) ) {
			return self::hold( $invoice, 'other_mode', $data, $source );
		}
		if ( TR_IremboPay_Settings::is_live_paused() ) {
			return self::hold( $invoice, 'paused', $data, $source );
		}

		$currency = $data['currency'] ?? null;
		if ( null !== $currency && self::clean_currency( $currency ) !== self::clean_currency( $invoice->currency ?? 'RWF' ) ) {
			return self::hold( $invoice, 'currency', $data, $source );
		}

		$amount = $data['amount'] ?? null;
		if ( null !== $amount && ( ! is_numeric( $amount ) || abs( (float) $amount - (float) $invoice->amount ) > 0.009 ) ) {
			return self::hold( $invoice, 'amount', $data, $source );
		}
		if ( null === $amount || null === $currency ) {
			// Documented as always present. Not a mismatch, so not held — but worth seeing.
			TR_Logger::warning( 'IremboPay: PAID without an amount or a currency, it could not be compared', $context );
		}

		$reference = $data['transactionId'] ?? '';
		if ( ! self::mark_paid_and_advance( (int) $invoice->id, (int) $invoice->family_id, is_scalar( $reference ) ? (string) $reference : '' ) ) {
			$now = TR_Invoices::get( (int) $invoice->id );
			if ( null !== $now && 'paid' === $now->status ) {
				TR_Logger::info( 'IremboPay: invoice was paid by another request at the same moment, no action taken', $context );
				return 'already_paid';
			}
			TR_Logger::error( 'IremboPay: the payment could not be saved', $context );
			return 'not_saved';
		}

		TR_Notifications::send_receipt_email( (int) $invoice->id );

		TR_Logger::info( 'IremboPay: invoice marked paid', $context + [
			'family_id' => $invoice->family_id,
			'amount'    => $invoice->amount,
		] );

		return 'paid';
	}

	/** @param mixed $currency Comes from outside: letters only, short. */
	private static function clean_currency( $currency ): string {
		return is_scalar( $currency ) ? substr( (string) preg_replace( '/[^A-Z]/', '', strtoupper( (string) $currency ) ), 0, 8 ) : '';
	}

	// ------------------------------------------------- payments held for staff

	/** Leaves the invoice unpaid, logs why, and keeps a line for staff to see. */
	private static function hold( object $invoice, string $reason, array $data, string $source ): string {
		$amount = $data['amount'] ?? null;
		$line   = [
			'time'     => current_time( 'mysql' ),
			'reason'   => $reason,
			'source'   => $source,
			'amount'   => is_numeric( $amount ) ? (float) $amount : null,
			'currency' => self::clean_currency( $data['currency'] ?? '' ),
		];

		$holds                       = self::holds();
		$holds[ (int) $invoice->id ] = $line;
		update_option( self::HOLDS_OPTION, $holds, false );

		TR_Logger::error( 'IremboPay payment held, the invoice stays unpaid', [ 'invoice_id' => (int) $invoice->id, 'expected_amount' => $invoice->amount ] + $line );

		return 'held';
	}

	public static function holds(): array {
		$holds = get_option( self::HOLDS_OPTION, [] );

		return is_array( $holds ) ? $holds : [];
	}

	/** Hooked to tr_invoice_paid: however the invoice got paid, there is nothing left to look at. */
	public static function clear_hold( $invoice_id ): void {
		$holds = self::holds();
		if ( isset( $holds[ (int) $invoice_id ] ) ) {
			unset( $holds[ (int) $invoice_id ] );
			update_option( self::HOLDS_OPTION, $holds, false );
		}
	}

	/** One plain sentence per held payment whose invoice is still unpaid. */
	public static function hold_messages(): array {
		$messages = [];

		foreach ( self::holds() as $invoice_id => $line ) {
			$invoice = TR_Invoices::get( (int) $invoice_id );
			if ( null === $invoice || ! in_array( $invoice->status, [ 'pending', 'overdue' ], true ) ) {
				continue;
			}

			$received = null === $line['amount'] ? __( 'an unreadable amount', 'tangnest-robotics' ) : number_format( (float) $line['amount'], 0 ) . ' ' . $line['currency'];
			$expected = number_format( (float) $invoice->amount, 0 ) . ' ' . $invoice->currency;

			if ( 'other_mode' === $line['reason'] ) {
				$why = TR_IremboPay_Settings::is_test_mode()
					? __( 'it belongs to a live payment, and this site is in test mode. Switch test mode off, then use "Check with IremboPay".', 'tangnest-robotics' )
					: __( 'it belongs to a test payment, and this site is in live mode. No real money was received.', 'tangnest-robotics' );
			} elseif ( 'paused' === $line['reason'] ) {
				$why = __( 'live payments are paused on this site. See Settings > IremboPay.', 'tangnest-robotics' );
			} else {
				/* translators: 1: amount received, 2: amount expected */
				$why = sprintf( __( 'IremboPay says %1$s was paid, but the invoice is for %2$s. Compare it with IremboPay before you record anything.', 'tangnest-robotics' ), $received, $expected );
			}

			/* translators: 1: invoice number, 2: date and time, 3: reason */
			$messages[] = sprintf( __( 'Invoice #%1$d is still unpaid. A payment was reported on %2$s, but %3$s', 'tangnest-robotics' ), (int) $invoice_id, (string) $line['time'], $why );
		}

		return $messages;
	}

	// ----------------------------------------------- "Check with IremboPay"

	/** Staff may ask IremboPay about this invoice: unpaid, with a number from the current mode. */
	public static function can_check( object $invoice ): bool {
		return in_array( $invoice->status, [ 'pending', 'overdue' ], true )
			&& ! empty( $invoice->irembopay_invoice_number )
			&& self::is_current_mode( $invoice );
	}

	/** Asks IremboPay whether the invoice is paid, and acts on the answer. @return string A key of check_messages(). */
	public static function check_with_irembopay( int $invoice_id ): string {
		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice || ! self::can_check( $invoice ) ) {
			return 'check_not_possible';
		}
		if ( ! TR_IremboPay_Settings::is_ready() ) {
			return 'check_not_ready';
		}

		$number = (string) $invoice->irembopay_invoice_number;
		$api    = new TR_IremboPay_API( TR_IremboPay_Settings::secret_key() );
		$answer = $api->get_invoice( $number );
		$code   = (int) ( $answer['http_code'] ?? 0 );
		$data   = isset( $answer['data'] ) && is_array( $answer['data'] ) ? $answer['data'] : [];

		if ( 200 !== $code || empty( $answer['success'] ) || empty( $data['paymentStatus'] ) || (string) ( $data['invoiceNumber'] ?? $number ) !== $number ) {
			TR_Logger::warning( 'IremboPay check: no usable answer', [ 'invoice_id' => $invoice_id, 'http_code' => $code ] );

			return [ 0 => 'check_no_answer', 401 => 'check_refused', 403 => 'check_refused', 404 => 'check_not_found', 405 => 'check_proxy_refused' ][ $code ] ?? 'check_unexpected';
		}

		// Read again: the request may have taken up to 20 seconds, and the amount or the number may have changed.
		$invoice = TR_Invoices::get( $invoice_id );
		if ( null === $invoice || (string) $invoice->irembopay_invoice_number !== $number ) {
			return 'check_not_possible';
		}

		return 'check_' . self::confirm( $invoice, $data, 'check' );
	}

	/** Shared by the Invoices and Online screens. */
	public static function check_messages(): array {
		return [
			'check_paid'          => [ 'success', __( 'IremboPay confirms the payment. The invoice is now marked as paid.', 'tangnest-robotics' ) ],
			'check_already_paid'  => [ 'success', __( 'This invoice was already marked as paid. Nothing changed.', 'tangnest-robotics' ) ],
			'check_not_paid'      => [ 'info', __( 'IremboPay says this invoice is not paid yet. Nothing changed.', 'tangnest-robotics' ) ],
			'check_held'          => [ 'error', __( 'IremboPay reports a payment that does not match the invoice. The invoice stays unpaid. The reason is shown below.', 'tangnest-robotics' ) ],
			'check_not_saved'     => [ 'error', __( 'IremboPay confirms the payment, but it could not be saved. Please try again.', 'tangnest-robotics' ) ],
			'check_not_found'     => [ 'warning', __( 'IremboPay does not know this invoice number. Nothing changed.', 'tangnest-robotics' ) ],
			'check_proxy_refused' => [ 'warning', __( 'The proxy does not allow this check yet', 'tangnest-robotics' ) ],
			'check_refused'       => [ 'error', __( 'IremboPay refused the secret key. Check it under Settings > IremboPay.', 'tangnest-robotics' ) ],
			'check_no_answer'     => [ 'error', __( 'IremboPay did not answer in time. Nothing changed. Please try again.', 'tangnest-robotics' ) ],
			'check_unexpected'    => [ 'error', __( 'IremboPay sent an answer that could not be used. Nothing changed. See the plugin log.', 'tangnest-robotics' ) ],
			'check_not_ready'     => [ 'error', __( 'Online payments are not ready on this site. See Settings > IremboPay.', 'tangnest-robotics' ) ],
			'check_not_possible'  => [ 'error', __( 'This invoice cannot be checked with IremboPay.', 'tangnest-robotics' ) ],
		];
	}

	/**
	 * The same sequence for every IremboPay payment — one code path for "an
	 * invoice just got paid". Advances the family exactly once (v0.8.0) —
	 * every child on a package finishes together, so progress lives on the
	 * family now, not once per enrollment.
	 *
	 * @return bool False when this call did not change the invoice (already
	 *              paid, or not saved): then nothing else happens either.
	 */
	public static function mark_paid_and_advance( int $invoice_id, int $family_id, string $transaction_id ): bool {
		TR_Invoices::mark_paid( $invoice_id, [
			'payment_method'    => 'irembopay',
			'payment_reference' => $transaction_id,
			'recorded_by'       => 0,
		], $changed );

		if ( ! $changed ) {
			return false;
		}

		TR_Families::increment_months_paid( $family_id );

		TR_Family_Events::record(
			$family_id,
			'invoice_paid',
			sprintf(
				/* translators: %d: invoice ID */
				__( 'Invoice #%d paid via IremboPay', 'tangnest-robotics' ),
				$invoice_id
			),
			null,
			(string) $invoice_id
		);

		return true;
	}

	private static function create_new( TR_IremboPay_API $api, object $invoice, object $family, WP_User $user ): array {
		$phone        = get_user_meta( $user->ID, 'phone_number', true );
		$phone_msisdn = TR_Notifications::msisdn( $phone );

		$transaction_id = ( TR_IremboPay_Settings::is_test_mode() ? self::TEST_PREFIX : self::LIVE_PREFIX ) . $invoice->id . '-' . strtoupper( substr( wp_generate_password( 12, false, false ), 0, 8 ) );

		$expiry_dt   = ( new DateTime( 'now', wp_timezone() ) )->modify( '+' . TR_IremboPay_Settings::expiry_hours() . ' hours' );
		$expiry_atom = $expiry_dt->format( DateTime::ATOM );

		$product_code = self::product_code_for_invoice( $invoice );

		// Caught here, not by IremboPay's BAD_PRODUCT rejection — the
		// dashboard and emails are also supposed to hide the Pay button in
		// this exact situation (see has_resolvable_product_code()), so
		// reaching this point at all means that guard was bypassed or a
		// package was edited after the button was rendered.
		if ( '' === $product_code ) {
			TR_Logger::error( 'Cannot start IremboPay payment: no product code resolves for this invoice', [
				'invoice_id' => $invoice->id,
				'family_id'  => $family->id,
				'issue'      => self::package_issue_for_invoice( $invoice ),
			] );
			return self::error( __( 'Online payment is not set up for this package yet. Please contact Tangnest.', 'tangnest-robotics' ) );
		}

		$payment_item = [
			'unitAmount' => (int) round( (float) $invoice->amount ), // RWF has no minor units — must be an integer, never a float.
			'quantity'   => 1,
			'code'       => $product_code,
		];

		$payload = [
			'transactionId'            => $transaction_id,
			'paymentAccountIdentifier' => TR_IremboPay_Settings::payment_account_identifier(),
			'customer'                 => [
				'email'       => $user->user_email,
				'phoneNumber' => $phone_msisdn,
				'name'        => $user->display_name,
			],
			'paymentItems'             => [ $payment_item ],
			'description'              => sprintf(
				/* translators: 1: billing period, 2: comma-separated child names */
				__( 'Robotics fees %1$s — %2$s', 'tangnest-robotics' ),
				$invoice->period,
				implode( ', ', self::student_names_for_invoice( $invoice ) )
			),
			'language'                 => 'EN',
			'expiryAt'                 => $expiry_atom,
		];

		$result = $api->create_invoice( $payload );

		if ( empty( $result['success'] ) || empty( $result['data']['invoiceNumber'] ) ) {
			TR_Logger::error( 'Failed to create IremboPay invoice', [
				'invoice_id' => $invoice->id,
				'family_id'  => $family->id,
				'message'    => $result['message'] ?? '',
			] );
			return self::error( __( 'Could not start the payment. Please try again shortly.', 'tangnest-robotics' ) );
		}

		$irembopay_invoice_number = $result['data']['invoiceNumber'];

		TR_Invoices::set_irembopay_reference(
			(int) $invoice->id,
			$irembopay_invoice_number,
			$transaction_id,
			$expiry_dt->format( 'Y-m-d H:i:s' )
		);

		TR_Logger::info( 'IremboPay invoice created', [
			'invoice_id'               => $invoice->id,
			'family_id'                => $family->id,
			'irembopay_invoice_number' => $irembopay_invoice_number,
			'amount'                   => $invoice->amount,
		] );

		return [ 'success' => true, 'invoice' => $invoice, 'irembopay_invoice_number' => $irembopay_invoice_number, 'error' => '' ];
	}

	/**
	 * True when a Pay attempt on this invoice would actually have a product
	 * code to send IremboPay — the dashboard and email templates use this
	 * to hide the Pay button and show a plain "contact us" line instead,
	 * rather than let a parent hit "Could not start the payment".
	 */
	public static function has_resolvable_product_code( object $invoice ): bool {
		return '' !== self::product_code_for_invoice( $invoice );
	}

	/**
	 * The single check every Pay button should use (v0.8.0). A family with
	 * no package at all must never show one, even if a global default
	 * product code happens to be configured — that default exists to cover
	 * a package with no code of its own, not a missing package entirely.
	 */
	public static function is_payable( object $invoice ): bool {
		$family = TR_Families::get( (int) $invoice->family_id );
		if ( null === $family || empty( $family->package_id ) ) {
			return false;
		}

		return self::has_resolvable_product_code( $invoice );
	}

	/** Everything a parent-facing Pay button needs, in one question (v0.14.3). */
	public static function parents_can_pay( object $invoice ): bool {
		return TR_IremboPay_Settings::is_enabled() && self::is_payable( $invoice );
	}

	/**
	 * Test mode uses one sandbox code for every package: package codes
	 * belong to the live account.
	 *
	 * The family's package code, falling back to the settings default —
	 * there is exactly one package per family now (v0.8.0), not one
	 * program per child, so there is no "first active enrollment with a
	 * code" search to do any more.
	 */
	public static function product_code_for_invoice( object $invoice ): string {
		if ( TR_IremboPay_Settings::is_test_mode() ) {
			return TR_IremboPay_Settings::default_product_code();
		}

		$family = TR_Families::get( (int) $invoice->family_id );

		if ( $family && ! empty( $family->package_id ) ) {
			$package = TR_Programs::get( (int) $family->package_id );
			if ( $package && ! empty( $package->irembopay_product_code ) ) {
				return $package->irembopay_product_code;
			}
		}

		return TR_IremboPay_Settings::default_product_code();
	}

	/**
	 * For the log line only, when create_new() finds no resolvable code at
	 * all — names the specific package missing one, or notes the family
	 * has no package, so the log says what an admin needs to go fix.
	 */
	private static function package_issue_for_invoice( object $invoice ): string {
		$family = TR_Families::get( (int) $invoice->family_id );

		if ( null === $family || empty( $family->package_id ) ) {
			return 'family has no package';
		}

		$package = TR_Programs::get( (int) $family->package_id );
		if ( null === $package ) {
			return 'family package no longer exists';
		}

		return empty( $package->irembopay_product_code ) ? 'package "' . $package->name . '" has no product code' : '';
	}

	private static function student_names_for_invoice( object $invoice ): array {
		if ( empty( $invoice->student_snapshot ) ) {
			return [];
		}

		$decoded = json_decode( $invoice->student_snapshot, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		return array_values( array_filter( array_map( static function ( $row ) {
			return $row['student_name'] ?? '';
		}, $decoded ) ) );
	}

	public static function payment_page_url( int $invoice_id ): string {
		$dashboard_url = TR_Parent_Dashboard::get_url();
		if ( '' === $dashboard_url ) {
			return '';
		}

		return add_query_arg( 'tr_pay', $invoice_id, $dashboard_url );
	}
}
