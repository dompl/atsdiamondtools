<?php
/**
 * Plugin Name: ATS Why No Sale
 * Description: Records why visitors with a basket don't buy (funnel steps, checkout errors, last field, exit page) and loads Microsoft Clarity after analytics consent. Report: WooCommerce → Why no sale.
 * Version: 1.1.0
 *
 * Two layers
 * - Server (every visitor, no new cookies): basket adds, checkout views, checkout error notices,
 *   failed payments, placed orders. Keyed on WooCommerce's own session (strictly necessary).
 * - Browser (analytics consent only, see ats-cookie-consent.php): last checkout field touched,
 *   errors shown in the browser (Stripe), last page seen while holding a basket.
 * No names, emails, IPs or typed values are stored. Rows older than 90 days are purged daily.
 * Staff (manage_woocommerce) are never tracked.
 *
 * Visitor journeys (1.1.0, analytics consent only): each visit as a timeline of pages, basket,
 * coupon, checkout and payment steps, classified into a stage and likely reason once quiet for
 * 30 minutes. Report: WooCommerce → Visitor journeys. Weekly summary emailed to Red Frog on Mondays.
 */
defined( 'ABSPATH' ) || exit;
if ( defined( 'ATS_WNS_DISABLED' ) && ATS_WNS_DISABLED ) {
	return;
}

const ATS_WNS_VERSION = '1.1.0';

require_once __DIR__ . '/ats-why-no-sale/class-store.php';
require_once __DIR__ . '/ats-why-no-sale/class-server-events.php';
require_once __DIR__ . '/ats-why-no-sale/class-beacon.php';
require_once __DIR__ . '/ats-why-no-sale/class-clarity.php';
require_once __DIR__ . '/ats-why-no-sale/class-report.php';
require_once __DIR__ . '/ats-why-no-sale/class-journey-store.php';
require_once __DIR__ . '/ats-why-no-sale/class-journey.php';
require_once __DIR__ . '/ats-why-no-sale/class-journey-classify.php';
require_once __DIR__ . '/ats-why-no-sale/class-journey-admin.php';

ATS_WNS_Server_Events::init();
ATS_WNS_Beacon::init();
ATS_WNS_Clarity::init();
ATS_WNS_Report::init();
ATS_WNS_Journey::init();
ATS_WNS_Journey_Admin::init();

add_action( 'init', array( 'ATS_WNS_Store', 'maybe_install' ) );
add_action( 'init', array( 'ATS_WNS_Journey_Store', 'maybe_install' ) );
add_action( 'ats_wns_purge', array( 'ATS_WNS_Store', 'purge' ) );
add_action( 'ats_wns_purge', array( 'ATS_WNS_Journey_Store', 'purge' ) );
add_action( 'ats_wns_classify', array( 'ATS_WNS_Journey_Classify', 'run' ) );
add_action( 'ats_wns_weekly', array( 'ATS_WNS_Journey_Admin', 'weekly_cron' ) );
add_filter( 'cron_schedules', function ( $s ) {
	$s['ats_wns_15min'] = array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Every 15 minutes' );
	return $s;
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'ats_wns_purge' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ats_wns_purge' );
	}
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'ats_wns_classify' ) ) {
		wp_schedule_event( time() + 300, 'ats_wns_15min', 'ats_wns_classify' );
	}
	if ( ! wp_next_scheduled( 'ats_wns_weekly' ) ) {
		// One run at a time, always next Monday 07:00 UK time (so clock changes don't drift it).
		$d = new DateTime( 'next monday 07:00', new DateTimeZone( 'Europe/London' ) );
		wp_schedule_single_event( $d->getTimestamp(), 'ats_wns_weekly' );
	}
} );
