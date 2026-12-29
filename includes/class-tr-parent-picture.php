<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The parent's own picture in the app (v0.19.0): the portrait, one of the eight
 * bundled pictures, or the first letter of the name. Never an upload.
 *
 * Kept in one user meta. No table change.
 */
class TR_Parent_Picture {
	const META     = 'tr_parent_picture';
	const ACTION   = 'tr_parent_picture';
	const NONCE    = 'tr_parent_picture_nonce';
	const PORTRAIT = 'portrait';
	const LETTER   = 'letter';

	public function __construct() {
		add_action( 'template_redirect', [ __CLASS__, 'maybe_save' ], 7 );
	}

	/** @return string[] In the order of the picker. */
	public static function choices(): array {
		return array_merge( [ self::PORTRAIT ], array_map( 'strval', range( 1, TR_Child_Pictures::COUNT ) ), [ self::LETTER ] );
	}

	public static function chosen( int $user_id ): string {
		$saved = (string) get_user_meta( $user_id, self::META, true );

		return in_array( $saved, self::choices(), true ) ? $saved : self::PORTRAIT;
	}

	/** One picture, as HTML that is already escaped. $choice: another one than the chosen one, for the picker. */
	public static function html( WP_User $user, string $choice = '' ): string {
		$choice = '' !== $choice ? $choice : self::chosen( (int) $user->ID );
		$url    = self::PORTRAIT === $choice ? TR_Child_Pictures::image_url( 'parent-portrait', [ 'png', 'webp', 'jpg' ] ) : TR_Child_Pictures::url( (int) $choice );

		return '' !== $url
			? '<img class="tr-app__initial" src="' . esc_url( $url ) . '" alt="">'
			: '<span class="tr-app__initial" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( TR_App::parent_name( $user ), 0, 1 ) ) ) . '</span>';
	}

	/** The picker on My Profile. It changes only the signed-in person's own picture. */
	public static function maybe_save(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST[ self::ACTION ] ) || ! is_user_logged_in() ) {
			return;
		}
		check_admin_referer( self::ACTION, self::NONCE );

		$user = wp_get_current_user();
		if ( ! is_string( $_POST[ self::ACTION ] ) || ! in_array( $_POST[ self::ACTION ], self::choices(), true ) || TR_Online::is_child_user( $user ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ), '', [ 'response' => 403 ] );
		}
		update_user_meta( (int) $user->ID, self::META, $_POST[ self::ACTION ] );

		wp_safe_redirect( TR_App::url( 'profile' ) );
		exit;
	}
}
