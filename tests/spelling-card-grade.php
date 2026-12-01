<?php
/*
 * The spelling card names the word list's grade under its title (Karl,
 * 1.224.2: "is not showing the grade level of the spelling test, this is set
 * in the report"). Made-up values only.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
require BFTD_PATH . 'includes/class-bftd-schema.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
$sec  = BFTD_Schema::section('dxsec-5');
$card = function ($v) use ($sec) { return BFTD_Schema::card_section('dxsec-5', $sec, $v)['summary'] ?? ''; };

check('Grade 3 word list, whole words and sounds correct' === $card(array('word_list' => 'grade-3', 'score' => '10')), 'Grade 3, got ' . $card(array('word_list' => 'grade-3')));
check('Kindergarten word list, whole words and sounds correct' === $card(array('word_list' => 'k')), 'Kindergarten');
check('Grades 5 to 6 word list, whole words and sounds correct' === $card(array('word_list' => 'grade-5-6')), 'a paired list');
check('Grades 7 to 8 word list, whole words and sounds correct' === $card(array('word_list' => 'grade-8')), 'a single grade saved before the lists were paired reads as its pair');
check('Whole words and sounds correct' === $card(array('word_list' => '')) && 'Whole words and sounds correct' === $card(array()), 'with no list chosen, the card reads as before');
check('Whole words and sounds correct' === $card(array('word_list' => 'made-up')), 'and the same for a value that is not on the list');
$rv = file_get_contents(BFTD_PATH . 'includes/class-bftd-report-view.php');
check(false !== strpos($rv, "\$section = BFTD_Schema::card_section( \$id, \$section, \$v );"), 'the card uses it');
$t4 = BFTD_Schema::card_section('dxsec-4', BFTD_Schema::section('dxsec-4'), array('form' => 'passage', 'grade_read' => 'grade-2'));
check('Grade 2 passage, easyCBM' === $t4['summary'], 'timed reading still names its grade read');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
