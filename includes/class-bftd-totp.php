<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The arithmetic behind an authenticator app (1.227.0).
 *
 * RFC 6238 time-based codes over RFC 4226: HMAC-SHA-1 of a 30-second step
 * counter, six digits. Nothing here knows about WordPress, so the repo tests
 * run it against the RFC's own test vectors with plain PHP.
 *
 * verify() accepts the step before and after the current one (a phone clock
 * a little out, or a code typed as it turned over), and never a step at or
 * before the last one accepted, so a code seen over somebody's shoulder
 * cannot be used again.
 */
class BFTD_TOTP {

	const PERIOD = 30;
	const DIGITS = 6;
	const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/** A new secret: 20 random bytes, the size RFC 4226 recommends for SHA-1. */
	public static function new_secret() {
		return random_bytes( 20 );
	}

	public static function base32_encode( $bin ) {
		$out  = '';
		$bits = '';
		$len  = strlen( $bin );
		for ( $i = 0; $i < $len; $i++ ) $bits .= str_pad( decbin( ord( $bin[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$out .= self::ALPHABET[ bindec( str_pad( $chunk, 5, '0', STR_PAD_RIGHT ) ) ];
		}
		return $out;
	}

	/** Spaces, dashes, padding and lower case are forgiven; anything else is false. */
	public static function base32_decode( $str ) {
		$str = strtoupper( preg_replace( '/[\s\-=]+/', '', (string) $str ) );
		if ( '' === $str || strspn( $str, self::ALPHABET ) !== strlen( $str ) ) return false;
		$bits = '';
		$len  = strlen( $str );
		for ( $i = 0; $i < $len; $i++ ) $bits .= str_pad( decbin( strpos( self::ALPHABET, $str[ $i ] ) ), 5, '0', STR_PAD_LEFT );
		$out = '';
		foreach ( str_split( $bits, 8 ) as $byte ) {
			if ( 8 === strlen( $byte ) ) $out .= chr( bindec( $byte ) );
		}
		return $out;
	}

	/** The 30-second step a moment falls in. */
	public static function step( $time = null ) {
		return (int) floor( ( null === $time ? time() : (int) $time ) / self::PERIOD );
	}

	/** RFC 4226 HOTP for one counter value. */
	public static function code( $secret, $step, $digits = self::DIGITS ) {
		$counter = pack( 'N2', ( $step >> 32 ) & 0xFFFFFFFF, $step & 0xFFFFFFFF );
		$hash    = hash_hmac( 'sha1', $counter, $secret, true );
		$offset  = ord( $hash[19] ) & 0x0F;
		$value   = ( ( ord( $hash[ $offset ] ) & 0x7F ) << 24 )
			| ( ord( $hash[ $offset + 1 ] ) << 16 )
			| ( ord( $hash[ $offset + 2 ] ) << 8 )
			| ord( $hash[ $offset + 3 ] );
		return str_pad( (string) ( $value % (int) pow( 10, $digits ) ), $digits, '0', STR_PAD_LEFT );
	}

	/**
	 * The step a typed code belongs to, or false. $window steps either side
	 * are accepted; a step at or before $last never is.
	 */
	public static function verify( $secret, $code, $time = null, $window = 1, $last = null ) {
		$code = preg_replace( '/\D+/', '', (string) $code );
		if ( self::DIGITS !== strlen( $code ) || '' === (string) $secret ) return false;
		$now = self::step( $time );
		for ( $i = -$window; $i <= $window; $i++ ) {
			$step = $now + $i;
			if ( null !== $last && $step <= (int) $last ) continue;
			if ( hash_equals( self::code( $secret, $step ), $code ) ) return $step;
		}
		return false;
	}

	/** The address an app reads from the QR code (Key Uri Format). */
	public static function uri( $secret_b32, $account, $issuer ) {
		return 'otpauth://totp/' . rawurlencode( $issuer ) . ':' . rawurlencode( $account )
			. '?secret=' . $secret_b32 . '&issuer=' . rawurlencode( $issuer )
			. '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
	}
}
