<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * A readable copy of each child's password, for the child's own parent (v0.15.1).
 *
 * Children are 11 to 14 and lose their passwords, so the parent dashboard
 * always shows them. The copy is encrypted with the key in wp-config.php
 * (TR_CHILD_PASSWORD_KEY) and kept in the child's user meta. Without that key
 * nothing is stored and a new password is shown once, as before.
 *
 * Rules that matter:
 *   - only accounts this plugin made for a child ever get a copy;
 *   - the only place that reads a copy is the signed-in parent's dashboard
 *     (TR_Online_Cards). Never staff screens, logs or emails;
 *   - a copy that no longer opens the account is never shown.
 */
class TR_Child_Passwords {
	const KEY_CONSTANT = 'TR_CHILD_PASSWORD_KEY';
	const META         = '_tr_child_password';
	const KEY_BYTES    = 32;

	const SODIUM  = 's1:';
	const OPENSSL = 'o1:';

	public function __construct() {
		// Changed somewhere else: Tutor's profile page, a WordPress reset, the user screen.
		add_action( 'wp_set_password', [ __CLASS__, 'on_password_set' ], 10, 2 ); // WordPress 6.2+
		add_action( 'after_password_reset', [ __CLASS__, 'on_password_reset' ], 10, 2 );
		add_action( 'profile_update', [ __CLASS__, 'on_profile_update' ], 10, 2 );
		add_action( 'delete_user', [ __CLASS__, 'forget' ] );
	}

	// ----------------------------------------------------------------- the key

	/** @return string 'ready' | 'missing' | 'invalid' | 'no_encryption' */
	public static function state(): string {
		if ( ! defined( self::KEY_CONSTANT ) || '' === constant( self::KEY_CONSTANT ) ) {
			return 'missing';
		}
		if ( null === self::key() ) {
			return 'invalid';
		}

		return self::has_sodium() || self::has_openssl() ? 'ready' : 'no_encryption';
	}

	public static function is_ready(): bool {
		return 'ready' === self::state();
	}

	private static function key(): ?string {
		$value = defined( self::KEY_CONSTANT ) ? constant( self::KEY_CONSTANT ) : '';
		$key   = is_string( $value ) ? base64_decode( $value, true ) : false;

		return is_string( $key ) && self::KEY_BYTES === strlen( $key ) ? $key : null;
	}

	/** A secret made from the key and a text (HMAC-SHA256), for the children's sign-in links. NULL without a valid key. */
	public static function derive( string $text ): ?string {
		$key = self::key();

		return null === $key ? null : hash_hmac( 'sha256', $text, $key, true );
	}

	private static function has_sodium(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' );
	}

	private static function has_openssl(): bool {
		return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	// -------------------------------------------------------------- encryption

	/** The user id is sealed in with the password, so a copy cannot be moved to another account. '' on failure. */
	private static function encrypt( int $user_id, string $password ): string {
		$key = self::key();
		if ( null === $key ) {
			return '';
		}

		$text = $user_id . '|' . $password;
		if ( self::has_sodium() ) {
			$nonce = random_bytes( 24 );

			return self::SODIUM . base64_encode( $nonce . sodium_crypto_secretbox( $text, $nonce, $key ) );
		}
		if ( self::has_openssl() ) {
			$iv     = random_bytes( 12 );
			$tag    = '';
			$sealed = openssl_encrypt( $text, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );

			return false === $sealed ? '' : self::OPENSSL . base64_encode( $iv . $tag . $sealed );
		}

		return '';
	}

	private static function decrypt( int $user_id, string $stored ): ?string {
		$key = self::key();
		$raw = base64_decode( substr( $stored, 3 ), true );
		if ( null === $key || false === $raw ) {
			return null;
		}

		$text = false;
		if ( 0 === strpos( $stored, self::SODIUM ) && self::has_sodium() && strlen( $raw ) > 40 ) {
			$text = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), $key );
		} elseif ( 0 === strpos( $stored, self::OPENSSL ) && self::has_openssl() && strlen( $raw ) > 28 ) {
			$text = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		}

		$prefix = $user_id . '|';

		return is_string( $text ) && 0 === strpos( $text, $prefix ) ? substr( $text, strlen( $prefix ) ) : null;
	}

	// ---------------------------------------------------------------- the copy

	/** An account this plugin made for a child: both links are there, and it is nobody on the staff. */
	public static function is_plugin_child( int $user_id ): bool {
		return $user_id > 0
			&& (int) get_user_meta( $user_id, TR_Online::META_CHILD_FAMILY, true ) > 0
			&& (int) get_user_meta( $user_id, TR_Online::META_CHILD_STUDENT, true ) > 0
			&& ! user_can( $user_id, 'edit_posts' );
	}

	/** Call after the password has been set. When it cannot be kept, an older copy goes too: it would be wrong. */
	public static function store( int $user_id, string $password ): bool {
		if ( ! self::is_plugin_child( $user_id ) ) {
			return false;
		}

		$sealed = self::is_ready() ? self::encrypt( $user_id, $password ) : '';
		if ( '' === $sealed ) {
			self::forget( $user_id );

			return false;
		}
		update_user_meta( $user_id, self::META, $sealed );

		return true;
	}

	public static function forget( $user_id ): void {
		delete_user_meta( (int) $user_id, self::META );
	}

	/**
	 * For the parent's dashboard only; the caller has checked that the child is
	 * theirs. NULL when there is no copy, or none that opens the account.
	 */
	public static function readable( WP_User $child ): ?string {
		$stored = (string) get_user_meta( $child->ID, self::META, true );
		if ( '' === $stored || ! self::is_plugin_child( (int) $child->ID ) ) {
			return null;
		}

		$password = self::decrypt( (int) $child->ID, $stored );
		if ( null === $password ) {
			return null; // Another key, for example on a copy of the site. Kept: the right key may come back.
		}
		if ( ! wp_check_password( $password, $child->user_pass, $child->ID ) ) {
			self::forget( $child->ID );

			return null;
		}

		return $password;
	}

	// ------------------------------------------------- changed somewhere else

	public static function on_password_set( $password, $user_id ): void {
		self::store( (int) $user_id, (string) $password );
	}

	public static function on_password_reset( $user, $password ): void {
		if ( $user instanceof WP_User ) {
			self::store( (int) $user->ID, (string) $password );
		}
	}

	/** Older WordPress versions do not hand over a password changed on the user screen: then the copy goes. */
	public static function on_profile_update( $user_id, $old_user ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && isset( $old_user->user_pass ) && $user->user_pass !== $old_user->user_pass ) {
			self::readable( $user ); // forgets a copy that no longer fits.
		}
	}

	// ---------------------------------------------------------- Settings screen

	/** Robotics > Settings, while the key is not in order. The key is made in the browser and never sent to the site. */
	public static function render_settings_notice(): void {
		$state = self::state();
		if ( 'ready' === $state || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="notice notice-warning inline" id="tr-child-key">
			<?php if ( 'no_encryption' === $state ) : ?>
				<p><strong><?php esc_html_e( 'Children\'s passwords cannot be kept: this server has neither sodium nor OpenSSL (AES-256-GCM). Ask the hosting company to switch one on.', 'tangnest-robotics' ); ?></strong></p>
			<?php else : ?>
				<p>
					<strong><?php echo esc_html( 'invalid' === $state ? __( 'The key for children\'s passwords in wp-config.php is not valid.', 'tangnest-robotics' ) : __( 'Parents cannot see their children\'s passwords yet.', 'tangnest-robotics' ) ); ?></strong>
					<?php esc_html_e( 'Press the button, copy the line and paste it into wp-config.php, above the line that says "stop editing". Until then a new password is shown only once, and children have no sign-in link.', 'tangnest-robotics' ); ?>
				</p>
				<p><code id="tr-child-key-line" style="user-select:all;word-break:break-all;">define( '<?php echo esc_html( self::KEY_CONSTANT ); ?>', '<?php esc_html_e( 'PASTE-A-NEW-KEY-HERE', 'tangnest-robotics' ); ?>' );</code></p>
				<p><button type="button" class="button button-primary" id="tr-child-key-make"><?php esc_html_e( 'Make a new key and copy the line', 'tangnest-robotics' ); ?></button> <span id="tr-child-key-done" role="status"></span></p>
				<p class="description"><?php esc_html_e( 'The key is made in your browser and is not saved anywhere. Use a different key on staging and on the live site, and do not change it later: with another key the saved passwords cannot be read, and the children\'s sign-in links stop, and each parent has to press "Get a new password" once.', 'tangnest-robotics' ); ?></p>
				<script>
				(function () {
					var line = document.getElementById('tr-child-key-line'), done = document.getElementById('tr-child-key-done');
					document.getElementById('tr-child-key-make').addEventListener('click', function () {
						var bytes = new Uint8Array(<?php echo (int) self::KEY_BYTES; ?>), range = document.createRange();
						window.crypto.getRandomValues(bytes);
						line.textContent = "define( '<?php echo esc_js( self::KEY_CONSTANT ); ?>', '" + btoa(String.fromCharCode.apply(null, bytes)) + "' );";
						range.selectNodeContents(line);
						window.getSelection().removeAllRanges();
						window.getSelection().addRange(range);
						done.textContent = <?php echo wp_json_encode( __( 'The line is selected: copy it.', 'tangnest-robotics' ) ); ?>;
						if (navigator.clipboard) {
							navigator.clipboard.writeText(line.textContent).then(function () { done.textContent = <?php echo wp_json_encode( __( 'Copied', 'tangnest-robotics' ) ); ?>; }, function () {});
						}
					});
				})();
				</script>
			<?php endif; ?>
		</div>
		<?php
	}
}
