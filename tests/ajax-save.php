<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Update and Save draft save without reloading the page (1.225.1, 1.227.2).
 *
 * Which records save in place is decided on the server; the browser half is
 * driven in browser/ajax-update.mjs and browser/ajax-save-draft.mjs. This
 * checks the decision, and that the in-place save goes through WordPress's
 * own save (post.php, the whole form) so the nonce, capability, draft and
 * publish rules, change tracking and activity log all still run.
 */
$fail = 0;
function check( $ok, $msg ) { global $fail; echo ( $ok ? '  ok ' : 'FAIL' ) . "  $msg\n"; if ( ! $ok ) $fail++; }

$root = dirname( __DIR__ );
$main = file_get_contents( $root . '/bf-tutoring-dashboard.php' );
$js   = file_get_contents( $root . '/assets/js/bftd-admin.js' );

// Lift the one function out of the main file, so nothing else in it runs.
if ( ! preg_match( '/public static function saves_in_place\( \$post \) \{.*?\n\t\}/s', $main, $m ) ) { echo "FAIL  cannot find saves_in_place in bf-tutoring-dashboard.php\n"; exit( 1 ); }
eval( 'final class Lifted_Plugin { ' . $m[0] . ' }' );

echo "Which records save in place:\n";
$rec = function ( $status ) { return (object) array( 'ID' => 5, 'post_status' => $status ); };
check( Lifted_Plugin::saves_in_place( $rec( 'publish' ) ), 'a published record (Update)' );
check( Lifted_Plugin::saves_in_place( $rec( 'private' ) ), 'a private one (Update)' );
check( Lifted_Plugin::saves_in_place( $rec( 'draft' ) ), 'a draft (Save draft)' );
check( Lifted_Plugin::saves_in_place( $rec( 'pending' ) ), 'one waiting for review (Save as pending)' );
check( Lifted_Plugin::saves_in_place( $rec( 'auto-draft' ) ), 'a brand new one (Save draft)' );
check( ! Lifted_Plugin::saves_in_place( $rec( 'future' ) ), 'not a scheduled one' );
check( ! Lifted_Plugin::saves_in_place( $rec( 'trash' ) ), 'not one in the bin' );
check( ! Lifted_Plugin::saves_in_place( null ), 'not a screen with no record' );

echo "\nWired up:\n";
check( false !== strpos( $main, "'ajax_update' => ( \$ours && \$post && self::saves_in_place( \$post ) ) ? 1 : 0," ), 'the edit screen is told, only on a record of ours' );

$at = strpos( $js, 'Update and Save draft without reloading the page' );
check( false !== $at, 'the script has the in-place save' );
$block = false === $at ? '' : substr( $js, $at );
check( false !== strpos( $block, "fetch( form.getAttribute( 'action' ) || 'post.php'" ), 'it sends to the form\'s own address, post.php, not a shortcut of its own' );
check( false !== strpos( $block, 'new FormData( form )' ) && false !== strpos( $block, "fd.append( \$b.attr( 'name' ) || 'save'" ), 'with the whole form and the button pressed, so every server check runs as it did' );
check( false === strpos( $block, 'admin-ajax' ) && false === strpos( $block, 'ajax_url' ), 'and never through admin-ajax, which would skip WordPress\'s save' );
check( false !== strpos( $block, "\$( document ).on( 'click', '#save-post'" ) && false !== strpos( $block, "UNPUBLISHED = [ 'draft', 'pending', 'auto-draft' ]" ), 'Save draft saves in place on a record not published yet' );
check( false !== strpos( $block, "PUBLISHED   = [ 'publish', 'private' ]" ), 'Update saves in place on a published one; Publish on a draft does not' );
check( 1 === preg_match( '/\x{2014}/u', $block ) ? false : true, 'no em dashes in what it says' );

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit( $fail ? 1 : 0 );
