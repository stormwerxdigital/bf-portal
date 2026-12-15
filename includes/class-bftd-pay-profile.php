<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A tutor's own terms, on their own record.
 *
 * Two rates and a classification. It sits on the WordPress user rather than
 * in a table of its own because that is where the person is: one place to
 * look, and it goes when they go.
 *
 * Only somebody who can approve pay can see this panel, and only they can
 * change it. A tutor able to edit their own rate is not a permission model,
 * and WordPress lets a user edit their own profile by default, so the check
 * is on the capability to approve pay and not on whose profile it is.
 */
class BFTD_Pay_Profile {

	public static function init() {
		add_action( 'show_user_profile', array( __CLASS__, 'panel' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'panel' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save' ) );
	}

	/**
	 * Is this somebody the practice pays?
	 *
	 * Staff who have been given terms. Not everyone with a staff capability:
	 * a manager who has never taught a lesson does not want an empty card
	 * with their name on it every fortnight, and a screen full of those is a
	 * screen where the tutor who has nothing this period stops standing out.
	 *
	 * Terms means somebody has opened their profile and answered the two
	 * questions. Until then they are staff who are not on the payroll, which
	 * is a real state and the one everybody starts in.
	 */
	public static function is_paid_staff( $user ) {
		$id = is_object( $user ) ? (int) $user->ID : (int) $user;
		if ( ! BFTD_Roles::is_staff( $id ) ) return false;
		if ( BFTD_Pay::NONE === BFTD_Pay::employment( $id ) ) return false;

		foreach ( array( BFTD_Pay::META_KIND, BFTD_Pay::META_SESSION, BFTD_Pay::META_DIAGNOSIS, BFTD_Pay::META_STARTED ) as $k ) {
			if ( '' !== trim( (string) get_user_meta( $id, $k, true ) ) ) return true;
		}
		return false;
	}

	public static function panel( $user ) {
		if ( ! BFTD_Pay::can_approve() ) return;
		// Any staff member, or nobody new could ever be put on the payroll
		// (1.227.6).
		if ( ! BFTD_Roles::is_staff( $user->ID ) ) return;

		$paid   = self::is_paid_staff( $user ) || BFTD_Pay::NONE === BFTD_Pay::employment( $user->ID );
		$kind   = $paid ? BFTD_Pay::employment( $user->ID ) : '';
		$began  = BFTD_Stat_Pay::started( $user->ID );
		$session = get_user_meta( $user->ID, BFTD_Pay::META_SESSION, true );
		$diag   = get_user_meta( $user->ID, BFTD_Pay::META_DIAGNOSIS, true );
		$train  = get_user_meta( $user->ID, BFTD_Pay::META_TRAINING, true );
		?>
		<h2>Pay</h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="bftd_pay_kind">Engaged as</label></th>
				<td>
					<select name="bftd_pay_kind" id="bftd_pay_kind">
						<?php if ( ! $paid ) : ?><option value="" selected>Not on the payroll yet</option><?php endif; ?>
						<?php foreach ( BFTD_Pay::employments() as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $kind, $k ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">
						Decides what comes off their pay. An employee has CPP, EI and income tax
						withheld and is paid vacation pay; a contractor is paid the gross and
						accounts for their own. This records a decision made elsewhere, on the
						facts of the working relationship, rather than making one.
					</p>
				</td>
			</tr>
			<tr>
				<th><label for="bftd_started_on">Started on</label></th>
				<td>
					<input type="date" id="bftd_started_on" name="bftd_started_on" value="<?php echo esc_attr( $began ); ?>">
					<p class="description">
						The Employment Standards Act asks for thirty calendar days of service before
						an employee qualifies for a statutory holiday. Left empty, no statutory
						holiday can be worked out for them and the time card says so rather than
						guessing.
					</p>
				</td>
			</tr>
			<tr>
				<th><label for="bftd_rate_session">Rate per session</label></th>
				<td>
					<input type="text" inputmode="decimal" class="regular-text" id="bftd_rate_session"
						name="bftd_rate_session" value="<?php echo esc_attr( self::shown( $session ) ); ?>" placeholder="<?php echo esc_attr( self::shown( get_option( BFTD_Pay::OPT_SESSION, '' ) ) ); ?>">
					<p class="description">Left empty, the practice default is used. Also what a cancelled or moved session pays, once approved.</p>
				</td>
			</tr>
			<tr>
				<th><label for="bftd_rate_diagnostic">Rate per reading diagnostic</label></th>
				<td>
					<input type="text" inputmode="decimal" class="regular-text" id="bftd_rate_diagnostic"
						name="bftd_rate_diagnostic" value="<?php echo esc_attr( self::shown( $diag ) ); ?>" placeholder="<?php echo esc_attr( self::shown( get_option( BFTD_Pay::OPT_DIAGNOSIS, '' ) ) ); ?>">
					<p class="description">Left empty, the practice default is used.</p>
				</td>
			</tr>
			<tr>
				<th><label for="bftd_rate_training">Training rate per hour</label></th>
				<td>
					<input type="text" inputmode="decimal" class="regular-text" id="bftd_rate_training"
						name="bftd_rate_training" value="<?php echo esc_attr( self::shown( $train ) ); ?>" placeholder="<?php echo esc_attr( self::shown( get_option( BFTD_Pay::OPT_TRAINING, '' ) ) ); ?>">
					<p class="description">Left empty, the practice default is used. Training hours are added on the Payroll screen.</p>
				</td>
			</tr>
			<?php self::payroll_rows( $user->ID ); ?>
		</table>
		<p class="description">
			Saving a rate also updates their entries that are still pending. Approved
			and declined entries keep their amount.
		</p>
		<?php
	}

	/** What the pay run needs to know about one person (1.228.0). */
	private static function payroll_rows( $uid ) {
		$money = array(
			BFTD_Payroll::META_TD1_FED => array( 'Federal TD1 total claim', 'Left empty, the basic personal amount. Fill in only if their TD1 claims something different.' ),
			BFTD_Payroll::META_TD1_BC  => array( 'BC TD1 total claim', 'Left empty, the BC basic personal amount.' ),
			BFTD_Payroll::META_EXTRA   => array( 'Extra tax to take off each pay', 'Only if they have asked for it.' ),
		);
		foreach ( $money as $key => $info ) : ?>
			<tr><th><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $info[0] ); ?></label></th>
				<td><input type="text" inputmode="decimal" class="regular-text" id="<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( self::shown( get_user_meta( $uid, $key, true ) ) ); ?>">
					<p class="description"><?php echo esc_html( $info[1] ); ?></p></td></tr>
		<?php endforeach;
		foreach ( array( BFTD_Payroll::META_CPP_OFF => 'Do not take CPP (under 18, 70 or over, or already collecting and opted out)', BFTD_Payroll::META_EI_OFF => 'Do not take EI (only if the CRA says their work is not insurable)' ) as $key => $label ) : ?>
			<tr><th>Exemption</th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( (bool) get_user_meta( $uid, $key, true ) ); ?>> <?php echo esc_html( $label ); ?></label></td></tr>
		<?php endforeach;
		$year = (int) substr( BFTD_Time::today(), 0, 4 );
		$o = BFTD_Payroll::opening( $uid, $year );
		?>
		<tr><th>Paid in <?php echo (int) $year; ?> before the portal did payroll</th>
			<td>
				<input type="hidden" name="bftd_opening_year" value="<?php echo (int) $year; ?>">
				<?php foreach ( self::opening_fields() as $k => $label ) : ?>
					<label style="display:inline-block;margin:0 10px 6px 0"><?php echo esc_html( $label ); ?><br>
						<input type="text" inputmode="decimal" class="small-text" style="width:110px" name="bftd_opening[<?php echo esc_attr( $k ); ?>]" value="<?php echo $o[ $k ] ? esc_attr( self::shown( $o[ $k ] ) ) : ''; ?>"></label>
				<?php endforeach; ?>
				<p class="description">From their last pay statement. Without these, the yearly CPP and EI limits and the T4 figures will not include that pay.</p>
			</td></tr>
		<?php
	}

	private static function opening_fields() {
		return array( 'total' => 'Total pay', 'cpp' => 'CPP', 'cpp2' => 'CPP2', 'ei' => 'EI', 'tax' => 'Income tax' );
	}

	private static function save_payroll( $user_id ) {
		foreach ( array( BFTD_Payroll::META_TD1_FED, BFTD_Payroll::META_TD1_BC, BFTD_Payroll::META_EXTRA ) as $key ) {
			if ( ! isset( $_POST[ $key ] ) ) continue;
			$raw = trim( (string) wp_unslash( $_POST[ $key ] ) );
			if ( '' === $raw ) delete_user_meta( $user_id, $key );
			else update_user_meta( $user_id, $key, (string) BFTD_Pay::cents( $raw ) );
		}
		// The checkboxes are only there when the panel was, which the year says.
		if ( ! isset( $_POST['bftd_opening_year'] ) ) return;
		foreach ( array( BFTD_Payroll::META_CPP_OFF, BFTD_Payroll::META_EI_OFF ) as $key ) {
			if ( ! empty( $_POST[ $key ] ) ) update_user_meta( $user_id, $key, '1' );
			else delete_user_meta( $user_id, $key );
		}

		$year = (int) $_POST['bftd_opening_year'];
		$posted = isset( $_POST['bftd_opening'] ) ? (array) wp_unslash( $_POST['bftd_opening'] ) : array();
		$v = array();
		foreach ( array_keys( self::opening_fields() ) as $k ) $v[ $k ] = BFTD_Pay::cents( $posted[ $k ] ?? '' );
		$all = get_user_meta( $user_id, BFTD_Payroll::META_OPENING, true );
		$all = is_array( $all ) ? $all : array();
		if ( ! array_filter( $v ) ) {
			unset( $all[ $year ] );
		} else {
			$er_ei = (int) round( $v['ei'] * 1.4 );
			$deductions = $v['cpp'] + $v['cpp2'] + $v['ei'] + $v['tax'];
			$er = $v['cpp'] + $v['cpp2'] + $er_ei;
			$all[ $year ] = $v + array(
				'gross' => $v['total'], 'deductions' => $deductions, 'net' => $v['total'] - $deductions,
				'er_cpp' => $v['cpp'], 'er_cpp2' => $v['cpp2'], 'er_ei' => $er_ei, 'er_total' => $er,
				'cost' => $v['total'] + $er, 'remit' => $deductions + $er,
				'pensionable' => $v['total'], 'insurable' => $v['total'], 'assessable' => $v['total'],
			);
		}
		update_user_meta( $user_id, BFTD_Payroll::META_OPENING, $all );
	}

	/** Cents in the database, dollars in the box. */
	private static function shown( $cents ) {
		$cents = trim( (string) $cents );
		return ( '' === $cents ) ? '' : number_format( ( (int) $cents ) / 100, 2, '.', '' );
	}

	public static function save( $user_id ) {
		if ( ! BFTD_Pay::can_approve() ) return;
		if ( ! current_user_can( 'edit_user', $user_id ) ) return;

		if ( isset( $_POST['bftd_pay_kind'] ) ) {
			$kind = sanitize_key( wp_unslash( $_POST['bftd_pay_kind'] ) );
			if ( array_key_exists( $kind, BFTD_Pay::employments() ) ) {
				update_user_meta( $user_id, BFTD_Pay::META_KIND, $kind );
				if ( BFTD_Pay::NONE === $kind ) BFTD_Pay::withdraw_tutor( $user_id );
			}
		}

		if ( isset( $_POST['bftd_started_on'] ) ) {
			$began = sanitize_text_field( wp_unslash( $_POST['bftd_started_on'] ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $began ) ) {
				update_user_meta( $user_id, BFTD_Pay::META_STARTED, $began );
			} elseif ( '' === $began ) {
				delete_user_meta( $user_id, BFTD_Pay::META_STARTED );
			}
		}

		foreach ( array( 'bftd_rate_session' => BFTD_Pay::META_SESSION, 'bftd_rate_diagnostic' => BFTD_Pay::META_DIAGNOSIS, 'bftd_rate_training' => BFTD_Pay::META_TRAINING ) as $field => $meta ) {
			if ( ! isset( $_POST[ $field ] ) ) continue;
			$raw = trim( (string) wp_unslash( $_POST[ $field ] ) );
			if ( '' === $raw ) { delete_user_meta( $user_id, $meta ); continue; }
			// Cents, as an integer. Holding "75.00" and converting it on
			// every read invites one of those reads to use a float, and one
			// place doing that is a cent a session for as long as nobody
			// checks.
			update_user_meta( $user_id, $meta, (string) BFTD_Pay::cents( $raw ) );
		}

		self::save_payroll( $user_id );
		BFTD_Pay::reprice_pending( $user_id );
	}
}
