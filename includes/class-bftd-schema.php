<?php
if ( ! defined( 'ABSPATH' ) ) exit;
// The Strengths and Areas for growth tick lists, which the schema ships (1.215).
require_once __DIR__ . '/class-bftd-picks.php';

/**
 * The single source of truth for how the admin maps onto the parent-facing
 * dashboard.
 *
 * Every field group a tutor fills in on the back end declares, here, exactly
 * which front-end screen and section it renders into, whether parents can see
 * it, and whether it carries a conversation thread. The admin screens, the
 * front-end renderer, the conversation binding, the "changes detected" bar,
 * the audit log and the notification system all read this one registry — so
 * "the admin maps to the front end" is true by construction, not by anyone
 * remembering to update two places.
 *
 * Adding a section to the parent dashboard is a single entry here plus the
 * fields it declares. Nothing else needs to know about it.
 *
 * Field types:
 *   text      one line
 *   textarea  plain multi-line
 *   rich      wp_editor, wp_kses_post on save and again at render
 *   number    numeric, stored as a string, rendered blank when empty
 *   select    one of options[]
 *   date      Y-m-d
 *   media     attachment ID
 *   gallery   array of attachment IDs
 *   rows      repeatable table; columns[] describes each cell
 *   pills     one of options[], rendered as a pill row in the admin
 *
 * A field the tutor leaves empty is never rendered on the parent dashboard.
 * That rule lives in one place (BFTD_Fields::has_value) and applies to every
 * field type, so a half-filled report never shows a parent an empty row.
 */
class BFTD_Schema {

	/** The one heading every section's closing method answer carries, on the report and the editor (Karl, 1.151). */
	const METHOD_HEADING = 'How our method helps';

	const SCREEN_HOME      = 'home';
	const SCREEN_PROGRESS  = 'progress';
	const SCREEN_REPORT    = 'report';
	const SCREEN_RESOURCES = 'resources';
	const SCREEN_SETUP     = 'setup';

	/** Cached, built once per request. */
	private static $sections = null;

	public static function screens() {
		return array(
			self::SCREEN_HOME      => array( 'label' => 'Home',              'post_type' => 'bftd_student' ),
			self::SCREEN_PROGRESS  => array( 'label' => 'Progress report',   'post_type' => 'bftd_progress' ),
			self::SCREEN_REPORT    => array( 'label' => 'Reading diagnostic','post_type' => 'bftd_assessment' ),
			self::SCREEN_RESOURCES => array( 'label' => 'Resources',         'post_type' => 'bftd_resource' ),
			self::SCREEN_SETUP     => array( 'label' => 'Setup',             'post_type' => 'bftd_resource' ),
		);
	}

	/**
	 * The practice's standing wording, and where it appears.
	 *
	 * These paragraphs are the same promise on every report Brilliant Futures
	 * sends. They are shipped with the plugin, changed portal-wide under
	 * Settings, and can still be overridden on one report where a particular
	 * child needs something said differently.
	 *
	 * The list is here rather than in the settings screen because the schema
	 * is what says a field exists. A settings screen that kept its own list
	 * would offer an editor for wording no report reads, the first time a
	 * section was renamed.
	 */
	public static function standing_text() {
		$out = array();
		foreach ( self::sections() as $sid => $section ) {
			foreach ( $section['fields'] as $key => $field ) {
				// A tick list's master list is the practice's too, and is
				// edited in the same place (the instructional plan, 1.165).
				$shipped = isset( $field['shipped'] ) ? $field['shipped'] : ( isset( $field['master'] ) ? $field['master'] : null );
				if ( null === $shipped ) continue;
				$out[ $sid . '.' . $key ] = array(
					'section' => $sid,
					'field'   => $key,
					'label'   => $section['label'] . ': ' . ( isset( $field['settings_label'] ) ? $field['settings_label'] : $field['label'] ),
					'heading' => isset( $field['heading'] ) ? $field['heading'] : '',
					'note'    => isset( $field['settings_note'] ) ? $field['settings_note'] : '',
					'shipped' => $shipped,
				);
			}
		}
		return $out;
	}

	/**
	 * What a piece of standing wording currently says.
	 *
	 * The practice's own version where somebody has set one, and what the
	 * plugin shipped otherwise. Read through here rather than from the option
	 * directly, so a setting nobody has touched still produces a paragraph
	 * instead of a blank.
	 */
	public static function standing_default( $section_id, $field_key ) {
		$shipped = '';
		$section = self::section( $section_id );
		if ( isset( $section['fields'][ $field_key ]['shipped'] ) ) {
			$shipped = $section['fields'][ $field_key ]['shipped'];
		}
		if ( ! class_exists( 'BFTD_Settings' ) ) return $shipped;

		$ours = BFTD_Settings::standing_text( $section_id . '.' . $field_key );
		return ( '' !== trim( (string) $ours ) ) ? $ours : $shipped;
	}

	/**
	 * The lines a tick list offers, from its master list.
	 *
	 * The practice's own list where somebody has saved one under Settings,
	 * the shipped one otherwise. One line per top-level bullet, kept as the
	 * HTML inside it, so a line with points under it keeps them.
	 */
	public static function master_lines( $section_id, $field_key ) {
		$section = self::section( $section_id );
		$field   = isset( $section['fields'][ $field_key ] ) ? $section['fields'][ $field_key ] : array();
		$html    = isset( $field['master'] ) ? (string) $field['master'] : '';
		if ( class_exists( 'BFTD_Settings' ) ) {
			$ours = (string) BFTD_Settings::standing_text( $section_id . '.' . $field_key );
			if ( '' !== trim( $ours ) ) $html = $ours;
		}
		return self::top_bullets( $html );
	}

	/** Each top-level <li> of a list, as the HTML inside it. */
	public static function top_bullets( $html ) {
		$html = trim( (string) $html );
		if ( '' === $html ) return array();

		$out = array();
		if ( class_exists( 'DOMDocument' ) ) {
			$doc = new DOMDocument();
			$was = libxml_use_internal_errors( true );
			$doc->loadHTML( '<?xml encoding="utf-8"?><div id="bftd-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();
			libxml_use_internal_errors( $was );
			$root = $doc->getElementById( 'bftd-root' );
			if ( $root ) {
				foreach ( $root->childNodes as $list ) {
					if ( ! in_array( strtolower( (string) $list->nodeName ), array( 'ul', 'ol' ), true ) ) continue;
					foreach ( $list->childNodes as $li ) {
						if ( 'li' !== strtolower( (string) $li->nodeName ) ) continue;
						$inner = '';
						foreach ( $li->childNodes as $c ) $inner .= $doc->saveHTML( $c );
						$inner = trim( $inner );
						if ( '' !== trim( wp_strip_all_tags( $inner ) ) ) $out[] = $inner;
					}
				}
			}
			return $out;
		}

		// No DOM extension: one line per bullet, flat.
		foreach ( BFTD_Fields::list_to_rows( $html, 'item' ) as $row ) $out[] = esc_html( $row['item'] );
		return $out;
	}

	/**
	 * Two lines are the same line when they say the same words. Tags and
	 * spacing an editor adds or drops do not make a different line.
	 */
	public static function line_key( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return strtolower( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
	}

	/**
	 * The instructional plan's master list, as Laurel wrote it (1.165).
	 * Edited under Settings, Report wording.
	 */
	public static function plan_intro() {
		return '<p>The diagnostic showed [Name]&#8217;s strengths and the areas that need more support. This plan turns those results into next steps and sets out the skills we&#8217;ll focus on. Each activity builds several skills at once. Reading and spelling are taught through sounds, not letter names. Patterns and strategies, not rules. Steady forward movement with spiral review, not having to master each step before moving on. Together, these speed up reading and spelling progress. Along the way, you&#8217;ll get regular updates.</p>';
	}

	/**
	 * Standing wording the plugin shipped before, by field, as md5 of
	 * BFTD_Fields::flat_wording(). A report holding a copy of one was not
	 * reworded, so it follows the wording in use. When shipped wording
	 * changes, add the hash of what it replaced here (tests/standing-copies.php
	 * fails until the new one is recorded too).
	 */
	public static function shipped_before( $key ) {
		$before = array(
			'dxsec-1.body' => array( 'bab512f5ff7fe361bf68b60544f63860', '63e43954ff6987db5235d62eca0e7b06', 'ec14e3c52c5c639eef4f27f2e6fa039b' ),
			'dxsec-1.method' => array( '9defe461e2a161f73422b2a31194d90b', '62050dfee47ea54509212be638cae62d' ),
			'dxsec-2.body' => array( '235142d9390804b002023282fca2ef9d', 'f408d4ee0438613326ee2ac54be47059' ),
			'dxsec-2.method' => array( '2783e3a1fe6ea4af4fd6381df71dec12' ),
			'dxsec-3.body' => array( 'f6a39e4aa572da166082eb5cd35c9868', '716568b01fc0cff493c293e767d434c5', 'a5ce4fc0d45bf8c4d7ee8db7af9fe5e7' ),
			'dxsec-3.method' => array( 'ce03b8aac908237ca9c99c1e0f2f165e' ),
			'dxsec-6.body' => array( 'ae56e13ad88e9e4641196ff543fca8fb', 'd2af459919628c3c28a7b100a2a04e2a', '7aed56fddb9bae6eaa92648abc625ec3' ),
			'sec-instructional-plan.intro' => array( '7a31da35e14f72b7f41fb0b80bd4d439' ),
		);
		return isset( $before[ $key ] ) ? $before[ $key ] : array();
	}

	public static function plan_master() {
		return '<ul>'
			. '<li>Provide consistent EBLI-based instruction: 2 sessions per week.</li>'
			. '<li>Reinforce the core elements of EBLI instruction:<ul>'
				. '<li>Each sound can be represented by 1–4 letters</li>'
				. '<li>A single sound can be spelled in multiple ways</li>'
				. '<li>A single spelling can represent multiple sounds</li>'
				. '<li>A strategy for decoding multisyllable words</li>'
			. '</ul></li>'
			. '<li>Alphabet handwriting practice (3-5 minutes per session) to build automaticity and fluency in written expression and oral reading skills.</li>'
			. '<li>Reinforce spelling conventions through word sorts and patterns (no memorization or flashcard drills), such as when to use -ck or -k at the end, c or k at the beginning of a word, and ch or tch at the end of a word.</li>'
			. '<li>Spelling rules (e.g. dropping silent-e at the end of a word before adding a vowel suffix, doubling a consonant at the end of a CVC word before adding a vowel suffix). Taught as part of integrated literacy instruction during creative writing, reading, and spelling activities.</li>'
			. '<li>As the student is an emerging reader with minimal knowledge of the basic sounds of the letters a-z and basic digraphs (th, sh, ch, ck, wh), the basic code will be introduced through a phoneme manipulation activity.</li>'
			. '<li>Reinforce basic code involving 2 and 3-letter teams using word sorts: th, sh, ch, wh, ck, tch.</li>'
			. '<li>Review common spelling patterns.</li>'
			. '<li>Word fluency drills to build quick recognition of spellings and smoother reading, best done at home.</li>'
			. '<li>Paragraph Fluency Drills to build Oral Reading Fluency.</li>'
			. '<li>Explicit writing instruction.</li>'
			. '<li>Build vocabulary and spelling skills through explicit instruction, including morphology, plus a home activity of audiobooks with printed text.</li>'
			. '<li>Focus on comprehension using the KAT (Knowledge, Acquisition, and Transformation) method of instruction.</li>'
			. '<li>Regular progress updates, including new and completed activities, posted to the Tutoring Portal, where parents and anyone they authorize can view them anytime.</li>'
			. '</ul>';
	}

	/**
	 * The standing overview at the top of every diagnostic, as Laurel wrote
	 * it (1.166).
	 */
	public static function overview_text() {
		return '<p>Our Reading Diagnostic Assessment sets a baseline across six core literacy areas. It shows a student&#8217;s reading and writing strengths and weaknesses, and points to how our method of instruction helps develop the weak points. It is not a formal evaluation. Its purpose is to guide instructional planning should tutoring move forward.</p>'
			. '<p>Reading is our primary focus, so this assessment focuses on reading. But we teach more than reading. In fact, adults and school-age children often come to us to develop specific skills in isolation, apart from reading:</p>'
			. '<ul>'
			. '<li><strong>Grammar:</strong> one-on-one instruction, to date with college students</li>'
			. '<li><strong>Writing:</strong> taught with IEW (Institute for Excellence in Writing)</li>'
			. '<li><strong>Comprehension:</strong> built with KAT (Knowledge Acquisition and Transformation), a recognized program</li>'
			. '<li><strong>Spelling and morphology:</strong> for strong readers who are weak spellers, and for French immersion students</li>'
			. '<li><strong>Boost oral reading fluency:</strong> Improve reading rate while ensuring reading is smooth and even, with natural pauses and expression.</li>'
			. '</ul>'
			. '<p>You don&#8217;t have to start with reading.</p>'
			. '<p>For students who do start with reading, here&#8217;s how to read their results.</p>'
			. '<p>The numbers describe where the student is starting from, not what they are capable of. Every one of these six areas responds to teaching, and several of them move quickly.</p>'
			. '<h3>Set realistic expectations</h3>'
			. '<p>How fast your child&#8217;s decoding improves depends partly on their oral vocabulary. If your child knows fewer spoken words, decoding gains will usually be slower than expected.</p>'
			. '<h3>Why?</h3>'
			. '<p>English spellings are flexible. The letters &lt;ea&gt; can say &#8216;ee&#8217; in team, &#8216;e&#8217; in bread, or &#8216;ay&#8217; in great. The letter &lt;a&gt; can say at least seven different sounds.</p>'
			. '<p>When your child meets an unfamiliar word, they pick the most likely sound for each spelling. Then they listen: does that sound like a real word? If not, they try another sound until it does.</p>'
			. '<p>Here&#8217;s where vocabulary matters. If your child already knows the word, they&#8217;ll recognize it when they hear themselves say it. If they don&#8217;t know it, they may land on a near-miss and never realize it&#8217;s wrong.</p>'
			. '<h3>What this means</h3>'
			. '<p>Vocabulary often sets the pace for decoding growth. The good news? Even with unfamiliar words, children usually get close, often just one or two sounds off.</p>'
			. '<p><strong>Audio Books + Eyes on Print: A Powerful Combination:</strong> the easiest way to build vocabulary and strengthen reading at the same time.</p>';
	}

	/**
	 * The standing recommended approach on every diagnostic, as Laurel wrote
	 * it (1.166), with "lesson" read as "session".
	 */
	public static function approach_text() {
		return '<p>There is a clear starting place for literacy skills: instruction built on sound.</p>'
			. '<p>EBLI teaches your child one flexible skill and applies it to everything they read and write. Hear the sounds in a whole word. Match those sounds to the letters that spell them. Then use that same thinking to both read and spell.</p>'
			. '<p>Starting with sounds in whole words, rather than letters or letter names in isolation, is what makes reading come faster. This research-aligned approach is called speech-to-print, linguistic phonics, or linguistic literacy.</p>'
			. '<p>Here are other speech-to-print basics that speed learning:</p>'
			. '<ul>'
			. '<li><strong>Many skills in every session.</strong> Each session folds in 3-9 of the following literacy skills: phonemic awareness, phonics, spelling, vocabulary, reading, writing, comprehension, morphology, and handwriting.</li>'
			. '<li><strong>No rules to memorize.</strong> Your child matches sounds to the letters that represent them and studies patterns. Patterns show that one sound can be spelled several ways, and the same letters can make different sounds. That matches how the brain naturally organizes information, which is why patterns stick. The aim is exposure and practice, not perfection.</li>'
			. '<li><strong>A spiral, not a staircase.</strong> New patterns and concepts return again and again, with review spaced throughout. Your child never has to master one step before moving to the next.</li>'
			. '<li><strong>A lighter mental load.</strong> Your child holds less in mind at once, so progress comes faster. Many students grow one to three grade levels, sometimes more, in a single year.</li>'
			. '</ul>';
	}

	/**
	 * The standing explanation of the handwriting task.
	 *
	 * Kept as a method rather than inline so the one place it is written is
	 * findable, and so a future change to the practice's wording is a change
	 * to this and nothing else.
	 */
	public static function alphabet_intro() {
		// Karl, 1.223.0, with his bold.
		return '<p>As part of the assessment, the student completed a one minute handwriting task where they were asked to print the lowercase alphabet in order from a to z as quickly and accurately as possible. Simple as it looks, this task reveals how easily the brain can access and produce letters, an ability closely connected to reading fluency, comprehension and overall literacy development.</p>'
			. '<p>When letter formation is automatic, with muscle memory handling each stroke consistently and correctly, it stops competing for cognitive resources, freeing the brain for reading, spelling, writing and comprehension. When it is not, the effects go beyond slow handwriting. Slow, effortful letter production makes reading, spelling and writing harder too.</p>'
			. '<p>In fact, there is a direct correlation between oral reading fluency and printing 40 lowercase letters of the alphabet (a to z plus a to n) in one minute.</p>'
			. '<p><strong>Goal of the one minute timing</strong>: 40 correctly formed lowercase letters per minute, a to z plus a to n.</p>'
			. '<p><strong>Correctly formed</strong> means each letter starts in the same place and moves in the same direction every time: <strong>top to bottom, left to right</strong>. It&#8217;s a simple standard. Held to consistently, it builds automaticity and prevents reversals.</p>'
			. '<p>Letters fall into three groups:</p>'
			. '<ul><li><strong>Stick letters</strong> start with a short or tall downstroke, like a fireman&#8217;s pole, then move left to right for the rest of the shape: b, h, i, j, k, l, m, n, p, r, t, u.</li>'
			. '<li><strong>Rainbow letters</strong> start with a curve over the top, the way c begins: a, c, d, f, g, o, q, s.</li>'
			. '<li><strong>Slide letters</strong> start with a left-to-right slide: e, v, w, x, y, z.</li></ul>'
			. '<p><strong>Why top to bottom?</strong> Pulling the pencil down toward the body is easier to control than pushing it up. Pull strokes are steadier and more accurate, especially for small hands that are still developing. Starting at the top also means the letter ends on the baseline, which anchors it to the line.</p>'
			. '<p><strong>Why left to right?</strong> English is read and written left to right. Ending each stroke on the right leaves the hand where the next letter begins. That means less backtracking, less lifting and an easier move to cursive later.</p>'
			. '<p><strong>Why consistency matters most.</strong> When a letter starts at the same point and moves the same way every time, the motor pattern becomes automatic. Research on handwriting fluency, much of it by Steve Graham, links that automaticity to longer, better-quality writing. Stroke direction matters mainly because a fixed starting point is what makes automaticity possible.</p>'
			. '<p>Consistency also guards against reversals. A child who always starts b with a tall downstroke (a bat) and d with a c-shape (a doorknob) is less likely to mix them up. The motor plan does the remembering.</p>'
			. '<p><strong>During the assessment students work unassisted</strong> but are free to recite the alphabet to themselves. Along with letter formation, the tutor may also note posture and pencil grip, since both affect how easily a student can write over longer stretches.</p>';
	}

	/**
	 * The standing answer on how the method builds handwriting automaticity.
	 *
	 * Says "the student" throughout for the same reason the introduction
	 * does: it is the same paragraph on a seven year old girl's report and a
	 * forty year old man's.
	 */
	/**
	 * Hearing sounds in words, the standing explanation.
	 *
	 * Practice-wide wording, held at the same level as the alphabet's: it
	 * describes what the task measures and why it matters, which is the same
	 * on every report the practice sends. Editable by a senior manager, and
	 * portal-wide from Settings, never one tutor's to reword on a Tuesday.
	 */
	public static function segmenting_intro() {
		// Karl, 1.222.0.
		return '<p>During this step of the diagnostic, your child completed a phoneme segmentation task, which means breaking a spoken word into its individual sounds, or phonemes. Reading and spelling are built on sounds, not letter names, and that&#8217;s why <strong>phoneme segmentation is one of the strongest predictors of early reading and spelling success.</strong></p>'
			. '<p>The word cat, for example, has three sounds: /k/ /a/ /t/. The goal is to hear and say each sound separately, without adding a sound, leaving one out, or blending two into one (e.g., /ka/ /t/).</p>'
			. '<p>This skill supports both reading and spelling. Students use it to break words apart so they can spell them accurately, and it&#8217;s closely tied to blending sounds together to read unfamiliar words. When it&#8217;s weak, children often guess at words instead of decoding them, or leave sounds out when they spell.</p>'
			. '<p>The task is done orally, with no letters involved, so it tells us whether a student can hear and work with sounds on their own.</p>';
	}

	public static function segmenting_method() {
		// Karl, 1.222.0.
		return '<p>Difficulty with sound awareness is common in students who struggle with reading, so explicit segmentation practice matters. Being able to clearly hear and tell apart the sounds in spoken words is foundational to becoming a confident, accurate and fluent reader. It&#8217;s also a skill we can help a child build.</p>'
			. '<p>Short-term memory holds only a few seconds of sound at a time. That&#8217;s why hearing sounds in order has to become automatic rather than effortful. A student who has to work at each sound loses track of the word before reaching the end.</p>'
			. '<p>Instead of relying on memorization, which can feel overwhelming given how complex and unpredictable English seems, this approach teaches students to break words into sounds and apply practical, flexible strategies for both reading and writing. Those tools give a clear, logical path forward and take the guesswork out of decoding and spelling. Because each activity works on several skills at once, students often make faster, more confident progress.</p>';
	}

	/**
	 * Reading grade level, the standing explanation and answer.
	 *
	 * Practice-wide wording again. The introduction says what the assessment
	 * is for; the levels table under it says how the result is read, and that
	 * is fixed, so neither is one tutor's to reword.
	 */
	public static function wordreading_intro() {
		return '<p>The San Diego Quick Assessment is used to determine a student&#8217;s approximate reading grade level, which then sets the grade level of the passage used in the oral reading fluency step.</p>'
			. '<p><strong>One grade level below</strong> a student&#8217;s enrolled grade is considered <strong><em>below grade level</em></strong> and <strong>two or more grade levels below</strong> are considered <strong><em>well below grade level</em></strong>.</p>';
	}

	public static function wordreading_method() {
		return '<p>It raises word reading fluency, and with it reading grade level, by building the skills that matter most for real reading:</p>'
			. '<ul><li>accurate decoding,</li><li>flexible word solving,</li><li>comprehension &amp;</li><li>written language</li></ul>'
			. '<p>Instead of inching through levels or rule-based sequences, students learn one way of thinking about words and apply it to everything they read.</p>'
			. '<p>Studying spelling patterns instead of rules brings logic to English. Students spell and read words that use those patterns. Then they read real text with instant feedback, so the patterns stick. It&#8217;s not memorization. It&#8217;s pattern recognition. It&#8217;s not mastery one step at a time. It&#8217;s a spiral staircase that keeps climbing, with review built in.</p>';
	}

	/**
	 * The ten reading levels, in order, and the order is the point.
	 *
	 * One list, used three ways: the choices a tutor picks from, the labels
	 * the report prints, and the position each one holds, which is what the
	 * bar on the card is worked out from. Keeping them as three lists is how
	 * a level ends up meaning one thing on the card and another in the table.
	 */
	public static function reading_levels() {
		$levels = array( 'preprimer' => 'Preprimer', 'primer' => 'Primer' );
		// To Grade 12 and College (Karl, 1.151); it stopped at Grade 8.
		for ( $g = 1; $g <= 12; $g++ ) $levels[ 'grade-' . $g ] = 'Grade ' . $g;
		$levels['college'] = 'College';
		return $levels;
	}

	/** Where the reading level scale ends: the card's bar and the highlight. */
	const READING_TOP = 'grade-11';

	/**
	 * The reading level, for the highlight at the top of a diagnostic.
	 *
	 * Read through measure(), the same rule as the card, so the two cannot
	 * disagree. The student's own grade is a second mark on the same scale.
	 * Null until a level has been entered. An adult learner, or a student
	 * with no grade set, gets no second mark: there is no grade to compare.
	 */
	public static function reading_highlight( $v, $grade = '' ) {
		$m = self::measure( 'dxsec-3', $v );
		if ( null === $m || $m['value'] <= 0 || $m['bench'] <= 0 ) return null;

		$levels = self::reading_levels();
		$top    = $m['bench'];
		$at     = function ( $rank ) use ( $top ) {
			return (int) min( 100, round( $rank / $top * 100 ) );
		};

		$out = array(
			'level'   => $m['shown'],
			'pct'     => $at( $m['value'] ),
			'from'    => reset( $levels ),
			'to'      => $levels[ self::READING_TOP ],
			'own'     => '',
			'own_pct' => 0,
		);

		$grade = trim( (string) $grade );
		if ( '0' === $grade ) {
			$out['own']     = 'Kindergarten';
			$out['own_pct'] = $at( self::reading_level_rank( 'primer' ) );
		} elseif ( ctype_digit( $grade ) && isset( $levels[ 'grade-' . $grade ] ) ) {
			$out['own']     = $levels[ 'grade-' . $grade ];
			$out['own_pct'] = $at( self::reading_level_rank( 'grade-' . $grade ) );
		}
		return $out;
	}

	/** Where a level sits in that list, counting from one. */
	public static function reading_level_rank( $value ) {
		$i = 1;
		foreach ( array_keys( self::reading_levels() ) as $key ) {
			if ( (string) $key === (string) $value ) return $i;
			$i++;
		}
		return 0;
	}

	/**
	 * Reading a passage: the published end-of-year fluency norms.
	 *
	 * One list again, used four ways: the choices a tutor picks from, the
	 * reference table a parent reads, the figure the bar is worked out
	 * against, and the line printed beside that bar. Two of the ten bands have
	 * no number at all, and that is a fact about the norms rather than a gap
	 * to fill in, so it is carried here rather than worked around at each
	 * place that asks.
	 *
	 * Source: easyCBM, words correct per minute, 50th percentile, spring.
	 */
	public static function fluency_norms() {
		return array(
			'k'        => array( 'label' => 'Kindergarten', 'wcpm' => null,
			                     'note'  => 'No oral reading fluency norm. Pre-reading skills are assessed instead.' ),
			'grade-1'  => array( 'label' => 'Grade 1',  'wcpm' => 60 ),
			'grade-2'  => array( 'label' => 'Grade 2',  'wcpm' => 100 ),
			'grade-3'  => array( 'label' => 'Grade 3',  'wcpm' => 112 ),
			'grade-4'  => array( 'label' => 'Grade 4',  'wcpm' => 133 ),
			'grade-5'  => array( 'label' => 'Grade 5',  'wcpm' => 146 ),
			'grade-6'  => array( 'label' => 'Grade 6',  'wcpm' => 146 ),
			'grade-7'  => array( 'label' => 'Grade 7',  'wcpm' => 150 ),
			'grade-8'  => array( 'label' => 'Grade 8',  'wcpm' => 151 ),
			// Each high school grade on its own (Karl, 1.151), measured against
			// the Grade 8 figure: there are no published norms past Grade 8.
			'grade-9'  => array( 'label' => 'Grade 9',  'wcpm' => 151, 'plateau' => true ),
			'grade-10' => array( 'label' => 'Grade 10', 'wcpm' => 151, 'plateau' => true ),
			'grade-11' => array( 'label' => 'Grade 11', 'wcpm' => 151, 'plateau' => true ),
			'grade-12' => array( 'label' => 'Grade 12', 'wcpm' => 151, 'plateau' => true ),
		);
	}

	/** The picker: the band, and the figure it is measured against. */
	public static function fluency_norm_options() {
		$out = array( '' => 'Not chosen' );
		foreach ( self::fluency_norms() as $key => $n ) {
			$out[ $key ] = ( null === $n['wcpm'] )
				? $n['label'] . ', no published norm'
				: $n['label'] . ', ' . $n['wcpm'] . ' words per minute';
		}
		return $out;
	}

	/** The grades a passage can be, as the norm list names them, without the figures. */
	public static function grade_read_options() {
		$out = array( '' => 'Not chosen' );
		foreach ( self::fluency_norms() as $key => $n ) $out[ $key ] = $n['label'];
		return $out;
	}

	/**
	 * A section as its card should describe it, for the assessment that was
	 * done: its line under the title and its unit. Unchanged for a section
	 * that is the same whichever assessment it was.
	 */
	public static function card_section( $section_id, $section, $values ) {
		// A choice named under the card's title, such as the spelling test's
		// word list (Karl, 1.224.2). Nothing changes until one is chosen.
		if ( ! empty( $section['card_summary'] ) ) {
			$cs  = $section['card_summary'];
			$fd  = $section['fields'][ $cs['field'] ] ?? array();
			$val = (string) ( $values[ $cs['field'] ] ?? '' );
			if ( isset( $fd['aliases'][ $val ] ) ) $val = $fd['aliases'][ $val ];
			if ( '' !== $val && isset( $fd['options'][ $val ] ) ) $section['summary'] = sprintf( $cs['format'], $fd['options'][ $val ] );
		}
		if ( empty( $section['form_card'] ) ) return $section;
		$form = self::active_form( $section_id, $values );
		if ( '' === $form || empty( $section['form_card'][ $form ] ) ) return $section;
		$c = $section['form_card'][ $form ];
		if ( isset( $c['summary'] ) ) $section['summary'] = $c['summary'];
		if ( isset( $c['unit'] ) )    $section['unit']    = $c['unit'];
		if ( ! empty( $c['summary_field'] ) ) {
			$k   = $c['summary_field'];
			$val = isset( $values[ $k ] ) ? (string) $values[ $k ] : '';
			$opt = isset( $section['fields'][ $k ]['options'][ $val ] ) && '' !== $val ? $section['fields'][ $k ]['options'][ $val ] : '';
			if ( '' !== $opt ) $section['summary'] = sprintf( $c['summary_format'], $opt );
		}
		return $section;
	}

	/** The figure a chosen band is measured against, or zero where there is none. */
	public static function fluency_norm_wcpm( $key ) {
		$norms = self::fluency_norms();
		if ( ! isset( $norms[ $key ] ) || null === $norms[ $key ]['wcpm'] ) return 0;
		return (int) $norms[ $key ]['wcpm'];
	}

	/**
	 * What one assessment card measured, as a number the page can use.
	 *
	 * The six diagnostic sections do not hold their results in one shape. Two
	 * carry a fixed goal, two divide by whatever total the tutor marked out
	 * of, one looks its goal up from a chosen grade band, and one stores a
	 * named reading level with no arithmetic of its own. The card on the
	 * report worked all of that out inline, which was fine while the card was
	 * the only thing reading it. It is not any more: the progress report now
	 * draws these same six scores as lines over time, and two copies of this
	 * would be a chart that disagreed with the card beside it the first time
	 * either was touched.
	 *
	 * Returns null where there is nothing to draw, which is the honest answer
	 * for a section nobody has scored.
	 */
	public static function measure( $section_id, $v ) {
		$section = self::section( $section_id );
		if ( ! $section || empty( $section['card'] ) ) return null;

		$raw = isset( $v['score'] ) ? $v['score'] : '';
		if ( ! BFTD_Fields::has_value( $raw ) ) return null;

		// The goal. Fixed on the section, or read off a field, or looked up
		// from the band the tutor chose.
		$bench = isset( $section['benchmark'] ) ? (float) $section['benchmark'] : 0;
		list( $bfield, $lookup, $from ) = self::goal_source( $section_id, $section, $v );
		if ( '' !== $bfield ) {
			if ( 'fluency_norm' === $lookup )      $bench = (float) self::fluency_norm_wcpm( $from );
			elseif ( 'word_minimum' === $lookup )  $bench = (float) self::word_minimum_wpm( $from );
			else                                   $bench = (float) $from;
		}

		// A named level has no arithmetic, so what stands in for it is its
		// place in the list: the first of thirteen fills a thirteenth.
		$value = (float) $raw;
		if ( ! empty( $section['score_rank'] ) && 'reading_level' === $section['score_rank'] ) {
			$value = (float) self::reading_level_rank( $raw );
		}

		// What a family reads. A chosen score is stored as its key, and the
		// key is never the thing to print.
		$shown = (string) $raw;
		if ( isset( $section['fields']['score']['options'][ $shown ] ) ) {
			$shown = $section['fields']['score']['options'][ $shown ];
		}

		$unit = '';
		if ( ! empty( $v['unit'] ) )              $unit = (string) $v['unit'];
		elseif ( ! empty( $section['unit'] ) )    $unit = (string) $section['unit'];

		return array(
			'value' => $value,
			'bench' => $bench,
			'raw'   => $raw,
			'shown' => $shown,
			'unit'  => $unit,
			'label' => isset( $section['label'] ) ? $section['label'] : $section_id,
		);
	}

	/* ------------------------------------------------------------------ */
	/* The four kinds of reading diagnostic                                */
	/* ------------------------------------------------------------------ */

	/** Everything written before this field existed is an initial assessment. */
	const KIND_DEFAULT = 'initial';

	/**
	 * Initial, middle, final, and an interim any time.
	 *
	 * Three of them are the shape of a programme: where the child started,
	 * where they were halfway, where they finished. Those three are the cards
	 * above the chart on a family's progress report, and a programme always
	 * begins with the first of them.
	 *
	 * An interim is the fourth and is not one of the three. A practice may
	 * reassess in March because a parent asked, and that reading belongs on
	 * the chart — it is a real measurement — without pretending to be the
	 * mid-programme reassessment at activity 70.
	 */
	public static function assessment_kinds() {
		return array(
			'initial' => 'Initial',
			'middle'  => 'Middle',
			'final'   => 'Final',
			'interim' => 'Interim',
		);
	}

	/** The three that are the shape of a programme, in the order they happen. */
	public static function milestone_kinds() {
		return array( 'initial', 'middle', 'final' );
	}

	public static function assessment_kind_label( $kind ) {
		$all = self::assessment_kinds();
		return isset( $all[ $kind ] ) ? $all[ $kind ] : '';
	}

	/**
	 * The reading level a child at a given school grade is aiming at.
	 *
	 * The target is their own grade, which is the whole point: a Grade 8
	 * reading at preprimer is not aiming at "better", they are aiming at
	 * Grade 8, and the distance between those two is the thing the chart is
	 * drawn to show.
	 *
	 * Grades past eight target Grade 8, because that is where the levels this
	 * practice assesses against stop. An adult learner targets the same.
	 */
	public static function grade_target_level( $grade ) {
		$grade = trim( (string) $grade );
		if ( '' === $grade ) return '';
		if ( '0' === $grade ) return 'primer';          // Kindergarten
		if ( 'adult' === $grade ) return 'grade-8';

		$n = (int) $grade;
		if ( $n < 1 ) return '';
		return 'grade-' . min( 8, $n );
	}

	/**
	 * The words a minute a child of this school grade is aiming at.
	 *
	 * The same principle as grade_target_level, applied to the other thing
	 * this practice measures: the target is the benchmark for the grade they
	 * are actually in, not one a tutor chose.
	 *
	 * The band on the diagnostic is a different question and stays a choice.
	 * A tutor working a Grade 8 child up from fourteen words a minute may well
	 * measure this term's reading against Grade 5, and the bar on that card
	 * should say so. But the chart is answering "where should they be", and
	 * the answer to that is their own grade — a target somebody can quietly
	 * move is not a target.
	 *
	 * Grades past eight, and adult learners, aim at the Grade 8 figure, which
	 * is where the published norms stop.
	 */
	public static function grade_target_wcpm( $grade ) {
		$key = self::grade_target_level( $grade );   // 'primer' | 'grade-N' | ''
		if ( '' === $key ) return 0;
		if ( 'primer' === $key ) return 0;           // Kindergarten has no published norm
		return self::fluency_norm_wcpm( $key );
	}

	/** The name of that band, for the label beside the marker. */
	public static function grade_target_wcpm_label( $grade ) {
		$wcpm = self::grade_target_wcpm( $grade );
		return $wcpm ? $wcpm . ' wpm' : '';
	}

	/*
	 * Timed reading is two assessments, and a student does one of them.
	 *
	 * A passage for a student reading above Kindergarten level, a word list
	 * for one reading at Kindergarten level or lower. Each has its own
	 * introduction, its own reference table, its own results table and its own
	 * answer to how the method helps, all taken from the tutor training
	 * document ("4 Timed Passage Reading" and "4 Kindergarten Word Fluency
	 * Assessment"). The two introductions and the two answers are the
	 * practice's standing wording, changed in Settings by a senior manager or
	 * an administrator.
	 */
	public static function passage_intro() {
		return '<p>Oral reading fluency isn&#8217;t just speed. It&#8217;s speed, accuracy, and prosody. Prosody is the flow: smooth, even, with natural phrasing and expression. All three elements are essential for strong comprehension. As fluency improves, reading becomes more enjoyable and less effortful, allowing students to focus on meaning rather than decoding each word.</p>'
			. '<p>Easy CBM (Curriculum Based Measurement) norm-referenced standardized test is used for paragraph reading. The grade level is the independent reading level determined by the San Diego Quick Assessment.</p>';
	}

	public static function passage_method() {
		return '<p>EBLI builds fluency from the inside out. It doesn&#8217;t drill speed. It strengthens what fluency is made of: accurate decoding, flexible word solving, whole-sentence reading, and meaning. Get those right, and fluency follows.</p>'
			. '<p><strong>1. Accurate, flexible decoding first</strong><br>Students pull apart the sounds in whole words, map them to spellings, and use logic, not guessing, to solve unknown words. You can&#8217;t read fast if you&#8217;re constantly unsure. EBLI removes the uncertainty.</p>'
			. '<p><strong>2. Whole-sentence reading from day one</strong><br>Students read real words in real sentences, grouping words into natural phrases and pausing at punctuation. Fluency is a speech skill, not a speed skill.</p>'
			. '<p><strong>3. Writing builds fluency too</strong><br>Spelling words by sound strengthens phonemic awareness and sound-spelling patterns, so future reading becomes nearly automatic.</p>'
			. '<p><strong>4. Less cognitive load</strong><br>Traditional programs stack up dozens of phonics rules and long word lists. EBLI teaches only what the brain needs: mapping sounds to print flexibly. Kids learn that one sound can have many spellings (/ee/ in <em>He dreams of cookies and sees a happy trio</em>) and one spelling can have many sounds (<em>ea</em> in dream, bread, great). That frees up brain space for comprehension.</p>'
			. '<p><strong>5. Meaning comes first</strong><br>EBLI keeps asking: What does that word mean? Does this make sense? Can you summarize it? That&#8217;s reading for life, not for a stopwatch.</p>'
			. '<p><strong>The result</strong><br>EBLI doesn&#8217;t teach kids to read fast. It teaches them to read accurately and with understanding, and speed follows. That&#8217;s why EBLI students accelerate so quickly, even after years of struggle.</p>';
	}

	public static function kinder_intro() {
		return '<p>If a student&#8217;s independent reading level on the San Diego Quick Assessment is Kindergarten or lower, we skip the paragraph reading. A paragraph is too much to ask, and it won&#8217;t tell us much. Instead, the student completes the Kindergarten-word fluency assessment on EasyCBM, a standardized, norm-referenced test. It shows us how well the child reads individual words.</p>'
			. '<p>Speed minimums rise by grade level. Grade 3 is 70 words per minute, grade 5 is 100, grades 7 and 8 are 130. They come from the <a href="https://www.donpotter.net/pdf/flesch_exercises.pdf" target="_blank" rel="noopener">Victory Drill Book, by Donald Potter</a>, built on Rudolf Flesch&#8217;s <em>Exercises</em>, and years of classroom experience, not a normed sample with percentiles. They run lower than oral reading fluency (ORF) norms for passages, and that&#8217;s expected. Reading isolated words is a different task from reading a passage.</p>';
	}

	public static function kinder_method() {
		return '<p>EBLI raises reading grade level by fixing the skills that drive it: accurate word reading, flexible word solving, comprehension, and writing.</p>'
			. '<ul>'
			. '<li><strong>It fixes the root, not the symptom.</strong> Students learn to hear every sound in a word, map those sounds to letters, and solve unfamiliar words without guessing. Letter names stay out of reading, writing, and spelling, because letters rarely say their names. Grade level rises from stronger word solving, not harder books.</li>'
			. '<li><strong>Real reading starts early.</strong> Students read real sentences and real texts right away, not just narrow &#8220;decodable&#8221; ones. That builds vocabulary, comprehension, and exposure to advanced language.</li>'
			. '<li><strong>Writing and reading grow together.</strong> Students write words, sentences, and short paragraphs, sounds first, then spellings. Every bit of writing strengthens word recognition.</li>'
			. '<li><strong>Less clutter, faster learning.</strong> One logical process works for every word. No long rule lists. No syllable-type memorization.</li>'
			. '<li><strong>Meaning comes first.</strong> Summarizing, vocabulary in context, and meaning checks happen at every step, so students understand more, not just sound better.</li>'
			. '</ul>'
			. '<p><strong>The result:</strong> Many EBLI students grow 1 to 3 grade levels in a year. They don&#8217;t work harder. They learn the way the brain is wired to read.</p>';
	}

	/**
	 * The box under the passage results explaining the norm column, with its
	 * sources. Fixed reference material from the training document, the same
	 * on every report, so it is drawn rather than stored and nobody edits it.
	 */
	public static function passage_norm_note() {
		return '<h4>End of year ORF* norm for enrolled grade</h4>'
			. '<p><strong>*ORF (oral reading fluency) norm</strong></p>'
			. '<p>This number is the 50th percentile spring benchmark, the end of year norm for a student&#8217;s enrolled grade. The 50th percentile is a solid mid-range marker: half of students score higher, half score lower.</p>'
			. '<p>Grades 1 to 6 use Hasbrouck &amp; Tindal 2017 norms. Grades 7 and 8 use their 2006 norms, the only published normed data available at those grade levels. No peer-reviewed ORF benchmarks exist for high school grades. For older struggling readers, the Grade 8 benchmark (151 WCPM) serves as the standard clinical reference point; a score below 140 WCPM on grade-level text is a meaningful signal worth investigating.</p>'
			. '<p>The plateau at Grades 6 to 8 (about 146 to 151 WCPM) is a well-documented pattern in the research, sometimes called the middle-school slump.</p>'
			. '<p>Sources:<br>'
			. '2017 Norms (Grades 1 to 6): <a href="https://www.readingrockets.org/sites/default/files/2023-08/2017_ORF_NORMS.pdf" target="_blank" rel="noopener">readingrockets.org, 2017 ORF Norms</a><br>'
			. '2006 Norms (Grades 1 to 8, page 8): <a href="https://www.aimpa.org/uploaded/pdfs/Hasbrouck-ORF_NATIONAL_NORMS_Full_and_50ile.pdf" target="_blank" rel="noopener">aimpa.org, Hasbrouck ORF National Norms</a></p>';
	}

	/**
	 * The word list's minimum speeds, by grade.
	 *
	 * From the Victory Drill Book (Donald Potter), as the training document
	 * gives them. Minimums rather than percentiles, and a different list from
	 * the passage norms on purpose: reading isolated words is a different task.
	 * One list, used for the reference table, the enrolled grade picker, the
	 * results table and the goal on the card.
	 */
	public static function word_minimums() {
		return array(
			'pre-k'   => array( 'label' => 'Pre-Kindergarten', 'wpm' => 20 ),
			'k'       => array( 'label' => 'Kindergarten',     'wpm' => 30 ),
			'grade-1' => array( 'label' => 'Grade 1',          'wpm' => 40 ),
			'grade-2' => array( 'label' => 'Grade 2',          'wpm' => 55 ),
			'grade-3' => array( 'label' => 'Grade 3',          'wpm' => 70 ),
			'grade-4' => array( 'label' => 'Grade 4',          'wpm' => 85 ),
			'grade-5' => array( 'label' => 'Grade 5',          'wpm' => 100 ),
			'grade-6' => array( 'label' => 'Grade 6',          'wpm' => 115 ),
			'grade-7' => array( 'label' => 'Grade 7',          'wpm' => 130 ),
			'grade-8' => array( 'label' => 'Grade 8',          'wpm' => 130 ),
		);
	}

	public static function word_minimum_options() {
		$out = array( '' => 'Not chosen' );
		foreach ( self::word_minimums() as $key => $m ) {
			$out[ $key ] = $m['label'] . ', ' . $m['wpm'] . ' words per minute';
		}
		return $out;
	}

	public static function word_minimum_wpm( $key ) {
		$all = self::word_minimums();
		return isset( $all[ $key ] ) ? (int) $all[ $key ]['wpm'] : 0;
	}

	public static function word_minimum_rows() {
		$rows = array();
		foreach ( self::word_minimums() as $m ) {
			$rows[] = array( $m['label'], $m['wpm'] . ' words per minute' );
		}
		return $rows;
	}

	/** The passage norms, Kindergarten to Grade 12 (9 to 12 at the Grade 8 figure, 1.151). */
	public static function passage_norm_rows() {
		$extra = array(
			'grade-6' => ' (not a typo: the well-documented middle-school slump)',
			'grade-7' => ' (2006 norms)',
			'grade-8' => ' (2006 norms)',
		);
		$rows = array();
		foreach ( self::fluency_norms() as $key => $n ) {
			if ( ! empty( $n['plateau'] ) ) $extra[ $key ] = ' (reading rate plateaus after Grade 8; no published norms beyond Grade 8)';
			$rows[] = array( $n['label'], ( null === $n['wcpm'] )
				? 'No ORF norm (pre-reading skills assessed instead)'
				: $n['wcpm'] . ' WCPM' . ( isset( $extra[ $key ] ) ? $extra[ $key ] : '' ) );
		}
		return $rows;
	}

	/**
	 * Which of a section's alternative assessments was done.
	 *
	 * The one the tutor chose. A report written before there was a choice
	 * has none stored, so it is read from what was filled in: a word list
	 * figure means the word list, as it always did, and passage figures mean
	 * the passage. Nothing chosen and nothing filled in is no answer.
	 */
	public static function active_form( $section_id, $values ) {
		$section = self::section( $section_id );
		if ( ! $section || empty( $section['form_field'] ) ) return '';
		$key    = $section['form_field'];
		$chosen = isset( $values[ $key ] ) ? (string) $values[ $key ] : '';
		if ( '' !== $chosen && isset( $section['fields'][ $key ]['options'][ $chosen ] ) ) return $chosen;
		foreach ( (array) ( isset( $section['form_infer'] ) ? $section['form_infer'] : array() ) as $form => $field ) {
			if ( isset( $values[ $field ] ) && '' !== trim( (string) $values[ $field ] ) ) return $form;
		}
		return '';
	}

	/** Does a field belong on the report for the assessment that was done? */
	public static function shows_for_form( $section_id, $field, $values ) {
		if ( empty( $field['form'] ) ) return true;
		return self::active_form( $section_id, $values ) === $field['form'];
	}

	/** Where a section's goal comes from, for the assessment that was done. */
	private static function goal_source( $section_id, $section, $values ) {
		$field  = isset( $section['benchmark_field'] ) ? $section['benchmark_field'] : '';
		$lookup = isset( $section['benchmark_lookup'] ) ? $section['benchmark_lookup'] : '';
		$form   = self::active_form( $section_id, $values );
		if ( '' !== $form && isset( $section['form_benchmark'][ $form ] ) ) {
			$field  = $section['form_benchmark'][ $form ]['field'];
			$lookup = $section['form_benchmark'][ $form ]['lookup'];
		}
		$chosen = ( '' !== $field && isset( $values[ $field ] ) ) ? (string) $values[ $field ] : '';
		return array( $field, $lookup, $chosen );
	}

	/**
	 * The line beside the bar naming whose goal it is, or '' where the
	 * section's goal is not a chosen band.
	 */
	public static function goal_line( $section_id, $values ) {
		$section = self::section( $section_id );
		if ( ! $section ) return '';
		list( , $lookup, $chosen ) = self::goal_source( $section_id, $section, $values );
		if ( 'fluency_norm' === $lookup ) {
			$norms = self::fluency_norms();
			if ( ! isset( $norms[ $chosen ] ) ) return '';
			return ( null === $norms[ $chosen ]['wcpm'] )
				? $norms[ $chosen ]['label'] . ', no published norm'
				: $norms[ $chosen ]['label'] . ' norm, ' . $norms[ $chosen ]['wcpm'] . ' ' . $section['unit'];
		}
		if ( 'word_minimum' === $lookup ) {
			$all = self::word_minimums();
			if ( ! isset( $all[ $chosen ] ) ) return '';
			return $all[ $chosen ]['label'] . ' minimum, ' . $all[ $chosen ]['wpm'] . ' words per minute';
		}
		return '';
	}

	/**
	 * The word lists the spelling test is drawn from: Kindergarten, Grades 1
	 * to 4 one at a time, then two grades to a list from Grade 5 (Karl, 1.151).
	 */
	public static function spelling_lists() {
		$out = array( '' => 'Not chosen', 'k' => 'Kindergarten' );
		for ( $g = 1; $g <= 4; $g++ ) $out[ 'grade-' . $g ] = 'Grade ' . $g;
		foreach ( array( array( 5, 6 ), array( 7, 8 ), array( 9, 10 ), array( 11, 12 ) ) as $pair ) {
			$out[ 'grade-' . $pair[0] . '-' . $pair[1] ] = 'Grades ' . $pair[0] . ' to ' . $pair[1];
		}
		return $out;
	}

	/** A single grade chosen before the lists were paired reads as its pair. */
	public static function spelling_list_aliases() {
		$out = array();
		foreach ( array( array( 5, 6 ), array( 7, 8 ), array( 9, 10 ), array( 11, 12 ) ) as $pair ) {
			foreach ( $pair as $g ) $out[ 'grade-' . $g ] = 'grade-' . $pair[0] . '-' . $pair[1];
		}
		return $out;
	}

	public static function spelling_intro() {
		return '<p>The purpose of the 25 word spelling test is not to find out how many words a child can spell correctly, the way a school test does. We are looking for <strong>patterns in the errors</strong>, so we can identify exactly which skills or sound to spelling connections need to be taught.</p>'
			. '<p>In fact we want a student to make mistakes, because that gives the clearest picture of what is missing or misunderstood. Multiple errors are not a sign of failure. They are what makes a targeted plan possible.</p>'
			. '<h3>The reading and spelling connection</h3>'
			. '<p>Reading and spelling both rely on the same sound to symbol connections. Reading is receptive, spelling is expressive. Improved spelling often leads to stronger reading, because when a student learns to spell a word correctly they are reinforcing the decoding skills needed to read it.</p>'
			. '<h3>Why spelling is harder than reading</h3>'
			. '<p>Spelling requires a student to choose the correct spelling for each sound, and in English most sounds can be spelled several ways. The long e sound alone can be spelled ee, ea, y, ie or ey. That makes spelling a more complex process than recognising a word on a page.</p>';
	}

	public static function spelling_method() {
		return '<p>Every activity asks a student to say a word, hear its sounds in order, and write a spelling for each one. There are no spelling rules to memorise and no lists to learn by Friday. The same thinking that solves an unfamiliar word on the page is what writes it on the line, so each session strengthens both at once.</p>';
	}

	public static function writing_intro() {
		// Karl, 1.223.0, with his bold.
		return '<p>During this step of the diagnostic, the student was asked to write a sentence or a short paragraph, depending on their comfort level and ability. This is the only time we ask a student to write without helping them correct their work. <strong>Immediate feedback is central to how we teach</strong> reading, spelling, and writing &#8212; so this sample shows what they can do on their own.</p>'
			. '<p>If they were hesitant, the assessor helped them choose a topic, something that interested them and felt manageable. If the task became stressful, the assessor paused for a brain break or moved on to the next step.</p>'
			. '<p><strong>Our goal is always to build confidence, not pressure.</strong></p>';
	}

	/**
	 * How the student came across, the same list in every step's notes.
	 * [Name] is the student's first name, and the sentences after it say
	 * no "they" (Karl, 1.224.0).
	 */
	public static function behaviour_group() {
		return array( 'title' => 'Behaviour', 'items' => array(
			'eager'     => '[Name] was <strong>eager</strong>. Keen to start and willing to try.',
			'polite'    => '[Name] was <strong>polite and cooperative</strong>. Followed directions and worked well with the tutor.',
			'hesitant'  => '[Name] was <strong>hesitant</strong>. Held back because of nervousness, doubt, or low confidence. This is common when a student is shy, new to the tutor, or feeling the pressure of testing.',
			'reluctant' => '[Name] was <strong>reluctant</strong>. &#8220;I don&#8217;t want to.&#8221; Resisted or showed little interest, even when able to do the task. This is common when reading or writing has felt hard for a while.',
			'refused'   => '[Name] <strong>openly refused</strong> or pushed back against directions. This can happen when a task feels hard or unfamiliar, or when a student is tired or having an off day.',
		) );
	}

	/** Hearing sounds in words: what the tutor saw (Karl, 1.222.0 and 1.224.0). */
	public static function sound_notes() {
		return array(
			'strong'       => 'Strong sound awareness',
			'struggles'    => 'Struggles with sound awareness',
			'unfamiliar'   => 'Unfamiliar with segmenting',
			'confident'    => 'Confident with segmenting after 4 practice words',
			'hesitant'     => 'Hesitant with segmenting after 4 practice words',
			'adds'         => 'Adds a sound',
			'omits'        => 'Omits a sound',
			'blends'       => 'Blends two sounds into one',
			'letter_sound' => 'Evidence of letter-sound confusion',
			'other'        => 'Other',
		);
	}

	/** Reading speed against the enrolled grade, one of four. */
	public static function speed_group() {
		return array( 'title' => 'Reading speed', 'one' => true, 'items' => array(
			'above' => '[Name]&#8217;s reading speed is above the enrolled grade-level benchmark.',
			'at'    => '[Name]&#8217;s reading speed is at the enrolled grade-level benchmark.',
			// Karl, 1.224.0.
			'one'   => '<strong>Below:</strong> [Name] is reading one grade below the enrolled grade level.',
			'two'   => '<strong>Well below:</strong> [Name] is reading two or more grades below the enrolled grade level.',
		) );
	}

	/** A Notes tick list: only what is ticked reaches the family. */
	public static function statements_field( $groups, $extra = array() ) {
		return array_merge( array(
			'type'    => 'statements',
			'label'   => 'Notes',
			'heading' => 'Notes',
			'help'    => 'Only what you tick is shown to the family, in the preview and on the report.',
			'groups'  => $groups,
		), $extra );
	}

	public static function writing_method() {
		return '<p>Writing is not saved for the end. It is part of every activity from the first session, because writing a word is what proves a student can hear its sounds and choose spellings for them. Conventions are taught inside real sentences the student has written, rather than as a worksheet about commas.</p>';
	}

	public static function alphabet_method() {
		// Karl, 1.223.0, with his bold.
		return '<p>The goal of handwriting instruction is not just legibility. It is <strong>motor memory</strong> that frees up brainpower for thinking, understanding and learning. With repeated, correct practice the brain builds a <strong>motor plan</strong> for how to write letters and words, until a student can focus on <strong>what they want to say or read</strong> rather than on how to form the words.</p>'
			. '<p><strong>One to five minutes of each session</strong> is dedicated to strengthening handwriting. Once the student can form all lowercase letters accurately from memory, a metronome is introduced to help them develop a steady, automatic rhythm.</p>'
			. '<p>After the midpoint of instruction, at Activity 70, or earlier if the student is ready, we repeat the one minute alphabet writing check to measure growth. If the student meets the criteria of 40 letters per minute, written in order, all lowercase and formed top to bottom and left to right, no further alphabet writing practice is needed.</p>'
			. '<p><strong>Alphabet handwriting practice is the only tutoring activity that uses letter names.</strong> Letter names have a purpose, just not in teaching reading or spelling. Letters rarely say their names. For reading and spelling, the brain works with sounds, not letter names. Mapping sounds straight to their symbols, without the detour through letter names, is critical for struggling readers. It lightens the mental load.</p>';
	}

	/**
	 * The derived results table, built once and drawn in both places.
	 *
	 * The admin preview and the family's report are the same markup from the
	 * same figures, because two renderers is how a preview starts quietly
	 * disagreeing with the thing it is previewing.
	 */
	/**
	 * What a section's placeholders stand for.
	 *
	 * Any field in the section can be placed in a table or a figure tile, so a
	 * section that records three levels does not also have to store them a
	 * second time to report them. A chosen value is stored as its key, and is
	 * turned back into the words before it goes anywhere near a parent.
	 *
	 * One definition, because the same figures are now presented two ways, and
	 * two copies of this is how a norm reads as "grade-1" in one of them.
	 */
	/**
	 * Does a column heading only repeat the heading already above it?
	 *
	 * A checklist carries its name twice: once as the block's own heading and
	 * once as the label on the column of findings. Where those say the same
	 * thing the second one is noise, and on the writing lists it read as a
	 * line printed twice. The column keeps its heading only where it adds
	 * something the heading above does not already say.
	 *
	 * The comparison ignores case, punctuation and spacing, and treats a
	 * heading that begins with the column's words as saying them: "Grammar
	 * and word usage" under "Grammar and word usage are correct" is a repeat,
	 * and so is the singular "Writing convention" under "Writing conventions".
	 */
	public static function heading_repeats( $heading, $above ) {
		$norm = function ( $text ) {
			$text = strtolower( wp_strip_all_tags( (string) $text ) );
			return preg_replace( '/[^a-z0-9]+/', '', $text );
		};
		$h = $norm( $heading );
		$a = $norm( $above );
		if ( '' === $h || '' === $a ) {
			return false;
		}
		return 0 === strpos( $a, $h ) || 0 === strpos( $h, $a );
	}

	private static function swaps( $section, $values ) {
		$swap = array(
			'{benchmark}' => isset( $section['benchmark'] ) ? (string) $section['benchmark'] : '',
			'{unit}'      => isset( $section['unit'] ) ? (string) $section['unit'] : '',
		);
		foreach ( $section['fields'] as $fkey => $fdef ) {
			// A fixed figure is part of the task, so this knows it whether or
			// not the caller passed it in. Depending on the caller for it is
			// how a denominator goes missing in one of the two places the same
			// figures are drawn and not the other.
			$v = isset( $values[ $fkey ] ) ? $values[ $fkey ] : '';
			if ( '' === $v && isset( $fdef['fixed'] ) ) $v = $fdef['fixed'];
			if ( is_array( $v ) ) continue;
			$v = (string) $v;
			if ( isset( $fdef['options'][ $v ] ) && '' !== $v ) $v = (string) $fdef['options'][ $v ];
			$swap[ '{' . $fkey . '}' ] = $v;
			// The same, after a comma, or nothing (the grade read beside a
			// figure, "36 WCPM, Grade 3", 1.222.0).
			$swap[ '{' . $fkey . '_comma}' ] = '' !== $v ? ', ' . $v : '';
		}

		// A chosen band, split into the two parts a figure tile needs. The
		// whole label — "Grade 1, 60 words per minute" — set at tile size
		// shouted over the score it was there to be compared with. As a bare
		// 60 beside a bare 12 it is the comparison, which is the point of it.
		if ( ! empty( $section['benchmark_lookup'] ) && 'fluency_norm' === $section['benchmark_lookup'] ) {
			$chosen = isset( $values[ $section['benchmark_field'] ] ) ? (string) $values[ $section['benchmark_field'] ] : '';
			$norms  = self::fluency_norms();
			$swap['{norm_grade}'] = isset( $norms[ $chosen ] ) ? $norms[ $chosen ]['label'] : '';
			$swap['{norm_wcpm}']  = ( isset( $norms[ $chosen ] ) && null !== $norms[ $chosen ]['wcpm'] )
				? (string) $norms[ $chosen ]['wcpm'] : '';
			// The norm as one cell of the passage results table.
			$swap['{norm_line}'] = ! isset( $norms[ $chosen ] ) ? ''
				: ( null === $norms[ $chosen ]['wcpm']
					? $norms[ $chosen ]['label'] . ', no published norm'
					: $norms[ $chosen ]['wcpm'] . ' WCPM, ' . $norms[ $chosen ]['label'] );
		}

		// The norm for the grade of the passage read, in brackets after it:
		// "52 WCPM, Grade 2 (Norm 100 WCPM)" (Karl, 1.223.0). Nothing where
		// no grade is chosen or the grade has no published norm.
		if ( isset( $section['fields']['grade_read'] ) ) {
			$norms = self::fluency_norms();
			$read  = isset( $values['grade_read'] ) ? (string) $values['grade_read'] : '';
			$swap['{grade_read_norm}'] = ( isset( $norms[ $read ] ) && null !== $norms[ $read ]['wcpm'] ) ? ' (Norm ' . $norms[ $read ]['wcpm'] . ' WCPM)' : '';
		}

		// The word list's minimums: Kindergarten's, which is fixed, and the
		// enrolled grade's, which the tutor chose.
		if ( isset( $section['fields']['min_grade'] ) ) {
			$mins   = self::word_minimums();
			$chosen = isset( $values['min_grade'] ) ? (string) $values['min_grade'] : '';
			$swap['{k_min_line}']     = $mins['k']['wpm'] . ' WPM';
			$swap['{min_grade_line}'] = isset( $mins[ $chosen ] )
				? $mins[ $chosen ]['wpm'] . ' WPM, ' . $mins[ $chosen ]['label'] . ' word list' : '';   // "word list", Karl 1.223.0
		}

		return $swap;
	}

	/**
	 * What each choice in a section's dropdowns turns its placeholders into.
	 *
	 * The tutor's screen previews the results table, and a cell such as the
	 * enrolled grade's minimum has to change the moment the grade is picked,
	 * not after a save. Worked out here, by the same swaps() the report uses,
	 * so the screen never has a second copy of the lists or the wording.
	 */
	public static function live_tokens( $section_id ) {
		$section = self::section( $section_id );
		if ( ! $section ) return array();
		$base = self::swaps( $section, array() );
		$out  = array( 'base' => $base, 'select' => array(), 'derived' => array() );
		foreach ( $section['fields'] as $key => $f ) {
			if ( isset( $f['derived']['minus'] ) ) $out['derived'][ $key ] = $f['derived'];
			if ( ! isset( $f['type'] ) || 'select' !== $f['type'] || empty( $f['options'] ) ) continue;
			foreach ( array_keys( $f['options'] ) as $opt ) {
				$sw = self::swaps( $section, array( $key => (string) $opt ) );
				$changed = array();
				foreach ( $sw as $tok => $val ) {
					if ( '{' . $key . '}' === $tok || ! isset( $base[ $tok ] ) || $base[ $tok ] !== $val ) $changed[ $tok ] = $val;
				}
				$out['select'][ $key ][ (string) $opt ] = $changed;
			}
		}
		if ( ! empty( $section['form_field'] ) ) $out['form_field'] = $section['form_field'];
		return $out;
	}

	/**
	 * A row of figures, drawn as the design draws figures.
	 *
	 * A single result in a one row table is a number floating at the far right
	 * of a wide band, with its label at the far left and nothing joining them.
	 * The design already has a way of showing a figure — the tiles across the
	 * top of a progress report — so this uses that rather than inventing a
	 * second one.
	 *
	 * A tile whose figure has not been entered is left out, and if none of
	 * them have been, there is nothing to show.
	 */
	public static function figures_html( $section_id, $values, $field_key ) {
		$section = self::section( $section_id );
		if ( ! $section || ! isset( $section['fields'][ $field_key ]['tiles'] ) ) return '';
		$cfg = $section['fields'][ $field_key ];

		if ( ! empty( $cfg['unless'] ) ) {
			$other = isset( $values[ $cfg['unless'] ] ) ? trim( (string) $values[ $cfg['unless'] ] ) : '';
			if ( '' !== $other ) return '';
		}

		$swap = self::swaps( $section, $values );

		// The first tile is the figure the whole block exists to report. If it
		// has not been entered there is nothing to report, whatever the tiles
		// beside it hold: a norm chosen for the assessment that was actually
		// done would otherwise be enough to announce a reading nobody did.
		// This is the same rule the tables follow, and it is here rather than
		// inherited because the two draw from the same figures and must not
		// disagree about when there is something to draw.
		$lead = (string) $cfg['tiles'][0]['value'];
		if ( $lead !== strtr( $lead, $swap ) && '' === trim( strtr( $lead, $swap ) ) ) return '';

		$tiles = array();
		foreach ( $cfg['tiles'] as $tile ) {
			$value = strtr( (string) $tile['value'], $swap );
			if ( '' === trim( $value ) ) continue;
			$tiles[] = array( $value, strtr( (string) $tile['label'], $swap ) );
		}
		if ( ! $tiles ) return '';

		$n = min( 4, count( $tiles ) );
		ob_start();
		?>
		<?php if ( ! empty( $cfg['title'] ) ) : ?>
			<h4 class="figs-t"><?php echo esc_html( $cfg['title'] ); ?></h4>
		<?php endif; ?>
		<?php if ( ! empty( $cfg['sub'] ) ) : ?>
			<?php /* Which of the two assessments this was, on a line of its own:
			         run into the title it read as one long sentence, and the
			         part that says what the child actually did is the part a
			         parent needs to pick out. */ ?>
			<p class="figs-s"><?php echo esc_html( $cfg['sub'] ); ?></p>
		<?php endif; ?>
		<div class="kpis n<?php echo (int) $n; ?>" style="margin:14px 0 18px">
			<?php foreach ( $tiles as $tile ) : ?>
				<div class="kpit">
					<div class="n"><?php echo esc_html( $tile[0] ); ?></div>
					<div class="l"><?php echo esc_html( $tile[1] ); ?></div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function score_table_html( $section_id, $values, $field_key = null, $live = false ) {
		$section = self::section( $section_id );
		if ( ! $section ) return '';

		// A section may carry more than one drawn table — one explaining how
		// the levels are read, one reporting the child's — so the caller can
		// name the one it means. Without a name, the first is used, which is
		// what every caller wanted back when there was only ever one.
		$cfg = null;
		if ( null !== $field_key ) {
			if ( isset( $section['fields'][ $field_key ]['type'] )
				&& 'score_table' === $section['fields'][ $field_key ]['type'] ) {
				$cfg = $section['fields'][ $field_key ];
			}
		} else {
			foreach ( $section['fields'] as $f ) {
				if ( isset( $f['type'] ) && 'score_table' === $f['type'] ) { $cfg = $f; break; }
			}
		}
		if ( ! $cfg ) return '';

		// One of two alternative assessments: drawn only for the one done.
		if ( ! self::shows_for_form( $section_id, $cfg, $values ) ) return '';

		$swap = self::swaps( $section, $values );

		// A table can stand aside for another one. Two accounts of the same
		// minute of reading, side by side, leave a parent working out which of
		// them counted, so the section says which takes precedence rather than
		// leaving it to whichever happens to be drawn first.
		if ( ! empty( $cfg['unless'] ) ) {
			$other = isset( $values[ $cfg['unless'] ] ) ? trim( (string) $values[ $cfg['unless'] ] ) : '';
			if ( '' !== $other ) return '';
		}

		// Nothing has been counted yet, so there is no result to table. A
		// table showing only its fixed rows reads as a finding about the
		// child rather than as a section nobody has reached.
		//
		// Only tables that report the child's score wait like this. A table
		// that explains how the levels are read says the same thing whether
		// or not anybody has been assessed, so it is drawn either way.
		$reports_score = false;
		foreach ( array_merge( $cfg['head'], $cfg['rows'] ) as $part ) {
			foreach ( (array) $part as $cell ) {
				if ( false !== strpos( (string) $cell, '{score' ) ) { $reports_score = true; break 2; }
			}
		}
		if ( $reports_score && '' === trim( (string) $swap['{score}'] ) ) return '';

		// A table can name the figure it exists to report, where that is not
		// the score.
		if ( ! empty( $cfg['needs'] ) ) {
			$need = isset( $values[ $cfg['needs'] ] ) ? trim( (string) $values[ $cfg['needs'] ] ) : '';
			if ( '' === $need ) return '';
		}

		// The head row carries figures in some sections and column labels in
		// others, so it is substituted the same way the body is.
		// The head row carries column labels in some sections and a reported
		// value in others, so whether it counts as content has to be worked
		// out rather than assumed. A table whose only filled band is the one
		// in the head is still a table with something to say.
		$head      = array();
		$head_says = false;
		$head_asks = false;
		foreach ( $cfg['head'] as $h ) {
			$raw = (string) $h;
			$out = strtr( $raw, $swap );
			if ( $raw !== $out ) {
				$head_asks = true;                                  // it reports a figure
				if ( '' !== trim( $out ) ) $head_says = true;       // and the figure is there
			}
			$head[] = $out;
		}

		// The figure this table reports has not been entered. Its other rows
		// may well have values — a fixed target, or a band chosen for the
		// assessment that was actually done — and drawing the table on the
		// strength of those says a reading happened that did not. That is how
		// the Kindergarten table appeared on every report the moment a norm
		// was picked, with the figure it exists to report left blank.
		if ( $head_asks && ! $head_says ) return '';

		$rows = array();
		$tpls = array();   // each kept row as written, for a preview that follows the inputs
		foreach ( $cfg['rows'] as $row ) {
			$cells = array();
			foreach ( $row as $cell ) $cells[] = strtr( (string) $cell, $swap );
			// A row whose figure has not been entered is not shown. A parent
			// reading "Total letters written:" with nothing after it assumes
			// something is broken rather than that it is early days.
			// A table can ask to keep its one row of results whatever its last
			// column holds: its own score check above already decided whether
			// there is a reading to report.
			if ( empty( $cfg['keep_row'] ) && '' === trim( (string) end( $cells ) ) ) continue;
			$rows[] = $cells;
			$tpls[] = $row;
		}
		if ( ! $rows && ! $head_says ) return '';

		ob_start();
		?>
		<?php
		/*
		 * Where the head row goes, and why it is not always the same place.
		 *
		 * The design bands the first row of the table body and leaves the head
		 * above it plain. So a head row that is column labels — Level,
		 * Description — belongs in the thead, plain, with the first finding
		 * banded under it. A head row that is itself a finding, such as the
		 * score or the independent reading level, belongs in the body, because
		 * it is the row the design means to band.
		 *
		 * Getting this wrong is not subtle once you see it and is invisible
		 * until you do: the band lands on the second finding, so a table of
		 * three bands appears to be highlighting the middle one.
		 */
		$head_in_body = $head_says;
		?>
		<div class="tablewrap"><table class="doc">
			<?php if ( ! empty( $cfg['title'] ) || ! $head_in_body ) : ?>
				<thead>
					<?php if ( ! empty( $cfg['title'] ) ) : ?>
						<tr><th colspan="<?php echo (int) count( $cfg['head'] ); ?>"><strong><?php echo esc_html( $cfg['title'] ); ?></strong></th></tr>
					<?php endif; ?>
					<?php if ( ! $head_in_body ) : ?>
						<tr><?php foreach ( $head as $h ) : ?><th><strong><?php echo esc_html( $h ); ?></strong></th><?php endforeach; ?></tr>
					<?php endif; ?>
				</thead>
			<?php endif; ?>
			<tbody>
				<?php if ( $head_in_body ) : ?>
					<tr><?php foreach ( $head as $h ) : ?><td><?php echo esc_html( $h ); ?></td><?php endforeach; ?></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $ri => $row ) : ?>
					<tr><?php foreach ( $row as $ci => $cell ) :
						// On the tutor's screen a cell built from the inputs
						// carries what it was built from, so it can follow them
						// before anything is saved.
						$tpl = (string) $tpls[ $ri ][ $ci ];
						$attr = ( $live && false !== strpos( $tpl, '{' ) ) ? ' data-tpl="' . esc_attr( $tpl ) . '"' : '';
						?><td<?php echo $attr; ?>><?php echo esc_html( $cell ); ?></td><?php endforeach; ?></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $cfg['note'] ) ) : ?>
			<p class="note"><?php echo esc_html( $cfg['note'] ); ?></p>
		<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function screen_label( $screen ) {
		$s = self::screens();
		return isset( $s[ $screen ] ) ? $s[ $screen ]['label'] : $screen;
	}

	/**
	 * Every section, keyed by the same id the front end uses as its DOM id
	 * ("dxsec-1", "sec-missed-lessons", ...). Order here is the order the
	 * parent sees, and the order the tutor fills in.
	 */
	public static function sections() {
		if ( null !== self::$sections ) return self::$sections;

		$s = array();

		/* ---------------------------------------------------------------
		 * Reading diagnostic
		 * ------------------------------------------------------------- */

		$s['sec-assessment-overview'] = array(
			// At the top of every diagnostic, whatever else is filled in (1.233.0).
			'always'  => true,
			'screen'  => self::SCREEN_REPORT,
			'label'   => 'Assessment overview',
			'eyebrow' => 'Start here',
			'thread'  => false,
			'summary' => 'The one-paragraph plain-language summary a parent reads first.',
			'fields'  => array(
				// These three name the report in its heading, so they are not
				// printed again as rows underneath it.
				// Which of the four this is. It decides where the assessment
				// sits on the family's progress chart, and which of the three
				// milestone cards above it lights up.
				'kind'          => array( 'type' => 'select', 'label' => 'Which assessment', 'card' => true,
					'default' => self::KIND_DEFAULT, 'options' => self::assessment_kinds(),
					'help' => 'A programme always begins with the initial assessment. An interim one can be done at any point and does not replace the three.' ),
				'assessed_on'   => array( 'type' => 'date',   'label' => 'Assessment date', 'card' => true ),
				'assessed_by'   => array( 'type' => 'staff',  'label' => 'Assessed by', 'card' => true ),
				// "Grade at assessment" used to be typed here. Karl removed it in
				// 1.151: the report reads the grade from the student record, as it
				// already did the birth date, age and school.
				// An "Introduction at the top of the report" field used to sit here;
				// Karl removed it in 1.151 (the overview carries notes and
				// instructions). Anything typed into it stays in the database unused.
				// A "Headline finding" sentence used to sit here; Karl removed it
				// from the diagnostic. Anything already typed into it stays in
				// the database and is no longer shown or edited.
				// The practice's standing wording on every new diagnostic, which
				// only a senior manager or an administrator may change (Laurel,
				// 1.166). A report that already has its own overview keeps it.
				'overview'      => array(
					'type'      => 'rich',
					'edit_rank' => 3,
					'label'     => 'Overview',
					'help'      => 'The same on every diagnostic. Changed for every report under Settings, Report wording.',
					'shipped'   => self::overview_text(),
				),
			),
		);

		$skills = array(
			'dxsec-1' => array(
				'label' => 'Writing the alphabet',
				'sub'   => 'Handwriting automaticity',
				'unit'  => 'letters in 60 seconds',
			),
			'dxsec-2' => array(
				'label' => 'Hearing sounds in words',
				'sub'   => 'Phoneme segmentation',
				'unit'  => 'of 36 correct',
			),
			'dxsec-3' => array(
				'label' => 'Reading grade level',
				'sub'   => 'San Diego Quick Assessment',
				'unit'  => 'independent level',
			),
			'dxsec-4' => array(
				'label' => 'Timed reading',
				'sub'   => 'Oral reading fluency, easyCBM',
				'unit'  => 'words correct per minute',
			),
			'dxsec-5' => array(
				'label' => 'Spelling',
				'sub'   => 'Whole words and sounds correct',
				'unit'  => 'sounds correct',
			),
			'dxsec-6' => array(
				'label' => 'Writing',
				'sub'   => 'Independent writing sample',
				'unit'  => 'words written',
			),
		);
		$n = 1;
		foreach ( $skills as $id => $meta ) {
			$s[ $id ] = array(
				'screen'  => self::SCREEN_REPORT,
				'label'   => $meta['label'],
				'eyebrow' => 'Section ' . $n . ' of 6',
				'thread'  => true,
				'card'    => true, // also renders as a summary card at the top of the report
				'summary' => $meta['sub'],
				'fields'  => array(
					// Everything marked 'card' is drawn on the summary card at
					// the top of the report. It must not also be listed as a
					// row in the section body: a family reading "Meter fill, 0
					// to 100: 63" is being shown the machinery.
					'score'      => array( 'type' => 'text',     'label' => 'Score', 'card' => true, 'help' => $meta['unit'] . '. Leave blank and this card is not shown.' ),
					'score_of'   => array( 'type' => 'text',     'label' => 'Out of', 'card' => true ),
					'unit'       => array( 'type' => 'text',     'label' => 'Unit shown to parents', 'card' => true, 'default' => $meta['unit'] ),
					'status'     => array( 'type' => 'select',   'label' => 'Where this sits', 'card' => true, 'options' => array(
						'strength'   => 'A strength',
						'developing' => 'Developing',
						'priority'   => 'A priority to work on',
					) ),
					'meter_pct'  => array( 'type' => 'number',   'label' => 'Meter fill, 0 to 100', 'card' => true, 'help' => 'Drives the bar on the card. Colour is never the only signal.' ),
					'baseline'   => array( 'type' => 'text',     'label' => 'Baseline marker', 'card' => true ),
					'card_note'  => array( 'type' => 'textarea', 'label' => 'One-line card summary', 'card' => true, 'help' => 'The sentence on the card, before the parent opens the detail.' ),
					'body'       => array( 'type' => 'rich',     'label' => 'Full section', 'help' => 'Everything the parent sees when they open this section.' ),
					'images'     => array( 'type' => 'gallery',  'label' => 'Work samples' ),
				),
			);
			$n++;
		}

		// The two structured tables inside the diagnostic. Rows the tutor
		// leaves at "Not assessed" are not shown to the parent at all.
		// The two checklists inside the diagnostic. Rows the tutor leaves at
		// "Not assessed" are not shown to the parent at all, and a row set to
		// "Heading" is a label that divides the list rather than a finding.
		// 'conv' is the design's own layout for these: a verdict chip beside
		// the convention and its note, which reads far better on a phone than
		// a three-column table does.
		$checklist = array(
			''      => 'Not assessed',
			'yes'   => 'Yes',
			'no'    => 'No',
			'na'    => 'Not applicable',
			'group' => 'Heading, not a finding',
		);
		/*
		 * Writing, which is judged against two fixed lists.
		 *
		 * There is nothing to count here and no goal to count towards, so the
		 * card reports the lists themselves: how many of the things looked for
		 * were there, out of how many were looked at. A row nobody assessed is
		 * in neither figure, so a part-finished section reports what was done
		 * rather than scoring a child on questions nobody asked.
		 */
		$writing_answers = array(
			''    => 'Not assessed',
			'yes' => 'Yes',
			'no'  => 'No',
			'na'  => 'N/A',
		);

		// The card reads as the fraction it is: two of the sixteen points that
		// were looked at. Hung off a unit it came out as "2 of the things
		// looked for, goal 16 of the things looked for", which is the same
		// phrase twice and a sentence neither time.
		$s['dxsec-6']['unit']            = '';
		$s['dxsec-6']['own_order']       = true;
		$s['dxsec-6']['benchmark_field'] = 'score_of';
		$s['dxsec-6']['meter_note']      = 'Marked yes, out of the points looked at';
		$s['dxsec-6']['fields']          = array(
			// Both figures come from one walk of the same two lists, so the
			// numerator can never be counted out of a different set than the
			// denominator.
			'score' => array(
				'type'    => 'number',
				'label'   => 'Marked yes',
				'card'    => true,
				'derived' => array( 'count' => array( 'fields' => array( 'conventions' ), 'value' => 'yes' ) ),
				'help'    => 'How many of the two lists below were marked yes. The bar is this against however many were answered.',
			),
			'score_of' => array(
				'type'    => 'number',
				'label'   => 'Points looked at',
				'card'    => true,
				'hidden'  => true,
				'derived' => array( 'count' => array( 'fields' => array( 'conventions' ) ) ),
			),

			'body' => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'label'     => 'Intro',
				'help'      => 'How the writing sample was taken. The two lists are drawn under this.',
				'shipped'   => self::writing_intro(),
			),

			'conventions' => array(
				'type'     => 'checklist',
				// Answered with the green tick and red cross, N/A in words (Karl, 1.155).
				'marks'    => true,
				// Rows where No is the stored good answer (Karl, 1.221.1). The
				// spelling row asked "contains some misspelled words", so a piece
				// with none is stored No. It now reads "has no spelling errors",
				// and the tick still stores No, so nothing saved changes meaning.
				'invert'   => array( 'misspelled' ),
				// Conventions and grammar are one list (Karl, 1.222.0). Answers
				// saved in the grammar list are read into this one until the
				// report is next saved (BFTD_Fields::get).
				'merge_from' => 'grammar',
				'label'    => 'Writing conventions and grammar',
				'headings' => array( 'value' => 'Result', 'item' => 'Writing conventions and grammar' ),
				'help'     => 'A row left at "Not assessed" is left out of the family\'s report, and out of both figures on the card.',
				'options'  => $writing_answers,
				'rows'     => array(
					'indent'     => 'Paragraphs are indented',
					'caps_start' => 'Writing piece has <strong>capital letters</strong> at the beginning of every sentence',
					'caps_proper'=> '<strong>Capital letters</strong> used appropriately for <strong>proper nouns</strong>',
					'end_punct'  => 'Writing piece has <strong>punctuation at the end</strong> of every sentence',
					'other_punct'=> '<strong>Other punctuation</strong> is appropriate for sentences',
					'spaces'     => 'There is a <strong>space between each word</strong>',
					// Karl, 1.224.0: renamed, and grammar after it.
					'complete'   => 'No run-on sentences or fragments',
					'grammar'    => 'Grammar (subject-verb agreement, sentence structure)',
					'order'      => 'Overall flow: The writing sample is a paragraph of at least 4 sentences. The sentences follow a logical order with a clear beginning, middle and end.',
					'each_sound' => 'All words contain a <strong>spelling for each sound</strong>',
					'misspelled' => 'Writing piece has no <strong>spelling errors</strong>',
					'multisyll'  => 'Writing piece contains <strong>multisyllable words</strong> (underlined in BLUE)',
				),
				// A note that is always there, with the tutor's own after it.
				'fixed_notes' => array(
					'other_punct' => 'Punctuation errors (marked in RED)',
					'misspelled'  => 'Misspelled words (highlighted in YELLOW)',
				),
			),


			// What the tutor saw, ticked (Karl, 1.223.0), then in their own words.
			'notes_picks' => self::statements_field( array(
				'behaviour' => self::behaviour_group(),
				'idea'      => array( 'title' => 'Coming up with an idea', 'one' => true, 'items' => array(
					'own'      => '[Name] came up with an idea independently, without help.',
					'prompted' => '[Name] came up with an idea after some prompting.',
					'unable'   => '[Name] was not able to come up with an idea, even with support.',
				) ),
				'support'   => array( 'title' => 'Support', 'items' => array(
					'starter'  => '[Name] responded to suggested topics and wrote from a dictated sentence-starter.',
					'no_help'  => 'Offering sentence starters didn&#8217;t make it any easier.',
				) ),
			) ),

			'body_after' => array(
				'type'    => 'rich',
				'label'   => 'Notes',
				'heading' => 'Notes',
				'help'    => 'What you saw, in your own words. Shown under the lists.',
			),

			// Under the notes, which sit under the table (Karl, 1.224.0).
			'images' => array( 'type' => 'gallery', 'label' => 'Work samples' ),

			'method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::writing_method(),
			),
		);
		/*
		 * Spelling, which is a set of measures and a list of patterns.
		 *
		 * The three measures go in a table because they are three different
		 * kinds of thing and a row of tiles would imply they were comparable:
		 * a word list is a level, correct spellings counts sounds, and the
		 * spelling score counts whole words. What they have in common is only
		 * that a tutor read them off the same sheet.
		 *
		 * The bar is the spelling score against its own denominator, which is
		 * the one place a goal is simply the other half of the fraction beside
		 * it. Three of twenty-five is twelve per cent, and nobody has to say so.
		 */
		$s['dxsec-5']['unit']            = 'words correct';
		$s['dxsec-5']['own_order']       = true;
		$s['dxsec-5']['benchmark_field'] = 'score_of';
		// The card also gives the individual spellings, out of however many
		// this word list has (Laurel, 1.166).
		$s['dxsec-5']['card_also']       = array( 'key' => 'spellings', 'of' => 'spellings_of', 'label' => 'individual spellings correct' );
		// The card's "Goal 25 words correct" is not the goal: the test is
		// there to find gaps, not to get them all (Karl, 1.223.0).
		$s['dxsec-5']['hide_goal']       = true;
		// The word list's grade under the card's title (Karl, 1.224.2).
		// Just the grade and "word list" (Karl, 1.231.0).
		$s['dxsec-5']['card_summary']    = array( 'field' => 'word_list', 'format' => '%s word list' );
		$s['dxsec-5']['fields']          = array(
			'word_list' => array(
				'type'    => 'select',
				'label'   => 'Word list',
				'card'    => true,
				'options' => self::spelling_lists(),
				'aliases' => self::spelling_list_aliases(),
				'help'    => 'Which graded list the twenty-five words came from.',
			),
			'spellings' => array(
				'type'  => 'number',
				'label' => 'Correct spellings',
				'card'  => true,
				'pair'  => array( 'key' => 'spellings_of', 'sep' => 'of' ),
				'help'  => 'Individual spellings, which counts sounds rather than whole words.',
			),
			'spellings_of' => array( 'type' => 'number', 'label' => 'Out of how many spellings', 'card' => true, 'in_pair' => true ),

			'score'    => array(
				'type'  => 'number',
				'label' => 'Spelling score',
				'card'  => true,
				'pair'  => array( 'key' => 'score_of', 'sep' => 'of' ),
				'help'  => 'Whole words spelled correctly. The bar on the card is this against the number attempted.',
			),
			'score_of' => array( 'type' => 'number', 'label' => 'Out of how many words', 'card' => true, 'in_pair' => true ),

			'body' => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'label'     => 'Intro',
				'help'      => 'What the spelling test is for. The results are drawn under this.',
				'shipped'   => self::spelling_intro(),
			),

			'results' => array(
				'type'  => 'score_table',
				'label' => 'Results',
				'derived_note' => 'Drawn from the figures above. Nothing here is typed.',
				'head'  => array( 'Measure', 'Result' ),
				'rows'  => array(
					array( 'Word list',         '{word_list}' ),
					array( 'Correct spellings', '{spellings} of {spellings_of} individual spellings' ),
					array( 'Spelling score',    '{score} of {score_of} words correct' ),
				),
			),

			// The six challenges are the marking scheme for this test, not a
			// list a tutor writes out each time. Typed from memory they came
			// out worded differently on every report, so two reports for the
			// same child could not be read side by side.
			'challenges' => array(
				'type'     => 'checklist',
				'label'    => 'Challenges',
				'title'    => 'Challenges',
				'headings' => array( 'value' => 'Result', 'item' => 'Challenges' ),
				'help'     => 'A row left at "Not assessed" is left out of the family\'s report entirely. The note is optional.',
				'options'  => array(
					''    => 'Not assessed',
					'yes' => 'Yes',
					'no'  => 'No',
					'na'  => 'N/A',
				),
				// Karl, 1.223.0: reversals spelled out, inserts after omits, and
				// five more at the bottom. "puts blends together" was removed earlier.
				'rows'     => array(
					'reversals' => 'Reversals: the final letter is mirrored or flipped. Common: b/d, p/q. Less common: n/u, s, z, j, J, N. Least common: e, g, k, a',
					'omits'     => 'omits spellings',
					'inserts'   => 'inserts spellings',
					// Reworded, and three rows added (Karl, 1.231.0).
					'basic'     => 'trouble with basic 2-3 letter spellings (e.g., sh, ch, th, ck, tch)',
					'multi'     => 'trouble with advanced 2-4 letter spellings (e.g., ai, ee, igh, eigh, ough)',
					'order'     => 'Writes sounds out of order (e.g., &#8220;ta&#8221; for at, &#8220;pu&#8221; for up)',
					'reversed'  => 'Reverses letters within a spelling (e.g., &#8220;hs&#8221; for <em>sh</em>, &#8220;ia&#8221; for <em>ai</em>)',
					'vowels'    => 'trouble spelling common vowel sounds (e.g., bat, bet, bit, hot, but)',
					'conventions' => 'trouble with spelling conventions, e.g. when to double FLSZ at the end of a word, how to spell /k/ at the beginning, middle, and end of a word; how to spell /ch/ and /j/ at the end, etc.',
					'rules'     => 'trouble with spelling rules: e.g. regular plurals, doubling rule, change Y rule, drop silent e rule',
					'affixes'   => 'trouble with affixes (prefixes and/or suffixes)',
					'matches_sounds' => 'spelling errors consistent with results in the &#8220;hearing sounds in words&#8221; assessment',
				),
				// Replaced by "Reverses letters within a spelling", where Yes means
				// the opposite. A report that answered it keeps it; no other
				// report is offered it (1.231.0).
				'retired_rows' => array(
					'in_order'  => 'consistently wrote sounds in the correct order from left to right',
				),
				'placeholders' => array( 'reversals' => 'Specify reversal(s)' ),
			),


			// What the tutor saw, ticked (Karl, 1.223.0), then in their own words.
			'notes_picks' => self::statements_field( array( 'behaviour' => self::behaviour_group() ) ),

			'body_after' => array(
				'type'    => 'rich',
				'label'   => 'Notes',
				'heading' => 'Notes',
				'help'    => 'What you saw, in your own words. Shown under the results.',
			),

			// Under the notes, which sit under the table (Karl, 1.224.0).
			'images' => array( 'type' => 'gallery', 'label' => 'Work samples' ),

			'method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::spelling_method(),
			),
		);

		/*
		 * Writing the alphabet, which is measured rather than judged.
		 *
		 * Four of the fields the other areas carry are answers this one
		 * already knows. The unit is always letters in 60 seconds. The goal
		 * is always 40, which is the published automaticity benchmark, not a
		 * per-child target. The meter is that fraction against that goal, so
		 * asking a tutor to work out a percentage is asking them to do
		 * arithmetic the page can do and get wrong in a way nobody notices.
		 * And where it sits is what the strengths and growth areas section
		 * is for, said once rather than twice.
		 *
		 * The card's own one-liner is the fixed line under its title, which
		 * is the same for every child because the thing being measured is.
		 * A second sentence to write per report was asking for a summary of
		 * a summary.
		 *
		 * What is left is the only thing a tutor actually counted: how many
		 * letters were right, out of how many were written.
		 */
		$s['dxsec-1']['benchmark'] = 40;
		$s['dxsec-1']['unit']      = 'letters in 60 seconds';
		$s['dxsec-1']['own_order'] = true;
		$s['dxsec-1']['fields']    = array(
			'score'     => array(
				'type'  => 'number',
				'label' => 'Letters correct, out of 40',
				'card'  => true,
				'pair'  => array( 'key' => 'score_of', 'sep' => '/' ),
				'help'  => 'What the one minute timing produced. The goal of 40 is fixed, and the bar on the card is worked out from it.',
			),
			// Always forty, at Karl's direction: stated, not typed, the way the
			// segmentation task's 36 is. It is the goal the card's bar is drawn
			// against, not how many letters the child wrote.
			'score_of'  => array( 'type' => 'number', 'label' => 'Out of', 'card' => true, 'in_pair' => true, 'fixed' => 40 ),
			// How many the child actually wrote, typed. The "Total letters
			// written" row read the fixed 40, so every report said 40: Kaine
			// wrote 26 and his read 25 correct of 40 written (Laurel, 1.163).
			// Left empty, the row is left off, as any row with no figure is.
			'written'   => array(
				'type'  => 'number',
				'label' => 'Letters written',
				'help'  => 'Every letter written in the minute, right or wrong. Shown as "Total letters written" in the results table.',
			),
			// Standing wording. It explains what the task measures and why it
			// matters, which is the same on every report the practice sends,
			// so it is not one tutor's to reword on a Tuesday. It says "the
			// student" rather than a name, which keeps it right for a girl,
			// a boy and a grown adult learner without anybody editing it.
			'body'      => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'label'     => 'Intro',
				'help'      => 'What the task is and why it matters. The results tables are drawn under this.',
				'shipped'   => self::alphabet_intro(),
			),

			// Drawn from the fraction and the goal. There is nothing to type,
			// so it is not a field a tutor ever meets; it is here because the
			// order of the fields is the order of the section.
			'score_table' => array(
				'type'  => 'score_table',
				'label' => 'Results',
				'title' => 'One minute timed handwriting and alphabet assessment',
				'head'  => array( 'Score', 'Detail' ),
				'rows'  => array(
					array( 'Letters produced correctly', '{score}' ),
					array( 'Total letters written',      '{written}' ),
					array( 'Goal',                       '40 correct lowercase letters per minute' ),
				),
			),

			// The marking rules, which are the same for every child because
			// they are how the task is marked. What changes report to report
			// is whether anything needs saying about a rule, so that is the
			// only thing anybody types.
			'marking' => array(
				'type'   => 'criteria',
				'label'  => 'What counted, and what did not',
				'help'   => 'The rules are fixed. Tick what counted as correct and cross what counted as incorrect, or leave a row at N/A, and add a comment wherever something needs saying. A row left at N/A with no comment shows the family a tick, meaning nothing to report.',
				'groups' => array(
					'correct' => array(
						'label' => 'Counted as correct',
						'tone'  => 'sage',
						// A tick or N/A only (Karl, 1.222.0).
						'marks' => array( 'yes' ),
						'rows'  => array(
							'lowercase' => 'Lowercase letters, even if out of order',
							'bottom_up' => 'Letters formed from bottom to top, provided the finished letter is correct',
							'capitals'  => 'Capital letters, because the number of letters written correctly is what matters for handwriting fluency',
							'direction' => 'Directionality issue: the shape is right but the strokes went the wrong way',
							// Karl, 1.223.0.
							'omitted'   => 'Omitted letter(s)',
						),
					),
					'incorrect' => array(
						'label' => 'Counted as incorrect',
						'tone'  => 'clay',
						// A cross or N/A only (Karl, 1.222.0).
						'marks' => array( 'no' ),
						'rows'  => array(
							// A tick against a rule about mistakes is ambiguous:
							// it could mean there were none, or that nobody
							// looked. This one says which.
							'reversals' => array(
								'label' => 'Reversals: the final letter is mirrored or flipped. Common: b/d, p/q. Less common: n/u, s, z, j, J, N. Least common: e, g, k, a',
								'empty' => 'No reversals',
							),
							// Anything else that cost a letter, such as one too
							// hard to read (Laurel). Left off the report when
							// nothing is marked or written against it, because
							// a tick beside a bare "Other" says nothing.
							'other' => array(
								'label'        => 'Other',
								'only_if_said' => true,
							),
						),
					),
				),
				'footer' => array(
					'label' => 'Lowercase alphabet, 26 letters',
					'value' => 'a b c d e f g h i j k l m n o p q r s t u v w x y z',
				),
			),

			// What the tutor saw, ticked (Karl, 1.223.0), then in their own words.
			'notes_picks' => self::statements_field( array(
				'benchmark' => array( 'title' => 'Benchmark', 'one' => true, 'items' => array(
					// "Well below" was taken out (Karl, 1.224.0).
					'below'      => '[Name] performed <strong>below</strong> the benchmark of 40 correctly formed lower-case letters in one minute.',
					'achieved'   => '[Name] <strong>achieved</strong> the benchmark of 40 correctly formed lower-case letters in one minute.',
					'surpassed'  => '[Name] <strong>surpassed</strong> the benchmark of 40 correctly formed lower-case letters in one minute.',
				) ),
				'behaviour' => self::behaviour_group(),
			) ),

			'body_after' => array(
				'type'    => 'rich',
				'label'   => 'Notes',
				'heading' => 'Notes',
				'help'    => 'What you saw, in your own words. Shown under the results.',
			),

			// Under the notes, which sit under the table (Karl, 1.224.0).
			'images'     => array( 'type' => 'gallery', 'label' => 'Work samples' ),

			// Standing wording again: how the method addresses what the task
			// measures. The same answer on every report, so it is held at the
			// same level as the explanation at the top.
			'method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::alphabet_method(),
			),
		);

		/*
		 * Hearing sounds in words, which is counted rather than judged.
		 *
		 * The same shape as the alphabet, and for the same reason: the task
		 * is fixed, so most of the fields the generated set offers are
		 * questions this section already knows the answer to. It is always
		 * out of 36, the target is always every sound, and where it sits is
		 * what the strengths and growth areas section is for.
		 *
		 * What a tutor actually counted is how many sounds were right, out of
		 * how many were asked. Both numbers are kept, because a tutor who
		 * assesses part of the list still has a real fraction to record, and
		 * the bar is worked out from the first of them against the fixed 36.
		 */
		$s['dxsec-2']['benchmark'] = 36;
		$s['dxsec-2']['unit']      = 'correct';
		$s['dxsec-2']['own_order'] = true;
		$s['dxsec-2']['fields']    = array(
			'score'    => array(
				'type'  => 'number',
				'label' => 'Sounds correct, out of sounds assessed',
				'card'  => true,
				'pair'  => array( 'key' => 'score_of', 'sep' => '/' ),
				'help'  => 'What the segmentation task produced. The target of 36 is fixed, and the bar on the card is worked out from it.',
			),
			// Always thirty-six, so it is stated rather than typed. A number
			// a person retypes on every report is a number that eventually
			// disagrees with the target the bar is worked out from.
			'score_of' => array(
				'type'    => 'number',
				'label'   => 'Sounds assessed',
				'card'    => true,
				'in_pair' => true,
				'fixed'   => 36,
			),

			'body' => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'label'     => 'Intro',
				'help'      => 'What the task is and why it matters. The results table is drawn under this.',
				'shipped'   => self::segmenting_intro(),
			),

			// Drawn from the fraction and the fixed target. Nothing to type.
			'score_table' => array(
				'type'  => 'score_table',
				'label' => 'Results',
				'title' => 'Phoneme segmentation assessment',
				'head'  => array( 'Score', '{score} / {score_of}' ),
				'rows'  => array(
					array( 'Target', '100 per cent, for students of every age' ),
				),
				'note'  => 'A student who achieves 100 per cent on the pre-assessment does not need to be retested on segmenting.',
			),

			// The page of work the score was counted from, ahead of the notes
			// a tutor writes about it, because they describe what is above.
			'images' => array( 'type' => 'gallery', 'label' => 'Work samples' ),

			// Notes are ticked from a list rather than typed (Karl, 1.222.0).
			'errors_seen' => array(
				'type'    => 'multi',
				'label'   => 'Notes',
				'heading' => 'Notes',
				// Five at the top and Other at the end, each with a comment
				// beside it (Karl, 1.224.0). The comments are kept in errors_notes.
				'notes'   => 'errors_notes',
				'options' => self::sound_notes(),
				'help'    => 'Tick everything you saw, and add a comment beside any of them. Shown under the results.',
			),
			// The comment beside each, drawn by the list above.
			'errors_notes' => array( 'type' => 'multi_notes', 'label' => 'Comments', 'of' => 'errors_seen', 'drawn_by' => 'errors_seen', 'options' => self::sound_notes() ),
			// How the student came across, ticked (Karl, 1.223.0).
			'notes_picks' => self::statements_field( array( 'behaviour' => self::behaviour_group() ) ),
			// Typed before the list: kept, and shown only where a report has some.
			'body_after' => array(
				'type'    => 'rich',
				'label'   => 'Notes typed before the list',
				'heading' => 'Notes',
				'legacy'  => true,
				'help'    => 'Typed on this report before the list. Shown under the results.',
			),

			'method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::segmenting_method(),
			),
		);

		/*
		 * Reading grade level, which is a level rather than a count.
		 *
		 * The score is one of the named levels, so it is chosen rather than
		 * typed: a free text box here produced "Preprimer", "pre-primer" and
		 * "PP" for the same finding. There is no denominator, because a level
		 * is not a fraction, and the bar is the level's position in the list
		 * against Grade 11, the thirteenth: Preprimer shows a thirteenth
		 * filled, and Grade 11 and above show full.
		 */
		// The bar fills at Grade 11 (1.170), the end of the range the card
		// names and the scale at the top of the report draws. It filled at
		// Grade 8 until then, so a Grade 9 reader showed a full bar under
		// "Preprimer to Grade 11".
		$s['dxsec-3']['benchmark']  = self::reading_level_rank( self::READING_TOP );
		$s['dxsec-3']['unit']       = '';
		$s['dxsec-3']['own_order']  = true;
		$s['dxsec-3']['score_rank'] = 'reading_level';   // how the bar reads the score
		$s['dxsec-3']['meter_note'] = 'Preprimer to Grade 11';   // the levels run to Grade 11 (Laurel, 1.166)
		$s['dxsec-3']['fields']     = array(
			'score' => array(
				'type'    => 'select',
				'label'   => 'Independent reading level',
				'card'    => true,
				'options' => array_merge( array( '' => 'Not assessed' ), self::reading_levels() ),
				'help'    => 'The level the student reads at without help. The bar on the card is this level\'s place in the list.',
			),

			// The other two bands, chosen from the same ten levels. They sit
			// beside the independent level because a tutor reads all three off
			// one scoring sheet in one go, and they are marked as drawn
			// elsewhere so they are not also printed as loose rows under the
			// table that already reports them.
			'instructional' => array(
				'type'    => 'select',
				'label'   => 'Instructional level',
				'card'    => true,
				'options' => array_merge( array( '' => 'Not assessed' ), self::reading_levels() ),
				'help'    => 'Three to four errors. Shown in the word reading table.',
			),
			'frustration' => array(
				'type'    => 'select',
				'label'   => 'Frustration level',
				'card'    => true,
				'options' => array_merge( array( '' => 'Not assessed' ), self::reading_levels() ),
				'help'    => 'Five or more errors. Shown in the word reading table.',
			),

			'body' => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'label'     => 'Intro',
				'help'      => 'What the assessment is for. The table of levels is drawn under this.',
				'shipped'   => self::wordreading_intro(),
			),

			// How the levels are read. Fixed, and the same for every child,
			// so it is drawn rather than written, and it is drawn whether or
			// not this child has been assessed yet.
			'levels_key' => array(
				'type'  => 'score_table',
				'label' => 'How the levels are read',
				'derived_note' => 'Fixed, and the same on every report. Nothing here is typed.',
				'head'  => array( 'Level', 'Description' ),
				'rows'  => array(
					array( 'Independent, 0 to 2 errors',   'Reads comfortably, accurately and fluently without help. Ideal for silent reading and confidence building.' ),
					array( 'Instructional, 3 to 4 errors', 'Reads with some support. The optimal zone for instruction and guided text.' ),
					array( 'Frustration, 5 or more errors', 'Too difficult even with support. Not appropriate for instruction or assessment passages.' ),
				),
			),

			// This child's own result against those three bands, drawn from the
			// three choices above rather than typed a second time. A band left
			// at "Not assessed" is left out of the table entirely, the same as
			// every other empty field in this report.
			'levels' => array(
				'type'  => 'score_table',
				'label' => 'Word reading fluency assessment',
				'title' => 'Word reading fluency assessment',
				'derived_note' => 'Drawn from the three levels chosen above. Nothing here is typed.',
				'head'  => array( 'Independent level, 0 to 2 errors', '{score}' ),
				'rows'  => array(
					array( 'Instructional level, 3 to 4 errors',  '{instructional}' ),
					array( 'Frustration level, 5 or more errors', '{frustration}' ),
				),
			),

			'images' => array( 'type' => 'gallery', 'label' => 'Work samples' ),

			// What the tutor saw, ticked (Karl, 1.223.0), then in their own words.
			'notes_picks' => self::statements_field( array(
				'level' => array( 'title' => 'Reading grade level', 'one' => true, 'items' => array(
					'at'    => '[Name] reads words independently at grade level.',
					'above' => '[Name] reads words independently above grade level.',
					'one'   => '[Name] reads words independently about one grade below the current grade.',
					'two'   => '[Name] reads words independently two or more grades below the current grade.',
				) ),
				'behaviour' => self::behaviour_group(),
			) ),

			'body_after' => array(
				'type'    => 'rich',
				'label'   => 'Notes',
				'heading' => 'Notes',
				'help'    => 'What you saw, in your own words. Shown under the results.',
			),

			'method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::wordreading_method(),
			),
		);

		/*
		 * Reading a passage, which is three counts and a comparison.
		 *
		 * The figure that matters is correct words per minute, and what makes
		 * it mean anything is the end-of-year norm for a grade. That norm is
		 * not a property of this section, the way forty letters or thirty-six
		 * sounds are: it changes with the child. So the bar's goal is read
		 * from a field rather than fixed on the section, which is the only
		 * place in this report where that is true.
		 *
		 * Two of the ten bands have no published figure, and a bar cannot be
		 * drawn against nothing. That is handled by saying so beside the score
		 * rather than by inventing a number to divide by.
		 */
		$s['dxsec-4']['unit']            = 'correct words per minute';
		$s['dxsec-4']['own_order']       = true;
		$s['dxsec-4']['benchmark_field']  = 'norm';
		$s['dxsec-4']['benchmark_lookup'] = 'fluency_norm';   // the band stands for a figure

		// Two assessments, and a student does one. The tutor says which; a
		// report from before there was a choice is read from what was filled
		// in, word list first, as it always was. Fields marked 'form' belong
		// to one of them only, on the report and on the tutor's screen.
		$s['dxsec-4']['form_field']     = 'form';
		$s['dxsec-4']['form_infer']     = array( 'kinder' => 'kinder_score', 'passage' => 'words' );
		$s['dxsec-4']['form_benchmark'] = array(
			'kinder' => array( 'field' => 'min_grade', 'lookup' => 'word_minimum' ),
		);
		// What the card says for each assessment (Karl, 1.221.0): the word
		// list is not oral reading fluency, and nothing is taken off it, so its
		// figure is words per minute rather than correct words per minute.
		$s['dxsec-4']['form_card'] = array(
			'kinder'  => array( 'summary' => 'Kindergarten word list, easyCBM', 'unit' => 'words per minute' ),
			'passage' => array( 'summary_field' => 'grade_read', 'summary_format' => '%s passage, easyCBM' ),
		);
		$s['dxsec-4']['fields']          = array(
			'form' => array(
				'type'    => 'select',
				'label'   => 'Which assessment',
				'card'    => true,   // a choice, not something printed on the report
				'options' => array(
					''        => 'Not chosen',
					'passage' => 'Timed passage reading',
					'kinder'  => 'Kindergarten word fluency',
				),
				'help'    => 'Only one is done. The report shows the one chosen here. Kindergarten word fluency is for a student whose independent reading level is Kindergarten or lower.',
			),

			// The grade of the passage the student read (Karl, 1.221.0): the same
			// grades as the norm below, without the figures, which are the norm's.
			'grade_read' => array(
				'type'    => 'select',
				'label'   => 'Grade level read',
				'card'    => true,
				'form'    => 'passage',
				'options' => self::grade_read_options(),
				'help'    => 'The grade of the passage the student read. Shown under the card title.',
			),
			'words'  => array( 'type' => 'number', 'label' => 'Total words read', 'card' => true, 'form' => 'passage',
			                   'help' => 'What the one minute timing produced, before errors are taken off.' ),
			'errors' => array( 'type' => 'number', 'label' => 'Errors', 'card' => true, 'form' => 'passage' ),

			// Total words read, less the errors. On the word list there is no
			// passage and no errors to take off, so the figure is the one
			// counted from the list.
			'score'  => array( 'type' => 'number', 'label' => 'Correct words per minute', 'card' => true, 'form' => 'passage',
			                   'derived' => array( 'minus' => array( 'words', 'errors' ), 'else' => 'kinder_score', 'else_form' => 'kinder' ),
			                   'help' => 'The figure the card reports. The bar is this against the norm chosen below.' ),
			'norm'   => array(
				'type'    => 'select',
				'label'   => 'End of year norm for enrolled grade',
				'card'    => true,
				'form'    => 'passage',
				'options' => self::fluency_norm_options(),
				'help'    => 'The band this reading is measured against. It sets the goal on the card.',
			),

			'kinder_score' => array(
				'type'  => 'number',
				'label' => 'Total words per minute',
				'card'  => true,
				'form'  => 'kinder',
				'help'  => 'Counted from the one minute Kindergarten word list. The figure the card reports.',
			),
			'min_grade' => array(
				'type'    => 'select',
				'label'   => 'Enrolled grade',
				'card'    => true,
				'form'    => 'kinder',
				'options' => self::word_minimum_options(),
				'help'    => 'Sets the minimum for the enrolled grade in the results table, and the goal on the card.',
			),

			/* ---- Timed passage reading ---- */
			'passage_intro' => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'form'      => 'passage',
				'label'     => 'Intro, timed passage reading',
				'help'      => 'What the assessment is. The norms and the results are drawn under this.',
				'shipped'   => self::passage_intro(),
			),
			'passage_norms' => array(
				'type'  => 'score_table',
				'form'  => 'passage',
				'label' => 'Passage reading norms',
				'title' => 'Passage reading norms for oral reading fluency',
				'derived_note' => 'Fixed, and the same on every report. Nothing here is typed.',
				'head'  => array( 'Grade', '50th percentile (spring) WCPM' ),
				'rows'  => self::passage_norm_rows(),
				'note'  => 'WCPM: words correct per minute, toward the end of a grade level (spring).',
			),
			'passage_results' => array(
				'type'     => 'score_table',
				'live'     => true,
				'form'     => 'passage',
				'keep_row' => true,
				'label'    => 'Results',
				'title'    => '1-minute timed reading, unpracticed grade-level passage',
				'derived_note' => 'Drawn from the figures above. Nothing here is typed.',
				'head'     => array( 'Total words read', 'Errors', 'WCPM (words correct per minute)', 'End of year ORF norm for enrolled grade' ),
				'rows'     => array( array( '{words}', '{errors}', '{score} WCPM{grade_read_comma}{grade_read_norm}', '{norm_line}' ) ),
			),
			'passage_note' => array(
				'type'  => 'reference',
				'form'  => 'passage',
				'label' => 'About the norm',
				'html'  => self::passage_norm_note(),
			),

			/* ---- Kindergarten word fluency ---- */
			'kinder_intro' => array(
				'type'      => 'rich',
				'edit_rank' => 3,
				'form'      => 'kinder',
				'label'     => 'Intro, Kindergarten word fluency',
				'heading'   => 'Kindergarten word fluency assessment',
				'help'      => 'What the assessment is. The minimums and the results are drawn under this.',
				'shipped'   => self::kinder_intro(),
			),
			'kinder_minimums' => array(
				'type'  => 'score_table',
				'form'  => 'kinder',
				'label' => 'Minimum speed benchmarks',
				'derived_note' => 'Fixed, and the same on every report. Nothing here is typed.',
				'head'  => array( 'Grade', 'Minimum speed benchmarks' ),
				'rows'  => self::word_minimum_rows(),
			),
			'kinder_results' => array(
				'type'     => 'score_table',
				'live'     => true,
				'form'     => 'kinder',
				'keep_row' => true,
				'needs'    => 'kinder_score',
				'label'    => 'Results',
				'title'    => '1-minute timed reading, unpracticed Kindergarten word list',
				'derived_note' => 'Drawn from the figures above. Nothing here is typed.',
				'head'     => array( 'Total WPM', 'Minimum WPM for Kindergarten', 'Minimum WPM for enrolled grade' ),
				'rows'     => array( array( '{kinder_score}', '{k_min_line}', '{min_grade_line}' ) ),
				'note'     => 'WPM: words per minute.',
			),

			'images' => array( 'type' => 'gallery', 'label' => 'Work samples' ),

			// What the tutor saw, ticked (Karl, 1.223.0), then in their own words.
			'notes_passage' => self::statements_field( array(
				'behaviour' => self::behaviour_group(),
				'sounded'   => array( 'title' => 'How it sounded', 'items' => array(
					'smooth'    => '[Name] read smoothly and evenly, with expression, and paused naturally at punctuation.',
					'pauses'    => '[Name] did not always pause at punctuation, such as periods and commas.',
					'flat'      => '[Name] read word by word, in a flat voice, without natural expression.',
					'skipped'   => '[Name] skipped words that couldn&#8217;t be read quickly, as instructed.',
					'corrected' => '[Name] stopped several times to self-correct, despite being asked to skip words that couldn&#8217;t be read quickly. This shows self-checking while reading, but it slowed the pace.',
				) ),
				'speed'     => self::speed_group(),
			), array( 'form' => 'passage', 'label' => 'Notes, timed passage reading' ) ),
			'notes_kinder' => self::statements_field( array(
				'behaviour' => self::behaviour_group(),
				'speed'     => self::speed_group(),
			), array( 'form' => 'kinder', 'label' => 'Notes, Kindergarten word list' ) ),

			'body_after' => array(
				'type'    => 'rich',
				'label'   => 'Notes',
				'heading' => 'Notes',
				'help'    => 'What you saw, in your own words. Shown under the results.',
			),

			'passage_method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'form'      => 'passage',
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::passage_method(),
				// Settings lists both; say which is which there only.
				'settings_label' => self::METHOD_HEADING . ', timed passage reading',
			),
			'kinder_method' => array(
				'type'      => 'rich',
				'label'     => self::METHOD_HEADING,
				'heading'   => self::METHOD_HEADING,
				'edit_rank' => 3,
				'form'      => 'kinder',
				'help'      => 'The practice\'s standing answer. Shown under the notes.',
				'shipped'   => self::kinder_method(),
				// Settings lists both; say which is which there only.
				'settings_label' => self::METHOD_HEADING . ', Kindergarten word fluency',
			),
		);

		// A checklist sits inside the document rather than after it: the
		// tutor's notes and how the method addresses what was found both come
		// after the findings. So those two sections get a second body.
		// Every skill area now declares its own fields, so the loop that used
		// to add a body after the checklist has nothing left to serve. It ran
		// after those sections and put its own version back over theirs, which
		// is why a rename to Notes looked as though it had not taken.

		// For the areas still on the generated field set, the work samples
		// close the section. A section that declares its own fields has
		// already said where they go, and this must not quietly move them.
		foreach ( array_keys( $skills ) as $sid ) {
			if ( ! empty( $s[ $sid ]['own_order'] ) ) continue;
			$f = $s[ $sid ]['fields'];
			$images = isset( $f['images'] ) ? $f['images'] : null;
			unset( $f['images'] );
			if ( $images ) $f['images'] = $images;
			$s[ $sid ]['fields'] = $f;
		}

		$s['sec-strengths-areas-for-growth'] = array(
			'screen'  => self::SCREEN_REPORT,
			// "Strengths and weaknesses" in 1.164; back to areas for growth at
			// Laurel's request in 1.166, because "weak" can sting a parent.
			// The second column is "Areas for growth" too since 1.172.
			'label'   => 'Strengths and areas for growth',
			'eyebrow' => 'Profile',
			'thread'  => true,
			// One row per point, in two lists, drawn on the report as one table:
			// Strengths in the first column, Weaknesses in the second (Karl,
			// 1.155). Both lists were bulleted editors before; a report saved
			// then reads its bullets as rows (BFTD_Fields::get, 'from_list').
			// The ticked items, then anything typed before the tick boxes (1.215).
			'pair_table' => array( 'strengths_picks', 'growth_picks' ),
			'fields'  => array(
				// Every item of the practice's list as a tick box, under its
				// heading, with guidance only tutors see (Karl, 1.215, from
				// the "NEW Portal Updates" document).
				'strengths_picks' => array( 'type' => 'picks', 'label' => 'Strengths', 'legacy_of' => 'strengths',
					'picks_of'       => array( 'sec-strengths-areas-for-growth', 'strengths_picks' ),
					'master'         => BFTD_Picks::strengths_shipped(),
					'goal'           => '6 to 8',
					'instructions'   => 'Check only the items observed. The goal is 6-8 strengths. Rows marked Pick one are levels of the same skill, so check only one from that group.',
					'settings_label' => 'Strengths tick list',
					'settings_note'  => 'One bullet per heading, and under it one bullet per item, written: what the family reads | guidance for the tutor. Items whose guidance starts "Pick one", one after another, are one group: ticking one unticks the others. A change here changes the list from now on; a report keeps what it already says.' ),
				// Other: always offered since 1.222.0 (Karl), at the end of each list.
				'strengths' => array( 'type' => 'rows', 'label' => 'Other strengths', 'add_label' => 'Add a line', 'from_list' => 'item',
					'columns' => array( 'item' => array( 'type' => 'text', 'label' => 'Line' ) ),
					'help' => 'Anything the list does not have. Shown on the report after the ticked strengths.' ),
				'growth_picks' => array( 'type' => 'picks', 'label' => 'Areas for growth', 'legacy_of' => 'growth',
					'picks_of'       => array( 'sec-strengths-areas-for-growth', 'growth_picks' ),
					'master'         => BFTD_Picks::growth_shipped(),
					'instructions'   => 'Check only the items observed. A section heading appears in the report when any item under it is checked. Rows marked Pick one are levels of the same skill, so check only one from that group.',
					'settings_label' => 'Areas for growth tick list',
					'settings_note'  => 'One bullet per heading, and under it one bullet per item, written: what the family reads | guidance for the tutor. Items whose guidance starts "Pick one", one after another, are one group: ticking one unticks the others. A change here changes the list from now on; a report keeps what it already says.' ),
				// "Areas for growth" again, at Laurel's request (1.172). The key
				// stays 'growth', so nothing saved moves. Other, as for strengths.
				'growth'    => array( 'type' => 'rows', 'label' => 'Other areas for growth', 'add_label' => 'Add a line', 'from_list' => 'item',
					'columns' => array( 'item' => array( 'type' => 'text', 'label' => 'Line' ) ),
					'help' => 'Anything the list does not have. Shown on the report after the ticked areas.' ),
			),
		);

		$s['sec-recommended-approach'] = array(
			'screen'  => self::SCREEN_REPORT,
			'label'   => 'Recommended approach',
			'eyebrow' => 'The plan',
			// On every diagnostic, whoever saved it (Karl, 1.233.0). It is only
			// standing wording, which otherwise counts as not started.
			'always'  => true,
			'thread'  => true,
			'fields'  => array(
				// Standing wording, as the overview is (Laurel, 1.166).
				'body' => array(
					'type'      => 'rich',
					'edit_rank' => 3,
					'label'     => 'Recommended approach',
					'help'      => 'The same on every diagnostic. Changed for every report under Settings, Report wording.',
					'shipped'   => self::approach_text(),
				),
			),
		);

		$s['sec-instructional-plan'] = array(
			'screen'  => self::SCREEN_REPORT,
			'label'   => 'Instructional plan',
			'eyebrow' => 'The plan',
			'thread'  => true,
			// The ticked lines, then any of the tutor's own, drawn as one list
			// above the free text (Laurel, 1.165).
			'plan_list' => array( 'lines', 'other' ),
			// Drawn ahead of the list (Karl, 1.224.0).
			'lead_fields' => array( 'intro' ),
			'fields'  => array(
				'intro' => array(
					'type'      => 'rich',
					'edit_rank' => 3,
					'label'     => 'Before the plan',
					'help'      => 'The same on every diagnostic, above the plan\'s list. Changed for every report under Settings, Report wording.',
					'shipped'   => self::plan_intro(),
					'settings_note'  => '[Name] is filled in with the student\'s first name.',
				),
				'lines'     => array(
					'type'           => 'ticklist',
					'label'          => 'Plan',
					'master'         => self::plan_master(),
					'master_of'      => array( 'sec-instructional-plan', 'lines' ),
					'settings_label' => 'Master list',
					'settings_note'  => 'One bullet per tick box on every report\'s instructional plan, in this order. Points under a bullet stay with it. A change here changes the choices from now on; a report keeps the wording of the lines already ticked on it.',
					'help'           => 'Untick anything that does not apply. A new report starts with every line ticked. The list itself is kept under Settings, Report wording.',
				),
				'other'     => array( 'type' => 'rows', 'label' => 'Other', 'add_label' => 'Add a line',
					'columns' => array( 'item' => array( 'type' => 'text', 'label' => 'Line' ) ),
					'help' => 'Anything this plan needs that the list does not have. Shown after the ticked lines.' ),
				// The gaps found, ticked; [Name] is the student's first name (Karl, 1.223.0).
				'gaps'      => self::statements_field( array(
					'gaps' => array(
						'title' => 'Gaps to target',
						'lead'  => '<strong>The gaps identified in [Name]&#8217;s assessment are specific and connected, so instruction can target them directly and progress in one area supports the others:</strong>',
						'after' => '<strong>These are highly teachable skills, and [Name]&#8217;s willingness to engage gives us a strong starting point. As [Name] sees progress, confidence follows, and starting new tasks gets easier.</strong>',
						'items' => array(
							'letters'   => 'Letter formation and writing the alphabet automatically',
							'sounds'    => 'Hearing each individual sound in a word',
							'words'     => 'Reading words accurately at grade level',
							'fluency'   => 'Oral reading fluency at grade level',
							'multi'     => 'Sounds spelled with two, three or four letters (like <em>igh</em> or <em>eigh</em>)',
							'endings'   => 'Spelling word endings and suffixes',
							'rules'     => 'Spelling rules (<em>like dropping the silent e before -ing</em>)',
							'applying'  => 'Applying spelling rules in their own writing',
							'writing'   => 'Writing sentences and paragraphs',
						),
					),
				), array( 'label' => 'Gaps to target', 'heading' => '', 'help' => 'Only what you tick is shown to the family, with the sentences above and below it. [Name] is filled in with the student\'s first name.' ) ),
				'body'      => array( 'type' => 'rich', 'label' => 'Instructional plan' ),
				'frequency' => array( 'type' => 'text', 'label' => 'Recommended frequency' ),
				'duration'  => array( 'type' => 'text', 'label' => 'Expected duration' ),
			),
		);

		// The Conclusion section was removed (Karl, 1.221.0). What was written
		// in one before stays stored but is no longer shown.

		/* ---------------------------------------------------------------
		 * Progress report
		 * ------------------------------------------------------------- */

		$s['sec-welcome'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'Welcome',
			'eyebrow' => 'Front matter',
			'thread'  => true,
			'fields'  => array(
				'body' => array( 'type' => 'rich', 'label' => 'Welcome' ),
			),
		);

		$s['sec-progress-overview'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'Progress overview',
			'eyebrow' => 'Where things stand',
			'thread'  => true,
			'chart'   => 'journey',
			'summary' => 'Drawn from every reading diagnostic on file. Nothing here is typed in.',
			'fields'  => array(
				'intro' => array( 'type' => 'textarea', 'label' => 'One-line explainer', 'lede' => true,
					'help' => 'What this chart shows, in a sentence.' ),
			),
			'derived' => 'The three milestone cards and the reading level chart are read from this student\'s reading diagnostics, and the target from the grade on their record. Publish another diagnostic and another point appears.',
		);

		$s['sec-activity-map'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'The spiral made visible',
			'eyebrow' => 'How the method works',
			'thread'  => true,
			'chart'   => 'coverage',
			'fields'  => array(
				'intro' => array( 'type' => 'textarea', 'label' => 'One-line explainer', 'lede' => true, 'help' => 'What this chart shows, in a sentence.' ),
			),
			'derived' => 'Built automatically from the skills the activities on each session teach, and from any skill a tutor recorded on the session itself.',
		);

		$s['sec-texts-read'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'What we have read so far',
			'eyebrow' => 'Reading log',
			'thread'  => true,
			'chart'   => 'texts',
			'fields'  => array(
				'intro' => array( 'type' => 'textarea', 'label' => 'One-line explainer', 'lede' => true ),
			),
			'derived' => 'Every text listed on the activities used in a session. Texts are kept on the activity, so they are written down once.',
		);

		/*
		 * Reading speed, on its own chart.
		 *
		 * A separate section from the reading level rather than a second line
		 * on the same axes: a level and a rate cannot share a y scale, and a
		 * child can gain thirty words a minute inside one reading level, which
		 * the level chart cannot show at all.
		 */
		$s['sec-fluency'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'Words per minute and words correct per minute',
			'eyebrow' => 'Reading speed',
			'thread'  => true,
			'chart'   => 'wpm',
			'fields'  => array(
				'intro' => array( 'type' => 'textarea', 'label' => 'Explainer', 'lede' => true ),
			),
			'derived' => 'Every timed reading on record, against the end of year benchmark for the grade the student is in.',
		);

		/*
		 * How the programme is being attended, rather than what was taught in
		 * it. Placed before the session list because it is the shape of the
		 * thing the list is made of, and because the one figure on it that
		 * changes what a family does — how long since the last session — is
		 * not visible anywhere in a list sorted newest first.
		 */
		$s['sec-attendance'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'Attendance',
			'eyebrow' => 'How it is going',
			'thread'  => true,
			'chart'   => 'attendance',
			'fields'  => array(
				'intro' => array( 'type' => 'textarea', 'label' => 'Explainer', 'lede' => true ),
			),
			'derived' => 'Counted from the session records: how many were attended, moved or missed, and how long it has been since the last one.',
		);

		$s['sec-sessions'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'Sessions',
			'eyebrow' => 'Session by session',
			'thread'  => false, // each session carries its own thread instead
			'sessions' => true,
			'summary' => 'Session records are edited one at a time, from the Sessions screen.',
			'fields'  => array(),
		);

		/*
		 * The missed sessions used to be a six column table of their own,
		 * further down the report. They are rows inside Schedule and
		 * attendance now: a family reading about the day they remember wants
		 * the reason and who recorded it, not a column to compare down, and
		 * two places listing the same cancellations in two different shapes
		 * is one place too many.
		 */

		$s['sec-legend-and-definitions'] = array(
			'screen'  => self::SCREEN_PROGRESS,
			'label'   => 'Legend and definitions',
			'eyebrow' => 'Reference',
			'thread'  => true,
			'fields'  => array(
				'terms' => array(
					'type'    => 'rows',
					'label'   => 'Terms',
					'columns' => array(
						'term' => array( 'type' => 'text',     'label' => 'Term' ),
						'defn' => array( 'type' => 'textarea', 'label' => 'What it means' ),
					),
				),
			),
		);

		/* ---------------------------------------------------------------
		 * Resources and setup
		 * ------------------------------------------------------------- */

		$s['sec-home-practice'] = array(
			'screen'  => self::SCREEN_RESOURCES,
			'label'   => 'Suggestions for home',
			'eyebrow' => 'At home',
			'thread'  => true,
			'library' => 'bftd_resource',
			'summary' => 'Shared library. Assign the ones that apply to each student.',
			'fields'  => array(),
		);

		$s['sec-setup'] = array(
			'screen'  => self::SCREEN_SETUP,
			'label'   => 'Getting set up',
			'eyebrow' => 'Before your first session',
			'thread'  => true,
			'library' => 'bftd_resource',
			'summary' => 'Document camera, headset and KoalaGo walkthroughs.',
			'fields'  => array(),
		);

		self::$sections = apply_filters( 'bftd_sections', $s );
		return self::$sections;
	}

	public static function section( $id ) {
		$all = self::sections();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function sections_for_screen( $screen ) {
		$out = array();
		foreach ( self::sections() as $id => $cfg ) {
			if ( $cfg['screen'] === $screen ) $out[ $id ] = $cfg;
		}
		return $out;
	}

	/** The one screen a post type shows on, which is what a preview renders. */
	public static function screen_for_post_type( $post_type ) {
		foreach ( self::screens() as $screen => $cfg ) {
			if ( $cfg['post_type'] === $post_type ) return $screen;
		}
		return '';
	}

	public static function sections_for_post_type( $post_type ) {
		$screens = array();
		foreach ( self::screens() as $screen => $cfg ) {
			if ( $cfg['post_type'] === $post_type ) $screens[] = $screen;
		}
		$out = array();
		foreach ( self::sections() as $id => $cfg ) {
			if ( in_array( $cfg['screen'], $screens, true ) ) $out[ $id ] = $cfg;
		}
		return $out;
	}

	/** Sections that accept a parent conversation thread. */
	public static function thread_sections() {
		$out = array();
		foreach ( self::sections() as $id => $cfg ) {
			if ( ! empty( $cfg['thread'] ) ) $out[ $id ] = $cfg;
		}
		return $out;
	}

	public static function label( $id ) {
		$sec = self::section( $id );
		return $sec ? $sec['label'] : $id;
	}

	/** The postmeta key one field is stored under. */
	public static function meta_key( $section_id, $field_key ) {
		return '_bftd_' . str_replace( '-', '_', $section_id ) . '__' . $field_key;
	}
}
