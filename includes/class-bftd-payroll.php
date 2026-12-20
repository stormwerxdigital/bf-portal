<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The pay run (Karl, 1.228.0): what each person is owed, what comes off it,
 * what it costs the practice and what is owed to the CRA.
 *
 * Every total on the screen is worked out from the time cards each time it
 * is opened. Finalizing a run is what freezes it: a pay stub keeps the
 * figures it was made with, and its time card entries become Paid. A later
 * run in the same period works the whole period out again and pays only the
 * difference, so the CPP exemption and the tax brackets are applied once.
 *
 * Nothing here moves money or files anything with the CRA.
 */
class BFTD_Payroll {

	const SLUG = 'bftd-payroll';
	const STUB = 'bftd_pay_stub';
	const SENT = 'bftd_payroll_remitted';
	const LOCK = 'bftd_payroll_lock';

	/* A person's own payroll details. */
	const META_TD1_FED = 'bftd_payroll_td1_fed';
	const META_TD1_BC  = 'bftd_payroll_td1_bc';
	const META_EXTRA   = 'bftd_payroll_extra_tax';
	const META_CPP_OFF = 'bftd_payroll_cpp_exempt';
	const META_EI_OFF  = 'bftd_payroll_ei_exempt';
	const META_OPENING = 'bftd_payroll_opening';

	/** Every figure a stub carries, in cents. */
	const SUMS = array( 'gross', 'vacation', 'total', 'cpp', 'cpp2', 'ei', 'fed', 'prov', 'tax', 'deductions', 'net',
		'er_cpp', 'er_cpp2', 'er_ei', 'wcb', 'er_total', 'cost', 'remit', 'pensionable', 'insurable', 'assessable' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'init', array( __CLASS__, 'migrate_calendar' ), 20 );
		// Stubs are remembered for the request, so forget them whenever one is
		// written or removed, wherever that happens.
		add_action( 'added_post_meta', array( __CLASS__, 'stub_meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'stub_meta_changed' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'stub_meta_changed' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'forget_stubs' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 23 );
		foreach ( array( 'finalize', 'undo', 'adjust', 'training', 'sent', 'csv' ) as $a ) {
			add_action( 'admin_post_bftd_payroll_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	/**
	 * Stubs made before 1.230.0 used the old calendar (1st to 15th, 16th to
	 * the end of the month). Keep each one as it was: its own dates and label,
	 * and a key that can never match a period of the new calendar, so it does
	 * not count against the pay of the period that now has that key.
	 */
	public static function migrate_calendar() {
		if ( get_option( 'bftd_pay_calendar' ) ) {
			// It used to be saved without autoload, which cost a query on every
			// request. Fix the one existing row; once it is autoloaded this
			// check is free.
			if ( function_exists( 'wp_set_option_autoload' ) && ! isset( wp_load_alloptions()['bftd_pay_calendar'] ) ) {
				wp_set_option_autoload( 'bftd_pay_calendar', true );
			}
			return;
		}
		foreach ( self::stubs() as $s ) {
			if ( ! empty( $s['cal'] ) ) continue;
			if ( ! preg_match( '/^(\d{4})-(\d{2})-([AB])$/', (string) $s['period'], $m ) ) continue;
			$last = (int) gmdate( 't', gmmktime( 0, 0, 0, (int) $m[2], 1, (int) $m[1] ) );
			$from = $m[1] . '-' . $m[2] . ( 'A' === $m[3] ? '-01' : '-16' );
			$to   = $m[1] . '-' . $m[2] . ( 'A' === $m[3] ? '-15' : '-' . sprintf( '%02d', $last ) );
			$s['period_from'] = $from;
			$s['period_to']   = $to;
			$s['label']       = (int) substr( $from, 8, 2 ) . ' to ' . BFTD_Time::day( $to, 'j F Y' );
			$s['period']      = 'legacy-' . $s['period'];
			$s['cal']         = 1;
			$id = $s['id'];
			unset( $s['id'] );
			update_post_meta( $id, 'bftd_stub', $s );
			self::forget_stubs();
		}
		update_option( 'bftd_pay_calendar', 2, true );
	}

	/** How a stub names its period: as it was made, whatever the calendar says now. */
	public static function stub_label( $s ) {
		return ! empty( $s['label'] ) ? $s['label'] : BFTD_Pay_Period::label( $s['period'] );
	}

	public static function register() {
		register_post_type( self::STUB, array(
			'labels'              => array( 'name' => 'Pay stubs', 'singular_name' => 'Pay stub' ),
			'public'              => false,
			'show_ui'             => false,
			'show_in_menu'        => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'supports'            => array( 'title' ),
			'capability_type'     => array( 'bftd_pay_stub', 'bftd_pay_stubs' ),
			'map_meta_cap'        => true,
		) );
	}

	public static function menu() {
		add_submenu_page( BFTD_Admin::MENU_SLUG, 'Payroll', BFTD_Pay::can_approve() ? 'Payroll' : 'My pay stubs',
			BFTD_Roles::STAFF_CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Working it out                                                      */
	/* ------------------------------------------------------------------ */

	public static function zero() {
		return array_fill_keys( self::SUMS, 0 );
	}

	private static function add( $a, $b, $sign = 1 ) {
		foreach ( self::SUMS as $f ) $a[ $f ] = (int) ( $a[ $f ] ?? 0 ) + $sign * (int) ( $b[ $f ] ?? 0 );
		return $a;
	}

	/** Every stub, oldest first. A small list: a few people, 24 times a year. */
	public static function stubs( $tutor = 0 ) {
		// Every screen asks several times, and each ask used to read every
		// stub's meta again. The list of ids is still asked for each time (one
		// cheap query), so a stub added or removed by any route shows up; the
		// meta is only read and sorted again when that list has changed.
		$ids = get_posts( array( 'post_type' => self::STUB, 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids' ) );
		if ( null === self::$stubs || self::$stub_ids !== $ids ) {
			// One query for the stubs and one for their meta, not one per stub.
			if ( method_exists( 'BFTD_CPT', 'prime' ) ) BFTD_CPT::prime( $ids );
			$all = array();
			foreach ( $ids as $id ) {
				$d = get_post_meta( $id, 'bftd_stub', true );
				if ( ! is_array( $d ) ) continue;
				$all[] = array_merge( $d, array( 'id' => (int) $id ) );
			}
			usort( $all, function ( $a, $b ) {
				return strcmp( $a['pay_date'] . $a['run'], $b['pay_date'] . $b['run'] );
			} );
			self::$stubs    = $all;
			self::$stub_ids = $ids;
		}
		if ( ! $tutor ) return self::$stubs;
		$out = array();
		foreach ( self::$stubs as $s ) {
			if ( (int) $s['tutor'] === (int) $tutor ) $out[] = $s;
		}
		return $out;
	}

	/** The stubs as last read this request, and the ids they were read for. */
	private static $stubs = null;
	private static $stub_ids = array();

	public static function forget_stubs() {
		self::$stubs = null;
	}

	public static function stub_meta_changed( $meta_id, $post_id, $key ) {
		if ( 'bftd_stub' === $key ) self::$stubs = null;
	}

	/** Paid before the portal did payroll, for one year, in cents. */
	public static function opening( $tutor, $year ) {
		$all = get_user_meta( (int) $tutor, self::META_OPENING, true );
		return ( is_array( $all ) && isset( $all[ $year ] ) ) ? self::add( self::zero(), $all[ $year ] ) : self::zero();
	}

	/** Everything paid to somebody in a tax year, the opening figures included. */
	public static function ytd( $tutor, $year, $without_period = '' ) {
		$sum = self::opening( $tutor, $year );
		foreach ( self::stubs( $tutor ) as $s ) {
			if ( (int) substr( $s['pay_date'], 0, 4 ) !== (int) $year ) continue;
			if ( $without_period && $s['period'] === $without_period ) continue;
			$sum = self::add( $sum, $s );
		}
		return $sum;
	}

	public static function vacation_pct( $tutor, $pay_date ) {
		$b = BFTD_Payroll_Rates::business();
		$began = BFTD_Stat_Pay::started( $tutor );
		if ( '' !== $began ) {
			$five = ( (int) substr( $began, 0, 4 ) + 5 ) . substr( $began, 4 );
			if ( $pay_date >= $five ) return (float) $b['vacation5'];
		}
		return (float) $b['vacation'];
	}

	private static function opt_cents( $tutor, $key ) {
		$v = get_user_meta( (int) $tutor, $key, true );
		return '' === trim( (string) $v ) ? null : (int) $v;
	}

	/**
	 * What this run would pay one person for a period: the whole period worked
	 * out, less any stub already made for it. $pending counts entries nobody
	 * has decided yet, for the running total only.
	 */
	public static function preview( $tutor, $period, $pay_date, $pending = false ) {
		$table = BFTD_Payroll_Rates::for_date( $pay_date );
		$take  = array( BFTD_Pay::APPROVED, BFTD_Pay::PAID );
		if ( $pending ) $take[] = BFTD_Pay::PENDING;

		$gross = 0; $new = array(); $zero = 0; $lines = array();
		foreach ( BFTD_Pay::entries_in( $period, $tutor ) as $id ) {
			$r = BFTD_Pay::row( $id );
			if ( ! in_array( $r['state'], $take, true ) ) continue;
			$gross += $r['amount'];
			if ( BFTD_Pay::PAID === $r['state'] ) continue;
			$new[] = $id;
			if ( 0 === $r['amount'] ) $zero++;
			$lines[] = array( 'on' => $r['on'], 'kind' => $r['kind'], 'student' => $r['student'], 'amount' => $r['amount'], 'note' => $r['note'],
				'hours' => $r['hours'], 'rate' => $r['rate'] );
		}

		$before = self::zero(); $had = 0;
		foreach ( self::stubs( $tutor ) as $s ) {
			if ( $s['period'] !== $period ) continue;
			$before = self::add( $before, $s ); $had++;
		}

		$out = array( 'tutor' => (int) $tutor, 'ids' => $new, 'lines' => $lines, 'zero' => $zero, 'had' => $had,
			'contractor' => BFTD_Pay::CONTRACTOR === BFTD_Pay::employment( $tutor ),
			'table' => $table ? $table['from'] : '', 'vacation_pct' => 0 );
		if ( ! $table ) return $out + self::zero();

		$year = (int) substr( $pay_date, 0, 4 );
		$ytd  = self::ytd( $tutor, $year, $period );
		$out['vacation_pct'] = $out['contractor'] ? 0 : self::vacation_pct( $tutor, $pay_date );

		$whole = BFTD_Payroll_Calc::compute( $table, array(
			'gross' => $gross, 'vacation_pct' => $out['vacation_pct'], 'contractor' => $out['contractor'],
			'ytd_cpp' => $ytd['cpp'], 'ytd_cpp2' => $ytd['cpp2'], 'ytd_ei' => $ytd['ei'],
			'ytd_pensionable' => $ytd['pensionable'], 'ytd_assessable' => $ytd['assessable'],
			'td1_fed' => self::opt_cents( $tutor, self::META_TD1_FED ), 'td1_bc' => self::opt_cents( $tutor, self::META_TD1_BC ),
			'extra_tax' => (int) get_user_meta( $tutor, self::META_EXTRA, true ),
			'cpp_exempt' => (bool) get_user_meta( $tutor, self::META_CPP_OFF, true ),
			'ei_exempt' => (bool) get_user_meta( $tutor, self::META_EI_OFF, true ),
		) );

		// Nothing new: nothing to pay, whatever has changed in the figures since.
		$due = $new ? self::add( self::add( self::zero(), $whole ), $before, -1 ) : self::zero();
		return $out + $due;
	}

	/** Everybody with something in the period. */
	public static function people( $period ) {
		$out = array();
		foreach ( BFTD_Pay::entries_in( $period ) as $id ) {
			$uid = (int) BFTD_Pay::get( $id, 'tutor' );
			if ( $uid ) $out[ $uid ] = $uid;
		}
		return array_values( $out );
	}

	/**
	 * Freeze a run: a stub each, and their entries become Paid. Somebody with
	 * an entry approved at nothing is left out and named, because it is far
	 * more likely a rate nobody set than a session given free.
	 */
	public static function finalize( $period, $pay_date ) {
		$out = array( 'paid' => 0, 'held' => array() );
		if ( ! BFTD_Pay_Period::valid( $period ) || ! BFTD_Payroll_Rates::for_date( $pay_date ) ) return $out;
		// One run at a time: a double press must not pay twice.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( time() - (int) get_option( self::LOCK ) < 120 ) return $out;
			update_option( self::LOCK, time(), false );
		}

		$run = BFTD_Time::mysql() . '-' . wp_rand( 100, 999 );
		foreach ( self::people( $period ) as $uid ) {
			$p = self::preview( $uid, $period, $pay_date );
			if ( ! $p['ids'] ) continue;
			if ( $p['zero'] ) { $out['held'][] = $uid; continue; }

			$who = get_userdata( $uid );
			$data = array( 'tutor' => $uid, 'period' => $period, 'pay_date' => $pay_date, 'run' => $run, 'cal' => 1, 'label' => BFTD_Pay_Period::label( $period ),
				'name' => $who ? $who->display_name : '#' . $uid, 'contractor' => $p['contractor'],
				'vacation_pct' => $p['vacation_pct'], 'table' => $p['table'], 'ids' => $p['ids'], 'lines' => $p['lines'] );
			foreach ( self::SUMS as $f ) $data[ $f ] = $p[ $f ];

			$id = wp_insert_post( array( 'post_type' => self::STUB, 'post_status' => 'publish',
				'post_title' => $data['name'] . ' · ' . BFTD_Pay_Period::label( $period ) ), true );
			if ( is_wp_error( $id ) || ! $id ) continue;
			update_post_meta( $id, 'bftd_stub', $data );
			self::forget_stubs();
			foreach ( $p['ids'] as $entry ) {
				update_post_meta( $entry, BFTD_Pay::key( 'state' ), BFTD_Pay::PAID );
				update_post_meta( $entry, BFTD_Pay::key( 'stub' ), (int) $id );
			}
			$out['paid']++;
		}
		delete_option( self::LOCK );

		if ( $out['paid'] ) {
			BFTD_Audit::log( 'payroll_run', array( 'summary' => 'Pay run finalized for ' . BFTD_Pay_Period::label( $period ) . ': '
				. $out['paid'] . ( 1 === $out['paid'] ? ' pay stub.' : ' pay stubs.' ) ) );
		}
		return $out;
	}

	/**
	 * Every finalized run, newest first: its pay date, period, people and
	 * totals, added up from its stubs (1.228.3).
	 */
	public static function runs() {
		$out = array();
		foreach ( self::stubs() as $s ) {
			$k = $s['run'];
			if ( ! isset( $out[ $k ] ) ) $out[ $k ] = array( 'run' => $k, 'pay_date' => $s['pay_date'], 'period' => $s['period'], 'label' => self::stub_label( $s ), 'stubs' => array(), 'sums' => self::zero() );
			$out[ $k ]['stubs'][] = $s;
			$out[ $k ]['sums'] = self::add( $out[ $k ]['sums'], $s );
		}
		uasort( $out, function ( $a, $b ) { return strcmp( $b['pay_date'] . $b['run'], $a['pay_date'] . $a['run'] ); } );
		return $out;
	}

	/** The last run made, or ''. Only that one can be undone. */
	public static function last_run() {
		$last = '';
		foreach ( self::stubs() as $s ) if ( $s['run'] > $last ) $last = $s['run'];
		return $last;
	}

	public static function undo( $run ) {
		if ( '' === $run || $run !== self::last_run() ) return 0;
		$n = 0;
		foreach ( self::stubs() as $s ) {
			if ( $s['run'] !== $run ) continue;
			foreach ( (array) $s['ids'] as $entry ) {
				update_post_meta( $entry, BFTD_Pay::key( 'state' ), BFTD_Pay::APPROVED );
				delete_post_meta( $entry, BFTD_Pay::key( 'stub' ) );
			}
			wp_delete_post( $s['id'], true );
			self::forget_stubs();
			$n++;
		}
		if ( $n ) BFTD_Audit::log( 'payroll_undone', array( 'summary' => 'The last pay run was undone: ' . $n . ' pay stubs removed, their entries back to approved.' ) );
		return $n;
	}

	/** What is owed to the CRA, by the date it is due, with what was marked sent. */
	public static function remittances() {
		$out = array();
		foreach ( self::stubs() as $s ) {
			$due = BFTD_Payroll_Rates::due_date( $s['pay_date'] );
			if ( ! isset( $out[ $due ] ) ) $out[ $due ] = array( 'owed' => 0, 'sent' => 0, 'on' => '' );
			$out[ $due ]['owed'] += $s['remit'];
		}
		$sent = get_option( self::SENT, array() );
		foreach ( is_array( $sent ) ? $sent : array() as $due => $x ) {
			if ( ! isset( $out[ $due ] ) ) $out[ $due ] = array( 'owed' => 0, 'sent' => 0, 'on' => '' );
			$out[ $due ]['sent'] = (int) $x['amount'];
			$out[ $due ]['on']   = (string) $x['on'];
		}
		ksort( $out );
		return $out;
	}

	public static function mark_sent( $due ) {
		$all = self::remittances();
		if ( ! isset( $all[ $due ] ) ) return false;
		$sent = get_option( self::SENT, array() );
		$sent = is_array( $sent ) ? $sent : array();
		$sent[ $due ] = array( 'amount' => $all[ $due ]['owed'], 'on' => BFTD_Time::today() );
		update_option( self::SENT, $sent, false );
		BFTD_Audit::log( 'payroll_remitted', array( 'summary' => 'CRA payment due ' . $due . ' marked as sent: ' . BFTD_Pay::money( $all[ $due ]['owed'] ) . '.' ) );
		return true;
	}

	/** Extra pay or a correction: approved as it is made, by somebody who can approve. */
	public static function adjust( $tutor, $on, $cents, $note ) {
		if ( ! $tutor || ! $cents || ! BFTD_Pay_Period::key_for( $on ) ) return 0;
		$id = BFTD_Pay::put( array( 'ref' => 'adj:' . (int) $tutor . ':' . uniqid( '', true ), 'source' => 0, 'tutor' => (int) $tutor,
			'student' => 0, 'kind' => BFTD_Pay::ADJUSTMENT, 'on' => $on, 'at' => '', 'rate' => (int) $cents, 'amount' => (int) $cents, 'note' => $note ) );
		if ( $id ) BFTD_Pay::decide( $id, BFTD_Pay::APPROVED );
		return $id;
	}

	/**
	 * Paid training (Karl, 1.229.0): hours, in hundredths, at the person's
	 * training rate per hour, approved as it is made. It is work like any
	 * other, so vacation pay, deductions and statutory holiday averages all
	 * include it. Returns the entry, or why there is none: 'missing' (no
	 * person, date or hours), 'rate' (no training rate set), 'none' (not
	 * paid through the portal).
	 */
	public static function training( $tutor, $on, $hours, $note ) {
		$tutor = (int) $tutor; $hours = (int) $hours;
		if ( ! $tutor || $hours <= 0 || $hours > 2400 || ! BFTD_Pay_Period::key_for( $on ) ) return 'missing';
		if ( BFTD_Pay::NONE === BFTD_Pay::employment( $tutor ) ) return 'none';
		$rate = BFTD_Pay::rate_for( $tutor, BFTD_Pay::TRAINING );
		if ( $rate <= 0 ) return 'rate';
		$id = BFTD_Pay::put( array( 'ref' => 'train:' . $tutor . ':' . uniqid( '', true ), 'source' => 0, 'tutor' => $tutor,
			'student' => 0, 'kind' => BFTD_Pay::TRAINING, 'on' => $on, 'at' => '', 'hours' => $hours, 'rate' => $rate,
			'amount' => (int) round( $rate * $hours / 100 ), 'note' => $note ) );
		if ( ! $id ) return 'missing';
		BFTD_Pay::decide( $id, BFTD_Pay::APPROVED );
		return $id;
	}

	/** How a training line reads: "2.5 hours at $20.00 an hour". */
	public static function training_text( $hours, $rate ) {
		return BFTD_Stat_Pay::hours( $hours ) . ' at ' . BFTD_Pay::money( $rate ) . ' an hour';
	}

	/* ------------------------------------------------------------------ */
	/* Handlers                                                            */
	/* ------------------------------------------------------------------ */

	private static function guard( $action ) {
		check_admin_referer( 'bftd_payroll_' . $action );
		if ( ! BFTD_Pay::can_approve() ) wp_die( 'Only an administrator or senior manager can run payroll.', '', array( 'response' => 403 ) );
	}

	private static function asked( $k ) {
		return isset( $_REQUEST[ $k ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $k ] ) ) : '';
	}

	private static function back( $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_finalize() {
		self::guard( 'finalize' );
		$period = self::asked( 'period' );
		$r = self::finalize( $period, self::asked( 'pay_date' ) );
		self::back( array( 'period' => $period, 'done' => $r['paid'], 'held' => count( $r['held'] ) ) );
	}

	public static function handle_undo() {
		self::guard( 'undo' );
		self::back( array( 'period' => self::asked( 'period' ), 'undone' => self::undo( self::asked( 'run' ) ) ) );
	}

	public static function handle_adjust() {
		self::guard( 'adjust' );
		$on = self::asked( 'on' );
		$id = self::adjust( (int) self::asked( 'tutor' ), $on, BFTD_Pay::cents( self::asked( 'amount' ) ), self::asked( 'note' ) );
		$period = BFTD_Pay_Period::key_for( $on );
		self::back( array( 'period' => $period ? $period : self::asked( 'period' ), 'added' => $id ? 1 : 0 ) );
	}

	public static function handle_training() {
		self::guard( 'training' );
		$on = self::asked( 'on' );
		$r = self::training( (int) self::asked( 'tutor' ), $on, BFTD_Pay::cents( self::asked( 'hours' ) ), self::asked( 'note' ) );
		$period = BFTD_Pay_Period::key_for( $on );
		self::back( array( 'period' => $period ? $period : self::asked( 'period' ), 'trained' => is_int( $r ) ? 'yes' : $r ) );
	}

	public static function handle_sent() {
		self::guard( 'sent' );
		self::mark_sent( self::asked( 'due' ) );
		self::back( array() );
	}

	/** Every stub of a year, one line each, for the accountant. */
	public static function handle_csv() {
		self::guard( 'csv' );
		$year = (int) self::asked( 'year' );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="payroll-' . $year . '.csv"' );
		$f = fopen( 'php://output', 'w' );
		fputcsv( $f, array_merge( array( 'Name', 'Period', 'Pay date' ), array_values( self::headings() ) ), ',', '"', '' );
		foreach ( self::stubs() as $s ) {
			if ( (int) substr( $s['pay_date'], 0, 4 ) !== $year ) continue;
			// A name starting with a formula character would run in a spreadsheet.
			$name = preg_match( '/^[=+\-@]/', $s['name'] ) ? "'" . $s['name'] : $s['name'];
			$row = array( $name, self::stub_label( $s ), $s['pay_date'] );
			foreach ( array_keys( self::headings() ) as $k ) $row[] = number_format( $s[ $k ] / 100, 2, '.', '' );
			fputcsv( $f, $row, ',', '"', '' );
		}
		fclose( $f );
		exit;
	}

	private static function headings() {
		return array( 'gross' => 'Pay for work', 'vacation' => 'Vacation pay', 'total' => 'Total pay', 'cpp' => 'CPP', 'cpp2' => 'CPP2',
			'ei' => 'EI', 'tax' => 'Income tax', 'net' => 'Net pay', 'er_cpp' => 'Employer CPP', 'er_cpp2' => 'Employer CPP2',
			'er_ei' => 'Employer EI', 'wcb' => 'WorkSafeBC', 'cost' => 'Total cost', 'remit' => 'To the CRA' );
	}

	/* ------------------------------------------------------------------ */
	/* The screen                                                          */
	/* ------------------------------------------------------------------ */

	private static function m( $c ) {
		return esc_html( BFTD_Pay::money( $c ) );
	}

	private static function form_open( $action, $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"'
			. ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="bftd_payroll_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'bftd_payroll_' . $action );
	}

	private static function url( $args ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/** The columns of a totals table. */
	private static function cols() {
		return array( 'gross' => 'Work', 'vacation' => 'Vacation', 'cpp' => 'CPP', 'cpp2' => 'CPP2', 'ei' => 'EI', 'tax' => 'Tax',
			'net' => 'Net pay', 'er_total' => 'Employer share', 'cost' => 'Total cost', 'remit' => 'To the CRA' );
	}

	private static function table( $rows, $total ) {
		if ( count( $rows ) ) $rows[] = array( 'name' => 'Total', 'figures' => $total, 'class' => 'bftd-pr-total' );
		echo '<div class="bftd-pr-scroll"><table class="widefat striped bftd-pr-t"><thead><tr><th>Person</th>';
		foreach ( self::cols() as $label ) echo '<th>' . esc_html( $label ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr class="' . esc_attr( $r['class'] ?? '' ) . '"><td>' . esc_html( $r['name'] ) . '</td>';
			foreach ( array_keys( self::cols() ) as $k ) echo '<td>' . self::m( $r['figures'][ $k ] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function name( $uid ) {
		$u = get_userdata( $uid );
		return $u ? $u->display_name : '#' . (int) $uid;
	}

	public static function render() {
		if ( ! BFTD_Roles::is_staff() ) return;
		if ( ! empty( $_GET['stub'] ) ) { self::render_stub( (int) $_GET['stub'] ); return; }
		if ( ! empty( $_GET['run'] ) && BFTD_Pay::can_approve() ) { self::render_run( sanitize_text_field( wp_unslash( $_GET['run'] ) ) ); return; }
		if ( ! BFTD_Pay::can_approve() ) { self::render_mine(); return; }

		$period = self::asked( 'period' );
		if ( ! BFTD_Pay_Period::valid( $period ) ) $period = BFTD_Pay_Period::payable();
		$date = self::asked( 'pay_date' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) $date = BFTD_Pay_Period::pay_date( $period );
		$table = BFTD_Payroll_Rates::for_date( $date );
		$year  = (int) substr( $date, 0, 4 );

		$stubs = self::stubs();
		$people = self::people( $period );
		foreach ( $stubs as $s ) {
			if ( (int) substr( $s['pay_date'], 0, 4 ) === $year && ! in_array( (int) $s['tutor'], $people, true ) ) $people[] = (int) $s['tutor'];
		}

		$ready = array(); $all = array(); $done = array(); $warn = array();
		$sum_ready = self::zero(); $sum_all = self::zero(); $sum_ytd = self::zero();
		foreach ( $people as $uid ) {
			$a = self::preview( $uid, $period, $date );
			$b = self::preview( $uid, $period, $date, true );
			$y = self::ytd( $uid, $year );
			$name = self::name( $uid ) . ( $a['contractor'] ? ' (contractor)' : '' );
			if ( $a['ids'] ) { $ready[] = array( 'name' => $name, 'figures' => $a ); $sum_ready = self::add( $sum_ready, $a ); }
			if ( $b['ids'] ) { $all[] = array( 'name' => $name, 'figures' => $b ); $sum_all = self::add( $sum_all, $b ); }
			if ( $y['total'] ) { $done[] = array( 'name' => $name, 'figures' => $y ); $sum_ytd = self::add( $sum_ytd, $y ); }

			if ( ! $b['ids'] ) continue;
			if ( $b['zero'] ) $warn[] = $name . ' has ' . $b['zero'] . ' entries at $0.00 in this period. Set a rate under Settings, Pay rates, or on their profile.';
			if ( ! BFTD_Pay_Profile::is_paid_staff( $uid ) ) $warn[] = $name . ' has no pay terms, so is worked out as an employee. Set them on their profile.';
			elseif ( ! $b['contractor'] && '' === BFTD_Stat_Pay::started( $uid ) ) $warn[] = $name . ' has no start date: vacation pay is at the under five year rate and statutory holidays cannot be worked out.';
		}
		if ( ! $table ) $warn[] = 'There are no tax figures for a pay date of ' . $date . '. Add a set under Settings, Payroll.';
		elseif ( ! $table['wcb_rate'] ) $warn[] = 'No WorkSafeBC rate is set, so WorkSafeBC premiums show as $0.00. It is on your WorkSafeBC rate letter; enter it under Settings, Payroll.';

		$owing = 0; $next = '';
		$remit = self::remittances();
		foreach ( $remit as $due => $x ) {
			if ( $x['owed'] - $x['sent'] > 0 ) { $owing += $x['owed'] - $x['sent']; if ( ! $next ) $next = $due; }
		}
		?>
		<div class="wrap bftd-wrap bftd-pr">
			<h1>Payroll</h1>
			<?php
			if ( isset( $_GET['done'] ) ) echo '<div class="notice notice-success is-dismissible"><p>' . (int) $_GET['done'] . ' pay stubs made.' . ( ! empty( $_GET['held'] ) ? ' ' . (int) $_GET['held'] . ' left out: an entry is approved at $0.00.' : '' ) . '</p></div>';
			if ( isset( $_GET['undone'] ) ) echo '<div class="notice notice-success is-dismissible"><p>' . (int) $_GET['undone'] . ' pay stubs removed. Their entries are approved again.</p></div>';
			if ( isset( $_GET['added'] ) ) echo '<div class="notice notice-' . ( $_GET['added'] ? 'success' : 'error' ) . ' is-dismissible"><p>' . ( $_GET['added'] ? 'Added to the time card.' : 'Not added: choose a person, a date and an amount.' ) . '</p></div>';
			if ( isset( $_GET['trained'] ) ) {
				$said = array(
					'yes'     => array( 'success', 'Training hours added to the time card.' ),
					'rate'    => array( 'error', 'Not added: set a training rate per hour under Settings, Pay rates, or on their profile.' ),
					'none'    => array( 'error', 'Not added: that person is not paid through the portal.' ),
					'missing' => array( 'error', 'Not added: choose a person, a date and the hours (more than 0, up to 24).' ),
				);
				$k = sanitize_key( wp_unslash( $_GET['trained'] ) );
				$k = isset( $said[ $k ] ) ? $k : 'missing';
				echo '<div class="notice notice-' . esc_attr( $said[ $k ][0] ) . ' is-dismissible"><p>' . esc_html( $said[ $k ][1] ) . '</p></div>';
			}
			BFTD_Timecards::cra_reminder();
			foreach ( array_unique( $warn ) as $w ) echo '<div class="notice notice-warning inline"><p>' . esc_html( $w ) . '</p></div>';
			?>
			<form method="get" class="bftd-pr-pick">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label>Pay period
					<select name="period" onchange="this.form.pay_date.value='';this.form.submit()">
						<?php foreach ( BFTD_Pay_Period::around( $period ) as $key ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $period, $key ); ?>><?php echo esc_html( BFTD_Pay_Period::short_label( $key ) ); ?></option>
						<?php endforeach; ?>
					</select></label>
				<label>Pay date <input type="date" name="pay_date" value="<?php echo esc_attr( $date ); ?>"></label>
				<button class="button">Show</button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=bftd-settings&tab=payroll' ) ); ?>">Payroll settings</a>
			</form>

			<div class="bftd-pr-cards">
				<div><span>Ready to pay</span><b><?php echo self::m( $sum_ready['net'] ); ?></b><small>net pay. Total cost <?php echo self::m( $sum_ready['cost'] ); ?></small></div>
				<div><span>This period if all is approved</span><b><?php echo self::m( $sum_all['cost'] ); ?></b><small>total cost. Net pay <?php echo self::m( $sum_all['net'] ); ?></small></div>
				<div><span>Paid in <?php echo (int) $year; ?></span><b><?php echo self::m( $sum_ytd['cost'] ); ?></b><small>total cost. Net pay <?php echo self::m( $sum_ytd['net'] ); ?></small></div>
				<div><span>Owed to the CRA</span><b><?php echo self::m( $owing ); ?></b><small><?php echo $next ? 'next due ' . esc_html( BFTD_Time::day( $next, 'j M Y' ) ) : 'nothing outstanding'; ?></small></div>
			</div>

			<h2>Ready to pay: approved entries</h2>
			<?php if ( $ready ) :
				self::table( $ready, $sum_ready );
				self::form_open( 'finalize', 'Finalize this pay run? It makes pay stubs and marks these entries paid.' ); ?>
					<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
					<input type="hidden" name="pay_date" value="<?php echo esc_attr( $date ); ?>">
					<p><button class="button button-primary">Finalize pay run for <?php echo esc_html( BFTD_Time::day( $date, 'j M Y' ) ); ?></button>
					<span class="description">Check the figures against the CRA calculator first. The portal does not move money.</span></p>
				</form>
			<?php else : ?>
				<p>Nothing approved and unpaid in this period. Approve entries under <a href="<?php echo esc_url( admin_url( 'admin.php?page=bftd-timecards&period=' . $period ) ); ?>">Time Cards</a>.</p>
			<?php endif; ?>

			<h2>Running total: approved and waiting</h2>
			<?php if ( $all ) self::table( $all, $sum_all ); else echo '<p>Nothing unpaid in this period.</p>'; ?>

			<h2>Year to date, <?php echo (int) $year; ?></h2>
			<?php if ( $done ) {
				self::table( $done, $sum_ytd );
				self::t4_table( $people, $year, $table );
				self::form_open( 'csv' );
				echo '<input type="hidden" name="year" value="' . (int) $year . '"><p><button class="button">Download ' . (int) $year . ' payroll (CSV)</button></p></form>';
			} else {
				echo '<p>Nothing paid yet this year.</p>';
			} ?>

			<h2>Payments to the CRA</h2>
			<?php if ( $remit ) : ?>
				<table class="widefat striped bftd-pr-t"><thead><tr><th>Due</th><th>Owed</th><th>Marked sent</th><th></th></tr></thead><tbody>
				<?php foreach ( $remit as $due => $x ) : ?>
					<tr><td><?php echo esc_html( BFTD_Time::day( $due, 'j M Y' ) ); ?></td><td><?php echo self::m( $x['owed'] ); ?></td>
						<td><?php echo $x['on'] ? self::m( $x['sent'] ) . ' on ' . esc_html( BFTD_Time::day( $x['on'], 'j M Y' ) ) : 'Not yet'; ?></td>
						<td><?php if ( $x['owed'] - $x['sent'] > 0 ) {
							self::form_open( 'sent' );
							echo '<input type="hidden" name="due" value="' . esc_attr( $due ) . '"><button class="button">Mark ' . self::m( $x['owed'] - $x['sent'] ) . ' as sent</button></form>';
						} ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php else : ?><p>Nothing owed yet. It appears here when a pay run is finalized.</p><?php endif; ?>

			<h2>Pay runs</h2>
			<?php self::run_list(); ?>

			<h2>Pay stubs</h2>
			<?php self::stub_list( array_reverse( $stubs ), true );
			$last = self::last_run();
			if ( $last ) {
				self::form_open( 'undo', 'Undo the last pay run? Its pay stubs are removed and its entries go back to approved. Do this only if nobody has been paid from it.' );
				echo '<input type="hidden" name="run" value="' . esc_attr( $last ) . '"><input type="hidden" name="period" value="' . esc_attr( $period ) . '"><p><button class="button">Undo the last pay run</button></p></form>';
			} ?>

			<h2>Paid training</h2>
			<?php self::form_open( 'training' ); ?>
				<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
				<p class="bftd-pr-pick">
					<label>Person <select name="tutor"><option value="">Choose</option>
						<?php foreach ( BFTD_Timecards::visible_tutors() as $uid ) echo '<option value="' . (int) $uid . '">' . esc_html( self::name( $uid ) ) . '</option>'; ?>
					</select></label>
					<label>Date <input type="date" name="on" value="<?php echo esc_attr( min( BFTD_Time::today(), BFTD_Pay_Period::end( $period ) ) ); ?>"></label>
					<label>Hours <input type="text" inputmode="decimal" name="hours" class="small-text" placeholder="0.00"></label>
					<label>What it was <input type="text" name="note" class="regular-text"></label>
					<button class="button">Add</button>
				</p>
				<p class="description">Paid at their training rate per hour (their profile, or the default under Settings, Pay rates). Added as approved and paid with that date's pay period, with vacation pay and deductions like any other work.</p>
			</form>

			<h2>Extra pay or a correction</h2>
			<?php self::form_open( 'adjust' ); ?>
				<input type="hidden" name="period" value="<?php echo esc_attr( $period ); ?>">
				<p class="bftd-pr-pick">
					<label>Person <select name="tutor"><option value="">Choose</option>
						<?php foreach ( BFTD_Timecards::visible_tutors() as $uid ) echo '<option value="' . (int) $uid . '">' . esc_html( self::name( $uid ) ) . '</option>'; ?>
					</select></label>
					<label>Date <input type="date" name="on" value="<?php echo esc_attr( min( BFTD_Time::today(), BFTD_Pay_Period::end( $period ) ) ); ?>"></label>
					<label>Amount <input type="text" inputmode="decimal" name="amount" class="small-text" placeholder="0.00"></label>
					<label>What it is for <input type="text" name="note" class="regular-text"></label>
					<button class="button">Add</button>
				</p>
				<p class="description">Added as approved, and taxed as part of that period's pay. A minus amount takes money off.</p>
			</form>

			<p class="description">The portal works these out from the CRA's published formulas. It does not pay anybody, send anything to the CRA, or file a T4 or record of employment.</p>
		</div>
		<?php
	}

	/** What goes on each T4, for the accountant. */
	private static function t4_table( $people, $year, $table ) {
		echo '<h3>Year end (T4) figures</h3><div class="bftd-pr-scroll"><table class="widefat striped bftd-pr-t"><thead><tr><th>Person</th><th>14 Income</th><th>16 CPP</th><th>16A CPP2</th><th>18 EI</th><th>22 Tax</th><th>24 Insurable</th><th>26 Pensionable</th></tr></thead><tbody>';
		foreach ( $people as $uid ) {
			$y = self::ytd( $uid, $year );
			if ( ! $y['total'] || BFTD_Pay::CONTRACTOR === BFTD_Pay::employment( $uid ) ) continue;
			$mie  = $table ? (int) round( $table['ei_mie'] * 100 ) : $y['insurable'];
			$ympe = $table ? (int) round( $table['ympe'] * 100 ) : $y['pensionable'];
			echo '<tr><td>' . esc_html( self::name( $uid ) ) . '</td>';
			foreach ( array( $y['total'], $y['cpp'], $y['cpp2'], $y['ei'], $y['tax'], min( $y['insurable'], $mie ), min( $y['pensionable'], $ympe ) ) as $v ) echo '<td>' . self::m( $v ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function run_list() {
		$runs = self::runs();
		if ( ! $runs ) { echo '<p>No pay runs yet. Each one is recorded here when it is finalized.</p>'; return; }
		echo '<div class="bftd-pr-scroll"><table class="widefat striped bftd-pr-t"><thead><tr><th>Pay date</th><th>Period</th><th>People</th><th>Total pay</th><th>Deductions</th><th>Net pay</th><th>Employer share</th><th>Total cost</th><th>To the CRA</th><th></th></tr></thead><tbody>';
		foreach ( $runs as $r ) {
			$x = $r['sums'];
			echo '<tr><td>' . esc_html( BFTD_Time::day( $r['pay_date'], 'j M Y' ) ) . '</td><td>' . esc_html( $r['label'] ) . '</td><td>' . (int) count( $r['stubs'] ) . '</td>';
			foreach ( array( 'total', 'deductions', 'net', 'er_total', 'cost', 'remit' ) as $k ) echo '<td>' . self::m( $x[ $k ] ) . '</td>';
			echo '<td><a href="' . esc_url( self::url( array( 'run' => $r['run'] ) ) ) . '">Open</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** One run's record: who was paid what, and what it cost. */
	private static function render_run( $run ) {
		$all = self::runs();
		if ( ! isset( $all[ $run ] ) ) { echo '<div class="wrap"><p>That pay run is not on record.</p></div>'; return; }
		$r = $all[ $run ];
		$rows = array();
		foreach ( $r['stubs'] as $s ) $rows[] = array( 'name' => $s['name'] . ( $s['contractor'] ? ' (contractor)' : '' ), 'figures' => $s, 'stub' => $s['id'] );
		?>
		<div class="wrap bftd-wrap bftd-pr">
			<p class="bftd-pr-noprint"><a href="<?php echo esc_url( self::url( array() ) ); ?>">Back</a>
				<button class="button" onclick="window.print()">Print or save as PDF</button></p>
			<h1>Pay run, <?php echo esc_html( BFTD_Time::day( $r['pay_date'], 'j F Y' ) ); ?></h1>
			<p>Period <?php echo esc_html( $r['label'] ); ?>. Finalized <?php echo esc_html( substr( $r['run'], 0, 16 ) ); ?>.
				CRA payment due <?php echo esc_html( BFTD_Time::day( BFTD_Payroll_Rates::due_date( $r['pay_date'] ), 'j F Y' ) ); ?>.</p>
			<?php self::table( $rows, $r['sums'] ); ?>
			<h2>Pay stubs in this run</h2>
			<?php self::stub_list( $r['stubs'], true ); ?>
		</div>
		<?php
	}

	private static function stub_list( $stubs, $names ) {
		if ( ! $stubs ) { echo '<p>No pay stubs yet.</p>'; return; }
		echo '<table class="widefat striped bftd-pr-t"><thead><tr><th>Pay date</th>' . ( $names ? '<th>Person</th>' : '' ) . '<th>Period</th><th>Total pay</th><th>Net pay</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $stubs, 0, 100 ) as $s ) {
			echo '<tr><td>' . esc_html( BFTD_Time::day( $s['pay_date'], 'j M Y' ) ) . '</td>' . ( $names ? '<td>' . esc_html( $s['name'] ) . '</td>' : '' )
				. '<td>' . esc_html( self::stub_label( $s ) ) . '</td><td>' . self::m( $s['total'] ) . '</td><td>' . self::m( $s['net'] ) . '</td>'
				. '<td><a href="' . esc_url( self::url( array( 'stub' => $s['id'] ) ) ) . '">Open</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_mine() {
		echo '<div class="wrap bftd-wrap bftd-pr"><h1>My pay stubs</h1>';
		self::stub_list( array_reverse( self::stubs( get_current_user_id() ) ), false );
		echo '</div>';
	}

	/** A stub its own person, or somebody who approves pay, may open. */
	public static function visible_stub( $id ) {
		foreach ( self::stubs() as $s ) {
			if ( $s['id'] === (int) $id ) return ( BFTD_Pay::can_approve() || (int) $s['tutor'] === get_current_user_id() ) ? $s : null;
		}
		return null;
	}

	/** What one line of a stub says it was for. */
	public static function line_text( $l ) {
		$text = BFTD_Pay::kind_label( $l['kind'] );
		if ( BFTD_Pay::TRAINING === $l['kind'] && ! empty( $l['hours'] ) ) $text .= ', ' . self::training_text( $l['hours'], $l['rate'] ?? 0 );
		if ( ! empty( $l['note'] ) && in_array( $l['kind'], array( BFTD_Pay::ADJUSTMENT, BFTD_Pay::TRAINING ), true ) ) $text .= ': ' . $l['note'];
		return $text;
	}

	private static function has_training( $lines ) {
		foreach ( (array) $lines as $l ) if ( BFTD_Pay::TRAINING === ( $l['kind'] ?? '' ) ) return true;
		return false;
	}

	private static function render_stub( $id ) {
		$s = self::visible_stub( $id );
		if ( ! $s ) { echo '<div class="wrap"><p>That pay stub is not yours to see.</p></div>'; return; }

		$b = BFTD_Payroll_Rates::business();
		$year = (int) substr( $s['pay_date'], 0, 4 );
		$y = self::opening( $s['tutor'], $year );
		foreach ( self::stubs( $s['tutor'] ) as $x ) {
			if ( (int) substr( $x['pay_date'], 0, 4 ) === $year && ( $x['pay_date'] . $x['run'] ) <= ( $s['pay_date'] . $s['run'] ) ) $y = self::add( $y, $x );
		}
		$line = function ( $label, $k ) use ( $s, $y ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . self::m( $s[ $k ] ) . '</td><td>' . self::m( $y[ $k ] ) . '</td></tr>';
		};
		?>
		<div class="wrap bftd-wrap bftd-pr bftd-pr-stub">
			<p class="bftd-pr-noprint"><a href="<?php echo esc_url( self::url( array() ) ); ?>">Back</a>
				<button class="button" onclick="window.print()">Print or save as PDF</button></p>
			<h1>Pay statement</h1>
			<p><strong><?php echo esc_html( $b['name'] ); ?></strong><br><?php echo esc_html( $b['address'] ); ?></p>
			<p><strong><?php echo esc_html( $s['name'] ); ?></strong><?php echo $s['contractor'] ? ' (contractor)' : ''; ?><br>
				Period <?php echo esc_html( self::stub_label( $s ) ); ?>, paid <?php echo esc_html( BFTD_Time::day( $s['pay_date'], 'j F Y' ) ); ?></p>
			<table class="widefat striped bftd-pr-t">
				<thead><tr><th>Date</th><th>Work</th><th>Rate and amount</th></tr></thead>
				<tbody>
				<?php foreach ( $s['lines'] as $l ) : ?>
					<tr><td><?php echo esc_html( BFTD_Time::day( $l['on'], 'j M Y' ) ); ?></td>
						<td><?php echo esc_html( self::line_text( $l ) ); ?></td>
						<td><?php echo self::m( $l['amount'] ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">Paid by the session and the reading diagnostic<?php echo self::has_training( $s['lines'] ) ? ', and training by the hour' : ''; ?>, at the rate shown for each. Items: <?php echo (int) count( $s['lines'] ); ?>.</p>
			<table class="widefat striped bftd-pr-t">
				<thead><tr><th></th><th>This pay</th><th>Year to date</th></tr></thead>
				<tbody>
					<?php
					$line( 'Pay for work', 'gross' );
					$line( 'Vacation pay' . ( $s['contractor'] ? '' : ' (' . $s['vacation_pct'] . '%)' ), 'vacation' );
					$line( 'Total pay', 'total' );
					$line( 'CPP', 'cpp' );
					$line( 'CPP2', 'cpp2' );
					$line( 'Employment Insurance', 'ei' );
					$line( 'Income tax', 'tax' );
					$line( 'Total deductions', 'deductions' );
					$line( 'Net pay', 'net' );
					?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
