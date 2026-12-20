<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Standing wording stays joined to the practice's copy (1.232.0). The editor
 * hands every paragraph back slightly rewritten, so a senior manager's save
 * used to store a copy on the report, and later wording never reached it. A
 * stored copy is not work somebody did either: it does not show a section
 * nobody filled in (Karl, 1.233.0). Made-up values only.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');
$GLOBALS['META'] = array(); $GLOBALS['RANK'] = 3; $GLOBALS['LOG'] = array();
function get_post_meta($id, $k, $s = false) { return $GLOBALS['META'][$id][$k] ?? ''; }
function update_post_meta($id, $k, $v) { $GLOBALS['META'][$id][$k] = $v; return true; }
function delete_post_meta($id, $k) { unset($GLOBALS['META'][$id][$k]); return true; }
function get_current_user_id() { return 7; }
if (!function_exists('wp_unslash')) { function wp_unslash($v) { return $v; } }
class BFTD_Items { const PRIORITY = 'priority'; const REVIEW = 'review'; }
class BFTD_Roles { public static function rank($u) { return $GLOBALS['RANK']; } public static function tiers() { return array(); } }
class BFTD_Settings { public static $text = array(); public static function standing_text($k = null) { return self::$text[$k] ?? ''; } }
class BFTD_Audit {
  public static function diff($a, $b, $l = array()) { $o = array(); foreach ($b as $k => $v) if (serialize($a[$k] ?? '') !== serialize($v)) $o[$k] = array($a[$k] ?? '', $v); return $o; }
  public static function log($w, $d = array()) { $GLOBALS['LOG'][] = $d; }
}
require_once BFTD_PATH . 'includes/class-bftd-fields.php';
require_once BFTD_PATH . 'includes/class-bftd-schema.php';
$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

/* What the visual editor sends for a paragraph it was only shown. */
function editor($html) {
  $html = preg_replace('#<p>(.*?)</p>#s', "$1\n\n", $html);
  $html = str_replace(array('<li>', '<ul>', '</li>'), array("\n \t<li>", "<ul>", "</li>\n"), $html);
  $html = str_replace(array('&#8217;', '&#8220;', '&#8221;', '&#8216;'), array('’', '“', '”', '‘'), $html);
  return trim(str_replace('rel="noopener" target="_blank"', 'target="_blank" rel="noopener"', $html));
}
$std = array();
foreach (BFTD_Schema::sections() as $sid => $s) foreach ($s['fields'] as $k => $f) if (isset($f['shipped'])) $std["$sid.$k"] = array($sid, $k, $f);
$put = function ($id, $x, $v) { $GLOBALS['META'][$id][BFTD_Schema::meta_key($x[0], $x[1])] = $v; };
$get = function ($id, $x) { return BFTD_Fields::get($id, $x[0], $x[1], $x[2]); };

check(17 === count($std), 'seventeen standing paragraphs, got ' . count($std));
$bad = $kept = $own = array(); $same = 0;
foreach ($std as $n => $x) {
  $copy = editor($x[2]['shipped']);
  if ($copy === $x[2]['shipped']) $same++;
  $put(1, $x, $copy);
  if ($get(1, $x) !== $x[2]['shipped']) $bad[] = $n;
  BFTD_Settings::$text[$n] = '<p>The practice wrote this.</p>';
  if ('<p>The practice wrote this.</p>' !== $get(1, $x)) $own[] = $n;
  BFTD_Settings::$text = array();
  $words = preg_replace('/\b(the|is)\b/', '<strong>$1</strong>', $copy, 1);
  $put(2, $x, $words);
  if ($words === $copy || $get(2, $x) !== $words) $kept[] = $n;
}
check(0 === $same, 'and the editor hands back every one changed');
check(!$bad, 'a copy of each reads as the standard wording ' . implode(', ', $bad));
check(!$own, 'and follows the practice\'s wording once that is set ' . implode(', ', $own));
check(!$kept, 'while one with only a word made bold is kept as it is ' . implode(', ', $kept));
$x = $std['sec-instructional-plan.intro'];
$put(1, $x, editor(str_replace('[Name]&#8217;s strengths and the areas that need more support.', 'where your child is strong and where they need support.', $x[2]['shipped'])));
check($get(1, $x) === $x[2]['shipped'], 'a copy of wording the plugin shipped before follows too');

echo "\nWhich sections a family sees:\n";
$GLOBALS['META'] = array();
$r = $std['sec-recommended-approach.body'];
check(BFTD_Fields::section_has_content(3, $r[0]), 'the recommended approach is on every diagnostic, whoever saved it (Karl, 1.233.0)');
check(array('sec-assessment-overview', 'sec-recommended-approach') === array_keys(array_filter(BFTD_Schema::sections(), function ($s) { return !empty($s['always']); })), 'with the overview, and no other section');
$w = $std['dxsec-6.body'];
check(!BFTD_Fields::section_has_content(3, $w[0]), 'an assessment with only its standing wording waits, as before');
$put(3, $w, editor($w[2]['shipped']));
check(!BFTD_Fields::section_has_content(3, $w[0]), 'and so it does on a report holding a copy of it');
$put(3, $w, 'Written for this child.');
check(BFTD_Fields::section_has_content(3, $w[0]), 'wording written for this child shows it');
$put(3, $w, '');
$put(3, array('dxsec-6', 'body_after'), '<p>Seen today.</p>');
check(BFTD_Fields::section_has_content(3, $w[0]), 'and so do notes');

require_once BFTD_PATH . 'includes/class-bftd-sample.php';
$demo = BFTD_Sample::get('diagnostic');
BFTD_Fields::use_fixture($demo['fields']);
foreach (BFTD_Schema::sections() as $sid => $s) if (!empty($s['always'])) check(BFTD_Fields::is_visible(0, $sid) && BFTD_Fields::section_has_content(0, $sid), "the demo report has the $s[label] too (1.233.1)");
BFTD_Fields::clear_fixture();

echo "\nA senior manager's save:\n";
$types = array(); foreach (array('bftd_assessment', 'assessment') as $t) if (BFTD_Schema::sections_for_post_type($t)) $types[] = $t;
$save = function ($id, $x, $v) use ($types) { $GLOBALS['LOG'] = array(); $_POST = array('bftd' => array($x[0] => array($x[1] => $v))); BFTD_Fields::save_post($id, $types[0]); };
$save(4, $r, editor($r[2]['shipped']));
$raw = $GLOBALS['META'][4][BFTD_Schema::meta_key($r[0], $r[1])] ?? null;
check('' === $raw && $get(4, $r) === $r[2]['shipped'], 'keeps no copy of wording left alone');
$save(5, $w, editor($w[2]['shipped']));
check(!BFTD_Fields::section_has_content(5, $w[0]), 'and does not show a section nobody filled in');
$put(5, $w, '<!-- standard wording -->');
check($get(5, $w) === $w[2]['shipped'] && !BFTD_Fields::section_has_content(5, $w[0]), 'nor does what 1.232.0 stored in its place');
check(array() === $GLOBALS['LOG'], 'with no edit in the history that nobody made');
BFTD_Settings::$text['sec-recommended-approach.body'] = '<p>First.</p>';
$save(4, $r, 'First.');
BFTD_Settings::$text['sec-recommended-approach.body'] = '<p>Second.</p>';
check('<p>Second.</p>' === $get(4, $r), 'so wording changed twice under Settings still reaches it');
BFTD_Settings::$text = array();
$save(4, $r, 'Written for this child.');
check('Written for this child.' === $get(4, $r) && 1 === count($GLOBALS['LOG']), 'a reword is kept, and is in the history');
$save(4, $r, editor($r[2]['shipped']));
check($get(4, $r) === $r[2]['shipped'] && 1 === count($GLOBALS['LOG']), 'and the standard wording put back joins it again');

echo "\nWhen shipped wording changes:\n";
/* The wording of 1.232.0. Change a paragraph and this fails: add the hash here
   to BFTD_Schema::shipped_before(), then put the new hash in its place. */
$now = json_decode('{"sec-assessment-overview.overview":"7f3e02798f59e70c4387907a3f75cc78","dxsec-1.body":"9c76838ea0aca705abfdef52a764f6b2","dxsec-1.method":"a95f06f981d9d5e55f2afadb69bba87d","dxsec-2.body":"7a62c927ca256c504a5b8d01b82bdbc6","dxsec-2.method":"4179c3b37fc93de5d4d36f14ad1772b5","dxsec-3.body":"ac750f9d4203253171c764a2252caef8","dxsec-3.method":"843c247e9f13c9e3e2b6dbfbffc856a6","dxsec-4.passage_intro":"32d7cfa71991187813ce2455b9204c07","dxsec-4.kinder_intro":"85c11f89f69f792c8ef727043605b33b","dxsec-4.passage_method":"1130ab57ccc391f6533d71b5e87a8606","dxsec-4.kinder_method":"a67a3c91e237633963a834dba6637339","dxsec-5.body":"f9b3d70ce40e3b84d0d11b70e97c49e9","dxsec-5.method":"44ad0146291dc46ac30bd3060e59b9b4","dxsec-6.body":"b4711164a1b7239c7f125fec6659ec1c","dxsec-6.method":"c9a1288375c024a08faa510a6742ac1a","sec-recommended-approach.body":"8c7e68c0ff72fae80fd371706152b870","sec-instructional-plan.intro":"d5cc212a16b1f97426e290976ebd43f1"}', true);
$moved = array();
foreach ($std as $n => $x) {
  if (md5(BFTD_Fields::flat_wording($x[2]['shipped'])) !== ($now[$n] ?? '')) $moved[] = $n;
  if (in_array($now[$n] ?? '', BFTD_Schema::shipped_before($n), true)) $moved[] = "$n (in both)";
}
check(!$moved, 'the wording it replaced is recorded ' . implode(', ', $moved));

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
