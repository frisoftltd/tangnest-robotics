<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * REST route tangnest-robotics/v1/webhook, PLUS interception of the
 * sibling woocommerce-irembopay plugin's irembopay/v1/webhook route
 * (spec v0.7.1).
 *
 * IremboPay's merchant account allows exactly one registered callback
 * URL. It is currently the WooCommerce plugin's route, and it cannot be
 * changed without breaking live LMS course payments. So instead of ever
 * receiving traffic on our own route, our webhooks arrive at the
 * WooCommerce plugin's URL — this class hooks rest_pre_dispatch to look
 * at the payload before that route's own callback runs, claims it if the
 * invoiceNumber is one of ours, and otherwise returns $result completely
 * untouched so WooCommerce's own handler processes it exactly as it
 * always has.
 *
 * v0.18.0: our own route is the address to set in the IremboPay portal once
 * nothing is sold through WooCommerce any more. The old address keeps working
 * for our invoices, also with the WooCommerce plugins switched off:
 * rest_pre_dispatch runs before WordPress looks for a route.
 *
 * permission_callback is '__return_true' on purpose: authenticity comes
 * from the HMAC signature, not from WordPress auth — IremboPay's servers
 * have no WP session to present. v0.14.3: the signature is always checked
 * and the result logged, but a notice is refused for it only when
 * Settings > IremboPay > Signature check says "Enforce".
 *
 * Payload field names (paymentStatus, the "data" wrapper, invoiceNumber,
 * transactionId) match the sibling woocommerce-irembopay plugin's
 * IremboPay_Webhook class, which processes live payments on this same
 * server. That class also handles FAILED and CANCELLED by moving its
 * WooCommerce order to a matching status — this plugin deliberately does
 * not: an invoice here represents an ongoing family obligation, not a
 * one-shot order, so a failed or cancelled IremboPay attempt changes
 * nothing except what's logged. Only PAID ever moves an invoice.
 */
class TR_Webhook {
	const NAMESPACE = 'tangnest-robotics/v1';
	const ROUTE     = '/webhook';

	// The only URL IremboPay is actually configured to call. Compared
	// against WP_REST_Request::get_route(), which always has a leading
	// slash, e.g. "/irembopay/v1/webhook".
	const INTERCEPT_ROUTE_PATH = '/irembopay/v1/webhook';

	/** v0.18.0: which address a notice came in on, for the log. */
	const ADDRESS_OWN = 'own: /tangnest-robotics/v1/webhook';
	const ADDRESS_OLD = 'old: /irembopay/v1/webhook';

	/** The documented header first, then the one this plugin used to read. */
	const SIGNATURE_HEADERS = [ 'irembopay-signature', 'x-irembopay-signature' ];

	/** Seconds a signed notice stays fresh. */
	const MAX_AGE = 300;

	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'rest_pre_dispatch', [ $this, 'maybe_intercept' ], 10, 3 );
	}

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, self::ROUTE, [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle' ],
			'permission_callback' => '__return_true',
		] );
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		return self::process( $request->get_body(), self::signature_headers( $request ), self::ADDRESS_OWN );
	}

	/** @return array<string,string> Header name => value, only the ones that arrived. */
	private static function signature_headers( WP_REST_Request $request ): array {
		$found = [];
		foreach ( self::SIGNATURE_HEADERS as $name ) {
			$value = $request->get_header( $name );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$found[ $name ] = trim( $value );
			}
		}

		return $found;
	}

	/**
	 * Tries every header, method and saved key, and says what matched — by
	 * name only. No key, signature or part of one is ever in the result.
	 *
	 * Methods: "documented" signs timestamp + "#" + body and sends
	 * "t=..., s=..."; "old" signs the body alone and is kept for one release.
	 *
	 * IremboPay's own example has the timestamp in milliseconds; seconds are
	 * accepted too, and the result says which one it was.
	 *
	 * @return array{arrived:bool, valid:bool, reason:string, header:string, method:string, key:string, timestamp_unit:string, fresh:?bool}
	 */
	public static function check_signature( string $raw_body, array $headers ): array {
		$result = [
			'arrived'        => [] !== $headers,
			'valid'          => false,
			'reason'         => 'no_signature',
			'header'         => '',
			'method'         => '',
			'key'            => '',
			'timestamp_unit' => '',
			'fresh'          => null,
		];
		if ( ! $result['arrived'] ) {
			return $result;
		}

		$keys = array_filter( [
			'webhook_secret' => TR_IremboPay_Settings::webhook_secret(),
			'api_secret_key' => TR_IremboPay_Settings::secret_key(),
		], static fn( $key ) => '' !== $key );
		if ( [] === $keys ) {
			$result['reason'] = 'no_key_saved';
			return $result;
		}

		$result['reason'] = 'no_match';

		foreach ( $headers as $name => $value ) {
			$timestamp = 1 === preg_match( '/(?:^|,)\s*t\s*=\s*(\d{1,16})\s*(?:,|$)/', $value, $m ) ? $m[1] : '';
			$signature = strtolower( 1 === preg_match( '/(?:^|,)\s*s\s*=\s*([0-9a-f]+)\s*(?:,|$)/i', $value, $m ) ? $m[1] : $value );

			$signed_texts = [ 'old' => $raw_body ];
			if ( '' !== $timestamp ) {
				$signed_texts = [ 'documented' => $timestamp . '#' . $raw_body ] + $signed_texts;
			}

			foreach ( $signed_texts as $method => $text ) {
				foreach ( $keys as $key_name => $key ) {
					if ( ! hash_equals( hash_hmac( 'sha256', $text, $key ), $signature ) ) {
						continue;
					}

					$result = array_merge( $result, [ 'valid' => true, 'reason' => 'ok', 'header' => $name, 'method' => $method, 'key' => $key_name ] );

					if ( 'documented' === $method ) {
						$is_ms                    = (float) $timestamp >= 100000000000;
						$sent_at                  = $is_ms ? (float) $timestamp / 1000 : (float) $timestamp;
						$result['timestamp_unit'] = $is_ms ? 'milliseconds' : 'seconds';
						$result['fresh']          = abs( time() - $sent_at ) <= self::MAX_AGE;
						if ( ! $result['fresh'] ) {
							$result['reason'] = 'too_old';
						}
					}

					return $result;
				}
			}
		}

		return $result;
	}

	/**
	 * Never touches a request that isn't a POST to the exact WooCommerce
	 * webhook route, and never touches a $result some earlier filter has
	 * already decided — cheap checks first, no logging on the (overwhelming
	 * majority) non-matching case, same lesson as the v0.5.1 debug-logging
	 * cleanup: rest_pre_dispatch fires for every REST request site-wide.
	 *
	 * Anything past that point is wrapped in try/catch/finally: malformed
	 * JSON, a missing field, or any unexpected exception all fall through
	 * to $result unchanged rather than risk ever being the reason an LMS
	 * course payment breaks. The finally block logs exactly once per
	 * request that actually reaches this route, regardless of which path
	 * out of the method was taken.
	 */
	public function maybe_intercept( $result, $server, WP_REST_Request $request ) {
		if ( null !== $result ) {
			return $result;
		}

		if ( self::INTERCEPT_ROUTE_PATH !== $request->get_route() || 'POST' !== $request->get_method() ) {
			return $result;
		}

		$invoice_number = '';
		$claimed        = false;
		$outcome        = 'not_ours';

		try {
			$raw_body = $request->get_body();
			$payload  = json_decode( $raw_body, true );

			if ( ! is_array( $payload ) ) {
				$outcome = 'invalid_payload';
				return $result;
			}

			$data = $payload['data'] ?? $payload;

			if ( ! is_array( $data ) || ! is_string( $data['invoiceNumber'] ?? null ) || '' === $data['invoiceNumber'] ) {
				$outcome = 'missing_invoice_number';
				return $result;
			}

			$invoice_number = $data['invoiceNumber'];

			$invoice = TR_Invoices::get_by_irembopay_invoice_number( $invoice_number );
			if ( null === $invoice ) {
				$outcome = 'not_ours';
				return $result;
			}

			$claimed  = true;
			$response = self::process( $raw_body, self::signature_headers( $request ), self::ADDRESS_OLD );
			$outcome  = 'http_' . $response->get_status();

			return $response;
		} catch ( \Throwable $e ) {
			$outcome = 'exception: ' . $e->getMessage();
			return $result;
		} finally {
			$context = [
				'irembopay_invoice_number' => $invoice_number,
				'claimed'                  => $claimed,
				'outcome'                  => $outcome,
			];

			// v0.11.0: a webhook retrying for an invoice that's never going
			// to be ours (e.g. IremboPay retrying a dead test invoice,
			// 21 times in one hour on 26 Nov 2026) is routine noise, not
			// something worth an info-level line every time it fires.
			// Anything we actually claimed, or couldn't even parse, still
			// logs at info.
			if ( 'not_ours' === $outcome ) {
				TR_Logger::debug( 'IremboPay webhook interception', $context );
			} else {
				TR_Logger::info( 'IremboPay webhook interception', $context );
			}
		}
	}

	/**
	 * The actual webhook logic, shared by both our own route (handle())
	 * and the interception path above — one place that knows how to turn
	 * a raw IremboPay payload into an invoice update, so neither call site
	 * duplicates the idempotency check or the mark_paid_and_advance() call.
	 *
	 * @param array<string,string> $signatures See signature_headers().
	 * @param string               $address    ADDRESS_OWN or ADDRESS_OLD. For the log only: both are handled the same.
	 */
	public static function process( string $raw_body, array $signatures = [], string $address = self::ADDRESS_OWN ): WP_REST_Response {
		// Logged first, before any parsing — this is the line you want at
		// 2am when this misbehaves.
		TR_Logger::debug( 'IremboPay webhook received', [ 'raw_body' => $raw_body ] );

		$check   = self::check_signature( $raw_body, $signatures );
		$enforce = TR_IremboPay_Settings::enforces_signatures();
		$refuse  = $enforce && ( ! $check['valid'] || false === $check['fresh'] );

		TR_Logger::log( 'IremboPay webhook signature', $refuse ? 'error' : 'info', $check + [ 'address' => $address, 'mode' => $enforce ? 'enforce' : 'observe', 'refused' => $refuse ] );

		if ( $refuse ) {
			return new WP_REST_Response( [ 'error' => 'invalid_signature' ], 401 );
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			TR_Logger::error( 'IremboPay webhook rejected: body is not valid JSON', [] );
			return new WP_REST_Response( [ 'error' => 'invalid_payload' ], 400 );
		}

		$data           = $payload['data'] ?? $payload;
		$invoice_number = is_array( $data ) ? ( $data['invoiceNumber'] ?? '' ) : '';

		if ( ! is_string( $invoice_number ) || '' === $invoice_number ) {
			TR_Logger::error( 'IremboPay webhook rejected: no invoiceNumber in payload', [] );
			return new WP_REST_Response( [ 'error' => 'missing_invoice_number' ], 400 );
		}

		$invoice = TR_Invoices::get_by_irembopay_invoice_number( $invoice_number );
		if ( null === $invoice ) {
			TR_Logger::error( 'IremboPay webhook: invoice not found', [ 'irembopay_invoice_number' => $invoice_number ] );
			return new WP_REST_Response( [ 'error' => 'invoice_not_found' ], 404 );
		}

		// Idempotency: IremboPay retries webhook delivery. confirm() changes
		// an already-paid invoice in no way — a double-increment of
		// months_paid would corrupt every parent's progress, and there is no
		// undo for that. Same code as the staff "Check with IremboPay".
		$result = TR_Payment::confirm( $invoice, $data, 'notice' );

		// Everything we have dealt with is answered with 200, a held payment
		// included: repeating the notice would not change the answer. Only a
		// payment that could not be saved is worth sending again.
		$answers = [
			'paid'         => 'processed',
			'already_paid' => 'already_processed',
			'not_paid'     => 'acknowledged',
			'held'         => 'held',
		];
		if ( ! isset( $answers[ $result ] ) ) {
			return new WP_REST_Response( [ 'error' => 'not_saved' ], 500 );
		}

		return new WP_REST_Response( [ 'status' => $answers[ $result ] ], 200 );
	}
}
