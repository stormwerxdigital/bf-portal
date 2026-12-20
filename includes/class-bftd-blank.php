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
 * every save a person makes: the editor, Publish on the sessions screen,
 * quick edit and bulk edit. Priority 40 is after the editor has saved the
 * fields (10), so what was just typed is what is judged.
 *
 * Quick edit and bulk edit never run the editor's save, so a session's own
 * checks (a tutor named, an appointment, who cancelled and why, not pending,
 * not a second draft for the day) are run here for them too (1.234.1).
 *
 * Only a person's save is judged: something being published, or a save from
 * the editor, quick edit or bulk edit. A save the portal makes by itself,
 * such as a title kept in step, never unpublishes a session a family can see.
 */
class BFTD_Blank {

	/** Records going live on this request, by id. */
	private static $going_live = array();

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'note_going_live' ), 5, 3 );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 40, 2 );
	}

	public static function note_going_live( $new_status, $old_status, $post ) {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post ) self::$going_live[ (int) $post->ID ] = true;
	}

	/** Is this a save a person made, rather than one the portal made by itself? */
	public static function by_a_person( $post_id ) {
		if ( isset( self::$going_live[ (int) $post_id ] ) ) return true;
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		return in_array( $action, array( 'editpost', 'inline-save' ), true ) || ! empty( $_REQUEST['bulk_edit'] );
	}

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) return;
		if ( ! $post || 'publish' !== $post->post_status || ! self::by_a_person( $post_id ) ) return;
		// The editor ran the session's own checks already; nothing else did.
		if ( BFTD_CPT::SESSION === $post->post_type && empty( $_POST['bftd_nonce'] ) && self::session_checks( $post_id, $post ) ) return;
		self::hold( $post_id, $post );
	}

	/**
	 * A session's own publish checks, as the editor and the sessions screen
	 * run them, for a save that went round both. True if one held it.
	 */
	public static function session_checks( $post_id, $post ) {
		remove_action( 'save_post', array( __CLASS__, 'on_save' ), 40 );
		BFTD_MetaBoxes::claim_session( $post_id );
		$held = BFTD_MetaBoxes::hold_duplicate_draft( $post_id, $post )
			|| BFTD_MetaBoxes::hold_unexplained( $post_id, $post )
			|| BFTD_MetaBoxes::hold_pending( $post_id, $post )
			|| BFTD_MetaBoxes::hold_unclaimed( $post_id, $post )
			|| ( class_exists( 'BFTD_Session_Appt' ) && BFTD_Session_Appt::hold_unlinked( $post_id, $post ) );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 40, 2 );
		return $held;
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
