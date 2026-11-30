<?php
/**
 * WooCommerce → Why no sale. Staff-only report read straight from the events table.
 * Sessions are counted by distinct sid; "tried" means the visitor hit an error,
 * a failed payment or placed an order.
 */
defined( 'ABSPATH' ) || exit;

class ATS_WNS_Report {

	const SLUG    = 'ats-why-no-sale';
	const DEVICES = array( 'phone', 'tablet', 'desktop' );

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_ats_wns_clarity', array( __CLASS__, 'save_clarity' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'woocommerce', 'Why no sale', 'Why no sale', 'manage_woocommerce', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function save_clarity(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'ats_wns_clarity' );
		$id = isset( $_POST['clarity_id'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['clarity_id'] ) ) ) : '';
		$ok = '' === $id || preg_match( '/^[a-z0-9]{6,20}$/i', $id );
		if ( $ok ) {
			update_option( ATS_WNS_Clarity::OPTION, $id, true );
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'clarity' => $ok ? 'saved' : 'bad' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function since( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	private static function funnel( string $since ): array {
		global $wpdb;
		$t    = ATS_WNS_Store::table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT device,
				COUNT(DISTINCT CASE WHEN event='cart_add' THEN sid END) AS basket,
				COUNT(DISTINCT CASE WHEN event='checkout_view' THEN sid END) AS checkout,
				COUNT(DISTINCT CASE WHEN event IN ('checkout_error','client_error','payment_failed','order_placed') THEN sid END) AS tried,
				COUNT(DISTINCT CASE WHEN event='order_placed' THEN sid END) AS ordered
			FROM {$t} WHERE created_at >= %s GROUP BY device",
			$since
		), ARRAY_A );
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r['device'] ] = array_map( 'intval', $r );
		}
		return $out;
	}

	private static function errors( string $since ): array {
		global $wpdb;
		$t = ATS_WNS_Store::table();
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT detail, COUNT(DISTINCT sid) AS total,
				COUNT(DISTINCT CASE WHEN device='phone' THEN sid END) AS phone,
				COUNT(DISTINCT CASE WHEN device='tablet' THEN sid END) AS tablet,
				COUNT(DISTINCT CASE WHEN device='desktop' THEN sid END) AS desktop,
				MAX(created_at) AS last_seen
			FROM {$t} WHERE created_at >= %s AND event IN ('checkout_error','client_error','payment_failed')
			GROUP BY detail ORDER BY total DESC LIMIT 25",
			$since
		), ARRAY_A );
	}

	/** Sessions that never placed an order in the window. */
	private static function no_order_sql(): string {
		$t = ATS_WNS_Store::table();
		return "NOT EXISTS (SELECT 1 FROM {$t} o WHERE o.sid = e.sid AND o.event = 'order_placed' AND o.created_at >= %s)";
	}

	private static function last_fields( string $since ): array {
		global $wpdb;
		$t    = ATS_WNS_Store::table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.detail, e.device, e.value FROM {$t} e
			WHERE e.event = 'field_last' AND e.created_at >= %s AND " . self::no_order_sql(),
			$since,
			$since
		), ARRAY_A );
		$by = array();
		foreach ( $rows as $r ) {
			$k = $r['detail'] ?: '(none)';
			$by[ $k ]['n'][ $r['device'] ] = ( $by[ $k ]['n'][ $r['device'] ] ?? 0 ) + 1;
			$by[ $k ]['secs'][]            = (float) $r['value'];
		}
		foreach ( $by as $k => $v ) {
			sort( $v['secs'] );
			$c                    = count( $v['secs'] );
			$by[ $k ]['total']    = $c;
			$by[ $k ]['median']   = $c ? ( $c % 2 ? $v['secs'][ intdiv( $c, 2 ) ] : ( $v['secs'][ $c / 2 - 1 ] + $v['secs'][ $c / 2 ] ) / 2 ) : 0;
		}
		uasort( $by, function ( $a, $b ) {
			return $b['total'] <=> $a['total'];
		} );
		return array_slice( $by, 0, 20, true );
	}

	private static function exit_pages( string $since ): array {
		global $wpdb;
		$t = ATS_WNS_Store::table();
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT e.detail, COUNT(*) AS total FROM {$t} e
			JOIN (SELECT sid, MAX(id) AS id FROM {$t} WHERE event = 'exit_page' AND created_at >= %s GROUP BY sid) l ON l.id = e.id
			WHERE " . self::no_order_sql() . " GROUP BY e.detail ORDER BY total DESC LIMIT 20",
			$since,
			$since
		), ARRAY_A );
	}

	private static function baskets( string $since ): array {
		global $wpdb;
		$t    = ATS_WNS_Store::table();
		$idle = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT e.sid, MAX(e.created_at) AS last_at, MIN(e.created_at) AS first_at,
				SUBSTRING_INDEX(GROUP_CONCAT(e.device ORDER BY e.id DESC), ',', 1) AS device,
				SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(e.source,'') ORDER BY e.id), ',', 1) AS source,
				MAX(CASE WHEN e.event='cart_add' THEN e.value END) AS basket,
				SUBSTRING_INDEX(GROUP_CONCAT(DISTINCT CASE WHEN e.event='cart_add' THEN REPLACE(e.detail, '|', '/') END SEPARATOR '|'), '|', 4) AS products,
				MAX(e.event='checkout_view') AS saw_checkout,
				MAX(e.event IN ('checkout_error','client_error','payment_failed')) AS hit_error,
				SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN e.event IN ('checkout_error','client_error','payment_failed') THEN REPLACE(e.detail, '|', '/') END ORDER BY e.id DESC SEPARATOR '|'), '|', 1) AS last_error
			FROM {$t} e
			WHERE e.created_at >= %s AND " . self::no_order_sql() . "
			GROUP BY e.sid
			HAVING basket IS NOT NULL AND last_at < %s
			ORDER BY last_at DESC LIMIT 100",
			$since,
			$since,
			$idle
		), ARRAY_A );
	}

	private static function pct( int $part, int $whole ): string {
		return $whole ? round( 100 * $part / $whole ) . '%' : '–';
	}

	private static function when( string $gmt ): string {
		return esc_html( get_date_from_gmt( $gmt, 'j M H:i' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$days  = isset( $_GET['days'] ) ? (int) $_GET['days'] : 30;
		$days  = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$since = self::since( $days );

		$funnel  = self::funnel( $since );
		$errors  = self::errors( $since );
		$fields  = self::last_fields( $since );
		$exits   = self::exit_pages( $since );
		$baskets = self::baskets( $since );
		$base    = admin_url( 'admin.php?page=' . self::SLUG );
		?>
<div class="wrap ats-wns">
	<style>
		.ats-wns table{border-collapse:collapse;background:#fff;margin:8px 0 24px;min-width:520px}
		.ats-wns th,.ats-wns td{border:1px solid #dcdcde;padding:6px 10px;text-align:left;vertical-align:top}
		.ats-wns th{background:#f6f7f7}
		.ats-wns td.n{text-align:right;font-variant-numeric:tabular-nums}
		.ats-wns .muted{color:#646970}
		.ats-wns h2{margin-top:28px}
		.ats-wns .wrapx{overflow-x:auto}
	</style>
	<h1>Why no sale</h1>
	<p>
		<?php foreach ( array( 7, 30, 90 ) as $d ) : ?>
			<a class="button<?php echo $d === $days ? ' button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'days', $d, $base ) ); ?>">Last <?php echo (int) $d; ?> days</a>
		<?php endforeach; ?>
		<span class="muted">&nbsp;Staff and bots are not counted. Data is kept for 90 days.</span>
	</p>

	<h2>Funnel by device</h2>
	<div class="wrapx"><table>
		<tr><th>Device</th><th>Added to basket</th><th>Reached checkout</th><th>Tried to pay</th><th>Ordered</th><th>Basket → order</th></tr>
		<?php
		$tot = array( 'basket' => 0, 'checkout' => 0, 'tried' => 0, 'ordered' => 0 );
		foreach ( self::DEVICES as $dev ) :
			$r = $funnel[ $dev ] ?? array( 'basket' => 0, 'checkout' => 0, 'tried' => 0, 'ordered' => 0 );
			foreach ( $tot as $k => $v ) {
				$tot[ $k ] += $r[ $k ];
			}
			?>
			<tr><td><?php echo esc_html( ucfirst( $dev ) ); ?></td>
				<td class="n"><?php echo (int) $r['basket']; ?></td>
				<td class="n"><?php echo (int) $r['checkout']; ?> <span class="muted">(<?php echo esc_html( self::pct( $r['checkout'], $r['basket'] ) ); ?>)</span></td>
				<td class="n"><?php echo (int) $r['tried']; ?> <span class="muted">(<?php echo esc_html( self::pct( $r['tried'], $r['checkout'] ) ); ?>)</span></td>
				<td class="n"><?php echo (int) $r['ordered']; ?> <span class="muted">(<?php echo esc_html( self::pct( $r['ordered'], $r['tried'] ) ); ?>)</span></td>
				<td class="n"><strong><?php echo esc_html( self::pct( $r['ordered'], $r['basket'] ) ); ?></strong></td></tr>
		<?php endforeach; ?>
		<tr><th>All</th><th class="n"><?php echo (int) $tot['basket']; ?></th><th class="n"><?php echo (int) $tot['checkout']; ?></th><th class="n"><?php echo (int) $tot['tried']; ?></th><th class="n"><?php echo (int) $tot['ordered']; ?></th><th class="n"><?php echo esc_html( self::pct( $tot['ordered'], $tot['basket'] ) ); ?></th></tr>
	</table></div>
	<p class="muted">Each stage counts visitors (one browser session), not page views. Percentages are of the stage before.</p>

	<h2>Checkout and payment errors</h2>
	<?php if ( ! $errors ) : ?>
		<p class="muted">No errors recorded in this period.</p>
	<?php else : ?>
	<div class="wrapx"><table>
		<tr><th>Message</th><th>Visitors</th><th>Phone</th><th>Tablet</th><th>Desktop</th><th>Last seen</th></tr>
		<?php foreach ( $errors as $r ) : ?>
			<tr><td><?php echo esc_html( $r['detail'] ); ?></td><td class="n"><?php echo (int) $r['total']; ?></td><td class="n"><?php echo (int) $r['phone']; ?></td><td class="n"><?php echo (int) $r['tablet']; ?></td><td class="n"><?php echo (int) $r['desktop']; ?></td><td><?php echo self::when( $r['last_seen'] ); ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>

	<h2>Last checkout field before leaving</h2>
	<p class="muted">Visitors who left the checkout page with items in the basket and no order. Browser data, only from visitors who accepted analytics cookies.</p>
	<?php if ( ! $fields ) : ?>
		<p class="muted">Nothing recorded yet.</p>
	<?php else : ?>
	<div class="wrapx"><table>
		<tr><th>Field</th><th>Visitors</th><th>Phone</th><th>Tablet</th><th>Desktop</th><th>Median time on page</th></tr>
		<?php foreach ( $fields as $name => $r ) : ?>
			<tr><td><?php echo esc_html( $name ); ?></td><td class="n"><?php echo (int) $r['total']; ?></td>
			<?php foreach ( self::DEVICES as $dev ) : ?><td class="n"><?php echo (int) ( $r['n'][ $dev ] ?? 0 ); ?></td><?php endforeach; ?>
			<td class="n"><?php echo esc_html( $r['median'] >= 60 ? floor( $r['median'] / 60 ) . 'm ' . ( (int) $r['median'] % 60 ) . 's' : (int) $r['median'] . 's' ); ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>

	<h2>Last page seen with a basket</h2>
	<?php if ( ! $exits ) : ?>
		<p class="muted">Nothing recorded yet.</p>
	<?php else : ?>
	<div class="wrapx"><table>
		<tr><th>Page</th><th>Visitors</th></tr>
		<?php foreach ( $exits as $r ) : ?>
			<tr><td><?php echo esc_html( $r['detail'] ); ?></td><td class="n"><?php echo (int) $r['total']; ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>

	<h2>Abandoned baskets</h2>
	<p class="muted">Sessions with a basket, no order, and nothing for at least an hour. Values exclude VAT. Latest 100.</p>
	<?php if ( ! $baskets ) : ?>
		<p class="muted">None in this period.</p>
	<?php else : ?>
	<div class="wrapx"><table>
		<tr><th>Last activity</th><th>Basket</th><th>Products</th><th>Device</th><th>Came from</th><th>Got to</th><th>Last error</th></tr>
		<?php foreach ( $baskets as $r ) :
			$step = $r['hit_error'] ? 'Payment (error)' : ( $r['saw_checkout'] ? 'Checkout' : 'Basket' );
			?>
			<tr><td><?php echo self::when( $r['last_at'] ); ?></td>
				<td class="n">&pound;<?php echo esc_html( number_format( (float) $r['basket'], 2 ) ); ?></td>
				<td><?php echo esc_html( str_replace( '|', ', ', (string) $r['products'] ) ); ?></td>
				<td><?php echo esc_html( $r['device'] ); ?></td>
				<td><?php echo esc_html( $r['source'] ?: 'unknown' ); ?></td>
				<td><?php echo esc_html( $step ); ?></td>
				<td><?php echo esc_html( (string) $r['last_error'] ); ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>

	<?php self::consent_note( $since ); ?>

	<h2>Microsoft Clarity</h2>
	<?php if ( isset( $_GET['clarity'] ) ) : ?>
		<div class="notice notice-<?php echo 'saved' === $_GET['clarity'] ? 'success' : 'error'; ?> inline"><p><?php echo 'saved' === $_GET['clarity'] ? 'Saved.' : 'That does not look like a Clarity project ID.'; ?></p></div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="ats_wns_clarity">
		<?php wp_nonce_field( 'ats_wns_clarity' ); ?>
		<p><label>Project ID <input type="text" name="clarity_id" value="<?php echo esc_attr( ATS_WNS_Clarity::id() ); ?>" class="regular-text" placeholder="e.g. abcd1234ef"></label>
		<?php submit_button( 'Save', 'secondary', 'submit', false ); ?></p>
		<p class="muted">Recordings load only for visitors who accept analytics cookies. Checkout and account forms are masked. Leave blank to switch Clarity off.</p>
	</form>
</div>
		<?php
	}

	/** Share of sessions with any browser-layer row, i.e. roughly the analytics opt-in rate among basket sessions. */
	private static function consent_note( string $since ): void {
		global $wpdb;
		$t = ATS_WNS_Store::table();
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(DISTINCT CASE WHEN event='checkout_view' THEN sid END) AS all_s,
				COUNT(DISTINCT CASE WHEN layer='browser' THEN sid END) AS br
			FROM {$t} WHERE created_at >= %s",
			$since
		), ARRAY_A );
		if ( $r && (int) $r['all_s'] ) {
			printf( '<p class="muted">Browser data (fields, exit pages, on-page errors) covers about %s of checkout visitors: the ones who accepted analytics cookies.</p>', esc_html( self::pct( (int) $r['br'], (int) $r['all_s'] ) ) );
		}
	}
}
