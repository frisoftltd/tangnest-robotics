<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Accessor for the IremboPay settings option group. One grouped option
 * rather than many separate rows in wp_options.
 *
 * v0.14.3 — two modes. In TEST mode every accessor below returns the
 * sandbox value and the live keys are never read; in LIVE mode it is the
 * other way round. Callers never choose: they ask for secret_key() and get
 * the right one, or '' when payments must not happen.
 *
 * Three locks keep a copy of the live site away from live payments:
 * 1. A site whose WordPress environment type is not "production" is always
 *    in test mode, whatever the setting says.
 * 2. The live site's address is remembered. At any other address, live
 *    payments are paused until an administrator confirms.
 * 3. A value containing "_live_" is refused in every sandbox field, when it
 *    is saved and again when it is read.
 */
class TR_IremboPay_Settings {
	const OPTION = 'tangnest_robotics_irembopay';

	/**
	 * Own option, not part of the group above. Holds a HASH of the address:
	 * tools that copy a site rewrite every stored copy of the old address,
	 * which would silently open lock 2 on the copy.
	 */
	const ADDRESS_OPTION = 'tangnest_robotics_irembopay_live_site';

	const LIVE_MARK    = '_live_';
	const SANDBOX_API  = 'https://api.sandbox.irembopay.com';
	const WIDGET_LIVE  = 'https://dashboard.irembopay.com/assets/payment/inline.js';
	const WIDGET_TEST  = 'https://dashboard.sandbox.irembopay.com/assets/payment/inline.js';

	const DEFAULTS = [
		'enabled'                    => false,
		'secret_key'                 => '',
		'public_key'                 => 'pk_live_184c5a17d75c487d811d562ccf55c270',
		'payment_account_identifier' => 'TANGNEST_RWF',
		'default_product_code'       => '',
		'expiry_hours'               => 24,
		'webhook_secret'             => '',
		'test_mode'                  => false,
		'sandbox_address'            => self::SANDBOX_API,
		'sandbox_proxy_address'      => '',
		'sandbox_secret_key'         => '',
		'sandbox_public_key'         => '',
		'sandbox_payment_account'    => '',
		'sandbox_product_code'       => '',
		'signature_mode'             => 'observe',
	];

	public static function get(): array {
		$saved = get_option( self::OPTION, [] );

		return is_array( $saved ) ? wp_parse_args( $saved, self::DEFAULTS ) : self::DEFAULTS;
	}

	public static function save( array $data ): void {
		update_option( self::OPTION, wp_parse_args( $data, self::DEFAULTS ) );
	}

	// ------------------------------------------------------------------- mode

	/** Lock 1. WordPress says "production" when nothing is configured. */
	public static function is_production_site(): bool {
		return 'production' === wp_get_environment_type();
	}

	public static function is_test_mode(): bool {
		return ! self::is_production_site() || ! empty( self::get()['test_mode'] );
	}

	/** Lock 2. Never applies in test mode, where no live key is used anyway. */
	public static function is_live_paused(): bool {
		if ( self::is_test_mode() ) {
			return false;
		}

		$remembered = (string) get_option( self::ADDRESS_OPTION, '' );
		if ( '' === $remembered ) {
			return self::looks_like_a_copy();
		}

		return ! hash_equals( $remembered, self::address_hash() );
	}

	/** The site's own address without scheme or www., so http/https and www. changes do not pause payments. */
	private static function address(): string {
		$url = strtolower( rtrim( (string) get_option( 'home', '' ), '/' ) );

		return (string) preg_replace( '#^https?://(www\.)?#', '', $url );
	}

	private static function address_hash(): string {
		return hash( 'sha256', self::address() );
	}

	/** "staging-lms.example", "dev.example", "example.test": never remembered as the live site by itself. */
	private static function looks_like_a_copy(): bool {
		$host = explode( ':', explode( '/', self::address() )[0] )[0];

		return 1 === preg_match( '/(^|[.-])(staging|stage|dev|test|local|localhost)([.-]|$)/', $host );
	}

	/** Runs on init: a site upgraded for the first time remembers its own address, once. */
	public static function remember_address_once(): void {
		if ( ! self::is_production_site() || self::looks_like_a_copy() || '' !== (string) get_option( self::ADDRESS_OPTION, '' ) ) {
			return;
		}

		update_option( self::ADDRESS_OPTION, self::address_hash() );
	}

	/** The administrator's confirmation, from Settings only. */
	public static function confirm_address(): void {
		update_option( self::ADDRESS_OPTION, self::address_hash() );
	}

	/**
	 * Why payments can or cannot happen: ready, off, paused, no_key.
	 * For staff screens and the command line.
	 */
	public static function state(): string {
		if ( empty( self::get()['enabled'] ) ) {
			return 'off';
		}
		if ( self::is_live_paused() ) {
			return 'paused';
		}

		return '' === self::secret_key() ? 'no_key' : 'ready';
	}

	/** The plugin itself can talk to IremboPay (staff check, command line). */
	public static function is_ready(): bool {
		return 'ready' === self::state();
	}

	/**
	 * PARENTS may pay online. On the live site this is off while test mode is
	 * on: a sandbox payment there would open a real course for free.
	 */
	public static function is_enabled(): bool {
		return self::is_ready() && ! ( self::is_test_mode() && self::is_production_site() );
	}

	/** The words parents see on a staging site. Never shown on the live site, where they cannot pay in test mode. */
	public static function show_test_label(): bool {
		return self::is_test_mode() && ! self::is_production_site();
	}

	/** What test mode means on this site, for staff: in the red bar, and behind the pill in the top bar. */
	public static function test_mode_text(): string {
		return self::is_production_site()
			? __( 'Parents see no Pay button and cannot pay online. Switch test mode off to take real payments again.', 'tangnest-robotics' )
			: __( 'This is not the live site, so only the IremboPay sandbox is used. No real money can be taken here.', 'tangnest-robotics' );
	}

	/** Ready-made for emails and pages; '' when it does not apply. */
	public static function test_label_html(): string {
		if ( ! self::show_test_label() ) {
			return '';
		}

		return '<p style="margin:0 0 16px;padding:10px 14px;border-radius:6px;background:#b3261e;color:#ffffff;font-weight:bold;">'
			. esc_html__( 'TEST MODE: this is not a real invoice and no real money is taken.', 'tangnest-robotics' ) . '</p>';
	}

	// ----------------------------------------------------------- active values

	/** Lock 3, on reading: a live value that reached a sandbox field some other way is treated as empty. */
	private static function sandbox( string $field ): string {
		$value = trim( (string) self::get()[ $field ] );

		return self::is_live_value( $value ) ? '' : $value;
	}

	private static function active( string $live_field, string $sandbox_field ): string {
		if ( self::is_test_mode() ) {
			return self::sandbox( $sandbox_field );
		}

		return (string) self::get()[ $live_field ];
	}

	public static function secret_key(): string {
		return self::is_live_paused() ? '' : self::active( 'secret_key', 'sandbox_secret_key' );
	}

	public static function public_key(): string {
		return self::is_live_paused() ? '' : self::active( 'public_key', 'sandbox_public_key' );
	}

	public static function payment_account_identifier(): string {
		return self::active( 'payment_account_identifier', 'sandbox_payment_account' );
	}

	public static function default_product_code(): string {
		return self::active( 'default_product_code', 'sandbox_product_code' );
	}

	public static function widget_url(): string {
		return self::is_test_mode() ? self::WIDGET_TEST : self::WIDGET_LIVE;
	}

	/** Sandbox only. The proxy address wins when it is filled. */
	public static function sandbox_proxy_address(): string {
		return rtrim( self::sandbox( 'sandbox_proxy_address' ), '/' );
	}

	public static function sandbox_address(): string {
		$address = rtrim( self::sandbox( 'sandbox_address' ), '/' );

		return '' !== $address ? $address : self::SANDBOX_API;
	}

	public static function expiry_hours(): int {
		return max( 1, (int) self::get()['expiry_hours'] );
	}

	// ------------------------------------------------------- notice signatures

	public static function webhook_secret(): string {
		return self::get()['webhook_secret'];
	}

	/** Enforce counts only while a webhook secret is saved; otherwise every notice would be refused. */
	public static function enforces_signatures(): bool {
		return 'enforce' === self::get()['signature_mode'] && '' !== self::webhook_secret();
	}

	public static function webhook_url(): string {
		return rest_url( 'tangnest-robotics/v1/webhook' );
	}

	/** The WooCommerce IremboPay plugin's address, where notices arrive until the portal is changed. */
	public static function old_webhook_url(): string {
		return rest_url( 'irembopay/v1/webhook' );
	}

	// ----------------------------------------------------- checks for the forms

	public static function is_live_value( string $value ): bool {
		return false !== stripos( $value, self::LIVE_MARK );
	}

	/** IremboPay shows codes starting with PC- on the live account and PI- in its documentation. */
	public static function is_valid_product_code( string $code ): bool {
		return 1 === preg_match( '/^P[CI]-[A-Za-z0-9]+$/', $code );
	}

	/** https only, and never the live API or the live proxy. */
	public static function is_valid_sandbox_address( string $address ): bool {
		$host = strtolower( (string) parse_url( $address, PHP_URL_HOST ) );

		return 1 === preg_match( '#^https://[^\s]+$#i', $address )
			&& '' !== $host
			&& ! in_array( $host, [ 'api.irembopay.com', parse_url( TR_IremboPay_API::PROXY_URL, PHP_URL_HOST ) ], true );
	}

	/**
	 * For display only — a real key is never rendered back into a page, a
	 * log, or a form field. A live key on a site that never uses it is not
	 * even shown in part.
	 */
	public static function masked( string $field ): string {
		$key = (string) self::get()[ $field ];
		if ( '' === $key ) {
			return __( 'Not set', 'tangnest-robotics' );
		}
		if ( 0 !== strpos( $field, 'sandbox_' ) && ! self::is_production_site() ) {
			return __( 'Saved, but never used on this site', 'tangnest-robotics' );
		}

		return str_repeat( '•', 8 ) . substr( $key, -4 );
	}
}
