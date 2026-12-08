<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The sample reports (Karl, 1.167; 1.224.3).
 *
 * The samples are shown to staff, to families and in ads. The diagnostic is
 * a real assessment with the student's name changed to Demo Student (Karl,
 * 1.224.3); the progress report is made up around three assessments, also as Demo Student. Neither
 * carries a real student's name. And the samples are found where reports
 * are, at the top of the two report lists.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');

class BFTD_Items { const PRIORITY = 'priority'; const REVIEW = 'review'; }
class BFTD_Fields {
  public static function has_value($v) { return '' !== trim((string) $v); }
  public static function get($p, $s, $k, $f = array()) { return ''; }
}
function add_query_arg($k, $v, $u) { return $u . '?' . $k . '=' . $v; }
class BFTD_CPT { const ASSESSMENT = 'bftd_assessment'; const PROGRESS = 'bftd_progress'; }
require BFTD_PATH . 'includes/class-bftd-schema.php';
require BFTD_PATH . 'includes/class-bftd-sample.php';
require BFTD_PATH . 'includes/class-bftd-preview.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

$dx = BFTD_Sample::get('diagnostic');
$pr = BFTD_Sample::get('progress');

/* ---- names ---- */
check('Demo Student' === $dx['student'] && 'Laurel Sanders' === $dx['assessed_by'], 'the diagnostic is Demo Student, assessed by Laurel Sanders');
check('Demo Student' === $pr['student'], 'the progress report is Demo Student too (Karl, 1.224.4: "Yes, match them")');
check(0 === strpos($pr['eyebrow'], 'Demo Student · Grade 3 · started ' . BFTD_Time::day(BFTD_Sample::ago(BFTD_Sample::START_AGO))), 'and the progress report says so in its heading line, with a start date that moves with today');

$src = file_get_contents(BFTD_PATH . 'includes/class-bftd-sample.php')
     . file_get_contents(BFTD_PATH . 'includes/class-bftd-pay.php');
foreach (array('Kaine', 'Jot', 'Miller', 'Singh', 'Chewelah', 'Easton', 'Baker') as $old) {
  check(0 === preg_match('/\b' . $old . '\b/', $src), "no trace of \"$old\" in the samples or the time card's worked example");
}

/* ---- the real assessment's figures (1.224.3) ---- */
$f = $dx['fields'];
check('6' === $f['student']['grade'] && BFTD_Time::add_days(BFTD_Time::today(), -12) === $f['sec-assessment-overview']['assessed_on'] && 'initial' === $f['sec-assessment-overview']['kind'], 'Grade 6, an initial assessment twelve days ago, so the demo never looks months old');

/* ---- nothing that identifies the real student (Karl: "Strip identifiers") ---- */
$dxsrc = file_get_contents(BFTD_PATH . 'includes/class-bftd-sample.php');
foreach (array('HCOS', '2015-10-21', 'Wheely', 'wheelie', 'AKTVY', 'COMPATISHON', 'Driveway', '2026-11-26') as $gone) {
  check(false === stripos($dxsrc, $gone), "no \"$gone\" from the real assessment");
}
check('Cedar Hollow Elementary' === $f['student']['school'] && '2015-04-17' === $f['student']['birth_date'], 'a made-up school and birth date');
check(false === strpos($dxsrc, 'Key word, Action, Thing') && false !== strpos($dxsrc, "'KAT Practice (Knowledge Acquisition and Transformation)' =>"), 'KAT is the practice\'s own activity, Knowledge Acquisition and Transformation (Karl, 1.224.5)');
check('25' === $f['dxsec-1']['score'] && '35' === $f['dxsec-2']['score'] && 'grade-1' === $f['dxsec-3']['score'], '25 letters, 35 of 36 sounds, reading independently at Grade 1');
check(76 === (int) $f['dxsec-4']['words'] - (int) $f['dxsec-4']['errors'] && 'grade-2' === $f['dxsec-4']['grade_read'], '76 correct words a minute on a Grade 2 passage');
check('10' === $f['dxsec-5']['score'] && '81' === $f['dxsec-5']['spellings'] && 'grade-2' === $f['dxsec-5']['word_list'], '10 of 25 words, 81 of 99 spellings, on the Grade 2 list');
check(in_array('behaviour:polite', $f['dxsec-6']['notes_picks'], true) && false !== strpos($f['dxsec-6']['body_after'], 'Demo used the sentence-starter'), 'the ticks and the tutor\'s notes, with the name changed');
$rvs = file_get_contents(BFTD_PATH . 'includes/class-bftd-report-view.php');
check(false !== strpos($rvs, "if ( '' === \$nm && ! empty( self::\$extra['student'] ) ) \$nm = trim( (string) self::\$extra['student'] );"), 'its tick-list sentences say Demo, the sample\'s own first name');
check(false !== strpos($rvs, "if ( ! \$report && ! empty( self::\$extra['assessed_by'] ) ) return (string) self::\$extra['assessed_by'];"), 'and its heading line says who assessed');

/* ---- found where reports are ---- */
$row = BFTD_Preview::sample_row_html('diagnostic');
check(false !== strpos($row, '<strong>Demo Student, reading diagnostic</strong>'), 'the diagnostics list gets a row named the way a report is named');
check(false !== strpos($row, 'Demo student') && false !== strpos($row, 'A real assessment with the student&#039;s name changed'), 'marked as the demo, a real assessment with the name changed');
check(false !== strpos(BFTD_Preview::sample_row_html('progress'), 'Not a real student'), 'and the progress demo still says it is made up');
check(false !== strpos($row, 'bftd_preview=sample-diagnostic'), 'opening the sample');
check(false !== strpos($row, 'getElementById( "the-list" )') && false !== strpos($row, 'insertBefore'), 'at the top of the list');
/* 1.167 spanned 99 columns. List tables have fixed widths, so that made 99
   columns and squeezed every real report to a sliver: they looked gone. */
check(false === strpos($row, 'colspan="99"') && 0 === preg_match('/colspan="\d+"/', $row), 'the row does not guess how many columns the table has');
check(false !== strpos($row, 'r.firstElementChild.colSpan = Math.max( 1, n );') && false !== strpos($row, 'classList.contains( "hidden" )'),
  'it spans exactly the columns on show, counted from the table head');
check(false !== strpos(BFTD_Preview::sample_row_html('progress'), '<strong>Demo Student, progress report</strong>'), 'and the progress list gets his progress report');
check('' === BFTD_Preview::sample_row_html('nothing'), 'and nothing for a sample that does not exist');

$pv = file_get_contents(BFTD_PATH . 'includes/class-bftd-preview.php');
check(false !== strpos($pv, "add_action( 'admin_footer-edit.php', array( __CLASS__, 'sample_row' ) );"), 'the row is added on the list screens');
check(1 === preg_match("#function sample_row\(\).*?BFTD_CPT::ASSESSMENT => 'diagnostic', BFTD_CPT::PROGRESS => 'progress'.*?'trash' === \\\$_GET\['post_status'\]#s", $pv),
  'only on the two report lists, and not on their trash');

/* ---- anyone can open them (1.169) ---- */
$a = strpos($pv, "\tprivate static function render_sample(");
$b = strpos($pv, "\tprivate static function hidden_sections(");
$sample_src = substr($pv, $a, $b - $a);
// Signing in only decides whether the drawn page is cached (1.226.7), never whether it opens.
check(false === strpos($sample_src, 'auth_redirect') && 0 === preg_match('/is_user_logged_in\(\)[^;]*(deny|wp_die|redirect)/', $sample_src), 'a sample opens without signing in, for families and ads');
check(false !== strpos($sample_src, "is_user_logged_in() ? '' : 'bftd_sample_'") && false !== strpos($sample_src, 'set_transient( $cache, $body, DAY_IN_SECONDS )'), 'and is drawn once a day for visitors who are not signed in');
check(false !== strpos($pv, "if ( ! current_user_can( 'edit_post', \$report_id ) && ! BFTD_Access::can_staff_view( \$report_id ) ) {"),
  'while a real report still needs someone allowed to open it');
check(false !== strpos($pv, "wp_verify_nonce( sanitize_key( \$_GET['_wpnonce'] ), 'bftd_preview_' . \$report_id )"), 'and a signed link');
check(false !== strpos($pv, '<meta name="robots" content="noindex, nofollow">'), 'and the page is kept out of search results');
check(1 === preg_match('/\.bftd-sample-row a\{text-decoration:underline/', file_get_contents(BFTD_PATH . 'assets/css/bftd-admin.css')), 'View report is underlined, so it reads as a link');

/* ---- the demo shows the matrices band too (1.172) ---- */
$mx = array();
foreach ($pr['sessions'] as $sid => $rec) foreach ((array) ($rec['session']['matrices'] ?? array()) as $row) $mx[] = $row['matrix'];
check(array('<sign>', '<struct>', '<port>', '<sign>') === $mx, 'Demo\'s sessions record morphology matrices, got ' . json_encode($mx));

echo $fail ? "\nFAIL\n" : "\nPASS\n";
exit($fail ? 1 : 0);
