<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Reading GoHighLevel (Phase 1 of the integration, 1.173).
 *
 * THE RULES, decided with Karl before any of it was written:
 *
 * Read only. Nothing here sends anything to GoHighLevel except requests to
 * read. The CRM stays the place details are typed; the portal follows.
 *
 * The token lives in wp-config.php as BFTD_GHL_TOKEN, with the location as
 * BFTD_GHL_LOCATION. Not in the database, not on a screen, never sent to a
 * browser, never written to a log.
 *
 * This phase only finds out what is there: which objects the location has,
 * which fields the Students object carries, and whether a student's linked
 * contacts can be reached. It reports which fields hold something, never
 * what they hold, so a child's details do not pass through a settings page.
 * Mapping and syncing come after, against what this found.
 *
 * Phase 4 (1.176) reads each linked student's contacts and staff and offers
 * them as caregivers and tutors here. Still read only: an offer accepted
 * here changes the portal, never GoHighLevel (Karl's choice).
 */
class BFTD_GHL {

	const BASE = 'https://services.leadconnectorhq.com';

	/**
	 * The API version header. GoHighLevel's current docs say v3; most
	 * integrations written before send 2021-07-28. Both are tried, in this
	 * order, and the test reports which one the account answered to.
	 */
	const VERSIONS = array( 'v3', '2021-07-28' );

	const REPORT = 'bftd_ghl_report_';

	/** The last sync: when, who, and what it did to each student. */
	const SYNC_LOG = 'bftd_ghl_sync_log';

	/** The sync's hook. Hourly since 1.176, at Karl's request. */
	const CRON = 'bftd_ghl_hourly';

	/** The nightly hook 1.175 scheduled, cleared on the way to hourly. */
	const OLD_CRON = 'bftd_ghl_nightly';

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'hourly' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_post_bftd_ghl_sync_one', array( __CLASS__, 'sync_one_request' ) );
		// A change made here goes to GoHighLevel when the student is saved (1.180).
		add_action( 'save_post_' . BFTD_CPT::STUDENT, array( __CLASS__, 'on_save' ), 99, 2 );
		// The save's push, if the end of that request did not get to send it.
		add_action( self::PUSH_HOOK, array( __CLASS__, 'push_now' ) );
		add_action( 'add_meta_boxes_' . BFTD_CPT::STUDENT, array( __CLASS__, 'add_box' ) );
		add_action( 'admin_notices', array( __CLASS__, 'offers_notice' ) );
	}

	/** How many caregiver and tutor offers wait for a manager, kept by the sync (1.226.7). */
	const WAITING = 'bftd_ghl_offers_waiting';

	/** Count the offers waiting across every linked student, and keep the number. */
	public static function count_waiting() {
		$n = 0;
		foreach ( array_keys( self::linked_students() ) as $sid ) $n += count( self::offers_for( $sid ) );
		update_option( self::WAITING, $n, false );
		return $n;
	}

	/**
	 * A line at the top of wp-admin when GoHighLevel has people waiting to be
	 * approved (1.226.7), for those who approve them. Reads one stored
	 * number, so it costs nothing on a page with nothing waiting.
	 */
	public static function offers_notice() {
		$n = (int) get_option( self::WAITING, 0 );
		if ( $n < 1 || ! class_exists( 'BFTD_Settings' ) || ! BFTD_Settings::may_edit_text() ) return;
		$url = admin_url( 'admin.php?page=' . BFTD_Settings::PAGE_SLUG . '&tab=family' );
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( sprintf( 1 === $n ? '%d caregiver or tutor from GoHighLevel is waiting for approval.' : '%d caregivers and tutors from GoHighLevel are waiting for approval.', $n ) ),
			esc_url( $url ),
			esc_html__( 'Review them', 'bftd' )
		);
	}

	/**
	 * Every hour while GoHighLevel is connected, and not at all when it is
	 * not: a sync with no token would only fail every hour. A full run is
	 * about one call for the students, plus one for each linked contact and
	 * staff member of the students whose people are due a read (once a day,
	 * or when who they are linked to changes), well inside GoHighLevel's limits.
	 */
	public static function schedule() {
		$old = wp_next_scheduled( self::OLD_CRON );
		if ( $old ) wp_unschedule_event( $old, self::OLD_CRON );

		$next = wp_next_scheduled( self::CRON );
		if ( self::configured() && ! $next ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON );
		} elseif ( ! self::configured() && $next ) {
			wp_unschedule_event( $next, self::CRON );
		}
	}

	public static function hourly() {
		// The sync and the bring-in both need every GoHighLevel student. They
		// are read once, fresh, at the start of the run and shared by the two,
		// instead of the whole list being read twice an hour.
		self::$run_students = false;
		// Only this run may reuse a student's people from an earlier read
		// (Karl: "contact and user lookups daily instead of hourly"); Sync now,
		// Link students and a student's own sync button still read them fresh.
		self::$daily_people = true;
		try {
			self::sync( 0, 'the hourly sync' );
			// Current and pending students come in by themselves (Karl, 1.217.4:
			// "all current or pending students are to be brought in automatically").
			if ( self::configured() ) self::import_missing( true );
		} finally {
			self::$run_students = null;
			self::$daily_people = false;
		}
	}

	/** True only inside the hourly run, where a student's people are read at most daily. */
	private static $daily_people = false;

	/**
	 * The GoHighLevel students read fresh in this hourly run: null outside a
	 * run, false in a run before the first good read, then that read. Only
	 * the hourly run sets it, so every button keeps its own fresh read.
	 */
	private static $run_students = null;

	/**
	 * Students here that are not linked to GoHighLevel, by their name as
	 * compared: lowercase, single spaces. A GoHighLevel student with one of
	 * these names is probably already here, so it is left to be linked by
	 * hand rather than brought in a second time.
	 */
	public static function unlinked_names() {
		$out = array();
		foreach ( get_posts( array( 'post_type' => BFTD_CPT::STUDENT, 'post_status' => array( 'publish', 'draft', 'pending', 'private' ), 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true ) ) as $sid ) {
			if ( '' !== BFTD_CRM::linked( $sid ) ) continue;
			$out[ self::name_key( get_the_title( $sid ) ) ] = (int) $sid;
		}
		unset( $out[''] );
		return $out;
	}

	public static function token() {
		return defined( 'BFTD_GHL_TOKEN' ) ? trim( (string) BFTD_GHL_TOKEN ) : '';
	}

	public static function location() {
		return defined( 'BFTD_GHL_LOCATION' ) ? trim( (string) BFTD_GHL_LOCATION ) : '';
	}

	public static function configured() {
		return '' !== self::token() && '' !== self::location();
	}

	/**
	 * One request. Returns array( code, data, error ). The token goes in a
	 * header and nowhere else.
	 */
	/** Waiting between tries; a test replaces it so the suite does not sleep. */
	public static $pause = null;
	private static function pause( $seconds ) {
		if ( is_callable( self::$pause ) ) { call_user_func( self::$pause, $seconds ); return; }
		sleep( (int) $seconds );
	}

	/**
	 * Limits for a read made while somebody waits on a screen: one try,
	 * given six seconds. A busy or slow GoHighLevel then costs a click a few
	 * seconds at most, instead of a minute of retries; the hourly sync and
	 * the send buttons keep the patient defaults.
	 */
	const QUICK = array( 'timeout' => 6, 'max_tries' => 1, 'breaker' => true );

	/**
	 * Set once a quick read in this request found GoHighLevel down, busy or
	 * failing. A calendar asks once per tutor, so without it an outage cost
	 * a page six seconds for every tutor; with it the rest of that page's
	 * quick reads give up at once, and the page shows what it has. Only
	 * quick reads look at it: the sync and the send buttons always ask.
	 */
	private static $tripped = false;

	/** Forget an earlier failure in this request, for a long-running process or a test. */
	public static function reset_breaker() {
		self::$tripped = false;
	}

	/**
	 * $opts: timeout (seconds per try, 15), max_tries (tries in all when
	 * GoHighLevel says too many, 5) and max_pause (the longest wait between
	 * tries, 10). Left out, every caller gets what it always had.
	 */
	public static function request( $method, $path, $query = array(), $body = null, $version = 'v3', $opts = array() ) {
		$opts      = array_merge( array( 'timeout' => 15, 'max_tries' => 5, 'max_pause' => 10, 'breaker' => false ), (array) $opts );
		$max_tries = max( 1, (int) $opts['max_tries'] );
		$breaker   = ! empty( $opts['breaker'] );
		if ( $breaker && self::$tripped ) return array( 0, null, 'GoHighLevel did not answer a moment ago, so it was not asked again.' );
		if ( 'GET' !== strtoupper( (string) $method ) ) self::wrote( $path, $body );
		$url = self::BASE . $path;
		if ( $query ) $url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $query );

		$args = array(
			'method'  => $method,
			'timeout' => (int) $opts['timeout'],
			'headers' => array(
				'Authorization' => 'Bearer ' . self::token(),
				'Version'       => $version,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode( $body );
		}

		// GoHighLevel allows about a hundred requests every ten seconds. A
		// tutor's schedule is many more, so when it says too many, wait as
		// long as it asks (or a second or two) and try again, up to four
		// times (1.225.2: Laurel's confirm lost appointments to this).
		for ( $try = 0; ; $try++ ) {
			$res = wp_remote_request( $url, $args );
			if ( is_wp_error( $res ) ) {
				if ( $breaker ) self::$tripped = true;
				return array( 0, null, $res->get_error_message() );
			}
			if ( 429 !== (int) wp_remote_retrieve_response_code( $res ) || $try >= $max_tries - 1 ) break;
			$wait = function_exists( 'wp_remote_retrieve_header' ) ? (int) wp_remote_retrieve_header( $res, 'retry-after' ) : 0;
			self::pause( max( 1, min( (int) $opts['max_pause'], $wait ? $wait : 1 + $try ) ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		// Too busy or broken on its side: the next quick read would fare the same.
		if ( $breaker && ( 429 === $code || $code >= 500 ) ) self::$tripped = true;
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$err  = '';
		if ( $code < 200 || $code >= 300 ) {
			$err = is_array( $data ) && isset( $data['message'] )
				? ( is_array( $data['message'] ) ? implode( '; ', $data['message'] ) : (string) $data['message'] )
				: 'HTTP ' . $code;
		}
		return array( $code, $data, $err );
	}

	/**
	 * Something is about to change in GoHighLevel, so any copy read earlier
	 * in this run that it could touch is dropped, and the next question asks
	 * GoHighLevel again, exactly as it did before copies were kept. Dropped
	 * before the change is sent, so even one that fails half way is not
	 * answered from an old copy.
	 */
	private static function wrote( $path, $body ) {
		$path = (string) $path;
		// A student record changed (the search for students is a read, sent as a POST).
		if ( 0 === strpos( $path, '/objects/' ) && false === strpos( $path, '/records/search' ) && is_array( self::$run_students ) ) {
			self::$run_students = false;
		}
		if ( 0 === strpos( $path, '/calendars/' ) && class_exists( 'BFTD_Bookings' ) && method_exists( 'BFTD_Bookings', 'forget' ) ) {
			BFTD_Bookings::forget( $path, $body );
		}
	}

	/**
	 * What a value is, without what it says: "text", "number", "list of 2",
	 * or "empty".
	 */
	public static function shape( $v ) {
		if ( null === $v || '' === $v || array() === $v ) return 'empty';
		if ( is_bool( $v ) ) return 'yes/no';
		if ( is_int( $v ) || is_float( $v ) ) return 'number';
		if ( is_array( $v ) ) {
			$list = array_keys( $v ) === range( 0, count( $v ) - 1 );
			return $list ? 'list of ' . count( $v ) : 'group of ' . count( $v );
		}
		return 'text';
	}

	/** Every key of a record's properties, with only the shape of each value. */
	public static function shapes( $props ) {
		$out = array();
		foreach ( (array) $props as $k => $v ) $out[ (string) $k ] = self::shape( $v );
		ksort( $out );
		return $out;
	}

	/** The object that is most likely the students, by its key or its label. */
	public static function pick_students( $objects ) {
		foreach ( (array) $objects as $o ) {
			$key   = strtolower( (string) ( $o['key'] ?? '' ) );
			$label = strtolower( (string) ( $o['labels']['singular'] ?? '' ) . ' ' . (string) ( $o['labels']['plural'] ?? '' ) );
			if ( empty( $o['standard'] ) && ( false !== strpos( $key, 'student' ) || false !== strpos( $label, 'student' ) ) ) {
				return (string) $o['key'];
			}
		}
		return '';
	}

	/**
	 * The discovery run behind Settings, CRM connection, Test connection.
	 *
	 * Each step is recorded with what was asked (never the token), what came
	 * back, and what it means, so a failure says which permission or which
	 * call is the problem.
	 */
	public static function discover() {
		$r = array(
			'when'    => time(),
			'ok'      => false,
			'version' => '',
			'steps'   => array(),
			'objects' => array(),
			'object'  => '',
			'fields'  => array(),
			'total'   => null,
			'sample'  => array(),
			'links'   => array(),
			'contact' => array(),
		);
		if ( ! self::configured() ) {
			$r['steps'][] = array( 'Read the token', 0, false, 'BFTD_GHL_TOKEN or BFTD_GHL_LOCATION is not set in wp-config.php.' );
			return $r;
		}
		$loc = self::location();

		// 1. The objects on this location, and which API version answers.
		$got     = null;
		$refused = array();
		foreach ( self::VERSIONS as $v ) {
			list( $code, $data, $err ) = self::request( 'GET', '/objects/', array( 'locationId' => $loc ), null, $v );
			if ( '' === $err ) {
				// A version refused before this one answered is a note, not a
				// failure: the connection works, on this version.
				$r['steps'][] = array( 'List objects (Version ' . $v . ')', $code, true,
					$refused ? 'Answered. Refused first: ' . implode( '; ', $refused ) . '.' : 'Answered.' );
				$got = $data; $r['version'] = $v; break;
			}
			$refused[] = 'Version ' . $v . ' (' . $err . ')';
			if ( 401 === $code || 403 === $code || $v === self::VERSIONS[ count( self::VERSIONS ) - 1 ] ) {
				// A permission problem, not a version one, or nothing left to try.
				$r['steps'][] = array( 'List objects (Version ' . $v . ')', $code, false, $err );
				break;
			}
		}
		if ( null === $got ) return $r;
		$ver = $r['version'];

		foreach ( (array) ( $got['objects'] ?? array() ) as $o ) {
			$r['objects'][] = array(
				'label'    => (string) ( $o['labels']['plural'] ?? $o['labels']['singular'] ?? $o['key'] ?? '' ),
				'key'      => (string) ( $o['key'] ?? '' ),
				'standard' => ! empty( $o['standard'] ),
				'display'  => (string) ( $o['primaryDisplayProperty'] ?? '' ),
			);
		}
		$key = self::pick_students( $got['objects'] ?? array() );
		$r['object'] = $key;
		if ( '' === $key ) {
			$r['steps'][] = array( 'Find the Students object', 200, false, 'No custom object with "student" in its name or key.' );
			return $r;
		}

		// 2. Its fields.
		list( $code, $data, $err ) = self::request( 'GET', '/objects/' . rawurlencode( $key ), array( 'locationId' => $loc, 'fetchProperties' => 'true' ), null, $ver );
		$r['steps'][] = array( 'Read the Students fields', $code, '' === $err, '' === $err ? 'Answered.' : $err );
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			$r['fields'][] = array(
				'name' => (string) ( $f['name'] ?? '' ),
				'key'  => (string) ( $f['fieldKey'] ?? '' ),
				'type' => (string) ( $f['dataType'] ?? '' ),
			);
		}

		// 3. One student record, to see how its properties come back.
		$search = array( 'locationId' => $loc, 'page' => 1, 'pageLimit' => 1 );
		list( $code, $data, $err ) = self::request( 'POST', '/objects/' . rawurlencode( $key ) . '/records/search', array(), $search, $ver );
		if ( '' !== $err && 400 === $code ) {
			// The docs mark query and searchAfter as required; try with them.
			$search += array( 'query' => '', 'searchAfter' => array() );
			list( $code, $data, $err ) = self::request( 'POST', '/objects/' . rawurlencode( $key ) . '/records/search', array(), $search, $ver );
		}
		$r['steps'][] = array( 'Read one student record', $code, '' === $err, '' === $err ? 'Answered.' : $err );
		$rec = isset( $data['records'][0] ) ? $data['records'][0] : null;
		$r['total'] = isset( $data['total'] ) ? (int) $data['total'] : null;
		if ( ! $rec ) {
			if ( '' === $err ) $r['steps'][] = array( 'Read one student record', $code, false, 'The Students object has no records yet.' );
			$r['ok'] = '' === $err;
			return $r;
		}
		$r['sample'] = self::shapes( $rec['properties'] ?? array() );

		// 4. The contacts linked to that student.
		list( $code, $data, $err ) = self::request( 'GET', '/associations/relations/' . rawurlencode( (string) $rec['id'] ), array( 'locationId' => $loc, 'skip' => 0, 'limit' => 10 ), null, $ver );
		$r['steps'][] = array( 'Read the student\'s linked contacts', $code, '' === $err, '' === $err ? 'Answered.' : $err );
		$rows = isset( $data['relations'] ) ? $data['relations'] : ( isset( $data[0] ) ? $data : array() );
		$contact_id = '';
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) continue;
			// The student may be either end of a link. What it links TO is
			// the other end: its object, and its record.
			$student_first = (string) ( $row['firstRecordId'] ?? '' ) === (string) $rec['id'];
			$other_obj     = (string) ( $student_first ? ( $row['secondObjectKey'] ?? '' ) : ( $row['firstObjectKey'] ?? '' ) );
			$other_id      = (string) ( $student_first ? ( $row['secondRecordId'] ?? '' ) : ( $row['firstRecordId'] ?? '' ) );
			$r['links'][] = array(
				'with'  => $other_obj,
				// The association's own name (its key, as "student_parent"),
				// which says what the link is. Not a person's detail.
				'label' => (string) ( $row['associationKey'] ?? $row['key'] ?? $row['secondObjectLabel'] ?? '' ),
				'keys'  => implode( ', ', array_keys( $row ) ),
			);
			if ( '' === $contact_id && 'contact' === $other_obj && '' !== $other_id ) $contact_id = $other_id;
		}

		// 5. One of those contacts, to confirm contacts can be read.
		if ( '' !== $contact_id ) {
			list( $code, $data, $err ) = self::request( 'GET', '/contacts/' . rawurlencode( $contact_id ), array(), null, $ver );
			$r['steps'][] = array( 'Read a linked contact', $code, '' === $err, '' === $err ? 'Answered.' : $err );
			$c = isset( $data['contact'] ) && is_array( $data['contact'] ) ? $data['contact'] : array();
			foreach ( array( 'name', 'firstName', 'lastName', 'email', 'phone', 'additionalPhones', 'additionalEmails', 'customFields' ) as $k ) {
				if ( array_key_exists( $k, $c ) ) $r['contact'][ $k ] = self::shape( $c[ $k ] );
			}
		}

		$r['ok'] = true;
		foreach ( $r['steps'] as $s ) if ( ! $s[2] ) $r['ok'] = false;
		return $r;
	}

	/* ------------------------------------------------------------------ */
	/* Phase 2: linking the portal's students to GoHighLevel's (1.174)     */
	/* ------------------------------------------------------------------ */

	/** The Students object, as Phase 1 found it on Karl's account. */
	const STUDENTS = 'custom_objects.students';

	const CACHE = 'bftd_ghl_students';

	/**
	 * Every GoHighLevel student: record id => name and birth date. Read a
	 * hundred at a time, and kept ten minutes so the linking screen does not
	 * ask again on every load. Read only.
	 *
	 * @return array { ok, error, records }
	 */
	public static function students( $fresh = false ) {
		if ( ! $fresh ) {
			$c = get_transient( self::CACHE );
			if ( is_array( $c ) ) return $c;
		}
		// Within the hourly run, the read made at its start is still fresh.
		if ( $fresh && is_array( self::$run_students ) ) return self::$run_students;
		$out = array( 'ok' => false, 'error' => '', 'records' => array() );
		if ( ! self::configured() ) { $out['error'] = 'The GoHighLevel token is not set up.'; return $out; }

		$page  = 1;
		$total = null;
		do {
			$body = array( 'locationId' => self::location(), 'page' => $page, 'pageLimit' => 100 );
			list( $code, $data, $err ) = self::request( 'POST', '/objects/' . rawurlencode( self::STUDENTS ) . '/records/search', array(), $body );
			if ( '' !== $err ) { $out['error'] = $err; return $out; }
			$rows  = (array) ( $data['records'] ?? array() );
			$total = isset( $data['total'] ) ? (int) $data['total'] : count( $rows );
			foreach ( $rows as $rec ) {
				if ( empty( $rec['id'] ) ) continue;
				$p = (array) ( $rec['properties'] ?? array() );
				$out['records'][ (string) $rec['id'] ] = array(
					// Plain text at the door: these reach notices and the log (1.226.7).
					'name'  => sanitize_text_field( is_scalar( $p['student_name'] ?? '' ) ? (string) ( $p['student_name'] ?? '' ) : '' ),
					'birth' => self::birth( $p['birth_date'] ?? '' ),
					'school' => sanitize_text_field( is_scalar( $p['school'] ?? '' ) ? (string) ( $p['school'] ?? '' ) : '' ),   // the third thing matched on (1.182)
					// Everything the record holds, for the sync (1.175).
					'props' => $p,
					// Who it is linked to (1.176): its contacts, and the
					// GoHighLevel users who own or follow it.
					'contacts' => self::contact_ids( $rec['relations'] ?? array() ),
					'staff'    => self::staff_ids( $rec ),
					// When GoHighLevel last changed it, for "the later change wins" (1.180).
					'updated'  => (string) ( $rec['updatedAt'] ?? '' ),
				);
			}
			$page++;
		} while ( $rows && count( $out['records'] ) < $total && $page <= 50 );

		$out['ok'] = true;
		set_transient( self::CACHE, $out, 10 * MINUTE_IN_SECONDS );
		// Only a good read is shared: after a failure the next part of the run asks again, as before.
		if ( $fresh && false === self::$run_students ) self::$run_students = $out;
		return $out;
	}

	/** A birth date as Y-m-d, from a date string or a millisecond stamp. */
	public static function birth( $v ) {
		if ( is_numeric( $v ) && (float) $v > 100000000000 ) return gmdate( 'Y-m-d', (int) ( $v / 1000 ) );
		$v = trim( (string) $v );
		return preg_match( '/^(\d{4}-\d{2}-\d{2})/', $v, $m ) ? $m[1] : '';
	}

	/** A name as it compares: lower case, letters and spaces only, one space between. */
	public static function name_key( $name ) {
		$n = strtolower( remove_accents( (string) $name ) );
		$n = preg_replace( '/[^a-z ]+/', ' ', $n );
		return trim( preg_replace( '/\s+/', ' ', $n ) );
	}

	/**
	 * A suggested GoHighLevel student for each portal student. A suggestion,
	 * never a link: somebody ticks it before anything is saved, because a
	 * wrong link puts one family's details on another child's record.
	 *
	 * Matched in Karl's order (1.182): the name, then the birth date, then
	 * the school. A name is the same, shortened ("Kaine M" for "Kaine
	 * Miller"), or a close spelling. Two birth dates that disagree no longer
	 * rule a pair out, because a birth date typed wrongly here would then
	 * hide the right record; the pair is still offered when the name is the
	 * same or the school agrees, and says the birth dates differ. The best
	 * pairs are taken first, so no record is offered twice, and a record
	 * already linked elsewhere is not offered at all.
	 *
	 * @param array $portal sid => array( name, birth, school )
	 * @param array $ghl    record id => array( name, birth, school )
	 * @param array $taken  record ids already linked
	 * @return array sid => array( record, why )
	 */
	public static function propose( $portal, $ghl, $taken = array() ) {
		$used  = array_fill_keys( array_map( 'strval', (array) $taken ), true );
		$pairs = array();
		$order = 0;
		foreach ( $portal as $sid => $p ) {
			$pk = self::name_key( $p['name'] );
			if ( '' === $pk ) continue;
			foreach ( $ghl as $rid => $g ) {
				$rid = (string) $rid;
				if ( isset( $used[ $rid ] ) ) continue;
				$gk = self::name_key( $g['name'] );
				if ( '' === $gk ) continue;
				if ( $pk === $gk ) {
					$name = 3;
				} elseif ( self::short_name( $pk, $gk ) ) {
					$name = 2;
				} else {
					similar_text( $pk, $gk, $pct );
					$name = ( $pct >= 85 && $pk[0] === $gk[0] ) ? 1 : 0;
				}
				if ( ! $name ) continue;
				$pb = (string) ( $p['birth'] ?? '' );
				$gb = (string) ( $g['birth'] ?? '' );
				$birth  = ( '' === $pb || '' === $gb ) ? 'unknown' : ( $pb === $gb ? 'same' : 'differs' );
				$school = self::same_school( $p['school'] ?? '', $g['school'] ?? '' );
				// A birth date that disagrees is only borne by the same name, or the same school.
				if ( 'differs' === $birth && $name < 3 && 'same' !== $school ) continue;
				$score = $name * 100 + array( 'same' => 20, 'unknown' => 10, 'differs' => 0 )[ $birth ]
					+ array( 'same' => 5, 'unknown' => 2, 'different' => 0 )[ $school ];
				$pairs[] = array( $score, $order++, $sid, $rid, $name, $birth, $school );
			}
		}
		usort( $pairs, function ( $a, $b ) { return $b[0] <=> $a[0] ?: $a[1] <=> $b[1]; } );

		$out = array();
		foreach ( $pairs as $x ) {
			list( , , $sid, $rid, $name, $birth, $school ) = $x;
			if ( isset( $out[ $sid ] ) || isset( $used[ $rid ] ) ) continue;
			$agree = array();
			if ( 'same' === $birth )  $agree[] = 'birth date';
			if ( 'same' === $school ) $agree[] = 'school';
			if ( 3 === $name ) {
				$why = 'Same ' . self::and_list( array_merge( array( 'name' ), $agree ) );
			} else {
				$why = ( 2 === $name ? 'Shortened name' : 'Similar name' ) . ( $agree ? ', same ' . self::and_list( $agree ) : '' );
			}
			if ( 'differs' === $birth ) $why .= '; birth dates differ';
			if ( $name < 3 || 'differs' === $birth ) $why .= ', check it';
			$out[ $sid ] = array( 'record' => $rid, 'why' => $why );
			$used[ $rid ] = true;
		}
		return $out;
	}

	/** "Kaine M" and "Kaine Miller": the same first name, and one last name the start of the other. */
	public static function short_name( $a, $b ) {
		$x = explode( ' ', $a );
		$y = explode( ' ', $b );
		if ( count( $x ) < 2 || count( $y ) < 2 || $x[0] !== $y[0] ) return false;
		$xl = end( $x );
		$yl = end( $y );
		return $xl !== $yl && ( 0 === strpos( $xl, $yl ) || 0 === strpos( $yl, $xl ) );
	}

	/** The words of a school's name that say which school, without "school", "district" and the like. */
	public static function school_words( $s ) {
		$s    = strtolower( remove_accents( (string) $s ) );
		$stop = array( 'school', 'schools', 'district', 'elementary', 'elem', 'high', 'highschool', 'middle', 'secondary', 'academy',
			'the', 'of', 'and', 'sd', 'wa', 'bc', 'ab', 'private', 'public', 'online', 'primary', 'junior', 'senior', 'jr', 'sr', 'k12' );
		$out  = array();
		foreach ( preg_split( '/[^a-z0-9]+/', $s ) as $w ) {
			if ( strlen( $w ) >= 3 && ! in_array( $w, $stop, true ) ) $out[] = $w;
		}
		return array_values( array_unique( $out ) );
	}

	/** Two schools: same, different, or unknown when either is blank. */
	public static function same_school( $a, $b ) {
		$x = self::school_words( $a );
		$y = self::school_words( $b );
		if ( ! $x || ! $y ) return 'unknown';
		return array_intersect( $x, $y ) ? 'same' : 'different';
	}

	/** "name", "name and school", "name, birth date and school". */
	private static function and_list( $words ) {
		$last = array_pop( $words );
		return $words ? implode( ', ', $words ) . ' and ' . $last : $last;
	}

	/* ------------------------------------------------------------------ */
	/* Phase 3: keeping linked students in step (1.175)                    */
	/* ------------------------------------------------------------------ */

	/**
	 * GoHighLevel's Students fields, by the short key a record's properties
	 * use, against the column names the CRM merge already understands
	 * (BFTD_CRM::mapping). Found by the Phase 1 test on Karl's account.
	 */
	public static function property_map() {
		return array(
			'student_name'          => 'Student Name',
			'birth_date'            => 'Birth Date',
			'school'                => 'School',
			'phone'                 => 'Phone',
			'email'                 => 'Email',
			'status'                => 'Status',
			'diagnostic_assessment' => 'Diagnostic Assessment',
			'fromto'                => 'From/To',
		);
	}

	/** One GoHighLevel student as what the CRM merge takes in. */
	public static function to_incoming( $record_id, $props ) {
		$out = array( 'crm_id' => (string) $record_id );
		foreach ( self::property_map() as $short => $column ) {
			if ( ! array_key_exists( $short, (array) $props ) ) continue;
			$v = $props[ $short ];
			if ( is_array( $v ) ) $v = implode( ', ', array_map( 'strval', $v ) );   // an option list
			if ( 'birth_date' === $short ) $v = self::birth( $v ) ?: $v;
			// GoHighLevel's status option, as the portal's own (1.180).
			if ( 'status' === $short && false !== ( $k = array_search( (string) $v, self::STATUS_MAP, true ) ) ) $v = $k;
			$out[ $column ] = $v;
		}
		return $out;
	}

	/** Portal students with a link, as student id => record id. */
	public static function linked_students() {
		$ids = get_posts( array(
			'post_type'      => BFTD_CPT::STUDENT,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( array( 'key' => BFTD_CRM::LINK_KEY, 'compare' => 'EXISTS' ) ),
		) );
		$out = array();
		foreach ( $ids as $sid ) {
			$rid = BFTD_CRM::linked( $sid );
			if ( '' !== $rid ) $out[ (int) $sid ] = $rid;
		}
		return $out;
	}

	/**
	 * Bring every linked student, or one, in step with GoHighLevel.
	 *
	 * Both ways since 1.180 (Karl): each field, status included, ends the
	 * same in both, and where both changed since the last sync the later
	 * change wins (merge()). Then its caregivers from GoHighLevel are added
	 * (auto_add()). Logged.
	 *
	 * @return array the log entry
	 */
	public static function sync( $only = 0, $by = '' ) {
		$log = array(
			'when'  => time(),
			'by'    => '' !== $by ? $by : ( get_current_user_id() ? wp_get_current_user()->display_name : '' ),
			'ok'    => false,
			'error' => '',
			'rows'  => array(),
		);
		$all = self::students( true );
		if ( ! $all['ok'] ) {
			$log['error'] = $all['error'];
			if ( ! $only ) update_option( self::SYNC_LOG, $log, false );
			return $log;
		}

		$defs   = self::field_defs( true );                                // a field added in GoHighLevel arrives here
		$lookup = array( 'contacts' => array(), 'users' => array() );   // each person read once a run
		// A full sync notes the students it checked in one place, once, rather
		// than writing the time on every student every hour (see mark_checked).
		if ( ! $only ) self::$checked = array();
		try {
			foreach ( self::linked_students() as $sid => $rid ) {
				if ( $only && (int) $only !== $sid ) continue;
				$row = array( 'student' => $sid, 'name' => get_the_title( $sid ), 'written' => array(), 'held' => array(), 'missing' => false );
				if ( ! isset( $all['records'][ $rid ] ) ) {
					$row['missing'] = true;           // linked to a record GoHighLevel no longer has
				} else {
					$m = self::merge( $sid, $rid, $all['records'][ $rid ], $defs );
					$row['written'] = $m['written'];
					$row['sent']    = $m['sent'];
					$row['kept']    = $m['kept'];
					if ( '' !== $m['error'] ) $row['error'] = $m['error'];
					// Its caregivers, teachers and staff in GoHighLevel (1.176),
					// the caregivers added by themselves (1.180).
					// In the hourly run a student whose people were read in the last
					// day, and whose list of linked contacts and staff is the same,
					// keeps what was read then: exactly what a read returning the
					// same people would have left. A newly linked person still
					// arrives within the hour; a change to someone's details waits
					// for the daily read.
					if ( ! self::reuse_people( $sid, $all['records'][ $rid ] ) ) {
						$people = self::gather( $all['records'][ $rid ], $lookup );
						self::keep_people( $sid, $people );
						self::note_gathered( $sid, $all['records'][ $rid ] );
					}
					// Offered, never added by itself (owner's decision, 1.226.7). The
					// sync used to make portal accounts for GoHighLevel contacts and
					// link existing accounts by email, so whoever could put an email
					// on a contact there could be given a child's reports here. Each
					// one now waits for a manager on the Caregivers and tutors tab.
					self::quiet_earlier( $sid );
					$row['added']  = array();
					$row['offers'] = count( self::offers_for( $sid ) );
				}
				$log['rows'][] = $row;
			}
			if ( ! $only ) update_option( self::CHECKED, array( 'when' => $log['when'], 'ids' => array_keys( self::$checked ) ), false );
		} finally {
			self::$checked = null;
		}
		$log['ok'] = true;
		if ( ! $only ) update_option( self::SYNC_LOG, $log, false );
		$waiting = 0;
		foreach ( $log['rows'] as $r ) $waiting += (int) ( $r['offers'] ?? 0 );
		if ( ! $only ) update_option( self::WAITING, $waiting, false );
		else self::count_waiting();
		return $log;
	}

	/** GoHighLevel students no student here is linked to: record id => name. */
	public static function unlinked_records() {
		$all = self::students();
		if ( ! $all['ok'] ) return array();
		$taken = array_flip( self::linked_students() );
		$out   = array();
		foreach ( $all['records'] as $rid => $g ) if ( ! isset( $taken[ $rid ] ) ) $out[ $rid ] = $g['name'];
		return $out;
	}

	/** GoHighLevel's statuses that are brought in; a past student, or one with no status, is not (Karl, 1.181). */
	const BRING_IN = array( 'current_student', 'pending' );

	/** A GoHighLevel student's status option, '' when it has none. */
	public static function ghl_status( $g ) {
		$v = $g['props']['status'] ?? '';
		if ( is_array( $v ) ) $v = reset( $v );
		return (string) $v;
	}

	/** GoHighLevel students with no student here that are current or pending: record id => name. */
	public static function to_bring_in( $all = null ) {
		$all = null === $all ? self::students() : $all;
		if ( ! $all['ok'] ) return array();
		$taken = array_flip( self::linked_students() );
		$out   = array();
		foreach ( $all['records'] as $rid => $g ) {
			if ( isset( $taken[ $rid ] ) || ! in_array( self::ghl_status( $g ), self::BRING_IN, true ) ) continue;
			$out[ $rid ] = $g['name'];
		}
		return $out;
	}

	/**
	 * Every current or pending GoHighLevel student with no student here,
	 * made a draft student and linked. Past students, and any with no
	 * status, stay in GoHighLevel only (Karl, 1.181). Every hour since
	 * 1.217.4, and on asking. Drafts, so somebody still decides when each
	 * becomes real; careful skips one named like an unlinked student here.
	 *
	 * @return array( made, skipped )
	 */
	public static function import_missing( $careful = false ) {
		$all = self::students( true );
		if ( ! $all['ok'] ) return array( 0, 0 );
		$want = self::to_bring_in( $all );
		// Brought in by itself each hour since 1.217.4: one with the name of a
		// student here who is not linked yet waits to be linked by hand.
		$here = $careful ? self::unlinked_names() : array();
		$made = 0; $skipped = 0;
		foreach ( $all['records'] as $rid => $g ) {
			if ( ! isset( $want[ $rid ] ) ) continue;
			if ( '' === trim( $g['name'] ) ) { $skipped++; continue; }   // a student needs a name
			if ( isset( $here[ self::name_key( $g['name'] ) ] ) ) { $skipped++; continue; }
			$res = BFTD_CRM::upsert( self::to_incoming( $rid, $g['props'] ?? array() ) );
			if ( is_wp_error( $res ) || empty( $res['created'] ) ) { $skipped++; continue; }
			$made++;
		}
		return array( $made, $skipped );
	}

	/** "Sync from GoHighLevel now" on a student's record. */
	public static function sync_one_request() {
		$sid = isset( $_GET['student'] ) ? absint( $_GET['student'] ) : 0;
		check_admin_referer( 'bftd_ghl_sync_' . $sid );
		if ( ! $sid || ! BFTD_Roles::can_manage() || ! current_user_can( 'edit_post', $sid ) ) {
			wp_die( 'You cannot sync this student.', 403 );
		}
		$log = self::sync( $sid );
		$row = $log['rows'][0] ?? null;
		// Said as the fields are labelled on the screen, not as their keys.
		$say = function ( $keys ) {
			return implode( ', ', array_map( array( __CLASS__, 'label' ), (array) $keys ) );
		};
		if ( ! $log['ok'] )        $msg = 'GoHighLevel did not answer: ' . $log['error'];
		elseif ( ! $row )          $msg = 'This student is not linked to GoHighLevel.';
		elseif ( $row['missing'] ) $msg = 'GoHighLevel no longer has the student this is linked to.';
		else {
			$parts = array();
			if ( $row['written'] )          $parts[] = 'From GoHighLevel: ' . $say( $row['written'] ) . '.';
			if ( ! empty( $row['sent'] ) )  $parts[] = 'Sent to GoHighLevel: ' . $say( $row['sent'] ) . '.';
			if ( ! empty( $row['added'] ) ) $parts[] = 'Added: ' . implode( ', ', $row['added'] ) . '.';
			if ( ! empty( $row['error'] ) ) $parts[] = $row['error'];
			$msg = $parts ? implode( ' ', $parts ) : 'Already the same as GoHighLevel.';
		}
		set_transient( 'bftd_ghl_flash_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( (string) get_edit_post_link( $sid, 'raw' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Phase 4: caregivers, teachers and tutors (1.176)                    */
	/* ------------------------------------------------------------------ */

	/**
	 * What GoHighLevel says about a linked student's people, as of the last
	 * sync: array( when, contacts, staff, staff_error ).
	 */
	const PEOPLE_KEY = '_bftd_ghl_people';

	/** Offers somebody said no to, on the student: "c:<contact>" or "u:<user>". */
	const DISMISSED_KEY = '_bftd_ghl_dismissed';

	/** The tag that marks a caregiver as the family's main contact. */
	const PRIMARY_TAG = 'primary parent';

	/** The contact ids a record is linked to, from the relations its search returns. */
	public static function contact_ids( $relations ) {
		$out = array();
		foreach ( (array) $relations as $r ) {
			if ( ! is_array( $r ) ) continue;
			if ( 'contact' === (string) ( $r['objectKey'] ?? '' ) && '' !== (string) ( $r['recordId'] ?? '' ) ) {
				$out[] = (string) $r['recordId'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The GoHighLevel users on a record: user id => "owner" or "follower". */
	public static function staff_ids( $rec ) {
		$out = array();
		foreach ( (array) ( $rec['followers'] ?? array() ) as $u ) if ( '' !== (string) $u ) $out[ (string) $u ] = 'follower';
		foreach ( (array) ( $rec['owners'] ?? $rec['owner'] ?? array() ) as $u ) if ( '' !== (string) $u ) $out[ (string) $u ] = 'owner';
		return $out;
	}

	/** One contact as the portal keeps it: who they are and how to reach them. */
	public static function shape_contact( $id, $c ) {
		$c    = (array) $c;
		// Plain text from the moment it arrives: these names reach admin
		// notices, the activity log and account names (1.226.7).
		$t    = function ( $v ) { return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : ''; };
		$name = trim( $t( $c['firstName'] ?? '' ) . ' ' . $t( $c['lastName'] ?? '' ) );
		if ( '' === $name ) $name = $t( $c['contactName'] ?? $c['name'] ?? '' );
		$tags = array_map( function ( $x ) { return is_scalar( $x ) ? strtolower( trim( (string) $x ) ) : ''; }, (array) ( $c['tags'] ?? array() ) );
		return array(
			'id'      => sanitize_text_field( (string) $id ),
			'first'   => $t( $c['firstName'] ?? '' ),
			'last'    => $t( $c['lastName'] ?? '' ),
			'name'    => $name,
			'email'   => strtolower( sanitize_email( $t( $c['email'] ?? '' ) ) ),
			'phone'   => $t( $c['phone'] ?? '' ),
			'primary' => in_array( self::PRIMARY_TAG, $tags, true ),
		);
	}

	/** One GoHighLevel user as the portal keeps it. */
	public static function shape_user( $id, $u, $role ) {
		$u    = (array) $u;
		// Plain text from the moment it arrives (1.226.7).
		$t    = function ( $v ) { return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : ''; };
		$name = $t( $u['name'] ?? '' );
		if ( '' === $name ) $name = trim( $t( $u['firstName'] ?? '' ) . ' ' . $t( $u['lastName'] ?? '' ) );
		return array(
			'id'    => sanitize_text_field( (string) $id ),
			'name'  => $name,
			'email' => strtolower( sanitize_email( $t( $u['email'] ?? '' ) ) ),
			'role'  => $role,
		);
	}

	/**
	 * Read a record's contacts and staff from GoHighLevel. Each person is read
	 * once a run however many children they are linked to ($lookup carries
	 * them between students). Read only.
	 */
	public static function gather( $record, &$lookup ) {
		$out = array( 'when' => time(), 'contacts' => array(), 'staff' => array(), 'staff_error' => '', 'error' => '' );
		foreach ( (array) ( $record['contacts'] ?? array() ) as $cid ) {
			if ( ! array_key_exists( $cid, $lookup['contacts'] ) ) {
				list( $code, $data, $err ) = self::request( 'GET', '/contacts/' . rawurlencode( $cid ), array(), null, '2021-07-28' );
				$lookup['contacts'][ $cid ] = '' === $err && isset( $data['contact'] ) ? self::shape_contact( $cid, $data['contact'] ) : null;
				if ( '' !== $err ) $out['error'] = $err;
			}
			if ( $lookup['contacts'][ $cid ] ) $out['contacts'][] = $lookup['contacts'][ $cid ];
		}
		foreach ( (array) ( $record['staff'] ?? array() ) as $uid => $role ) {
			$uid = (string) $uid;
			if ( ! array_key_exists( $uid, $lookup['users'] ) ) {
				list( $code, $data, $err ) = self::request( 'GET', '/users/' . rawurlencode( $uid ), array(), null, '2021-07-28' );
				if ( '' !== $err ) {
					$lookup['users'][ $uid ] = array( 'error' => ( 401 === $code || 403 === $code )
						? 'GoHighLevel will not share its staff accounts with the portal yet. Add the View Users permission (users.readonly) to the portal\'s token.'
						: $err );
				} else {
					$lookup['users'][ $uid ] = self::shape_user( $uid, isset( $data['user'] ) ? $data['user'] : $data, $role );
				}
			}
			$u = $lookup['users'][ $uid ];
			if ( isset( $u['error'] ) ) { $out['staff_error'] = $u['error']; continue; }
			$u['role']      = $role;
			$out['staff'][] = $u;
		}
		// The main contact first, then by name.
		usort( $out['contacts'], function ( $a, $b ) {
			if ( $a['primary'] !== $b['primary'] ) return $a['primary'] ? -1 : 1;
			return strcasecmp( $a['name'], $b['name'] );
		} );
		return $out;
	}

	/**
	 * What the sync found, kept on the student only when it differs from what
	 * is kept already. Its "when" is left out of the comparison: nothing reads
	 * it or shows it, so a write that would change only that time is skipped,
	 * which saves a database write per linked student every hour.
	 */
	private static function keep_people( $sid, $people ) {
		$had = self::people( $sid );
		if ( is_array( $had ) ) {
			$a = $had;    unset( $a['when'] );
			$b = $people; unset( $b['when'] );
			if ( $a === $b ) return;
		}
		update_post_meta( $sid, self::PEOPLE_KEY, $people );
	}

	/**
	 * When a student's people were last read from GoHighLevel, and who its
	 * record was linked to then: array( when, contacts, staff ). Written only
	 * when they are read; PEOPLE_KEY's own "when" cannot say this, because it
	 * is not rewritten when nothing about the people changed.
	 */
	const GATHERED_KEY = '_bftd_ghl_gathered';

	/**
	 * How long the hourly run keeps a student's people before reading them
	 * again: a day, less a few minutes, because the hourly run never starts
	 * at exactly the same second and a read a few seconds short of the day
	 * would otherwise wait for the hour after.
	 */
	const PEOPLE_FOR = 85800;

	/** Who a record is linked to, as compared between reads: its contact ids, sorted, and its staff. */
	private static function linked_ids( $record ) {
		$c = array_map( 'strval', (array) ( $record['contacts'] ?? array() ) );
		sort( $c, SORT_STRING );
		$s = array();
		foreach ( (array) ( $record['staff'] ?? array() ) as $uid => $role ) $s[ (string) $uid ] = (string) $role;
		return array( 'contacts' => $c, 'staff' => $s );
	}

	/**
	 * May the hourly run keep this student's people as last read, without
	 * asking GoHighLevel? Only inside the hourly run, only after a read in
	 * the last day that went through without an error, and only while the
	 * record links the same contacts and the same staff in the same roles.
	 * The staff are compared in order and with their roles because both
	 * come from the record, not the read, and end up in what is kept.
	 */
	private static function reuse_people( $sid, $record ) {
		if ( ! self::$daily_people ) return false;
		$had = self::people( $sid );
		if ( ! is_array( $had ) || '' !== (string) ( $had['error'] ?? '' ) || '' !== (string) ( $had['staff_error'] ?? '' ) ) return false;
		$g = get_post_meta( $sid, self::GATHERED_KEY, true );
		if ( ! is_array( $g ) || empty( $g['when'] ) ) return false;
		if ( time() - (int) $g['when'] >= self::PEOPLE_FOR ) return false;
		$now = self::linked_ids( $record );
		return $now['contacts'] === ( $g['contacts'] ?? null ) && $now['staff'] === ( $g['staff'] ?? null );
	}

	/** Note that this student's people were just read, and who its record linked to. */
	private static function note_gathered( $sid, $record ) {
		update_post_meta( $sid, self::GATHERED_KEY, array( 'when' => time() ) + self::linked_ids( $record ) );
	}

	/** The last full sync's time and the students it checked: array( when, ids ). */
	const CHECKED = 'bftd_ghl_checked';

	/** The students checked so far in a full sync, as id => true; null outside one. */
	private static $checked = null;

	/**
	 * "Last checked" on a student's record (1.182). A full sync collects the
	 * students it checks and keeps them, with the time, in one option at the
	 * end; a single student's sync, or a merge on its own, keeps the time on
	 * the student as before. BFTD_CRM::last_synced reads both.
	 */
	private static function mark_checked( $sid ) {
		if ( is_array( self::$checked ) ) { self::$checked[ (int) $sid ] = true; return; }
		update_post_meta( $sid, BFTD_CRM::SYNCED_KEY, time() );
	}

	/** When the last full sync checked this student, or 0. */
	public static function checked_at( $sid ) {
		$c = get_option( self::CHECKED );
		if ( ! is_array( $c ) || empty( $c['ids'] ) ) return 0;
		return in_array( (int) $sid, array_map( 'intval', (array) $c['ids'] ), true ) ? (int) ( $c['when'] ?? 0 ) : 0;
	}

	/** What the last sync found for a student, or null before the first one. */
	public static function people( $sid ) {
		$p = get_post_meta( $sid, self::PEOPLE_KEY, true );
		return is_array( $p ) ? $p : null;
	}

	public static function dismissed( $sid ) {
		$d = get_post_meta( $sid, self::DISMISSED_KEY, true );
		return is_array( $d ) ? $d : array();
	}

	/** Portal accounts by email, lower case: email => user id. */
	public static function accounts_by_email( $emails ) {
		$out = array();
		foreach ( array_unique( array_filter( (array) $emails ) ) as $e ) {
			$u = get_user_by( 'email', $e );
			if ( $u ) $out[ strtolower( $e ) ] = (int) $u->ID;
		}
		return $out;
	}

	/**
	 * What to offer for one student, worked out from what GoHighLevel has and
	 * what the portal already has. Pure: everything it needs is passed in.
	 *
	 * Each offer is one of:
	 *   link    a caregiver with a portal account who is not on this student
	 *   create  a caregiver with no portal account yet (needs an email)
	 *   assign  a GoHighLevel staff member whose portal account is staff,
	 *           not yet a tutor on this student
	 * and "notes" says what could not be offered, and why.
	 *
	 * @param array $people   as gather() returns
	 * @param array $have     array( clients => ids, staff => ids, primary => id )
	 * @param array $accounts email => array( id, staff ) for portal accounts
	 * @param array $no       dismissed keys
	 */
	public static function offers( $people, $have, $accounts, $no = array() ) {
		$offers = array(); $notes = array();
		$no      = array_fill_keys( (array) $no, true );
		$clients = array_map( 'intval', (array) ( $have['clients'] ?? array() ) );
		$staff   = array_map( 'intval', (array) ( $have['staff'] ?? array() ) );
		$primary = (int) ( $have['primary'] ?? 0 );
		$seen    = array();

		foreach ( (array) ( $people['contacts'] ?? array() ) as $c ) {
			$key = 'c:' . $c['id'];
			if ( isset( $no[ $key ] ) ) continue;
			$label = '' !== $c['name'] ? $c['name'] : 'A contact with no name';
			if ( '' === $c['email'] ) { $notes[] = $label . ' has no email in GoHighLevel, so cannot be given a portal account.'; continue; }
			if ( isset( $seen[ $c['email'] ] ) ) continue;               // two contacts, one email
			$seen[ $c['email'] ] = true;
			$acct = $accounts[ $c['email'] ] ?? null;
			$make_primary = $c['primary'] && ! $primary;
			if ( $acct ) {
				if ( in_array( (int) $acct['id'], $clients, true ) ) continue;   // already a caregiver here
				if ( ! empty( $acct['staff'] ) ) { $notes[] = $label . ' has a staff account, so is not offered as a caregiver.'; continue; }
				$offers[] = array( 'key' => $key, 'kind' => 'link', 'name' => $label, 'email' => $c['email'], 'user' => (int) $acct['id'], 'primary' => $make_primary, 'contact' => $c );
			} else {
				$offers[] = array( 'key' => $key, 'kind' => 'create', 'name' => $label, 'email' => $c['email'], 'user' => 0, 'primary' => $make_primary, 'contact' => $c );
			}
		}
		foreach ( (array) ( $people['staff'] ?? array() ) as $u ) {
			$key = 'u:' . $u['id'];
			if ( isset( $no[ $key ] ) ) continue;
			$label = '' !== $u['name'] ? $u['name'] : 'A GoHighLevel user';
			$acct  = '' !== $u['email'] ? ( $accounts[ $u['email'] ] ?? null ) : null;
			if ( ! $acct ) { $notes[] = $label . ' (' . $u['role'] . ' in GoHighLevel) has no staff account here with the same email.'; continue; }
			if ( empty( $acct['staff'] ) ) { $notes[] = $label . '\'s account here is not a staff account, so cannot be a tutor.'; continue; }
			if ( in_array( (int) $acct['id'], $staff, true ) ) continue;    // already their tutor
			$offers[] = array( 'key' => $key, 'kind' => 'assign', 'name' => $label, 'email' => $u['email'], 'user' => (int) $acct['id'], 'primary' => false, 'role' => $u['role'] );
		}
		return array( 'offers' => $offers, 'notes' => array_values( array_unique( $notes ) ) );
	}

	/** The offers for one portal student, from what the last sync stored. */
	public static function offers_for( $sid, $with_notes = false ) {
		$people = self::people( $sid );
		if ( ! $people ) return $with_notes ? array( 'offers' => array(), 'notes' => array() ) : array();
		$emails = array();
		foreach ( (array) $people['contacts'] as $c ) $emails[] = $c['email'];
		foreach ( (array) $people['staff'] as $u ) $emails[] = $u['email'];
		$accounts = array();
		foreach ( self::accounts_by_email( $emails ) as $e => $uid ) {
			$accounts[ $e ] = array( 'id' => $uid, 'staff' => BFTD_Roles::is_staff( $uid ) );
		}
		$r = self::offers( $people, array(
			'clients' => BFTD_CPT::client_ids( $sid ),
			'staff'   => BFTD_CPT::staff_ids( $sid ),
			'primary' => BFTD_CPT::primary_client_id( $sid ),
		), $accounts, self::dismissed( $sid ) );
		return $with_notes ? $r : $r['offers'];
	}

	/**
	 * A portal account for a GoHighLevel contact, made quietly: a family
	 * account with a random password and no email. Somebody here sends the
	 * welcome when the family is ready for it (Karl, 1.176).
	 *
	 * @return int|WP_Error the new user id
	 */
	public static function create_client( $contact ) {
		$email = sanitize_email( (string) $contact['email'] );
		if ( ! is_email( $email ) ) return new WP_Error( 'bftd_email', 'not a usable email' );
		if ( email_exists( $email ) ) return new WP_Error( 'bftd_taken', 'that email already has an account' );
		$login = sanitize_user( strtok( $email, '@' ), true );
		if ( '' === $login ) $login = 'family';
		$base = $login; $n = 2;
		while ( username_exists( $login ) ) $login = $base . $n++;
		$name = '' !== trim( (string) $contact['name'] ) ? (string) $contact['name'] : $email;
		return wp_insert_user( array(
			'user_login'   => $login,
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 24, true, true ),
			'first_name'   => (string) ( $contact['first'] ?? '' ),
			'last_name'    => (string) ( $contact['last'] ?? '' ),
			'display_name' => $name,
			'role'         => BFTD_Roles::CLIENT_ROLE,
		) );
	}

	/**
	 * Carry out the offers somebody ticked for one student. Each key is
	 * checked against the offers worked out now, so only something actually
	 * on offer is done. Nothing is emailed: a caregiver's welcome is sent
	 * from here by a person, when the family is ready.
	 *
	 * @return array( done => labels, failed => labels )
	 */
	public static function accept( $sid, $keys ) {
		$done = array(); $failed = array();
		$by   = array();
		foreach ( self::offers_for( $sid ) as $o ) $by[ $o['key'] ] = $o;
		$student = get_the_title( $sid );
		foreach ( (array) $keys as $key ) {
			if ( ! isset( $by[ $key ] ) ) continue;
			$o   = $by[ $key ];
			$uid = (int) $o['user'];
			if ( 'create' === $o['kind'] ) {
				$uid = self::create_client( $o['contact'] );
				if ( is_wp_error( $uid ) ) { $failed[] = $o['name'] . ' (' . $uid->get_error_message() . ')'; continue; }
				BFTD_Audit::log( 'client_created', array( 'post_id' => $sid, 'student_id' => $sid,
					'summary' => 'A portal account was made for ' . $o['name'] . ' from GoHighLevel. No email was sent.' ) );
			}
			if ( 'assign' === $o['kind'] ) {
				add_post_meta( $sid, BFTD_CPT::STAFF_KEY, $uid );
				self::remember_added( $sid, $key );
				BFTD_Audit::log( 'staff_assigned', array( 'post_id' => $sid, 'student_id' => $sid,
					'summary' => 'Tutor ' . $o['name'] . ' was given access to ' . $student . ', from GoHighLevel.' ) );
				if ( class_exists( 'BFTD_Notices' ) ) BFTD_Notices::add( $uid, 'system', $sid, $sid, '', 'You have been assigned ' . $student, '' );
				$done[] = $o['name'] . ' as a tutor';
				continue;
			}
			add_post_meta( $sid, BFTD_CPT::CLIENT_KEY, $uid );
			self::remember_added( $sid, $key );
			// Quiet now and later: publishing the student does not welcome them (1.185).
			if ( class_exists( 'BFTD_Change_Notify' ) ) update_user_meta( $uid, BFTD_Change_Notify::quiet_key( $sid ), time() );
			BFTD_Audit::log( 'client_linked', array( 'post_id' => $sid, 'student_id' => $sid,
				'summary' => 'Caregiver ' . $o['name'] . ' was given access to ' . $student . ', from GoHighLevel.' ) );
			if ( $o['primary'] && ! BFTD_CPT::primary_client_id( $sid ) ) {
				update_post_meta( $sid, BFTD_CPT::PRIMARY_KEY, $uid );
				BFTD_Audit::log( 'client_linked', array( 'post_id' => $sid, 'student_id' => $sid,
					'summary' => $o['name'] . ' is now the client for ' . $student . '.' ) );
			}
			$done[] = $o['name'] . ( 'create' === $o['kind'] ? ' (new account)' : '' ) . ( $o['primary'] ? ' as the client' : ' as a caregiver' );
		}
		return array( 'done' => $done, 'failed' => $failed );
	}

	/** "Not this one": the offer stays out of the list until somebody brings it back. */
	public static function dismiss( $sid, $keys ) {
		$have = self::dismissed( $sid );
		foreach ( (array) $keys as $k ) {
			$k = (string) $k;
			if ( preg_match( '/^[cu]:[A-Za-z0-9_-]+$/', $k ) && ! in_array( $k, $have, true ) ) $have[] = $k;
		}
		update_post_meta( $sid, self::DISMISSED_KEY, $have );
	}

	/* ------------------------------------------------------------------ */
	/* Phase 5: caregivers added by themselves, every field both ways     */
	/* (1.180)                                                             */
	/* ------------------------------------------------------------------ */

	/** The portal's status => GoHighLevel's option: one status, kept the same in both. */
	const STATUS_MAP = array( 'prospect' => 'pending', 'active' => 'current_student', 'past' => 'past_student' );

	/** Per student, per field: what each side held when they last agreed. */
	const SHADOW_KEY = '_bftd_ghl_shadow';

	/** Per student, per field: when it was last changed here. */
	const EDITED_KEY = '_bftd_ghl_edited';

	/** Per student: the last change GoHighLevel would not take. */
	const PUSH_ERROR = '_bftd_ghl_push_error';

	/** Per student: the people from GoHighLevel already added once. */
	const ADDED_KEY = '_bftd_ghl_added';

	/** A GoHighLevel field the portal has no place of its own for, kept on the student under this. */
	const EXTRA_PREFIX = '_bftd_ghl_f_';

	/** Every GoHighLevel Students field, as last read. */
	const FIELDS = 'bftd_ghl_fields';

	/** Kinds of field that hold a file, which a form here cannot change. */
	const UNSYNCED_TYPES = array( 'FILE_UPLOAD', 'SIGNATURE' );

	/** Set while GoHighLevel's values are being written here, so they are not sent straight back. */
	private static $pulling = false;

	/** The eight fields the portal has its own place for, labelled as people read them. */
	public static function fixed_fields() {
		return array(
			'student_name'          => 'Student name',
			'birth_date'            => 'Birth date',
			'school'                => 'School',
			'phone'                 => 'Phone',
			'email'                 => 'Email',
			'status'                => 'Status',
			'diagnostic_assessment' => 'Diagnostic assessment',
			'fromto'                => 'Attending from and to',
		);
	}

	/**
	 * Every field GoHighLevel's Students object has: short key => array(
	 * label, type, options ). Read again at each sync, so one added there
	 * arrives here within the hour; kept otherwise.
	 */
	public static function field_defs( $fresh = false ) {
		$have = get_option( self::FIELDS );
		if ( ! $fresh && is_array( $have ) ) return $have;
		if ( ! self::configured() ) return is_array( $have ) ? $have : array();
		list( , $data, $err ) = self::request( 'GET', '/objects/' . rawurlencode( self::STUDENTS ), array( 'locationId' => self::location(), 'fetchProperties' => 'true' ) );
		if ( '' !== $err || empty( $data['fields'] ) ) return is_array( $have ) ? $have : array();
		$out = array();
		foreach ( (array) $data['fields'] as $f ) {
			$short = preg_replace( '/^' . preg_quote( self::STUDENTS, '/' ) . '\./', '', (string) ( $f['fieldKey'] ?? '' ) );
			if ( ! preg_match( '/^[a-z0-9_]+$/', $short ) ) continue;
			$opts = array();
			foreach ( (array) ( $f['options'] ?? array() ) as $o ) {
				if ( is_array( $o ) && isset( $o['key'] ) ) $opts[ (string) $o['key'] ] = sanitize_text_field( (string) ( $o['label'] ?? $o['key'] ) );
			}
			$out[ $short ] = array(
				'label'   => sanitize_text_field( (string) ( $f['name'] ?? $short ) ),
				'type'    => strtoupper( (string) ( $f['dataType'] ?? 'TEXT' ) ),
				'options' => $opts,
			);
		}
		update_option( self::FIELDS, $out, false );
		return $out;
	}

	/** GoHighLevel's fields beyond the eight: added to the student by themselves. */
	public static function extra_fields( $defs = null ) {
		$defs = null === $defs ? self::field_defs() : $defs;
		return array_diff_key( (array) $defs, self::fixed_fields() );
	}

	/** Every field kept the same both ways: short key => GoHighLevel type. */
	public static function sync_keys( $defs ) {
		$out = array();
		foreach ( self::fixed_fields() as $k => $l ) $out[ $k ] = $defs[ $k ]['type'] ?? ( 'birth_date' === $k ? 'DATE' : 'TEXT' );
		foreach ( self::extra_fields( $defs ) as $k => $d ) {
			if ( ! in_array( $d['type'], self::UNSYNCED_TYPES, true ) ) $out[ $k ] = $d['type'];
		}
		return $out;
	}

	public static function label( $short ) {
		$fixed = self::fixed_fields();
		if ( isset( $fixed[ $short ] ) ) return $fixed[ $short ];
		$defs = self::field_defs();
		return isset( $defs[ $short ]['label'] ) ? $defs[ $short ]['label'] : (string) $short;
	}

	/** A date written as a date, "2023-03-12" or "Mar 12, 2023", as a timestamp; anything else, false. */
	public static function date_ts( $v ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) || preg_match( '/^[A-Za-z]{3,}\.?\s+\d{1,2},?\s+\d{4}$/', $v ) ) {
			$ts = strtotime( str_replace( '.', '', $v ) . ' 12:00:00 UTC' );
			return $ts ? $ts : false;
		}
		return false;
	}

	/** Attending from and to as "2022-Apr END 2023-Jun", the way GoHighLevel has always held it. */
	public static function span( $from, $to ) {
		$m = function ( $d ) { $ts = self::date_ts( $d ); return $ts ? gmdate( 'Y-M', $ts ) : ''; };
		$f = $m( $from );
		$t = $m( $to );
		if ( '' === $t ) return $f;
		return trim( $f . ' END ' . $t );
	}

	/**
	 * A phone number as GoHighLevel's Phone fields take it, "+17786758433"
	 * (1.183: it refused "(778) 675-8433"). Ten digits are taken as North
	 * American; anything that cannot be read as a number is left as typed.
	 */
	public static function phone( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) return '';
		$d = preg_replace( '/\D+/', '', $v );
		if ( 0 === strpos( $v, '+' ) && strlen( $d ) >= 8 ) return '+' . $d;
		if ( 10 === strlen( $d ) ) return '+1' . $d;
		if ( 11 === strlen( $d ) && '1' === $d[0] ) return '+' . $d;
		return $v;
	}

	/** A GoHighLevel value as it compares with the portal's. */
	public static function canon( $short, $raw, $type = '' ) {
		if ( is_array( $raw ) ) $raw = implode( ', ', array_map( 'strval', $raw ) );
		$raw = trim( (string) $raw );
		if ( '' === $raw ) return '';
		if ( 'birth_date' === $short || 'DATE' === $type ) return self::birth( $raw ) ?: $raw;
		if ( 'phone' === $short || 'PHONE' === $type ) return self::phone( $raw );
		if ( 'diagnostic_assessment' === $short ) {
			$ts = self::date_ts( $raw );
			return $ts ? gmdate( 'M j, Y', $ts ) : $raw;    // "2023-2024" stays as GoHighLevel wrote it
		}
		return $raw;
	}

	/** The portal's value for one GoHighLevel field, as GoHighLevel would hold it. */
	public static function here( $sid, $short, $type = '' ) {
		switch ( $short ) {
			case 'student_name':
				return trim( (string) get_post_field( 'post_title', $sid ) );
			case 'status':
				$s = (string) BFTD_Fields::get( $sid, 'student', 'status' );
				return isset( self::STATUS_MAP[ $s ] ) ? self::STATUS_MAP[ $s ] : '';
			case 'diagnostic_assessment':
				$ts = self::date_ts( BFTD_CPT::diagnostic_on( $sid ) );
				return $ts ? gmdate( 'M j, Y', $ts ) : '';
			case 'fromto':
				return self::span( BFTD_Fields::get( $sid, 'student', 'attend_from' ), BFTD_Fields::get( $sid, 'student', 'attend_to' ) );
			case 'phone':
				// Compared, and sent, as GoHighLevel holds it (1.183).
				return self::phone( BFTD_Fields::get( $sid, 'student', 'phone' ) );
			case 'birth_date':
			case 'school':
			case 'email':
				return trim( (string) BFTD_Fields::get( $sid, 'student', $short ) );
		}
		return self::canon( $short, get_post_meta( $sid, self::EXTRA_PREFIX . $short, true ), $type );
	}

	/**
	 * GoHighLevel's value written here. False when it cannot be: a status
	 * the portal has no word for, or a date written as words that are not
	 * a date ("2023-2024"), which is left as it is on both sides.
	 */
	public static function put_here( $sid, $short, $g, $type = '' ) {
		self::$pulling = true;
		$ok = false;
		switch ( $short ) {
			case 'student_name':
				if ( '' !== $g ) $ok = ! is_wp_error( wp_update_post( array( 'ID' => $sid, 'post_title' => $g ), true ) );
				break;
			case 'status':
				$k = array_search( $g, self::STATUS_MAP, true );
				if ( false !== $k ) { BFTD_Fields::set( $sid, 'student', 'status', $k ); $ok = true; }
				break;
			case 'diagnostic_assessment':
				$ts = self::date_ts( $g );
				if ( $ts || '' === $g ) { BFTD_Fields::set( $sid, 'student', 'diagnostic_on', $ts ? gmdate( 'Y-m-d', $ts ) : '' ); $ok = true; }
				break;
			case 'fromto':
				$sp = BFTD_CRM::split_span( $g );
				if ( '' === $g || '' !== $sp['from'] || '' !== $sp['to'] ) {
					// A start linked to an appointment comes from the Calendar, not from here (1.217).
					if ( ! class_exists( 'BFTD_Start_Appt' ) || '' === BFTD_Start_Appt::key_of( $sid ) ) BFTD_Fields::set( $sid, 'student', 'attend_from', $sp['from'] );
					BFTD_Fields::set( $sid, 'student', 'attend_to', $sp['to'] );
					$ok = true;
				}
				break;
			case 'birth_date':
				$v = self::birth( $g );
				if ( '' !== $v || '' === $g ) { BFTD_Fields::set( $sid, 'student', 'birth_date', $v ); $ok = true; }
				break;
			case 'school':
				BFTD_Fields::set( $sid, 'student', 'school', sanitize_text_field( $g ) );
				// Linked to the school list, without sending it straight back (1.212).
				if ( class_exists( 'BFTD_Schools' ) ) BFTD_Schools::resolve_student( $sid, '', false );
				$ok = true;
				break;
			case 'phone':
			case 'email':
				BFTD_Fields::set( $sid, 'student', $short, sanitize_text_field( $g ) );
				$ok = true;
				break;
			default:
				update_post_meta( $sid, self::EXTRA_PREFIX . $short, sanitize_textarea_field( $g ) );
				$ok = true;
		}
		self::$pulling = false;
		return $ok;
	}

	/** The portal's value as GoHighLevel's API takes it. */
	public static function to_api( $short, $h, $type = '' ) {
		if ( 'birth_date' === $short || 'DATE' === $type ) return '' === $h ? null : $h;
		if ( in_array( $type, array( 'MULTIPLE_OPTIONS', 'CHECKBOX' ), true ) ) return '' === $h ? array() : array_map( 'trim', explode( ',', $h ) );
		if ( in_array( $type, array( 'NUMERICAL', 'MONETORY' ), true ) && is_numeric( $h ) ) return $h + 0;
		return $h;
	}

	/**
	 * One linked student and its GoHighLevel record, made the same.
	 *
	 * Field by field, against what both held when they last agreed: the
	 * side that changed since is copied to the other; where both changed,
	 * the later change wins (Karl, 1.180), this side's time being when it
	 * was saved here and GoHighLevel's when the record was last changed.
	 * The first time, before there is anything to compare with, what
	 * GoHighLevel has stands and only its blanks are filled from here, so
	 * linking never overwrites what the practice already keeps there.
	 *
	 * @return array( written, sent, kept, error )
	 */
	public static function merge( $sid, $rid, $rec, $defs ) {
		$props  = (array) ( $rec['props'] ?? array() );
		$shadow = get_post_meta( $sid, self::SHADOW_KEY, true );
		$shadow = is_array( $shadow ) ? $shadow : array();
		$edited = get_post_meta( $sid, self::EDITED_KEY, true );
		$edited = is_array( $edited ) ? $edited : array();
		$theirs = ! empty( $rec['updated'] ) ? (int) strtotime( (string) $rec['updated'] ) : 0;
		$out    = array( 'written' => array(), 'sent' => array(), 'kept' => array(), 'error' => '' );
		$push   = array();

		foreach ( self::sync_keys( $defs ) as $short => $type ) {
			$g = self::canon( $short, $props[ $short ] ?? '', $type );
			$h = self::here( $sid, $short, $type );
			if ( $g === $h ) { $shadow[ $short ] = array( 'ghl' => $g, 'here' => $h ); continue; }
			$s = $shadow[ $short ] ?? null;
			if ( ! is_array( $s ) ) {
				$win = '' !== $g ? 'ghl' : 'here';
			} else {
				$gc = $g !== $s['ghl'];
				$hc = $h !== $s['here'];
				if ( ! $gc && ! $hc ) continue;       // a difference already settled
				if ( $gc && $hc ) $win = (int) ( $edited[ $short ] ?? 0 ) > $theirs ? 'here' : 'ghl';
				else $win = $gc ? 'ghl' : 'here';
			}
			if ( 'ghl' === $win ) {
				if ( self::put_here( $sid, $short, $g, $type ) ) $out['written'][] = $short;
				else $out['kept'][] = $short;
				$shadow[ $short ] = array( 'ghl' => $g, 'here' => self::here( $sid, $short, $type ) );
			} else {
				$push[ $short ] = $h;
			}
		}
		update_post_meta( $sid, self::SHADOW_KEY, $shadow );
		// "Last checked" on the student's record (1.182: it said never).
		self::mark_checked( $sid );

		if ( $out['written'] ) {
			BFTD_Audit::log( 'crm_synced', array( 'post_id' => $sid, 'student_id' => $sid,
				'summary' => 'From GoHighLevel: ' . implode( ', ', array_map( array( __CLASS__, 'label' ), $out['written'] ) ) . '.' ) );
		}
		if ( $push ) {
			$out['error'] = self::push( $sid, $rid, $push, $defs );
			if ( '' === $out['error'] ) $out['sent'] = array_keys( $push );
		}
		return $out;
	}

	/**
	 * Fields changed here, sent to the GoHighLevel record. The only thing
	 * the portal writes to GoHighLevel: a linked student's own fields.
	 *
	 * @return string '' when GoHighLevel took it, else why not
	 */
	public static function push( $sid, $rid, $values, $defs = null ) {
		$defs  = null === $defs ? self::field_defs() : $defs;
		$props = array();
		foreach ( $values as $short => $h ) $props[ $short ] = self::to_api( $short, $h, $defs[ $short ]['type'] ?? '' );
		list( $code, , $err ) = self::request( 'PUT', '/objects/' . rawurlencode( self::STUDENTS ) . '/records/' . rawurlencode( $rid ),
			array( 'locationId' => self::location() ), array( 'properties' => $props ) );
		if ( '' !== $err ) {
			$say = ( 401 === (int) $code || 403 === (int) $code )
				? 'GoHighLevel would not let the portal change its students. The private integration needs permission to edit custom object records (objects/record.write).'
				: 'GoHighLevel did not take the change: ' . $err;
			update_post_meta( $sid, self::PUSH_ERROR, array( 'when' => time(), 'error' => $say ) );
			return $say;
		}
		delete_post_meta( $sid, self::PUSH_ERROR );
		$shadow = get_post_meta( $sid, self::SHADOW_KEY, true );
		$shadow = is_array( $shadow ) ? $shadow : array();
		foreach ( $values as $short => $h ) $shadow[ $short ] = array( 'ghl' => $h, 'here' => $h );
		update_post_meta( $sid, self::SHADOW_KEY, $shadow );
		delete_transient( self::CACHE );
		BFTD_Audit::log( 'crm_sent', array( 'post_id' => $sid, 'student_id' => $sid,
			'summary' => 'Sent to GoHighLevel: ' . implode( ', ', array_map( array( __CLASS__, 'label' ), array_keys( $values ) ) ) . '.' ) );
		return '';
	}

	/** A student saved here: its extra fields kept, and what changed sent to GoHighLevel. */
	public static function on_save( $sid, $post ) {
		if ( self::$pulling || wp_is_post_revision( $sid ) || wp_is_post_autosave( $sid ) ) return;
		if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) return;
		self::save_extras( $sid );
		if ( ! self::configured() ) return;
		$rid = BFTD_CRM::linked( $sid );
		if ( '' !== $rid ) self::send_changes( $sid, $rid );
	}

	/** The safety net's hook: a push the end of the request did not get to runs here instead. */
	const PUSH_HOOK = 'bftd_ghl_push';

	/** One push per student at a time; the student's id is added to this. */
	const PUSH_LOCK = 'bftd_ghl_pushing_';

	/** Students whose changes go to GoHighLevel once the page has gone to the browser. */
	private static $queued = array();

	/** Whether the end-of-request run has been hooked in this request. */
	private static $hooked = false;

	/**
	 * Each field that differs from what both sides last agreed, sent to
	 * GoHighLevel. Before the first sync there is nothing agreed; the sync
	 * settles it.
	 *
	 * The time each field changed is kept now, at the save, so "the later
	 * change wins" still goes by when the person saved. The sending itself
	 * waits for the end of the request, after the page has gone back to the
	 * browser, so saving a student never waits on GoHighLevel. A push that
	 * fails still leaves its warning on the student's CRM box.
	 *
	 * @return string always '': the answer comes after the page is sent
	 */
	public static function send_changes( $sid, $rid ) {
		if ( self::$pulling ) return '';
		$shadow = get_post_meta( $sid, self::SHADOW_KEY, true );
		if ( ! is_array( $shadow ) || ! $shadow ) return '';
		// The fields as last read, never a fresh read: a save makes no call to GoHighLevel.
		$defs = get_option( self::FIELDS );
		$push = self::changed( $sid, $shadow, is_array( $defs ) ? $defs : array() );
		if ( ! $push ) return '';
		$edited = get_post_meta( $sid, self::EDITED_KEY, true );
		$edited = is_array( $edited ) ? $edited : array();
		foreach ( array_keys( $push ) as $short ) $edited[ $short ] = time();
		update_post_meta( $sid, self::EDITED_KEY, $edited );
		self::queue_push( $sid );
		return '';
	}

	/** Field => value here, for each synced field that differs from what both sides last agreed. */
	private static function changed( $sid, $shadow, $defs ) {
		$out = array();
		foreach ( self::sync_keys( $defs ) as $short => $type ) {
			if ( ! isset( $shadow[ $short ] ) ) continue;
			$h = self::here( $sid, $short, $type );
			if ( $h === $shadow[ $short ]['here'] ) continue;
			$out[ $short ] = $h;
		}
		return $out;
	}

	/**
	 * The student's changes, to go at the end of this request. A cron
	 * event a minute out is the safety net, for a request that ends before
	 * it gets there; a push that runs takes it away again.
	 */
	public static function queue_push( $sid ) {
		$sid = (int) $sid;
		if ( ! $sid || self::$pulling ) return;
		self::$queued[ $sid ] = true;
		if ( ! self::$hooked ) {
			// Late, after WordPress has flushed the page out of its buffers.
			add_action( 'shutdown', array( __CLASS__, 'at_shutdown' ), 100 );
			self::$hooked = true;
		}
		self::schedule_push( $sid );
	}

	/** At the end of the request: the page is handed to the browser first, then the pushes run. */
	public static function at_shutdown() {
		if ( ! self::$queued ) return;
		// PHP-FPM sends the response and closes the connection here, so
		// the person's redirect is not held up by GoHighLevel. Without it
		// (the command line, mod_php) the pushes still run, just before the
		// response ends, as they did before.
		if ( function_exists( 'fastcgi_finish_request' ) ) fastcgi_finish_request();
		if ( function_exists( 'ignore_user_abort' ) ) ignore_user_abort( true );
		self::run_queued_pushes();
	}

	/** Every push waiting in this request, each once. Public so a test can stand in for the end of the request. */
	public static function run_queued_pushes() {
		$sids = array_keys( self::$queued );
		self::$queued = array();
		foreach ( $sids as $sid ) self::push_now( $sid );
	}

	/**
	 * One student's changes sent now, as they stand now: the values are
	 * read again here, so a second save before this ran sends its own
	 * values, and a push that finds nothing different sends nothing.
	 *
	 * @return string '' when sent or nothing to send, else why not
	 */
	public static function push_now( $sid ) {
		$sid = (int) $sid;
		if ( ! $sid || self::$pulling || ! self::configured() ) return '';
		$rid = BFTD_CRM::linked( $sid );
		if ( '' === $rid ) { self::unschedule_push( $sid ); return ''; }
		// Another push for this student is under way: the safety net stays,
		// so whatever that one missed still goes a minute from now.
		if ( ! self::lock_push( $sid ) ) { self::schedule_push( $sid ); return ''; }
		$err    = '';
		$shadow = get_post_meta( $sid, self::SHADOW_KEY, true );
		$defs   = self::field_defs();
		$push   = is_array( $shadow ) && $shadow ? self::changed( $sid, $shadow, $defs ) : array();
		if ( $push ) $err = self::push( $sid, $rid, $push, $defs );
		$after = get_post_meta( $sid, self::SHADOW_KEY, true );
		// A save that landed while this one was sending is still owed a push.
		if ( $push && '' === $err && is_array( $after ) && self::changed( $sid, $after, $defs ) ) self::schedule_push( $sid );
		else self::unschedule_push( $sid );
		self::unlock_push( $sid );
		return $err;
	}

	private static function schedule_push( $sid ) {
		if ( ! function_exists( 'wp_schedule_single_event' ) || ! function_exists( 'wp_next_scheduled' ) ) return;
		if ( ! wp_next_scheduled( self::PUSH_HOOK, array( (int) $sid ) ) ) wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::PUSH_HOOK, array( (int) $sid ) );
	}

	private static function unschedule_push( $sid ) {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) wp_clear_scheduled_hook( self::PUSH_HOOK, array( (int) $sid ) );
	}

	/**
	 * An option row can only be inserted once, so of two pushes for one
	 * student at the same moment only one goes ahead (the way the schedule's
	 * send is held to one at a time). One left by a push that died lapses
	 * after three minutes, longer than the slowest push can take.
	 */
	private static function lock_push( $sid ) {
		if ( ! function_exists( 'add_option' ) ) return true;
		$key = self::PUSH_LOCK . (int) $sid;
		if ( add_option( $key, time(), '', false ) ) return true;
		if ( time() - (int) get_option( $key, 0 ) < 3 * MINUTE_IN_SECONDS ) return false;
		update_option( $key, time(), false );
		return true;
	}

	private static function unlock_push( $sid ) {
		if ( function_exists( 'delete_option' ) ) delete_option( self::PUSH_LOCK . (int) $sid );
	}

	/** Remember that this person from GoHighLevel was added, so removing them here is final. */
	private static function remember_added( $sid, $key ) {
		$have = get_post_meta( $sid, self::ADDED_KEY, true );
		$have = is_array( $have ) ? $have : array();
		if ( ! in_array( $key, $have, true ) ) $have[] = $key;
		update_post_meta( $sid, self::ADDED_KEY, $have );
	}

	/**
	 * A linked student's caregivers from GoHighLevel, added (Karl, 1.180):
	 * each associated contact with an email is linked, or given a portal
	 * account quietly, with no email. Someone added once and removed here
	 * since is not added again; they stay on offer on the Caregivers and
	 * tutors tab. Tutors are still offered, not added.
	 */
	public static function auto_add( $sid ) {
		// Off by the owner's decision (1.226.7): nothing is added without a
		// manager approving it. Kept, filterable, for a practice that decides
		// otherwise; the sync no longer calls it.
		if ( ! apply_filters( 'bftd_ghl_auto_add', false, $sid ) ) return array( 'done' => array(), 'failed' => array() );
		$before = get_post_meta( $sid, self::ADDED_KEY, true );
		$before = is_array( $before ) ? $before : array();
		$keys   = array();
		foreach ( self::offers_for( $sid ) as $o ) {
			if ( 'assign' === $o['kind'] || in_array( $o['key'], $before, true ) ) continue;
			$keys[] = $o['key'];
		}
		return $keys ? self::accept( $sid, $keys ) : array( 'done' => array(), 'failed' => array() );
	}

	/**
	 * Caregivers added from GoHighLevel before 1.185, when nothing marked
	 * them quiet: each one still on the student and not yet welcomed is
	 * marked now, so publishing the student does not email them.
	 */
	public static function quiet_earlier( $sid ) {
		if ( ! class_exists( 'BFTD_Change_Notify' ) ) return;
		$added = get_post_meta( $sid, self::ADDED_KEY, true );
		if ( ! is_array( $added ) || ! $added ) return;
		$people  = self::people( $sid );
		$clients = BFTD_CPT::client_ids( $sid );
		foreach ( (array) ( $people['contacts'] ?? array() ) as $c ) {
			if ( ! in_array( 'c:' . $c['id'], $added, true ) || '' === $c['email'] ) continue;
			$u = get_user_by( 'email', $c['email'] );
			if ( ! $u || ! in_array( (int) $u->ID, $clients, true ) ) continue;
			if ( get_user_meta( $u->ID, BFTD_Change_Notify::welcomed_key( $sid ), true ) ) continue;
			if ( ! get_user_meta( $u->ID, BFTD_Change_Notify::quiet_key( $sid ), true ) ) update_user_meta( $u->ID, BFTD_Change_Notify::quiet_key( $sid ), time() );
		}
	}

	public static function add_box() {
		if ( ! self::configured() || ! self::extra_fields() ) return;
		add_meta_box( 'bftd_student_ghl_more', 'More from GoHighLevel', array( __CLASS__, 'box_more' ), BFTD_CPT::STUDENT, 'normal', 'default' );
	}

	/** GoHighLevel's other student fields, each the kind of input its type asks for. */
	public static function box_more( $post ) {
		wp_nonce_field( 'bftd_ghl_more_' . $post->ID, 'bftd_ghl_more_nonce' );
		echo '<p class="description">Fields GoHighLevel has for students beyond the ones above. One added in GoHighLevel appears here by itself, and each is kept the same in both.</p><div class="bftd-grid">';
		foreach ( self::extra_fields() as $short => $d ) {
			$v    = self::here( $post->ID, $short, $d['type'] );
			$name = 'bftd_ghl_more[' . $short . ']';
			$id   = 'bftd-ghl-' . $short;
			echo '<div class="bftd-field"><label class="bftd-label" for="' . esc_attr( $id ) . '">' . esc_html( $d['label'] ) . '</label>';
			if ( in_array( $d['type'], self::UNSYNCED_TYPES, true ) ) {
				echo '<p class="bftd-readonly" id="' . esc_attr( $id ) . '">' . ( '' !== $v ? esc_html( $v ) : '<span class="bftd-none">Nothing</span>' ) . '</p>';
			} elseif ( in_array( $d['type'], array( 'MULTIPLE_OPTIONS', 'CHECKBOX' ), true ) ) {
				$on = array_map( 'trim', explode( ',', $v ) );
				echo '<span id="' . esc_attr( $id ) . '">';
				foreach ( $d['options'] as $k => $l ) {
					echo '<label style="display:block"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $k ) . '"' . checked( in_array( (string) $k, $on, true ), true, false ) . '> ' . esc_html( $l ) . '</label>';
				}
				echo '</span>';
			} elseif ( $d['options'] ) {
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="">Not set</option>';
				foreach ( $d['options'] as $k => $l ) echo '<option value="' . esc_attr( $k ) . '"' . selected( $v, (string) $k, false ) . '>' . esc_html( $l ) . '</option>';
				echo '</select>';
			} elseif ( 'LARGE_TEXT' === $d['type'] ) {
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="3">' . esc_textarea( $v ) . '</textarea>';
			} else {
				$t = 'DATE' === $d['type'] ? 'date' : ( in_array( $d['type'], array( 'NUMERICAL', 'MONETORY' ), true ) ? 'number' : 'text' );
				echo '<input type="' . esc_attr( $t ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $v ) . '"' . ( 'number' === $t ? ' step="any"' : '' ) . '>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/** The box above, saved. Only what the box drew, only a value its options allow. */
	public static function save_extras( $sid ) {
		if ( empty( $_POST['bftd_ghl_more_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bftd_ghl_more_nonce'] ) ), 'bftd_ghl_more_' . $sid ) ) return;
		if ( ! current_user_can( 'edit_post', $sid ) ) return;
		$in = isset( $_POST['bftd_ghl_more'] ) ? (array) wp_unslash( $_POST['bftd_ghl_more'] ) : array();
		foreach ( self::extra_fields() as $short => $d ) {
			if ( in_array( $d['type'], self::UNSYNCED_TYPES, true ) ) continue;
			$multi = in_array( $d['type'], array( 'MULTIPLE_OPTIONS', 'CHECKBOX' ), true );
			$v     = $in[ $short ] ?? ( $multi ? array() : '' );
			if ( $multi ) {
				$v = implode( ', ', array_values( array_intersect( array_map( 'strval', (array) $v ), array_map( 'strval', array_keys( $d['options'] ) ) ) ) );
			} else {
				$v = is_scalar( $v ) ? (string) $v : '';
				if ( $d['options'] && '' !== $v && ! isset( $d['options'][ $v ] ) ) continue;
				$v = 'LARGE_TEXT' === $d['type'] ? sanitize_textarea_field( $v ) : sanitize_text_field( $v );
			}
			update_post_meta( $sid, self::EXTRA_PREFIX . $short, $v );
		}
	}

	/** The last report, kept for the person who ran it, for a day. */
	public static function last_report() {
		$r = get_transient( self::REPORT . get_current_user_id() );
		return is_array( $r ) ? $r : null;
	}

	public static function run_and_keep() {
		$r = self::discover();
		set_transient( self::REPORT . get_current_user_id(), $r, DAY_IN_SECONDS );
		BFTD_Audit::log( 'ghl_tested', array( 'summary' => 'The GoHighLevel connection was tested: ' . ( $r['ok'] ? 'everything answered.' : 'something did not answer.' ) ) );
		return $r;
	}
}
