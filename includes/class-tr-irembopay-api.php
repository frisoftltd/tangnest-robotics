<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thin client over the IremboPay REST API. LIVE calls are routed through a
 * Cloudflare Worker proxy — the Namecheap server firewall blocks direct
 * outbound calls to api.irembopay.com, so every request goes to the proxy
 * with the real endpoint path carried in X-Target-Path instead of in the
 * URL. SANDBOX calls (v0.14.3) go straight to the sandbox address, or, when
 * a sandbox proxy address is saved, to that proxy in the same way.
 *
 * Uses cURL directly rather than wp_remote_post(), and matches the sibling
 * woocommerce-irembopay plugin's IremboPay_API class field-for-field — that
 * class is proven against this exact proxy on this exact server. In
 * particular the response shape below is IremboPay's own decoded JSON
 * merged flat with 'http_code' — there is no wrapper key, and 'success' is
 * whatever IremboPay's payload says it is, never derived from the HTTP
 * status.
 */
class TR_IremboPay_API {
	const PROXY_URL = 'https://irembopay-proxy.info-tangnest.workers.dev';

	/** Seconds. A parent or a staff member is waiting for the page. */
	const TIMEOUT = 20;

	private string $secret_key;

	public function __construct( string $secret_key ) {
		$this->secret_key = trim( $secret_key );
	}

	/**
	 * @param array $invoice_data Full IremboPay create-invoice payload.
	 * @return array IremboPay's decoded response merged with 'http_code'.
	 */
	public function create_invoice( array $invoice_data ): array {
		return $this->request( 'POST', '/payments/invoices', $invoice_data );
	}

	/**
	 * Read-only (v0.14.3). Documented statuses: NEW and PAID. 405 means the
	 * proxy itself does not allow GET.
	 */
	public function get_invoice( string $invoice_number ): array {
		return $this->request( 'GET', '/payments/invoices/' . rawurlencode( $invoice_number ) );
	}

	/** @return array{0:string, 1:string[]} The URL to call and the routing headers, for the current mode. */
	private static function target( string $endpoint ): array {
		if ( ! TR_IremboPay_Settings::is_test_mode() ) {
			return [ self::PROXY_URL, [ 'X-Target-Path: ' . $endpoint ] ];
		}

		$proxy = TR_IremboPay_Settings::sandbox_proxy_address();
		if ( '' !== $proxy ) {
			return [ $proxy, [ 'X-Target-Path: ' . $endpoint ] ];
		}

		return [ TR_IremboPay_Settings::sandbox_address() . $endpoint, [] ];
	}

	private function request( string $method, string $endpoint, ?array $body = null ): array {
		[ $url, $routing ] = self::target( $endpoint );

		$headers = array_merge( [
			'irembopay-secretkey: ' . $this->secret_key,
			'Content-Type: application/json',
			'X-API-Version: 2',
		], $routing );

		// Never log $this->secret_key or the raw $headers array (it
		// contains the secret key) — only the endpoint and body, which
		// carries customer/payment details but never the credential itself.
		TR_Logger::debug( 'IremboPay API request', [
			'method'    => $method,
			'endpoint'  => $endpoint,
			'test_mode' => TR_IremboPay_Settings::is_test_mode(),
			'body'      => $body,
		] );

		$options = [
			CURLOPT_URL            => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING       => '',
			CURLOPT_MAXREDIRS      => 10,
			CURLOPT_TIMEOUT        => static::TIMEOUT,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_HTTPHEADER     => $headers,
		];
		if ( null !== $body ) {
			$options[ CURLOPT_POSTFIELDS ] = wp_json_encode( $body );
		}

		$curl = curl_init();
		curl_setopt_array( $curl, $options );

		$response   = curl_exec( $curl );
		$http_code  = curl_getinfo( $curl, CURLINFO_HTTP_CODE );
		$curl_error = curl_error( $curl );
		curl_close( $curl );

		if ( $curl_error ) {
			TR_Logger::error( 'IremboPay API cURL error', [
				'endpoint' => $endpoint,
				'error'    => $curl_error,
			] );
			return [ 'success' => false, 'message' => $curl_error, 'http_code' => 0 ];
		}

		$decoded = json_decode( $response, true );

		TR_Logger::debug( 'IremboPay API response', [
			'endpoint'  => $endpoint,
			'http_code' => $http_code,
			'response'  => $decoded,
		] );

		return is_array( $decoded )
			? array_merge( $decoded, [ 'http_code' => $http_code ] )
			: [ 'success' => false, 'message' => 'Unexpected response', 'http_code' => $http_code ];
	}
}
