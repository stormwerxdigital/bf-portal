<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Karl's "PORTAL UPDATES" document, 1.231.0: the instructional plan's opening
 * with the student's name, the reworded and added lines, and the spelling
 * challenge that was replaced by its opposite. Made-up values only.
 */
$GLOBALS['META'] = array(); $GLOBALS['TITLES'] = array(70 => 'Ada Lovelace'); $GLOBALS['STUDENT_OF'] = array();
function get_post_status($id) { return 'draft'; }
function get_post_meta($id, $k, $s = false) { return $GLOBALS['META'][$id][$k] ?? ''; }
function get_the_title($id) { return $GLOBALS['TITLES'][$id] ?? ''; }
require __DIR__ . '/wp-stubs.php';
if (!function_exists('wpautop')) { function wpautop($s) { return false === strpos((string) $s, '<p') ? '<p>' . $s . '</p>' : $s; } }
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');
class BFTD_Settings { public static $text = array(); public static function standing_text($k = null) { return self::$text[$k] ?? ''; } }
class BFTD_CPT { public static function student_id($id) { return $GLOBALS['STUDENT_OF'][$id] ?? 0; } public static function staff_ids($id) { return array(); } }
require_once BFTD_PATH . 'includes/class-bftd-fields.php';
require_once BFTD_PATH . 'includes/class-bftd-schema.php';
require_once BFTD_PATH . 'includes/class-bftd-dashboard.php';
require_once BFTD_PATH . 'includes/class-bftd-report-view.php';
$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

echo "The instructional plan's opening:\n";
$S = 'sec-instructional-plan'; $k = BFTD_Schema::meta_key($S, 'intro');
$f = BFTD_Schema::section($S)['fields']['intro'];
$body = new ReflectionMethod('BFTD_Report_View', 'body_html'); $body->setAccessible(true);
$draw = function ($id) use ($body, $S) { return $body->invoke(null, $id, $S, BFTD_Schema::section($S)); };
$GLOBALS['STUDENT_OF'][7] = 70;
$h = $draw(7);
check(false !== strpos($h, 'The diagnostic showed Ada&#8217;s strengths and the areas that need more support. This plan turns') && false === strpos($h, '[Name]'), 'is on a report that never saved one, with the first name');
check(false !== strpos($draw(8), 'The diagnostic showed the student&#8217;s strengths'), 'and says the student where there is none');

// As the editor sends it back: no paragraph tags, characters for entities.
$copy = function ($html) { return html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'); };
$before = str_replace('[Name]&#8217;s strengths and the areas that need more support.', 'where your child is strong and where they need support.', BFTD_Schema::plan_intro());
check(0 === strpos($before, '<p>The diagnostic showed where your child is strong and where they need support. This plan turns'), 'the earlier wording is known');
$GLOBALS['META'][7][$k] = $copy($before);
check(false !== strpos($draw(7), 'showed Ada&#8217;s strengths'), 'a report holding only a copy of the earlier wording reads the new one');
$GLOBALS['META'][7][$k] = $copy(BFTD_Schema::plan_intro());
BFTD_Settings::$text["$S.intro"] = '<p>Our own words for [Name].</p>';
check('<p>Our own words for [Name].</p>' === BFTD_Fields::get(7, $S, 'intro', $f), 'a copy of the shipped wording follows the practice\'s own (1.232.0)');
$GLOBALS['META'][7][$k] = 'Our own words for [Name].';
check('<p>Our own words for [Name].</p>' === BFTD_Fields::get(7, $S, 'intro', $f) && false !== strpos($draw(7), 'Our own words for Ada.'), 'the practice\'s own wording is followed, name and all');
BFTD_Settings::$text = array();
$GLOBALS['META'][7][$k] = '<p>Written for this child alone.</p>';
check(false !== strpos($draw(7), 'Written for this child alone.'), 'a report reworded on purpose keeps its words');
$GLOBALS['META'][7][$k] = str_replace('This plan', '<strong>This plan</strong>', $before);
check(false !== strpos($draw(7), '<strong>This plan</strong>'), 'and so does one with only bold added');

echo "\nThe plan's list:\n";
$l = implode("\n", BFTD_Schema::master_lines($S, 'lines'));
check(false !== strpos($l, 'Word fluency drills to build quick recognition of spellings and smoother reading, best done at home.'), 'word fluency drills');
check(false !== strpos($l, 'Regular progress updates, including new and completed activities, posted to the Tutoring Portal,') && false === strpos($l, 'Google document'), 'progress updates are on the portal, not in a Google document');

echo "\nThe spelling challenges:\n";
$c = BFTD_Schema::section('dxsec-5')['fields']['challenges'];
check(false !== strpos($c['rows']['reversed'], 'Reverses letters within a spelling') && !isset($c['rows']['in_order']), 'reversed letters has a key of its own');
$old = array('in_order' => array('value' => 'yes', 'note' => ''));
$edit = function ($id) use ($c) { ob_start(); BFTD_Fields::render_field($id, 'dxsec-5', 'challenges', $c); return ob_get_clean(); };
$GLOBALS['META'][9][BFTD_Schema::meta_key('dxsec-5', 'challenges')] = $old;
check(false !== strpos($edit(9), 'consistently wrote sounds in the correct order') && false === strpos($edit(10), 'consistently wrote sounds in the correct order'), 'the replaced row is on the screen only where it was answered');
ob_start(); BFTD_Dashboard::report_field('challenges', $c, $old); $r = ob_get_clean();
check(false !== strpos($r, 'consistently wrote sounds in the correct order') && false === strpos($r, 'Reverses letters'), 'and that report still says what it said, not the opposite');
check($old === BFTD_Fields::sanitize_value($old, $c + array('stored' => $old)), 'a save keeps it there');
check(array() === BFTD_Fields::sanitize_value($old, $c + array('stored' => array())), 'and refuses it anywhere else');

echo "\nStrengths and areas for growth:\n";
$G = 'sec-strengths-areas-for-growth';
$by = function ($key) use ($G) { $o = array(); foreach (BFTD_Picks::catalog($G, $key) as $h) $o[$h['heading']] = $h['items']; return $o; };
$st = $by('strengths_picks'); $gr = $by('growth_picks');
$txt = function ($items) { return array_column($items, 'text'); };
check(in_array('Sustained attention and focus', $txt($st['Personal']), true), 'a strength: sustained attention and focus');
check(8 === count($gr['Phonemic Awareness']) && in_array('Separates words into sounds accurately, but not yet quickly or effortlessly', $txt($gr['Phonemic Awareness']), true), 'two more under Phonemic Awareness');
$rf = array_slice($gr['Reading Fluency'], 0, 4);
check('Reading rate (words per minute) below enrolled grade level' === $rf[2]['text'] && false !== strpos($rf[2]['guide'], 'Kindergarten') && 1 === count(array_unique(array_column($rf, 'group'))) && $rf[0]['group'], 'two for the Kindergarten word list, said to the tutor only, one choice of the four');
foreach (array('Spelling common vowel sounds (e.g., bat, bet, bit, bot, but)', '2-3 letter basic spellings (th, ch, sh, wh, ck, tch)', '2-4 letter advanced spellings (e.g., ee, igh, eigh)') as $t) check(in_array($t, $txt($gr['Spelling']), true), $t);
check(in_array('Use of punctuation other than periods. Example: comma, semi-colon, colon, possessive', $txt($gr['Writing']), true), 'punctuation other than periods');

check(false === strpos(file_get_contents(BFTD_PATH . 'includes/class-bftd-report-view.php'), 'and the conclusion'), 'the report does not promise a conclusion it no longer has (1.233.2)');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
