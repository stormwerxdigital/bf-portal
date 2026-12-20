<?php
defined( 'ABSPATH' ) || exit;

/**
 * Nothing blank reaches a family (Karl, 1.234.0: "do not allow blank
 * diagnostics or sessions to be published").
 *
 * A diagnostic is blank while none of its six assessments has anything in
 * it: no result, no tick, no note and no wording written for this child
 * (BFTD_Fields::section_has_content, the test a family's report already uses).
 * A session is blank when it says it went ahead, attended or a late start,
 * and has no activities, notes, homework, texts read, matrices or work
 * samples. A missed, rescheduled or no-show session has nothing to write up,
 * so it is never blank.
 *
 * Held as a draft, the way the other publish checks hold a session, and on
 * every save: the editor, Publish on the sessions screen, quick edit, bulk
 * edit and anything else that publishes. Priority 40 is after the editor
 * has saved the fields (10), so what was just typed is what is judged.
 */
class BFTD_Blank {

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 40, 2 );
	}

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) return;
		self::hold( $post_id, $post );
	}

	/** Kept as a draft if blank, with the reason left for the edit screen. True if held. */
	public static function hold( $post_id, $post ) {
		if ( ! $post || 'publish' !== $post->post_status ) return false;
		if ( BFTD_CPT::SESSION === $post->post_type ) {
			if ( ! self::is_blank_session( $post_id ) ) return false;
			$what = 'session';
		} elseif ( BFTD_CPT::ASSESSMENT === $post->post_type ) {
			if ( ! self::is_blank_diagnostic( $post_id ) ) return false;
			$what = 'diagnostic';
		} else {
			return false;
		}

		// Unhooked around the write, because this runs on save_post and is
		// about to save a post.
		remove_action( 'save_post', array( __CLASS__, 'on_save' ), 40 );
		remove_action( 'save_post', array( 'BFTD_MetaBoxes', 'save' ), 10 );
		wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
		add_action( 'save_post', array( 'BFTD_MetaBoxes', 'save' ), 10, 2 );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 40, 2 );

		set_transient( 'bftd_held_' . get_current_user_id(), 'blank|' . $what, 60 );
		return true;
	}

	public static function is_blank_session( $session_id ) {
		$status = (string) BFTD_Fields::get( $session_id, 'session', 'status' );
		if ( ! in_array( $status, array( '', 'held', 'late' ), true ) ) return false;
		if ( BFTD_Activities::for_session( $session_id ) ) return false;
		foreach ( array( 'notes', 'homework', 'samples', 'texts', 'matrices' ) as $key ) {
			if ( self::said( BFTD_Fields::get( $session_id, 'session', $key ) ) ) return false;
		}
		return true;
	}

	/**
	 * Anything at all in a field or its rows. Plain text, not has_value(): a
	 * matrix is written "<sign>", which reads as a tag and so as nothing.
	 */
	private static function said( $v ) {
		if ( is_array( $v ) ) {
			foreach ( $v as $x ) if ( self::said( $x ) ) return true;
			return false;
		}
		if ( is_int( $v ) ) return $v > 0;
		$t = str_replace( array( '<p>', '</p>', '<br>', '<br />', '&nbsp;', "\xc2\xa0" ), ' ', (string) $v );
		return '' !== trim( $t );
	}

	public static function is_blank_diagnostic( $report_id ) {
		foreach ( array_keys( BFTD_Schema::sections_for_post_type( BFTD_CPT::ASSESSMENT ) ) as $sid ) {
			if ( 0 !== strpos( $sid, 'dxsec-' ) ) continue;
			if ( BFTD_Fields::section_has_content( $report_id, $sid ) ) return false;
		}
		return true;
	}
}
