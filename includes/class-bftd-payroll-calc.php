<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * One person's pay for one semi-monthly period (1.228.0).
 *
 * The CRA's T4127 payroll deductions formulas, Option 1, for British
 * Columbia. Money goes in and comes out in cents; the formulas themselves
 * work in dollars and round half up to the cent as the guide says. Nothing
 * here reads or writes anything, so the same figures give the same answer on
 * a preview, a pay run and a test.
 */
class BFTD_Payroll_Calc {

	const PERIODS = 24;

	private static function r( $x ) {
		return round( $x + ( $x >= 0 ? 1e-9 : -1e-9 ), 2 );
	}

	private static function cents( $x ) {
		return (int) round( $x * 100 );
	}

	/** The bracket an annual income falls in: rate, constant. */
	private static function bracket( $rows, $a ) {
		$found = array( $rows[0][1], $rows[0][2] );
		foreach ( $rows as $r ) {
			if ( $a >= $r[0] ) $found = array( $r[1], $r[2] );
		}
		return $found;
	}

	/**
	 * $in, money in cents:
	 *   gross, vacation_pct (a percent), contractor,
	 *   ytd_cpp, ytd_cpp2, ytd_ei, ytd_pensionable, ytd_assessable,
	 *   td1_fed, td1_bc (null for the basic amount), extra_tax,
	 *   cpp_exempt, ei_exempt.
	 */
	public static function compute( $t, $in ) {
		$in += array(
			'gross' => 0, 'vacation_pct' => 0, 'contractor' => false,
			'ytd_cpp' => 0, 'ytd_cpp2' => 0, 'ytd_ei' => 0, 'ytd_pensionable' => 0, 'ytd_assessable' => 0,
			'td1_fed' => null, 'td1_bc' => null, 'extra_tax' => 0, 'cpp_exempt' => false, 'ei_exempt' => false,
		);
		$gross = (int) $in['gross'];
		$out = array(
			'gross' => $gross, 'vacation' => 0, 'total' => $gross,
			'cpp' => 0, 'cpp2' => 0, 'ei' => 0, 'fed' => 0, 'prov' => 0, 'tax' => 0, 'deductions' => 0, 'net' => $gross,
			'er_cpp' => 0, 'er_cpp2' => 0, 'er_ei' => 0, 'wcb' => 0, 'er_total' => 0, 'cost' => $gross, 'remit' => 0,
			'pensionable' => 0, 'insurable' => 0, 'assessable' => 0,
		);
		// A contractor is paid the gross and accounts for their own.
		if ( $in['contractor'] || $gross <= 0 ) return $out;

		$p = self::PERIODS;
		$vac = self::cents( self::r( $gross / 100 * $in['vacation_pct'] / 100 ) );
		$total = $gross + $vac;
		$pi = $total / 100;

		$cpp = 0.0; $cpp2 = 0.0;
		if ( ! $in['cpp_exempt'] ) {
			$ex = floor( $t['cpp_exemption'] / $p * 100 ) / 100;
			$cpp = max( 0, min( $t['cpp_max'] - $in['ytd_cpp'] / 100, self::r( $t['cpp_rate'] * ( $pi - $ex ) ) ) );
			$before = $in['ytd_pensionable'] / 100;
			$w = max( $before, $t['ympe'] );
			$cpp2 = max( 0, min( $t['cpp2_max'] - $in['ytd_cpp2'] / 100, self::r( ( $before + $pi - $w ) * $t['cpp2_rate'] ) ) );
		}
		$ei = 0.0;
		if ( ! $in['ei_exempt'] ) {
			$ei = max( 0, min( $t['ei_max'] - $in['ytd_ei'] / 100, self::r( $t['ei_rate'] * $pi ) ) );
		}

		// Annual taxable income, with the enhanced part of CPP taken off.
		$f5 = self::r( $cpp * ( ( $t['cpp_rate'] - $t['cpp_base'] ) / $t['cpp_rate'] ) + $cpp2 );
		$a = $p * ( $pi - $f5 );

		$base_cpp = min( $p * $cpp * ( $t['cpp_base'] / $t['cpp_rate'] ), $t['cpp_base_max'] );
		$base_ei = min( $p * $ei, $t['ei_max'] );

		$fed_low = $t['fed'][0][1];
		if ( null !== $in['td1_fed'] ) {
			$tc = $in['td1_fed'] / 100;
		} elseif ( $a <= $t['bpaf_from'] ) {
			$tc = $t['bpaf_max'];
		} elseif ( $a >= $t['bpaf_to'] ) {
			$tc = $t['bpaf_min'];
		} else {
			$tc = round( $t['bpaf_max'] - ( $a - $t['bpaf_from'] ) * ( ( $t['bpaf_max'] - $t['bpaf_min'] ) / ( $t['bpaf_to'] - $t['bpaf_from'] ) ) );
		}
		list( $rate, $k ) = self::bracket( $t['fed'], $a );
		$k4 = min( $fed_low * max( 0, $a ), $fed_low * $t['cea'] );
		$t1 = max( 0, $rate * $a - $k - $fed_low * $tc - $fed_low * ( $base_cpp + $base_ei ) - $k4 );

		$bc_low = $t['bc'][0][1];
		$tcp = null !== $in['td1_bc'] ? $in['td1_bc'] / 100 : $t['bc_bpa'];
		list( $v, $kp ) = self::bracket( $t['bc'], $a );
		$t4 = max( 0, $v * $a - $kp - $bc_low * $tcp - $bc_low * ( $base_cpp + $base_ei ) );
		// Nothing above the upper limit, even where the taper has not reached zero
		// (July 2026's $805 has not): the CRA's calculator does the same.
		$s = $a > $t['bc_reduction_to'] ? 0 : max( 0, $t['bc_reduction'] - max( 0, $a - $t['bc_reduction_from'] ) * $t['bc_reduction_rate'] );
		$t2 = max( 0, $t4 - min( $t4, $s ) );

		// Federal and provincial are each rounded to the cent, as the CRA calculator does.
		$fed_p  = self::r( $t1 / $p );
		$prov_p = self::r( $t2 / $p );
		$tax = $fed_p + $prov_p + $in['extra_tax'] / 100;

		$out['vacation'] = $vac;
		$out['total'] = $total;
		$out['cpp'] = self::cents( $cpp );
		$out['cpp2'] = self::cents( $cpp2 );
		$out['ei'] = self::cents( $ei );
		$out['tax'] = min( self::cents( $tax ), $total - $out['cpp'] - $out['cpp2'] - $out['ei'] );
		// Split for reference: the total is what is deducted and remitted.
		$out['fed'] = min( $out['tax'], self::cents( $fed_p ) );
		$out['prov'] = $out['tax'] - $out['fed'];
		$out['deductions'] = $out['cpp'] + $out['cpp2'] + $out['ei'] + $out['tax'];
		$out['net'] = $total - $out['deductions'];

		$out['pensionable'] = $in['cpp_exempt'] ? 0 : $total;
		$out['insurable'] = $in['ei_exempt'] ? 0 : $total;
		$out['assessable'] = max( 0, min( $total, self::cents( $t['wcb_max'] ) - $in['ytd_assessable'] ) );

		$out['er_cpp'] = $out['cpp'];
		$out['er_cpp2'] = $out['cpp2'];
		$out['er_ei'] = self::cents( self::r( $ei * $t['ei_employer'] ) );
		$out['wcb'] = self::cents( self::r( $out['assessable'] / 100 * $t['wcb_rate'] / 100 ) );
		$out['er_total'] = $out['er_cpp'] + $out['er_cpp2'] + $out['er_ei'] + $out['wcb'];
		$out['cost'] = $total + $out['er_total'];
		// What goes to the CRA. WorkSafeBC is paid separately.
		$out['remit'] = $out['deductions'] + $out['er_cpp'] + $out['er_cpp2'] + $out['er_ei'];
		return $out;
	}
}
