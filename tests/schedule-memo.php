<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The schedule keeps its answers for the rest of a request, and forgets them
 * on any write that could change them.
 *
 * A calendar load or an availability check asks the same questions of every
 * scheduled student many times over, so occurrences, taught and no-show
 * lessons, the scheduled-student list and a tutor's bookings are kept per
 * request. Writes happen mid-request too (a student's save checks the tutor's
 * day while it saves; cron and these tests run long), so every write that
 * could change an answer has to empty the memory. This file proves both: that
 * repeated reads are served from memory, and that after each kind of write
 * the next read sees the write.
 *
 * Unlike wp-stubs.php, the hooks here are real: add_action() registers and
 * do_action() runs, and the meta functions fire the same filters and actions
 * WordPress does. Without that the memory stays off, by design.
 */

$GLOBALS['HOOKS'] = array();
function add_filter( $tag, $fn, $prio = 10, $args = 1 ) { $GLOBALS['HOOKS'][ $tag ][ $prio ][] = array( $fn, $args ); return true; }
function add_action( $tag, $fn, $prio = 10, $args = 1 ) { return add_filter( $tag, $fn, $prio, $args ); }
function remove_filter( $tag, $fn, $prio = 10 ) {
	foreach ( $GLOBALS['HOOKS'][ $tag ][ $prio ] ?? array() as $i => $h ) if ( $h[0] == $fn ) unset( $GLOBALS['HOOKS'][ $tag ][ $prio ][ $i ] );
	if ( empty( $GLOBALS['HOOKS'][ $tag ][ $prio ] ) ) unset( $GLOBALS['HOOKS'][ $tag ][ $prio ] );
	if ( empty( $GLOBALS['HOOKS'][ $tag ] ) ) unset( $GLOBALS['HOOKS'][ $tag ] );
	return true;
}
function has_filter( $tag, $fn = false ) {
	if ( empty( $GLOBALS['HOOKS'][ $tag ] ) ) return false;
	if ( false === $fn ) return true;
	foreach ( $GLOBALS['HOOKS'][ $tag ] as $prio => $list ) foreach ( $list as $h ) if ( $h[0] == $fn ) return $prio;
	return false;
}
function has_action( $tag, $fn = false ) { return has_filter( $tag, $fn ); }
function apply_filters( $tag, $value, ...$rest ) {
	$all = $GLOBALS['HOOKS'][ $tag ] ?? array();
	ksort( $all );
	foreach ( $all as $list ) foreach ( $list as $h ) $value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $rest ), 0, max( 1, $h[1] ) ) );
	return $value;
}
function do_action( $tag, ...$args ) {
	$all = $GLOBALS['HOOKS'][ $tag ] ?? array();
	ksort( $all );
	foreach ( $all as $list ) foreach ( $list as $h ) call_user_func_array( $h[0], array_slice( $args, 0, $h[1] ) );
}

require __DIR__ . '/wp-stubs.php';
define( 'BFTD_PATH', dirname( __DIR__ ) . '/' );

/* Meta, with WordPress's filters before a write and actions after it. */
$GLOBALS['META'] = array();
function get_post_meta( $id, $k = '', $single = false ) {
	$pre = apply_filters( 'get_post_metadata', null, $id, $k, $single );
	if ( null !== $pre ) return $single && is_array( $pre ) ? $pre[0] : $pre;
	if ( ! isset( $GLOBALS['META'][ $id ][ $k ] ) ) return $single ? '' : array();
	$v = $GLOBALS['META'][ $id ][ $k ];
	return $single ? $v[0] : $v;
}
function update_post_meta( $id, $k, $v ) {
	if ( null !== apply_filters( 'update_post_metadata', null, $id, $k, $v, '' ) ) return true;
	$added = ! isset( $GLOBALS['META'][ $id ][ $k ] );
	$GLOBALS['META'][ $id ][ $k ] = array( $v );
	do_action( $added ? 'added_post_meta' : 'updated_post_meta', 1, $id, $k, $v );
	return true;
}
function add_post_meta( $id, $k, $v ) {
	if ( null !== apply_filters( 'add_post_metadata', null, $id, $k, $v, false ) ) return true;
	$GLOBALS['META'][ $id ][ $k ][] = $v;
	do_action( 'added_post_meta', 1, $id, $k, $v );
	return true;
}
function delete_post_meta( $id, $k ) {
	if ( null !== apply_filters( 'delete_post_metadata', null, $id, $k, '', false ) ) return true;
	unset( $GLOBALS['META'][ $id ][ $k ] );
	do_action( 'deleted_post_meta', array( 1 ), $id, $k, '' );
	return true;
}
function get_post_type( $id ) { return $GLOBALS['TYPE'][ (int) $id ] ?? ''; }
function get_the_title( $id ) { return 'Student ' . $id; }
function get_current_user_id() { return 1; }
function get_userdata( $id ) { return (object) array( 'ID' => $id, 'display_name' => 'Tutor ' . $id ); }
function set_transient( $k, $v, $t = 0 ) { return true; }
/* A status change as wp_update_post() makes one: the row, then the actions. */
function set_status( $id, $new ) {
	$old = $GLOBALS['STATUS'][ $id ] ?? 'draft';
	$GLOBALS['STATUS'][ $id ] = $new;
	$post = (object) array( 'ID' => $id, 'post_type' => get_post_type( $id ) );
	do_action( 'clean_post_cache', $id, $post );
	do_action( 'transition_post_status', $new, $old, $post );
}

class BFTD_Audit { public static function log( $e, $a = array() ) {} }
class BFTD_Schema { public static function meta_key( $g, $k ) { return '_bftd_' . $g . '__' . $k; } }
class BFTD_Fields {
	public static function get( $id, $g, $k, $f = array() ) { return get_post_meta( $id, BFTD_Schema::meta_key( $g, $k ), true ); }
}
/* Sessions by owner, read from the meta like the real lookup, and counted, so the test can see a kept answer being used. */
class BFTD_CPT {
	const STUDENT = 'bftd_student'; const SESSION = 'bftd_session'; const PROGRESS = 'bftd_progress';
	const STUDENT_KEY = '_bftd_student_id'; const STAFF_KEY = '_bftd_assigned_staff';
	public static $asked = 0;
	public static function staff_ids( $sid ) { return array_values( array_filter( array_map( 'absint', (array) get_post_meta( $sid, self::STAFF_KEY ) ) ) ); }
	public static function report_for( $sid, $t ) { return 5000 + (int) $sid; }
	public static function sessions_for( $rid, $drafts = false ) {
		self::$asked++;
		$pre = apply_filters( 'bftd_pre_sessions_for', null, $rid );
		if ( null !== $pre ) return (array) $pre;
		$out = array();
		foreach ( $GLOBALS['TYPE'] as $id => $type ) {
			if ( 'bftd_session' !== $type ) continue;
			if ( (int) get_post_meta( $id, self::STUDENT_KEY, true ) !== $rid - 5000 ) continue;
			$st = $GLOBALS['STATUS'][ $id ] ?? 'draft';
			if ( 'publish' === $st || ( $drafts && 'draft' === $st ) ) $out[] = $id;
		}
		return $out;
	}
}
function get_posts( $a ) {
	BFTD_CPT::$asked++;
	$out = array();
	foreach ( $GLOBALS['TYPE'] as $id => $type ) {
		if ( 'bftd_student' === $type && isset( $GLOBALS['META'][ $id ]['_bftd_schedule_rules'] ) ) $out[] = $id;
	}
	return $out;
}

require BFTD_PATH . 'includes/class-bftd-schedule.php';
require BFTD_PATH . 'includes/class-bftd-attendance.php';
require BFTD_PATH . 'includes/class-bftd-session-appt.php';
BFTD_Schedule::init();

$fail = 0;
function check( $ok, $msg ) { global $fail; if ( $ok ) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

/* Two students, both on Mondays at 16:00 with tutor 7 by default. */
$A = 10; $B = 20;
$GLOBALS['TYPE'] = array( $A => 'bftd_student', $B => 'bftd_student' );
$GLOBALS['STATUS'] = array( $A => 'publish', $B => 'publish' );
add_post_meta( $A, '_bftd_assigned_staff', 7 );
add_post_meta( $B, '_bftd_assigned_staff', 8 );
update_post_meta( $A, '_bftd_schedule_rules', array( array( 'id' => 'ra', 'day' => '1', 'time' => '16:00', 'minutes' => 50, 'from' => '2026-01-05', 'tutor' => 0, 'repeat' => 'weekly', 'until' => '', 'type' => 'tutoring' ) ) );
update_post_meta( $B, '_bftd_schedule_rules', array( array( 'id' => 'rb', 'day' => '1', 'time' => '17:00', 'minutes' => 50, 'from' => '2026-01-05', 'tutor' => 0, 'repeat' => 'weekly', 'until' => '', 'type' => 'tutoring' ) ) );

/* Student A: taught on the 5th, a no-show on the 12th, a draft on the 19th. */
function session( $id, $owner, $date, $status, $post_status ) {
	$GLOBALS['TYPE'][ $id ] = 'bftd_session';
	$GLOBALS['STATUS'][ $id ] = $post_status;
	update_post_meta( $id, '_bftd_student_id', $owner );
	update_post_meta( $id, '_bftd_session__session_date', $date );
	update_post_meta( $id, '_bftd_session__status', $status );
}
session( 801, $A, '2026-01-05', 'held', 'publish' );
session( 802, $A, '2026-01-12', 'noshow', 'publish' );
session( 803, $A, '2026-01-19', 'held', 'draft' );

function statuses( $sid ) { $o = array(); foreach ( BFTD_Schedule::occurrences( $sid, '2026-01-05', '2026-02-02' ) as $x ) $o[ $x['key'] ] = $x['status'] . '/' . $x['tutor']; return $o; }

check( false !== has_action( 'added_post_meta', array( 'BFTD_Schedule', 'meta_changed' ) ), 'init() registers the reset hooks, so the memory is on' );

/* ---- reads are kept ---- */
$first = statuses( $A );
check( array( '2026-01-05 16:00' => 'held/7', '2026-01-12 16:00' => 'noshow/7', '2026-01-19 16:00' => 'booked/7', '2026-01-26 16:00' => 'booked/7', '2026-02-02 16:00' => 'booked/7' ) === $first,
	'taught and no-show are published sessions only, as before: ' . json_encode( $first ) );
$n = BFTD_CPT::$asked;
statuses( $A ); BFTD_Schedule::taught_sessions( $A ); BFTD_Schedule::noshow_dates( $A ); BFTD_Schedule::scheduled_students();
BFTD_Schedule::tutor_bookings( 7, '2026-01-19', '2026-01-19' ); $n2 = BFTD_CPT::$asked;
BFTD_Schedule::tutor_bookings( 7, '2026-01-19', '2026-01-19' );
check( $n2 === BFTD_CPT::$asked, 'a repeated tutor_bookings() reads nothing' );
statuses( $A );
check( BFTD_CPT::$asked - $n <= 2, 'repeated reads come from memory (' . ( BFTD_CPT::$asked - $n ) . ' lookups, the scheduled list and session list once each at most)' );
check( array( '2026-01-19' => array( 'id' => 803, 'status' => 'held', 'draft' => true ), '2026-01-12' => array( 'id' => 802, 'status' => 'noshow', 'draft' => false ), '2026-01-05' => array( 'id' => 801, 'status' => 'held', 'draft' => false ) ) == BFTD_Attendance::sessions_by_date( $A ),
	'the Calendar still sees drafts for marking' );

/* ---- a session field written mid-request ---- */
update_post_meta( 802, '_bftd_session__status', 'held' );
$s = statuses( $A );
check( 'held/7' === $s['2026-01-12 16:00'], 'a session marked attended after a read shows as taught' );
check( array() === BFTD_Schedule::noshow_dates( $A ), 'and is no longer a no-show' );
check( 'held' === BFTD_Attendance::sessions_by_date( $A )['2026-01-12']['status'], 'and the Calendar sees the new mark' );

/* ---- a draft published mid-request ---- */
set_status( 803, 'publish' );
check( isset( BFTD_Schedule::taught_sessions( $A )[803] ), 'a session published after a read counts as taught' );
check( 'held/7' === statuses( $A )['2026-01-19 16:00'], 'and its booking shows as taught' );
check( false === BFTD_Attendance::sessions_by_date( $A )['2026-01-19']['draft'], 'and the Calendar no longer calls it a draft' );

/* ---- a new session for the student ---- */
session( 804, $A, '2026-01-26', 'noshow', 'publish' );
check( 'noshow/7' === statuses( $A )['2026-01-26 16:00'], 'a session recorded after a read is seen' );

/* ---- linking an appointment ---- */
check( array() === BFTD_Session_Appt::linked_keys( $A ), 'no session is linked yet' );
update_post_meta( 804, '_bftd_appt_key', '2026-01-26 16:00' );
check( array( '2026-01-26 16:00' => 804 ) === BFTD_Session_Appt::linked_keys( $A ), 'a link made after a read is seen' );

/* ---- the tutor's day, before and after a cancellation through set_exception() ---- */
check( 1 === count( BFTD_Schedule::tutor_bookings( 7, '2026-02-02', '2026-02-02' )['2026-02-02'] ?? array() ), 'tutor 7 teaches A on the 2nd' );
check( true === BFTD_Schedule::set_exception( $A, '2026-02-02 16:00', 'cancel', '', '', 'Away' ), 'the cancellation is accepted' );
check( array() === BFTD_Schedule::tutor_bookings( 7, '2026-02-02', '2026-02-02' ), 'after it the tutor has nothing that day' );
check( 'cancelled/7' === statuses( $A )['2026-02-02 16:00'], 'and the occurrence says cancelled' );

/* ---- a move onto another tutor's busy hour is refused using fresh bookings ---- */
check( 1 === count( BFTD_Schedule::tutor_bookings( 8, '2026-01-26', '2026-01-26' )['2026-01-26'] ?? array() ), 'tutor 8 teaches B on the 26th at 17:00' );
$r = BFTD_Schedule::set_exception( $B, '2026-01-26 17:00', 'cancel', '', '', 'Ill' );
check( true === $r && array() === BFTD_Schedule::tutor_bookings( 8, '2026-01-26', '2026-01-26' ), 'cancelling B frees tutor 8 straight away' );

/* ---- the student's tutor changes ---- */
delete_post_meta( $B, '_bftd_assigned_staff' );
add_post_meta( $B, '_bftd_assigned_staff', 7 );
check( 2 === count( BFTD_Schedule::tutor_bookings( 7, '2026-01-19', '2026-01-19' )['2026-01-19'] ?? array() ) && 2 === count( BFTD_Schedule::tutor_bookings( 7, '2026-01-12', '2026-01-12' )['2026-01-12'] ?? array() ),
	'reassigning B to tutor 7 puts B on tutor 7\'s day' );

/* ---- rules saved and removed ---- */
BFTD_Schedule::save_rules( $A, array( array( 'id' => 'ra', 'day' => '2', 'time' => '09:00', 'minutes' => 50, 'from' => '2026-01-06', 'repeat' => 'weekly' ) ) );
$keys = array_keys( statuses( $A ) );
check( $keys && '2026-01-06 09:00' === $keys[0], 'rules saved after a read give the new slots: ' . json_encode( array_slice( $keys, 0, 2 ) ) );
delete_post_meta( $B, '_bftd_schedule_rules' );
check( array( $A ) === BFTD_Schedule::scheduled_students(), 'a student whose rules are removed leaves the scheduled list' );

/* ---- a preview answering the rules from what is being typed is never handed the saved answer ---- */
$before = statuses( $A );
$swap = function ( $v, $id, $key ) use ( $A ) { return ( (int) $id === $A && '_bftd_schedule_rules' === $key ) ? array( array( array( 'id' => 'p', 'day' => '3', 'time' => '11:00', 'minutes' => 50, 'from' => '2026-01-07', 'tutor' => 0, 'repeat' => 'weekly', 'until' => '', 'type' => 'tutoring' ) ) ) : $v; };
add_filter( 'get_post_metadata', $swap, -100, 3 );
$keys = array_keys( statuses( $A ) );
remove_filter( 'get_post_metadata', $swap, -100 );
check( $keys && '2026-01-07 11:00' === $keys[0], 'rules swapped in for a preview are what the preview gets' );
check( $before === statuses( $A ), 'and the saved answer is back once the swap is gone' );

/* ---- a sample report standing its own lessons in ---- */
$real = BFTD_Schedule::taught_sessions( $A );
$sample = function () { return array( 801 ); };
add_filter( 'bftd_pre_sessions_for', $sample );
check( array( 801 => '2026-01-05' ) === BFTD_Schedule::taught_sessions( $A ), 'while a sample stands in, its lessons are what is read' );
remove_filter( 'bftd_pre_sessions_for', $sample );
check( $real === BFTD_Schedule::taught_sessions( $A ), 'and nothing read during it is kept' );

/* ---- options that close days ---- */
$n = count( statuses( $A ) );
update_option( 'bftd_school_breaks', array() );
do_action( 'updated_option', 'bftd_school_breaks', null, array() );
check( $n === count( statuses( $A ) ), 'a holiday setting saved empties the memory without changing an answer' );

/* ---- reset() empties tutor_bookings too ---- */
check( array() !== BFTD_Schedule::tutor_bookings( 7, '2026-01-13', '2026-01-13' ), 'tutor 7 teaches A on Tuesday the 13th' );
$GLOBALS['META'][ $A ]['_bftd_schedule_rules'] = array( array() );   // written behind every hook's back
check( array() !== BFTD_Schedule::tutor_bookings( 7, '2026-01-13', '2026-01-13' ), 'a write nobody announced is not seen (the reason for the hooks)' );
BFTD_Schedule::reset();
check( array() === BFTD_Schedule::tutor_bookings( 7, '2026-01-13', '2026-01-13' ), 'reset() empties the kept tutor bookings' );

echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n";
exit( $fail ? 1 : 0 );
