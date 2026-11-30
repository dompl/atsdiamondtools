<?php
/**
 * Visitor journeys: automated checks. Run on staging only:
 *   wp eval-file /var/www/vhosts/rfsdev.co.uk/private/ats-journey-tests/journey-tests.php 2>/dev/null
 * Uses its own fake journey ids (prefix ffff) and removes them at the end.
 */
if ( 'production' === wp_get_environment_type() ) {
	exit( "Refusing to run on production\n" );
}
$GLOBALS["jt_pass"] = 0;
$GLOBALS["jt_fail"] = 0;
function jt_ok( $cond, $name ) {

	if ( $cond ) {
		$GLOBALS["jt_pass"]++;
	} else {
		$GLOBALS["jt_fail"]++;
		echo "FAIL: {$name}\n";
	}
}
function jt_s( $ev, $kind = '', $path = '/', $detail = '', $value = null, $t = 0 ) {
	return array( 'ev' => $ev, 'kind' => $kind, 'path' => $path, 'detail' => $detail, 'value' => $value, 'at' => gmdate( 'Y-m-d H:i:s', 1700000000 + $t ) );
}
function jt_c( array $steps, array $j = array() ) {
	return ATS_WNS_Journey_Classify::classify( $j + array( 'is_ad' => 0, 'landing' => '/', 'ordered' => 0 ), $steps );
}

/* ---------- 1. classifier: every reason ---------- */
$P  = '/product/x/';
$cases = array(
	'bounce'            => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'leave', '', '/', '', 4, 4 ) ), array(), 'visit' ),
	'browse_no_product' => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'category', '/c/', '', null, 9 ), jt_s( 'leave', '', '/c/', '', 30, 40 ) ), array(), 'visit' ),
	'search_none'       => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'search', '/', 'zzz', 0, 5 ) ), array(), 'visit' ),
	'search_none(live)' => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'search', 'live', '/', 'zzz', 0, 3 ), jt_s( 'pv', 'page', '/about/', '', null, 20 ) ), array(), 'visit' ),
	'ad_bounce'         => array( array( jt_s( 'pv', 'product', $P, 'Blade', 50 ), jt_s( 'leave', '', $P, '', 8, 8 ) ), array( 'is_ad' => 1 ), 'product' ),
	'product_glance'    => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'Blade', 50, 5 ), jt_s( 'leave', '', $P, '', 8, 13 ) ), array(), 'product' ),
	'product_price'     => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'Blade', 50, 5 ), jt_s( 'leave', '', $P, '', 45, 50 ) ), array(), 'product' ),
	'variation_no_add'  => array( array( jt_s( 'pv', 'product', $P, 'Blade', 50 ), jt_s( 'var', '', $P, '230mm', 60, 10 ), jt_s( 'pv', 'home', '/', '', null, 30 ) ), array(), 'product' ),
	'slow_page'         => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'Blade', 50, 5 ), jt_s( 'slow', '', $P, '', 7200, 12 ), jt_s( 'leave', '', $P, '', 9, 14 ) ), array(), 'product' ),
	'js_error'          => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'Blade', 50, 5 ), jt_s( 'jserr', '', $P, 'x is undefined @ a.js:1', null, 6 ) ), array(), 'product' ),
	'frustration'       => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'Blade', 50, 5 ), jt_s( 'rage', '', $P, 'div.gallery', null, 9 ) ), array(), 'product' ),
	'popup_exit'        => array( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'Blade', 50, 5 ), jt_s( 'popup_show', '', $P, 'ats-bf', null, 8 ) ), array(), 'product' ),
	'basket_idle'       => array( array( jt_s( 'pv', 'product', $P, 'Blade', 50 ), jt_s( 'cart_add', '', $P, 'Blade', 50, 10 ), jt_s( 'pv', 'home', '/', '', null, 20 ) ), array(), 'basket' ),
	'basket_shipping'   => array( array( jt_s( 'pv', 'product', $P, 'Blade', 50 ), jt_s( 'cart_add', '', $P, 'Blade', 50, 10 ), jt_s( 'pv', 'cart', '/basket/', '', null, 20 ), jt_s( 'ship', 'cart', '/basket/', 'Tracked 48', 4.99, 21 ) ), array(), 'basket' ),
	'basket_removed'    => array( array( jt_s( 'pv', 'product', $P, 'Blade', 50 ), jt_s( 'cart_add', '', $P, 'Blade', 50, 10 ), jt_s( 'pv', 'cart', '/basket/', '', null, 20 ), jt_s( 'cart_remove', '', '/basket/', 'Blade', 0, 25 ) ), array(), 'basket' ),
	'coupon_hunt'       => array( array( jt_s( 'pv', 'product', $P, 'Blade', 50 ), jt_s( 'cart_add', '', $P, 'Blade', 50, 10 ), jt_s( 'pv', 'cart', '/basket/', '', null, 20 ), jt_s( 'coupon_fail', '', '/basket/', 'save20', null, 25 ) ), array(), 'basket' ),
	'checkout_idle'     => array( array( jt_s( 'cart_add', '', $P, 'Blade', 50 ), jt_s( 'checkout', '', '/checkout/', '', 50, 10 ), jt_s( 'pv', 'checkout', '/checkout/', '', null, 10 ) ), array(), 'checkout' ),
	'checkout_shipping' => array( array( jt_s( 'cart_add', '', $P, 'Blade', 50 ), jt_s( 'pv', 'checkout', '/checkout/', '', null, 10 ), jt_s( 'ship', 'checkout', '/checkout/', 'Special Delivery', 14.5, 12 ) ), array(), 'checkout' ),
	'left_address'      => array( array( jt_s( 'cart_add', '', $P, 'Blade', 50 ), jt_s( 'pv', 'checkout', '/checkout/', '', null, 10 ), jt_s( 'fields', '', '/checkout/', 'billing_first_name,billing_postcode', null, 40 ), jt_s( 'field_last', '', '/checkout/', 'billing_postcode', 40, 40 ) ), array(), 'checkout' ),
	'left_card'         => array( array( jt_s( 'cart_add', '', $P, 'Blade', 50 ), jt_s( 'pv', 'checkout', '/checkout/', '', null, 10 ), jt_s( 'field_last', '', '/checkout/', 'card_details', 60, 70 ) ), array(), 'checkout' ),
	'checkout_error'    => array( array( jt_s( 'cart_add', '', $P, 'Blade', 50 ), jt_s( 'pv', 'checkout', '/checkout/', '', null, 10 ), jt_s( 'co_error', 'postcode', '/checkout/', 'Please enter a valid postcode', null, 30 ) ), array(), 'checkout' ),
	'payment_failed'    => array( array( jt_s( 'cart_add', '', $P, 'Blade', 50 ), jt_s( 'pv', 'checkout', '/checkout/', '', null, 10 ), jt_s( 'place', '', '/checkout/', 'stripe', 60, 40 ), jt_s( 'pay_failed', '', '/checkout/', 'card declined', null, 45 ) ), array(), 'checkout' ),
);
foreach ( $cases as $want => $c ) {
	list( $reached, $stage, $reason ) = jt_c( $c[0], $c[1] );
	$w = preg_replace( '/\(.*$/', '', $want );
	jt_ok( $reason === $w && $stage === $c[2], "classify {$want}: got {$stage}/{$reason}" );
}
$r = jt_c( array( jt_s( 'cart_add', '', '/p/', 'B', 50 ), jt_s( 'pv', 'checkout', '/checkout/' ), jt_s( 'pay_error', 'terms', '/checkout/', 'Please tick the box', null, 9 ) ) );
jt_ok( 'checkout_error' === $r[2], 'terms message in payment box is a checkout error: ' . $r[2] );
$r = jt_c( array( jt_s( 'cart_add', '', '/p/', 'B', 50 ), jt_s( 'pv', 'checkout', '/checkout/' ), jt_s( 'pay_error', 'card', '/checkout/', 'Your card was declined.', null, 9 ) ) );
jt_ok( 'payment_failed' === $r[2], 'card message in payment box is payment_failed: ' . $r[2] );
// Order wins over everything; closing a pop-up and staying >10s is not a pop-up exit.
$r = jt_c( array( jt_s( 'cart_add', '', $P, 'B', 50 ), jt_s( 'pv', 'checkout', '/checkout/' ), jt_s( 'order', '', '/checkout/', '', 60, 40 ) ) );
jt_ok( 4 === $r[0] && 'order' === $r[1] && '' === (string) $r[2], 'classify ordered: ' . implode( '/', $r ) );
$r = jt_c( array( jt_s( 'pv', 'home', '/' ), jt_s( 'pv', 'product', $P, 'B', 50, 5 ), jt_s( 'popup_show', '', $P, 'ats-bf', null, 6 ), jt_s( 'popup_close', '', $P, 'ats-bf', null, 7 ), jt_s( 'leave', '', $P, '', 40, 45 ) ) );
jt_ok( 'popup_exit' !== $r[2], 'popup closed then stayed is not popup_exit: ' . $r[2] );
foreach ( ATS_WNS_Journey_Classify::reasons() as $k => $v ) {
	jt_ok( '' !== $v[0] && '' !== $v[1], "reason {$k} has label+fix" );
}

/* ---------- 2. error types and sources ---------- */
$et = array(
	'Billing Postcode is not a valid postcode / ZIP.' => 'postcode',
	'Please read and accept the terms and conditions to proceed with your order.' => 'terms',
	'Coupon "abc" does not exist!' => 'coupon',
	'Billing Email address is a required field.' => 'email',
	'Your card has expired.' => 'card',
	'Sorry, your session has expired.' => 'session',
	'Billing Phone is not a valid phone number.' => 'phone',
	'Billing First name is a required field.' => 'required',
);
foreach ( $et as $msg => $want ) {
	jt_ok( ATS_WNS_Journey_Store::error_type( $msg ) === $want, "error_type {$want}: got " . ATS_WNS_Journey_Store::error_type( $msg ) );
}
$src = array(
	array( array( 'www.google.com', array( '', '', '' ), true, false ), 'google-ads', 1 ),
	array( array( 'www.google.co.uk', array( '', '', '' ), false, false ), 'google', 0 ),
	array( array( 'l.facebook.com', array(), false, true ), 'facebook', 0 ),
	array( array( '', array( 's' => 'facebook', 'm' => 'paid_social' ), false, false ), 'facebook', 1 ),
	array( array( '', array( '', '', '' ), false, false ), 'direct', 0 ),
	array( array( 'chatgpt.com', array( '', '', '' ), false, false ), 'ai', 0 ),
	array( array( 'www.bing.com', array( '', '', '' ), false, false ), 'other-search', 0 ),
	array( array( '', array( 's' => 'brevo', 'm' => 'email', 'c' => 'bf' ), false, false ), 'email', 0 ),
);
foreach ( $src as $c ) {
	$r = ATS_WNS_Journey_Store::classify_source( ...$c[0] );
	jt_ok( $r[0] === $c[1] && (int) $r[1] === $c[2], "source {$c[1]}: got " . implode( '/', $r ) );
}

/* ---------- 3. beacon handler: consent, cookie, bot, sanitising ---------- */
global $wpdb;
$J   = ATS_WNS_Journey_Store::journeys();
$S   = ATS_WNS_Journey_Store::steps();
$jid = 'ffff' . substr( md5( (string) microtime( true ) ), 0, 12 );
$now = round( microtime( true ) * 1000 );
$body = wp_json_encode( array(
	'j' => $jid,
	'n' => $now,
	's' => array( 'lp' => '/product/x/?ref=abc', 'ref' => 'www.google.co.uk', 'us' => '', 'um' => '', 'uc' => '', 'gc' => 1, 'fb' => 0 ),
	'e' => array(
		array( 'pv', 'product', '/product/x/', 'Blade', 50, $now - 5000 ),
		array( 'nope', '', '/', 'x', null, $now ),
		array( 'leave', '', '/product/x/', 'scroll 40%', 5, $now ),
	),
) );
wp_set_current_user( 0 );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';
$_SERVER['REMOTE_ADDR']     = '203.0.113.' . wp_rand( 1, 250 );
unset( $_COOKIE['ats_consent'] );
$_COOKIE['ats_jid'] = $jid;
jt_ok( 0 === ATS_WNS_Journey::handle( $body ), 'no consent cookie: nothing saved' );
$_COOKIE['ats_consent'] = rawurlencode( wp_json_encode( array( 'v' => 1, 'a' => 0, 'm' => 0, 't' => time() ) ) );
jt_ok( 0 === ATS_WNS_Journey::handle( $body ), 'analytics declined: nothing saved' );
$_COOKIE['ats_consent'] = rawurlencode( wp_json_encode( array( 'v' => 1, 'a' => 1, 'm' => 0, 't' => time() ) ) );
$_COOKIE['ats_jid'] = 'ffff000000000000';
jt_ok( 0 === ATS_WNS_Journey::handle( $body ), 'cookie mismatch: nothing saved' );
$_COOKIE['ats_jid'] = $jid;
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1)';
jt_ok( 0 === ATS_WNS_Journey::handle( $body ), 'bot: nothing saved' );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';
jt_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$J} WHERE jid=%s", $jid ) ), 'no journey row after refusals' );
$saved = ATS_WNS_Journey::handle( $body );
jt_ok( 2 === $saved, "consenting visitor: 2 valid steps saved (got {$saved}), unknown event dropped" );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$J} WHERE jid=%s", $jid ), ARRAY_A );
jt_ok( $row && 'phone' === $row['device'] && 'google-ads' === $row['source'] && 1 === (int) $row['is_ad'], 'journey row: phone, google-ads: ' . ( $row ? $row['device'] . '/' . $row['source'] : 'none' ) );
jt_ok( $row && '/product/x/' === $row['landing'], 'landing page has no query string: ' . ( $row['landing'] ?? '' ) );
jt_ok( $row && 1 === (int) $row['pages'], 'pages counted' );
$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$J}" );
jt_ok( ! array_intersect( $cols, array( 'ip', 'email', 'name', 'user_id', 'ua' ) ), 'no IP/email/name/user columns' );
$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admin[0] );
jt_ok( 0 === ATS_WNS_Journey::handle( $body ), 'staff: nothing saved' );
wp_set_current_user( 0 );
jt_ok( 0 === ATS_WNS_Journey::handle( str_repeat( 'x', 70000 ) ), 'oversized body refused' );

/* ---------- 4. server step + classification ---------- */
ATS_WNS_Journey_Store::add( $jid, array( 'ev' => 'cart_add', 'kind' => '', 'path' => '/product/x/', 'detail' => 'Blade', 'value' => 50, 'layer' => 'server' ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$J} SET last_at = %s WHERE jid=%s", gmdate( 'Y-m-d H:i:s', time() - 3600 ), $jid ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$S} SET at = %s WHERE jid=%s", gmdate( 'Y-m-d H:i:s', time() - 3600 ), $jid ) );
ATS_WNS_Journey_Classify::run( 5000 );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$J} WHERE jid=%s", $jid ), ARRAY_A );
jt_ok( $row && 'basket' === $row['stage'] && '' !== $row['reason'] && null !== $row['classified_at'], 'run() classified: ' . ( $row['stage'] ?? '' ) . '/' . ( $row['reason'] ?? '' ) );

/* ---------- 5. weekly report builds ---------- */
$wk = ( new DateTime( 'monday this week', new DateTimeZone( 'Europe/London' ) ) )->format( 'Y-m-d' );
$w  = ATS_WNS_Journey_Admin::build_week( $wk );
jt_ok( isset( $w['funnel']['visits'], $w['top'], $w['device'], $w['source'], $w['bounces'] ), 'weekly build has funnel/top/device/source' );
jt_ok( $w['funnel']['visits'] >= 1, 'weekly funnel counts this test visit' );
$html = ATS_WNS_Journey_Admin::email_html( $w );
jt_ok( false !== strpos( $html, 'Top 5 reasons' ) && false === strpos( $html, "\u{2014}" ), 'email html renders, no em dash' );
$to = apply_filters( 'ats_wns_report_to', ATS_WNS_Journey_Admin::REPORT_TO );
jt_ok( false !== strpos( $to, 'redfrogstudio' ) && false === strpos( $to, 'atsdiamondtools' ), 'report goes to Red Frog only, never the shop' );

/* ---------- 6. purge ---------- */
$old = 'ffff' . substr( md5( 'old' . microtime() ), 0, 12 );
$wpdb->insert( $J, array( 'jid' => $old, 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ), 'last_at' => gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ), 'device' => 'desktop', 'source' => 'direct' ) );
$wpdb->insert( $S, array( 'jid' => $old, 'at' => gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ), 'ev' => 'pv', 'kind' => 'home', 'path' => '/', 'detail' => '', 'layer' => 'browser' ) );
ATS_WNS_Journey_Store::purge();
jt_ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$J} WHERE jid=%s", $old ) ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$S} WHERE jid=%s", $old ) ), '90-day purge removes old journey and steps' );
jt_ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$J} WHERE jid=%s", $jid ) ), 'purge keeps recent journey' );

/* ---------- clean up ---------- */
$wpdb->query( "DELETE FROM {$S} WHERE jid LIKE 'ffff%'" );
$wpdb->query( "DELETE FROM {$J} WHERE jid LIKE 'ffff%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%ats_wns_j%'" );
echo "journey tests: {$GLOBALS["jt_pass"]} passed, {$GLOBALS["jt_fail"]} failed\n";
