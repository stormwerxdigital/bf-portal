<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A QR code, drawn here as SVG (1.227.0).
 *
 * The authenticator app's secret goes into the QR code, so the code must be
 * drawn on this server: never by a chart service, a CDN script or anything
 * else that would see the secret. Written for the portal rather than copied
 * in, so there is no third-party file to vet or keep up to date.
 *
 * Byte mode, error correction level M, versions 1 to 10 (up to 213 bytes,
 * far more than an otpauth:// address needs), ISO/IEC 18004. The mask is
 * chosen by the standard's penalty rules. matrix() returns rows of booleans
 * (true is dark) for the tests; svg() is what the setup screen prints.
 */
class BFTD_QR {

	/** Level M: error correction codewords per block, and blocks, by version. */
	const ECC_PER_BLOCK = array( 0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26 );
	const BLOCKS        = array( 0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5 );
	const MAX_VERSION   = 10;

	private $size;
	private $modules  = array();
	private $function = array();

	/** Rows of booleans, or null when the text is too long for version 10-M. */
	public static function matrix( $text, $mask = null ) {
		$qr = new self();
		return $qr->encode( (string) $text, $mask ) ? $qr->modules : null;
	}

	/** An SVG of the code with its four-module quiet zone, or '' if it will not fit. */
	public static function svg( $text, $px = 4, $label = 'QR code' ) {
		$m = self::matrix( $text );
		if ( ! $m ) return '';
		$n    = count( $m );
		$full = $n + 8;
		$d    = '';
		foreach ( $m as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $dark ) $d .= 'M' . ( $x + 4 ) . ' ' . ( $y + 4 ) . 'h1v1h-1z';
			}
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $full . ' ' . $full . '" width="' . ( $full * $px ) . '" height="' . ( $full * $px ) . '" role="img" aria-label="' . htmlspecialchars( $label, ENT_QUOTES ) . '" shape-rendering="crispEdges">'
			. '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $d . '"/></svg>';
	}

	/* ------------------------------------------------------------------ */
	/* Encoding                                                            */
	/* ------------------------------------------------------------------ */

	/** Total data-plus-ECC modules in a version, less the function patterns. */
	public static function raw_modules( $ver ) {
		$r = ( 16 * $ver + 128 ) * $ver + 64;
		if ( $ver >= 2 ) {
			$align = intdiv( $ver, 7 ) + 2;
			$r    -= ( 25 * $align - 10 ) * $align - 55;
			if ( $ver >= 7 ) $r -= 36;
		}
		return $r;
	}

	public static function data_codewords( $ver ) {
		return intdiv( self::raw_modules( $ver ), 8 ) - self::ECC_PER_BLOCK[ $ver ] * self::BLOCKS[ $ver ];
	}

	private function encode( $text, $mask ) {
		$len = strlen( $text );
		$ver = 0;
		for ( $v = 1; $v <= self::MAX_VERSION; $v++ ) {
			$count_bits = $v < 10 ? 8 : 16;
			if ( 4 + $count_bits + 8 * $len <= self::data_codewords( $v ) * 8 ) { $ver = $v; break; }
		}
		if ( ! $ver ) return false;

		// The bit stream: byte mode, the length, the bytes, a terminator, padding.
		$bits = '0100' . str_pad( decbin( $len ), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT );
		for ( $i = 0; $i < $len; $i++ ) $bits .= str_pad( decbin( ord( $text[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		$cap   = self::data_codewords( $ver ) * 8;
		$bits .= str_repeat( '0', min( 4, $cap - strlen( $bits ) ) );
		$bits .= str_repeat( '0', ( 8 - strlen( $bits ) % 8 ) % 8 );
		$data  = array();
		foreach ( str_split( $bits, 8 ) as $b ) $data[] = bindec( $b );
		for ( $pad = 0xEC; count( $data ) < self::data_codewords( $ver ); $pad ^= 0xEC ^ 0x11 ) $data[] = $pad;

		$this->size = $ver * 4 + 17;
		$row        = array_fill( 0, $this->size, false );
		$this->modules  = array_fill( 0, $this->size, $row );
		$this->function = array_fill( 0, $this->size, $row );
		$this->draw_function_patterns( $ver );
		$this->draw_codewords( self::add_ecc_and_interleave( $data, $ver ) );

		if ( null === $mask ) {
			$best = PHP_INT_MAX;
			for ( $m = 0; $m < 8; $m++ ) {
				$this->apply_mask( $m );
				$this->draw_format_bits( $m );
				$p = $this->penalty();
				if ( $p < $best ) { $best = $p; $mask = $m; }
				$this->apply_mask( $m );   // XOR again to undo
			}
		}
		$this->apply_mask( $mask );
		$this->draw_format_bits( $mask );
		return true;
	}

	private function set_function( $x, $y, $dark ) {
		$this->modules[ $y ][ $x ]  = (bool) $dark;
		$this->function[ $y ][ $x ] = true;
	}

	private function draw_function_patterns( $ver ) {
		$s = $this->size;
		for ( $i = 0; $i < $s; $i++ ) {
			$this->set_function( 6, $i, 0 === $i % 2 );
			$this->set_function( $i, 6, 0 === $i % 2 );
		}
		$this->draw_finder( 3, 3 );
		$this->draw_finder( $s - 4, 3 );
		$this->draw_finder( 3, $s - 4 );

		$pos = self::alignment_positions( $ver );
		$n   = count( $pos );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = 0; $j < $n; $j++ ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $n - 1 === $j ) || ( $n - 1 === $i && 0 === $j ) ) continue;
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->set_function( $pos[ $i ] + $dx, $pos[ $j ] + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		$this->draw_format_bits( 0 );   // reserved now, written for real once the mask is known

		if ( $ver >= 7 ) {
			$bits = self::version_bits( $ver );
			for ( $i = 0; $i < 18; $i++ ) {
				$bit = ( ( $bits >> $i ) & 1 ) === 1;
				$a   = $s - 11 + $i % 3;
				$b   = intdiv( $i, 3 );
				$this->set_function( $a, $b, $bit );
				$this->set_function( $b, $a, $bit );
			}
		}
	}

	private function draw_finder( $x, $y ) {
		for ( $dy = -4; $dy <= 4; $dy++ ) {
			for ( $dx = -4; $dx <= 4; $dx++ ) {
				$xx = $x + $dx;
				$yy = $y + $dy;
				if ( $xx < 0 || $yy < 0 || $xx >= $this->size || $yy >= $this->size ) continue;
				$dist = max( abs( $dx ), abs( $dy ) );
				$this->set_function( $xx, $yy, 2 !== $dist && 4 !== $dist );
			}
		}
	}

	public static function alignment_positions( $ver ) {
		if ( 1 === $ver ) return array();
		$n    = intdiv( $ver, 7 ) + 2;
		$step = intdiv( $ver * 8 + $n * 3 + 5, $n * 4 - 4 ) * 2;
		$out  = array();
		for ( $i = $ver * 4 + 17 - 7; count( $out ) < $n - 1; $i -= $step ) array_unshift( $out, $i );
		array_unshift( $out, 6 );
		return $out;
	}

	/** Versions 7 and up carry their number twice, with a BCH check. */
	public static function version_bits( $ver ) {
		$rem = $ver;
		for ( $i = 0; $i < 12; $i++ ) $rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		return ( $ver << 12 ) | $rem;
	}

	/** Level M is 00; the 15 bits carry the mask, a BCH check and the fixed XOR. */
	public static function format_bits( $mask ) {
		$data = ( 0 << 3 ) | $mask;
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) $rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		return ( ( $data << 10 ) | $rem ) ^ 0x5412;
	}

	private function draw_format_bits( $mask ) {
		$bits = self::format_bits( $mask );
		$bit  = function ( $i ) use ( $bits ) { return ( ( $bits >> $i ) & 1 ) === 1; };
		$s    = $this->size;
		for ( $i = 0; $i <= 5; $i++ ) $this->set_function( 8, $i, $bit( $i ) );
		$this->set_function( 8, 7, $bit( 6 ) );
		$this->set_function( 8, 8, $bit( 7 ) );
		$this->set_function( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) $this->set_function( 14 - $i, 8, $bit( $i ) );
		for ( $i = 0; $i < 8; $i++ ) $this->set_function( $s - 1 - $i, 8, $bit( $i ) );
		for ( $i = 8; $i < 15; $i++ ) $this->set_function( 8, $s - 15 + $i, $bit( $i ) );
		$this->set_function( 8, $s - 8, true );   // the dark module
	}

	public static function add_ecc_and_interleave( $data, $ver ) {
		$blocks    = self::BLOCKS[ $ver ];
		$ecc_len   = self::ECC_PER_BLOCK[ $ver ];
		$raw       = intdiv( self::raw_modules( $ver ), 8 );
		$short     = $blocks - $raw % $blocks;
		$short_len = intdiv( $raw, $blocks );
		$divisor   = self::rs_divisor( $ecc_len );
		$out_blocks = array();
		$k = 0;
		for ( $i = 0; $i < $blocks; $i++ ) {
			$n   = $short_len - $ecc_len + ( $i < $short ? 0 : 1 );
			$dat = array_slice( $data, $k, $n );
			$k  += $n;
			$ecc = self::rs_remainder( $dat, $divisor );
			if ( $i < $short ) $dat[] = 0;
			$out_blocks[] = array_merge( $dat, $ecc );
		}
		$result = array();
		$width  = count( $out_blocks[0] );
		for ( $i = 0; $i < $width; $i++ ) {
			foreach ( $out_blocks as $j => $b ) {
				if ( $i !== $short_len - $ecc_len || $j >= $short ) $result[] = $b[ $i ];
			}
		}
		return $result;
	}

	public static function gf_mul( $x, $y ) {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z & 0xFF;
	}

	public static function rs_divisor( $degree ) {
		$r = array_fill( 0, $degree, 0 );
		$r[ $degree - 1 ] = 1;
		$root = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$r[ $j ] = self::gf_mul( $r[ $j ], $root );
				if ( $j + 1 < $degree ) $r[ $j ] ^= $r[ $j + 1 ];
			}
			$root = self::gf_mul( $root, 0x02 );
		}
		return $r;
	}

	public static function rs_remainder( $data, $divisor ) {
		$r = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $b ) {
			$factor = $b ^ array_shift( $r );
			$r[]    = 0;
			foreach ( $divisor as $i => $coef ) $r[ $i ] ^= self::gf_mul( $coef, $factor );
		}
		return $r;
	}

	private function draw_codewords( $data ) {
		$s     = $this->size;
		$total = count( $data ) * 8;
		$i     = 0;
		for ( $right = $s - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) $right = 5;
			for ( $vert = 0; $vert < $s; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x  = $right - $j;
					$up = 0 === ( ( $right + 1 ) & 2 );
					$y  = $up ? $s - 1 - $vert : $vert;
					if ( ! $this->function[ $y ][ $x ] && $i < $total ) {
						$this->modules[ $y ][ $x ] = ( ( $data[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 ) === 1;
						$i++;
					}
				}
			}
		}
	}

	public static function mask_bit( $mask, $x, $y ) {
		switch ( $mask ) {
			case 0: return 0 === ( $x + $y ) % 2;
			case 1: return 0 === $y % 2;
			case 2: return 0 === $x % 3;
			case 3: return 0 === ( $x + $y ) % 3;
			case 4: return 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2;
			case 5: return 0 === $x * $y % 2 + $x * $y % 3;
			case 6: return 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2;
			default: return 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2;
		}
	}

	private function apply_mask( $mask ) {
		for ( $y = 0; $y < $this->size; $y++ ) {
			for ( $x = 0; $x < $this->size; $x++ ) {
				if ( ! $this->function[ $y ][ $x ] && self::mask_bit( $mask, $x, $y ) ) $this->modules[ $y ][ $x ] = ! $this->modules[ $y ][ $x ];
			}
		}
	}

	/** The standard's four penalty rules; the mask with the lowest score is used. */
	private function penalty() {
		$s = $this->size;
		$m = $this->modules;
		$p = 0;
		$lines = array();
		for ( $y = 0; $y < $s; $y++ ) $lines[] = $m[ $y ];
		for ( $x = 0; $x < $s; $x++ ) $lines[] = array_column( $m, $x );
		foreach ( $lines as $line ) {
			$run = 1;
			for ( $i = 1; $i <= $s; $i++ ) {
				if ( $i < $s && $line[ $i ] === $line[ $i - 1 ] ) { $run++; continue; }
				if ( $run >= 5 ) $p += $run - 2;
				$run = 1;
			}
			$str = '';
			foreach ( $line as $v ) $str .= $v ? '1' : '0';
			$p += 40 * ( substr_count( $str, '10111010000' ) + substr_count( $str, '00001011101' ) );
		}
		$dark = 0;
		for ( $y = 0; $y < $s; $y++ ) {
			for ( $x = 0; $x < $s; $x++ ) {
				if ( $m[ $y ][ $x ] ) $dark++;
				if ( $x < $s - 1 && $y < $s - 1 && $m[ $y ][ $x ] === $m[ $y ][ $x + 1 ] && $m[ $y ][ $x ] === $m[ $y + 1 ][ $x ] && $m[ $y ][ $x ] === $m[ $y + 1 ][ $x + 1 ] ) $p += 3;
			}
		}
		$total = $s * $s;
		$k     = (int) ceil( abs( $dark * 20 - $total * 10 ) / $total ) - 1;
		return $p + max( 0, $k ) * 10;
	}
}
