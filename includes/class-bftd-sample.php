<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Two finished reports, so anybody can see what one looks like.
 *
 * A blank report tells a new tutor nothing about how much to write, how a
 * section reads once it is filled, or what the family actually receives. A
 * finished one answers all three in about thirty seconds.
 *
 * Both are Demo Student (Karl, 1.224.3), shown to staff, families and in
 * ads. The reading diagnostic is a real assessment's results with the name,
 * birth date, school, dates and writing sample made up. The progress report
 * is made up around three reading assessments whose first is another real
 * assessment's scores, with nothing else of that child in it. The two are
 * not the same child's figures. A sample full of "Student A" reads like a
 * form rather than a report.
 *
 * These are plain arrays in the same shape the field store returns, handed
 * to BFTD_Fields::use_fixture, so the sample renders through the ordinary
 * report renderer and cannot look different from the real thing.
 */
class BFTD_Sample {

	/** Ids for the sample's own lesson records. Far outside any real range. */
	const SESSION_BASE = 990000;

	/* The stand-in activity library the sample's lessons point at. */
	const ACTIVITY_BASE = 993000;

	/** The sample's own skill ids, well clear of anything real. */
	const SKILL_BASE = 994000;

	/* The stand-in diagnostic a sample progress report pulls from. Far away
	   from any real post id, the same way the sample lessons are. */
	const DX_ID = 995003;

	/* The progress sample's timeline, in days before today, so it never
	   looks months old: the initial assessment, the middle one, the final
	   one, and sessions twice a week in between up to two days ago. */
	const START_AGO  = 108;
	const MIDDLE_AGO = 55;
	const FINAL_AGO  = 4;

	public static function all() {
		return array(
			'diagnostic' => array(
				'title'   => 'Reading diagnostic, sample',
				// A real assessment with the name changed (Karl, 1.224.3).
				'student' => 'Demo Student',
				'assessed_by' => 'Laurel Sanders',
				'screen'  => BFTD_Schema::SCREEN_REPORT,
				'note'    => 'This is a sample report: a real assessment with the student\'s name changed, so you can see how a finished one reads.',
				'row_note' => 'A real assessment with the student\'s name changed, for training, demonstrations and ads. Nothing in it can be edited.',
				'fields'  => self::diagnostic(),
				'threads' => self::threads( 'diagnostic' ),
				'items'   => array(
					BFTD_Items::PRIORITY => array(
						array(
							'text'    => 'Print the handwriting practice sheet and try five minutes a day',
							'detail'  => 'The "Print Rhythm Leader" sheet is in Resources. Have Demo say each prompt aloud as he writes the letter. Five minutes is plenty.',
							'section' => '',
						),
					),
					BFTD_Items::REVIEW => array(
						array(
							'text'    => 'Read the baseline report before your review call',
							'detail'  => 'You do not need to understand every number. Read the Assessment overview at the top and the instructional plan at the end, and bring any questions to the call.',
							'section' => '',
						),
					),
				),
			),
			'progress' => array(
				'title'   => 'Progress report, sample',
				'student' => 'Demo Student',
				'screen'  => BFTD_Schema::SCREEN_PROGRESS,
				'note'    => 'This is a sample progress report, filled in with real content so you can see how a finished one reads. Nothing here belongs to a student in this dashboard.',
				'fields'  => self::progress(),
				'threads' => self::threads( 'progress' ),
				'eyebrow' => 'Demo Student · Grade 3 · started ' . BFTD_Time::day( self::ago( self::START_AGO ) ) . ' · tutor Laurel Sanders',
				// Skills have a length and activities do not: a child is
				// somewhere along the list of things this practice teaches,
				// while the activity library is the ways of teaching them and
				// nobody goes through all of it.
				'kpis'    => array(
					array( self::held_count(), 'sessions recorded' ),
					array( 14, 'skills we\'re building' ),
					array( 6, 'texts read, up to Grade 4' ),
					array( 18, 'activities completed' ),
				),
				'sessions' => self::lessons(),
				'skills_library' => self::sample_skills_library(),
				// The four tables a progress report builds rather than stores.
				// A sample has no lessons or activities in the database behind
				// it, so it answers these the way it answers its stored fields:
				// from a fixture, cleared the moment the sample is rendered.
				'derived'    => self::derived(),
				'activities' => self::sample_activities(),
				'diagnostic' => self::DX_ID,
				// The sample has no student, so no portal screen of its own to
				// link to. It points at the diagnostic sample, which is the
				// thing a reader of this page actually wants to open.
				'diagnostic_link' => class_exists( 'BFTD_Preview' ) ? BFTD_Preview::sample_url( 'diagnostic' ) : '',
				'posts'      => array( self::DX_ID => self::dx_for_progress() ),
				'items'   => array(
					BFTD_Items::PRIORITY => array(
						array(
							'text'    => 'Listen to an audiobook together, twenty minutes, eyes on the text',
							'detail'  => 'Any book Demo enjoys, read above his own reading level. The point is his eyes following the printed words while he hears them.',
							'section' => '',
							'checked' => 1,
						),
						array(
							'text'    => 'Bring the reading log to the next session',
							'detail'  => '',
							'section' => '',
						),
					),
					BFTD_Items::REVIEW => array(
						array(
							'text'    => 'Look through the skills covered map before the next call',
							'detail'  => 'The orange squares are the sessions a skill was first taught. The pale ones after it are every session it came back in. That spacing is the programme working as intended.',
							'section' => '',
						),
					),
				),
			),
		);
	}

	public static function get( $which ) {
		$which = trim( (string) $which, '-' );
		$all   = self::all();
		if ( ! $which ) $which = 'diagnostic';
		return isset( $all[ $which ] ) ? $all[ $which ] : null;
	}

	/* ------------------------------------------------------------------ */
	/* Demo Student, reading diagnostic                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Mocked conversations, so the sample shows the part families use most.
	 *
	 * A question belongs where it was asked, and the whole point of putting
	 * a thread inside every section is that a parent reading about spelling
	 * can ask about spelling without leaving the paragraph. A sample with
	 * empty threads everywhere shows the box but not the reason for it.
	 */
	private static function threads( $which ) {
		if ( 'diagnostic' === $which ) {
			return array(
				'dxsec-1' => array(
					array(
						'name' => 'Demo Parent', 'mine' => true, 'when' => '3 days ago',
						'title' => self::ago_title( 11, '7:42 PM' ),
						'body'  => 'Is 25 out of 40 as far behind as it sounds? He has always been slow at writing and I assumed that was just him.',
					),
					array(
						'name' => 'Laurel Sanders', 'when' => '3 days ago',
						'title' => self::ago_title( 11, '9:15 PM' ),
						'body'  => 'It is behind, but it is the most fixable thing on this report. Handwriting speed responds to a few minutes of the right practice per session, and it is not a measure of how bright he is. What it does do is slow everything else down, which is why we start here.',
					),
				),
				'dxsec-2' => array(
					array(
						'name' => 'Demo Parent', 'mine' => true, 'when' => '2 days ago',
						'title' => self::ago_title( 10, '8:02 PM' ),
						'body'  => 'What does /k/ /a/ /t/ mean when it is written with the slashes?',
					),
					array(
						'name' => 'Laurel Sanders', 'when' => '2 days ago',
						'title' => self::ago_title( 10, '8:40 PM' ),
						'body'  => 'Slashes mean the <b>sound</b> rather than the letter. So /k/ is the sound at the start of cat and also at the start of kite, even though they are spelled differently.',
					),
				),
				'dxsec-5' => array(
					array(
						'name' => 'Demo Parent', 'mine' => true, 'when' => '2 days ago',
						'title' => self::ago_title( 10, '8:11 PM' ),
						'body'  => 'Ten out of twenty five was hard to read. Should we be doing spelling lists at home?',
					),
					array(
						'name' => 'Laurel Sanders', 'when' => '2 days ago',
						'title' => self::ago_title( 10, '8:52 PM' ),
						'body'  => 'Please do not. Lists ask him to memorise words he cannot yet hear the sounds in, so they tend to confirm to a child that spelling is something they are bad at. The errors are what tell me which patterns to teach first.',
					),
				),
			);
		}
		return array(
			'sec-progress-overview' => array(
				array(
					'name' => 'Demo Parent', 'mine' => true, 'when' => '5 days ago',
					'title' => self::ago_title( self::MIDDLE_AGO - 2, '8:02 PM' ),
					'body'  => 'Reading speed went from 12 to 64. Is that on track, or should it be faster by now?',
				),
				array(
					'name' => 'Laurel Sanders', 'when' => '5 days ago',
					'title' => self::ago_title( self::MIDDLE_AGO - 3, '8:40 AM' ),
					'body'  => 'That is more than fifty words a minute in seven weeks, which is ahead of where I expected him. The Grade 3 benchmark is 112, so he is not there yet, but the shape of the line matters more than the number and this line is steep.',
				),
			),
			'sec-activity-map' => array(
				array(
					'name' => 'Demo Parent', 'mine' => true, 'when' => '8 days ago',
					'title' => self::ago_title( 30, '6:48 PM' ),
					'body'  => 'Why do some skills keep coming back after they were taught? I thought once he had it we would move on.',
				),
				array(
					'name' => 'Laurel Sanders', 'when' => '8 days ago',
					'title' => self::ago_title( 29, '11:20 AM' ),
					'body'  => 'That spacing is deliberate. A skill met once is recognised, a skill met again three sessions later is owned. It is the difference between this and a programme that gates each step until it is mastered and then never returns to it.',
				),
			),
		);
	}

	/**
	 * The six assessment sections, written out in full.
	 *
	 * A sample report exists to show a family what a finished one reads
	 * like, so an abridged section teaches nobody anything. Each of these
	 * carries what the design gives a section: what the task was and why
	 * it matters, the result as a table, the tutor's notes, and how the
	 * method addresses what was found.
	 */
	private static function dx_bodies() {
		return array(
			// Only what the tutor typed. Every introduction and every "How our
			// method helps" comes from the schema, so the sample cannot drift
			// from what a real report says.
			'dxsec-6' => array( 'body_after' => <<<'HTML'
<p>Grammar: "We skate board" should be "We skateboard" or "We go skateboarding." Skateboard is one word, and after "go" the activity takes -ing.</p>
<p>As the subject of a sentence "Me and my friends" should read "My friends and I."</p>
<p>Writing prompt: Demo used the sentence-starter provided by tutor: "My favourite activity is ..." Prompted a second time to write a second sentence: "Do you do it alone, with friends, or as a competition?</p>
HTML,
			),
		);
	}

	/**
	 * A real initial diagnostic with anything that could identify the student
	 * changed (Karl, 1.224.3: "Strip identifiers"): the scores, marks and
	 * ticks are real; the name, birth date, school, dates and the words of
	 * the writing sample are made up.
	 */
	private static function diagnostic() {
		$sample_img = array( BFTD_URL . 'assets/img/work-sample.svg' );
		$out = array(

			// The student's own record, which the heading line draws on.
			'student' => array(
				// Made up: nothing here identifies the real student.
				'birth_date' => '2015-04-17',
				'school'     => 'Cedar Hollow Elementary',
				'grade'      => '6',
			),

			// The overview is the practice's standing wording, from the schema.
			'sec-assessment-overview' => array(
				'kind'        => 'initial',
				'assessed_on' => self::ago( 12 ),
				'assessed_by' => '',
			),

			'dxsec-1' => array(
				'score'   => '25',
				'written' => '26',
				'marking' => array(
					'lowercase' => array( 'mark' => 'yes', 'note' => '' ),
					'bottom_up' => array( 'mark' => '', 'note' => 'Not an issue. Formed letters top to bottom' ),
					'capitals'  => array( 'mark' => 'yes', 'note' => 'Some capital/lower-case confusion. 4 letters written as capital letters: K, N, O, P.' ),
					'direction' => array( 'mark' => '', 'note' => 'Directionality not an issue. Lifted pencil when formed and instead of a continuous flow (no lifting pencil)' ),
					'omitted'   => array( 'mark' => 'yes', 'note' => 'wrote S for X' ),
				),
				'notes_picks' => array( 'benchmark:below', 'behaviour:polite' ),
			),

			'dxsec-2' => array(
				'score'        => '35',
				'score_of'     => '36',
				'errors_seen'  => array( 'strong', 'unfamiliar', 'confident', 'omits' ),
				'errors_notes' => array( 'omits' => 'Not an established pattern. Missed only 1 sound out of 36.' ),
				'notes_picks'  => array( 'behaviour:polite' ),
			),

			'dxsec-3' => array(
				'score'         => 'grade-1',
				'instructional' => 'grade-3',
				'frustration'   => 'grade-4',
				'notes_picks'   => array( 'level:two', 'behaviour:polite' ),
			),

			'dxsec-4' => array(
				'form'          => 'passage',
				'grade_read'    => 'grade-2',
				'words'         => '79',
				'errors'        => '3',
				'norm'          => 'grade-6',
				'images'        => $sample_img,
				'notes_passage' => array( 'behaviour:polite', 'sounded:flat', 'sounded:skipped', 'speed:two' ),
			),

			'dxsec-5' => array(
				'word_list'    => 'grade-2',
				'spellings'    => '81',
				'spellings_of' => '99',
				'score'        => '10',
				'score_of'     => '25',
				'challenges'   => array(
					'reversals'      => array( 'value' => 'no' ),
					'omits'          => array( 'value' => 'yes', 'note' => 'In the word judge, the final sound /j/ not represented. Wrote "ie" for "dge."' ),
					'inserts'        => array( 'value' => 'yes', 'note' => 'Added /i/ as in bit to his spelling of nurse. Spelled it (nris)' ),
					'basic'          => array( 'value' => 'no' ),
					'multi'          => array( 'value' => 'yes' ),
					'order'          => array( 'value' => 'no' ),
					'reversed'       => array( 'value' => 'no' ),
					'vowels'         => array( 'value' => 'no' ),
					'conventions'    => array( 'value' => 'yes', 'note' => 'Example: how to spell /j/ and /ch/ at the end of a word' ),
					'affixes'        => array( 'value' => 'yes', 'note' => 'example: -tion in nation' ),
					'matches_sounds' => array( 'value' => 'yes', 'note' => 'identified every sound. Only exception: added to his spelling of nurse' ),
				),
				'images'      => $sample_img,
				'notes_picks' => array( 'behaviour:polite' ),
			),

			'dxsec-6' => array(
				'conventions' => array(
					'indent'      => array( 'value' => 'na',  'note' => 'sample too short to assess' ),
					'caps_start'  => array( 'value' => 'yes' ),
					'caps_proper' => array( 'value' => 'na',  'note' => 'No proper nouns were used.' ),
					'end_punct'   => array( 'value' => 'yes' ),
					'other_punct' => array( 'value' => 'na',  'note' => 'No additional punctuation was required. Sample too short to assess.' ),
					'spaces'      => array( 'value' => 'yes' ),
					'complete'    => array( 'value' => 'yes' ),
					'grammar'     => array( 'value' => 'no',  'note' => 'See Notes below' ),
					'order'       => array( 'value' => 'na',  'note' => 'sample too short to assess' ),
					'each_sound'  => array( 'value' => 'no',  'note' => 'missed spelling of 3 sounds in the word "afternoon:" /t/, /er/ and /n/' ),
					// Stored the way the editor stores a cross on this row:
					// it has spelling errors.
					'misspelled'  => array( 'value' => 'yes', 'note' => 'spelled FAVRET for favourite, AFUNOON for afternoon, SKAT for skate, FRENDS for friends, PRACTISE for practice' ),
					'multisyll'   => array( 'value' => 'yes', 'note' => 'favourite, afternoon, practice. Skateboard not counted because wrote it as two separate words. Great effort using multisyllable words!' ),
				),
				'images'      => $sample_img,
				'notes_picks' => array( 'behaviour:polite', 'idea:prompted', 'support:starter' ),
			),

			'sec-strengths-areas-for-growth' => array(
				'strengths_picks' => self::picks( array(
					'Handwriting'        => array( 'No letter reversals — None of the letters were mirrored or flipped. e.g. b/d, p/q, n/u, s, z, j, J, N, / e, g, k, a', 'Writes the alphabet in the correct order' ),
					'Phonemic Awareness' => array( 'Separates simple three-sound words (CVC) into sounds with complete accuracy: e.g., sat, rug, win', 'Separates words with consonant blends into sounds accurately: e.g., fast, school' ),
					'Spelling'           => array( 'Spells every sound in simple three-sound words (CVC)', 'Writes the spellings for each sound in the correct order', 'Spells short vowel sounds correctly, as in bat, bet, bit, bot, but', 'Attempts every spelling word' ),
					'Writing'            => array( 'Attempts longer, multisyllable words in writing' ),
					'Personal'           => array( 'Keeps going when tasks get difficult', 'Polite and respectful' ),
				) ),
				'growth_picks' => self::picks( array(
					'Handwriting' => array( 'Handwriting automaticity. Letter-writing speed is below benchmark', 'Writing letters in alphabet in order. Some letters skipped or out of sequence', 'Lowercase letter formation. Some letters not yet shaped correctly', 'Mixes up upper-case and lower-case letters' ),
					'Word Reading Level (San Diego Quick Assessment)' => array( 'Reads word lists well below enrolled grade level' ),
					'Reading Fluency' => array( 'Reading rate (words correct per minute) well below enrolled grade level', 'Reading with expression and natural phrasing (prosody)' ),
					'Spelling'        => array( 'Leaving out sounds when spelling', 'Adding extra sounds when spelling', '2-4 letter advanced spellings (e.g., ee, igh, eigh)', 'Spelling word endings — e.g., <ed>, <tion>, <ous>, <ate>' ),
					'Writing'         => array( 'Coming up with a writing idea independently', 'Grammar in writing', 'Using descriptive words to add detail' ),
				) ),
			),

			// The recommended approach is the practice's standing wording, so
			// there is nothing to give it but its place (1.233.1).
			'sec-recommended-approach' => array(),

			'sec-instructional-plan' => array(
				'intro' => '<p>The diagnostic showed Demo&#8217;s strengths and the areas that need more support. This plan turns those results into next steps and sets out the skills we&#8217;ll focus on. Each activity builds several skills at once. Reading and spelling are taught through sounds, not letter names. Patterns and strategies, not rules. Steady forward movement with spiral review, not having to master each step before moving on. Together, these speed up reading and spelling progress. Along the way, you&#8217;ll get regular updates.</p>',
				// Every line of the practice's list but the one for an emerging reader.
				'lines' => array_values( array_filter( BFTD_Schema::master_lines( 'sec-instructional-plan', 'lines' ), function ( $l ) {
					return 0 !== strpos( wp_strip_all_tags( (string) $l ), 'As the student is an emerging reader' );
				} ) ),
				'gaps'  => array( 'gaps:letters', 'gaps:fluency', 'gaps:multi', 'gaps:endings', 'gaps:rules', 'gaps:applying', 'gaps:writing' ),
			),

		);

		foreach ( self::dx_bodies() as $sid => $parts ) {
			if ( isset( $out[ $sid ] ) ) $out[ $sid ] = array_merge( $out[ $sid ], $parts );
		}
		return $out;
	}

	/** A date so many days before today, Y-m-d, in the site's time zone. */
	public static function ago( $days ) {
		return BFTD_Time::add_days( BFTD_Time::today(), -(int) $days );
	}

	/** "Thursday, 26 November 2026 at 7:42 PM", so many days ago. */
	private static function ago_title( $days, $time ) {
		return BFTD_Time::day( self::ago( $days ), 'l, j F Y' ) . ' at ' . $time;
	}

	/** A tick list as saved: heading => items, as array( h, t ) pairs. */
	private static function picks( $lists ) {
		$out = array();
		foreach ( $lists as $h => $items ) foreach ( $items as $t ) $out[] = array( 'h' => $h, 't' => $t );
		return $out;
	}

	/**
	 * The sixteen lessons behind Demo's progress report.
	 *
	 * Real enough to demonstrate the parts of the report that are built from
	 * lesson records rather than typed: the coverage map, the counts across
	 * the top, and the session stream. Activities repeat on a spiral, which is
	 * the whole point of the map, so the dates and the repeats are the ones
	 * from the programme rather than invented.
	 */
	/**
	 * The stand-in activity library the sample's lessons point at.
	 *
	 * A finished report names its activities the way the library names them:
	 * track, number, name. A sample whose lessons carried typed names showed
	 * "Sound Lines" where a real report shows "Track 1 · 2 · Sound Lines",
	 * which is exactly the thing a sample is for and exactly what it was
	 * getting wrong.
	 *
	 * Numbered within each track, because that is how the programme numbers
	 * them: each track counts its own from one.
	 */
	/**
	 * Which skills each activity builds.
	 *
	 * The same map the spiral used to be generated from, moved onto the
	 * activities themselves — which is where a real practice keeps it. The
	 * sample's grid, the skills named on each session record and the summary
	 * above them are now all read off this one map by the real code, so they
	 * cannot tell a parent three versions of the same term.
	 */
	private static function teaches() {
		return array(
			'Alphabet Handwriting Practice'         => array( 'Forming lowercase letters automatically' ),
			'Handwriting Fluency with a Metronome'  => array( 'Forming lowercase letters automatically', 'Writing evenly and without effort' ),
			'1 to 4 Letters Spell a Sound'          => array( 'One sound can be spelled by several letters' ),
			'Phoneme Manipulation: Deletion'        => array( 'Holding the sounds of a word in order' ),
			'Listen, Tally, Say, Write (LTSW)'      => array( 'Holding the sounds of a word in order', 'Writing every sound heard' ),
			'Sound Lines'                           => array( 'Mapping sounds to their spellings' ),
			'Multisyllable Sound Lines'             => array( 'Mapping sounds to their spellings', 'Reading a long word by chunk' ),
			'Multisyllable Split Word Reading'      => array( 'Reading a long word by chunk' ),
			'Multisyllable Spelling'                => array( 'Reading a long word by chunk', 'Writing every sound heard' ),
			'Consonant-e Pattern'                   => array( 'Reading a spelling pattern as a pattern' ),
			'Double Consonant'                      => array( 'Reading a spelling pattern as a pattern' ),
			'Same Sound / Different Spelling'       => array( 'Reading a spelling pattern as a pattern', 'Flexing a sound until the word makes sense' ),
			'Same Spelling / Different Sound'       => array( 'Flexing a sound until the word makes sense' ),
			'Homophones'                            => array( 'Letting meaning decide the spelling' ),
			'High Frequency Words'                  => array( 'Reading common words by their sounds' ),
			'Read, Read Back, Read Again'           => array( 'Reading a passage smoothly' ),
			'Sound Search Activity'                 => array( 'Finding a pattern in a real text' ),
			'KAT Practice (Knowledge Acquisition and Transformation)' => array( 'Finding and expanding the main idea of a text' ),
		);
	}

	/**
	 * The sample's skill library, in the shape BFTD_Skills::all() returns:
	 * id => array( number, name, track, group ), in first-taught order.
	 *
	 * Each skill takes the track of the first activity that teaches it, and
	 * is numbered in that track from one. The ones still ahead are Track 1.
	 * It used to be id => name, which stopped working when skills gained
	 * numbers and tracks: the real skills code reads a row, and the sample
	 * preview died on the first skill name it looked up.
	 */
	public static function sample_skills_library() {
		$t23   = self::sample_t23();
		$track = array();
		foreach ( self::teaches() as $activity => $skills ) {
			foreach ( $skills as $name ) {
				if ( ! isset( $track[ $name ] ) ) $track[ $name ] = isset( $t23[ $activity ] ) ? 't23' : 't1';
			}
		}
		$out = array();
		$n   = array( 't1' => 0, 't23' => 0 );
		foreach ( self::sample_skill_names() as $id => $name ) {
			$t = isset( $track[ $name ] ) ? $track[ $name ] : 't1';
			$out[ $id ] = array(
				'number' => ++$n[ $t ],
				'name'   => $name,
				'track'  => $t,
				'group'  => 'skill',
			);
		}
		return $out;
	}

	/**
	 * The sample's skill names: id => name, in first-taught order.
	 *
	 * The ones the sample's activities build, and then the ones still ahead of
	 * this child. Without the second group the library was exactly the list
	 * Demo had already reached, and the stat tile read "14 of 14" — a child
	 * eight weeks into a year being shown a finished programme, which is the
	 * one thing a sample must not say.
	 */
	private static function sample_skill_names() {
		$out = array();
		$id  = self::SKILL_BASE;
		foreach ( self::teaches() as $skills ) {
			foreach ( $skills as $name ) {
				if ( ! in_array( $name, $out, true ) ) $out[ ++$id ] = $name;
			}
		}
		foreach ( array(
			'Reading a compound word as two words',
			'Hearing a syllable break',
			'Spelling a plural',
			'Reading a contraction',
			'Keeping a long sentence in mind to its end',
			'Reading dialogue as speech',
			'Writing a paragraph that holds together',
			'Working out a word from the sentence around it',
		) as $name ) {
			if ( ! in_array( $name, $out, true ) ) $out[ ++$id ] = $name;
		}
		return $out;
	}

	/** The id the sample's library holds for a skill name. */
	private static function skill_id( $name ) {
		$found = array_search( $name, self::sample_skill_names(), true );
		return $found ? (int) $found : 0;
	}

	/**
	 * The sample activities in Tracks 2 and 3, by name. Everything not named
	 * here is Track 1, which is the foundational programme and most of what a
	 * first term is. Read by the activities and by the skills they teach.
	 */
	private static function sample_t23() {
		return array(
			'Sound Search Activity'         => true,
			'KAT Practice (Knowledge Acquisition and Transformation)' => true,
			'Homophones'                    => true,
		);
	}

	private static function sample_activities() {
		$t23 = self::sample_t23();

		$about   = self::activity_notes();
		$teaches = self::teaches();
		$out     = array();
		$n       = array( 't1' => 0, 't23' => 0 );
		$id      = self::ACTIVITY_BASE;

		foreach ( $about as $name => $words ) {
			$track  = isset( $t23[ $name ] ) ? 't23' : 't1';
			$skills = array();
			foreach ( isset( $teaches[ $name ] ) ? $teaches[ $name ] : array() as $sk ) {
				$sid = self::skill_id( $sk );
				if ( $sid ) $skills[] = $sid;
			}
			$out[ ++$id ] = array(
				'number' => ++$n[ $track ],
				'name'   => $name,
				'track'  => $track,
				'about'  => $words,
				'skills' => $skills,
			);
		}
		return $out;
	}

	/** The id the sample's lessons point at for a given activity name. */
	private static function activity_id( $name ) {
		foreach ( self::sample_activities() as $id => $one ) {
			if ( $one['name'] === $name ) return $id;
		}
		return 0;
	}

	private static function activity_notes() {
		return array(
			'Alphabet Handwriting Practice' => 'Five minutes of printing the lowercase alphabet, said aloud as it is written. The aim is motor memory, not neatness: once letter formation is automatic it stops competing for attention and frees the brain for reading and spelling.',
			'1 to 4 Letters Spell a Sound' => 'One sound can be spelled by one, two, three or four letters. Once a child expects that, words like night and eight stop being exceptions to memorise and become patterns to read.',
			'Phoneme Manipulation: Deletion' => 'Saying a word, then saying it again with one sound removed. It sounds like a game and it is the clearest measure we have of whether a child can hold a word\'s sounds in order.',
			'Sound Lines' => 'Drawing a line under each sound in a word, then writing the spelling above it. It makes the invisible visible: how many sounds are in the word, and which letters are doing which job.',
			'Consonant-e Pattern' => 'The pattern in cake, ride and hope, taught as a pattern rather than as a rule about a silent e.',
			'Double Consonant' => 'When a sound is spelled with two of the same letter, as in happy or bell, and why that is not random.',
			'Same Sound / Different Spelling' => 'The sound /ee/ can be spelled ee, ea, y, ie or ey. Sorting words by sound rather than by spelling is what makes English look logical instead of arbitrary.',
			'Multisyllable Sound Lines' => 'Sound lines applied to longer words, one chunk at a time, so a word like fantastic is read rather than guessed at.',
			'Read, Read Back, Read Again' => 'Read a line, read it back, read it again. Three passes turn slow decoding into fluent reading in a few minutes, without any speed drilling.',
			'Sound Search Activity' => 'Hunting for every spelling of one sound in a real text. It moves a pattern from a worksheet into the books a child is actually reading.',
			'Handwriting Fluency with a Metronome' => 'Once every letter can be formed correctly, a metronome adds a steady rhythm. Still untimed, still practice, but it builds the evenness that makes writing effortless.',
			'Multisyllable Split Word Reading' => 'Splitting a long word between two chunks, reading each, then blending. A strategy for any unfamiliar word rather than a list to learn.',
			'Same Spelling / Different Sound' => 'The letters ea say something different in dream, bread and great. Children learn to flex the sound until the word makes sense, which is what proficient readers do.',
			'KAT Practice (Knowledge Acquisition and Transformation)' => 'A comprehension routine on real text: work out how it is organised, put its main idea in a sentence, build on it, then answer a question the text only implies.',
			'High Frequency Words' => 'The words that appear most often, taught by their sounds and spellings like every other word, not memorised as shapes.',
			'Listen, Tally, Say, Write (LTSW)' => 'Listen to the word, tally its sounds, say it, write it. Four steps that catch the sounds a child would otherwise leave out.',
			'Homophones' => 'Words that sound the same and are spelled differently, sorted by meaning: their, there and they\'re stop being a trap once the meaning drives the spelling.',
			'Multisyllable Spelling' => 'Spelling long words by chunk, saying as you write, with immediate correction. It is how a child gets from reading a word to owning it.',
		);
	}

	/**
	 * Tuesdays and Thursdays from the initial assessment to two days ago,
	 * less the one the family moved, which is made up the day after.
	 */
	private static function session_days() {
		$days = array();
		for ( $d = self::START_AGO - 1; $d >= 2; $d-- ) {
			$ymd = self::ago( $d );
			if ( in_array( BFTD_Time::weekday( $ymd ), array( 2, 4 ), true ) ) $days[] = $ymd;
		}
		return $days;
	}

	/** The session the family moved: the eleventh, made up the next day. */
	private static function moved() {
		$days = self::session_days();
		return array( 'on' => $days[10], 'madeup' => BFTD_Time::add_days( $days[10], 1 ) );
	}

	/** How many sessions went ahead. */
	public static function held_count() {
		return count( self::session_days() );
	}

	private static function lessons() {
		$cycle = array(
			1 => array( array( array( 'Alphabet Handwriting Practice', 1 ), array( '1 to 4 Letters Spell a Sound', 1 ), array( 'Phoneme Manipulation: Deletion', 1 ), array( 'Sound Lines', 1 ), array( 'Consonant-e Pattern', 1 ) ) ),
			2 => array( array( array( 'Double Consonant', 1 ) ) ),
			3 => array( array( array( 'Phoneme Manipulation: Deletion', 0 ), array( 'Same Sound / Different Spelling', 1 ), array( 'Multisyllable Sound Lines', 1 ) ) ),
			4 => array( array( array( 'Sound Lines', 0 ) ) ),
			5 => array( array( array( 'Alphabet Handwriting Practice', 0 ), array( 'Read, Read Back, Read Again', 1 ), array( 'Sound Search Activity', 1 ) ) ),
			6 => array( array( array( 'Alphabet Handwriting Practice', 0 ), array( 'Read, Read Back, Read Again', 0 ) ) ),
			7 => array( array( array( 'Alphabet Handwriting Practice', 0 ), array( 'Phoneme Manipulation: Deletion', 0 ), array( 'Read, Read Back, Read Again', 0 ) ) ),
			8 => array( array( array( 'Handwriting Fluency with a Metronome', 1 ), array( 'Multisyllable Split Word Reading', 1 ) ) ),
			9 => array( array( array( 'Phoneme Manipulation: Deletion', 0 ), array( 'Multisyllable Sound Lines', 0 ), array( 'Handwriting Fluency with a Metronome', 0 ), array( 'Same Spelling / Different Sound', 1 ) ) ),
			10 => array( array( array( 'Handwriting Fluency with a Metronome', 0 ), array( 'Multisyllable Split Word Reading', 0 ) ) ),
			11 => array( array( array( 'Read, Read Back, Read Again', 0 ) ) ),
			12 => array( array( array( 'KAT Practice (Knowledge Acquisition and Transformation)', 1 ) ) ),
			13 => array( array( array( 'Phoneme Manipulation: Deletion', 0 ), array( 'KAT Practice (Knowledge Acquisition and Transformation)', 0 ), array( 'High Frequency Words', 1 ) ) ),
			14 => array( array( array( 'Same Sound / Different Spelling', 0 ), array( 'High Frequency Words', 0 ), array( 'Listen, Tally, Say, Write (LTSW)', 1 ) ) ),
			15 => array( array( array( 'Homophones', 1 ) ) ),
			16 => array( array( array( 'Read, Read Back, Read Again', 0 ), array( 'KAT Practice (Knowledge Acquisition and Transformation)', 0 ), array( 'Multisyllable Spelling', 1 ) ) ),
		);

		/*
		 * One session that did not go ahead.
		 *
		 * It is a record like any other, because that is what it is: the
		 * missed table and the attendance figures are both counted off these
		 * sessions now rather than written out separately, so a sample with
		 * nothing but attended sessions would show an empty missed table and
		 * a clean sheet — neither of which demonstrates anything.
		 */
		// Every session day, each taking the next lesson of the cycle; the
		// moved one is held the day after instead.
		$moved = self::moved();
		$plan  = array();
		foreach ( self::session_days() as $i => $day ) {
			$plan[ $i + 1 ] = array( $day === $moved['on'] ? $moved['madeup'] : $day, $cycle[ ( $i % 16 ) + 1 ][0] );
		}

		$cancelled = array(
			9999 => array(
				'session_date'   => $moved['on'],
				'status'         => 'rescheduled',
				'missed_by'      => 'family',
				'missed_why'     => 'Family away',
				'missed_madeup'  => $moved['madeup'],
				// Stamped on save in a real practice. Written out here because
				// the sample has no save to stamp it.
				'missed_marked_by' => 0,
				'missed_marked_at' => BFTD_Time::add_days( $moved['on'], -1 ) . ' 09:12:00',
			),
		);

		$notes = array(
			1 => 'We began with the alphabet timing, then moved straight into sound lines using words from Demo\'s own speech. He was cautious at first and much more willing by the end of the fifty minutes.',
			5 => 'Read, Read Back, Read Again on The Yucky Feeling. First pass was effortful, third pass was smooth and expressive. Demo noticed the difference himself, which matters more than the timing.',
			9 => 'Multisyllable sound lines on four and five syllable words. Demo\'s instinct is still to guess from the first letter, and he is catching himself doing it, which is the step before stopping.',
			13 => 'KAT practice on Rook of the Pines. Demo summarised page two back to me with no prompting.',
			16 => 'Multisyllable spelling introduced, then straight into a Grade 4 text. He read it.',
		);
		// What used to be "what to do at home" is the homework, since the
		// lesson screen no longer asks for both.
		$homework = array(
			1 => 'Five minutes of the printing sheet, saying each prompt aloud. Nothing else this week.',
			5 => 'Twenty minutes of audiobook with eyes on the printed text. Any book he enjoys.',
			9 => 'Keep going with the audiobook. If he wants to read aloud to you, let him pick something easy.',
			13 => 'Ask him what happened first in whatever he is reading. One question is enough.',
			16 => 'Nothing new. Keep the audiobook going over the break.',
		);

		// What was read in which lesson. The reading log on the family's report
		// is built from these, so the two cannot disagree.
		$read = array(
			5  => array( array( 'title' => 'The Yucky Feeling', 'level' => 'Grade 1' ),
			             array( 'title' => 'Sammy and the Yucky Feeling', 'level' => 'Grade 2' ) ),
			6  => array( array( 'title' => 'A Time at the Lake', 'level' => 'Grade 2' ) ),
			7  => array( array( 'title' => 'The Mean Green Dragon', 'level' => 'Grade 3' ) ),
			11 => array( array( 'title' => 'Rook of the Pines', 'level' => 'Grade 4' ) ),
			12 => array( array( 'title' => 'Rook of the Pines', 'level' => 'Grade 4' ) ),
			13 => array( array( 'title' => 'Rook of the Pines', 'level' => 'Grade 4' ),
			             array( 'title' => 'A Time at the Lake', 'level' => 'Grade 2' ) ),
			16 => array( array( 'title' => 'This is North America', 'level' => 'Grade 4' ) ),
			22 => array( array( 'title' => 'The Mean Green Dragon', 'level' => 'Grade 3' ) ),
			27 => array( array( 'title' => 'This is North America', 'level' => 'Grade 4' ) ),
		);

		// Morphology matrices studied, so the sample shows the band they build
		// on the family's report (1.172).
		$matrices = array(
			12 => array( array( 'matrix' => '<sign>' ) ),
			14 => array( array( 'matrix' => '<struct>' ) ),
			16 => array( array( 'matrix' => '<port>' ), array( 'matrix' => '<sign>' ) ),
		);

		$out = array();
		foreach ( $plan as $n => $row ) {
			list( $date, $acts ) = $row;

			// Pointing at the library, the way a real lesson does. Which one
			// was the first to use an activity is worked out by the report
			// itself, across the whole term, so nothing here says so.
			$rows = array();
			foreach ( $acts as $a ) {
				$id = self::activity_id( $a[0] );
				if ( $id ) $rows[] = array( 'id' => (string) $id, 'note' => '' );
			}

			$out[ self::SESSION_BASE + $n ] = array( 'session' => array(
				'session_date' => $date,
				'status'       => 'held',
				'notes'        => isset( $notes[ $n ] ) ? $notes[ $n ] : '',
				'homework'     => isset( $homework[ $n ] ) ? $homework[ $n ] : '',
				'activities'   => $rows,
				// Texts are recorded on the lesson that read them, so the
				// sample's lessons carry them too rather than the reading log
				// appearing from nowhere.
				'texts'        => isset( $read[ $n ] ) ? $read[ $n ] : array(),
				'matrices'     => isset( $matrices[ $n ] ) ? $matrices[ $n ] : array(),
			) );
		}

		foreach ( $cancelled as $n => $record ) {
			$out[ self::SESSION_BASE + $n ] = array( 'session' => $record );
		}

		// Oldest first, which is the order a real report reads them back in.
		// The cancelled one belongs where it happened rather than on the end,
		// or the fixture disagrees with every screen that draws it.
		uasort( $out, function ( $a, $b ) {
			return strcmp( $a['session']['session_date'], $b['session']['session_date'] );
		} );
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Demo Student, the tables a progress report builds                      */
	/* ------------------------------------------------------------------ */

	/**
	 * The stand-in reading diagnostic the sample progress report pulls from.
	 *
	 * Only what that pull actually shows: the overview a parent reads and the
	 * six scores the cards are drawn from. The full written sections live on
	 * the diagnostic sample, which is where the link goes.
	 */
	private static function dx_for_progress() {
		return array(
			'sec-assessment-overview' => array(
				'kind'        => 'final',
				'assessed_on' => self::ago( self::FINAL_AGO ),
				'overview'    => '<p>Demo&#8217;s final assessment shows every one of the six areas has moved a long way since he started. He began reading at Preprimer, twelve words a minute on the Kindergarten word list, and hearing 16 of the 36 sounds in the segmenting task. He now reads at Grade 3, his own grade, at 119 correct words a minute on a Grade 3 passage, above the Grade 3 benchmark of 112, and hears every sound.</p>'
					. '<p>His reading grade level is the number families ask about most, and the slowest to move, so three levels in this time is an outstanding result.</p>',
			),
			'dxsec-1' => array( 'score' => '42', 'written' => '43' ),
			'dxsec-2' => array( 'score' => '36', 'score_of' => '36' ),
			'dxsec-3' => array( 'score' => 'grade-3' ),
			// Fluency is the words read less the errors, and writing is a
			// count of the points marked yes, so neither is given a score.
			'dxsec-4' => array( 'form' => 'passage', 'grade_read' => 'grade-3', 'words' => '122', 'errors' => '3', 'norm' => 'grade-3' ),
			'dxsec-5' => array( 'word_list' => 'grade-3', 'spellings' => '93', 'spellings_of' => '99', 'score' => '21', 'score_of' => '25' ),
			'dxsec-6' => array(
				'conventions' => self::writing_marks( array(
					'indent' => 'yes', 'caps_start' => 'yes', 'caps_proper' => 'yes', 'end_punct' => 'yes',
					'other_punct' => 'yes', 'spaces' => 'yes', 'complete' => 'yes', 'grammar' => 'yes',
					'order' => 'yes', 'each_sound' => 'yes', 'misspelled' => 'no', 'multisyll' => 'yes',
				) ),
			),
		);
	}
	/** A checklist answer set, in the shape the checklist field stores. */
	private static function writing_marks( $answers ) {
		$out = array();
		foreach ( $answers as $key => $value ) $out[ $key ] = array( 'value' => $value, 'note' => '' );
		return $out;
	}

	/**
	 * The four derived tables, for a report with no records behind it.
	 *
	 * These are what BFTD_Derived would read off Demo's lessons, activities and
	 * diagnostics if he had any. Written out here so the sample shows the real
	 * shape of each one — including the parts that only appear once there is
	 * something to say, like a text read in more than one lesson.
	 */
	private static function derived() {
		return array(
			// Only the two that cannot be built. Everything else on this list
			// used to be written out here and is now read off the sample's own
			// sessions by the real code: the reading log, the skills, the
			// missed table and the attendance figures. A sample that carries
			// its answers cannot show a family what the code does with theirs,
			// and it drifts — this one charted a mark out of forty for a
			// section that marks sixteen.
			//
			// The two that remain are readings of the child, which no amount
			// of session records can produce.
			'milestones' => self::sample_milestones(),
			'journey'    => self::sample_journey(),
			'fluency'    => self::sample_fluency(),
		);
	}

	/**
	 * The same journey in words a minute.
	 *
	 * The figures are the sample diagnostic's own: forty words a minute at the
	 * baseline, sixty four at the reassessment, which is what the overview on
	 * that card says in words. Demo is in Grade 3, so the benchmark he is
	 * heading for is the Grade 3 one.
	 */
	private static function sample_fluency() {
		$target = BFTD_Schema::grade_target_wcpm( '3' );
		$p = function ( $id, $kind, $when, $ago, $wpm, $total ) {
			$on = self::ago( $ago );
			return array( 'report' => $id, 'kind' => $kind, 'when' => $when, 'on' => $on, 'ts' => BFTD_Time::stamp( $on ),
				'rank' => $wpm, 'level' => $wpm . ' wpm', 'total' => $total );
		};
		return array(
			// Twelve words a minute on the Kindergarten word list to start
			// (a real initial assessment's figure), then Grade 3 passages.
			'points' => array(
				$p( 995001, 'initial', 'Initial', self::START_AGO, 12, 12 ),
				$p( 995002, 'middle',  'Middle',  self::MIDDLE_AGO, 64, 70 ),
				$p( self::DX_ID, 'final', 'Final', self::FINAL_AGO, 119, 122 ),
			),
			'target' => array( 'rank' => $target, 'level' => $target . ' wpm' ),
		);
	}
	/**
	 * Where a programme is up to, and the three cards that say so.
	 *
	 * Demo is eight weeks in: the initial assessment is behind him, the middle
	 * and the final are not. That is the useful shape to show in a sample,
	 * because a family reading their own report will usually be somewhere in
	 * the middle of it too.
	 */
	private static function sample_milestones() {
		$m = function ( $kind, $label, $id, $ago ) {
			$on = self::ago( $ago );
			return array( 'kind' => $kind, 'label' => $label, 'done' => true, 'id' => $id, 'on' => $on, 'ts' => BFTD_Time::stamp( $on ) );
		};
		// All three done: a poor start, a better middle, a strong finish (Karl, 1.224.3).
		return array(
			'initial' => $m( 'initial', 'Initial', 995001, self::START_AGO ),
			'middle'  => $m( 'middle',  'Middle',  995002, self::MIDDLE_AGO ),
			'final'   => $m( 'final',   'Final',   self::DX_ID, self::FINAL_AGO ),
		);
	}
	/**
	 * Reading grade level, from where Demo started to the grade he is in.
	 *
	 * An interim reading between the initial and today, because that is the
	 * case worth showing: it is a real measurement and it is not one of the
	 * three milestones, and the chart has to carry both without confusing the
	 * two.
	 */
	private static function sample_journey() {
		$p = function ( $id, $kind, $when, $ago, $rank, $level ) {
			$on = self::ago( $ago );
			return array( 'report' => $id, 'kind' => $kind, 'when' => $when, 'on' => $on, 'ts' => BFTD_Time::stamp( $on ), 'rank' => $rank, 'level' => $level );
		};
		return array(
			'points' => array(
				$p( 995001, 'initial', 'Initial', self::START_AGO, 1, 'Preprimer' ),
				$p( 995002, 'middle',  'Middle',  self::MIDDLE_AGO, 3, 'Grade 1' ),
				$p( self::DX_ID, 'final', 'Final', self::FINAL_AGO, 5, 'Grade 3' ),
			),
			// Demo is in Grade 3, so Grade 3 is what he is aiming at.
			'target' => array( 'rank' => 5, 'level' => 'Grade 3' ),
		);
	}
	/* ------------------------------------------------------------------ */
	/* Demo Student, progress report                                          */
	/* ------------------------------------------------------------------ */

	private static function progress() {
		return array(

			'student' => array( 'grade' => '3' ),

			'sec-welcome' => array(
				'body' => '<p>Welcome to Brilliant Futures Tutoring. We are so glad to have your child joining us on their reading journey. At the heart of our approach is EBLI, Evidence-Based Literacy Instruction, a research-backed system that teaches students how to read, spell and write with accuracy and confidence. EBLI is not a traditional phonics program or a memorisation-based method. It equips students with a set of thinking strategies they can apply to any word, in any context, for life.</p>'
					. '<p>Unlike methods that require years of repetition and rule memorisation, EBLI focuses on developing the brain&#8217;s ability to process written language efficiently. Instruction is fast-paced, interactive and student-centred. Sessions are designed to eliminate confusion by streamlining instruction to what is essential. Students learn to connect sounds to letters and letter combinations, identify patterns, and analyse the structure and meaning of words.</p>'
					. '<p>You will likely begin seeing improvements not just in reading accuracy, but in your child&#8217;s confidence and motivation. EBLI works with students of all ages and abilities, from emerging readers to those who have struggled for years. This is a living document, updated as we go.</p>',
			),

			'sec-progress-overview' => array(
				'intro' => 'Where Demo started, where he is now, and the reading level of his own grade, which is what we are working towards.',
			),

			'sec-activity-map' => array(
				'intro' => 'Skills are introduced then keep coming back, spaced over time. Nothing has to be mastered before the next thing starts, and that spacing is what makes the programme different.',
			),

			'sec-texts-read' => array(
				'intro' => 'Every text used in a session, with the level it is written at.',
			),

			'sec-attendance' => array(
				'intro' => 'How often Demo is here, counted from the session records themselves.',
			),

			'sec-fluency' => array(
				'intro' => 'How many words Demo reads correctly in a minute, against the benchmark for his own grade.',
			),


			'sec-legend-and-definitions' => array(
				'terms' => array(
					array( 'term' => '&lt;_&gt;', 'defn' => 'The name of a letter. For example &lt;b&gt; is the letter b, and &lt;gh&gt; is the letters g and h.' ),
					array( 'term' => '/_/', 'defn' => 'The sound of a letter or letters. For example /f/ as in the first sound in fish or phone, or the last sound in cough.' ),
					array( 'term' => 'New', 'defn' => 'The first time an activity appears it is labelled New, with a short overview explaining what it is for. After that it appears without the label.' ),
					array( 'term' => 'Parent notes', 'defn' => 'Personalised observations about your child, marked throughout the report.' ),
					array( 'term' => 'Session number', 'defn' => 'A number beside a date indicates the session number. For example 14 July 2026, 1 means session one.' ),
				),
			),
		);
	}
}
