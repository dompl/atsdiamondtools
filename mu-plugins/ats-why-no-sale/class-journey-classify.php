<?php
/**
 * Works out, for every finished visit without an order, how far it got (stage) and the
 * most likely reason it stopped. Rules run in order inside the stage reached and the first
 * match wins; each reason has a plain label and a suggested fix. A visit is "finished"
 * after 30 minutes without activity; anything new re-opens it.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Journey_Classify {

	const STAGES = array( 0 => 'visit', 1 => 'product', 2 => 'basket', 3 => 'checkout', 4 => 'order' );

	/** key => [label, suggested fix]. */
	public static function reasons(): array {
		return array(
			'payment_failed'    => array( 'Payment failed', 'Look at the card or wallet errors behind it. If one message repeats (for example 3-D Secure or declined), check the Stripe settings and offer another way to pay.' ),
			'checkout_error'    => array( 'Checkout error they did not get past', 'Look at which error type repeats. Make that field clearer, check it earlier or remove it.' ),
			'coupon_hunt'       => array( 'Coupon hunt', 'They tried a code that did not work or went looking for one. Make current offers visible near the basket, or hide the coupon box behind a link.' ),
			'left_card'         => array( 'Left at the card details', 'Check the payment box loads quickly on phones and that Apple Pay, Google Pay and PayPal are offered above the card form.' ),
			'left_address'      => array( 'Left while filling in the address', 'Shorten the form: fewer required fields, address boxes visible, postcode lookup optional.' ),
			'checkout_shipping' => array( 'Left checkout after seeing the delivery cost', 'Delivery cost is a surprise at checkout. Show it earlier (product page, basket) or lower it for small orders.' ),
			'checkout_idle'     => array( 'Opened checkout, never started it', 'Check what the checkout shows first on a phone. Put express pay at the top and remove distractions.' ),
			'basket_shipping'   => array( 'Left the basket after seeing the delivery cost', 'Show delivery prices on the product page and the free delivery threshold in the basket.' ),
			'basket_removed'    => array( 'Emptied the basket', 'Check the product they removed: price, options or delivery may not match what they expected.' ),
			'basket_idle'       => array( 'Added to basket, never opened checkout', 'Remind them: abandoned basket email, a clear Checkout button in the mini basket, trust messages near it.' ),
			'js_error'          => array( 'Page error before leaving', 'A script error happened on the page they left from. Fix the error shown in the timeline.' ),
			'frustration'       => array( 'Frustrated clicks', 'Rage or dead clicks on the element shown. Make it work as people expect (link it, enlarge it or make it look less clickable).' ),
			'popup_exit'        => array( 'Left straight after a pop-up', 'The pop-up may be driving people away. Show it later, less often, or not on this page.' ),
			'variation_no_add'  => array( 'Picked an option but did not add it', 'Check the price, stock and delivery message shown after choosing the option.' ),
			'product_price'     => array( 'Read the product page, then left', 'They spent time on the price and details. Check price against competitors, add reviews, delivery cost and a clear benefit line.' ),
			'product_glance'    => array( 'Quick look at a product', 'The product page did not hold them. Check the first screen on a phone: photo, name, price and add to basket.' ),
			'search_none'       => array( 'Searched and found nothing', 'Add the missing words as synonyms or products, and point zero results at the closest category.' ),
			'ad_bounce'         => array( 'Left the ad landing page straight away', 'The ad and the page do not match. Check the ad points at the exact product, the price matches, and the page loads fast.' ),
			'slow_page'         => array( 'Slow page before leaving', 'The page took over 5 seconds to load. Check page speed on phones.' ),
			'bounce'            => array( 'Left after one page', 'Check the landing page matches what they searched for and loads fast.' ),
			'browse_no_product' => array( 'Browsed, never opened a product', 'Category pages may not lead to products well. Check filters, product photos and prices on the listing.' ),
		);
	}

	public static function label( string $key ): string {
		$r = self::reasons();
		return $r[ $key ][0] ?? ( '' === $key ? '' : $key );
	}

	public static function fix( string $key ): string {
		$r = self::reasons();
		return $r[ $key ][1] ?? '';
	}

	/**
	 * Pure rule engine. $j: journey row (array), $steps: ordered step rows (arrays with ev, kind, path, detail, value, at).
	 *
	 * @return array [reached int, stage string, reason key, note string]
	 */
	public static function classify( array $j, array $steps ): array {
		$has = function ( $ev, $kind = null ) use ( $steps ) {
			foreach ( $steps as $s ) {
				if ( $s['ev'] === $ev && ( null === $kind || $s['kind'] === $kind ) ) {
					return $s;
				}
			}
			return null;
		};
		$last = function ( $ev, $kind = null ) use ( $steps ) {
			for ( $i = count( $steps ) - 1; $i >= 0; $i-- ) {
				$s = $steps[ $i ];
				if ( $s['ev'] === $ev && ( null === $kind || $s['kind'] === $kind ) ) {
					return $s;
				}
			}
			return null;
		};

		// How far did it get?
		$reached = 0;
		if ( $has( 'pv', 'product' ) || $has( 'var' ) ) {
			$reached = 1;
		}
		if ( $has( 'cart_add' ) || $has( 'pv', 'cart' ) ) {
			$reached = 2;
		}
		if ( $has( 'checkout' ) || $has( 'pv', 'checkout' ) ) {
			$reached = 3;
		}
		if ( $has( 'order' ) || $has( 'pv', 'thanks' ) || ! empty( $j['ordered'] ) ) {
			return array( 4, 'order', '', '' );
		}
		$stage = self::STAGES[ $reached ];

		// The page they left from and what happened there.
		$last_pv   = $last( 'pv' );
		$last_path = $last_pv ? $last_pv['path'] : '';
		$from      = 0;
		foreach ( $steps as $i => $s ) {
			if ( 'pv' === $s['ev'] ) {
				$from = $i;
			}
		}
		$on_last = array_values( array_slice( $steps, $from ) );
		$last_has = function ( $ev ) use ( $on_last ) {
			foreach ( $on_last as $s ) {
				if ( $s['ev'] === $ev ) {
					return $s;
				}
			}
			return null;
		};
		$leave     = $last( 'leave' );
		$last_secs = $leave && $leave['path'] === $last_path ? (float) $leave['value'] : null;
		$pages     = 0;
		foreach ( $steps as $s ) {
			if ( 'pv' === $s['ev'] ) {
				$pages++;
			}
		}

		// Reasons that apply at any stage, checked first: a broken page or a pop-up exit.
		$common = function () use ( $last_has, $on_last, $last_secs ) {
			if ( $e = $last_has( 'jserr' ) ) {
				return array( 'js_error', $e['detail'] );
			}
			$show_i = null;
			foreach ( $on_last as $i => $s ) {
				if ( 'popup_show' === $s['ev'] ) {
					$show_i = $i;
				}
			}
			if ( null !== $show_i ) {
				$after = 0;
				foreach ( array_slice( $on_last, $show_i + 1 ) as $s ) {
					if ( in_array( $s['ev'], array( 'var', 'cart_add', 'fields', 'ship', 'field_last', 'coupon_ok', 'coupon_fail' ), true ) ) {
						$after++;
					}
				}
				// Closed it and stayed more than 10 seconds: the pop-up was not why they left.
				$close = null;
				$lv    = null;
				foreach ( array_slice( $on_last, $show_i + 1 ) as $s ) {
					if ( 'popup_close' === $s['ev'] && ! $close ) {
						$close = $s;
					}
					if ( 'leave' === $s['ev'] ) {
						$lv = $s;
					}
				}
				$stayed = $close && $lv && strtotime( $lv['at'] ) - strtotime( $close['at'] ) > 10;
				if ( 0 === $after && ! $stayed ) {
					return array( 'popup_exit', $on_last[ $show_i ]['detail'] );
				}
			}
			$fr = $last_has( 'rage' ) ?: $last_has( 'dead' );
			if ( $fr ) {
				return array( 'frustration', $fr['ev'] . ' on ' . $fr['detail'] );
			}
			return null;
		};

		if ( 3 === $reached ) {
			if ( $f = $last( 'pay_failed' ) ) {
				return array( 3, $stage, 'payment_failed', $f['detail'] );
			}
			// Messages in the payment box that are about the form (terms, missing fields) are checkout errors.
			if ( ( $f = $last( 'pay_error' ) ) && in_array( $f['kind'], array( 'card', 'other' ), true ) ) {
				return array( 3, $stage, 'payment_failed', $f['kind'] . ': ' . $f['detail'] );
			}
			if ( $f && 'coupon' !== $f['kind'] ) {
				return array( 3, $stage, 'checkout_error', $f['kind'] . ': ' . $f['detail'] );
			}
			if ( $f = $last( 'co_error' ) ) {
				if ( 'coupon' === $f['kind'] ) {
					return array( 3, $stage, 'coupon_hunt', $f['detail'] );
				}
				return array( 3, $stage, 'checkout_error', $f['kind'] . ': ' . $f['detail'] );
			}
			$fl  = $last( 'field_last' );
			$fld = $fl ? (string) $fl['detail'] : '';
			if ( $c = $last( 'coupon_fail' ) ) {
				return array( 3, $stage, 'coupon_hunt', $c['detail'] );
			}
			if ( 'coupon_code' === $fld ) {
				return array( 3, $stage, 'coupon_hunt', 'Last field: coupon box' );
			}
			if ( 'card_details' === $fld ) {
				return array( 3, $stage, 'left_card', '' );
			}
			if ( $fld && '(none)' !== $fld ) {
				return array( 3, $stage, 'left_address', 'Last field: ' . $fld );
			}
			if ( $c = $common() ) {
				return array( 3, $stage, $c[0], $c[1] );
			}
			if ( $s = $last( 'ship', 'checkout' ) ) {
				return array( 3, $stage, 'checkout_shipping', $s['detail'] . ' £' . number_format( (float) $s['value'], 2 ) );
			}
			return array( 3, $stage, 'checkout_idle', '' );
		}

		if ( 2 === $reached ) {
			if ( $c = $last( 'coupon_fail' ) ) {
				return array( 2, $stage, 'coupon_hunt', $c['detail'] );
			}
			$rm = $last( 'cart_remove' );
			if ( $rm && null !== $rm['value'] && (float) $rm['value'] <= 0 ) {
				return array( 2, $stage, 'basket_removed', $rm['detail'] );
			}
			if ( $c = $common() ) {
				return array( 2, $stage, $c[0], $c[1] );
			}
			$sh = $last( 'ship', 'cart' );
			if ( $sh && $last_pv && 'cart' === $last_pv['kind'] ) {
				return array( 2, $stage, 'basket_shipping', $sh['detail'] . ' £' . number_format( (float) $sh['value'], 2 ) );
			}
			return array( 2, $stage, 'basket_idle', $last_path ? 'Left from ' . $last_path : '' );
		}

		if ( 1 === $reached ) {
			if ( $c = $common() ) {
				return array( 1, $stage, $c[0], $c[1] );
			}
			if ( ! empty( $j['is_ad'] ) && 1 === $pages ) {
				return array( 1, $stage, 'ad_bounce', $j['landing'] ?? '' );
			}
			if ( $v = $last( 'var' ) ) {
				return array( 1, $stage, 'variation_no_add', $v['detail'] );
			}
			if ( $sl = $last_has( 'slow' ) ) {
				return array( 1, $stage, 'slow_page', round( (float) $sl['value'] / 1000, 1 ) . 's on ' . $sl['path'] );
			}
			$lp = $last( 'pv', 'product' );
			// Time on the last product page they saw; 20 seconds or more counts as reading it.
			$secs = null;
			foreach ( $steps as $s ) {
				if ( 'leave' === $s['ev'] && $lp && $s['path'] === $lp['path'] ) {
					$secs = (float) $s['value'];
				}
			}
			if ( null !== $secs && $secs >= 20 ) {
				return array( 1, $stage, 'product_price', ( $lp['detail'] ?? '' ) . ( null !== $lp['value'] ? ' £' . number_format( (float) $lp['value'], 2 ) : '' ) . ', ' . (int) $secs . 's' );
			}
			return array( 1, $stage, 'product_glance', $lp['detail'] ?? '' );
		}

		// Never opened a product.
		$srch = $last( 'search' ) ?: null;
		foreach ( array_reverse( $steps ) as $s ) {
			if ( 'pv' === $s['ev'] && 'search' === $s['kind'] ) {
				$srch = $srch && $srch['at'] > $s['at'] ? $srch : $s;
				break;
			}
		}
		if ( $srch && null !== $srch['value'] && (float) $srch['value'] <= 0 ) {
			return array( 0, $stage, 'search_none', $srch['detail'] );
		}
		if ( $c = $common() ) {
			return array( 0, $stage, $c[0], $c[1] );
		}
		if ( ! empty( $j['is_ad'] ) && $pages <= 1 ) {
			return array( 0, $stage, 'ad_bounce', $j['landing'] ?? '' );
		}
		if ( $sl = $last_has( 'slow' ) ) {
			return array( 0, $stage, 'slow_page', round( (float) $sl['value'] / 1000, 1 ) . 's on ' . $sl['path'] );
		}
		if ( $pages <= 1 ) {
			return array( 0, $stage, 'bounce', ( $j['landing'] ?? '' ) . ( null !== $last_secs ? ', ' . (int) $last_secs . 's' : '' ) );
		}
		return array( 0, $stage, 'browse_no_product', $pages . ' pages' );
	}

	/** Classify finished journeys (idle 30 minutes) that have not been classified since their last step. */
	public static function run( int $limit = 500 ): int {
		global $wpdb;
		$j   = ATS_WNS_Journey_Store::journeys();
		$s   = ATS_WNS_Journey_Store::steps();
		$cut = gmdate( 'Y-m-d H:i:s', time() - ATS_WNS_Journey_Store::IDLE_MINUTES * MINUTE_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$j} WHERE classified_at IS NULL AND last_at < %s ORDER BY id ASC LIMIT %d", $cut, $limit ), ARRAY_A );
		foreach ( $rows as $row ) {
			$steps = $wpdb->get_results( $wpdb->prepare( "SELECT ev, kind, path, detail, value, at FROM {$s} WHERE jid = %s ORDER BY at ASC, id ASC", $row['jid'] ), ARRAY_A );
			list( $reached, $stage, $reason, $note ) = self::classify( $row, $steps );
			$wpdb->update( $j, array(
				'reached'       => $reached,
				'stage'         => $stage,
				'reason'        => $reason,
				'reason_note'   => substr( (string) $note, 0, 255 ),
				'ordered'       => 4 === $reached ? 1 : (int) $row['ordered'],
				'classified_at' => ATS_WNS_Journey_Store::now(),
			), array( 'id' => $row['id'] ) );
		}
		return count( $rows );
	}
}
