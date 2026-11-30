<?php
/**
 * After journeys.py: backdate the run's journeys past the 30-minute idle point, classify, and
 * compare with what each scenario should produce. JT_RUN=<run> wp eval-file check-run.php
 */
if ( 'production' === wp_get_environment_type() ) {
	exit( "staging only\n" );
}
global $wpdb;
$run = getenv( 'JT_RUN' );
$J   = ATS_WNS_Journey_Store::journeys();
$S   = ATS_WNS_Journey_Store::steps();
$like = '%jt-%-' . $wpdb->esc_like( $run );
$jids = $wpdb->get_col( $wpdb->prepare( "SELECT jid FROM {$J} WHERE utm LIKE %s", $like ) );
foreach ( $jids as $jid ) {
	$wpdb->query( $wpdb->prepare( "UPDATE {$J} SET last_at = DATE_SUB(last_at, INTERVAL 2 HOUR), started_at = DATE_SUB(started_at, INTERVAL 2 HOUR), classified_at = NULL WHERE jid = %s", $jid ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$S} SET at = DATE_SUB(at, INTERVAL 2 HOUR) WHERE jid = %s", $jid ) );
}
ATS_WNS_Journey_Classify::run( 5000 );
$want = array(
	'search'    => array( 'phone', 'visit', 'search_none' ),
	'ad'        => array( 'desktop', 'product', 'ad_bounce' ),
	'price'     => array( 'phone', 'product', 'product_price' ),
	'variation' => array( 'desktop', 'product', 'variation_no_add' ),
	'basket'    => array( 'phone', 'basket', 'basket_shipping|basket_idle' ),
	'coupon'    => array( 'desktop', 'basket', 'coupon_hunt' ),
	'coerror'   => array( 'desktop', 'checkout', 'checkout_error' ),
	'address'   => array( 'phone', 'checkout', 'left_address' ),
	'order'     => array( 'desktop', 'order', '' ),
);
$ok = 0;
$bad = 0;
$links = array();
foreach ( $want as $n => $w ) {
	$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$J} WHERE utm LIKE %s", '%jt-' . $n . '-' . $run ), ARRAY_A );
	if ( ! $r ) {
		echo "MISSING {$n}\n";
		$bad++;
		continue;
	}
	$good = $r['device'] === $w[0] && $r['stage'] === $w[1] && preg_match( '/^(' . $w[2] . ')$/', $r['reason'] );
	if ( 'ad' === $n ) {
		$good = $good && 'google-ads' === $r['source'] && 1 === (int) $r['is_ad'];
	}
	if ( 'order' === $n ) {
		$good = $good && 1 === (int) $r['ordered'];
	}
	$good ? $ok++ : $bad++;
	printf( "%s %-9s %-7s %-12s %-8s %-18s pages=%d steps=%d %s\n", $good ? 'OK  ' : 'FAIL', $n, $r['device'], $r['source'], $r['stage'], $r['reason'], $r['pages'], $r['steps'], substr( $r['reason_note'], 0, 60 ) );
	$links[] = $n . ':' . $r['jid'];
}
foreach ( array( 'declined', 'bot' ) as $n ) {
	$c = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$J} WHERE utm LIKE %s", '%jt-' . $n . '-' . $run ) );
	0 === $c ? $ok++ : $bad++;
	printf( "%s %-9s journeys recorded: %d (want 0)\n", 0 === $c ? 'OK  ' : 'FAIL', $n, $c );
}
// Nothing typed is stored: the names typed in the address test must not appear anywhere.
$typed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$S} WHERE detail LIKE '%Typedname%' OR detail LIKE '%ZZ99%' OR detail LIKE '%journey-test%' OR detail LIKE '%07700900123%'" );
0 === $typed ? $ok++ : $bad++;
printf( "%s typed values stored: %d (want 0)\n", 0 === $typed ? 'OK  ' : 'FAIL', $typed );
echo "run {$run}: {$ok} ok, {$bad} failed\nJT_SESSION=" . implode( ',', $links ) . "\n";
