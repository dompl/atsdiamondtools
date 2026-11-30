<?php
/**
 * Browser layer: loads wns.js and receives its beacons on ?wc-ajax=ats_wns
 * (a WooCommerce AJAX endpoint, so the WooCommerce session is available).
 * The script itself only sends after analytics consent; the endpoint never trusts
 * the client for the session or device.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Beacon {

	const EVENTS     = array( 'field_last', 'client_error', 'exit_page' );
	const RATE_LIMIT = 30;

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wc_ajax_ats_wns', array( __CLASS__, 'receive' ) );
		add_filter( 'rocket_delay_js_exclusions', function ( $list ) {
			$list[] = 'ats-why-no-sale';
			$list[] = 'atsWns';
			$list[] = 'ats-why-no-sale/wns';
			return $list;
		} );
	}

	public static function enqueue(): void {
		if ( is_admin() || ! class_exists( 'WC_AJAX' ) || ( is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) ) {
			return;
		}
		$name = file_exists( __DIR__ . '/wns.min.js' ) ? 'wns.min.js' : 'wns.js';
		$file = __DIR__ . '/' . $name;
		wp_enqueue_script( 'ats-why-no-sale', content_url( 'mu-plugins/ats-why-no-sale/' . $name ), array(), (string) filemtime( $file ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_add_inline_script( 'ats-why-no-sale', 'window.atsWns=' . wp_json_encode( array(
			'url'      => WC_AJAX::get_endpoint( 'ats_wns' ),
			'ju'       => WC_AJAX::get_endpoint( 'ats_wns_j' ),
			'checkout' => function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-received' ),
			// Test browsers (navigator.webdriver) are only counted off production.
			'wd'       => 'production' !== wp_get_environment_type(),
		) + self::page() ) . ';', 'before' );
	}

	/**
	 * What kind of page this is, for the journey. Same for every visitor (pages are cached),
	 * so nothing personal goes in here.
	 */
	public static function page(): array {
		$k = 'other';
		$o = array();
		try {
			if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
				$k = 'thanks';
			} elseif ( function_exists( 'is_checkout' ) && is_checkout() ) {
				$k = 'checkout';
			} elseif ( function_exists( 'is_cart' ) && is_cart() ) {
				$k = 'cart';
			} elseif ( function_exists( 'is_product' ) && is_product() ) {
				$k       = 'product';
				$product = wc_get_product( get_queried_object_id() );
				if ( $product ) {
					$o['nm'] = wp_strip_all_tags( $product->get_name() );
					$o['v']  = round( (float) wc_get_price_excluding_tax( $product ), 2 );
				}
			} elseif ( is_search() ) {
				global $wp_query;
				$k       = 'search';
				$info    = $GLOBALS['ats_search_info'] ?? array();
				$o['q']  = substr( strtolower( trim( get_search_query( false ) ) ), 0, 80 );
				$o['v']  = ! empty( $info['brand'] ) || 'none' === ( $info['mode'] ?? '' ) ? 0 : (int) $wp_query->found_posts;
			} elseif ( function_exists( 'is_account_page' ) && is_account_page() ) {
				$k = 'account';
			} elseif ( is_front_page() ) {
				$k = 'home';
			} elseif ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) ) {
				$k       = 'category';
				$o['nm'] = is_shop() ? 'Shop' : wp_strip_all_tags( single_term_title( '', false ) );
			} elseif ( is_singular( 'post' ) || is_home() || is_category() || is_tag() ) {
				$k = 'blog';
			} elseif ( is_page() ) {
				$k = 'page';
			}
		} catch ( \Throwable $e ) {
			$k = 'other';
		}
		return array( 'k' => $k ) + $o;
	}

	public static function receive(): void {
		try {
			$event = isset( $_POST['e'] ) ? sanitize_key( wp_unslash( $_POST['e'] ) ) : '';
			$sid   = ATS_WNS_Store::sid();
			if ( ! in_array( $event, self::EVENTS, true ) || '' === $sid || ! ATS_WNS_Store::should_track() ) {
				self::done();
			}
			$rate_key = 'ats_wns_r_' . $sid;
			$count    = (int) get_transient( $rate_key );
			if ( $count >= self::RATE_LIMIT ) {
				self::done();
			}
			set_transient( $rate_key, $count + 1, 10 * MINUTE_IN_SECONDS );

			$detail = isset( $_POST['d'] ) ? (string) wp_unslash( $_POST['d'] ) : '';
			if ( 'exit_page' === $event ) {
				$detail = (string) wp_parse_url( $detail, PHP_URL_PATH );
			} elseif ( 'field_last' === $event ) {
				$detail = preg_replace( '/[^a-z0-9_\-\[\]]/i', '', $detail );
			}
			$value = isset( $_POST['v'] ) && is_numeric( $_POST['v'] ) ? min( 86400, max( 0, (float) $_POST['v'] ) ) : null;

			ATS_WNS_Store::insert( array(
				'sid'    => $sid,
				'event'  => $event,
				'detail' => $detail,
				'value'  => 'field_last' === $event ? $value : null,
				'layer'  => 'browser',
			), 'client_error' === $event ? 10 * MINUTE_IN_SECONDS : 0 );
		} catch ( \Throwable $e ) {
			error_log( 'ats-why-no-sale: ' . $e->getMessage() );
		}
		self::done();
	}

	private static function done(): void {
		nocache_headers();
		status_header( 204 );
		exit;
	}
}
