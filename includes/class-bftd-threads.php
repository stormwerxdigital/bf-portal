<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Conversations.
 *
 * One thread per section of a report, plus free-standing threads on a student.
 * Stored as WordPress comments with our own comment_type, so moderation,
 * ordering and pagination all come free, and so the record of what was said
 * survives independently of the report meta it hangs beside.
 *
 * A thread's root comment carries the section id in comment meta; replies are
 * children of it. The same registry the front end renders from decides which
 * sections may carry a thread, so a thread can never point at a section that
 * does not exist.
 *
 * Everything a family or a tutor writes is stored filtered and rendered
 * filtered — wp_kses_post on the way in and again on the way out — because a
 * stored value is not automatically safe just because it was clean when it
 * was written.
 */
class BFTD_Threads {

	const TYPE        = 'bftd_thread';
	const SECTION_KEY = 'bftd_section';
	const STUDENT_KEY = 'bftd_student';
	const ATTACH_KEY  = 'bftd_attachments';
	const READ_KEY    = '_bftd_thread_read'; // usermeta: thread_id => timestamp

	public static function init() {
		// Our comments are internal, never part of a public comment feed or count.
		add_filter( 'comments_clauses', array( __CLASS__, 'hide_from_public_queries' ), 10, 2 );
		add_filter( 'the_comments', array( __CLASS__, 'strip_from_admin_list' ), 10, 2 );
		add_filter( 'wp_count_comments', array( __CLASS__, 'fix_counts' ), 10, 2 );
		// Comment feeds (/comments/feed/, ?feed=comments-rss2, per-post feeds) run their own SQL and ignore
		// comments_clauses, so family and staff messages on published records were readable by anyone (1.226.8).
		add_filter( 'comment_feed_where', array( __CLASS__, 'hide_from_feeds' ) );

		// The per-request memos below must not outlive a change to a message.
		// A request can post or withdraw a message and then draw a count, so
		// any insert, edit, status change or delete of one of ours drops them.
		add_action( 'wp_insert_comment', array( __CLASS__, 'forget_comment' ) );
		add_action( 'edit_comment', array( __CLASS__, 'forget_comment' ) );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'forget_comment' ) );
		add_action( 'delete_comment', array( __CLASS__, 'forget_comment' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Per-request memos                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * The menu badge, the Today screen and the Dashboard widget all ask the
	 * same question in one page view, and each used to walk every student and
	 * every thread again. These hold the answers for the rest of the request
	 * only. Nothing is kept between requests, so there is nothing to go stale
	 * beyond the page being drawn.
	 */
	private static $threads_memo = array(); // student_id => root threads, newest first
	private static $last_memo    = array(); // thread_id => last approved message, or null
	private static $staff_memo   = array(); // student_id => threads waiting on staff
	private static $generation   = 0;

	/** Drop every memo. Callers that keep their own totals compare generation(). */
	public static function forget() {
		self::$threads_memo = array();
		self::$last_memo    = array();
		self::$staff_memo   = array();
		self::$generation++;
	}

	/** Bumped whenever the memos are dropped, so a caller's own total can tell it is stale. */
	public static function generation() {
		return self::$generation;
	}

	/**
	 * Hook target for comment changes. Only our own type matters, but when
	 * the comment cannot be looked up it is safer to forget than to guess.
	 */
	public static function forget_comment( $comment = null ) {
		$c = is_object( $comment ) ? $comment : ( $comment ? get_comment( $comment ) : null );
		if ( $c && isset( $c->comment_type ) && self::TYPE !== $c->comment_type ) return;
		self::forget();
	}

	/** Comment feeds never carry portal messages or comments on any of the portal's own record types. */
	public static function hide_from_feeds( $where ) {
		global $wpdb;
		$where .= $wpdb->prepare( " AND {$wpdb->comments}.comment_type <> %s", self::TYPE );
		$where .= $wpdb->prepare( " AND {$wpdb->comments}.comment_post_ID NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type LIKE %s )", $wpdb->esc_like( 'bftd_' ) . '%' );
		return $where;
	}

	/* ------------------------------------------------------------------ */
	/* Access                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Can this user read and post in conversations about this record?
	 * Staff: yes, on anything they can view. Family: only when their account
	 * is linked to that student.
	 */
	public static function can_access( $post_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id || ! $post_id ) return false;

		$student_id = BFTD_CPT::student_id( $post_id );
		if ( ! $student_id ) return false;

		if ( BFTD_Roles::is_staff( $user_id ) ) {
			return BFTD_Access::can_staff_view( $student_id, $user_id );
		}
		return in_array( (int) $user_id, BFTD_CPT::client_ids( $student_id ), true );
	}

	/* ------------------------------------------------------------------ */
	/* Reading                                                             */
	/* ------------------------------------------------------------------ */

	/** The root comment of the thread on one section of one record, if any. */
	public static function find_thread( $post_id, $section_id ) {
		$found = get_comments( array(
			'post_id'    => $post_id,
			'type'       => self::TYPE,
			'parent'     => 0,
			'status'     => 'approve',
			'number'     => 1,
			'meta_query' => array( array( 'key' => self::SECTION_KEY, 'value' => $section_id ) ),
		) );
		return $found ? $found[0] : null;
	}

	public static function get_thread( $thread_id ) {
		$root = get_comment( $thread_id );
		if ( ! $root || self::TYPE !== $root->comment_type ) return null;
		return $root;
	}

	/** Root plus replies, oldest first — the shape the front end renders. */
	public static function messages( $thread_id ) {
		$root = self::get_thread( $thread_id );
		if ( ! $root ) return array();
		$replies = get_comments( array(
			'parent'  => $thread_id,
			'type'    => self::TYPE,
			'status'  => 'approve',
			'orderby' => 'comment_date_gmt',
			'order'   => 'ASC',
		) );
		return array_merge( array( $root ), $replies );
	}

	/** Every thread on a student, across all of their records. */
	public static function threads_for_student( $student_id, $args = array() ) {
		$post_ids = self::record_ids( $student_id );
		if ( ! $post_ids ) return array();

		return get_comments( wp_parse_args( $args, array(
			'post__in' => $post_ids,
			'type'     => self::TYPE,
			'parent'   => 0,
			'status'   => 'approve',
			'orderby'  => 'comment_date_gmt',
			'order'    => 'DESC',
		) ) );
	}

	/** The student record plus every report, lesson and resource under it. */
	public static function record_ids( $student_id ) {
		$ids = array( (int) $student_id );
		$children = get_posts( array(
			'post_type'      => array( BFTD_CPT::ASSESSMENT, BFTD_CPT::PROGRESS, BFTD_CPT::SESSION ),
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => BFTD_CPT::STUDENT_KEY, 'value' => (int) $student_id ) ),
		) );
		return array_values( array_unique( array_merge( $ids, array_map( 'absint', $children ) ) ) );
	}

	/**
	 * Every thread on each of several students, in three queries however
	 * many students there are: one for all their records, one for those
	 * records' student pointers, one for the threads. Returns
	 * student_id => threads, newest first, exactly as threads_for_student()
	 * with its default arguments would return them one student at a time.
	 */
	public static function threads_for_students( array $student_ids ) {
		$student_ids = array_values( array_unique( array_filter( array_map( 'absint', $student_ids ) ) ) );
		$out     = array();
		$missing = array();
		foreach ( $student_ids as $sid ) {
			if ( isset( self::$threads_memo[ $sid ] ) ) {
				$out[ $sid ] = self::$threads_memo[ $sid ];
			} else {
				$missing[] = $sid;
			}
		}
		if ( ! $missing ) return $out;

		// Which student each record belongs to. The student record itself
		// counts, as it does in record_ids(), because free-standing threads
		// hang off it.
		$owners = array(); // post_id => array( student_id => student_id )
		$want   = array(); // student id as the meta value is stored => student_id
		foreach ( $missing as $sid ) {
			$owners[ $sid ][ $sid ] = $sid;
			$want[ (string) $sid ]  = $sid;
		}
		$children = get_posts( array(
			'post_type'      => array( BFTD_CPT::ASSESSMENT, BFTD_CPT::PROGRESS, BFTD_CPT::SESSION ),
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => BFTD_CPT::STUDENT_KEY, 'value' => $missing, 'compare' => 'IN' ) ),
		) );
		$children = array_values( array_unique( array_map( 'absint', (array) $children ) ) );
		if ( $children && function_exists( 'update_meta_cache' ) ) update_meta_cache( 'post', $children );
		foreach ( $children as $pid ) {
			// Every stored value, not just the first, because the old
			// per-student query matched a record on any of them.
			foreach ( (array) get_post_meta( $pid, BFTD_CPT::STUDENT_KEY, false ) as $v ) {
				$v = trim( (string) $v );
				if ( isset( $want[ $v ] ) ) $owners[ $pid ][ $want[ $v ] ] = $want[ $v ];
			}
		}

		$found = array();
		foreach ( $missing as $sid ) $found[ $sid ] = array();
		$roots = get_comments( array(
			'post__in' => array_keys( $owners ),
			'type'     => self::TYPE,
			'parent'   => 0,
			'status'   => 'approve',
			'orderby'  => 'comment_date_gmt',
			'order'    => 'DESC',
		) );
		// The query is ordered newest first across everyone, so each
		// student's slice keeps that order.
		foreach ( (array) $roots as $t ) {
			$pid = (int) $t->comment_post_ID;
			if ( empty( $owners[ $pid ] ) ) continue;
			foreach ( $owners[ $pid ] as $sid ) $found[ $sid ][] = $t;
		}
		foreach ( $found as $sid => $list ) {
			self::$threads_memo[ $sid ] = $list;
			$out[ $sid ]                = $list;
		}
		return $out;
	}

	public static function last_message( $thread_id ) {
		$thread_id = (int) $thread_id;
		if ( array_key_exists( $thread_id, self::$last_memo ) ) return self::$last_memo[ $thread_id ];
		$msgs = self::messages( $thread_id );
		$last = $msgs ? end( $msgs ) : null;
		self::$last_memo[ $thread_id ] = $last;
		return $last;
	}

	/**
	 * The last message of each of several threads, from one query for all
	 * their replies. Same answer as last_message(): the newest approved
	 * reply in the order messages() draws them, or the root when nobody has
	 * replied, or null when the root is gone or is not one of ours.
	 */
	public static function last_messages( array $thread_ids ) {
		$thread_ids = array_values( array_unique( array_filter( array_map( 'absint', $thread_ids ) ) ) );
		$out     = array();
		$missing = array();
		foreach ( $thread_ids as $tid ) {
			if ( array_key_exists( $tid, self::$last_memo ) ) {
				$out[ $tid ] = self::$last_memo[ $tid ];
			} else {
				$missing[] = $tid;
			}
		}
		if ( ! $missing ) return $out;

		$replies = get_comments( array(
			'parent__in' => $missing,
			'type'       => self::TYPE,
			'status'     => 'approve',
			'orderby'    => 'comment_date_gmt',
			'order'      => 'ASC',
		) );
		// Oldest first, so the last one seen for a parent is its newest.
		$latest = array();
		foreach ( (array) $replies as $r ) $latest[ (int) $r->comment_parent ] = $r;

		foreach ( $missing as $tid ) {
			$root = self::get_thread( $tid );
			$last = $root ? ( isset( $latest[ $tid ] ) ? $latest[ $tid ] : $root ) : null;
			self::$last_memo[ $tid ] = $last;
			$out[ $tid ]             = $last;
		}
		return $out;
	}

	public static function reply_count( $thread_id ) {
		return count( self::messages( $thread_id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Unread                                                              */
	/* ------------------------------------------------------------------ */

	public static function mark_read( $thread_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) return;
		$map = get_user_meta( $user_id, self::READ_KEY, true );
		$map = is_array( $map ) ? $map : array();
		$map[ (int) $thread_id ] = time();
		update_user_meta( $user_id, self::READ_KEY, $map );
		// The staff counts do not read this map, but a request that marks a
		// thread read and then draws counts should never see an older answer.
		self::forget();
	}

	public static function is_unread( $thread_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) return false;

		$last = self::last_message( $thread_id );
		if ( ! $last ) return false;
		// Your own message is never unread to you. A "something happened"
		// signal built only on unread shows nothing to the person who just
		// acted, which reads as broken.
		if ( (int) $last->user_id === $user_id ) return false;

		$map  = get_user_meta( $user_id, self::READ_KEY, true );
		$seen = ( is_array( $map ) && isset( $map[ (int) $thread_id ] ) ) ? (int) $map[ (int) $thread_id ] : 0;
		return strtotime( $last->comment_date_gmt . ' UTC' ) > $seen;
	}

	/**
	 * The same test as is_unread() on every thread of one student, with one
	 * query for all their last messages and one read of the user's map, in
	 * place of a replies query per thread. This runs on every portal page.
	 */
	public static function unread_count_for_user( $student_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) return 0;

		$by      = self::threads_for_students( array( $student_id ) );
		$threads = isset( $by[ (int) $student_id ] ) ? $by[ (int) $student_id ] : array();
		if ( ! $threads ) return 0;

		$ids   = array_map( function ( $t ) { return (int) $t->comment_ID; }, $threads );
		$lasts = self::last_messages( $ids );
		$map   = get_user_meta( $user_id, self::READ_KEY, true );
		$map   = is_array( $map ) ? $map : array();

		$n = 0;
		foreach ( $ids as $tid ) {
			$last = isset( $lasts[ $tid ] ) ? $lasts[ $tid ] : null;
			if ( ! $last ) continue;
			// Your own message is never unread to you, as in is_unread().
			if ( (int) $last->user_id === $user_id ) continue;
			$seen = isset( $map[ $tid ] ) ? (int) $map[ $tid ] : 0;
			if ( strtotime( $last->comment_date_gmt . ' UTC' ) > $seen ) $n++;
		}
		return $n;
	}

	/** Threads on a student whose most recent message came from the family. */
	public static function staff_unread_count( $student_id ) {
		$counts = self::staff_unread_counts( array( $student_id ) );
		return isset( $counts[ (int) $student_id ] ) ? $counts[ (int) $student_id ] : 0;
	}

	/**
	 * staff_unread_count() for many students at once: student_id => count.
	 * A thread is waiting when its last approved message has a user id and
	 * that user is not staff. Every author is loaded in one go before the
	 * staff checks, because each check otherwise loads one user.
	 */
	public static function staff_unread_counts( array $student_ids ) {
		$student_ids = array_values( array_unique( array_filter( array_map( 'absint', $student_ids ) ) ) );
		$out     = array();
		$missing = array();
		foreach ( $student_ids as $sid ) {
			if ( isset( self::$staff_memo[ $sid ] ) ) {
				$out[ $sid ] = self::$staff_memo[ $sid ];
			} else {
				$missing[] = $sid;
			}
		}
		if ( ! $missing ) return $out;

		$by  = self::threads_for_students( $missing );
		$ids = array();
		foreach ( $by as $list ) {
			foreach ( $list as $t ) $ids[] = (int) $t->comment_ID;
		}
		$lasts = $ids ? self::last_messages( $ids ) : array();

		$authors = array();
		foreach ( $lasts as $last ) {
			if ( $last && $last->user_id ) $authors[ (int) $last->user_id ] = (int) $last->user_id;
		}
		if ( $authors && function_exists( 'cache_users' ) ) cache_users( array_values( $authors ) );
		$staff = array();
		foreach ( $authors as $uid ) $staff[ $uid ] = BFTD_Roles::is_staff( $uid );

		foreach ( $missing as $sid ) {
			$n = 0;
			foreach ( isset( $by[ $sid ] ) ? $by[ $sid ] : array() as $t ) {
				$last = isset( $lasts[ (int) $t->comment_ID ] ) ? $lasts[ (int) $t->comment_ID ] : null;
				if ( ! $last || ! $last->user_id ) continue;
				if ( ! $staff[ (int) $last->user_id ] ) $n++;
			}
			self::$staff_memo[ $sid ] = $n;
			$out[ $sid ]              = $n;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Writing                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Post a message. Creates the thread if this is the first message on that
	 * section. Returns the comment ID, or a WP_Error.
	 */
	public static function post_message( $post_id, $section_id, $content, $attachments = array(), $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! self::can_access( $post_id, $user_id ) ) {
			return new WP_Error( 'bftd_forbidden', 'You do not have access to this conversation.' );
		}

		$content = self::clean( $content );
		if ( '' === trim( wp_strip_all_tags( $content ) ) && ! $attachments ) {
			return new WP_Error( 'bftd_empty', 'Write something, or attach a file.' );
		}

		// A ceiling per person (1.226.7): every message notifies somebody, and
		// nothing stopped a script posting thousands. Thirty in ten minutes,
		// ten thousand characters each; filterable.
		if ( strlen( $content ) > (int) apply_filters( 'bftd_message_max_chars', 10000 ) ) {
			return new WP_Error( 'bftd_too_long', 'That message is too long. Split it into two.' );
		}
		$rl = 'bftd_msg_rl_' . (int) $user_id;
		$n  = (int) get_transient( $rl );
		if ( $n >= (int) apply_filters( 'bftd_messages_per_10_minutes', 30, $user_id ) ) {
			return new WP_Error( 'bftd_slow_down', 'That is a lot of messages at once. Wait a few minutes and try again.' );
		}
		set_transient( $rl, $n + 1, 10 * MINUTE_IN_SECONDS );

		$section_id = sanitize_key( str_replace( '_', '-', $section_id ) );
		if ( ! self::valid_section( $section_id, $post_id ) ) {
			return new WP_Error( 'bftd_bad_section', 'That section does not exist.' );
		}

		$user       = get_userdata( $user_id );
		$student_id = BFTD_CPT::student_id( $post_id );
		$root       = $section_id ? self::find_thread( $post_id, $section_id ) : null;
		$is_new     = ! $root;

		$comment_id = wp_insert_comment( array(
			'comment_post_ID'      => (int) $post_id,
			'comment_parent'       => $root ? (int) $root->comment_ID : 0,
			'comment_content'      => $content,
			'comment_type'         => self::TYPE,
			'comment_approved'     => 1,
			'user_id'              => $user_id,
			'comment_author'       => $user ? $user->display_name : '',
			'comment_author_email' => $user ? $user->user_email : '',
		) );

		if ( ! $comment_id ) return new WP_Error( 'bftd_insert_failed', 'That did not save. Try again.' );
		// The hooks in init() do this too; said here as well so a count drawn
		// later in this request never misses the message just posted.
		self::forget();

		if ( $is_new ) {
			add_comment_meta( $comment_id, self::SECTION_KEY, $section_id );
			add_comment_meta( $comment_id, self::STUDENT_KEY, $student_id );
		}

		$ids = array();
		if ( $attachments ) {
			$ids = BFTD_Attachments::attach_to_comment( $comment_id, $attachments );
		}

		$thread_id = $root ? (int) $root->comment_ID : (int) $comment_id;
		self::mark_read( $thread_id, $user_id );

		BFTD_Audit::log( $is_new ? 'thread_started' : 'message_posted', array(
			'post_id'    => $post_id,
			'student_id' => $student_id,
			'section_id' => $section_id,
			// Which message, not what it said (1.226.7): the log is kept far
			// longer than a conversation needs to be, and is read by people
			// who were not in it.
			'summary'    => ( $user ? $user->display_name : 'Someone' ) . ' posted message #' . (int) $comment_id . ' under ' . BFTD_Schema::label( $section_id ) . '.',
		) );

		if ( $ids ) {
			BFTD_Audit::log( 'attachment_added', array(
				'post_id'    => $post_id,
				'student_id' => $student_id,
				'section_id' => $section_id,
				'summary'    => count( $ids ) . ' file(s) attached.',
			) );
		}

		self::notify( $thread_id, $comment_id, $post_id, $section_id, $user_id, $content );

		return $comment_id;
	}

	/**
	 * Tell the other side. A family posting always reaches their tutor,
	 * because a question sitting unanswered is the one failure this system
	 * cannot have. A tutor's reply reaches only the caregivers who wrote in
	 * that conversation (Karl, 1.186), not every caregiver on the student:
	 * those now include school and agency contacts from GoHighLevel, who
	 * did not ask. Everyone else hears through the review bar, when
	 * somebody sends it.
	 */
	private static function notify( $thread_id, $comment_id, $post_id, $section_id, $user_id, $content ) {
		$student_id = BFTD_CPT::student_id( $post_id );
		if ( ! $student_id ) return;

		$author  = get_userdata( $user_id );
		$excerpt = wp_trim_words( wp_strip_all_tags( $content ), 40 );
		$label   = self::label_for( $section_id, $post_id );
		$student = get_the_title( $student_id );

		$base = array(
			'student_name'  => $student,
			'section_label' => $label,
			'message_excerpt' => $excerpt,
			'dashboard_url' => BFTD_Dashboard::url( $student_id, $section_id ),
			'from_name'     => $author ? $author->display_name : 'Someone',
		);

		if ( BFTD_Roles::is_staff( $user_id ) ) {
			// A reply written on a draft report tells a caregiver about a
			// page they cannot open. The note stays flagged and the offer to
			// send it appears once the record is published.
			if ( ! BFTD_Change_Notify::is_published( $post_id ) ) {
				BFTD_Change_Notify::queue_message( $post_id, $excerpt );
				return;
			}
			foreach ( self::posters( $thread_id, $student_id ) as $uid ) {
				$u = get_userdata( $uid );
				if ( ! $u ) continue;
				BFTD_Notices::add( $uid, 'message', $student_id, $post_id, $section_id,
					'A reply about ' . $label, $excerpt );
				BFTD_Emails::send( 'client_new_message', $u->user_email, array_merge( $base, array(
					'first_name' => $u->first_name ? $u->first_name : $u->display_name,
					'tutor_name' => $author ? $author->display_name : '',
				) ), array( 'post_id' => $post_id, 'student_id' => $student_id, 'already_read' => false ) );
			}
			BFTD_Change_Notify::queue_message( $post_id, $excerpt );
			return;
		}

		$told = array();

		foreach ( BFTD_Access::notify_staff_ids( $student_id ) as $uid ) {
			$u = get_userdata( $uid );
			if ( ! $u ) continue;
			BFTD_Notices::add( $uid, 'message', $student_id, $post_id, $section_id,
				$base['from_name'] . ' wrote about ' . $label, $excerpt );
			BFTD_Emails::send( 'staff_new_message', $u->user_email, array_merge( $base, array(
				'first_name' => $u->first_name ? $u->first_name : $u->display_name,
				'tutor_name' => $u->display_name,
			) ), array( 'post_id' => $post_id, 'student_id' => $student_id ) );
			$told[] = strtolower( $u->user_email );
		}

		// The shared inbox and the named recipient, if either is set and has
		// not already had it as an assigned tutor.
		$routing = BFTD_Settings::routing();
		if ( ! empty( $routing['copy_on_new'] ) ) {
			foreach ( BFTD_Settings::copy_addresses() as $email ) {
				if ( in_array( strtolower( $email ), $told, true ) ) continue;
				BFTD_Emails::send( 'staff_new_message', $email, array_merge( $base, array(
					'first_name' => 'there',
					'tutor_name' => '',
				) ), array( 'post_id' => $post_id, 'student_id' => $student_id ) );
				$told[] = strtolower( $email );
			}
		}
	}

	/**
	 * The caregivers who wrote in this conversation and can still see the
	 * student: the people a tutor's reply is for (1.186).
	 */
	public static function posters( $thread_id, $student_id ) {
		$clients = array_map( 'intval', BFTD_CPT::client_ids( $student_id ) );
		$out     = array();
		foreach ( self::messages( $thread_id ) as $m ) {
			$uid = (int) $m->user_id;
			if ( ! $uid || isset( $out[ $uid ] ) || BFTD_Roles::is_staff( $uid ) ) continue;
			if ( in_array( $uid, $clients, true ) ) $out[ $uid ] = $uid;
		}
		return array_values( $out );
	}

	public static function edit_message( $comment_id, $content, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$c = get_comment( $comment_id );
		if ( ! $c || self::TYPE !== $c->comment_type ) return new WP_Error( 'bftd_missing', 'That message is gone.' );
		// Only somebody still in the conversation (1.226.7): staff status alone
		// let any tutor edit a message on a student they cannot open.
		if ( ! self::can_access( $c->comment_post_ID, $user_id )
			|| ( (int) $c->user_id !== $user_id && ! BFTD_Roles::is_staff( $user_id ) ) ) {
			return new WP_Error( 'bftd_forbidden', 'You can only edit your own messages.' );
		}

		$after  = self::clean( $content );
		wp_update_comment( array( 'comment_ID' => (int) $comment_id, 'comment_content' => $after ) );

		// Which message, not its words before and after (1.226.7).
		BFTD_Audit::log( 'message_edited', array(
			'post_id'    => $c->comment_post_ID,
			'section_id' => self::section_of( $comment_id ),
			'summary'    => 'Message #' . (int) $comment_id . ' was edited.',
		) );
		return true;
	}

	/**
	 * Messages are unpublished rather than removed. A conversation with a
	 * family is a record; a tutor changing their mind about a sentence should
	 * not erase that it was said.
	 */
	public static function delete_message( $comment_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$c = get_comment( $comment_id );
		if ( ! $c || self::TYPE !== $c->comment_type ) return new WP_Error( 'bftd_missing', 'That message is gone.' );
		if ( ! self::can_access( $c->comment_post_ID, $user_id )   // (1.226.7), as edit_message
			|| ( (int) $c->user_id !== $user_id && ! BFTD_Roles::is_staff( $user_id ) ) ) {
			return new WP_Error( 'bftd_forbidden', 'You can only remove your own messages.' );
		}

		wp_set_comment_status( $comment_id, 'hold' );
		BFTD_Audit::log( 'message_deleted', array(
			'post_id'    => $c->comment_post_ID,
			'section_id' => self::section_of( $comment_id ),
			'summary'    => 'Message #' . (int) $comment_id . ' was withdrawn.',   // (1.226.7)
		) );
		return true;
	}

	/**
	 * A thread hangs off a schema section, one lesson, or one item. Anything
	 * else is refused, so a thread can never point at something that is not
	 * rendered anywhere and quietly become invisible.
	 */
	/**
	 * What a message may hold (1.226.7): the post tags, less pictures. A
	 * family's or a tutor's message is words and links; an image tag in one
	 * loaded from wherever it pointed whenever somebody opened the inbox,
	 * which tells that place who read it and when. Files go as attachments.
	 */
	private static function allowed_tags() {
		$tags = wp_kses_allowed_html( 'post' );
		unset( $tags['img'], $tags['picture'], $tags['source'], $tags['video'], $tags['audio'], $tags['iframe'] );
		return $tags;
	}

	public static function clean( $content ) {
		return wp_kses( (string) $content, self::allowed_tags() );
	}

	/** A message as the page draws it, stored before 1.226.7 or not. */
	public static function message_html( $content ) {
		return wp_kses( wpautop( (string) $content ), self::allowed_tags() );
	}

	public static function valid_section( $section_id, $post_id = 0 ) {
		if ( '' === $section_id ) return true; // a free-standing thread on the student
		if ( BFTD_Schema::section( $section_id ) ) return true;
		// A lesson or an item of this student's (1.226.7). Any number was
		// taken, so a thread could name another family's lesson and carry
		// its label and date into this family's inbox.
		$student = $post_id ? (int) BFTD_CPT::student_id( $post_id ) : 0;
		if ( 0 === strpos( $section_id, 'session-' ) ) {
			$sid = (int) substr( $section_id, 8 );
			if ( ! $post_id ) return $sid > 0;
			return $sid > 0 && BFTD_CPT::SESSION === get_post_type( $sid ) && $student && (int) BFTD_CPT::student_id( $sid ) === $student;
		}
		if ( 0 === strpos( $section_id, 'item-' ) ) {
			$id = substr( $section_id, 5 );
			if ( ! $post_id ) return '' !== $id;
			if ( ! $student || ! class_exists( 'BFTD_Items' ) ) return false;
			foreach ( array_keys( BFTD_Items::lists() ) as $list ) {
				foreach ( BFTD_Items::all( $student, $list ) as $item ) {
					if ( isset( $item['id'] ) && sanitize_key( str_replace( '_', '-', (string) $item['id'] ) ) === $id ) return true;
				}
			}
			return false;
		}
		return false;
	}

	/**
	 * What to call a thread in the inbox and in the family's message list.
	 * Lesson and item threads are not schema sections, so they get their
	 * label from the record they belong to rather than from the registry.
	 */
	public static function label_for( $section_id, $post_id = 0 ) {
		if ( '' === (string) $section_id ) return 'General';

		if ( 0 === strpos( $section_id, 'session-' ) ) {
			$sid  = (int) substr( $section_id, 8 );
			$date = $sid ? BFTD_Fields::get( $sid, 'session', 'session_date' ) : '';
			// Counted, not read: the number is no longer stored on the
			// lesson, so a thread labelled from the old field would have
			// said "A lesson" about every one of them.
			$num  = $sid ? BFTD_CPT::lesson_number( $sid ) : 0;
			$bits = array_filter( array(
				$num ? 'Session ' . $num : 'A session',
				$date ? mysql2date( get_option( 'date_format' ), $date ) : '',
			) );
			return implode( ', ', $bits );
		}

		if ( 0 === strpos( $section_id, 'item-' ) && $post_id ) {
			$id = substr( $section_id, 5 );
			foreach ( array_keys( BFTD_Items::lists() ) as $list ) {
				foreach ( BFTD_Items::all( BFTD_CPT::student_id( $post_id ), $list ) as $item ) {
					if ( isset( $item['id'] ) && $item['id'] === $id ) {
						return wp_trim_words( $item['text'], 9 );
					}
				}
			}
			return 'An item on your list';
		}

		return BFTD_Schema::label( $section_id );
	}

	public static function section_of( $comment_id ) {
		$c = get_comment( $comment_id );
		if ( ! $c ) return '';
		$root = $c->comment_parent ? (int) $c->comment_parent : (int) $comment_id;
		return (string) get_comment_meta( $root, self::SECTION_KEY, true );
	}

	/* ------------------------------------------------------------------ */
	/* Keeping our comments out of everything else                          */
	/* ------------------------------------------------------------------ */

	public static function hide_from_public_queries( $clauses, $query ) {
		if ( is_admin() ) return $clauses;
		$type = isset( $query->query_vars['type'] ) ? $query->query_vars['type'] : '';
		if ( self::TYPE === $type ) return $clauses;
		global $wpdb;
		$clauses['where'] .= $wpdb->prepare( " AND {$wpdb->comments}.comment_type != %s", self::TYPE );
		return $clauses;
	}

	public static function strip_from_admin_list( $comments, $query ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-comments' !== $screen->id ) return $comments;
		return array_values( array_filter( $comments, function ( $c ) {
			return self::TYPE !== $c->comment_type;
		} ) );
	}

	public static function fix_counts( $counts, $post_id ) {
		return $counts; // core recounts on its own; ours are excluded by type above
	}
}
