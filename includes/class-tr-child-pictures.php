<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The picture of a child on the parent dashboard (v0.18.0): one of the bundled
 * pictures 1 to 8, chosen by the parent or by staff. Never an upload. A child for whom nobody
 * chose gets one of the eight by its number (v0.19.0).
 *
 * Kept in ONE option: student id => number, 0 for the first letter. No table
 * change. The files are assets/img/avatars/avatar-1 … avatar-8.
 */
class TR_Child_Pictures {
	const OPTION = 'tangnest_robotics_child_pictures';
	const COUNT  = 8;
	const ACTION = 'tr_child_picture';

	public function __construct() {
		add_action( 'template_redirect', [ __CLASS__, 'maybe_save' ], 7 );
	}

	/** First existing file "assets/img/<name>.<type>", as an address; '' when there is none. */
	public static function image_url( string $name, array $types ): string {
		foreach ( $types as $type ) {
			if ( is_file( TANGNEST_ROBOTICS_PLUGIN_DIR . "assets/img/{$name}.{$type}" ) ) {
				return TANGNEST_ROBOTICS_PLUGIN_URL . "assets/img/{$name}.{$type}?ver=" . TANGNEST_ROBOTICS_VERSION;
			}
		}

		return '';
	}

	public static function url( int $number ): string {
		return $number >= 1 && $number <= self::COUNT ? self::image_url( 'avatars/avatar-' . $number, [ 'png', 'webp', 'jpg', 'svg' ] ) : '';
	}

	/** The picture everybody sees: the chosen one, else the automatic one. 0: the first letter was chosen. */
	public static function chosen( int $student_id ): int {
		$number = ( (array) get_option( self::OPTION, [] ) )[ $student_id ] ?? null;

		return is_numeric( $number ) && $number >= 0 && $number <= self::COUNT ? (int) $number : self::automatic( $student_id );
	}

	/** Always the same one for a child. */
	public static function automatic( int $student_id ): int {
		return abs( $student_id ) % self::COUNT + 1;
	}

	public static function choose( int $student_id, int $number ): bool {
		if ( $student_id <= 0 || $number < 0 || $number > self::COUNT ) {
			return false;
		}
		$all                = (array) get_option( self::OPTION, [] );
		$all[ $student_id ] = $number;
		update_option( self::OPTION, $all, false );

		return true;
	}

	/** The parent's choice on the child's page. Only for a child of the signed-in parent. */
	public static function maybe_save(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST[ self::ACTION ] ) || ! is_scalar( $_POST[ self::ACTION ] ) || ! is_user_logged_in() ) {
			return;
		}
		$student_id = absint( $_POST[ self::ACTION ] );
		check_admin_referer( self::ACTION . $student_id, 'tr_child_picture_nonce' );

		$number = isset( $_POST['tr_picture'] ) && is_string( $_POST['tr_picture'] ) && ctype_digit( $_POST['tr_picture'] ) ? (int) $_POST['tr_picture'] : -1;
		if ( null === ( new TR_App_Data( get_current_user_id() ) )->child( $student_id ) || ! self::choose( $student_id, $number ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tangnest-robotics' ), '', [ 'response' => 403 ] );
		}

		wp_safe_redirect( TR_App::child_url( $student_id ) );
		exit;
	}

	/** Staff, on the family screen: child_pictures[student id] => number. Only children of that family. */
	public static function save_for_family( int $family_id, $posted ): void {
		if ( ! is_array( $posted ) ) {
			return;
		}
		foreach ( TR_Students::get_list( [ 'family_id' => $family_id, 'per_page' => 200 ] ) as $student ) {
			$number = $posted[ (int) $student->id ] ?? null;
			if ( is_string( $number ) && ctype_digit( $number ) && (int) $number !== self::chosen( (int) $student->id ) ) {
				self::choose( (int) $student->id, (int) $number );
			}
		}
	}
}
