<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Conflicts and availability, said while a booking is being made (Karl,
 * 1.226.0: "We need the portal to detect conflicts and availability in real
 * time ... Availability conflicts should be disclosed immediately and we must
 * be able to override per appointment").
 *
 * For a booking, every date it falls on in the next sixty days (the dates
 * that go to GoHighLevel) is checked against the tutor's GoHighLevel
 * calendar:
 *
 *   blocked      a blocked-off slot over the time
 *   booked       an appointment over the time that the portal did not make
 *   unavailable  outside the tutor's availability in GoHighLevel
 *
 * and against the portal's own sessions, which is the rule the portal has
 * always kept (no tutor in two places at once). That one cannot be
 * overridden; the three from GoHighLevel can, per booking, by ticking Book
 * anyway. A block named for the same student is that student's placeholder,
 * removed when the session is booked (1.225.4), so it is not a conflict.
 *
 * If GoHighLevel cannot be read, the booking is not stopped: the person is
 * told it could not be checked.
 */
class BFTD_Availability {

	const CACHE = 'bftd_avail_';

	/** How far ahead dates are checked: the dates that go to GoHighLevel. */
	const DAYS = 60;

	public static function init() {
		add_action( 'wp_ajax_bftd_availability', array( __CLASS__, 'ajax_check' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Which dates a booking falls on                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * The dates of a booking from today for sixty days: a one-time one's
	 * date, or a weekly one's every seventh day to its end, closed days left
	 * out (they are never booked).
	 */
	public static function dates( $date, $repeat = 'once', $until = '' ) {
		$today = BFTD_Time::today();
		$last  = BFTD_Time::add_days( $today, self::DAYS );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) return array();
		if ( 'weekly' !== $repeat ) return ( $date >= $today && $date <= $last ) ? array( $date ) : array();
		if ( $until && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $until ) && $until < $last ) $last = $until;
		$out = array();
		for ( $d = $date; $d <= $last && count( $out ) < 60; $d = BFTD_Time::add_days( $d, 7 ) ) {
			if ( $d < $today ) continue;
			if ( '' !== BFTD_Schedule::closed_on( $d ) ) continue;
			$out[] = $d;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* What GoHighLevel holds                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Set while a booking is being saved (guard()). Checking as somebody
	 * types can make do with one quick try, because it says when GoHighLevel
	 * could not be read. The check at the save decides whether a booking
	 * goes in over a clash and does not say so, so it keeps the patient
	 * retries and never takes a failure kept from a minute ago.
	 */
	private static $patient = false;

	/** How to ask GoHighLevel right now: quick while somebody types, patient at a save. */
	private static function opts() {
		return self::$patient ? array() : BFTD_GHL::QUICK;
	}

	/** The tutor's GoHighLevel calendar and user: array( calendar id, user id ), or blanks. */
	public static function where( $tutor_id ) {
		$cal = class_exists( 'BFTD_Calendars' ) ? BFTD_Calendars::calendar_for( (int) $tutor_id ) : '';
		if ( '' === $cal ) return array( '', '' );
		$read = BFTD_Calendars::read( false, self::opts() );
		return array( $cal, (string) ( $read['calendars'][ $cal ]['members'][0] ?? '' ) );
	}

	/** Appointment ids the portal made, any student, so they are not called conflicts. */
	public static function portal_ids() {
		$ids = array();
		foreach ( BFTD_Schedule::scheduled_students() as $sid ) {
			$map = get_post_meta( $sid, BFTD_Bookings::MAP_KEY, true );
			foreach ( is_array( $map ) ? $map : array() as $m ) if ( ! empty( $m['id'] ) ) $ids[ (string) $m['id'] ] = true;
		}
		return $ids;
	}

	/**
	 * Everything on the tutor's calendar from $from to $to (timestamps):
	 * array( ok, booked => list of [s, e, title, id], blocked => list, free => list of [s, e] or null ).
	 * Read once a minute at most, so checking as somebody types is cheap.
	 */
	public static function calendar( $cal, $user, $from, $to ) {
		// Whole days (1.226.7), so a person changing the time as they type
		// asks GoHighLevel once for the day rather than once per keystroke;
		// every reader of this checks overlap, so the wider span is harmless.
		$from = (int) $from - ( (int) $from % DAY_IN_SECONDS );
		$to   = (int) $to + ( ( DAY_IN_SECONDS - ( (int) $to % DAY_IN_SECONDS ) ) % DAY_IN_SECONDS );
		$key = self::CACHE . md5( $cal . '|' . $user . '|' . $from . '|' . $to );
		$hit = get_transient( $key );
		if ( is_array( $hit ) && ( ! self::$patient || ! empty( $hit['ok'] ) ) ) return $hit;

		// Somebody is waiting on this. While they type, each read gets one quick
		// try and a failure is kept a minute below; at a save, see opts().
		$out  = array( 'ok' => true, 'booked' => array(), 'blocked' => array(), 'free' => null );
		$span = array( 'locationId' => BFTD_GHL::location(), 'startTime' => $from * 1000, 'endTime' => $to * 1000 );

		list( , $data, $err ) = BFTD_GHL::request( 'GET', '/calendars/events', $span + ( '' !== $user ? array( 'userId' => $user ) : array( 'calendarId' => $cal ) ), null, BFTD_Bookings::VERSION, self::opts() );
		if ( '' !== $err ) $out['ok'] = false;
		foreach ( (array) ( $data['events'] ?? array() ) as $e ) {
			if ( empty( $e['id'] ) || ! empty( $e['deleted'] ) ) continue;
			if ( 'cancelled' === strtolower( (string) ( $e['appointmentStatus'] ?? '' ) ) ) continue;
			$out['booked'][] = array( (int) strtotime( (string) $e['startTime'] ), (int) strtotime( (string) $e['endTime'] ), sanitize_text_field( (string) ( $e['title'] ?? 'An appointment' ) ), (string) $e['id'] );
		}

		if ( '' !== $user ) {
			list( , $data, $err ) = BFTD_GHL::request( 'GET', '/calendars/blocked-slots', $span + array( 'userId' => $user ), null, BFTD_Bookings::VERSION, self::opts() );
			if ( '' !== $err ) $out['ok'] = false;
			foreach ( (array) ( $data['events'] ?? $data['blockedSlots'] ?? array() ) as $b ) {
				if ( empty( $b['id'] ) || ! empty( $b['deleted'] ) ) continue;
				$span2 = self::block_span( (int) strtotime( (string) $b['startTime'] ), (int) strtotime( (string) $b['endTime'] ) );
				$out['blocked'][] = array( $span2[0], $span2[1], sanitize_text_field( (string) ( $b['title'] ?? '' ) ), (string) $b['id'] );
			}
		}

		// Free slots come thirty days at a time.
		$free = array();
		$tz   = get_option( BFTD_Calendars::CHECKED, array() );
		$zone = is_array( $tz ) ? (string) ( $tz['zone'] ?? '' ) : '';
		for ( $a = $from; $a < $to; $a += 30 * DAY_IN_SECONDS ) {
			$q = array( 'startDate' => $a * 1000, 'endDate' => min( $to, $a + 30 * DAY_IN_SECONDS ) * 1000 );
			if ( '' !== $zone ) $q['timezone'] = $zone;
			if ( '' !== $user ) $q['userId'] = $user;
			list( , $data, $err ) = BFTD_GHL::request( 'GET', '/calendars/' . rawurlencode( $cal ) . '/free-slots', $q, null, BFTD_Bookings::VERSION, self::opts() );
			if ( '' !== $err ) { $free = null; $out['ok'] = false; break; }
			foreach ( (array) $data as $day => $v ) {
				if ( ! is_array( $v ) || ! isset( $v['slots'] ) ) continue;
				foreach ( (array) $v['slots'] as $s ) { $t = (int) strtotime( (string) $s ); if ( $t ) $free[] = $t; }
			}
		}
		$out['free'] = null === $free ? null : self::runs( $free );

		set_transient( $key, $out, MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Free slot start times, as stretches of open time: each run of slots
	 * one interval apart covers from its first start to its last start plus
	 * that interval.
	 */
	public static function runs( $starts ) {
		$starts = array_values( array_unique( array_map( 'intval', (array) $starts ) ) );
		sort( $starts );
		if ( ! $starts ) return array();
		$gap = 0;
		for ( $i = 1; $i < count( $starts ); $i++ ) {
			$d = $starts[ $i ] - $starts[ $i - 1 ];
			if ( $d > 0 && ( ! $gap || $d < $gap ) ) $gap = $d;
		}
		if ( ! $gap ) $gap = 30 * MINUTE_IN_SECONDS;
		$runs = array();
		$s = $starts[0]; $p = $starts[0];
		for ( $i = 1; $i < count( $starts ); $i++ ) {
			if ( $starts[ $i ] - $p === $gap ) { $p = $starts[ $i ]; continue; }
			$runs[] = array( $s, $p + $gap );
			$s = $p = $starts[ $i ];
		}
		$runs[] = array( $s, $p + $gap );
		return $runs;
	}

	/* ------------------------------------------------------------------ */
	/* The check                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * What stands in the way of a booking.
	 *
	 * @param int    $tutor_id   the portal tutor
	 * @param int    $student_id the student being booked (their own sessions and blocks are theirs)
	 * @param array  $b          date, time, minutes, repeat (once|weekly), until, ignore_key (a session being moved)
	 * @param int    $viewer     who is asking: the labels name only what they may see (1.226.4); 0 for nobody in particular
	 * @return array( conflicts => list of [date, time, kind, label, hard], checked => bool, note => string )
	 */
	public static function check( $tutor_id, $student_id, $b, $viewer = 0 ) {
		$tutor_id = (int) $tutor_id;
		// A tutor asking about someone else's time sees that it is taken, not
		// who it is taken by: another tutor's student, or what a GoHighLevel
		// entry is called (1.226.4). Managers see everything, as before.
		$viewer   = (int) $viewer;
		$redact   = $viewer && ! BFTD_Roles::can_manage( $viewer );
		$theirs   = $redact && $tutor_id !== $viewer;
		$time     = (string) ( $b['time'] ?? '' );
		$mins     = max( 15, (int) ( $b['minutes'] ?? 50 ) );
		$dates    = self::dates( (string) ( $b['date'] ?? '' ), (string) ( $b['repeat'] ?? 'once' ), (string) ( $b['until'] ?? '' ) );
		$out      = array( 'conflicts' => array(), 'checked' => false, 'note' => '' );
		if ( ! $tutor_id || ! preg_match( '/^\d{2}:\d{2}$/', $time ) || ! $dates ) return $out;

		// The portal's own rule, which cannot be overridden.
		foreach ( $dates as $d ) {
			$c = BFTD_Schedule::clash_at( $tutor_id, $d, $time, $mins, (int) $student_id );
			if ( $c ) {
				$with = ! empty( $c['student'] ) ? (string) get_the_title( (int) $c['student'] ) : '';
				if ( '' !== $with && $redact && ! BFTD_Access::can_staff_view( (int) $c['student'], $viewer ) ) {
					$out['conflicts'][] = array( $d, $time, 'session', 'Busy: already teaching at ' . BFTD_Schedule::pretty_time( $c['time'] ), true );
					continue;
				}
				$out['conflicts'][] = array( $d, $time, 'session', 'Already teaching a session' . ( '' !== $with ? ' with ' . $with : '' ) . ' at ' . BFTD_Schedule::pretty_time( $c['time'] ), true );
			}
		}

		if ( ! class_exists( 'BFTD_GHL' ) || ! BFTD_GHL::configured() ) { $out['note'] = 'GoHighLevel is not connected, so its availability was not checked.'; return $out; }
		list( $cal, $user ) = self::where( $tutor_id );
		if ( '' === $cal ) { $out['note'] = 'This tutor has no GoHighLevel calendar linked, so their availability was not checked.'; return $out; }

		$slots = array();
		foreach ( $dates as $d ) {
			$s = (int) strtotime( BFTD_Bookings::iso( $d, $time ) );
			if ( $s ) $slots[ $d ] = array( $s, $s + $mins * MINUTE_IN_SECONDS );
		}
		if ( ! $slots ) return $out;
		$all  = array_values( $slots );
		$from = min( array_column( $all, 0 ) ) - DAY_IN_SECONDS;
		$to   = max( array_column( $all, 1 ) ) + DAY_IN_SECONDS;
		$cal_data = self::calendar( $cal, $user, $from, $to );
		$out['checked'] = $cal_data['ok'];
		if ( ! $cal_data['ok'] ) $out['note'] = 'GoHighLevel could not be read just now, so some of its availability was not checked.';

		$ours    = self::portal_ids();
		$student = (int) $student_id ? (string) get_the_title( (int) $student_id ) : '';
		foreach ( $slots as $d => $r ) {
			list( $s, $e ) = $r;
			$hit = '';
			foreach ( $cal_data['blocked'] as $bl ) {
				if ( $bl[0] < $e && $s < $bl[1] ) {
					// The student's own placeholder is replaced, not a conflict (1.225.4).
					if ( '' !== $student && $bl[0] === $s && BFTD_Bookings::names_student( $bl[2], $student ) ) continue;
					$out['conflicts'][] = array( $d, $time, 'blocked', 'Blocked off' . ( '' !== $bl[2] && ! $theirs ? ': ' . $bl[2] : '' ), false );
					$hit = 'blocked'; break;
				}
			}
			if ( '' !== $hit ) continue;
			foreach ( $cal_data['booked'] as $ap ) {
				if ( isset( $ours[ $ap[3] ] ) ) continue;   // the portal's own: checked above
				if ( $ap[0] < $e && $s < $ap[1] ) {
					$out['conflicts'][] = array( $d, $time, 'booked', $theirs ? 'Busy: already booked in GoHighLevel' : 'Already booked in GoHighLevel: ' . $ap[2], false );
					$hit = 'booked'; break;
				}
			}
			if ( '' !== $hit || null === $cal_data['free'] ) continue;
			$open = false;
			foreach ( $cal_data['free'] as $run ) if ( $run[0] <= $s && $e <= $run[1] ) { $open = true; break; }
			if ( ! $open ) $out['conflicts'][] = array( $d, $time, 'unavailable', 'Outside the tutor\'s availability in GoHighLevel', false );
		}
		usort( $out['conflicts'], function ( $a, $b ) { return strcmp( $a[0] . $a[1], $b[0] . $b[1] ); } );
		return $out;
	}

	/**
	 * A blocked slot's start and end. One of a day or more is an all-day
	 * block: GoHighLevel keeps it as twenty-four hours from a time that is
	 * not our midnight, but shows it as the whole of the day it starts on,
	 * and so does this (1.226.1: Candice's all-day Friday ran into Saturday
	 * morning).
	 */
	public static function block_span( $s, $e ) {
		if ( ! $s || ! $e || $e - $s < 23 * 3600 ) return array( $s, $e );
		$day  = gmdate( 'Y-m-d', $s + 60 * BFTD_Bookings::offset_on( gmdate( 'Y-m-d', $s ) ) );
		$from = (int) strtotime( BFTD_Bookings::iso( $day, '00:00' ) );
		return array( $from, $from + DAY_IN_SECONDS );
	}

	/** Any conflict nobody may override? */
	public static function hard( $r ) {
		foreach ( $r['conflicts'] as $c ) if ( ! empty( $c[4] ) ) return true;
		return false;
	}

	/** One line a person can act on, for a refusal. */
	public static function say( $r, $max = 4 ) {
		$lines = array();
		foreach ( array_slice( $r['conflicts'], 0, $max ) as $c ) {
			$lines[] = BFTD_Time::day( $c[0], 'D j M' ) . ', ' . BFTD_Schedule::pretty_time( $c[1] ) . ': ' . $c[3];
		}
		$more = count( $r['conflicts'] ) - count( $lines );
		return implode( '; ', $lines ) . ( $more > 0 ? '; and ' . $more . ' more' : '' ) . '.';
	}

	/**
	 * For a save: '' when the booking may go ahead, or why not. Overridden
	 * conflicts go ahead; one the portal's own rule refuses never does.
	 */
	public static function guard( $tutor_id, $student_id, $b, $override = false ) {
		self::$patient = true;
		if ( class_exists( 'BFTD_GHL' ) && method_exists( 'BFTD_GHL', 'reset_breaker' ) ) BFTD_GHL::reset_breaker();
		try {
			$r = self::check( $tutor_id, $student_id, $b, get_current_user_id() );
		} finally {
			self::$patient = false;
		}
		if ( ! $r['conflicts'] ) return '';
		if ( self::hard( $r ) ) {
			$hard = array( 'conflicts' => array_values( array_filter( $r['conflicts'], function ( $c ) { return ! empty( $c[4] ); } ) ) );
			return 'Not booked: ' . self::say( $hard );
		}
		if ( $override ) {
			if ( class_exists( 'BFTD_Audit' ) ) BFTD_Audit::log( 'booking_override', array( 'student_id' => (int) $student_id, 'post_id' => (int) $student_id, 'summary' => 'Booked over availability conflicts, by choice: ' . self::say( $r, 6 ) ) );
			return '';
		}
		return 'Not booked, because of conflicts in GoHighLevel: ' . self::say( $r ) . ' Tick Book anyway to book it regardless.';
	}

	/* ------------------------------------------------------------------ */
	/* Asked as somebody types                                             */
	/* ------------------------------------------------------------------ */

	public static function ajax_check() {
		check_ajax_referer( 'bftd_nonce', 'nonce' );
		if ( ! BFTD_Roles::is_staff() ) wp_send_json_error( null, 403 );
		$me    = get_current_user_id();
		// Thirty checks a minute each (1.226.7). GoHighLevel's rate limit is
		// shared by the whole practice, and a stuck script or a held key could
		// spend it for everybody. Filterable.
		$rl  = 'bftd_avail_rl_' . $me;
		$n   = (int) get_transient( $rl );
		if ( $n >= (int) apply_filters( 'bftd_availability_per_minute', 30 ) ) {
			wp_send_json_error( array( 'message' => 'Checking too often. Wait a moment and try again.' ), 429 );
		}
		set_transient( $rl, $n + 1, MINUTE_IN_SECONDS );
		$sid   = absint( $_POST['student_id'] ?? 0 );
		$tutor = absint( $_POST['tutor'] ?? 0 );
		// A tutor asks about a student they can book, and about another
		// tutor's time only while booking one of those students; otherwise it
		// is their own diary (1.226.4). Before, any tutor could read any
		// tutor's week, with student names and GoHighLevel titles.
		if ( ! BFTD_Roles::can_manage( $me ) ) {
			if ( $sid && ( BFTD_CPT::STUDENT !== get_post_type( $sid ) || ! current_user_can( 'edit_post', $sid ) ) ) {
				wp_send_json_error( null, 403 );
			}
			if ( ! $sid ) $tutor = $me;
		}
		if ( ! $tutor && $sid ) $tutor = BFTD_Schedule::effective_tutor( $sid, 0 );
		$r = self::check( $tutor, $sid, array(
			'date'    => sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ),
			'time'    => sanitize_text_field( wp_unslash( $_POST['time'] ?? '' ) ),
			'minutes' => absint( $_POST['minutes'] ?? 50 ),
			'repeat'  => 'weekly' === ( $_POST['repeat'] ?? '' ) ? 'weekly' : 'once',
			'until'   => sanitize_text_field( wp_unslash( $_POST['until'] ?? '' ) ),
		), $me );
		$rows = array();
		foreach ( $r['conflicts'] as $c ) {
			$rows[] = array( 'when' => BFTD_Time::day( $c[0], 'D j M' ) . ', ' . BFTD_Schedule::pretty_time( $c[1] ), 'kind' => $c[2], 'label' => $c[3], 'hard' => (bool) $c[4] );
		}
		wp_send_json_success( array( 'conflicts' => $rows, 'hard' => self::hard( $r ), 'note' => $r['note'], 'checked' => $r['checked'] ) );
	}

	/* ------------------------------------------------------------------ */
	/* Blocked-off time, for the portal's calendar                         */
	/* ------------------------------------------------------------------ */

	/**
	 * The tutors' blocked-off slots from $from to $to (Y-m-d), as calendar
	 * events of their own kind, read only.
	 */
	public static function blocked_events( $tutors, $from, $to ) {
		if ( ! class_exists( 'BFTD_GHL' ) || ! BFTD_GHL::configured() ) return array();
		$out = array();
		$a   = (int) strtotime( $from . ' 00:00:00 UTC' ) - DAY_IN_SECONDS;
		$z   = (int) strtotime( $to . ' 23:59:59 UTC' ) + DAY_IN_SECONDS;
		foreach ( (array) $tutors as $uid ) {
			list( $cal, $user ) = self::where( (int) $uid );
			if ( '' === $user ) continue;
			$key  = self::CACHE . 'b' . md5( $user . $from . $to );
			$list = get_transient( $key );
			if ( ! is_array( $list ) ) {
				list( , $data, $err ) = BFTD_GHL::request( 'GET', '/calendars/blocked-slots', array( 'locationId' => BFTD_GHL::location(), 'userId' => $user, 'startTime' => $a * 1000, 'endTime' => $z * 1000 ), null, BFTD_Bookings::VERSION, BFTD_GHL::QUICK );
				// As on the calendar: a failure shows nothing blocked, as before, and is kept a minute.
				$list = '' !== $err ? array() : (array) ( $data['events'] ?? $data['blockedSlots'] ?? array() );
				set_transient( $key, $list, '' !== $err ? MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
			}
			foreach ( $list as $b ) {
				if ( empty( $b['id'] ) || ! empty( $b['deleted'] ) ) continue;
				$s = BFTD_Calendar_View::wall( (string) ( $b['startTime'] ?? '' ) );
				$f = BFTD_Calendar_View::wall( (string) ( $b['endTime'] ?? '' ) );
				if ( ! $s || $s['date'] < $from || $s['date'] > $to ) continue;
				// All day: the whole of the day it starts on (1.226.1).
				$len = (int) strtotime( (string) ( $b['endTime'] ?? '' ) ) - (int) strtotime( (string) ( $b['startTime'] ?? '' ) );
				if ( $len >= 23 * 3600 ) { $s['time'] = '00:00'; $f = array( 'date' => $s['date'], 'time' => '23:59' ); }
				$out[] = array(
					'kind'       => 'blocked',
					'id'         => (string) $b['id'],
					'title'      => '' !== trim( (string) ( $b['title'] ?? '' ) ) ? 'Blocked off: ' . sanitize_text_field( (string) $b['title'] ) : 'Blocked off',
					'student'    => '',
					'student_id' => 0,
					'tutor'      => (int) $uid,
					'date'       => $s['date'],
					'start'      => $s['time'],
					'end'        => $f ? $f['time'] : $s['time'],
					'status'     => 'blocked',
					'key'        => '',
					'draft'      => false,
					'in_ghl'     => true,
					'can_edit'   => false,
					'url'        => '',
				);
			}
		}
		return $out;
	}
}
