<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Reads a child's progress from Tutor LMS (v0.16.0). Never writes.
 *
 * Only lessons count. Quizzes, and whatever Tutor Pro's add-ons put into a
 * course (assignments, Zoom, Google Meet), are left out. Everything returns
 * NULL when it cannot be known, so that no screen ever shows a made-up zero.
 *
 * Tutor's own get_completed_lesson_count_by_course() is not used: it also
 * counts lessons that are not published, which can give "6 of 5".
 */
class TR_Tutor_Progress {

	/** Is there a published course to look at? */
	public static function course_ready( int $course_id ): bool {
		return $course_id > 0 && TR_Online::tutor_available()
			&& tutor()->course_post_type === get_post_type( $course_id ) && 'publish' === get_post_status( $course_id );
	}

	/** The child has this course in Tutor right now. NULL: cannot be known. */
	public static function is_enrolled( int $course_id, int $child_id ): ?bool {
		if ( $child_id <= 0 || ! self::course_ready( $course_id ) ) {
			return null;
		}

		return (bool) tutor_utils()->is_enrolled( $course_id, $child_id );
	}

	/**
	 * The course's published lessons, in course order.
	 *
	 * @return array{done:int, total:int, lessons:array<int, array{title:string, done:bool, at:int}>}|null
	 */
	public static function lessons( int $course_id, int $child_id ): ?array {
		if ( $child_id <= 0 || ! self::course_ready( $course_id ) || ! is_callable( [ tutor_utils(), 'get_course_contents_by_id' ] ) || ! is_callable( [ tutor_utils(), 'is_completed_lesson' ] ) ) {
			return null;
		}

		$contents = tutor_utils()->get_course_contents_by_id( $course_id );
		$lessons  = [];
		foreach ( is_array( $contents ) ? $contents : [] as $content ) {
			if ( tutor()->lesson_post_type !== $content->post_type ) {
				continue;
			}
			$when = tutor_utils()->is_completed_lesson( (int) $content->ID, $child_id );
			$lessons[ (int) $content->ID ] = [
				'title' => trim( wp_strip_all_tags( (string) $content->post_title ) ),
				'done'  => (bool) $when,
				'at'    => is_numeric( $when ) && (int) $when > 1000000000 ? (int) $when : 0, // Tutor saves the time, in the site's own time. 0: not known.
			];
		}

		return empty( $lessons ) ? null : [ 'done' => count( array_filter( array_column( $lessons, 'done' ) ) ), 'total' => count( $lessons ), 'lessons' => $lessons ];
	}

	/**
	 * Done and total for many children of one course (v0.20.0). The same lessons
	 * and the same Tutor question as lessons(), but the course is read once and
	 * the children's marks are fetched together.
	 *
	 * @param int[] $children WordPress user ids.
	 * @return array<int, array{done:int, total:int}> By user id. Empty when it cannot be known.
	 */
	public static function counts( int $course_id, array $children ): array {
		$first = empty( $children ) ? null : self::lessons( $course_id, (int) reset( $children ) );
		if ( null === $first ) {
			return [];
		}

		$out = [];
		foreach ( array_chunk( $children, 200 ) as $some ) {
			update_meta_cache( 'user', $some );
			foreach ( $some as $child_id ) {
				$done = 0;
				foreach ( array_keys( $first['lessons'] ) as $lesson_id ) {
					$done += tutor_utils()->is_completed_lesson( $lesson_id, (int) $child_id ) ? 1 : 0;
				}
				$out[ (int) $child_id ] = [ 'done' => $done, 'total' => $first['total'] ];
			}
		}

		return $out;
	}
}
