<?php
/**
 * Microsoft Clarity. Loaded through the cookie banner's atsLoadDeferred(), which holds
 * clarity.ms until the visitor accepts analytics. Clarity is told the consent state with
 * its consentv2 call. Checkout and account forms are masked by wns.js.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Clarity {

	const OPTION = 'ats_wns_clarity_id';

	public static function id(): string {
		$id = (string) get_option( self::OPTION, '' );
		return preg_match( '/^[a-z0-9]{6,20}$/i', $id ) ? $id : '';
	}

	public static function init(): void {
		add_action( 'wp_footer', array( __CLASS__, 'print_loader' ), 99 );
	}

	public static function print_loader(): void {
		$id = self::id();
		if ( '' === $id || is_admin() || ( is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) ) {
			return;
		}
		?>
<script data-ats="atsWnsClarity">
(function (w) {
	if (typeof w.atsLoadDeferred !== 'function' || !w.atsConsent) return;
	w.clarity = w.clarity || function () { (w.clarity.q = w.clarity.q || []).push(arguments); };
	function tell() {
		var s = w.atsConsent.get();
		if (s) w.clarity('consentv2', { ad_Storage: s.m ? 'granted' : 'denied', analytics_Storage: s.a ? 'granted' : 'denied' });
	}
	tell();
	w.addEventListener('ats:consent', tell);
	w.atsLoadDeferred('https://www.clarity.ms/tag/' + <?php echo wp_json_encode( $id ); ?>);
})(window);
</script>
		<?php
	}
}
