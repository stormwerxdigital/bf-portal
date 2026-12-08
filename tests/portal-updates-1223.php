<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Karl's doc of 2026-11-28 (1.223.0): tick lists of sentences in each step's
 * notes and in the instructional plan, shown to the family only when ticked;
 * the spelling card without "Goal 25 words correct"; new wording with Karl's
 * bold; Omitted letter(s); the norm for the grade read; "word list" on the
 * enrolled grade's minimum; the spelling challenges. Made-up values only.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');
$GLOBALS['META'] = array();
function get_post_meta($id, $k, $s = false) { return $GLOBALS['META'][$id][$k] ?? ($s ? '' : array()); }
if (!function_exists('checked')) { function checked($a, $b, $e = true) { $r = (string) $a === (string) $b ? ' checked' : ''; if ($e) echo $r; return $r; } }
require BFTD_PATH . 'includes/class-bftd-schema.php';
require BFTD_PATH . 'includes/class-bftd-fields.php';
if (!function_exists('get_userdata')) { function get_userdata($id) { return false; } }
require BFTD_PATH . 'includes/class-bftd-dashboard.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
$f = function ($sid, $key) { return BFTD_Schema::section($sid)['fields'][$key] ?? null; };

echo "Tick lists in the notes:\n";
$expect = array(
  array('dxsec-1', 'notes_picks', array('benchmark', 'behaviour')),
  array('dxsec-2', 'notes_picks', array('behaviour')),
  array('dxsec-3', 'notes_picks', array('level', 'behaviour')),
  array('dxsec-4', 'notes_passage', array('behaviour', 'sounded', 'speed')),
  array('dxsec-4', 'notes_kinder', array('behaviour', 'speed')),
  array('dxsec-5', 'notes_picks', array('behaviour')),
  array('dxsec-6', 'notes_picks', array('behaviour', 'idea', 'support')),
  array('sec-instructional-plan', 'gaps', array('gaps')),
);
foreach ($expect as list($sid, $key, $groups)) {
  $fd = $f($sid, $key);
  check($fd && 'statements' === $fd['type'] && $groups === array_keys($fd['groups']), "$sid.$key: " . implode(', ', $groups));
}
foreach (array('dxsec-1', 'dxsec-3', 'dxsec-5', 'dxsec-6') as $sid) {
  $k = array_keys(BFTD_Schema::section($sid)['fields']);
  check(array_search('notes_picks', $k) === array_search('body_after', $k) - 1, "$sid: the tick list sits just above the typed notes");
}
check('passage' === $f('dxsec-4', 'notes_passage')['form'] && 'kinder' === $f('dxsec-4', 'notes_kinder')['form'], 'timed reading has one list for each assessment, shown with the one done');
$one = function ($sid, $key, $gid) use ($f) { return !empty($f($sid, $key)['groups'][$gid]['one']); };
check($one('dxsec-1', 'notes_picks', 'benchmark') && $one('dxsec-3', 'notes_picks', 'level') && $one('dxsec-4', 'notes_passage', 'speed') && $one('dxsec-6', 'notes_picks', 'idea'), 'the choose-one groups are choose one');
check(!$one('dxsec-4', 'notes_passage', 'behaviour') && !$one('dxsec-4', 'notes_passage', 'sounded') && !$one('dxsec-6', 'notes_picks', 'support'), 'the rest are check all that apply');
$b = BFTD_Schema::behaviour_group()['items'];
check('[Name] was <strong>eager</strong>. Keen to start and willing to try.' === $b['eager'], 'eager, with the stray "polite and cooperative" taken off the end (and the first name, 1.224.0)');
check(false !== strpos($b['polite'], '<strong>polite and cooperative</strong>') && false !== strpos($b['refused'], '<strong>openly refused</strong>'), 'Karl\'s bold kept');
check(false !== strpos($f('dxsec-1', 'notes_picks')['groups']['benchmark']['items']['surpassed'], '[Name] <strong>surpassed</strong> the benchmark'), 'the alphabet benchmark sentences too');

echo "\nSaving:\n";
$fd = $f('dxsec-6', 'notes_picks');
$saved = BFTD_Fields::sanitize_value(array('on' => '1', 'picked' => array('support:no_help', 'behaviour:eager', 'made:up', 'idea:own'), 'one' => array('idea' => 'idea:prompted')), $fd);
check(array('behaviour:eager', 'idea:prompted', 'support:no_help') === $saved, 'only what the list offers, in its order, got ' . implode(', ', $saved));
check(array() === BFTD_Fields::sanitize_value(array('on' => '1', 'one' => array('idea' => '')), $fd), 'clearing everything saves nothing');
$two = BFTD_Fields::clean_statements(array('picked' => array('idea:own', 'idea:unable')), $fd);
check(array('idea:own') === $two, 'and never two from a choose-one group');

echo "\nThe tutor's screen:\n";
$GLOBALS['META'][3] = array(BFTD_Schema::meta_key('dxsec-6', 'notes_picks') => array('behaviour:polite', 'idea:own'));
ob_start(); BFTD_Fields::render_field(3, 'dxsec-6', 'notes_picks', $fd); $ed = ob_get_clean();
check(false !== strpos($ed, '<strong>Behaviour</strong> <span class="description">(check all that apply)</span>') && false !== strpos($ed, '<strong>Coming up with an idea</strong> <span class="description">(choose one)</span>'), 'each group says whether to choose one or check all');
check(1 === preg_match('/type="checkbox"[^>]*name="bftd\[dxsec-6\]\[notes_picks\]\[picked\]\[\]" value="behaviour:polite" checked/', $ed), 'behaviour is tick boxes, the saved one ticked');
check(1 === preg_match('/type="radio"[^>]*name="bftd\[dxsec-6\]\[notes_picks\]\[one\]\[idea\]" value="idea:own" checked/', $ed) && 1 === preg_match('/name="bftd\[dxsec-6\]\[notes_picks\]\[one\]\[idea\]" value=""/', $ed), 'a choose-one group is radios, with Not chosen to clear it');
check(false !== strpos($ed, 'name="bftd[dxsec-6][notes_picks][on]"'), 'and the list always posts');

echo "\nThe family's report:\n";
$html = BFTD_Dashboard::statements_html($fd, array('behaviour:polite', 'idea:own'));
check(false !== strpos($html, '<li>The student was <strong>polite and cooperative</strong>.') && false !== strpos($html, '<li>The student came up with an idea independently, without help.</li>'), 'what was ticked');
check(false === strpos($html, 'eager') && false === strpos($html, 'Behaviour') && false === strpos($html, 'sentence starters'), 'and nothing else: no unticked sentence, no group title');
check('' === BFTD_Dashboard::statements_html($fd, array()), 'nothing at all when nothing is ticked');
$plan = $f('sec-instructional-plan', 'gaps');
$ph = BFTD_Dashboard::statements_html(array_merge($plan, array('who' => 'Ada')), array('gaps:sounds', 'gaps:fluency'));
check(0 === strpos($ph, '<p><strong>The gaps identified in Ada&#8217;s assessment are specific and connected') && false !== strpos($ph, 'As Ada sees progress') && 2 === substr_count($ph, '<li>'), 'the plan\'s sentences come with the gaps ticked, with the student\'s first name');
check('' === BFTD_Dashboard::statements_html($plan, array()), 'and are left off when no gap is ticked');
check(false !== strpos(BFTD_Dashboard::statements_html($plan, array('gaps:words')), 'identified in the student&#8217;s assessment'), 'without a name it says the student');
$rv = file_get_contents(BFTD_PATH . 'includes/class-bftd-report-view.php');
check(false !== strpos($rv, "\$field['who'] = '' !== \$nm ? self::first_name( \$nm ) : '';"), 'the report fills in the first name');

echo "\nThe spelling card:\n";
check(!empty(BFTD_Schema::section('dxsec-5')['hide_goal']) && false !== strpos($rv, "&& empty( \$section['hide_goal'] ) ) {"), 'says no "Goal 25 words correct"');

echo "\nWording, with Karl's bold:\n";
$a = BFTD_Schema::alphabet_intro();
foreach (array('<strong>Goal of the one minute timing</strong>', '<strong>Correctly formed</strong>', '<strong>top to bottom, left to right</strong>', '<li><strong>Stick letters</strong>', '<li><strong>Rainbow letters</strong>', '<li><strong>Slide letters</strong>', '<strong>Why top to bottom?</strong>', '<strong>Why left to right?</strong>', '<strong>Why consistency matters most.</strong>', 'The motor plan does the remembering.', '<strong>During the assessment students work unassisted</strong>') as $w) {
  check(false !== strpos($a, $w), 'Writing the alphabet: ' . strip_tags($w));
}
$m = BFTD_Schema::alphabet_method();
check(false !== strpos($m, '<strong>motor memory</strong>') && false !== strpos($m, '<strong>One to five minutes of each session</strong>') && false !== strpos($m, '<strong>Alphabet handwriting practice is the only tutoring activity that uses letter names.</strong>'), 'and How our method helps');
check(false !== strpos(BFTD_Schema::segmenting_intro(), '<strong>phoneme segmentation is one of the strongest predictors of early reading and spelling success.</strong>'), 'Hearing sounds in words');
$r = BFTD_Schema::wordreading_intro();
check(false !== strpos($r, '<strong>One grade level below</strong>') && false !== strpos($r, '<strong><em>below grade level</em></strong>') && false !== strpos($r, '<strong><em>well below grade level</em></strong>'), 'Reading grade level, bold and bold italic');
$w = BFTD_Schema::writing_intro();
check(false !== strpos($w, 'This is the only time we ask a student to write without helping them correct their work. <strong>Immediate feedback is central to how we teach</strong>') && false !== strpos($w, '<p><strong>Our goal is always to build confidence, not pressure.</strong></p>'), 'Writing');

echo "\nTables:\n";
$rows = BFTD_Schema::section('dxsec-1')['fields']['marking']['groups']['correct']['rows'];
check('Omitted letter(s)' === end($rows), 'Omitted letter(s) counts as correct');
$t = BFTD_Schema::score_table_html('dxsec-4', array('form' => 'passage', 'words' => '55', 'errors' => '3', 'score' => '52', 'grade_read' => 'grade-2', 'norm' => 'grade-6'), 'passage_results');
check(false !== strpos($t, '52 WCPM, Grade 2 (Norm 100 WCPM)'), 'the WCPM says the norm for the grade read');
$tk = BFTD_Schema::score_table_html('dxsec-4', array('form' => 'passage', 'words' => '20', 'errors' => '0', 'score' => '20', 'grade_read' => 'k', 'norm' => 'grade-1'), 'passage_results');
check(false !== strpos($tk, '20 WCPM, Kindergarten<') && false === strpos($tk, 'Norm'), 'and nothing where the grade has no published norm');
$kt = BFTD_Schema::score_table_html('dxsec-4', array('form' => 'kinder', 'kinder_score' => '13', 'min_grade' => 'grade-3'), 'kinder_results');
check(false !== strpos($kt, '70 WPM, Grade 3 word list'), 'the enrolled grade\'s minimum says word list');
$live = BFTD_Schema::live_tokens('dxsec-4');
check(' (Norm 100 WCPM)' === ($live['select']['grade_read']['grade-2']['{grade_read_norm}'] ?? ''), 'and the tutor\'s screen updates it as soon as the grade is picked');
$ch = BFTD_Schema::section('dxsec-5')['fields']['challenges'];
check(array('reversals', 'omits', 'inserts', 'multi', 'order', 'in_order', 'conventions', 'rules', 'affixes', 'matches_sounds') === array_keys($ch['rows']), 'spelling challenges: inserts after omits, five more at the bottom');
check(0 === strpos($ch['rows']['reversals'], 'Reversals: the final letter is mirrored or flipped.'), 'reversals spelled out');
check('Specify reversal(s)' === $ch['placeholders']['reversals'], 'with the instruction in its note box');
$GLOBALS['META'][5] = array();
ob_start(); BFTD_Fields::render_field(5, 'dxsec-5', 'challenges', $ch); $ce = ob_get_clean();
check(1 === substr_count($ce, 'placeholder="Specify reversal(s)"'), 'on the tutor\'s screen');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
