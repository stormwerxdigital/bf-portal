<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Lessons: the schedule, the bank, and what "next lesson" actually is.
 *
 * THE MODEL, because two things sound like they mean the same and do not.
 * A schedule BOOKS lessons. Recording one USES it. Those are separate events
 * and separate numbers:
 *
 *   Purchased   what the family paid for.
 *   Used        lessons actually taught, counted from the lesson records
 *               themselves. Never typed in, so it cannot drift from reality.
 *   Booked      future occurrences the schedule has reserved but nobody has
 *               taught yet.
 *   Remaining   purchased minus used.
 *
 * Collapsing booked into used would mean a family that cancels on Monday has
 * paid for a lesson nobody gave. Collapsing used into booked would mean a
 * lesson taught off-schedule never counts. Keeping them apart is what makes
 * a cancellation cost nothing and a squeezed-in extra lesson still count.
 *
 * OCCURRENCES ARE GENERATED, NOT STORED. A rule of "Mondays and Wednesdays at
 * four" plus a start date is enough to produce every date on demand. Writing
 * a year of them into the database would be a hundred and fifty rows that go
 * stale the instant somebody moves the regular slot. What IS stored is the
 * short list of deliberate departures from the pattern: this one is cancelled,
 * that one moved to Thursday.
 *
 * The generator is filtered, so the GoHighLevel calendar can later add or
 * replace occurrences without any of this changing shape.
 */
class BFTD_Schedule {

	const RULES_KEY  = '_bftd_schedule_rules';
	const EXCEPT_KEY = '_bftd_schedule_exceptions';
	const OFFSET_KEY = '_bftd_lessons_used_before';

	/** How far ahead the generator will ever look. */
	const HORIZON_DAYS = 400;

	public static function init() {
		add_action( 'wp_ajax_bftd_schedule_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_bftd_schedule_except', array( __CLASS__, 'ajax_exception' ) );
		add_action( 'wp_ajax_bftd_schedule_month', array( __CLASS__, 'ajax_month' ) );
		self::watch();
	}

	/* ------------------------------------------------------------------ */
	/* Per-request memory                                                  */
	/* ------------------------------------------------------------------ */

	/*
	 * One calendar load or one availability check asks the same questions of
	 * the same students many times over: which students have a schedule,
	 * which lessons each has taught, what each one's bookings are between two
	 * dates. Every answer was worked out from scratch each time, so the cost
	 * grew with students times dates checked. The answers are kept here for
	 * the rest of the request instead.
	 *
	 * Kept answers go stale the moment something they were read from is
	 * written, and writes do happen mid-request: a student's save checks the
	 * tutor's day while it saves, and cron and the tests run long enough to
	 * write and read again. So reset() empties all of it on every write that
	 * could change an answer, and the memory only switches on once those
	 * hooks are really in place (memo_on()).
	 */
	private static $memo = array();

	/** tutor_bookings() answers, kept here rather than in a static local so reset() can reach them. */
	private static $bookings = array();

	/** True once watch() has asked to hear about writes. */
	private static $watching = false;

	/** Meta keys whose writes can change a kept answer. Literal so a test's stand-in BFTD_CPT need not define them. */
	private static $watched_keys = array(
		'_bftd_schedule_rules',        // RULES_KEY
		'_bftd_schedule_exceptions',   // EXCEPT_KEY
		'_bftd_lessons_used_before',   // OFFSET_KEY
		'_bftd_student_id',            // BFTD_CPT::STUDENT_KEY, which student a session or report belongs to
		'_bftd_assigned_staff',        // BFTD_CPT::STAFF_KEY, who a slot on "whoever is assigned" resolves to
		'_bftd_appt_key',              // BFTD_Session_Appt::KEY, the appointment a session is linked to
	);

	/** Post types whose writes can change a kept answer. */
	private static $watched_types = array( 'bftd_student', 'bftd_session', 'bftd_progress' );

	/** Hook reset() to every write that could make a kept answer wrong. */
	public static function watch() {
		foreach ( self::$watched_types as $type ) {
			add_action( 'save_post_' . $type, array( __CLASS__, 'reset' ), 1 );
		}
		add_action( 'clean_post_cache', array( __CLASS__, 'post_changed' ), 1, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'post_changed' ), 1, 2 );
		add_action( 'trashed_post', array( __CLASS__, 'post_changed' ), 1, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'post_changed' ), 1, 1 );
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 1, 3 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'meta_changed' ), 1, 3 );
		}
		// Also before the write. The draft overlay (BFTD_Autosave) answers
		// meta writes from memory and returns early, so the after-write
		// actions above never fire for those.
		foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'meta_writing' ), -1000, 3 );
		}
		// Statutory holidays and school breaks decide which days a weekly
		// booking skips.
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'option_changed' ), 1, 1 );
		}
		// Early, so whatever listens for this (the GoHighLevel copy) reads fresh answers.
		add_action( 'bftd_schedule_changed', array( __CLASS__, 'reset' ), 1 );
		self::$watching = true;
	}

	/** Forget everything kept for this request. */
	public static function reset() {
		self::$memo     = array();
		self::$bookings = array();
	}

	/** A post was written, trashed or deleted: forget if it is one of ours, or if its type cannot be told. */
	public static function post_changed( $post_id, $post = null ) {
		$type = ( is_object( $post ) && isset( $post->post_type ) ) ? $post->post_type : ( function_exists( 'get_post_type' ) ? get_post_type( $post_id ) : '' );
		if ( ! $type || in_array( $type, self::$watched_types, true ) ) self::reset();
	}

	public static function status_changed( $new, $old, $post ) {
		if ( $new === $old ) return;
		self::post_changed( is_object( $post ) && isset( $post->ID ) ? $post->ID : 0, $post );
	}

	public static function meta_changed( $meta_id, $object_id, $meta_key ) {
		if ( self::watched_key( $meta_key ) ) self::reset();
	}

	/** The filter form of meta_changed(): forgets, then lets the write go ahead untouched. */
	public static function meta_writing( $check, $object_id, $meta_key ) {
		if ( self::watched_key( $meta_key ) ) self::reset();
		return $check;
	}

	public static function option_changed( $option ) {
		if ( in_array( $option, array( 'bftd_business_place', 'bftd_school_breaks' ), true ) ) self::reset();
	}

	/** A session's own fields are all stored under one prefix, so any of them counts. No key at all is treated as one that does. */
	private static function watched_key( $key ) {
		$key = (string) $key;
		return '' === $key || in_array( $key, self::$watched_keys, true ) || 0 === strpos( $key, '_bftd_session__' );
	}

	/**
	 * Is it safe to keep answers right now?
	 *
	 * Only when the reset hooks are really registered: in a test where
	 * add_action() does nothing, nothing would ever empty the memory, so it
	 * stays off and every call works from scratch as before. Also off while
	 * a sample report stands its own lessons in for the real ones
	 * (bftd_pre_sessions_for, BFTD_Preview): answers read then are about the
	 * sample, so none are kept, and none kept from before are handed out.
	 */
	private static function memo_on() {
		if ( ! self::$watching || ! function_exists( 'has_action' ) ) return false;
		if ( false === has_action( 'added_post_meta', array( __CLASS__, 'meta_changed' ) ) ) return false;
		if ( function_exists( 'has_filter' ) && false !== has_filter( 'bftd_pre_sessions_for' ) ) return false;
		return true;
	}

	/**
	 * The kept answer for $bucket and $key, or $fn's answer, kept.
	 *
	 * Public so the attendance and appointment readers can keep theirs in
	 * the same place, and be emptied by the same reset().
	 */
	public static function remember( $bucket, $key, $fn ) {
		if ( ! self::memo_on() ) return call_user_func( $fn );
		if ( isset( self::$memo[ $bucket ] ) && array_key_exists( $key, self::$memo[ $bucket ] ) ) {
			return self::$memo[ $bucket ][ $key ];
		}
		$value = call_user_func( $fn );
		self::$memo[ $bucket ][ $key ] = $value;
		return $value;
	}

	/**
	 * A student's published session ids from their progress report, as
	 * BFTD_CPT::sessions_for() gives them; empty with no report.
	 *
	 * Published only, like everything here that counts or marks lessons: a
	 * draft is a tutor's notes in progress. Every reader of a student's
	 * lessons in this class starts with this same pair of lookups, several
	 * times a request for the same student.
	 */
	/**
	 * Keep $value under $bucket and $key, when keeping is safe (memo_on()).
	 *
	 * For readers that work out many students' answers in one batch and
	 * hand each one in, so the per-student call that follows is a lookup.
	 * Anything already kept is left alone.
	 */
	public static function seed( $bucket, $key, $value ) {
		if ( ! self::memo_on() ) return false;
		if ( isset( self::$memo[ $bucket ] ) && array_key_exists( $key, self::$memo[ $bucket ] ) ) return true;
		self::$memo[ $bucket ][ $key ] = $value;
		return true;
	}

	/** Whether answers are being kept at all right now (see memo_on()). */
	public static function keeping() {
		return self::memo_on();
	}

	/** Whether an answer is kept for $bucket and $key. */
	public static function seeded( $bucket, $key ) {
		return self::memo_on() && isset( self::$memo[ $bucket ] ) && array_key_exists( $key, self::$memo[ $bucket ] );
	}

	/**
	 * Read many students' published sessions at once, ahead of a loop that
	 * asks session_ids() of each of them.
	 *
	 * Finding a student's sessions is a lookup on a meta value that has no
	 * index, so it costs the same however few rows it returns: a scan per
	 * student made the Calendar and every availability check slow in
	 * proportion to the whole practice. Asked for all of them together it
	 * is one scan. The answers are exactly what session_ids() would give
	 * (the same report rule and the same statuses, through the batch forms
	 * of report_for() and sessions_for()), and they are only kept when
	 * keeping is safe, so with the memory off this does nothing.
	 */
	public static function preload( $student_ids ) {
		if ( ! self::memo_on() ) return;
		if ( ! method_exists( 'BFTD_CPT', 'reports_for' ) || ! method_exists( 'BFTD_CPT', 'sessions_for_reports' ) ) return;
		$want = array();
		foreach ( (array) $student_ids as $sid ) {
			$sid = (int) $sid;
			if ( $sid && ! self::seeded( 'session_ids', $sid ) ) $want[] = $sid;
		}
		if ( ! $want ) return;
		$reports  = BFTD_CPT::reports_for( $want, BFTD_CPT::PROGRESS );
		$sessions = BFTD_CPT::sessions_for_reports( array_values( array_filter( $reports ) ) );
		foreach ( $reports as $sid => $rid ) {
			self::seed( 'session_ids', (int) $sid, $rid && isset( $sessions[ $rid ] ) ? $sessions[ $rid ] : array() );
		}
	}

	public static function session_ids( $student_id ) {
		$student_id = (int) $student_id;
		return self::remember( 'session_ids', $student_id, function () use ( $student_id ) {
			$report = BFTD_CPT::report_for( $student_id, BFTD_CPT::PROGRESS );
			if ( ! $report ) return array();
			return BFTD_CPT::sessions_for( $report );
		} );
	}

	public static function weekdays() {
		return array(
			'1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday',
			'5' => 'Friday', '6' => 'Saturday', '7' => 'Sunday',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Rules                                                               */
	/* ------------------------------------------------------------------ */

	public static function rules( $student_id ) {
		$rules = get_post_meta( $student_id, self::RULES_KEY, true );
		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * One booking row, cleaned (1.201).
	 *
	 * A row is a date and a time, and then a choice: once, or every week from
	 * that date. Weekly is opted into per booking (Karl, 1.201); a row saved
	 * before there was a choice was a weekly slot, so a row with no choice on
	 * it still reads as weekly. The weekday comes from the date; only an old
	 * weekly row with no starting date keeps the day it was saved with.
	 * A weekly row may end on a date; with none it runs on.
	 */
	public static function clean_rule( $row, $id ) {
		if ( ! is_array( $row ) ) return null;

		$time = isset( $row['time'] ) ? sanitize_text_field( $row['time'] ) : '';
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $time ) ) return null;

		$repeat = ( isset( $row['repeat'] ) && 'once' === $row['repeat'] ) ? 'once' : 'weekly';
		$from   = self::clean_date( isset( $row['from'] ) ? $row['from'] : '' );
		if ( 'once' === $repeat && ! $from ) return null;   // a one-time session needs its date

		// A row from the booking form (it says once or weekly) takes its
		// weekday from its date. A row in the older shape, a weekday and a
		// "starting" date that need not fall on it, keeps its weekday, and its
		// date moves to the first one on that weekday: the same sessions.
		$day = isset( $row['day'] ) ? (string) absint( $row['day'] ) : '';
		if ( $from && ( isset( $row['repeat'] ) || ! array_key_exists( $day, self::weekdays() ) ) ) {
			$day = (string) gmdate( 'N', strtotime( $from . ' 12:00:00 UTC' ) );
		} elseif ( $from ) {
			$at = strtotime( $from . ' 12:00:00 UTC' );
			while ( (string) gmdate( 'N', $at ) !== $day ) $at += 86400;
			$from = gmdate( 'Y-m-d', $at );
		}
		if ( ! array_key_exists( $day, self::weekdays() ) ) return null;

		$until = 'weekly' === $repeat ? self::clean_date( isset( $row['until'] ) ? $row['until'] : '' ) : '';
		if ( $until && $from && $until < $from ) $until = '';

		// A length a day can hold, and a tutor who is staff (1.226.7).
		$tutor = absint( isset( $row['tutor'] ) ? $row['tutor'] : 0 );
		if ( $tutor && class_exists( 'BFTD_Roles' ) && ! BFTD_Roles::is_staff( $tutor ) ) $tutor = 0;
		$rule = array(
			'id'      => $id,
			'day'     => $day,
			'time'    => $time,
			'minutes' => min( 600, max( 15, (int) ( isset( $row['minutes'] ) ? $row['minutes'] : 50 ) ) ),
			'from'    => $from,
			'tutor'   => $tutor,
			'repeat'  => $repeat,
			'until'   => $until,
			'type'    => self::clean_type( isset( $row['type'] ) ? $row['type'] : '' ),
		);
		// Made from a session for today or earlier: kept here, never sent to
		// GoHighLevel (1.213). Only on those rows, so no other row changes shape.
		if ( ! empty( $row['local'] ) ) $rule['local'] = 1;
		return $rule;
	}

	/**
	 * What a booking is (Karl, 1.203): a tutoring session, the default, or
	 * a reading assessment. A reading assessment takes the tutor's time like
	 * any booking, but is not one of the sessions the family buys: it is not
	 * counted as booked against what is paid for, and a session record on
	 * its date does not mark it taught.
	 */
	public static function types() {
		return array( 'tutoring' => 'Tutoring session', 'assessment' => 'Reading assessment' );
	}

	public static function clean_type( $t ) {
		return 'assessment' === $t ? 'assessment' : 'tutoring';
	}

	public static function type_label( $t ) {
		$all = self::types();
		return $all[ self::clean_type( $t ) ];
	}

	/** Does this booking count among the sessions a family buys? */
	public static function counts( $o ) {
		return 'assessment' !== ( isset( $o['type'] ) ? $o['type'] : 'tutoring' );
	}

	/** Weekly unless the row says once; rows from before 1.201 have no say. */
	public static function is_once( $rule ) {
		return isset( $rule['repeat'] ) && 'once' === $rule['repeat'];
	}

	/**
	 * Why this booking cannot be made, or '' (Karl, 1.203): nothing on a
	 * Sunday, and nothing on a statutory holiday where the business is. A
	 * weekly booking is only refused for being on Sundays; the holidays it
	 * would land on are simply left out of it.
	 */
	public static function closed_rule( $rule ) {
		// A lesson already given can be recorded from its session (1.213, kept here).
		if ( self::is_once( $rule ) && $rule['from'] < BFTD_Time::today() && empty( $rule['local'] ) ) {
			return sprintf( 'The booking on %s was not added: that date has passed.', BFTD_Time::day( $rule['from'] ) );
		}
		if ( self::is_once( $rule ) ) {
			$why = self::closed_on( $rule['from'] );
			return '' === $why ? '' : sprintf( 'The booking on %s was not added: %s, and nothing is booked then.', BFTD_Time::day( $rule['from'] ), self::closed_phrase( $why ) );
		}
		return '7' === (string) $rule['day'] ? 'A weekly booking on Sundays was not added: nothing is booked on a Sunday.' : '';
	}

	/** "that is a Sunday", "that is Family Day", "that is in the Christmas holidays". */
	public static function closed_phrase( $why ) {
		if ( 'Sunday' === $why ) return 'that is a Sunday';
		if ( class_exists( 'BFTD_Stat_Holidays' ) && in_array( $why, BFTD_Stat_Holidays::break_names(), true ) ) {
			return 'that is in ' . ( 'Christmas holidays' === $why ? 'the Christmas holidays' : 'spring break' );
		}
		return 'that is ' . $why;
	}

	/** Sunday, the holiday's name, or '' for a day that can be booked. */
	public static function closed_on( $ymd ) {
		if ( class_exists( 'BFTD_Stat_Holidays' ) ) return BFTD_Stat_Holidays::closed_because( $ymd );
		return '7' === gmdate( 'N', strtotime( $ymd . ' 12:00:00 UTC' ) ) ? 'Sunday' : '';
	}

	public static function save_rules( $student_id, $raw ) {
		$out    = array();
		$closed = array();
		$had    = array();
		foreach ( self::rules( $student_id ) as $r ) $had[ (string) ( $r['id'] ?? '' ) ] = $r;
		foreach ( (array) $raw as $row ) {
			$id   = is_array( $row ) && ! empty( $row['id'] ) ? sanitize_text_field( $row['id'] ) : 'r' . wp_generate_password( 8, false, false );
			// "Kept here, never sent to GoHighLevel" is the system's to set,
			// never the form's (1.226.7).
			if ( is_array( $row ) ) unset( $row['local'] );
			$rule = self::clean_rule( $row, $id );
			if ( ! $rule ) continue;
			// The student's form does not carry "kept here"; the saved row does.
			if ( isset( $had[ $id ] ) && is_array( $had[ $id ] ) && ! empty( $had[ $id ]['local'] ) ) $rule['local'] = 1;
			// Who teaches a booking is a manager's to change (1.226.7). Anybody
			// else keeps the saved row's tutor; a new row of theirs is theirs
			// or the student's own tutor.
			if ( class_exists( 'BFTD_Roles' ) && get_current_user_id() && ! BFTD_Roles::can_manage() ) {
				$me = get_current_user_id();
				if ( isset( $had[ $id ] ) ) $rule['tutor'] = (int) ( $had[ $id ]['tutor'] ?? 0 );
				elseif ( (int) $rule['tutor'] !== $me ) $rule['tutor'] = 0;
			}
			// Only a new booking is turned away for its day: one already
			// saved is left as it was, rather than vanishing on a later save.
			$why = isset( $had[ $id ] ) ? '' : self::closed_rule( $rule );
			if ( '' !== $why ) { $closed[] = $why; continue; }
			// Conflicts in GoHighLevel for a new or changed booking, overridden
			// per row with Book anyway (Karl, 1.226.0). One already saved and not
			// changed is left as it was.
			$old = $had[ $id ] ?? null;
			$moved = ! $old || $old['from'] !== $rule['from'] || $old['time'] !== $rule['time'] || (int) $old['minutes'] !== (int) $rule['minutes'] || (int) $old['tutor'] !== (int) $rule['tutor'] || $old['repeat'] !== $rule['repeat'] || ( $old['until'] ?? '' ) !== $rule['until'];
			if ( $moved && empty( $rule['local'] ) && class_exists( 'BFTD_Availability' ) ) {
				$ok = ! empty( $row['override'] );
				$no = BFTD_Availability::guard( self::effective_tutor( $student_id, $rule['tutor'] ), $student_id, array( 'date' => $rule['from'], 'time' => $rule['time'], 'minutes' => $rule['minutes'], 'repeat' => $rule['repeat'], 'until' => $rule['until'] ), $ok );
				if ( '' !== $no ) {
					$closed[] = $no;
					if ( $old ) $out[] = $old;   // the booking as it was stays
					continue;
				}
				if ( $ok ) $rule['override'] = 1;
			} elseif ( $old && ! empty( $old['override'] ) ) {
				$rule['override'] = 1;
			}
			$out[] = $rule;
		}

		// Nobody teaches more than a day holds. Slots that would break the
		// ceiling are turned away rather than quietly accepted, and the
		// person saving is told which one and why.
		$split = self::split_by_cap( $student_id, $out );
		$out   = $split['kept'];
		if ( $split['rejected'] || $closed ) {
			$said = $closed;
			foreach ( $split['rejected'] as $r ) $said[] = self::explain_rejection( $r );
			set_transient( 'bftd_sched_warn_' . get_current_user_id(), $said, 60 );
		}

		$before = self::rules( $student_id );
		update_post_meta( $student_id, self::RULES_KEY, $out );
		// Kept answers were read from the rules just replaced. The meta hooks
		// say so too, but only where watch() ran; this says it everywhere.
		self::reset();

		if ( maybe_serialize( $before ) !== maybe_serialize( $out ) ) {
			BFTD_Audit::log( 'schedule_changed', array(
				'post_id'    => $student_id,
				'student_id' => $student_id,
				'summary'    => 'The session schedule changed: ' . ( $out ? self::describe( $out ) : 'no regular slots' ) . '.',
			) );
			return true;
		}
		return false;
	}

	private static function clean_date( $d ) {
		$d = sanitize_text_field( (string) $d );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : '';
	}

	/** "Mondays and Wednesdays at 4:00 PM" — for logs and for the family. */
	public static function describe( $rules ) {
		if ( ! $rules ) return '';
		$days = self::weekdays();
		$bits = array();
		foreach ( $rules as $r ) {
			$bits[] = ( 'assessment' === ( $r['type'] ?? '' ) ? 'a reading assessment ' : '' ) . ( self::is_once( $r )
				? 'once on ' . BFTD_Time::day( $r['from'] ) . ' at ' . self::pretty_time( $r['time'] )
				: $days[ $r['day'] ] . 's at ' . self::pretty_time( $r['time'] ) );
		}
		$bits = array_unique( $bits );
		if ( 1 === count( $bits ) ) return $bits[0];
		$last = array_pop( $bits );
		return implode( ', ', $bits ) . ' and ' . $last;
	}

	public static function pretty_time( $hhmm ) {
		// "Four o'clock" is a time of day, not a moment in history, so it is
		// formatted without a date and without a timezone. Putting it through
		// a timestamp is what turns a four o'clock lesson into an eight in
		// the morning one the day the site stops being on UTC.
		return BFTD_Time::time_of_day( $hhmm );
	}

	/* ------------------------------------------------------------------ */
	/* Exceptions                                                          */
	/* ------------------------------------------------------------------ */

	public static function exceptions( $student_id ) {
		$x = get_post_meta( $student_id, self::EXCEPT_KEY, true );
		return is_array( $x ) ? $x : array();
	}

	/**
	 * Cancel or move one occurrence. Keyed by the original date and time, so
	 * a rule change never orphans an exception into the wrong slot.
	 */
	public static function set_exception( $student_id, $key, $action, $to_date = '', $to_time = '', $reason = '', $to_minutes = 0, $to_tutor = 0, $override = false ) {
		$all = self::exceptions( $student_id );

		// Only a session that is really on the schedule, or a change already
		// filed, can be changed (1.226.7): any key was stored as posted.
		$key = sanitize_text_field( (string) $key );
		if ( 'clear' === $action ) {
			if ( ! isset( $all[ $key ] ) ) return true;
		} elseif ( '' === $key || ( ! isset( $all[ $key ] ) && ! self::occurrence_at( $student_id, $key ) ) ) {
			return new WP_Error( 'bftd_no_session', 'That session is not on the schedule.' );
		}
		// Another tutor for a session is staff only, and a manager's call
		// (1.226.7); a tutor moving their own session keeps its tutor.
		$to_tutor = absint( $to_tutor );
		if ( $to_tutor && class_exists( 'BFTD_Roles' ) ) {
			if ( ! BFTD_Roles::is_staff( $to_tutor ) ) $to_tutor = 0;
			elseif ( get_current_user_id() && ! BFTD_Roles::can_manage() ) $to_tutor = 0;
		}

		// A session already rescheduled is listed under its new date, but
		// what decides it is the change filed under its original date. So a
		// cancel or a second move of it changes that one (1.190: before, it
		// was filed under the new date, which nothing reads, and the session
		// stayed booked).
		if ( 'clear' !== $action && ! isset( $all[ $key ] ) ) {
			$here = self::occurrence_at( $student_id, $key );
			if ( $here && ! empty( $here['from_key'] ) ) $key = $here['from_key'];
		}

		// A move is a booking like any other, so it meets the same two rules:
		// the day has a ceiling, and the tutor cannot be in two places at
		// once. The clash is checked first because it is the absolute one.
		if ( 'move' === $action ) {
			$to = self::clean_date( $to_date );
			// Not onto a Sunday or a statutory holiday (1.203).
			$shut = $to ? self::closed_on( $to ) : '';
			if ( '' !== $shut ) {
				return new WP_Error( 'bftd_closed', sprintf( 'Nothing is booked on %s: %s. Pick another date.', BFTD_Time::day( $to ), self::closed_phrase( $shut ) ) );
			}			if ( $to ) {
				$slot  = self::occurrence_at( $student_id, $key );
				// A session can also be given another length, or another
				// tutor, for that one date (1.193, from the calendar).
				$tutor = (int) $to_tutor ? (int) $to_tutor : ( $slot ? (int) $slot['tutor'] : 0 );
				$time  = preg_match( '/^\d{2}:\d{2}$/', (string) $to_time ) ? $to_time : ( $slot ? $slot['time'] : '' );
				$mins  = (int) $to_minutes >= 15 ? (int) $to_minutes : ( $slot ? (int) $slot['minutes'] : 50 );

				if ( $tutor && $time ) {
					$u    = get_userdata( $tutor );
					$who  = $u ? $u->display_name : 'That tutor';
					$when = BFTD_Time::day( $to );

					$clash = self::clash_at( $tutor, $to, $time, $mins, $student_id );
					if ( $clash ) {
						$with = '';
						if ( ! empty( $clash['student'] ) ) {
							$title = get_the_title( $clash['student'] );
							if ( $title ) $with = ' with ' . $title;
						}
						return new WP_Error( 'bftd_clash', sprintf(
							'%s is already teaching a session%s at %s on %s, and a tutor cannot take two at once. Pick another time or another date.',
							$who, $with, self::pretty_time( $clash['time'] ), $when
						) );
					}

					if ( self::day_is_full( $tutor, $to, $student_id ) ) {
						return new WP_Error( 'bftd_day_full', sprintf(
							'%s already has %d sessions on %s, which is a full day. Pick another date, or hand this session to another tutor.',
							$who, self::daily_cap(), $when
						) );
					}

					// Conflicts in GoHighLevel, overridden per move (Karl, 1.226.0).
					if ( class_exists( 'BFTD_Availability' ) ) {
						$no = BFTD_Availability::guard( $tutor, $student_id, array( 'date' => $to, 'time' => $time, 'minutes' => $mins, 'repeat' => 'once' ), (bool) $override );
						if ( '' !== $no ) return new WP_Error( 'bftd_conflict', $no );
					}
				}
			}
		}

		if ( 'clear' === $action ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = array(
				'action'  => 'move' === $action ? 'move' : 'cancel',
				'date'    => self::clean_date( $to_date ),
				'time'    => preg_match( '/^\d{2}:\d{2}$/', (string) $to_time ) ? $to_time : '',
				'reason'  => sanitize_text_field( $reason ),
				'minutes' => 'move' === $action && (int) $to_minutes >= 15 ? min( 600, (int) $to_minutes ) : 0,
				'tutor'   => 'move' === $action ? absint( $to_tutor ) : 0,
				'by'      => get_current_user_id(),
				'at'      => BFTD_Time::mysql(),
			);
		}

		update_post_meta( $student_id, self::EXCEPT_KEY, $all );
		self::reset();

		BFTD_Audit::log( 'lesson_rescheduled', array(
			'post_id'    => $student_id,
			'student_id' => $student_id,
			'summary'    => 'clear' === $action
				? 'A change to the ' . $key . ' session was undone.'
				: ( 'move' === $action
					? 'The ' . $key . ' session was rescheduled to ' . $to_date . ' ' . $to_time . '.'
					: 'The ' . $key . ' session was cancelled.' ),
		) );

		// GoHighLevel's copy follows (1.189).
		do_action( 'bftd_schedule_changed', $student_id );

		return true;
	}

	/** The occurrence behind a key, with its tutor and how long it runs. */
	public static function occurrence_at( $student_id, $key ) {
		foreach ( self::occurrences( $student_id, BFTD_Time::add_days( BFTD_Time::today(), -365 ), '', 800 ) as $o ) {
			if ( $o['key'] === $key ) return $o;
		}
		return null;
	}

	/**
	 * Add one booking to a student, from the calendar (Karl, 1.203).
	 *
	 * The same row the student's own form saves, cleaned the same way, and
	 * held to the same two rules: it may not run over another session of the
	 * tutor's, and the tutor's day holds ten. Turned away with the reason
	 * rather than saved; the student's other bookings are left exactly as
	 * they are either way.
	 *
	 * @return array|WP_Error the booking saved
	 */
	public static function add_booking( $student_id, $raw, $quiet = false ) {
		$rule = self::clean_rule( $raw, 'r' . wp_generate_password( 8, false, false ) );
		if ( ! $rule ) return new WP_Error( 'bftd_booking', 'Pick a date and a time for the booking.' );
		$why = self::closed_rule( $rule );
		if ( '' !== $why ) return new WP_Error( 'bftd_closed', $why );

		$have  = self::rules( $student_id );
		$split = self::split_by_cap( $student_id, array_merge( $have, array( $rule ) ) );
		foreach ( $split['rejected'] as $r ) {
			if ( $r['rule']['id'] === $rule['id'] ) return new WP_Error( 'bftd_booking', self::explain_rejection( $r ) );
		}

		// Conflicts in GoHighLevel, overridden per booking (Karl, 1.226.0). Not
		// for one made from a session already given (quiet): that is history.
		if ( ! $quiet && class_exists( 'BFTD_Availability' ) ) {
			$no = BFTD_Availability::guard( self::effective_tutor( $student_id, $rule['tutor'] ), $student_id, array( 'date' => $rule['from'], 'time' => $rule['time'], 'minutes' => $rule['minutes'], 'repeat' => $rule['repeat'], 'until' => $rule['until'] ), ! empty( $raw['override'] ) );
			if ( '' !== $no ) return new WP_Error( 'bftd_conflict', $no );
			if ( ! empty( $raw['override'] ) ) $rule['override'] = 1;
		}

		$have[] = $rule;
		update_post_meta( $student_id, self::RULES_KEY, $have );
		self::reset();
		BFTD_Audit::log( 'schedule_changed', array(
			'post_id'    => $student_id,
			'student_id' => $student_id,
			'summary'    => 'A booking was added from the calendar: ' . self::describe( array( $rule ) ) . ' (' . self::type_label( $rule['type'] ) . ').',
		) );
		// Quiet: made from a session for a lesson already given, so nobody is
		// told and nothing waits in the banner (1.213).
		if ( ! $quiet ) do_action( 'bftd_schedule_changed', $student_id );
		return $rule;
	}

	/**
	 * Delete one booked session, quietly (Karl, 1.201).
	 *
	 * Not a cancellation: nothing is left behind to say it was cancelled, it
	 * spends nothing, and nobody is told. Its GoHighLevel appointment is
	 * deleted there first and at once, at any hour, with no notification;
	 * if GoHighLevel will not delete it, nothing here changes either, so the
	 * two never disagree. A one-time session loses its row; one date of a
	 * weekly pattern is struck out of it.
	 *
	 * Deleting is not a change for families, so it is not held in the banner:
	 * a student who was in step with GoHighLevel before stays in step after.
	 *
	 * @return true|WP_Error
	 */
	public static function delete_occurrence( $student_id, $key ) {
		$o = self::occurrence_at( $student_id, $key );
		if ( ! $o || 'booked' !== $o['status'] ) {
			return new WP_Error( 'bftd_not_booked', 'That session is not booked, so there is nothing to delete.' );
		}

		$in_step = class_exists( 'BFTD_Send_Window' ) && BFTD_Send_Window::in_step( $student_id );

		if ( class_exists( 'BFTD_Bookings' ) ) {
			$gone = BFTD_Bookings::delete_quietly( $student_id, $o );
			if ( is_wp_error( $gone ) ) return $gone;
		}

		$origin = ! empty( $o['from_key'] ) ? $o['from_key'] : $o['key'];
		$all    = self::exceptions( $student_id );
		if ( ! empty( $o['once'] ) ) {
			$rules = array();
			foreach ( self::rules( $student_id ) as $r ) {
				if ( (string) ( $r['id'] ?? '' ) !== (string) $o['rule'] ) $rules[] = $r;
			}
			update_post_meta( $student_id, self::RULES_KEY, $rules );
			self::reset();
			unset( $all[ $origin ] );
		} else {
			$all[ $origin ] = array(
				'action' => 'delete', 'date' => '', 'time' => '', 'reason' => '', 'minutes' => 0, 'tutor' => 0,
				'by' => get_current_user_id(), 'at' => BFTD_Time::mysql(),
			);
		}
		update_post_meta( $student_id, self::EXCEPT_KEY, $all );
		self::reset();

		BFTD_Audit::log( 'session_deleted', array(
			'post_id'    => $student_id,
			'student_id' => $student_id,
			'summary'    => 'The ' . $o['key'] . ' session was deleted, with nobody told.',
		) );

		if ( $in_step ) BFTD_Send_Window::mark_sent( $student_id );
		do_action( 'bftd_schedule_changed', $student_id );
		return true;
	}

	/** Which tutor owns the occurrence behind this key. */
	public static function tutor_for_key( $student_id, $key ) {
		$o = self::occurrence_at( $student_id, $key );
		return $o ? (int) $o['tutor'] : 0;
	}


	/* ------------------------------------------------------------------ */
	/* How much a tutor is carrying                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Two separate rules, and they fail in different ways.
	 *
	 * A DAY HAS A CEILING. Ten lessons is a long day; past it the day stops
	 * being teachable and a booking over the top is a promise the agency
	 * cannot keep.
	 *
	 * A TUTOR CANNOT BE IN TWO PLACES AT ONCE. This one is absolute and has
	 * nothing to do with how many lessons the day holds: the second lesson at
	 * four o'clock is impossible whether it is the tutor's second of the day
	 * or their tenth. It is also the one a schedule breaks by accident, since
	 * nobody types a clash in on purpose — it happens when a new family is
	 * offered a slot that another child already has.
	 *
	 * Both are checked when a schedule is saved and when a lesson is moved,
	 * which are the only two ways a tutor's day gains a booking.
	 */
	const DAILY_CAP = 10;

	/** How far ahead the rules are enforced. Past this, capacity is guesswork. */
	const CAP_WINDOW_DAYS = 120;

	public static function daily_cap() {
		return max( 1, (int) apply_filters( 'bftd_tutor_daily_cap', self::DAILY_CAP ) );
	}

	/** Every student who has any schedule at all. */
	public static function scheduled_students() {
		return self::remember( 'scheduled', 'all', function () {
			$ids = array_map( 'absint', (array) get_posts( array(
				'post_type'      => BFTD_CPT::STUDENT,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::RULES_KEY,
				'no_found_rows'  => true,
			) ) );
			// Every caller goes on to read each student's rules, exceptions
			// and tutors, which is a query per student unless the rows and
			// their meta are loaded here together.
			if ( method_exists( 'BFTD_CPT', 'prime' ) ) BFTD_CPT::prime( $ids );
			return $ids;
		} );
	}

	/**
	 * Who is actually teaching a slot.
	 *
	 * A slot normally says "whoever is assigned", which is the right default:
	 * it follows the student's tutor without anybody having to keep two
	 * places in step. Naming somebody on the row overrides it, which is how a
	 * sick day, a holiday or a temporary tutor is handled without disturbing
	 * who the student belongs to.
	 *
	 * Resolving it matters for more than display. A slot left on the default
	 * still fills an hour of somebody's Tuesday, so if it were treated as
	 * having no tutor it would escape both the daily ceiling and the clash
	 * check, and the default is what most slots use.
	 */
	public static function effective_tutor( $student_id, $rule_tutor = 0 ) {
		$rule_tutor = (int) $rule_tutor;
		if ( $rule_tutor ) return $rule_tutor;

		$staff = BFTD_CPT::staff_ids( $student_id );
		return $staff ? (int) $staff[0] : 0;
	}

	/** "16:30" as minutes past midnight, which is the only shape overlaps compare in. */
	public static function minutes_of( $hhmm ) {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', (string) $hhmm, $m ) ) return 0;
		return ( (int) $m[1] * 60 ) + (int) $m[2];
	}

	/**
	 * date => the lessons a tutor already has that day, each as a start and
	 * an end in minutes.
	 *
	 * Counting was enough for the ceiling; the clash rule needs to know when
	 * each lesson runs, so this returns the intervals and the count is taken
	 * from them. Cancelled lessons hold no time, and a lesson moved away
	 * holds its time on the date it moved to, not the one it left.
	 */
	public static function tutor_bookings( $tutor_id, $from, $to, $ignore_student = 0 ) {
		$tutor_id = (int) $tutor_id;
		if ( ! $tutor_id ) return array();

		$ck = $tutor_id . '|' . $from . '|' . $to . '|' . (int) $ignore_student;
		if ( isset( self::$bookings[ $ck ] ) ) return self::$bookings[ $ck ];

		$out = array();
		$all = self::scheduled_students();
		self::preload( $all );
		foreach ( $all as $sid ) {
			if ( $sid === (int) $ignore_student ) continue;
			foreach ( self::occurrences( $sid, $from, $to, 400 ) as $o ) {
				if ( (int) $o['tutor'] !== $tutor_id ) continue;
				if ( ! in_array( $o['status'], array( 'booked', 'held' ), true ) ) continue;
				$out[ $o['date'] ][] = self::interval( $o['time'], $o['minutes'], $sid );
			}
		}

		self::$bookings[ $ck ] = $out;
		return $out;
	}

	private static function interval( $time, $minutes, $student_id = 0 ) {
		$start = self::minutes_of( $time );
		return array(
			'start'   => $start,
			'end'     => $start + max( 5, (int) $minutes ),
			'time'    => $time,
			'student' => (int) $student_id,
		);
	}

	/** date => how many lessons this tutor has. The ceiling's half of the check. */
	public static function tutor_load( $tutor_id, $from, $to, $ignore_student = 0 ) {
		$out = array();
		foreach ( self::tutor_bookings( $tutor_id, $from, $to, $ignore_student ) as $date => $slots ) {
			$out[ $date ] = count( $slots );
		}
		return $out;
	}

	/** True when adding one more lesson that day would break the ceiling. */
	public static function day_is_full( $tutor_id, $date, $ignore_student = 0 ) {
		if ( ! (int) $tutor_id ) return false;
		$load = self::tutor_load( $tutor_id, $date, $date, $ignore_student );
		$has  = isset( $load[ $date ] ) ? $load[ $date ] : 0;
		return $has >= self::daily_cap();
	}

	/**
	 * Do two lessons run over each other?
	 *
	 * Back to back is not a clash: a lesson ending at 16:50 and one starting
	 * at 16:50 are a normal afternoon, so the comparison is strict at both
	 * ends.
	 */
	private static function intervals_clash( $a, $b ) {
		return ( $a['start'] < $b['end'] ) && ( $b['start'] < $a['end'] );
	}

	/**
	 * The lesson a proposed slot would run over, or false if it is clear.
	 *
	 * $extra carries slots that are not saved yet — the other rows of the
	 * schedule being saved right now — so two new slots at the same time are
	 * caught in the same pass as a clash with somebody else's lesson.
	 */
	public static function clash_at( $tutor_id, $date, $time, $minutes, $ignore_student = 0, $extra = array() ) {
		if ( ! (int) $tutor_id ) return false;

		$mine  = self::interval( $time, $minutes );
		$books = self::tutor_bookings( $tutor_id, $date, $date, $ignore_student );
		$day   = isset( $books[ $date ] ) ? $books[ $date ] : array();

		if ( isset( $extra[ $date ] ) ) $day = array_merge( $day, $extra[ $date ] );

		foreach ( $day as $slot ) {
			if ( self::intervals_clash( $mine, $slot ) ) return $slot;
		}
		return false;
	}

	/**
	 * Split a proposed set of rules into the ones that fit and the ones that
	 * break a rule.
	 *
	 * Rules are taken in the order they were entered, so the slots already on
	 * the screen keep their places and it is the new one that is turned away.
	 * A slot with no tutor picked has nobody to overload and nobody to clash
	 * with, so it always fits.
	 */
	public static function split_by_cap( $student_id, $rules ) {
		$cap  = self::daily_cap();
		$from = BFTD_Time::today();
		$to   = BFTD_Time::add_days( $from, self::CAP_WINDOW_DAYS );

		$exceptions = self::exceptions( $student_id );
		$taught     = self::taught_dates( $student_id );

		$books    = array();   // tutor => date => intervals, as accepted so far
		$kept     = array();
		$rejected = array();

		foreach ( $rules as $rule ) {
			// Works from rules that have not been saved, so it resolves the
			// default itself rather than reading it off an occurrence.
			$tutor = self::effective_tutor( $student_id, isset( $rule['tutor'] ) ? $rule['tutor'] : 0 );

			// Only a student with no tutor at all has nobody to overload.
			if ( ! $tutor ) { $kept[] = $rule; continue; }

			if ( ! isset( $books[ $tutor ] ) ) {
				$books[ $tutor ] = self::tutor_bookings( $tutor, $from, $to, $student_id );
			}

			$adding = array();
			$why    = '';
			$where  = '';
			$other  = null;

			foreach ( self::generate( array( $rule ), $exceptions, $taught, $from, $to, 400 ) as $o ) {
				if ( ! in_array( $o['status'], array( 'booked', 'held' ), true ) ) continue;

				$d   = $o['date'];
				$day = array_merge(
					isset( $books[ $tutor ][ $d ] ) ? $books[ $tutor ][ $d ] : array(),
					isset( $adding[ $d ] ) ? $adding[ $d ] : array()
				);

				// Two places at once is impossible, so it is checked first.
				$mine = self::interval( $o['time'], $o['minutes'], $student_id );
				foreach ( $day as $slot ) {
					if ( self::intervals_clash( $mine, $slot ) ) { $why = 'clash'; $where = $d; $other = $slot; break 2; }
				}

				if ( count( $day ) + 1 > $cap ) { $why = 'full'; $where = $d; break; }

				$adding[ $d ][] = $mine;
			}

			if ( $why ) {
				$rejected[] = array( 'rule' => $rule, 'date' => $where, 'tutor' => $tutor, 'why' => $why, 'other' => $other );
				continue;
			}

			foreach ( $adding as $d => $slots ) {
				$books[ $tutor ][ $d ] = array_merge(
					isset( $books[ $tutor ][ $d ] ) ? $books[ $tutor ][ $d ] : array(),
					$slots
				);
			}
			$kept[] = $rule;
		}

		return array( 'kept' => $kept, 'rejected' => $rejected );
	}

	/** Say plainly which slot was turned away and why. */
	public static function explain_rejection( $r ) {
		$days = self::weekdays();
		$u    = get_userdata( $r['tutor'] );
		$who  = $u ? $u->display_name : 'That tutor';
		$day  = self::is_once( $r['rule'] )
			? 'The session on ' . BFTD_Time::day( $r['rule']['from'] )
			: ( isset( $days[ $r['rule']['day'] ] ) ? $days[ $r['rule']['day'] ] . 's' : 'That slot' );
		$time = self::pretty_time( $r['rule']['time'] );
		$date = BFTD_Time::day( $r['date'] );

		if ( isset( $r['why'] ) && 'clash' === $r['why'] ) {
			$with = '';
			if ( ! empty( $r['other']['student'] ) ) {
				$title = get_the_title( $r['other']['student'] );
				if ( $title ) $with = ' with ' . $title;
			}
			return sprintf(
				'%s at %s was not added: it runs over a session%s that %s is already teaching at %s on %s. A tutor cannot take two sessions at once, so pick another time or another tutor.',
				$day, $time, $with, $who,
				self::pretty_time( isset( $r['other']['time'] ) ? $r['other']['time'] : '' ),
				$date
			);
		}

		return sprintf(
			'%s at %s was not added: %s already has %d sessions on %s, which is the most anyone teaches in a day. Pick another tutor or another day.',
			$day, $time, $who, self::daily_cap(), $date
		);
	}

	/* ------------------------------------------------------------------ */
	/* Occurrences                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Every scheduled lesson between two dates, in order, with what happened
	 * to each already folded in.
	 *
	 * Each occurrence: key, date, time, minutes, tutor, status, session_id.
	 * Status is one of held, cancelled, moved, booked.
	 */
	public static function occurrences( $student_id, $from = '', $to = '', $limit = 200 ) {
		$rules = self::rules( $student_id );
		if ( ! $rules ) return array();

		$from = $from ? $from : BFTD_Time::today();
		$to   = $to ? $to : BFTD_Time::add_days( $from, self::HORIZON_DAYS );

		$exceptions = self::exceptions( $student_id );

		// Kept per request, since the clash check asks this of every student
		// once per date. The rules and exceptions are part of the key, read
		// fresh each call, so a preview that answers the rules from what is
		// being typed (ajax_preview) never gets the saved schedule's answer.
		$ck  = (int) $student_id . '|' . $from . '|' . $to . '|' . $limit . '|' . md5( serialize( array( $rules, $exceptions ) ) );
		$out = self::remember( 'occurrences', $ck, function () use ( $student_id, $rules, $exceptions, $from, $to, $limit ) {
			$out = self::generate( $rules, $exceptions, self::taught_dates( $student_id ), $from, $to, $limit );

			// A booking whose published session says No show is shown as one
			// (Karl, 1.210). Never a reading assessment, as with taught.
			$noshow = self::noshow_dates( $student_id );
			if ( $noshow ) {
				foreach ( $out as $i => $o ) {
					if ( 'booked' !== $o['status'] || 'assessment' === ( $o['type'] ?? '' ) || ! isset( $noshow[ $o['date'] ] ) ) continue;
					$out[ $i ]['status']  = 'noshow';
					$out[ $i ]['session'] = $noshow[ $o['date'] ];
				}
			}
			return $out;
		} );

		// The filter and the tutor below run on every call, kept answer or
		// not, so anything hooked to the filter is asked each time as before.

		/**
		 * Filter the generated occurrences.
		 *
		 * The seam an external calendar plugs into: GoHighLevel can add its
		 * own bookings, or replace the lot, without anything else here
		 * changing shape.
		 */
		$out = apply_filters( 'bftd_schedule_occurrences', $out, $student_id, $from, $to );

		// A slot left on "whoever is assigned" resolves to that person here,
		// once, so the calendar, the clash check and the daily ceiling all
		// read the same tutor off the same occurrence.
		// The default is looked up once per call rather than once per slot.
		$default = null;
		foreach ( $out as $i => $o ) {
			$named = (int) $o['tutor'];
			if ( ! $named && null === $default ) $default = self::effective_tutor( $student_id, 0 );
			$out[ $i ]['tutor_named'] = $named;
			$out[ $i ]['tutor']       = $named ? $named : $default;
		}

		// Booked whatever has been paid for (Karl, 1.201). Until then a weekly
		// pattern stopped where the paid sessions ran out, which also meant a
		// session could not be booked for a family who had not paid ahead. The
		// bank now says how far the paid sessions reach (bank()), and a
		// weekly row ends where its own end date says, if it has one.
		return $out;
	}

	/**
	 * A figure typed into the purchased box but not saved yet.
	 *
	 * How many lessons are booked now depends on how many are paid for, so a
	 * preview of "what if they buy twenty" has to reach all the way down into
	 * the generator. Threading an extra argument through every caller of
	 * occurrences() to serve one preview would be worse than saying plainly,
	 * here, that a figure is being assumed for the length of one call.
	 */
	private static $assume_purchased = null;

	public static function assuming_purchased( $purchased, $fn ) {
		$before = self::$assume_purchased;
		self::$assume_purchased = ( null === $purchased ) ? null : max( 0, (int) $purchased );
		try {
			return call_user_func( $fn );
		} finally {
			self::$assume_purchased = $before;
		}
	}

	/**
	 * The generator itself, over rules handed to it rather than rules on a
	 * student. Keeping it separate is what lets the cap check ask "what would
	 * this rule produce" before anything is saved.
	 */
	public static function generate( $rules, $exceptions, $taught, $from, $to, $limit = 200 ) {
		// This loop is deliberately left in UTC. Nothing here is shown to
		// anybody: date strings go in and date strings come out, and both
		// ends of the round trip use the same frame, so a Y-m-d always
		// survives it unchanged. Every value that reaches a screen is
		// formatted through BFTD_Time instead.
		$out    = array();
		$shut   = array();
		$cursor = strtotime( $from . ' 12:00:00 UTC' );
		$end    = strtotime( $to . ' 12:00:00 UTC' );

		while ( $cursor <= $end && count( $out ) < $limit ) {
			$date = gmdate( 'Y-m-d', $cursor );
			$dow  = (string) gmdate( 'N', $cursor );

			// A statutory holiday where the business is, or one of our own
			// school breaks: nothing is booked, so a weekly booking skips it
			// (Karl, 1.203). One already moved off it still happens where it went.
			$holiday = isset( $shut[ $date ] ) ? $shut[ $date ] : ( $shut[ $date ] = class_exists( 'BFTD_Stat_Holidays' ) && '' !== BFTD_Stat_Holidays::no_bookings( $date ) );

			foreach ( $rules as $rule ) {
				if ( $rule['day'] !== $dow ) continue;
				if ( $rule['from'] && $date < $rule['from'] ) continue;
				$once = self::is_once( $rule );
				if ( $once && $date !== $rule['from'] ) continue;
				if ( ! empty( $rule['until'] ) && $date > $rule['until'] ) continue;

				$key  = $date . ' ' . $rule['time'];
				$slot = array(
					'key'     => $key,
					'date'    => $date,
					'time'    => $rule['time'],
					'minutes' => $rule['minutes'],
					'tutor'   => $rule['tutor'],
					'status'  => 'booked',
					'session' => 0,
					'reason'  => '',
					'rule'    => isset( $rule['id'] ) ? (string) $rule['id'] : '',
					'once'    => $once,
					'type'    => self::clean_type( isset( $rule['type'] ) ? $rule['type'] : '' ),
					'local'   => ! empty( $rule['local'] ),
				);

				// Deleted: gone, with no cancelled marker left behind (1.201).
				if ( isset( $exceptions[ $key ] ) && 'delete' === $exceptions[ $key ]['action'] ) continue;
				if ( $holiday && ! ( isset( $exceptions[ $key ] ) && 'move' === $exceptions[ $key ]['action'] ) ) continue;

				if ( isset( $exceptions[ $key ] ) ) {
					$x = $exceptions[ $key ];
					$slot['reason'] = $x['reason'];
					if ( 'cancel' === $x['action'] ) {
						$slot['status'] = 'cancelled';
					} else {
						$slot['status'] = 'moved';
						$slot['moved_to_date'] = $x['date'];
						$slot['moved_to_time'] = $x['time'];
						// The lesson still happens, on its new date.
						if ( $x['date'] ) {
							$out[] = array_merge( $slot, array(
								'key'    => $x['date'] . ' ' . ( $x['time'] ? $x['time'] : $rule['time'] ),
								'date'   => $x['date'],
								'time'   => $x['time'] ? $x['time'] : $rule['time'],
								'status' => 'booked',
								'from_key' => $key,
								'minutes'  => ! empty( $x['minutes'] ) ? (int) $x['minutes'] : $rule['minutes'],
								'tutor'    => ! empty( $x['tutor'] ) ? (int) $x['tutor'] : $rule['tutor'],
							) );
						}
					}
				}

				// A session record taught that day is a tutoring session, so it
				// never marks a reading assessment taught (1.203).
				if ( isset( $taught[ $slot['date'] ] ) && 'assessment' !== $slot['type'] ) {
					$slot['status']  = 'held';
					$slot['session'] = $taught[ $slot['date'] ];
				}

				$out[] = $slot;
			}

			$cursor = strtotime( '+1 day', $cursor );
		}

		usort( $out, function ( $a, $b ) {
			return strcmp( $a['date'] . $a['time'], $b['date'] . $b['time'] );
		} );

		return $out;
	}

	/**
	 * Every lesson actually recorded as attended, as post ids.
	 *
	 * Published only, because a draft lesson is a tutor's notes in progress
	 * and must not spend a lesson the family has paid for. Attended only,
	 * because a missed or rescheduled lesson is precisely the one that
	 * should not.
	 */
	public static function taught_sessions( $student_id ) {
		$student_id = (int) $student_id;
		return self::remember( 'taught', $student_id, function () use ( $student_id ) {
			$out = array();
			foreach ( self::session_ids( $student_id ) as $sid ) {
				$date   = BFTD_Fields::get( $sid, 'session', 'session_date' );
				$status = BFTD_Fields::get( $sid, 'session', 'status' );
				// A late start went ahead, so it spends a session like any other.
				if ( ! $date || ! in_array( $status, array( 'held', 'late' ), true ) ) continue;
				$out[ (int) $sid ] = (string) $date;
			}
			return $out;
		} );
	}

	/**
	 * How many lessons have been used.
	 *
	 * Counted per lesson RECORD, not per date. taught_dates() below is keyed
	 * by date because the schedule needs to ask "was this slot taught", and
	 * counting that array was the used figure until somebody put two lessons
	 * on one day: a catch-up beside the regular slot, or a double session
	 * before a holiday. Two lessons were taught, one was charged, and the
	 * discrepancy only ever shows up as a family running out later than the
	 * bank says they should.
	 *
	 */
	public static function taught_count( $student_id ) {
		return count( self::taught_sessions( $student_id ) );
	}

	/**
	 * What the bank spends: lessons taught, and lessons cancelled.
	 *
	 * A CANCELLED SESSION COUNTS. The tutor held the hour and nobody else
	 * could have it, which is what the family is buying. There used to be a
	 * "counts against allowance" box on every cancellation, answered by
	 * whoever happened to write it up, and a practice cannot run a policy
	 * that is a different answer on each record.
	 *
	 * A RESCHEDULED ONE DOES NOT. It is the same session on another day, and
	 * it is charged when it happens — charging both would charge twice.
	 *
	 * Where a cancellation should be let off, that is management's to decide
	 * on the student's record, by the purchased figure or the offset, rather
	 * than the tutor's to decide on the session.
	 *
	 * Kept apart from taught_count(), which still means what it says: how
	 * many lessons the child actually had.
	 */
	public static function used_count( $student_id ) {
		$all = self::used_counts( array( $student_id ) );
		return isset( $all[ (int) $student_id ] ) ? (int) $all[ (int) $student_id ] : 0;
	}

	/**
	 * The same figure for a whole screen of students, in one query.
	 *
	 * A management list of a thousand children cannot ask this a thousand
	 * times: used_count() alone is a report lookup, a session lookup and two
	 * meta reads per session, which is a page that takes a minute and a
	 * database that notices.
	 *
	 * One rule, not two. used_count() above is this method with one id in it,
	 * rather than a second implementation that agrees with this one today —
	 * a bulk counter that drifts from the single one is a bank that says a
	 * different number on the list than on the record.
	 *
	 * The shape matches sessions_for(): published sessions carrying this
	 * child's id. A session with no date has not happened, cancelled or
	 * otherwise, so it is not counted either way.
	 */
	public static function used_counts( $student_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $student_ids ) ) ) );
		$out = array();
		foreach ( $ids as $id ) $out[ $id ] = 0;
		if ( ! $ids ) return $out;

		// One fetch, shared with the management screens, so there is one place
		// that knows how to ask for a set of students' sessions in bulk and
		// only the policy below lives here.
		foreach ( BFTD_CPT::sessions_of( $ids ) as $owner => $sessions ) {
			foreach ( $sessions as $sid ) {
				// Undated is not a session yet, cancelled or otherwise.
				if ( ! BFTD_Fields::get( $sid, 'session', 'session_date' ) ) continue;

				$status = (string) BFTD_Fields::get( $sid, 'session', 'status' );
				// A no-show uses a paid session too (Karl, 1.210).
				if ( ! in_array( $status, array( 'held', 'late', 'missed', 'noshow' ), true ) ) continue;

				$out[ $owner ]++;
			}
		}
		return $out;
	}

	/**
	 * Published cancellations. Published only, for the same reason attended
	 * is: a draft is a tutor's notes in progress and must not spend an hour
	 * the family has paid for before anybody has decided it did.
	 */
	public static function cancelled_count( $student_id ) {
		$student_id = (int) $student_id;
		return self::remember( 'cancelled', $student_id, function () use ( $student_id ) {
			$n = 0;
			foreach ( self::session_ids( $student_id ) as $sid ) {
				if ( ! BFTD_Fields::get( $sid, 'session', 'session_date' ) ) continue;
				if ( 'missed' !== BFTD_Fields::get( $sid, 'session', 'status' ) ) continue;
				$n++;
			}
			return $n;
		} );
	}

	/**
	 * date => session post id, for marking a scheduled slot as taught.
	 *
	 * Where two lessons fall on one day the later record wins the slot, which
	 * is all this is for: the slot either was taught or was not. Anything
	 * counting lessons wants taught_count().
	 */
	/** date => session post id, for each published session marked No show (1.210). */
	public static function noshow_dates( $student_id ) {
		$student_id = (int) $student_id;
		return self::remember( 'noshow', $student_id, function () use ( $student_id ) {
			$out = array();
			foreach ( self::session_ids( $student_id ) as $sid ) {
				$date = (string) BFTD_Fields::get( $sid, 'session', 'session_date' );
				if ( $date && 'noshow' === BFTD_Fields::get( $sid, 'session', 'status' ) ) $out[ $date ] = (int) $sid;
			}
			return $out;
		} );
	}

	public static function taught_dates( $student_id ) {
		$out = array();
		foreach ( self::taught_sessions( $student_id ) as $sid => $date ) {
			$out[ $date ] = (int) $sid;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* The bank                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Purchased, used, booked, remaining.
	 *
	 * Used is counted from the lesson records rather than typed in, so it can
	 * never disagree with the record of what was taught. The one typed number
	 * is an offset for a student who joined before any of this existed and
	 * already had lessons behind them.
	 */
	/**
	 * @param int|null $purchased_override The figure currently typed into the
	 *                 purchased box, which has not been saved yet. Passing it
	 *                 is what lets the tiles answer while somebody is still
	 *                 typing, instead of after they press update.
	 */
	public static function bank( $student_id, $purchased_override = null ) {
		$purchased = ( null === $purchased_override )
			? (int) BFTD_Fields::get( $student_id, 'student', 'lessons_bank' )
			: max( 0, (int) $purchased_override );
		$offset    = (int) get_post_meta( $student_id, self::OFFSET_KEY, true );
		$used      = self::used_count( $student_id ) + $offset;

		$remaining = max( 0, $purchased - $used );

		// Sessions are booked whatever has been paid for (1.201), so booked
		// can run past remaining. What is worth knowing is the last booked
		// session the paid ones cover, which is when the family needs asking
		// about the next block, and whether anything booked runs past it.
		$booked = 0;
		$last   = '';
		foreach ( self::occurrences( $student_id, BFTD_Time::today() ) as $o ) {
			if ( 'booked' !== $o['status'] ) continue;
			if ( ! self::counts( $o ) ) continue;   // a reading assessment is not a bought session (1.203)
			$booked++;
			if ( $booked <= $remaining ) $last = $o['date'];
		}

		return array(
			'purchased'  => $purchased,
			'offset'     => $offset,
			'used'       => $used,
			'booked'     => $booked,
			'remaining'  => $remaining,
			// The last booked session the paid ones cover.
			'last_date'  => $last,
			'last_label' => $last ? BFTD_Time::day( $last ) : '',
			// Paid for but with no booking to fall on.
			'unbooked'   => max( 0, $remaining - $booked ),
			// Booked, but past what has been paid for.
			'unpaid'     => max( 0, $booked - $remaining ),
		);
	}

	/**
	 * The next lesson that has not happened yet. This is what the family sees;
	 * nobody types it, so it cannot be left stale after a reschedule.
	 */
	public static function next_lesson( $student_id ) {
		$today = BFTD_Time::today();
		$now   = BFTD_Time::clock();

		foreach ( self::occurrences( $student_id, $today, '', 60 ) as $o ) {
			if ( 'booked' !== $o['status'] ) continue;
			if ( $o['date'] === $today && $o['time'] < $now ) continue;
			return $o;
		}
		return null;
	}

	/** "Tomorrow, 4:00 PM" — the line on the family home screen. */
	public static function next_lesson_label( $student_id ) {
		$next = self::next_lesson( $student_id );
		if ( ! $next ) return '';

		$today    = BFTD_Time::today();
		$tomorrow = BFTD_Time::add_days( $today, 1 );

		if ( $next['date'] === $today )    $day = 'Today';
		elseif ( $next['date'] === $tomorrow ) $day = 'Tomorrow';
		else $day = BFTD_Time::day( $next['date'], 'l j F' );

		return $day . ', ' . self::pretty_time( $next['time'] );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/** Is this session one the current tutor teaches? Checked with the signature, like guard(). */
	public static function own_session( $student_id, $key ) {
		check_ajax_referer( 'bftd_nonce', 'nonce' );
		$me = get_current_user_id();
		return $student_id && $key && $me && BFTD_Roles::is_staff( $me ) && self::tutor_for_key( $student_id, $key ) === $me;
	}

	private static function guard( $student_id ) {
		check_ajax_referer( 'bftd_nonce', 'nonce' );
		$student_id = (int) $student_id;
		if ( ! $student_id || ! current_user_can( 'edit_post', $student_id ) ) {
			wp_send_json_error( array( 'message' => 'Not your student.' ), 403 );
		}
		return $student_id;
	}

	/** Regenerate the preview while the rules are still being typed. */
	public static function ajax_preview() {
		$student_id = self::guard( isset( $_POST['student_id'] ) ? $_POST['student_id'] : 0 );

		// Preview from the posted rules, not the saved ones, so the list
		// updates before anybody presses save.
		$posted = isset( $_POST['rules'] ) ? json_decode( wp_unslash( $_POST['rules'] ), true ) : array();

		// The purchased figure may also be mid-edit in the box above, so the
		// preview is told what it currently says rather than reading the
		// saved value and contradicting the screen.
		$purchased = isset( $_POST['purchased'] ) && '' !== $_POST['purchased']
			? (int) $_POST['purchased']
			: null;

		// Worked out in memory (1.226.7). The preview used to write the typed
		// rules onto the live record and put them back after, so a save, the
		// hourly booking run or a family's screen in that gap read rules
		// nobody had saved, and a second preview could put back the wrong ones.
		$preview = self::sanitize_preview( $posted );
		$swap    = function ( $v, $id, $key ) use ( $student_id, $preview ) {
			return ( (int) $id === $student_id && self::RULES_KEY === $key ) ? array( $preview ) : $v;
		};
		add_filter( 'get_post_metadata', $swap, -100, 3 );
		try {
			$html = self::render_occurrence_list( $student_id, 14, $purchased );
			$bank = self::bank( $student_id, $purchased );
		} finally {
			remove_filter( 'get_post_metadata', $swap, -100 );
		}

		wp_send_json_success( array( 'html' => $html, 'bank' => $bank ) );
	}

	private static function sanitize_preview( $raw ) {
		$out = array();
		foreach ( (array) $raw as $row ) {
			// The same cleaning as a save, so the preview is what saving books.
			$rule = self::clean_rule( $row, is_array( $row ) && ! empty( $row['id'] ) ? sanitize_text_field( $row['id'] ) : 'preview' );
			if ( $rule ) $out[] = $rule;
		}
		return $out;
	}

	public static function ajax_exception() {
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// A tutor can change their own sessions, including one they are
		// covering for a student they are not assigned to (Karl, 1.193).
		$student_id = self::own_session( isset( $_POST['student_id'] ) ? (int) $_POST['student_id'] : 0, $key )
			? (int) $_POST['student_id']
			: self::guard( isset( $_POST['student_id'] ) ? $_POST['student_id'] : 0 );

		$action = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		if ( ! $key || ! in_array( $action, array( 'cancel', 'move', 'clear', 'delete' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Nothing to change there.' ), 400 );
		}

		// A one-time booking deleted takes its row with it; the form is told
		// which, so saving the student does not book it again.
		$was     = 'delete' === $action ? self::occurrence_at( $student_id, $key ) : null;
		$removed = $was && ! empty( $was['once'] ) ? (string) $was['rule'] : '';

		$done = 'delete' === $action ? self::delete_occurrence( $student_id, $key ) : self::set_exception(
			$student_id, $key, $action,
			isset( $_POST['date'] ) ? wp_unslash( $_POST['date'] ) : '',
			isset( $_POST['time'] ) ? wp_unslash( $_POST['time'] ) : '',
			isset( $_POST['reason'] ) ? wp_unslash( $_POST['reason'] ) : '',
			isset( $_POST['minutes'] ) ? absint( $_POST['minutes'] ) : 0,
			// Another tutor for one session is a manager's change (1.193).
			( isset( $_POST['tutor'] ) && BFTD_Roles::can_manage() && BFTD_Roles::is_staff( absint( $_POST['tutor'] ) ) ) ? absint( $_POST['tutor'] ) : 0,
			// Book anyway, for this move (1.226.0).
			! empty( $_POST['override'] )
		);

		if ( is_wp_error( $done ) ) {
			wp_send_json_error( array( 'message' => $done->get_error_message() ), 409 );
		}

		$purchased = isset( $_POST['purchased'] ) && '' !== $_POST['purchased']
			? (int) $_POST['purchased']
			: null;

		wp_send_json_success( array(
			'html' => self::render_occurrence_list( $student_id, 14, $purchased ),
			'bank' => self::bank( $student_id, $purchased ),
			'next'    => self::next_lesson_label( $student_id ),
			'removed' => $removed,
		) );
	}

	/* ------------------------------------------------------------------ */
	/* The month grid                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * One month, as a grid, with what is already happening on each day.
	 *
	 * Built for the reschedule picker. Seeing the existing pattern while
	 * choosing a new date is the whole point: a tutor moving Tuesday needs to
	 * know Wednesday is already taken, and a date typed into a box tells them
	 * nothing.
	 *
	 * Weeks start on Monday, because the schedule is described in weekdays and
	 * a Monday-start grid puts a Monday-and-Wednesday pattern in the same two
	 * columns every row.
	 */
	/** The last day of a month, so "next month" can be reached from it. */
	private static function last_of_month( $ym ) {
		$days = (int) BFTD_Time::format( 't', BFTD_Time::stamp( $ym . '-01', '12:00' ) );
		return $ym . '-' . str_pad( (string) $days, 2, '0', STR_PAD_LEFT );
	}

	public static function month( $student_id, $ym = '' ) {
		$ym = preg_match( '/^\d{4}-\d{2}$/', (string) $ym ) ? $ym : BFTD_Time::format( 'Y-m' );

		$first = strtotime( $ym . '-01' );
		$days  = (int) gmdate( 't', $first );
		$last  = $ym . '-' . str_pad( (string) $days, 2, '0', STR_PAD_LEFT );

		// Occurrences for the month, keyed by date.
		$byDate = array();
		foreach ( self::occurrences( $student_id, $ym . '-01', $last, 300 ) as $o ) {
			$byDate[ $o['date'] ][] = $o;
		}

		// Leading blanks so the first of the month lands under its weekday.
		$lead = ( (int) gmdate( 'N', $first ) ) - 1;

		$cells = array();
		for ( $i = 0; $i < $lead; $i++ ) $cells[] = null;

		// How full the tutor's own day already is, so a clash shows on the
		// grid rather than being discovered when the move is refused.
		$tutor = 0;
		foreach ( self::rules( $student_id ) as $r ) {
			if ( ! empty( $r['tutor'] ) ) { $tutor = (int) $r['tutor']; break; }
		}
		$books = $tutor ? self::tutor_bookings( $tutor, $ym . '-01', $last, $student_id ) : array();
		$cap   = self::daily_cap();

		$today = BFTD_Time::today();
		for ( $d = 1; $d <= $days; $d++ ) {
			$date = $ym . '-' . str_pad( (string) $d, 2, '0', STR_PAD_LEFT );
			$on   = isset( $byDate[ $date ] ) ? $byDate[ $date ] : array();

			$status = '';
			foreach ( $on as $o ) {
				// A day showing "taught" outranks one showing "booked".
				if ( 'held' === $o['status'] ) { $status = 'held'; break; }
				if ( 'booked' === $o['status'] ) $status = 'booked';
				elseif ( ! $status ) $status = $o['status'];
			}

			$times = array();
			foreach ( $on as $o ) {
				if ( in_array( $o['status'], array( 'cancelled', 'moved' ), true ) ) continue;
				$times[] = self::pretty_time( $o['time'] );
			}

			$slots = isset( $books[ $date ] ) ? $books[ $date ] : array();
			$busy  = count( $slots );

			// The minutes the tutor is already teaching that day, so the
			// dialog can say "that time is taken" while the time is being
			// picked rather than only once it is saved.
			$taken = array();
			foreach ( $slots as $sl ) {
				$taken[] = array( 'start' => $sl['start'], 'end' => $sl['end'], 'time' => self::pretty_time( $sl['time'] ) );
			}

			$cells[] = array(
				'date'   => $date,
				'day'    => $d,
				'status' => $status,
				'times'  => $times,
				'past'   => $date < $today,
				'today'  => $date === $today,
				'busy'   => $busy,
				'full'   => $busy >= $cap,
				'taken'  => $taken,
			);
		}

		while ( count( $cells ) % 7 ) $cells[] = null;

		return array(
			'ym'    => $ym,
			'label' => BFTD_Time::day( $ym . '-01', 'F Y' ),
			'prev'  => BFTD_Time::format( 'Y-m', BFTD_Time::stamp( $ym . '-01', '12:00' ) - 15 * DAY_IN_SECONDS ),
			'next'  => BFTD_Time::format( 'Y-m', BFTD_Time::stamp( self::last_of_month( $ym ), '12:00' ) + 15 * DAY_IN_SECONDS ),
			'cells' => $cells,
			'cap'   => $cap,
			'mins'  => self::move_minutes( $student_id ),
		);
	}

	/** How long this student's lessons run, for the clash preview. */
	private static function move_minutes( $student_id ) {
		foreach ( self::rules( $student_id ) as $r ) {
			if ( ! empty( $r['minutes'] ) ) return (int) $r['minutes'];
		}
		return 50;
	}

	public static function ajax_month() {
		$student_id = self::guard( isset( $_POST['student_id'] ) ? $_POST['student_id'] : 0 );
		$ym = isset( $_POST['ym'] ) ? sanitize_text_field( wp_unslash( $_POST['ym'] ) ) : '';
		wp_send_json_success( self::month( $student_id, $ym ) );
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	public static function render_occurrence_list( $student_id, $limit = 14, $assume_purchased = null ) {
		if ( null !== $assume_purchased ) {
			return self::assuming_purchased( $assume_purchased, function () use ( $student_id, $limit ) {
				return self::render_occurrence_list( $student_id, $limit );
			} );
		}

		$list = array_slice( self::occurrences( $student_id, BFTD_Time::today(), '', 120 ), 0, $limit );

		ob_start();
		if ( ! $list ) {
			echo '<p class="description">No sessions booked. Add a booking above and the dates appear here.</p>';
			return ob_get_clean();
		}

		echo '<ul class="bftd-occ">';
		foreach ( $list as $o ) {
			$cls = 'is-' . $o['status'];
			echo '<li class="bftd-occ-row ' . esc_attr( $cls ) . '" data-key="' . esc_attr( $o['key'] ) . '">';
			echo '<span class="bftd-occ-date">' . esc_html( BFTD_Time::day( $o['date'], 'D j M' ) ) . '</span>';
			echo '<span class="bftd-occ-time">' . esc_html( self::pretty_time( $o['time'] ) ) . '</span>';

			$labels = array(
				'held'      => 'Taught',
				'cancelled' => 'Cancelled',
				'moved'     => 'Rescheduled',
				'booked'    => 'Booked',
			);
			echo '<span class="bftd-occ-status">' . esc_html( $labels[ $o['status'] ] ) . '</span>';
			if ( ! self::counts( $o ) ) echo '<span class="bftd-occ-type">' . esc_html( self::type_label( $o['type'] ) ) . '</span>';
			if ( class_exists( 'BFTD_Bookings' ) ) echo BFTD_Bookings::occ_mark( $student_id, $o ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in occ_mark

			if ( $o['reason'] ) echo '<span class="bftd-occ-why">' . esc_html( $o['reason'] ) . '</span>';

			echo '<span class="bftd-occ-do">';
			if ( 'held' === $o['status'] && $o['session'] ) {
				echo '<a href="' . esc_url( (string) get_edit_post_link( $o['session'] ) ) . '">Open the session</a>';
			} elseif ( 'booked' === $o['status'] ) {
				echo '<button type="button" class="button-link bftd-occ-move">Reschedule</button>';
				echo '<button type="button" class="button-link bftd-occ-cancel">Cancel</button>';
				echo '<button type="button" class="button-link bftd-occ-delete" title="Removes it with no record of a cancellation, and tells nobody">Delete</button>';
			} else {
				echo '<button type="button" class="button-link bftd-occ-undo">Undo</button>';
			}
			echo '</span></li>';
		}
		echo '</ul>';

		return ob_get_clean();
	}
}
