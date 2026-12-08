<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Two-step sign-in's arithmetic (1.227.0), with no WordPress at all.
 *
 *   - BFTD_TOTP against RFC 4226's HOTP vectors and RFC 6238's TOTP vectors
 *     (SHA-1, 8 digits), base32 against RFC 4648, the window of one step
 *     either side, and a step never accepted twice.
 *   - BFTD_QR against the Reed-Solomon worked example every QR guide uses,
 *     the standard's format and version strings and alignment positions,
 *     and then a decoder written here, separately from the encoder (its own
 *     map of the function patterns, syndromes rather than division), that
 *     reads every code it makes back to the text it was given.
 */
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-bftd-totp.php';
require dirname( __DIR__ ) . '/includes/class-bftd-qr.php';

$fail = 0;
function check( $ok, $msg ) { global $fail; echo ( $ok ? '  ok ' : 'FAIL' ) . "  $msg\n"; if ( ! $ok ) $fail++; }

/* ---------------------------------------------------------------- TOTP */

$seed = '12345678901234567890';
$hotp = array( '755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489' );
$ok = true;
foreach ( $hotp as $c => $want ) $ok = $ok && BFTD_TOTP::code( $seed, $c ) === $want;
check( $ok, 'RFC 4226 appendix D: all ten HOTP values' );

$rfc6238 = array( 59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130' );
$ok = true;
foreach ( $rfc6238 as $t => $want ) $ok = $ok && BFTD_TOTP::code( $seed, BFTD_TOTP::step( $t ), 8 ) === $want;
check( $ok, 'RFC 6238 appendix B: all six SHA-1 vectors, including past 2038' );
check( '287082' === BFTD_TOTP::code( $seed, BFTD_TOTP::step( 59 ) ), 'six digits are the last six of the eight' );

$b32 = array( '' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI' );
$ok = true;
foreach ( $b32 as $in => $out ) $ok = $ok && BFTD_TOTP::base32_encode( $in ) === $out && ( '' === $in || BFTD_TOTP::base32_decode( $out ) === $in );
check( $ok, 'RFC 4648 base32 vectors, both ways' );
check( 'foobar' === BFTD_TOTP::base32_decode( 'mzxw 6ytb-oi======' ), 'base32 forgives spaces, dashes, padding and lower case' );
check( false === BFTD_TOTP::base32_decode( 'MZXW1' ) && false === BFTD_TOTP::base32_decode( '' ), 'base32 refuses a 1 or nothing' );
$s = BFTD_TOTP::new_secret();
check( 20 === strlen( $s ) && 32 === strlen( BFTD_TOTP::base32_encode( $s ) ) && BFTD_TOTP::base32_decode( BFTD_TOTP::base32_encode( $s ) ) === $s, 'a new secret is 20 bytes, 32 base32 characters, round trips' );

$t   = 1700000000;
$now = BFTD_TOTP::step( $t );
check( $now === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now ), $t ), 'the current code is accepted, as its own step' );
check( $now - 1 === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now - 1 ), $t ) && $now + 1 === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now + 1 ), $t ), 'one step either side is accepted' );
check( false === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now - 2 ), $t ) && false === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now + 2 ), $t ), 'two steps away is refused' );
check( false === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now ), $t, 1, $now ), 'a step already used is refused' );
check( false === BFTD_TOTP::verify( $seed, BFTD_TOTP::code( $seed, $now - 1 ), $t, 1, $now ), 'and so is one before it' );
check( $now === BFTD_TOTP::verify( $seed, substr( BFTD_TOTP::code( $seed, $now ), 0, 3 ) . ' ' . substr( BFTD_TOTP::code( $seed, $now ), 3 ), $t ), 'a code typed as "123 456" is accepted' );
check( false === BFTD_TOTP::verify( $seed, '12345', $t ) && false === BFTD_TOTP::verify( $seed, '', $t ) && false === BFTD_TOTP::verify( '', '123456', $t ), 'five digits, nothing, or no secret: refused' );
$wrong = BFTD_TOTP::code( $seed, $now ) === '000000' ? '111111' : '000000';
check( false === BFTD_TOTP::verify( $seed, $wrong, $t ), 'a wrong code is refused' );
$uri = BFTD_TOTP::uri( 'MZXW6YTBOI', 'pat@example.test', 'Brilliant Futures' );
check( 'otpauth://totp/Brilliant%20Futures:pat%40example.test?secret=MZXW6YTBOI&issuer=Brilliant%20Futures&algorithm=SHA1&digits=6&period=30' === $uri, 'the otpauth address apps read' );

/* ------------------------------------------------------------------ QR */

$data = array( 32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17 );
check( array( 196, 35, 39, 119, 235, 215, 231, 226, 93, 23 ) === BFTD_QR::rs_remainder( $data, BFTD_QR::rs_divisor( 10 ) ), 'Reed-Solomon: the "HELLO WORLD" 1-M error correction codewords' );
check( 0b101010000010010 === BFTD_QR::format_bits( 0 ) && 0b101000100100101 === BFTD_QR::format_bits( 1 ) && 0b100101010100000 === BFTD_QR::format_bits( 7 ), 'format strings for level M, masks 0, 1 and 7' );
check( 0b000111110010010100 === BFTD_QR::version_bits( 7 ) && 0b001010010011010011 === BFTD_QR::version_bits( 10 ), 'version strings for 7 and 10' );
$align = array( 2 => array( 6, 18 ), 3 => array( 6, 22 ), 4 => array( 6, 26 ), 5 => array( 6, 30 ), 6 => array( 6, 34 ), 7 => array( 6, 22, 38 ), 8 => array( 6, 24, 42 ), 9 => array( 6, 26, 46 ), 10 => array( 6, 28, 50 ) );
$ok = array() === BFTD_QR::alignment_positions( 1 );
foreach ( $align as $v => $want ) $ok = $ok && BFTD_QR::alignment_positions( $v ) === $want;
check( $ok, 'alignment pattern positions, versions 1 to 10' );
$cap = array( 1 => 16, 2 => 28, 3 => 44, 4 => 64, 5 => 86, 6 => 108, 7 => 124, 8 => 154, 9 => 182, 10 => 216 );
$ok = true;
foreach ( $cap as $v => $want ) $ok = $ok && BFTD_QR::data_codewords( $v ) === $want;
check( $ok, 'data codewords at level M, versions 1 to 10' );

/** Read a QR matrix back to its text, or a string starting "ERR". */
function qr_read( $m ) {
	$n   = count( $m );
	$ver = ( $n - 17 ) / 4;
	if ( $ver < 1 || $ver > 10 || (int) $ver != $ver ) return 'ERR size';
	$ver = (int) $ver;
	// Which modules are not data: finders with separators, timing, alignment, format, version, the dark module.
	$fn = array_fill( 0, $n, array_fill( 0, $n, false ) );
	$box = function ( $x0, $y0, $x1, $y1 ) use ( &$fn, $n ) { for ( $y = max( 0, $y0 ); $y <= min( $n - 1, $y1 ); $y++ ) for ( $x = max( 0, $x0 ); $x <= min( $n - 1, $x1 ); $x++ ) $fn[ $y ][ $x ] = true; };
	$box( 0, 0, 8, 8 ); $box( $n - 8, 0, $n - 1, 8 ); $box( 0, $n - 8, 8, $n - 1 );
	$box( 6, 0, 6, $n - 1 ); $box( 0, 6, $n - 1, 6 );
	if ( $ver >= 2 ) {
		$p = array( 6, $n - 7 );

		$known = array( 7 => array( 6, 22, 38 ), 8 => array( 6, 24, 42 ), 9 => array( 6, 26, 46 ), 10 => array( 6, 28, 50 ) );
		if ( isset( $known[ $ver ] ) ) $p = $known[ $ver ];
		foreach ( $p as $ay ) foreach ( $p as $ax ) {
			if ( ( $ax < 9 && $ay < 9 ) || ( $ax > $n - 9 && $ay < 9 ) || ( $ax < 9 && $ay > $n - 9 ) ) continue;
			$box( $ax - 2, $ay - 2, $ax + 2, $ay + 2 );
		}
	}
	if ( $ver >= 7 ) { $box( $n - 11, 0, $n - 9, 5 ); $box( 0, $n - 11, 5, $n - 9 ); }
	// Format: both copies must agree and be a valid level M string.
	$f1 = 0;
	$seq = array();
	for ( $i = 0; $i <= 5; $i++ ) $seq[] = array( 8, $i );
	$seq[] = array( 8, 7 ); $seq[] = array( 8, 8 ); $seq[] = array( 7, 8 );
	for ( $i = 9; $i < 15; $i++ ) $seq[] = array( 14 - $i, 8 );
	foreach ( $seq as $i => $xy ) if ( $m[ $xy[1] ][ $xy[0] ] ) $f1 |= 1 << $i;
	$f2 = 0;
	for ( $i = 0; $i < 8; $i++ ) if ( $m[8][ $n - 1 - $i ] ) $f2 |= 1 << $i;
	for ( $i = 8; $i < 15; $i++ ) if ( $m[ $n - 15 + $i ][8] ) $f2 |= 1 << $i;
	if ( $f1 !== $f2 ) return 'ERR format copies differ';
	$mask = -1;
	for ( $k = 0; $k < 8; $k++ ) if ( BFTD_QR::format_bits( $k ) === $f1 ) $mask = $k;
	if ( $mask < 0 ) return 'ERR format';
	if ( ! $m[ $n - 8 ][8] ) return 'ERR dark module';
	if ( $ver >= 7 ) {
		$vb = 0;
		for ( $i = 0; $i < 18; $i++ ) if ( $m[ intdiv( $i, 3 ) ][ $n - 11 + $i % 3 ] ) $vb |= 1 << $i;
		if ( BFTD_QR::version_bits( $ver ) !== $vb ) return 'ERR version';
	}
	// Finder centres and timing, as a scanner looks for them.
	foreach ( array( array( 3, 3 ), array( $n - 4, 3 ), array( 3, $n - 4 ) ) as $c ) if ( ! $m[ $c[1] ][ $c[0] ] || $m[ $c[1] ][ $c[0] - 2 ] || ! $m[ $c[1] ][ $c[0] - 3 ] ) return 'ERR finder';
	for ( $i = 8; $i < $n - 8; $i++ ) if ( $m[6][ $i ] !== ( 0 === $i % 2 ) || $m[ $i ][6] !== ( 0 === $i % 2 ) ) return 'ERR timing';
	// Data bits, upward and downward in two-column strips, right to left.
	$bits = array();
	$up = true;
	for ( $x = $n - 1; $x > 0; $x -= 2 ) {
		if ( 6 === $x ) $x = 5;
		for ( $k = 0; $k < $n; $k++ ) {
			$y = $up ? $n - 1 - $k : $k;
			foreach ( array( $x, $x - 1 ) as $xx ) {
				if ( $fn[ $y ][ $xx ] ) continue;
				$bits[] = (int) ( $m[ $y ][ $xx ] xor BFTD_QR::mask_bit( $mask, $xx, $y ) );
			}
		}
		$up = ! $up;
	}
	$raw = array();
	for ( $i = 0; $i + 8 <= count( $bits ); $i += 8 ) $raw[] = bindec( implode( '', array_slice( $bits, $i, 8 ) ) );
	// De-interleave into blocks and check each block's syndromes are zero.
	$nb = BFTD_QR::BLOCKS[ $ver ];
	$ec = BFTD_QR::ECC_PER_BLOCK[ $ver ];
	$total = count( $raw );
	$short = $nb - $total % $nb;
	$slen  = intdiv( $total, $nb );
	$blocks = array_fill( 0, $nb, array() );
	$p = 0;
	for ( $i = 0; $i < $slen - $ec + 1; $i++ ) for ( $b = 0; $b < $nb; $b++ ) {
		if ( $i === $slen - $ec && $b < $short ) continue;
		$blocks[ $b ][] = $raw[ $p++ ];
	}
	for ( $i = 0; $i < $ec; $i++ ) for ( $b = 0; $b < $nb; $b++ ) $blocks[ $b ][] = $raw[ $p++ ];
	$exp = array( 1 );
	for ( $i = 1; $i < 255; $i++ ) $exp[ $i ] = BFTD_QR::gf_mul( $exp[ $i - 1 ], 2 );
	$data = array();
	foreach ( $blocks as $blk ) {
		for ( $j = 0; $j < $ec; $j++ ) {
			$s = 0;
			foreach ( $blk as $c ) $s = BFTD_QR::gf_mul( $s, $exp[ $j ] ) ^ $c;
			if ( 0 !== $s ) return 'ERR syndrome';
		}
		$data = array_merge( $data, array_slice( $blk, 0, count( $blk ) - $ec ) );
	}
	$str = '';
	foreach ( $data as $d ) $str .= str_pad( decbin( $d ), 8, '0', STR_PAD_LEFT );
	if ( '0100' !== substr( $str, 0, 4 ) ) return 'ERR mode';
	$cb  = $ver < 10 ? 8 : 16;
	$len = bindec( substr( $str, 4, $cb ) );
	$out = '';
	for ( $i = 0; $i < $len; $i++ ) $out .= chr( bindec( substr( $str, 4 + $cb + 8 * $i, 8 ) ) );
	return $out;
}

$texts = array(
	'HELLO WORLD',
	'a',
	$uri,
	BFTD_TOTP::uri( BFTD_TOTP::base32_encode( random_bytes( 20 ) ), 'someone.with.a.long.address@a-school-district.example.org', 'Brilliant Futures' ),
	str_repeat( 'x', 213 ),
	str_repeat( "\xff\x00", 60 ),
);
$ok = true;
$vers = array();
foreach ( $texts as $text ) {
	for ( $mask = 0; $mask < 8; $mask++ ) {
		$m = BFTD_QR::matrix( $text, $mask );
		$got = $m ? qr_read( $m ) : 'ERR none';
		if ( $got !== $text ) { $ok = false; echo "    mask $mask, " . strlen( $text ) . " bytes: $got\n"; }
	}
	$m = BFTD_QR::matrix( $text );
	$vers[] = ( count( $m ) - 17 ) / 4;
	if ( qr_read( $m ) !== $text ) $ok = false;
}
check( $ok, 'every code made reads back to its text, all eight masks, versions ' . implode( ', ', array_unique( $vers ) ) );
check( null === BFTD_QR::matrix( str_repeat( 'x', 214 ) ) && '' === BFTD_QR::svg( str_repeat( 'x', 214 ) ), 'too long for version 10-M: no code, rather than a wrong one' );
$m = BFTD_QR::matrix( $uri );
$m[20][20] = ! $m[20][20];
$m[21][22] = ! $m[21][22];
check( 0 === strpos( qr_read( $m ), 'ERR' ), 'and the reader is not decorative: two flipped modules are caught' );
$svg = BFTD_QR::svg( $uri, 4, 'Scan me' );
check( 0 === strpos( $svg, '<svg ' ) && false !== strpos( $svg, 'aria-label="Scan me"' ) && false === strpos( $svg, 'http' . '://' . 'chart' ) && false === strpos( $svg, 'secret' ), 'the SVG is drawn here: no address in it, the secret only as modules' );

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit( $fail ? 1 : 0 );
