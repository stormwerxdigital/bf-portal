<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The portal page somebody sees before signing in shows the practice's logo
 * (Karl, 1.227.5: "we need to be able to show the brand logo here"). Made-up
 * values only.
 */
require __DIR__ . '/wp-stubs.php';
$GLOBALS['LOGO'] = 'https://portal.test/wp-content/uploads/logo.svg';
class BFTD_Brand { public static function logo_url( $k = 'logo_id' ) { return 'logo_id' === $k ? $GLOBALS['LOGO'] : ''; } }
if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in() { return false; } }
if ( ! function_exists( 'wp_login_url' ) ) { function wp_login_url( $r = '' ) { return 'https://portal.test/wp-login.php?redirect_to=' . rawurlencode( $r ); } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); } }
if ( ! function_exists( 'get_option' ) ) { function get_option( $k, $d = false ) { return $d; } }
if ( ! function_exists( 'get_permalink' ) ) { function get_permalink( $id = 0 ) { return 'https://portal.test/'; } }
if ( ! function_exists( 'home_url' ) ) { function home_url( $p = '' ) { return 'https://portal.test' . $p; } }
require_once dirname( __DIR__ ) . '/includes/class-bftd-dashboard.php';

$fail = 0;
function check( $ok, $msg ) { global $fail; echo ( $ok ? '  ok ' : 'FAIL' ) . "  $msg\n"; if ( ! $ok ) $fail++; }

$html = BFTD_Dashboard::render();
check( false !== strpos( $html, '<img class="bf-logo bf-signin-logo" src="https://portal.test/wp-content/uploads/logo.svg" alt="Brilliant Futures Tutoring">' ), 'signed out, the portal logo is shown' );
check( strpos( $html, 'bf-signin-logo' ) < strpos( $html, 'Please sign in to see your portal.' ), 'above the sign-in line' );
check( false !== strpos( $html, 'class="bf-btn"' ) && false !== strpos( $html, '>Sign in</a>' ), 'and the Sign in button is still there' );

$GLOBALS['LOGO'] = '';
$html = BFTD_Dashboard::render();
check( false === strpos( $html, '<img' ) && false !== strpos( $html, 'Please sign in to see your portal.' ), 'with no logo set, no empty picture, just the way in' );

$css = file_get_contents( dirname( __DIR__ ) . '/assets/css/bftd-portal.css' );
check( false !== strpos( $css, '.bf-signin .bf-signin-logo{' ), 'it has its own size, centred' );

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit( $fail ? 1 : 0 );
