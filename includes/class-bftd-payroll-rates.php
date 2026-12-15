<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Every figure a pay run depends on (Karl, 1.228.0).
 *
 * The tax and contribution figures are dated: each set applies to pay dates
 * from its own date until the next one starts, so a change in January or
 * July is added beside the old one and past pay is never recalculated. The
 * defaults come from the CRA (T4127 and T4032-BC) and can all be changed
 * under Settings, Payroll. The CRA is the authority, not this file.
 */
class BFTD_Payroll_Rates {

	const OPT_TABLES   = 'bftd_payroll_tables';
	const OPT_BUSINESS = 'bftd_payroll_business';

	/** The figures shipped with the plugin, by the first pay date each applies to. */
	public static function defaults() {
		return array(
			// July to December 2026: T4032-BC July 2026, with British
			// Columbia's prorated 6.14% and $805 reduction.
			'2026-07-01' => array(
				'cpp_rate' => 0.0595, 'cpp_base' => 0.0495, 'cpp_max' => 4230.45, 'cpp_base_max' => 3519.45,
				'cpp_exemption' => 3500, 'ympe' => 74600,
				'cpp2_rate' => 0.04, 'cpp2_max' => 416, 'yampe' => 85000,
				'ei_rate' => 0.0163, 'ei_max' => 1123.07, 'ei_mie' => 68900, 'ei_employer' => 1.4,
				'fed' => array( array( 0, 0.14, 0 ), array( 58523, 0.205, 3804 ), array( 117045, 0.26, 10241 ), array( 181440, 0.29, 15685 ), array( 258482, 0.33, 26024 ) ),
				'bpaf_max' => 16452, 'bpaf_min' => 14829, 'bpaf_from' => 181440, 'bpaf_to' => 258482, 'cea' => 1501,
				'bc' => array( array( 0, 0.0614, 0 ), array( 50363, 0.077, 786 ), array( 100728, 0.105, 3606 ), array( 115648, 0.1229, 5676 ), array( 140430, 0.147, 9061 ), array( 190405, 0.168, 13059 ), array( 265545, 0.205, 22884 ) ),
				'bc_bpa' => 13216, 'bc_reduction' => 805, 'bc_reduction_from' => 25570, 'bc_reduction_to' => 44952, 'bc_reduction_rate' => 0.0356,
				// WorkSafeBC Supplementary Education (765009) base rates, per $100.
				'wcb_rate' => 0.28, 'wcb_max' => 127500,
			),
			// 2027: T4127, 124th edition, effective 1 January 2027.
			'2027-01-01' => array(
				'cpp_rate' => 0.0575, 'cpp_base' => 0.0475, 'cpp_max' => 4209.00, 'cpp_base_max' => 3477.00,
				'cpp_exemption' => 3500, 'ympe' => 76700,
				'cpp2_rate' => 0.04, 'cpp2_max' => 428, 'yampe' => 87400,
				'ei_rate' => 0.0164, 'ei_max' => 1161.12, 'ei_mie' => 70800, 'ei_employer' => 1.4,
				'fed' => array( array( 0, 0.14, 0 ), array( 60044, 0.205, 3903 ), array( 120088, 0.26, 10508 ), array( 186157, 0.29, 16092 ), array( 265203, 0.33, 26701 ) ),
				'bpaf_max' => 16879, 'bpaf_min' => 15214, 'bpaf_from' => 186157, 'bpaf_to' => 265203, 'cea' => 1540,
				'bc' => array( array( 0, 0.056, 0 ), array( 50363, 0.077, 1058 ), array( 100728, 0.105, 3878 ), array( 115648, 0.1229, 5948 ), array( 140430, 0.147, 9332 ), array( 190405, 0.168, 13331 ), array( 265545, 0.205, 23156 ) ),
				'bc_bpa' => 13216, 'bc_reduction' => 690, 'bc_reduction_from' => 25570, 'bc_reduction_to' => 44952, 'bc_reduction_rate' => 0.0356,
				'wcb_rate' => 0.26, 'wcb_max' => 130800,
			),
		);
	}

	/** The figures in use: what was saved over what shipped, oldest first. */
	public static function tables() {
		$saved = get_option( self::OPT_TABLES, array() );
		$all   = self::defaults();
		foreach ( is_array( $saved ) ? $saved : array() as $from => $t ) {
			$all[ $from ] = array_merge( isset( $all[ $from ] ) ? $all[ $from ] : array(), (array) $t );
		}
		ksort( $all );
		return $all;
	}

	/** The set that applies to a pay date, with the date it started, or null before the first. */
	public static function for_date( $ymd ) {
		$found = null;
		foreach ( self::tables() as $from => $t ) {
			if ( $from <= (string) $ymd ) $found = $t + array( 'from' => $from );
		}
		return $found;
	}

	public static function business() {
		$saved = get_option( self::OPT_BUSINESS, array() );
		return array_merge( array(
			'name'      => 'Brilliant Futures Tutoring',
			'address'   => '',
			'account'   => '',
			'vacation'  => 4,   // percent of pay, under five years
			'vacation5' => 6,   // percent from the fifth anniversary
			'remit'     => 'monthly',
		), is_array( $saved ) ? $saved : array() );
	}

	public static function remit_kinds() {
		return array(
			'monthly'   => 'Monthly, due the 15th of the next month (regular remitter)',
			'quarterly' => 'Quarterly, due 15 April, July, October and January',
			'twice'     => 'Twice a month, due the 25th and the 10th',
		);
	}

	/** When the CRA wants what was deducted on a given pay date. */
	public static function due_date( $pay_date ) {
		$y = (int) substr( $pay_date, 0, 4 );
		$m = (int) substr( $pay_date, 5, 2 );
		$d = (int) substr( $pay_date, 8, 2 );
		$kind = self::business()['remit'];

		if ( 'twice' === $kind && $d <= 15 ) return sprintf( '%04d-%02d-25', $y, $m );

		if ( 'quarterly' === $kind ) $m = 3 * (int) ceil( $m / 3 );
		$m++;
		if ( $m > 12 ) { $m -= 12; $y++; }
		return sprintf( '%04d-%02d-%s', $y, $m, 'twice' === $kind ? '10' : '15' );
	}

	/* ------------------------------------------------------------------ */
	/* The Settings tab                                                    */
	/* ------------------------------------------------------------------ */

	/** Label and kind of each editable figure: money, rate (a percent on screen) or number. */
	private static function fields() {
		return array(
			'Canada Pension Plan' => array(
				'cpp_rate'      => array( 'CPP rate', 'rate' ),
				'cpp_base'      => array( 'Base part of the rate (for tax credits)', 'rate' ),
				'cpp_max'       => array( 'CPP maximum for the year', 'money' ),
				'cpp_base_max'  => array( 'Base part of the maximum', 'money' ),
				'cpp_exemption' => array( 'Basic exemption for the year', 'money' ),
				'ympe'          => array( 'Maximum pensionable earnings', 'money' ),
				'cpp2_rate'     => array( 'CPP2 rate', 'rate' ),
				'cpp2_max'      => array( 'CPP2 maximum for the year', 'money' ),
				'yampe'         => array( 'CPP2 upper earnings limit', 'money' ),
			),
			'Employment Insurance' => array(
				'ei_rate'     => array( 'EI rate', 'rate' ),
				'ei_max'      => array( 'EI maximum for the year', 'money' ),
				'ei_mie'      => array( 'Maximum insurable earnings', 'money' ),
				'ei_employer' => array( 'Employer pays this many times the employee premium', 'number' ),
			),
			'Federal income tax' => array(
				'bpaf_max'  => array( 'Basic personal amount', 'money' ),
				'bpaf_min'  => array( 'Basic personal amount at high income', 'money' ),
				'bpaf_from' => array( 'It starts to shrink at this income', 'money' ),
				'bpaf_to'   => array( 'It stops shrinking at this income', 'money' ),
				'cea'       => array( 'Canada employment amount', 'money' ),
			),
			'British Columbia income tax' => array(
				'bc_bpa'            => array( 'Basic personal amount', 'money' ),
				'bc_reduction'      => array( 'Tax reduction', 'money' ),
				'bc_reduction_from' => array( 'The reduction shrinks above this income', 'money' ),
				'bc_reduction_to'   => array( 'No reduction above this income', 'money' ),
				'bc_reduction_rate' => array( 'By this much of income above it', 'rate' ),
			),
			'WorkSafeBC' => array(
				'wcb_rate' => array( 'Premium per $100 of pay (Supplementary Education 765009; your rate letter may differ)', 'number' ),
				'wcb_max'  => array( 'Maximum assessable earnings per person', 'money' ),
			),
		);
	}

	private static function shown( $v, $kind ) {
		if ( 'rate' === $kind ) return rtrim( rtrim( number_format( $v * 100, 4, '.', '' ), '0' ), '.' );
		return (string) $v;
	}

	public static function read( $raw, $kind ) {
		$n = (float) str_replace( array( '$', ',', '%', ' ' ), '', (string) $raw );
		return 'rate' === $kind ? round( $n / 100, 6 ) : $n;
	}

	private static function bracket_text( $rows ) {
		$out = array();
		foreach ( $rows as $r ) $out[] = $r[0] . ', ' . self::shown( $r[1], 'rate' ) . ', ' . $r[2];
		return implode( "\n", $out );
	}

	/** "from, rate %, constant" per line. Empty or unreadable gives null, and nothing changes. */
	public static function read_brackets( $text ) {
		$rows = array();
		foreach ( preg_split( '/[\r\n]+/', trim( (string) $text ) ) as $line ) {
			$p = preg_split( '/[\s,;]+/', trim( str_replace( array( '$', '%' ), '', $line ) ) );
			if ( 3 !== count( $p ) || ! is_numeric( $p[0] ) || ! is_numeric( $p[1] ) || ! is_numeric( $p[2] ) ) return null;
			$rows[] = array( (float) $p[0], round( $p[1] / 100, 6 ), (float) $p[2] );
		}
		return $rows ? $rows : null;
	}

	private static function asked_table() {
		$tables = self::tables();
		$key = isset( $_REQUEST['rates_from'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['rates_from'] ) ) : '';
		if ( isset( $tables[ $key ] ) ) return $key;
		$now = self::for_date( BFTD_Time::today() );
		return $now ? $now['from'] : (string) array_key_first( $tables );
	}

	public static function tab() {
		$b = self::business();
		$key = self::asked_table();
		$tables = self::tables();
		$t = $tables[ $key ];
		$text = array(
			'name'      => 'Employer name on pay stubs',
			'address'   => 'Employer address on pay stubs',
			'account'   => 'CRA payroll account number',
			'vacation'  => 'Vacation pay under five years, % of pay (paid each period)',
			'vacation5' => 'Vacation pay from five years, % of pay',
		);
		?>
		<h2>Your business</h2>
		<table class="form-table" role="presentation">
			<?php foreach ( $text as $f => $label ) : ?>
				<tr><th scope="row"><label for="pr_<?php echo esc_attr( $f ); ?>"><?php echo esc_html( $label ); ?></label></th>
					<td><input type="text" class="regular-text" id="pr_<?php echo esc_attr( $f ); ?>" name="pr_<?php echo esc_attr( $f ); ?>" value="<?php echo esc_attr( $b[ $f ] ); ?>"></td></tr>
			<?php endforeach; ?>
			<tr><th scope="row"><label for="pr_remit">How often you pay the CRA</label></th>
				<td><select id="pr_remit" name="pr_remit">
					<?php foreach ( self::remit_kinds() as $k => $label ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $b['remit'], $k ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></td></tr>
		</table>

		<h2>Tax and contribution figures</h2>
		<p class="description">
			Each set applies to pay dates from its own date until the next set starts.
			Pay runs already finalized keep the figures they were made with. Check these
			against the CRA's payroll deductions calculator whenever the CRA publishes new ones.
		</p>
		<p>
			<?php foreach ( array_keys( $tables ) as $from ) : ?>
				<a class="button <?php echo $from === $key ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'bftd-settings', 'tab' => 'payroll', 'rates_from' => $from ), admin_url( 'admin.php' ) ) ); ?>">From <?php echo esc_html( BFTD_Time::day( $from, 'j M Y' ) ); ?></a>
			<?php endforeach; ?>
		</p>
		<input type="hidden" name="rates_from" value="<?php echo esc_attr( $key ); ?>">
		<?php foreach ( self::fields() as $heading => $set ) : ?>
			<h3><?php echo esc_html( $heading ); ?></h3>
			<table class="form-table" role="presentation">
				<?php foreach ( $set as $f => $info ) : ?>
					<tr><th scope="row"><label for="pr_<?php echo esc_attr( $f ); ?>"><?php echo esc_html( $info[0] ); ?></label></th>
						<td><input type="text" inputmode="decimal" class="regular-text" id="pr_<?php echo esc_attr( $f ); ?>" name="pr[<?php echo esc_attr( $f ); ?>]" value="<?php echo esc_attr( self::shown( $t[ $f ], $info[1] ) ); ?>"><?php echo 'rate' === $info[1] ? ' %' : ''; ?></td></tr>
				<?php endforeach; ?>
				<?php $br = 'Federal income tax' === $heading ? 'fed' : ( 'British Columbia income tax' === $heading ? 'bc' : '' ); ?>
				<?php if ( $br ) : ?>
					<tr><th scope="row"><label for="pr_<?php echo esc_attr( $br ); ?>">Brackets</label></th>
						<td><textarea id="pr_<?php echo esc_attr( $br ); ?>" name="pr_brackets[<?php echo esc_attr( $br ); ?>]" rows="8" class="regular-text"><?php echo esc_textarea( self::bracket_text( $t[ $br ] ) ); ?></textarea>
						<p class="description">One per line: income from, rate %, constant.</p></td></tr>
				<?php endif; ?>
			</table>
		<?php endforeach; ?>

		<h3>A new set of figures</h3>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="pr_new_from">Starts on pay date</label></th>
				<td><input type="date" id="pr_new_from" name="pr_new_from">
				<p class="description">Fill this in and save to add a set, starting as a copy of the one above. Then change the figures on it.</p></td></tr>
		</table>
		<?php
	}

	public static function save() {
		$b = self::business();
		foreach ( array( 'name', 'address', 'account' ) as $f ) {
			if ( isset( $_POST[ 'pr_' . $f ] ) ) $b[ $f ] = sanitize_text_field( wp_unslash( $_POST[ 'pr_' . $f ] ) );
		}
		foreach ( array( 'vacation', 'vacation5' ) as $f ) {
			if ( isset( $_POST[ 'pr_' . $f ] ) ) $b[ $f ] = max( 0, self::read( wp_unslash( $_POST[ 'pr_' . $f ] ), 'number' ) );
		}
		$remit = isset( $_POST['pr_remit'] ) ? sanitize_key( wp_unslash( $_POST['pr_remit'] ) ) : '';
		if ( isset( self::remit_kinds()[ $remit ] ) ) $b['remit'] = $remit;
		update_option( self::OPT_BUSINESS, $b, false );

		$tables = self::tables();
		$key = isset( $_POST['rates_from'] ) ? sanitize_text_field( wp_unslash( $_POST['rates_from'] ) ) : '';
		if ( ! isset( $tables[ $key ] ) ) return;
		$t = $tables[ $key ];
		$posted = isset( $_POST['pr'] ) ? (array) wp_unslash( $_POST['pr'] ) : array();
		foreach ( self::fields() as $set ) {
			foreach ( $set as $f => $info ) {
				if ( ! isset( $posted[ $f ] ) || '' === trim( (string) $posted[ $f ] ) ) continue;
				// An untouched box must not become a change through rounding.
				if ( trim( (string) $posted[ $f ] ) === self::shown( $t[ $f ], $info[1] ) ) continue;
				$t[ $f ] = self::read( $posted[ $f ], $info[1] );
			}
		}
		$br = isset( $_POST['pr_brackets'] ) ? (array) wp_unslash( $_POST['pr_brackets'] ) : array();
		foreach ( array( 'fed', 'bc' ) as $f ) {
			$text = isset( $br[ $f ] ) ? str_replace( "\r", '', trim( (string) $br[ $f ] ) ) : '';
			if ( $text === self::bracket_text( $t[ $f ] ) ) continue;
			$rows = self::read_brackets( $text );
			if ( $rows ) $t[ $f ] = $rows;
		}

		$saved = get_option( self::OPT_TABLES, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$changed = $t !== $tables[ $key ];
		if ( $changed ) $saved[ $key ] = $t;

		$new = isset( $_POST['pr_new_from'] ) ? sanitize_text_field( wp_unslash( $_POST['pr_new_from'] ) ) : '';
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $new ) && ! isset( $tables[ $new ] ) ) { $saved[ $new ] = $t; $changed = true; }

		if ( $changed ) {
			update_option( self::OPT_TABLES, $saved, false );
			BFTD_Audit::log( 'settings_updated', array( 'summary' => 'Payroll tax figures were changed.' ) );
		}
	}
}
