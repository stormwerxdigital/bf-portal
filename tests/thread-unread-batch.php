<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The waiting and unread counts, worked out for many students at once.
 *
 * The menu badge, Today, the Dashboard widget and the family's Messages dot
 * used to walk every student and every thread one query at a time. The batch
 * versions must give exactly the same numbers as the old per-student walk, so
 * this seeds threads of every awkward shape and compares the two, student by
 * student. It also checks that the batch really is a handful of queries, and
 * that a message posted in the same request is not hidden by the memo.
 */
require __DIR__ . '/wp-stubs.php';
define( 'BFTD_PATH', dirname( __DIR__ ) . '/' );

$GLOBALS['Q'] = 0; // queries the stubs below would have run
function add_action( ...$a ) {} function add_filter( ...$a ) {}

/* Posts: id => array( type, status, student meta values ) */
$GLOBALS['POSTS'] = array();
$GLOBALS['META']  = array();
function get_posts( $a ) {
	$GLOBALS['Q']++;
	$mq     = $a['meta_query'][0];
	$values = array_map( 'strval', (array) $mq['value'] );
	$out    = array();
	foreach ( $GLOBALS['POSTS'] as $id => $p ) {
		if ( ! in_array( $p['type'], (array) $a['post_type'], true ) ) continue;
		if ( ! in_array( $p['status'], (array) $a['post_status'], true ) ) continue;
		$hit = false;
		foreach ( $GLOBALS['META'][ $id ][ $mq['key'] ] ?? array() as $v ) if ( in_array( (string) $v, $values, true ) ) $hit = true;
		if ( $hit ) $out[] = $id;
	}
	return $out;
}
function update_meta_cache( $type, $ids ) { $GLOBALS['Q']++; }
function get_post_meta( $id, $key, $single = false ) { $v = $GLOBALS['META'][ $id ][ $key ] ?? array(); return $single ? ( $v ? $v[0] : '' ) : $v; }

/* Comments */
$GLOBALS['COMMENTS'] = array();
function get_comment( $id ) { return $GLOBALS['COMMENTS'][ (int) $id ] ?? null; }
function get_comments( $a ) {
	$GLOBALS['Q']++;
	$out = array();
	foreach ( $GLOBALS['COMMENTS'] as $c ) {
		if ( isset( $a['type'] ) && $c->comment_type !== $a['type'] ) continue;
		if ( isset( $a['status'] ) && 'approve' === $a['status'] && '1' !== $c->comment_approved ) continue;
		if ( isset( $a['parent'] ) && (int) $c->comment_parent !== (int) $a['parent'] ) continue;
		if ( isset( $a['parent__in'] ) && ! in_array( (int) $c->comment_parent, array_map( 'intval', $a['parent__in'] ), true ) ) continue;
		if ( isset( $a['post__in'] ) && ! in_array( (int) $c->comment_post_ID, array_map( 'intval', $a['post__in'] ), true ) ) continue;
		$out[] = $c;
	}
	// WordPress breaks ties on the date with the comment id, in the same direction.
	$desc = isset( $a['order'] ) && 'DESC' === $a['order'];
	usort( $out, function ( $x, $y ) use ( $desc ) {
		$r = strcmp( $x->comment_date_gmt, $y->comment_date_gmt );
		if ( 0 === $r ) $r = (int) $x->comment_ID <=> (int) $y->comment_ID;
		return $desc ? -$r : $r;
	} );
	if ( ! empty( $a['number'] ) ) $out = array_slice( $out, 0, (int) $a['number'] );
	return $out;
}

/* Users */
$GLOBALS['STAFF'] = array( 1 => true, 2 => true );
$GLOBALS['READ']  = array();
$GLOBALS['ME']    = 0;
$GLOBALS['STAFF_CHECKS'] = 0;
function get_current_user_id() { return $GLOBALS['ME']; }
function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['READ'][ $uid ] ?? ''; }
function cache_users( $ids ) { $GLOBALS['Q']++; }
if ( ! function_exists( 'wp_parse_args' ) ) { function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); } }

class BFTD_CPT { const ASSESSMENT = 'bftd_assessment'; const PROGRESS = 'bftd_progress'; const SESSION = 'bftd_session'; const STUDENT_KEY = '_bftd_student_id'; }
class BFTD_Roles { public static function is_staff( $u = 0 ) { $GLOBALS['STAFF_CHECKS']++; return ! empty( $GLOBALS['STAFF'][ (int) $u ] ); } }
require BFTD_PATH . 'includes/class-bftd-threads.php';

$fail = 0;
function check( $ok, $msg ) { global $fail; if ( $ok ) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

/* The old per-student walk, verbatim apart from the names. */
function old_staff_unread_count( $sid ) {
	$n = 0;
	foreach ( BFTD_Threads::threads_for_student( $sid ) as $t ) {
		$msgs = BFTD_Threads::messages( $t->comment_ID );
		$last = $msgs ? end( $msgs ) : null;
		if ( ! $last || ! $last->user_id ) continue;
		if ( ! BFTD_Roles::is_staff( $last->user_id ) ) $n++;
	}
	return $n;
}
function old_unread_count_for_user( $sid, $user_id ) {
	$n = 0;
	foreach ( BFTD_Threads::threads_for_student( $sid ) as $t ) {
		$msgs = BFTD_Threads::messages( $t->comment_ID );
		$last = $msgs ? end( $msgs ) : null;
		if ( ! $last || (int) $last->user_id === $user_id ) continue;
		$map  = get_user_meta( $user_id, BFTD_Threads::READ_KEY, true );
		$seen = ( is_array( $map ) && isset( $map[ (int) $t->comment_ID ] ) ) ? (int) $map[ (int) $t->comment_ID ] : 0;
		if ( strtotime( $last->comment_date_gmt . ' UTC' ) > $seen ) $n++;
	}
	return $n;
}

/* Seeding */
$cid = 1000;
function post( $id, $type, $status, $students ) { $GLOBALS['POSTS'][ $id ] = array( 'type' => $type, 'status' => $status ); $GLOBALS['META'][ $id ][ BFTD_CPT::STUDENT_KEY ] = array_map( 'strval', (array) $students ); }
function c( $post, $parent, $user, $when, $approved = '1', $type = BFTD_Threads::TYPE ) {
	global $cid; $cid++;
	$GLOBALS['COMMENTS'][ $cid ] = (object) array( 'comment_ID' => (string) $cid, 'comment_post_ID' => (string) $post, 'comment_parent' => (string) $parent,
		'user_id' => (string) $user, 'comment_date_gmt' => $when, 'comment_approved' => $approved, 'comment_type' => $type );
	return $cid;
}
// Students are posts 10, 20, 30, 40, 50. Family users: 7 (on 10, 20, 50), 8 (on 30). Staff: 1, 2.
$students = array( 10, 20, 30, 40, 50 );
post( 11, BFTD_CPT::ASSESSMENT, 'publish', 10 );
post( 12, BFTD_CPT::PROGRESS, 'publish', 10 );
post( 13, BFTD_CPT::SESSION, 'draft', 10 );       // a draft lesson: its threads count
post( 14, BFTD_CPT::SESSION, 'trash', 10 );       // a binned lesson: they do not
post( 15, BFTD_CPT::SESSION, 'private', 10 );     // nor does any status other than publish or draft
post( 16, 'bftd_other', 'publish', 10 );          // nor a record of another type
post( 21, BFTD_CPT::PROGRESS, 'publish', 20 );
post( 22, BFTD_CPT::SESSION, 'publish', array( 20, 30 ) ); // pointed at two students, as bad data can be
post( 31, BFTD_CPT::SESSION, 'publish', 30 );
post( 51, BFTD_CPT::SESSION, 'publish', 50 );

// Student 10
$a = c( 10, 0, 7, '2026-01-01 10:00:00' );                                       // no replies, family root: waiting
$b = c( 11, 0, 7, '2026-01-02 10:00:00' ); c( 11, $b, 1, '2026-01-02 11:00:00' );   // staff answered last
$d = c( 12, 0, 1, '2026-01-03 10:00:00' ); c( 12, $d, 7, '2026-01-03 11:00:00' );   // family wrote last
$e = c( 13, 0, 7, '2026-01-04 10:00:00' ); c( 13, $e, 1, '2026-01-04 11:00:00' ); c( 13, $e, 7, '2026-01-04 12:00:00', '0' ); // family reply held back: staff is last
$f = c( 13, 0, 1, '2026-01-05 10:00:00' ); c( 13, $f, 7, '2026-01-05 11:00:00' );   // on a draft, family last: waiting
$g = c( 14, 0, 7, '2026-01-06 10:00:00' );                                       // on a binned record: ignored
$h = c( 15, 0, 7, '2026-01-06 10:00:00' );                                       // private record: ignored
$i = c( 16, 0, 7, '2026-01-06 10:00:00' );                                       // other type of record: ignored
$j = c( 12, 0, 7, '2026-01-07 10:00:00', '0' );                                  // unapproved root: ignored
$k = c( 12, 0, 0, '2026-01-08 10:00:00' );                                       // root with no user id, no replies: not waiting
$l = c( 12, 0, 1, '2026-01-09 10:00:00' ); c( 12, $l, 0, '2026-01-09 11:00:00' );   // last reply has no user id: not waiting
$m = c( 12, 0, 1, '2026-01-10 10:00:00' ); c( 12, $m, 7, '2026-01-10 11:00:00' ); c( 12, $m, 1, '2026-01-10 11:00:00' ); // same second: the later id wins, staff
$n = c( 12, 0, 1, '2026-01-11 10:00:00' ); c( 12, $n, 7, '2026-01-11 11:00:00', '1', 'comment' ); // a reply of another type is not part of the thread
$plain = c( 12, 0, 7, '2026-01-12 10:00:00', '1', 'comment' );                           // a root of another type is not a thread
// Student 20
$o = c( 21, 0, 7, '2026-02-01 10:00:00' ); c( 21, $o, 2, '2026-02-01 11:00:00' ); c( 21, $o, 7, '2026-02-02 09:00:00' );
$p = c( 22, 0, 8, '2026-02-03 10:00:00' );                                       // shared record: counts for 20 and 30
// Student 30
$q = c( 31, 0, 8, '2026-03-01 10:00:00' ); c( 31, $q, 1, '2026-03-01 11:00:00' );
$r = c( 30, 0, 8, '2026-03-02 10:00:00' );
// Student 40 has nothing at all. Student 50 has one staff-only thread.
$s = c( 51, 0, 2, '2026-05-01 10:00:00' );

/* Waiting counts, old against new */
$old = array();
foreach ( $students as $sid ) $old[ $sid ] = old_staff_unread_count( $sid );
check( array( 10 => 3, 20 => 2, 30 => 2, 40 => 0, 50 => 0 ) === $old, 'the seeded data gives the counts it was built for, got ' . json_encode( $old ) );

BFTD_Threads::forget();
$GLOBALS['Q'] = 0;
$new = BFTD_Threads::staff_unread_counts( $students );
$q_batch = $GLOBALS['Q'];
ksort( $new );
check( $old === $new, 'the batch gives every student the same waiting count as the old walk, got ' . json_encode( $new ) );
check( $q_batch <= 5, "the batch is a fixed handful of queries however many threads there are, got $q_batch" );
foreach ( $students as $sid ) {
	BFTD_Threads::forget();
	check( $old[ $sid ] === BFTD_Threads::staff_unread_count( $sid ), "staff_unread_count( $sid ) on its own still agrees" );
}

/* The thread lists in the batch are the same, in the same order. */
BFTD_Threads::forget();
$by = BFTD_Threads::threads_for_students( $students );
foreach ( $students as $sid ) {
	$a1 = array_map( function ( $t ) { return $t->comment_ID; }, BFTD_Threads::threads_for_student( $sid ) );
	$a2 = array_map( function ( $t ) { return $t->comment_ID; }, $by[ $sid ] );
	check( $a1 === $a2, "student $sid has the same threads, newest first, in the batch" );
}

/* Last messages, old against new */
BFTD_Threads::forget();
$all = array();
foreach ( $by as $list ) foreach ( $list as $t ) $all[] = (int) $t->comment_ID;
$all[] = 999999;  // a thread that does not exist
$all[] = $plain;  // a plain comment, not a thread root of ours
$lasts = BFTD_Threads::last_messages( $all );
$same  = true;
foreach ( $all as $tid ) {
	$msgs = BFTD_Threads::messages( $tid );
	$want = $msgs ? end( $msgs ) : null;
	if ( $want !== $lasts[ $tid ] ) { $same = false; echo "      thread $tid differs\n"; }
}
check( $same, 'last_messages() picks the same last message as messages() for every thread, gone or foreign roots included' );
BFTD_Threads::forget();
$lj = BFTD_Threads::last_messages( array( $j ) );
check( $lj[ $j ] === get_comment( $j ), 'an unapproved root still answers for itself, as messages() always did' );

/* Family unread, old against new, with a read map in play */
$GLOBALS['READ'][7] = array( $a => strtotime( '2026-01-01 10:00:00 UTC' ), $d => strtotime( '2026-01-03 10:30:00 UTC' ) );
$GLOBALS['READ'][8] = 'not an array';
foreach ( array( array( 10, 7 ), array( 20, 7 ), array( 30, 8 ), array( 40, 7 ), array( 50, 7 ), array( 10, 1 ) ) as $pair ) {
	list( $sid, $uid ) = $pair;
	BFTD_Threads::forget();
	$want = old_unread_count_for_user( $sid, $uid );
	BFTD_Threads::forget();
	$got = BFTD_Threads::unread_count_for_user( $sid, $uid );
	check( $want === $got, "unread for user $uid on student $sid: old $want, new $got" );
}
$GLOBALS['ME'] = 7;
BFTD_Threads::forget();
check( old_unread_count_for_user( 10, 7 ) === BFTD_Threads::unread_count_for_user( 10 ), 'with no user given it reads the signed-in user, as before' );
$GLOBALS['ME'] = 0;
check( 0 === BFTD_Threads::unread_count_for_user( 10 ), 'signed out, nothing is unread' );

/* The memo answers repeat questions for free, and forgets on a change. */
BFTD_Threads::forget();
BFTD_Threads::staff_unread_counts( $students );
$GLOBALS['Q'] = 0;
BFTD_Threads::staff_unread_counts( $students );
BFTD_Threads::staff_unread_count( 10 );
check( 0 === $GLOBALS['Q'], 'asking again in the same request costs no queries' );

$gen = BFTD_Threads::generation();
$t   = c( 13, $e, 7, '2026-06-01 10:00:00' );   // the family writes again on the draft thread
BFTD_Threads::forget_comment( $t );
check( BFTD_Threads::generation() !== $gen, 'a new message of ours drops the memo' );
check( 4 === BFTD_Threads::staff_unread_count( 10 ), 'and the count drawn afterwards includes it' );

$gen   = BFTD_Threads::generation();
$other = c( 12, 0, 7, '2026-06-02 10:00:00', '1', 'comment' );
BFTD_Threads::forget_comment( $other );
check( BFTD_Threads::generation() === $gen, 'a comment of some other kind leaves the memo alone' );

$GLOBALS['COMMENTS'][ $t ]->comment_approved = '0';   // withdrawn
BFTD_Threads::forget_comment( $t );
check( 3 === BFTD_Threads::staff_unread_count( 10 ), 'withdrawing it takes it back out' );

echo $fail ? "\nFAIL\n" : "\nPASS\n";
exit( $fail ? 1 : 0 );
