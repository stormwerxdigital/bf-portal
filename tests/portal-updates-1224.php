<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Karl's doc of 2026-11-30 (1.224.0): notes under the table in writing the
 * alphabet, spelling and writing; the first name in the tick-list sentences,
 * with no "they"; two new behaviour sentences; "well below" off the alphabet
 * benchmark; hearing sounds with five more items, Other and a comment beside
 * each; typed notes in tables the size of the row; Below and Well below on
 * reading speed; No run-on sentences or fragments, then Grammar; and the
 * instructional plan's standing opening. Made-up values only.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');
$GLOBALS['META'] = array();
function get_post_meta($id, $k, $s = false) { return $GLOBALS['META'][$id][$k] ?? ($s ? '' : array()); }
if (!function_exists('checked')) { function checked($a, $b, $e = true) { $r = (string) $a === (string) $b ? ' checked' : ''; if ($e) echo $r; return $r; } }
if (!function_exists('get_the_title')) { function get_the_title($id) { return $GLOBALS['TITLES'][$id] ?? ''; } }
class BFTD_CPT { public static function student_id($r) { return $GLOBALS['STUDENT_OF'][$r] ?? 0; } }
require BFTD_PATH . 'includes/class-bftd-schema.php';
require BFTD_PATH . 'includes/class-bftd-fields.php';
if (!function_exists('get_userdata')) { function get_userdata($id) { return false; } }
require BFTD_PATH . 'includes/class-bftd-dashboard.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
$sec = function ($sid) { return BFTD_Schema::section($sid); };
$rv  = file_get_contents(BFTD_PATH . 'includes/class-bftd-report-view.php');

echo "Notes right under the table, then the work samples:\n";
foreach (array('dxsec-1' => 'marking', 'dxsec-5' => 'challenges', 'dxsec-6' => 'conventions') as $sid => $table) {
  $k = array_keys($sec($sid)['fields']);
  check(array($table, 'notes_picks', 'body_after', 'images', 'method') === array_slice($k, array_search($table, $k), 5), "$sid: $table, Notes, Work samples, How our method helps");
}
foreach (array('dxsec-2', 'dxsec-3', 'dxsec-4') as $sid) {
  $k = array_keys($sec($sid)['fields']);
  check(array_search('images', $k) < array_search('body_after', $k), "$sid left as it was");
}

echo "\nThe first name, and no \"they\":\n";
$b = BFTD_Schema::behaviour_group()['items'];
check('[Name] was <strong>eager</strong>. Keen to start and willing to try.' === $b['eager'], 'eager');
check('[Name] was <strong>polite and cooperative</strong>. Followed directions and worked well with the tutor.' === $b['polite'], 'polite and cooperative');
check(0 === strpos($b['hesitant'], '[Name] was <strong>hesitant</strong>. Held back because of nervousness'), 'hesitant');
check(false !== strpos($b['reluctant'], 'Resisted or showed little interest, even when able to do the task. This is common when reading or writing has felt hard for a while.'), 'reluctant, with Karl\'s new sentence');
check('[Name] <strong>openly refused</strong> or pushed back against directions. This can happen when a task feels hard or unfamiliar, or when a student is tired or having an off day.' === $b['refused'], 'openly refused, with Karl\'s new sentence');
$all = '';
foreach (BFTD_Schema::sections() as $sid => $s) if (0 === strpos($sid, 'dxsec-')) foreach ($s['fields'] as $fd) if ('statements' === ($fd['type'] ?? '')) foreach ($fd['groups'] as $g) foreach ($g['items'] as $t) $all .= $t . "\n";
check(!preg_match('/\bThe student\b/', $all), 'no tick-list sentence starts "The student" any more');
check(!preg_match('/\b(they|their|They|themselves|they&#8217;re)\b/', $all), 'and none in the assessment steps says they, their or themselves');
$bm = $sec('dxsec-1')['fields']['notes_picks']['groups']['benchmark']['items'];
check(array('below', 'achieved', 'surpassed') === array_keys($bm), 'the alphabet benchmark has no "well below" (Karl: "delete the comment highlighted in yellow")');
check(BFTD_Fields::clean_statements(array('one' => array('benchmark' => 'benchmark:well_below')), $sec('dxsec-1')['fields']['notes_picks']) === array(), 'and a "well below" saved before is dropped on the next save');

echo "\nThe family's report:\n";
$fd = $sec('dxsec-1')['fields']['notes_picks'];
$named = BFTD_Dashboard::statements_html(array_merge($fd, array('who' => 'Ada')), array('benchmark:below', 'behaviour:eager'));
check(false !== strpos($named, '<li>Ada performed <strong>below</strong> the benchmark') && false !== strpos($named, '<li>Ada was <strong>eager</strong>. Keen to start'), 'Ada\'s name in every sentence');
$anon = BFTD_Dashboard::statements_html($fd, array('behaviour:refused'));
check(false !== strpos($anon, '<li>The student <strong>openly refused</strong>'), 'without a name, "The student" with a capital');
check(0 === strpos(BFTD_Fields::with_name(BFTD_Schema::speed_group()['items']['one'], ''), '<strong>Below:</strong> The student is reading'), 'and after "Below:" too');
check('Mid the student&#8217;s' === BFTD_Fields::with_name('Mid [Name]&#8217;s', ''), 'lower case mid-sentence');
check('A &lt;b&gt; was here.' === BFTD_Fields::with_name('[Name] was here.', 'A <b>'), 'a name is escaped');

echo "\nThe tutor's screen says the name too:\n";
$GLOBALS['STUDENT_OF'][7] = 70; $GLOBALS['TITLES'][70] = 'Ada Lovelace';
$GLOBALS['META'][7] = array(BFTD_Schema::meta_key('dxsec-1', 'notes_picks') => array('behaviour:eager'));
ob_start(); BFTD_Fields::render_field(7, 'dxsec-1', 'notes_picks', $fd); $ed = ob_get_clean();
check(false !== strpos($ed, '>Ada was <strong>eager</strong>.') && false === strpos($ed, '[Name]'), 'the sentences read with the student\'s first name');

echo "\nHearing sounds in words:\n";
$h = $sec('dxsec-2')['fields'];
$e = $h['errors_seen'];
check(array('strong', 'struggles', 'unfamiliar', 'confident', 'hesitant', 'adds', 'omits', 'blends', 'letter_sound', 'other') === array_keys($e['options']), 'five new items first, the four after, Other last');
check('Confident with segmenting after 4 practice words' === $e['options']['confident'] && 'Strong sound awareness' === $e['options']['strong'], 'in Karl\'s words');
check('errors_notes' === $e['notes'] && 'multi_notes' === $h['errors_notes']['type'] && $e['options'] === $h['errors_notes']['options'], 'each has a comment, kept beside the list');
$GLOBALS['META'][8] = array(BFTD_Schema::meta_key('dxsec-2', 'errors_seen') => array('omits'), BFTD_Schema::meta_key('dxsec-2', 'errors_notes') => array('omits' => 'missed /t/ in list'));
ob_start(); BFTD_Fields::render_field(8, 'dxsec-2', 'errors_seen', $e); $he = ob_get_clean();
check(10 === substr_count($he, 'class="bftd-tick-note" name="bftd[dxsec-2][errors_notes]['), 'the editor has a comment box beside every item');
check(false !== strpos($he, 'name="bftd[dxsec-2][errors_notes][omits]" value="missed /t/ in list"'), 'with what was saved');
ob_start(); BFTD_Fields::render_field(8, 'dxsec-2', 'errors_notes', $h['errors_notes']); $hn = ob_get_clean();
check('' === $hn, 'and the comments are not drawn a second time on their own');
$saved = BFTD_Fields::sanitize_value(array('omits' => ' missed /t/ ', 'other' => 'said <b>bat</b>', 'made_up' => 'x', 'adds' => ''), $h['errors_notes']);
check(array('omits' => 'missed /t/', 'other' => 'said bat') === $saved, 'saved: only the list\'s items, trimmed, tags stripped, blanks dropped');
$field = $e; $field['said'] = array('omits' => 'missed /t/ in list');
ob_start(); BFTD_Dashboard::report_field('errors_seen', $field, array('strong', 'omits', 'other')); $hr = ob_get_clean();
check('<ul><li>Strong sound awareness</li><li>Omits a sound: <em class="ms-note">missed /t/ in list</em></li></ul>' === $hr, 'the report: each ticked item with its comment, and Other left off with nothing said');
$field['said']['other'] = 'Said bat for pat';
ob_start(); BFTD_Dashboard::report_field('errors_seen', $field, array('other')); $ho = ob_get_clean();
check('<ul><li>Other: <em class="ms-note">Said bat for pat</em></li></ul>' === $ho, 'and Other with what was said');
check(false !== strpos($rv, "if ( 'multi' === \$type && ! empty( \$field['notes'] ) ) \$field['said'] = \$values[ \$field['notes'] ] ?? array();") && false !== strpos($rv, "if ( ! empty( \$field['drawn_by'] ) ) continue;"), 'the report hands the list its comments and does not draw them twice');

echo "\nTyped notes in tables:\n";
$css = file_get_contents(BFTD_PATH . 'assets/css/bftd-report.css');
preg_match('/\.bf-report \.conv-t\{font-size:([\d.]+)px/', $css, $t); preg_match('/\.bf-report \.conv-n\{font-size:([\d.]+)px[^}]*font-style:italic/', $css, $n);
check(!empty($t[1]) && !empty($n[1]) && $t[1] === $n[1], 'italic, the same size as the row they are under, got ' . ($n[1] ?? '?') . ' and ' . ($t[1] ?? '?'));

echo "\nReading speed, passage and Kindergarten word list:\n";
$sp = BFTD_Schema::speed_group()['items'];
check('<strong>Below:</strong> [Name] is reading one grade below the enrolled grade level.' === $sp['one'], 'Below');
check('<strong>Well below:</strong> [Name] is reading two or more grades below the enrolled grade level.' === $sp['two'], 'Well below');
$f4 = $sec('dxsec-4')['fields'];
check($sp === $f4['notes_passage']['groups']['speed']['items'] && $sp === $f4['notes_kinder']['groups']['speed']['items'], 'on both the passage and the Kindergarten word list');

echo "\nWriting:\n";
$rows = $sec('dxsec-6')['fields']['conventions']['rows'];
$rk = array_keys($rows);
check('No run-on sentences or fragments' === $rows['complete'] && 'Grammar (subject-verb agreement, sentence structure)' === $rows['grammar'] && array_search('grammar', $rk) === array_search('complete', $rk) + 1, 'No run-on sentences or fragments, then Grammar');

echo "\nThe instructional plan:\n";
$p = $sec('sec-instructional-plan');
check(array('intro') === $p['lead_fields'] && 'intro' === array_keys($p['fields'])[0] && 3 === $p['fields']['intro']['edit_rank'], 'a standing opening, changed only under Settings, Report wording');
check(0 === strpos(BFTD_Schema::plan_intro(), '<p>The diagnostic showed [Name]&#8217;s strengths and the areas that need more support.') && false !== strpos(BFTD_Schema::plan_intro(), 'Along the way, you&#8217;ll get regular updates.</p>'), 'in Karl\'s words');
check(strpos($rv, "BFTD_Dashboard::report_field( \$lk, \$section['fields'][ \$lk ], \$values[ \$lk ] );") < strpos($rv, 'if ( $planned ) echo self::plan_list( $values, $planned );'), 'drawn before the list');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
