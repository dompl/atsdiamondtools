<?php
/**
 * Visitor journeys: the browser beacon endpoint (?wc-ajax=ats_wns_j) and the server hooks
 * that add basket, coupon, checkout and order steps to the visitor's journey.
 * Every callback is wrapped so tracking can never block a sale.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Journey {

	/** Browser events accepted, with what each may carry. */
	const EVENTS = array( 'pv', 'leave', 'slow', 'var', 'ship', 'fields', 'field_last', 'pay_method', 'pay_error', 'popup_show', 'popup_close', 'rage', 'dead', 'jserr' );
	const KINDS  = array( 'home', 'product', 'category', 'search', 'cart', 'checkout', 'thanks', 'account', 'blog', 'page', 'other' );

	const PER_JOURNEY = 80;  // Beacons per journey per 10 minutes.
	const PER_IP      = 400; // Beacons per address per 10 minutes (address hashed, never stored).
	const MAX_BODY    = 16384;
	const MAX_EVENTS  = 40;

	public static function init(): void {
		add_action( 'wc_ajax_ats_wns_j', array( __CLASS__, 'receive' ) );

		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'cart_add' ), 21, 6 );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'cart_remove' ), 20, 2 );
		add_action( 'woocommerce_applied_coupon', array( __CLASS__, 'coupon_ok' ), 20 );
		add_filter( 'woocommerce_coupon_error', array( __CLASS__, 'coupon_fail' ), 99, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'checkout_view' ), 21 );
		add_filter( 'woocommerce_add_error', array( __CLASS__, 'checkout_error' ), 100 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'remember_on_order' ), 6, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'remember_store_api' ), 6 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'status_changed' ), 21, 4 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'live_search' ), 20, 3 );
	}

	private static function safe( callable $fn ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			static $logged = false;
			if ( ! $logged ) {
				$logged = true;
				error_log( 'ats-why-no-sale journey: ' . $e->getMessage() );
			}
		}
	}

	/* ------------------------------------------------------------------ browser beacons */

	public static function receive(): void {
		try {
			self::handle( (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 ) );
		} catch ( \Throwable $e ) {
			error_log( 'ats-why-no-sale journey: ' . $e->getMessage() );
		}
		nocache_headers();
		status_header( 204 );
		exit;
	}

	/** Process one beacon body. Public so the tests can feed it directly. */
	public static function handle( string $body ): int {
		if ( strlen( $body ) > self::MAX_BODY || ! ATS_WNS_Store::should_track() || ! ATS_WNS_Journey_Store::has_consent() ) {
			return 0;
		}
		$p   = json_decode( $body, true );
		$jid = is_array( $p ) && isset( $p['j'] ) && preg_match( '/^[a-f0-9]{16}$/', (string) $p['j'] ) ? (string) $p['j'] : '';
		if ( '' === $jid || empty( $p['e'] ) || ! is_array( $p['e'] ) ) {
			return 0;
		}
		// The cookie must match: a beacon can only write to the visitor's own journey.
		if ( ATS_WNS_Journey_Store::cookie_jid() !== $jid ) {
			return 0;
		}
		if ( ! self::rate_ok( 'j' . $jid, self::PER_JOURNEY ) || ! self::rate_ok( 'i' . substr( hash_hmac( 'sha256', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), wp_salt( 'nonce' ) ), 0, 16 ), self::PER_IP ) ) {
			return 0;
		}
		// A leave batch may arrive twice (sent on leaving, resent by the next page). Save it once.
		if ( isset( $p['b'] ) && preg_match( '/^[a-z0-9]{4,12}$/', (string) $p['b'] ) ) {
			$seen = 'ats_wns_jb_' . $jid . $p['b'];
			if ( get_transient( $seen ) ) {
				return 0;
			}
			set_transient( $seen, 1, HOUR_IN_SECONDS );
		}
		ATS_WNS_Journey_Store::ensure( $jid, is_array( $p['s'] ?? null ) ? $p['s'] : array() );

		$client_now = isset( $p['n'] ) && is_numeric( $p['n'] ) ? (float) $p['n'] : 0;
		$saved      = 0;
		foreach ( array_slice( $p['e'], 0, self::MAX_EVENTS ) as $e ) {
			$step = self::sanitize( $e, $client_now );
			if ( $step && ATS_WNS_Journey_Store::add( $jid, $step ) ) {
				$saved++;
			}
		}
		return $saved;
	}

	private static function rate_ok( string $key, int $limit ): bool {
		$key   = 'ats_wns_jr_' . $key;
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/** [ev, kind, path, detail, value, client ms] to a clean step, or null. */
	public static function sanitize( $e, float $client_now ): ?array {
		if ( ! is_array( $e ) || ! isset( $e[0] ) || ! in_array( $e[0], self::EVENTS, true ) ) {
			return null;
		}
		$ev     = (string) $e[0];
		$kind   = isset( $e[1] ) ? sanitize_key( (string) $e[1] ) : '';
		$path   = ATS_WNS_Journey_Store::path( (string) ( $e[2] ?? '' ) );
		$detail = isset( $e[3] ) ? (string) $e[3] : '';
		$value  = isset( $e[4] ) && is_numeric( $e[4] ) ? max( -1, min( 999999, (float) $e[4] ) ) : null;

		switch ( $ev ) {
			case 'pv':
				$kind = in_array( $kind, self::KINDS, true ) ? $kind : 'other';
				break;
			case 'fields':
				$detail = implode( ',', array_slice( array_filter( array_map( function ( $f ) {
					return preg_replace( '/[^a-z0-9_\-]/i', '', $f );
				}, explode( ',', $detail ) ) ), 0, 30 ) );
				break;
			case 'field_last':
				$detail = preg_replace( '/[^a-z0-9_\-]/i', '', $detail );
				break;
			case 'pay_method':
			case 'popup_show':
			case 'popup_close':
				$detail = sanitize_key( $detail );
				break;
			case 'rage':
			case 'dead':
				$detail = preg_replace( '/[^a-z0-9#._\-> :]/i', '', $detail );
				break;
			case 'pay_error':
				$kind = ATS_WNS_Journey_Store::error_type( $detail );
				break;
			case 'jserr':
				$detail = preg_replace( '#https?://[^\s)]+/#', '', $detail ); // Keep file names, drop hosts.
				break;
			case 'ship':
				$kind = in_array( $kind, array( 'cart', 'checkout' ), true ) ? $kind : 'cart';
				break;
		}
		$age = 0;
		if ( $client_now > 0 && isset( $e[5] ) && is_numeric( $e[5] ) ) {
			$age = (int) max( 0, min( 3600, ( $client_now - (float) $e[5] ) / 1000 ) );
		}
		return array(
			'ev'     => $ev,
			'kind'   => substr( $kind, 0, 12 ),
			'path'   => $path,
			'detail' => $detail,
			'value'  => $value,
			'at'     => gmdate( 'Y-m-d H:i:s', time() - $age ),
		);
	}

	/* ------------------------------------------------------------------ server steps */

	private static function step( string $ev, array $s ): void {
		$jid = ATS_WNS_Journey_Store::server_jid();
		if ( '' === $jid ) {
			return;
		}
		ATS_WNS_Journey_Store::ensure( $jid );
		ATS_WNS_Journey_Store::add( $jid, $s + array( 'ev' => $ev, 'layer' => 'server' ) );
	}

	private static function basket_value(): ?float {
		return ATS_WNS_Server_Events::basket_value();
	}

	private static function set_basket( string $jid, ?float $v ): void {
		global $wpdb;
		if ( '' !== $jid && null !== $v ) {
			$wpdb->update( ATS_WNS_Journey_Store::journeys(), array( 'basket_value' => round( $v, 2 ) ), array( 'jid' => $jid ) );
		}
	}

	public static function cart_add( $key, $product_id, $qty = 1, $variation_id = 0 ): void {
		self::safe( function () use ( $product_id, $qty, $variation_id ) {
			$v = self::basket_value();
			self::step( 'cart_add', array(
				'detail' => get_the_title( $variation_id ? $variation_id : $product_id ) . ' x' . (int) $qty,
				'value'  => $v,
			) );
			self::set_basket( ATS_WNS_Journey_Store::server_jid(), $v );
		} );
	}

	public static function cart_remove( $key, $cart ): void {
		self::safe( function () use ( $key, $cart ) {
			$item = $cart->removed_cart_contents[ $key ] ?? array();
			$pid  = (int) ( $item['variation_id'] ?? 0 ) ?: (int) ( $item['product_id'] ?? 0 );
			$v    = self::basket_value();
			self::step( 'cart_remove', array( 'detail' => $pid ? get_the_title( $pid ) : '', 'value' => $v ) );
			self::set_basket( ATS_WNS_Journey_Store::server_jid(), $v );
		} );
	}

	private static function code( $code ): string {
		return substr( strtoupper( preg_replace( '/[^a-z0-9\-_]/i', '', (string) $code ) ), 0, 30 );
	}

	public static function coupon_ok( $code ): void {
		self::safe( function () use ( $code ) {
			self::step( 'coupon_ok', array( 'detail' => self::code( $code ) ) );
		} );
	}

	public static function coupon_fail( $err, $err_code = 0, $coupon = null ) {
		self::safe( function () use ( $err, $coupon ) {
			$code = $coupon instanceof WC_Coupon ? $coupon->get_code() : '';
			self::step( 'coupon_fail', array( 'detail' => trim( self::code( $code ) . ': ' . wp_strip_all_tags( (string) $err ), ': ' ) ) );
		} );
		return $err;
	}

	public static function checkout_view(): void {
		self::safe( function () {
			if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
				return;
			}
			$jid = ATS_WNS_Journey_Store::server_jid();
			if ( '' === $jid || get_transient( 'ats_wns_jc_' . $jid ) ) {
				return;
			}
			set_transient( 'ats_wns_jc_' . $jid, 1, 30 * MINUTE_IN_SECONDS );
			$v = self::basket_value();
			self::step( 'checkout', array( 'value' => $v ) );
			self::set_basket( $jid, $v );
		} );
	}

	public static function checkout_error( $message ) {
		self::safe( function () use ( $message ) {
			$action = isset( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
			if ( ! in_array( $action, ATS_WNS_Server_Events::ERROR_ACTIONS, true ) ) {
				return;
			}
			$text = wp_strip_all_tags( (string) $message );
			self::step( 'co_error', array( 'kind' => ATS_WNS_Journey_Store::error_type( $text ), 'detail' => $text ) );
		} );
		return $message;
	}

	public static function remember_on_order( $order_id, $posted, $order ): void {
		self::safe( function () use ( $order ) {
			$jid = ATS_WNS_Journey_Store::server_jid();
			if ( '' === $jid || ! $order instanceof WC_Order ) {
				return;
			}
			$order->update_meta_data( '_ats_wns_j', $jid );
			$order->save_meta_data();
			ATS_WNS_Journey_Store::ensure( $jid );
			ATS_WNS_Journey_Store::add( $jid, array( 'ev' => 'place', 'detail' => $order->get_payment_method(), 'value' => (float) $order->get_total() - (float) $order->get_total_tax(), 'layer' => 'server' ) );
		} );
	}

	public static function remember_store_api( $order ): void {
		self::remember_on_order( 0, array(), $order );
	}

	public static function status_changed( $order_id, $from, $to, $order ): void {
		self::safe( function () use ( $to, $order ) {
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$jid = (string) $order->get_meta( '_ats_wns_j' );
			if ( ! preg_match( '/^[a-f0-9]{16}$/', $jid ) ) {
				return;
			}
			$value = (float) $order->get_total() - (float) $order->get_total_tax();
			if ( in_array( $to, ATS_WNS_Server_Events::PAID_STATUSES, true ) && ! $order->get_meta( '_ats_wns_j_paid' ) ) {
				global $wpdb;
				$order->update_meta_data( '_ats_wns_j_paid', 1 );
				$order->save_meta_data();
				ATS_WNS_Journey_Store::add( $jid, array( 'ev' => 'order', 'detail' => $order->get_payment_method(), 'value' => $value, 'layer' => 'server' ) );
				$wpdb->update( ATS_WNS_Journey_Store::journeys(), array( 'ordered' => 1, 'order_value' => round( $value, 2 ), 'reached' => 4, 'stage' => 'order', 'reason' => '', 'reason_note' => '' ), array( 'jid' => $jid ) );
				return;
			}
			if ( 'failed' === $to ) {
				$oid = $order->get_id();
				$gw  = $order->get_payment_method();
				add_action( 'shutdown', function () use ( $jid, $oid, $gw, $value ) {
					try {
						$reason = '';
						foreach ( wc_get_order_notes( array( 'order_id' => $oid, 'limit' => 6 ) ) as $note ) {
							$text = wp_strip_all_tags( $note->content );
							if ( ! preg_match( '/^(Order status changed|Email\b|Stock levels|Order details sent)/i', $text ) ) {
								$reason = $text;
								break;
							}
						}
						ATS_WNS_Journey_Store::add( $jid, array( 'ev' => 'pay_failed', 'kind' => ATS_WNS_Journey_Store::error_type( $reason ?: 'payment' ), 'detail' => trim( $gw . ': ' . $reason, ': ' ), 'value' => $value, 'layer' => 'server' ) );
					} catch ( \Throwable $e ) {
						error_log( 'ats-why-no-sale journey: ' . $e->getMessage() );
					}
				} );
			}
		} );
	}

	/** Header search box: record searches that found nothing (same rule as the search log). */
	public static function live_search( $result, $server, $request ) {
		self::safe( function () use ( $result, $request ) {
			if ( '/ats/v1/search' !== $request->get_route() || ! $result instanceof WP_REST_Response ) {
				return;
			}
			$d = $result->get_data();
			$q = trim( strtolower( (string) $request->get_param( 'query' ) ) );
			if ( strlen( $q ) < 3 || ! isset( $d['total_found'] ) || 0 !== (int) $d['total_found'] ) {
				return;
			}
			$jid = ATS_WNS_Journey_Store::server_jid();
			if ( '' === $jid || get_transient( 'ats_wns_js_' . md5( $jid . $q ) ) ) {
				return;
			}
			set_transient( 'ats_wns_js_' . md5( $jid . $q ), 1, 10 * MINUTE_IN_SECONDS );
			self::step( 'search', array( 'kind' => 'live', 'detail' => $q, 'value' => 0 ) );
		} );
		return $result;
	}
}
