<?php
/**
 * WooCommerce → Visitor journeys: dropped visits with filters, one visit's timeline,
 * the funnel by device and source, this week's top reasons, weekly reports and CSV export.
 * Also the Monday weekly snapshot and its email to Dom (never to the client).
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Journey_Admin {

	const SLUG      = 'ats-journeys';
	const CAP       = 'manage_woocommerce';
	const REPORT_TO = 'dom@redfrogstudio.co.uk';
	const PER_PAGE  = 50;

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 61 );
		add_action( 'admin_post_ats_wns_j_csv', array( __CLASS__, 'csv' ) );
		add_action( 'admin_post_ats_wns_j_week', array( __CLASS__, 'build_now' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'woocommerce', 'Visitor journeys', 'Visitor journeys', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/* ------------------------------------------------------------------ helpers */

	private static function tz(): DateTimeZone {
		return new DateTimeZone( 'Europe/London' );
	}

	/** UTC datetime string to London "Mon 30 Nov 14:05". */
	public static function when( ?string $utc, string $fmt = 'D j M H:i' ): string {
		if ( ! $utc ) {
			return '';
		}
		$d = new DateTime( $utc, new DateTimeZone( 'UTC' ) );
		$d->setTimezone( self::tz() );
		return $d->format( $fmt );
	}

	/** Monday 00:00 London of the week containing $ts, as a UTC datetime string. */
	public static function week_start_utc( int $ts ): string {
		$d = new DateTime( '@' . $ts );
		$d->setTimezone( self::tz() );
		$d->modify( 'monday this week' )->setTime( 0, 0 );
		$d->setTimezone( new DateTimeZone( 'UTC' ) );
		return $d->format( 'Y-m-d H:i:s' );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	public static function session_url( string $jid ): string {
		return self::url( array( 'view' => 'session', 'j' => $jid ) );
	}

	private static function money( $v ): string {
		return null === $v || '' === $v ? '' : '£' . number_format( (float) $v, 2 );
	}

	private static function secs( $s ): string {
		$s = (int) $s;
		return $s >= 60 ? floor( $s / 60 ) . 'm ' . ( $s % 60 ) . 's' : $s . 's';
	}

	/** Filters from the query string, cleaned. */
	private static function filters(): array {
		$g    = function ( $k, $d = '' ) {
			return isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : $d;
		};
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g( 'from' ) ) ? $g( 'from' ) : wp_date( 'Y-m-d', time() - 6 * DAY_IN_SECONDS, self::tz() );
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g( 'to' ) ) ? $g( 'to' ) : wp_date( 'Y-m-d', time(), self::tz() );
		return array(
			'from'   => $from,
			'to'     => $to,
			'device' => in_array( $g( 'device' ), array( 'phone', 'tablet', 'desktop' ), true ) ? $g( 'device' ) : '',
			'source' => sanitize_key( $g( 'source' ) ),
			'stage'  => in_array( $g( 'stage' ), array( 'visit', 'product', 'basket', 'checkout' ), true ) ? $g( 'stage' ) : '',
			'reason' => sanitize_key( $g( 'reason' ) ),
			'min'    => isset( $_GET['min'] ) ? max( 0, min( 3, (int) $_GET['min'] ) ) : 1,
			'paged'  => max( 1, (int) $g( 'paged', '1' ) ),
		);
	}

	/** London dates to a UTC range. */
	private static function range( string $from, string $to ): array {
		$a = new DateTime( $from . ' 00:00:00', self::tz() );
		$b = new DateTime( $to . ' 00:00:00', self::tz() );
		$b->modify( '+1 day' );
		$a->setTimezone( new DateTimeZone( 'UTC' ) );
		$b->setTimezone( new DateTimeZone( 'UTC' ) );
		return array( $a->format( 'Y-m-d H:i:s' ), $b->format( 'Y-m-d H:i:s' ) );
	}

	private static function where( array $f, array &$args ): string {
		list( $a, $b ) = self::range( $f['from'], $f['to'] );
		$w      = 'classified_at IS NOT NULL AND ordered = 0 AND started_at >= %s AND started_at < %s AND reached >= %d';
		$args   = array( $a, $b, $f['min'] );
		foreach ( array( 'device', 'source', 'stage', 'reason' ) as $k ) {
			if ( '' !== $f[ $k ] ) {
				$w     .= " AND {$k} = %s";
				$args[] = $f[ $k ];
			}
		}
		return $w;
	}

	/** Human words for one step. */
	public static function step_text( array $s ): string {
		$v = $s['value'];
		switch ( $s['ev'] ) {
			case 'pv':
				$k = array( 'home' => 'Home page', 'product' => 'Product', 'category' => 'Category', 'search' => 'Search results', 'cart' => 'Basket', 'checkout' => 'Checkout', 'thanks' => 'Order confirmation', 'account' => 'My account', 'blog' => 'Blog', 'page' => 'Page', 'other' => 'Page' );
				$t = ( $k[ $s['kind'] ] ?? 'Page' ) . ( '' !== $s['detail'] ? ': ' . $s['detail'] : '' );
				if ( 'product' === $s['kind'] && null !== $v ) {
					$t .= ' (' . self::money( $v ) . ' +VAT)';
				} elseif ( 'search' === $s['kind'] && null !== $v ) {
					$t .= ' (' . (int) $v . ' results)';
				}
				return $t;
			case 'leave':
				return 'Left the page after ' . self::secs( $v ) . ', ' . $s['detail'];
			case 'slow':
				return 'Slow page: ' . round( (float) $v / 1000, 1 ) . 's to load';
			case 'var':
				return 'Picked option ' . $s['detail'] . ( null !== $v ? ' (' . self::money( $v ) . ')' : '' );
			case 'ship':
				return 'Delivery shown in ' . $s['kind'] . ': ' . $s['detail'] . ' ' . ( null === $v ? '' : ( 0.0 === (float) $v ? 'free' : self::money( $v ) ) );
			case 'fields':
				return 'Checkout fields reached: ' . str_replace( ',', ', ', $s['detail'] );
			case 'field_last':
				return 'Last checkout field touched: ' . $s['detail'];
			case 'pay_method':
				return 'Chose payment: ' . $s['detail'];
			case 'pay_error':
				return 'Payment box error (' . $s['kind'] . '): ' . $s['detail'];
			case 'popup_show':
				return 'Pop-up shown: ' . $s['detail'];
			case 'popup_close':
				return 'Pop-up closed: ' . $s['detail'];
			case 'rage':
				return 'Rage clicks on ' . $s['detail'];
			case 'dead':
				return 'Click did nothing on ' . $s['detail'];
			case 'jserr':
				return 'Script error: ' . $s['detail'];
			case 'cart_add':
				return 'Added to basket: ' . $s['detail'] . ' (basket ' . self::money( $v ) . ' +VAT)';
			case 'cart_remove':
				return 'Removed from basket: ' . $s['detail'] . ' (basket ' . self::money( $v ) . ')';
			case 'coupon_ok':
				return 'Coupon accepted: ' . $s['detail'];
			case 'coupon_fail':
				return 'Coupon refused: ' . $s['detail'];
			case 'checkout':
				return 'Opened checkout (basket ' . self::money( $v ) . ' +VAT)';
			case 'co_error':
				return 'Checkout error (' . $s['kind'] . '): ' . $s['detail'];
			case 'place':
				return 'Pressed Place order: ' . $s['detail'] . ' (' . self::money( $v ) . ')';
			case 'pay_failed':
				return 'Payment failed: ' . $s['detail'];
			case 'order':
				return 'Order paid (' . self::money( $v ) . ' ex VAT)';
			case 'search':
				return 'Searched "' . $s['detail'] . '" in the header box: nothing found';
		}
		return $s['ev'] . ' ' . $s['detail'];
	}

	/* ------------------------------------------------------------------ data */

	public static function funnel( string $a, string $b, string $by ): array {
		global $wpdb;
		$col = 'source' === $by ? 'source' : 'device';
		$t   = ATS_WNS_Journey_Store::journeys();
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT {$col} AS k, COUNT(*) AS visits, SUM(reached >= 1) AS product, SUM(reached >= 2) AS basket, SUM(reached >= 3) AS checkout, SUM(ordered = 1) AS ordered
			FROM {$t} WHERE classified_at IS NOT NULL AND started_at >= %s AND started_at < %s GROUP BY {$col} ORDER BY visits DESC",
			$a, $b
		), ARRAY_A );
	}

	public static function reason_counts( string $a, string $b, int $min = 0 ): array {
		global $wpdb;
		$t    = ATS_WNS_Journey_Store::journeys();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT reason, stage, COUNT(*) AS n, SUM(basket_value) AS basket FROM {$t}
			WHERE classified_at IS NOT NULL AND ordered = 0 AND reason <> '' AND reached >= %d AND started_at >= %s AND started_at < %s
			GROUP BY reason, stage ORDER BY n DESC",
			$min, $a, $b
		), ARRAY_A );
		$out = array();
		foreach ( $rows as $r ) {
			if ( ! isset( $out[ $r['reason'] ] ) ) {
				$out[ $r['reason'] ] = array( 'n' => 0, 'basket' => 0.0, 'stage' => $r['stage'] );
			}
			$out[ $r['reason'] ]['n']      += (int) $r['n'];
			$out[ $r['reason'] ]['basket'] += (float) $r['basket'];
		}
		uasort( $out, function ( $x, $y ) {
			return $y['n'] <=> $x['n'];
		} );
		return $out;
	}

	private static function examples( string $reason, string $a, string $b, int $n = 3 ): array {
		global $wpdb;
		$t = ATS_WNS_Journey_Store::journeys();
		return $wpdb->get_col( $wpdb->prepare(
			"SELECT jid FROM {$t} WHERE classified_at IS NOT NULL AND ordered = 0 AND reason = %s AND started_at >= %s AND started_at < %s ORDER BY reached DESC, steps DESC LIMIT %d",
			$reason, $a, $b, $n
		) );
	}

	/**
	 * Weekly snapshot for the Monday-to-Sunday week starting $week_start (London date Y-m-d).
	 * Reasons are counted for visits that reached at least a product page (bounces are counted separately).
	 */
	public static function build_week( string $week_start ): array {
		$mon  = new DateTime( $week_start . ' 00:00:00', self::tz() );
		$a    = ( clone $mon )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$b    = ( clone $mon )->modify( '+7 days' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$pa   = ( clone $mon )->modify( '-7 days' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		ATS_WNS_Journey_Classify::run( 5000 );
		$now  = self::reason_counts( $a, $b, 1 );
		$prev = self::reason_counts( $pa, $a, 1 );
		$all  = self::reason_counts( $a, $b, 0 );
		$top  = array();
		foreach ( array_slice( $now, 0, 5, true ) as $key => $r ) {
			$top[] = array(
				'reason'   => $key,
				'label'    => ATS_WNS_Journey_Classify::label( $key ),
				'stage'    => $r['stage'],
				'n'        => $r['n'],
				'prev'     => (int) ( $prev[ $key ]['n'] ?? 0 ),
				'basket'   => round( $r['basket'], 2 ),
				'fix'      => ATS_WNS_Journey_Classify::fix( $key ),
				'examples' => self::examples( $key, $a, $b ),
			);
		}
		$funnel = array( 'visits' => 0, 'product' => 0, 'basket' => 0, 'checkout' => 0, 'ordered' => 0 );
		$device = self::funnel( $a, $b, 'device' );
		foreach ( $device as $r ) {
			foreach ( $funnel as $k => $v ) {
				$funnel[ $k ] += (int) $r[ $k ];
			}
		}
		return array(
			'week_start' => $week_start,
			'week_end'   => ( clone $mon )->modify( '+6 days' )->format( 'Y-m-d' ),
			'funnel'     => $funnel,
			'device'     => $device,
			'source'     => self::funnel( $a, $b, 'source' ),
			'top'        => $top,
			'bounces'    => array(
				'bounce'            => (int) ( $all['bounce']['n'] ?? 0 ),
				'ad_bounce'         => (int) ( $all['ad_bounce']['n'] ?? 0 ),
				'search_none'       => (int) ( $all['search_none']['n'] ?? 0 ),
				'browse_no_product' => (int) ( $all['browse_no_product']['n'] ?? 0 ),
			),
		);
	}

	/** Store a week (replacing an earlier build of the same week). */
	public static function save_week( string $week_start, array $data ): void {
		global $wpdb;
		$t = ATS_WNS_Journey_Store::weekly();
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t} (week_start, created_at, emailed, data) VALUES (%s, %s, 0, %s)
			ON DUPLICATE KEY UPDATE created_at = VALUES(created_at), data = VALUES(data)",
			$week_start, ATS_WNS_Journey_Store::now(), wp_json_encode( $data )
		) );
	}

	/** Monday cron: last week's snapshot, stored and emailed to Dom. */
	public static function weekly_cron(): void {
		try {
			$d = new DateTime( 'now', self::tz() );
			$d->modify( 'monday this week' )->modify( '-7 days' );
			$week = $d->format( 'Y-m-d' );
			$data = self::build_week( $week );
			self::save_week( $week, $data );
			// Only the live shop emails the weekly report (staging still saves it).
			if ( 'production' === wp_get_environment_type() && self::email( $data ) ) {
				global $wpdb;
				$wpdb->update( ATS_WNS_Journey_Store::weekly(), array( 'emailed' => 1 ), array( 'week_start' => $week ) );
			}
		} catch ( \Throwable $e ) {
			error_log( 'ats-why-no-sale weekly: ' . $e->getMessage() );
		}
	}

	public static function email_html( array $w ): string {
		$f   = $w['funnel'];
		$pct = function ( $a, $b ) {
			return $b ? round( 100 * $a / $b ) . '%' : '-';
		};
		$h  = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#373737;max-width:680px">';
		$h .= '<h2 style="color:#594652;margin:0 0 4px">Why visitors did not buy</h2>';
		$h .= '<p style="margin:0 0 16px;color:#666">' . esc_html( wp_date( 'j M', strtotime( $w['week_start'] ) ) . ' to ' . wp_date( 'j M Y', strtotime( $w['week_end'] ) ) ) . ', visitors who accepted analytics cookies.</p>';
		$h .= '<p><strong>Funnel:</strong> ' . (int) $f['visits'] . ' visits, ' . (int) $f['product'] . ' saw a product (' . $pct( $f['product'], $f['visits'] ) . '), ' . (int) $f['basket'] . ' basket (' . $pct( $f['basket'], $f['product'] ) . '), ' . (int) $f['checkout'] . ' checkout (' . $pct( $f['checkout'], $f['basket'] ) . '), ' . (int) $f['ordered'] . ' ordered (' . $pct( $f['ordered'], $f['checkout'] ) . ').</p>';
		$h .= '<h3 style="color:#594652">Top 5 reasons (visits that reached a product page or further)</h3>';
		if ( ! $w['top'] ) {
			$h .= '<p>No dropped visits recorded this week.</p>';
		}
		foreach ( $w['top'] as $i => $r ) {
			$diff = $r['n'] - $r['prev'];
			$h   .= '<div style="border-left:4px solid #FFD902;padding:6px 12px;margin:0 0 12px;background:#faf8f9">';
			$h   .= '<strong>' . ( $i + 1 ) . '. ' . esc_html( $r['label'] ) . '</strong>: ' . (int) $r['n'] . ' visits (' . ( $diff >= 0 ? '+' : '' ) . $diff . ' on the week before), stage ' . esc_html( $r['stage'] );
			if ( $r['basket'] > 0 ) {
				$h .= ', £' . esc_html( number_format( $r['basket'], 2 ) ) . ' left in baskets';
			}
			$h .= '<br><span style="color:#555">Suggested fix: ' . esc_html( $r['fix'] ) . '</span><br>';
			foreach ( $r['examples'] as $k => $jid ) {
				$h .= '<a href="' . esc_url( self::session_url( $jid ) ) . '">Example ' . ( $k + 1 ) . '</a> &nbsp; ';
			}
			$h .= '</div>';
		}
		$b  = $w['bounces'];
		$h .= '<p style="color:#555">Before a product page: ' . (int) $b['bounce'] . ' left after one page, ' . (int) $b['ad_bounce'] . ' left an ad landing page straight away, ' . (int) $b['search_none'] . ' searched and found nothing, ' . (int) $b['browse_no_product'] . ' browsed without opening a product.</p>';
		$h .= '<p><a href="' . esc_url( self::url( array( 'view' => 'reports' ) ) ) . '">Open the full report</a></p></div>';
		return $h;
	}

	/** Email via Brevo (works on staging and live); falls back to wp_mail. Dom only. */
	public static function email( array $w ): bool {
		$to      = (string) apply_filters( 'ats_wns_report_to', self::REPORT_TO );
		$subject = 'ATS: why visitors did not buy, week of ' . wp_date( 'j M', strtotime( $w['week_start'] ) );
		$html    = self::email_html( $w );
		if ( defined( 'BREVO_API' ) && BREVO_API ) {
			$r = wp_remote_post( 'https://api.brevo.com/v3/smtp/email', array(
				'timeout' => 20,
				'headers' => array( 'api-key' => BREVO_API, 'content-type' => 'application/json', 'accept' => 'application/json' ),
				'body'    => wp_json_encode( array(
					'sender'      => array( 'id' => 2 ),
					'to'          => array( array( 'email' => $to ) ),
					'subject'     => $subject,
					'htmlContent' => $html,
					'tags'        => array( 'ats-journey-weekly' ),
				) ),
			) );
			$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
			if ( $code >= 200 && $code < 300 ) {
				return true;
			}
			error_log( 'ats-why-no-sale weekly email: Brevo ' . ( is_wp_error( $r ) ? $r->get_error_message() : $code . ' ' . wp_remote_retrieve_body( $r ) ) );
		}
		return (bool) wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/** "Build this week's report now" button (stores, does not email). */
	public static function build_now(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'ats_wns_j_week' );
		$d = new DateTime( 'now', self::tz() );
		$d->modify( 'monday this week' );
		if ( ! empty( $_POST['last'] ) ) {
			$d->modify( '-7 days' );
		}
		$week = $d->format( 'Y-m-d' );
		self::save_week( $week, self::build_week( $week ) );
		wp_safe_redirect( self::url( array( 'view' => 'reports', 'w' => $week ) ) );
		exit;
	}

	public static function csv(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'ats_wns_j_csv' );
		global $wpdb;
		$f    = self::filters();
		$args = array();
		$w    = self::where( $f, $args );
		$t    = ATS_WNS_Journey_Store::journeys();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$w} ORDER BY started_at DESC LIMIT 20000", $args ), ARRAY_A );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=ats-dropped-visits-' . $f['from'] . '-to-' . $f['to'] . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'started (UK)', 'device', 'source', 'ad', 'landing page', 'referrer', 'utm', 'pages', 'stage reached', 'reason', 'detail', 'basket ex VAT', 'session link' ) );
		foreach ( $rows as $r ) {
			fputcsv( $out, array( self::when( $r['started_at'], 'Y-m-d H:i' ), $r['device'], $r['source'], $r['is_ad'] ? 'yes' : '', $r['landing'], $r['ref_host'], $r['utm'], $r['pages'], $r['stage'], ATS_WNS_Journey_Classify::label( $r['reason'] ), $r['reason_note'], $r['basket_value'], self::session_url( $r['jid'] ) ) );
		}
		fclose( $out );
		exit;
	}

	/* ------------------------------------------------------------------ screens */

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		ATS_WNS_Journey_Classify::run( 1000 );
		$view  = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'dropped';
		$tabs  = array( 'dropped' => 'Dropped visits', 'funnel' => 'Funnel', 'week' => 'This week', 'reports' => 'Weekly reports', 'help' => 'How it works' );
		?>
<div class="wrap ats-jr">
	<style>
		.ats-jr{max-width:1400px}
		.ats-jr .jr-head{background:#594652;color:#fff;border-radius:10px;padding:18px 22px;margin:12px 0 14px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}
		.ats-jr .jr-head h1{color:#fff;margin:0;padding:0;font-size:22px}
		.ats-jr .jr-head p{margin:4px 0 0;opacity:.8}
		.ats-jr .jr-tabs a{display:inline-block;padding:7px 14px;margin:0 4px 0 0;border-radius:20px;text-decoration:none;color:#594652;background:#fff;border:1px solid #e3dde1}
		.ats-jr .jr-tabs a.on{background:#FFD902;border-color:#FFD902;color:#373737;font-weight:600}
		.ats-jr .card{background:#fff;border:1px solid #e3dde1;border-radius:10px;padding:16px 18px;margin:14px 0;max-width:none}
		.ats-jr table{border-collapse:collapse;width:100%}
		.ats-jr th,.ats-jr td{border-bottom:1px solid #eee;padding:7px 8px;text-align:left;vertical-align:top}
		.ats-jr th{font-size:12px;text-transform:uppercase;letter-spacing:.03em;color:#6b5d66;background:#faf8f9}
		.ats-jr td.n,.ats-jr th.n{text-align:right;font-variant-numeric:tabular-nums}
		.ats-jr .muted{color:#757575}
		.ats-jr .pill{display:inline-block;padding:1px 8px;border-radius:10px;background:#f1ecef;color:#594652;font-size:12px}
		.ats-jr .pill.ad{background:#fff4b3;color:#5c4b00}
		.ats-jr .stage-checkout{background:#fde2e1;color:#8a1f17}.ats-jr .stage-basket{background:#fff0d6;color:#7a4b00}
		.ats-jr .filters{display:flex;gap:8px;flex-wrap:wrap;align-items:end}
		.ats-jr .filters label{display:flex;flex-direction:column;font-size:12px;color:#6b5d66}
		.ats-jr .tl td.t{white-space:nowrap;color:#757575;width:110px}
		.ats-jr .tl tr.server td{background:#fcfbf4}
		.ats-jr .tl tr.bad td{background:#fdf0ef}
		.ats-jr .kpis{display:flex;gap:12px;flex-wrap:wrap}
		.ats-jr .kpi{flex:1;min-width:130px;background:#faf8f9;border-radius:8px;padding:10px 14px}
		.ats-jr .kpi b{display:block;font-size:22px;color:#594652}
		.ats-jr .bar{height:8px;background:#594652;border-radius:4px;min-width:2px}
		.ats-jr .fix{color:#555;font-size:13px}
		.ats-jr .wrapx{overflow-x:auto}
	</style>
	<hr class="wp-header-end" style="display:none">
	<div class="jr-head">
		<div><h1>Visitor journeys</h1><p>Each visit as a timeline: where they came from, what they did, where they stopped and why. No recordings, nothing typed is kept.</p></div>
		<div class="jr-tabs">
		<?php foreach ( $tabs as $k => $label ) : ?>
			<a class="<?php echo $k === $view || ( 'session' === $view && 'dropped' === $k ) ? 'on' : ''; ?>" href="<?php echo esc_url( self::url( array( 'view' => $k ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
		</div>
	</div>
		<?php
		switch ( $view ) {
			case 'session':
				self::screen_session();
				break;
			case 'funnel':
				self::screen_funnel();
				break;
			case 'week':
				self::screen_week();
				break;
			case 'reports':
				self::screen_reports();
				break;
			case 'help':
				self::screen_help();
				break;
			default:
				self::screen_dropped();
		}
		echo '</div>';
	}

	private static function select( string $name, array $opts, string $cur, string $all = 'All' ): string {
		$h = '<select name="' . esc_attr( $name ) . '"><option value="">' . esc_html( $all ) . '</option>';
		foreach ( $opts as $v => $l ) {
			$h .= '<option value="' . esc_attr( $v ) . '"' . selected( $cur, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		return $h . '</select>';
	}

	private static function screen_dropped(): void {
		global $wpdb;
		$f     = self::filters();
		$args  = array();
		$w     = self::where( $f, $args );
		$t     = ATS_WNS_Journey_Store::journeys();
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$w}", $args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$w} ORDER BY started_at DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::PER_PAGE, ( $f['paged'] - 1 ) * self::PER_PAGE ) ) ), ARRAY_A );
		$sources = $wpdb->get_col( "SELECT DISTINCT source FROM {$t} ORDER BY source" );
		$reasons = array();
		foreach ( ATS_WNS_Journey_Classify::reasons() as $k => $r ) {
			$reasons[ $k ] = $r[0];
		}
		?>
	<div class="card">
		<form method="get" class="filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<label>From<input type="date" name="from" value="<?php echo esc_attr( $f['from'] ); ?>"></label>
			<label>To<input type="date" name="to" value="<?php echo esc_attr( $f['to'] ); ?>"></label>
			<label>Device<?php echo self::select( 'device', array( 'phone' => 'Phone', 'tablet' => 'Tablet', 'desktop' => 'Desktop' ), $f['device'] ); // phpcs:ignore ?></label>
			<label>Source<?php echo self::select( 'source', array_combine( $sources, $sources ) ?: array(), $f['source'] ); // phpcs:ignore ?></label>
			<label>Stopped at<?php echo self::select( 'stage', array( 'visit' => 'Before a product', 'product' => 'Product page', 'basket' => 'Basket', 'checkout' => 'Checkout' ), $f['stage'] ); // phpcs:ignore ?></label>
			<label>Reason<?php echo self::select( 'reason', $reasons, $f['reason'] ); // phpcs:ignore ?></label>
			<label>Show<select name="min"><option value="0" <?php selected( $f['min'], 0 ); ?>>All visits</option><option value="1" <?php selected( $f['min'], 1 ); ?>>Reached a product or further</option><option value="2" <?php selected( $f['min'], 2 ); ?>>Had a basket</option><option value="3" <?php selected( $f['min'], 3 ); ?>>Reached checkout</option></select></label>
			<button class="button button-primary">Filter</button>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array_merge( $_GET, array( 'action' => 'ats_wns_j_csv' ) ), admin_url( 'admin-post.php' ) ), 'ats_wns_j_csv' ) ); ?>">Export CSV</a>
		</form>
	</div>
	<div class="card">
		<p class="muted"><?php echo (int) $total; ?> visits without an order. Visits count once they have been quiet for 30 minutes. Newest first.</p>
		<?php if ( ! $rows ) : ?>
			<p>No dropped visits match these filters.</p>
		<?php else : ?>
		<div class="wrapx"><table>
			<tr><th>Started</th><th>Device</th><th>Source</th><th>Landed on</th><th class="n">Pages</th><th>Stopped at</th><th>Likely reason</th><th class="n">Basket</th><th></th></tr>
			<?php foreach ( $rows as $r ) : ?>
			<tr>
				<td><?php echo esc_html( self::when( $r['started_at'] ) ); ?></td>
				<td><?php echo esc_html( $r['device'] ); ?></td>
				<td><span class="pill<?php echo $r['is_ad'] ? ' ad' : ''; ?>"><?php echo esc_html( $r['source'] . ( $r['is_ad'] ? ' (ad)' : '' ) ); ?></span></td>
				<td><?php echo esc_html( $r['landing'] ); ?></td>
				<td class="n"><?php echo (int) $r['pages']; ?></td>
				<td><span class="pill stage-<?php echo esc_attr( $r['stage'] ); ?>"><?php echo esc_html( $r['stage'] ); ?></span></td>
				<td><strong><?php echo esc_html( ATS_WNS_Journey_Classify::label( $r['reason'] ) ); ?></strong><?php echo '' !== $r['reason_note'] ? '<br><span class="muted">' . esc_html( $r['reason_note'] ) . '</span>' : ''; ?></td>
				<td class="n"><?php echo esc_html( self::money( $r['basket_value'] ) ); ?></td>
				<td><a class="button button-small" href="<?php echo esc_url( self::session_url( $r['jid'] ) ); ?>">Timeline</a></td>
			</tr>
			<?php endforeach; ?>
		</table></div>
			<?php
			$pages = (int) ceil( $total / self::PER_PAGE );
			if ( $pages > 1 ) {
				echo '<p>';
				for ( $p = 1; $p <= min( $pages, 40 ); $p++ ) {
					printf( '<a class="button%s" href="%s">%d</a> ', $p === $f['paged'] ? ' button-primary' : '', esc_url( add_query_arg( 'paged', $p ) ), (int) $p );
				}
				echo '</p>';
			}
		endif;
		echo '</div>';
	}

	private static function screen_session(): void {
		global $wpdb;
		$jid = isset( $_GET['j'] ) && preg_match( '/^[a-f0-9]{16}$/', $_GET['j'] ) ? $_GET['j'] : '';
		$t   = ATS_WNS_Journey_Store::journeys();
		$r   = $jid ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE jid = %s", $jid ), ARRAY_A ) : null;
		if ( ! $r ) {
			echo '<div class="card"><p>That visit is not there any more (visits are kept for 90 days).</p></div>';
			return;
		}
		$steps = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ATS_WNS_Journey_Store::steps() . ' WHERE jid = %s ORDER BY at ASC, id ASC', $jid ), ARRAY_A );
		$t0    = strtotime( $r['started_at'] );
		$utm   = array_filter( explode( '|', $r['utm'] ) );
		?>
	<p><a href="<?php echo esc_url( wp_get_referer() ?: self::url() ); ?>">&larr; Back to the list</a></p>
	<div class="card">
		<div class="kpis">
			<div class="kpi"><span class="muted">Started</span><b><?php echo esc_html( self::when( $r['started_at'], 'D j M, H:i' ) ); ?></b></div>
			<div class="kpi"><span class="muted">Device</span><b><?php echo esc_html( $r['device'] ); ?></b></div>
			<div class="kpi"><span class="muted">Came from</span><b><?php echo esc_html( $r['source'] . ( $r['is_ad'] ? ' (ad)' : '' ) ); ?></b><span class="muted"><?php echo esc_html( trim( $r['ref_host'] . ' ' . implode( ' / ', $utm ) ) ); ?></span></div>
			<div class="kpi"><span class="muted">Pages</span><b><?php echo (int) $r['pages']; ?></b><span class="muted"><?php echo esc_html( self::secs( strtotime( $r['last_at'] ) - $t0 ) ); ?> in total</span></div>
			<div class="kpi"><span class="muted"><?php echo $r['ordered'] ? 'Result' : 'Stopped at'; ?></span><b><?php echo esc_html( $r['ordered'] ? 'Ordered ' . self::money( $r['order_value'] ) : ( $r['stage'] ?: 'in progress' ) ); ?></b></div>
		</div>
		<?php if ( ! $r['ordered'] && $r['reason'] ) : ?>
		<p style="margin-top:14px"><strong>Likely reason: <?php echo esc_html( ATS_WNS_Journey_Classify::label( $r['reason'] ) ); ?></strong><?php echo $r['reason_note'] ? ' (' . esc_html( $r['reason_note'] ) . ')' : ''; ?><br><span class="fix">Suggested fix: <?php echo esc_html( ATS_WNS_Journey_Classify::fix( $r['reason'] ) ); ?></span></p>
		<?php elseif ( ! $r['classified_at'] ) : ?>
		<p class="muted" style="margin-top:14px">This visit is still going (or ended less than 30 minutes ago), so it has no reason yet.</p>
		<?php endif; ?>
	</div>
	<div class="card">
		<h2 style="margin-top:0">Timeline</h2>
		<div class="wrapx"><table class="tl">
			<tr><th>Time</th><th>What happened</th><th>Page</th></tr>
			<?php foreach ( $steps as $s ) :
				$bad = in_array( $s['ev'], array( 'co_error', 'pay_error', 'pay_failed', 'jserr', 'rage', 'dead', 'coupon_fail', 'slow' ), true );
				?>
			<tr class="<?php echo esc_attr( trim( ( 'server' === $s['layer'] ? 'server ' : '' ) . ( $bad ? 'bad' : '' ) ) ); ?>">
				<td class="t"><?php echo esc_html( self::when( $s['at'], 'H:i:s' ) ); ?><br>+<?php echo esc_html( self::secs( max( 0, strtotime( $s['at'] ) - $t0 ) ) ); ?></td>
				<td><?php echo esc_html( self::step_text( $s ) ); ?></td>
				<td class="muted"><?php echo esc_html( $s['path'] ); ?></td>
			</tr>
			<?php endforeach; ?>
		</table></div>
		<p class="muted">Shaded yellow: recorded by the server (basket, coupons, checkout, payment). Red: something went wrong. Times are UK time.</p>
	</div>
		<?php
	}

	private static function funnel_table( array $rows, string $label ): void {
		echo '<div class="wrapx"><table><tr><th>' . esc_html( $label ) . '</th><th class="n">Visits</th><th class="n">Saw a product</th><th class="n">Basket</th><th class="n">Checkout</th><th class="n">Ordered</th><th class="n">Visit to order</th></tr>';
		$pct = function ( $a, $b ) {
			return $b ? round( 100 * $a / $b ) . '%' : '-';
		};
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td class="n">%d</td><td class="n">%d <span class="muted">%s</span></td><td class="n">%d <span class="muted">%s</span></td><td class="n">%d <span class="muted">%s</span></td><td class="n">%d <span class="muted">%s</span></td><td class="n"><strong>%s</strong></td></tr>',
				esc_html( $r['k'] ), (int) $r['visits'], (int) $r['product'], esc_html( $pct( $r['product'], $r['visits'] ) ), (int) $r['basket'], esc_html( $pct( $r['basket'], $r['product'] ) ), (int) $r['checkout'], esc_html( $pct( $r['checkout'], $r['basket'] ) ), (int) $r['ordered'], esc_html( $pct( $r['ordered'], $r['checkout'] ) ), esc_html( $pct( $r['ordered'], $r['visits'] ) )
			);
		}
		echo '</table></div><p class="muted">Each step is a share of the step before it.</p>';
	}

	private static function screen_funnel(): void {
		$f = self::filters();
		list( $a, $b ) = self::range( $f['from'], $f['to'] );
		?>
	<div class="card"><form method="get" class="filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>"><input type="hidden" name="view" value="funnel">
		<label>From<input type="date" name="from" value="<?php echo esc_attr( $f['from'] ); ?>"></label>
		<label>To<input type="date" name="to" value="<?php echo esc_attr( $f['to'] ); ?>"></label>
		<button class="button button-primary">Show</button>
	</form></div>
	<div class="card"><h2 style="margin-top:0">By device</h2><?php self::funnel_table( self::funnel( $a, $b, 'device' ), 'Device' ); ?></div>
	<div class="card"><h2 style="margin-top:0">By source</h2><?php self::funnel_table( self::funnel( $a, $b, 'source' ), 'Source' ); ?></div>
		<?php
	}

	private static function reasons_block( array $top, bool $with_prev = true ): void {
		if ( ! $top ) {
			echo '<p>No dropped visits yet.</p>';
			return;
		}
		$max = max( array_column( $top, 'n' ) );
		echo '<div class="wrapx"><table><tr><th>Reason</th><th>Stage</th><th class="n">Visits</th>' . ( $with_prev ? '<th class="n">Week before</th><th class="n">Change</th>' : '' ) . '<th class="n">Left in baskets</th><th style="width:22%"></th><th>Examples</th></tr>';
		foreach ( $top as $r ) {
			$diff = $r['n'] - $r['prev'];
			echo '<tr><td><strong>' . esc_html( $r['label'] ) . '</strong><div class="fix">' . esc_html( $r['fix'] ) . '</div></td><td>' . esc_html( $r['stage'] ) . '</td><td class="n">' . (int) $r['n'] . '</td>';
			if ( $with_prev ) {
				echo '<td class="n">' . (int) $r['prev'] . '</td><td class="n">' . esc_html( ( $diff > 0 ? '+' : '' ) . $diff ) . '</td>';
			}
			echo '<td class="n">' . esc_html( $r['basket'] > 0 ? self::money( $r['basket'] ) : '' ) . '</td><td><div class="bar" style="width:' . esc_attr( (string) round( 100 * $r['n'] / max( 1, $max ) ) ) . '%"></div></td><td>';
			foreach ( $r['examples'] as $k => $jid ) {
				echo '<a href="' . esc_url( self::session_url( $jid ) ) . '">' . ( $k + 1 ) . '</a> ';
			}
			echo '</td></tr>';
		}
		echo '</table></div>';
	}

	private static function screen_week(): void {
		$d = new DateTime( 'now', self::tz() );
		$d->modify( 'monday this week' );
		$w = self::build_week( $d->format( 'Y-m-d' ) );
		$f = $w['funnel'];
		?>
	<div class="card">
		<h2 style="margin-top:0">This week so far (<?php echo esc_html( wp_date( 'j M', strtotime( $w['week_start'] ) ) ); ?> to today)</h2>
		<div class="kpis">
			<?php foreach ( array( 'visits' => 'Visits', 'product' => 'Saw a product', 'basket' => 'Basket', 'checkout' => 'Checkout', 'ordered' => 'Ordered' ) as $k => $l ) : ?>
			<div class="kpi"><span class="muted"><?php echo esc_html( $l ); ?></span><b><?php echo (int) $f[ $k ]; ?></b></div>
			<?php endforeach; ?>
		</div>
	</div>
	<div class="card">
		<h2 style="margin-top:0">Top reasons this week</h2>
		<p class="muted">Visits that reached a product page or further, compared with the whole of last week.</p>
		<?php self::reasons_block( $w['top'] ); ?>
		<?php $b = $w['bounces']; ?>
		<p class="muted">Before a product page: <?php echo (int) $b['bounce']; ?> left after one page, <?php echo (int) $b['ad_bounce']; ?> left an ad landing page straight away, <?php echo (int) $b['search_none']; ?> searched and found nothing, <?php echo (int) $b['browse_no_product']; ?> browsed without opening a product.</p>
	</div>
		<?php
	}

	private static function screen_reports(): void {
		global $wpdb;
		$t    = ATS_WNS_Journey_Store::weekly();
		$list = $wpdb->get_results( "SELECT week_start, created_at, emailed FROM {$t} ORDER BY week_start DESC LIMIT 60", ARRAY_A );
		$sel  = isset( $_GET['w'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['w'] ) ? $_GET['w'] : ( $list[0]['week_start'] ?? '' );
		$row  = $sel ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE week_start = %s", $sel ), ARRAY_A ) : null;
		$next = wp_next_scheduled( 'ats_wns_weekly' );
		?>
	<div class="card">
		<p>A report for the previous week (Monday to Sunday) is saved every Monday morning and emailed to Red Frog. <?php echo $next ? 'Next: ' . esc_html( wp_date( 'D j M H:i', $next ) ) . '.' : ''; ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<?php wp_nonce_field( 'ats_wns_j_week' ); ?><input type="hidden" name="action" value="ats_wns_j_week">
			<button class="button">Save this week so far</button> <button class="button" name="last" value="1">Rebuild last week</button>
		</form>
		<?php if ( $list ) : ?>
		<p><?php foreach ( $list as $l ) : ?>
			<a class="button<?php echo $l['week_start'] === $sel ? ' button-primary' : ''; ?>" href="<?php echo esc_url( self::url( array( 'view' => 'reports', 'w' => $l['week_start'] ) ) ); ?>">w/c <?php echo esc_html( wp_date( 'j M Y', strtotime( $l['week_start'] ) ) ); ?></a>
		<?php endforeach; ?></p>
		<?php endif; ?>
	</div>
		<?php
		if ( ! $row ) {
			echo '<div class="card"><p>No weekly reports yet.</p></div>';
			return;
		}
		$w = json_decode( $row['data'], true );
		$f = $w['funnel'];
		?>
	<div class="card">
		<h2 style="margin-top:0">Week of <?php echo esc_html( wp_date( 'j M', strtotime( $w['week_start'] ) ) . ' to ' . wp_date( 'j M Y', strtotime( $w['week_end'] ) ) ); ?></h2>
		<p class="muted">Saved <?php echo esc_html( self::when( $row['created_at'] ) ); ?><?php echo $row['emailed'] ? ', emailed' : ''; ?>.</p>
		<div class="kpis">
			<?php foreach ( array( 'visits' => 'Visits', 'product' => 'Saw a product', 'basket' => 'Basket', 'checkout' => 'Checkout', 'ordered' => 'Ordered' ) as $k => $l ) : ?>
			<div class="kpi"><span class="muted"><?php echo esc_html( $l ); ?></span><b><?php echo (int) $f[ $k ]; ?></b></div>
			<?php endforeach; ?>
		</div>
		<h3>Top 5 reasons</h3>
		<?php self::reasons_block( $w['top'] ); ?>
		<h3>By device</h3>
		<?php self::funnel_table( $w['device'], 'Device' ); ?>
		<h3>By source</h3>
		<?php self::funnel_table( $w['source'], 'Source' ); ?>
	</div>
		<?php
	}

	private static function screen_help(): void {
		?>
	<div class="card">
		<h2 style="margin-top:0">How it works</h2>
		<p>Visitors who accept analytics cookies get a visit number (a cookie that lasts 30 minutes from their last click). The site then notes each page they open, how long they stay and how far they scroll, options they pick, the delivery cost they are shown, coupons, checkout fields they reach (the field name, never what they type), errors, pop-ups, clicks that did nothing, and whether they order. Visitors who decline are not followed; the basket and checkout counts on the Why no sale page still include them.</p>
		<p>When a visit has been quiet for 30 minutes it gets a stage (how far it got) and the most likely reason it stopped, using the rules below in order. Staff and bots are left out. Everything is deleted after 90 days.</p>
		<h3>Reasons, in the order they are checked</h3>
		<table><tr><th>Stage</th><th>Reason</th><th>Rule</th></tr>
		<?php
		$rules = array(
			array( 'checkout', 'payment_failed', 'A payment failed or the card box showed an error.' ),
			array( 'checkout', 'checkout_error', 'The checkout showed an error (terms, missing field, email, phone, postcode, session) and they did not order.' ),
			array( 'checkout / basket', 'coupon_hunt', 'A coupon was refused, or the coupon box was the last thing they touched.' ),
			array( 'checkout', 'left_card', 'The last thing touched was the card details.' ),
			array( 'checkout', 'left_address', 'The last thing touched was an address or contact field.' ),
			array( 'any', 'js_error', 'A script error happened on the page they left from.' ),
			array( 'any', 'popup_exit', 'A pop-up appeared on the last page and they left without doing anything else (closing it and staying over 10 seconds does not count).' ),
			array( 'any', 'frustration', 'Rage clicks (3 in under a second) or a click that did nothing on the last page.' ),
			array( 'checkout', 'checkout_shipping', 'They saw the delivery cost at checkout and touched no fields.' ),
			array( 'checkout', 'checkout_idle', 'Opened checkout, nothing else.' ),
			array( 'basket', 'basket_removed', 'They emptied the basket.' ),
			array( 'basket', 'basket_shipping', 'Last page was the basket, with a delivery cost shown.' ),
			array( 'basket', 'basket_idle', 'Added to basket and never opened checkout.' ),
			array( 'product', 'ad_bounce', 'Came from an ad and left from the first page.' ),
			array( 'product', 'variation_no_add', 'Picked an option and did not add it.' ),
			array( 'product / visit', 'slow_page', 'The last page took over 5 seconds to load.' ),
			array( 'product', 'product_price', 'Stayed 20 seconds or more on the last product, then left.' ),
			array( 'product', 'product_glance', 'Looked at a product for under 20 seconds.' ),
			array( 'visit', 'search_none', 'Their last search found nothing.' ),
			array( 'visit', 'bounce', 'Left after one page.' ),
			array( 'visit', 'browse_no_product', 'Opened several pages but no product.' ),
		);
		foreach ( $rules as $r ) {
			echo '<tr><td>' . esc_html( $r[0] ) . '</td><td><strong>' . esc_html( ATS_WNS_Journey_Classify::label( $r[1] ) ) . '</strong></td><td>' . esc_html( $r[2] ) . '</td></tr>';
		}
		?>
		</table>
		<h3>Weekly routine</h3>
		<ol><li>Open <em>Weekly reports</em> (or the Monday email) and read the top 5 reasons.</li><li>Open two or three example timelines for each to see what actually happened.</li><li>Fix the biggest one, note the date, and compare next week's count.</li></ol>
	</div>
		<?php
	}
}
