<?php
/**
 * Server layer: WooCommerce hooks. Every callback is wrapped so tracking can never block a sale.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Server_Events {

	/** wc-ajax actions whose error notices count as checkout errors. */
	const ERROR_ACTIONS = array( 'checkout', 'update_order_review', 'apply_coupon', 'complete_order' );

	const PAID_STATUSES = array( 'processing', 'completed', 'on-hold' );

	public static function init(): void {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'cart_add' ), 20, 6 );
		add_action( 'template_redirect', array( __CLASS__, 'checkout_view' ), 20 );
		add_filter( 'woocommerce_add_error', array( __CLASS__, 'checkout_error' ), 99 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'remember_on_order' ), 5, 3 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'status_changed' ), 20, 4 );
	}

	private static function safe( callable $fn ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			static $logged = false;
			if ( ! $logged ) {
				$logged = true;
				error_log( 'ats-why-no-sale: ' . $e->getMessage() );
			}
		}
	}

	/** Basket subtotal before VAT, worked out from the items (totals may not be recalculated yet). */
	public static function basket_value(): ?float {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}
		$sum = 0.0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) && $item['data'] instanceof WC_Product ) {
				$sum += (float) wc_get_price_excluding_tax( $item['data'], array( 'qty' => (int) $item['quantity'] ) );
			}
		}
		return $sum;
	}

	public static function cart_add( $key, $product_id, $qty = 1, $variation_id = 0 ): void {
		self::safe( function () use ( $product_id, $variation_id ) {
			if ( ! ATS_WNS_Store::should_track() ) {
				return;
			}
			ATS_WNS_Store::insert( array(
				'sid'    => ATS_WNS_Store::sid(),
				'event'  => 'cart_add',
				'detail' => get_the_title( $variation_id ? $variation_id : $product_id ),
				'value'  => self::basket_value(),
			) );
		} );
	}

	public static function checkout_view(): void {
		self::safe( function () {
			if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
				return;
			}
			if ( ! WC()->session || ! WC()->session->has_session() || ! ATS_WNS_Store::should_track() ) {
				return;
			}
			ATS_WNS_Store::insert( array(
				'sid'   => ATS_WNS_Store::sid(),
				'event' => 'checkout_view',
				'value' => self::basket_value(),
			), HOUR_IN_SECONDS );
		} );
	}

	/** Filter on every error notice; only logged while the checkout is processing. */
	public static function checkout_error( $message ) {
		self::safe( function () use ( $message ) {
			$action = isset( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
			if ( ! in_array( $action, self::ERROR_ACTIONS, true ) || ! ATS_WNS_Store::should_track() ) {
				return;
			}
			ATS_WNS_Store::insert( array(
				'sid'    => ATS_WNS_Store::sid(),
				'event'  => 'checkout_error',
				'detail' => (string) $message,
				'value'  => self::basket_value(),
			), 10 * MINUTE_IN_SECONDS );
		} );
		return $message;
	}

	/** Keep the visitor context on the order, so later status changes (webhooks) can be attributed. */
	public static function remember_on_order( $order_id, $posted, $order ): void {
		self::safe( function () use ( $order ) {
			if ( ! $order instanceof WC_Order || ! ATS_WNS_Store::should_track() ) {
				return;
			}
			$sid = ATS_WNS_Store::sid();
			if ( '' === $sid ) {
				return;
			}
			$order->update_meta_data( '_ats_wns', implode( '|', array( $sid, ATS_WNS_Store::device(), ATS_WNS_Store::source() ) ) );
			$order->save_meta_data();
		} );
	}

	public static function status_changed( $order_id, $from, $to, $order ): void {
		self::safe( function () use ( $from, $to, $order ) {
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$ctx = (string) $order->get_meta( '_ats_wns' );
			if ( '' === $ctx ) {
				return;
			}
			list( $sid, $device, $source ) = array_pad( explode( '|', $ctx ), 3, '' );
			$base = array( 'sid' => $sid, 'device' => $device, 'source' => $source );

			if ( in_array( $to, self::PAID_STATUSES, true ) && ! $order->get_meta( '_ats_wns_placed' ) ) {
				$order->update_meta_data( '_ats_wns_placed', 1 );
				$order->save_meta_data();
				ATS_WNS_Store::insert( $base + array(
					'event'  => 'order_placed',
					'detail' => $order->get_payment_method(),
					'value'  => (float) $order->get_total() - (float) $order->get_total_tax(),
				) );
				return;
			}

			if ( 'failed' === $to ) {
				// The gateway usually adds its reason as a note after the status change.
				$order_id = $order->get_id();
				$gateway  = $order->get_payment_method();
				$value    = (float) $order->get_total() - (float) $order->get_total_tax();
				add_action( 'shutdown', function () use ( $base, $order_id, $gateway, $value ) {
					try {
						// Newest note that is not WooCommerce's own status/email housekeeping.
						$reason = '';
						foreach ( wc_get_order_notes( array( 'order_id' => $order_id, 'limit' => 6 ) ) as $note ) {
							$text = wp_strip_all_tags( $note->content );
							if ( ! preg_match( '/^(Order status changed|Email\b|Stock levels|Order details sent)/i', $text ) ) {
								$reason = $text;
								break;
							}
						}
						ATS_WNS_Store::insert( $base + array(
							'event'  => 'payment_failed',
							'detail' => trim( $gateway . ': ' . $reason, ': ' ),
							'value'  => $value,
						), 10 * MINUTE_IN_SECONDS );
					} catch ( \Throwable $e ) {
						error_log( 'ats-why-no-sale: ' . $e->getMessage() );
					}
				} );
			}
		} );
	}
}
