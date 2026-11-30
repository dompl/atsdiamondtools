<?php
/**
 * Better product search (sales recovery batch 2).
 *
 * Works for the results page and the live search box (both use WP_Query with `s`).
 *  - Every word must match somewhere: title, description, excerpt, SKU (also
 *    variation SKUs), category, tag, brand, any attribute value, variation names.
 *  - Sizes are normalised: "82 mm", "82mm" and "82MM" are the same thing.
 *  - A short list of word-form synonyms (hole saw = holesaw, disk = disc...).
 *  - If nothing matches every word, it drops the sizes, then falls back to any
 *    word, and says so on the results page.
 *  - Logs searches to a small table; WooCommerce > Search log shows what people
 *    could not find.
 *  - Empty results page offers categories and the phone number.
 *
 * Kill switch: define( 'ATS_PRODUCT_SEARCH_DISABLED', true );
 *
 * @package skylinewp-dev-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'ATS_PRODUCT_SEARCH_DISABLED' ) && ATS_PRODUCT_SEARCH_DISABLED ) {
	return;
}

/* ---------- Synonyms and brand redirects ---------- */

/**
 * Word-form synonyms: a phrase in the search is replaced by the product wording.
 */
function ats_search_synonyms() {
	return apply_filters(
		'ats_search_synonyms',
		array(
			'hole saw'   => 'holesaw',
			'hole saws'  => 'holesaw',
			'holesaws'   => 'holesaw',
			'disk'       => 'disc',
			'disks'      => 'disc',
			'discs'      => 'disc',
			'coring'     => 'core',
			'corebit'    => 'core drill',
			'core bit'   => 'core drill',
			'core bits'  => 'core drill',
			'cupwheel'   => 'cup wheel',
			'polishing pad' => 'polishing pads',
		)
	);
}

/**
 * Brands we do not stock but people search for. The search shows our own
 * products of that type and says plainly that we do not sell the brand.
 * Words here must be true of the catalogue (checked: no product mentions them).
 */
function ats_search_brand_redirects() {
	return apply_filters(
		'ats_search_brand_redirects',
		array(
			'rubi' => array( 'label' => 'Rubi', 'words' => array( 'tile', 'blade' ), 'cat' => 'cutting' ),
		)
	);
}

/**
 * Turn a raw search into tokens. Returns array( tokens, size_tokens, brand ).
 */
function ats_search_tokens( $raw ) {
	$q = strtolower( trim( wp_strip_all_tags( (string) $raw ) ) );
	$q = preg_replace( '/(\d)\s*(mm|cm)\b/i', '$1$2', $q ); // 82 mm -> 82mm.
	$q = str_replace( array( '"', "'", ',' ), ' ', $q );
	foreach ( ats_search_synonyms() as $from => $to ) {
		$q = preg_replace( '/(?<![a-z0-9])' . preg_quote( $from, '/' ) . '(?![a-z0-9])/', $to, $q );
	}
	$brand  = '';
	$brands = ats_search_brand_redirects();
	$words  = preg_split( '/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY );
	$stop   = array( 'the', 'a', 'an', 'and', 'for', 'of', 'to', 'with', 'in', 'on' );
	$tokens = array();
	foreach ( $words as $w ) {
		if ( isset( $brands[ $w ] ) ) {
			$brand = $w;
			foreach ( $brands[ $w ]['words'] as $bw ) {
				$tokens[] = $bw;
			}
			continue;
		}
		if ( in_array( $w, $stop, true ) ) {
			continue;
		}
		$tokens[] = $w;
	}
	$tokens = array_values( array_unique( $tokens ) );
	$sizes  = array_values( array_filter( $tokens, static function ( $t ) {
		return (bool) preg_match( '/^\d+(\.\d+)?(mm|cm)?$/', $t );
	} ) );
	return array( $tokens, $sizes, $brand );
}

/**
 * SQL for one token: matches the product itself, or any child variation, or a term.
 */
function ats_search_token_sql( $token ) {
	global $wpdb;
	$variants = array( $token );
	if ( preg_match( '/^(\d+(?:\.\d+)?)(mm|cm)$/', $token, $m ) ) {
		$variants[] = $m[1] . ' ' . $m[2];
	}
	$parts = array();
	foreach ( $variants as $v ) {
		$like  = '%' . $wpdb->esc_like( $v ) . '%';
		$bound = preg_match( '/^\d+(\.\d+)?$/', $v ); // bare number: whole-number match only.
		if ( $bound ) {
			$re = '(^|[^0-9.])' . preg_quote( $v, '/' ) . '([^0-9]|$)';
			$parts[] = $wpdb->prepare( "({$wpdb->posts}.post_title REGEXP %s OR {$wpdb->posts}.post_excerpt REGEXP %s)", $re, $re );
			$parts[] = $wpdb->prepare(
				"EXISTS (SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent = {$wpdb->posts}.ID AND c.post_type = 'product_variation' AND c.post_status IN ('publish','private') AND (c.post_title REGEXP %s))",
				$re
			);
			$parts[] = $wpdb->prepare(
				"EXISTS (SELECT 1 FROM {$wpdb->posts} c JOIN {$wpdb->postmeta} cm ON cm.post_id = c.ID WHERE c.post_parent = {$wpdb->posts}.ID AND c.post_type = 'product_variation' AND cm.meta_key LIKE 'attribute\\_%%' AND cm.meta_value REGEXP %s)",
				$re
			);
			$parts[] = $wpdb->prepare(
				"EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tr.object_id = {$wpdb->posts}.ID AND tt.taxonomy LIKE 'pa\\_%%' AND (t.name REGEXP %s))",
				$re
			);
			continue;
		}
		$parts[] = $wpdb->prepare( "({$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_excerpt LIKE %s OR {$wpdb->posts}.post_content LIKE %s)", $like, $like, $like );
		$parts[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = {$wpdb->posts}.ID AND pm.meta_key = '_sku' AND pm.meta_value LIKE %s)", $like );
		$parts[] = $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->posts} c LEFT JOIN {$wpdb->postmeta} cm ON cm.post_id = c.ID AND (cm.meta_key = '_sku' OR cm.meta_key LIKE 'attribute\\_%%') WHERE c.post_parent = {$wpdb->posts}.ID AND c.post_type = 'product_variation' AND c.post_status IN ('publish','private') AND (c.post_title LIKE %s OR cm.meta_value LIKE %s))",
			$like,
			$like
		);
		$parts[] = $wpdb->prepare(
			"EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tr.object_id = {$wpdb->posts}.ID AND (tt.taxonomy LIKE 'pa\\_%%' OR tt.taxonomy IN ('product_cat','product_tag','product_brand','pwb-brand')) AND t.name LIKE %s)",
			$like
		);
	}
	return '(' . implode( ' OR ', $parts ) . ')';
}

/**
 * Build the " AND (...)" search clause for a set of tokens.
 */
function ats_search_clause( $tokens, $any = false ) {
	$sql = array();
	foreach ( $tokens as $t ) {
		$sql[] = ats_search_token_sql( $t );
	}
	if ( ! $sql ) {
		return '';
	}
	return ' AND (' . implode( $any ? ' OR ' : ' AND ', $sql ) . ') ';
}

function ats_search_is_product_query( $q ) {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return false;
	}
	if ( ! $q->get( 's' ) || $q->get( 'ats_plain_search' ) ) {
		return false;
	}
	$pt = $q->get( 'post_type' );
	return 'product' === $pt || ( is_array( $pt ) && in_array( 'product', $pt, true ) && 1 === count( $pt ) );
}

add_filter(
	'posts_search',
	function ( $search, $q ) {
		global $wpdb;
		if ( ! ats_search_is_product_query( $q ) ) {
			return $search;
		}
		list( $tokens, $sizes, $brand ) = ats_search_tokens( $q->get( 's' ) );
		if ( ! $tokens ) {
			return $search;
		}
		$base  = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' ";
		$mode  = 'exact';
		$use   = $tokens;
		$any   = false;
		$count = (int) $wpdb->get_var( $base . ats_search_clause( $use ) );
		if ( ! $count && $sizes && count( $tokens ) > count( $sizes ) ) {
			$use   = array_values( array_diff( $tokens, $sizes ) );
			$count = (int) $wpdb->get_var( $base . ats_search_clause( $use ) );
			$mode  = 'without_size';
		}
		if ( ! $count && count( $tokens ) > 1 ) {
			$use   = $tokens;
			$any   = true;
			$count = (int) $wpdb->get_var( $base . ats_search_clause( $use, true ) );
			$mode  = 'any_word';
		}
		if ( ! $count ) {
			$mode = 'none';
		}
		$q->set( 'ats_search_mode', $mode );
		$GLOBALS['ats_search_info'] = array(
			'mode'  => $mode,
			'sizes' => $sizes,
			'brand' => $brand,
			'raw'   => $q->get( 's' ),
			'count' => $count,
		);
		if ( 'none' === $mode ) {
			return ' AND 1=0 ';
		}
		return ats_search_clause( $use, $any );
	},
	20,
	2
);

/* ---------- Log ---------- */

function ats_search_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'ats_search_log';
}

function ats_search_log_install() {
	global $wpdb;
	if ( get_option( 'ats_search_log_db' ) === '1' ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t = ats_search_log_table();
	dbDelta( "CREATE TABLE {$t} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		searched_at datetime NOT NULL,
		term varchar(120) NOT NULL,
		results int(10) unsigned NOT NULL DEFAULT 0,
		mode varchar(16) NOT NULL DEFAULT '',
		source varchar(8) NOT NULL DEFAULT 'page',
		device varchar(8) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		KEY searched_at (searched_at),
		KEY term (term(40))
	) " . $wpdb->get_charset_collate() . ';' );
	update_option( 'ats_search_log_db', '1', false );
}
add_action( 'init', 'ats_search_log_install' );

function ats_search_log( $term, $results, $mode, $source ) {
	global $wpdb;
	$term = trim( preg_replace( '/\s+/', ' ', strtolower( wp_strip_all_tags( (string) $term ) ) ) );
	if ( strlen( $term ) < 2 || wp_is_json_request() && 'live' !== $source ) {
		return;
	}
	// Staff and bots: not logged.
	if ( current_user_can( 'manage_options' ) || ( isset( $_SERVER['HTTP_USER_AGENT'] ) && preg_match( '/bot|crawl|spider|HeadlessChrome|facebookexternalhit/i', $_SERVER['HTTP_USER_AGENT'] ) && ! defined( 'ATS_SEARCH_LOG_ALLOW_HEADLESS' ) ) ) {
		return;
	}
	// Same person, same word, within a minute: once.
	$key = 'ats_sl_' . md5( $term . '|' . ( $_SERVER['REMOTE_ADDR'] ?? '' ) . '|' . $source );
	if ( get_transient( $key ) ) {
		return;
	}
	set_transient( $key, 1, MINUTE_IN_SECONDS );
	$wpdb->insert(
		ats_search_log_table(),
		array(
			'searched_at' => current_time( 'mysql' ),
			'term'        => mb_substr( $term, 0, 120 ),
			'results'     => (int) $results,
			'mode'        => substr( (string) $mode, 0, 16 ),
			'source'      => $source,
			'device'      => wp_is_mobile() ? 'phone' : 'desktop',
		)
	);
}

// Results page.
add_action(
	'wp',
	function () {
		if ( is_admin() || ! is_search() || get_query_var( 'paged' ) > 1 ) {
			return;
		}
		global $wp_query;
		$pt = $wp_query->get( 'post_type' );
		if ( 'product' !== $pt ) {
			return;
		}
		$info = isset( $GLOBALS['ats_search_info'] ) ? $GLOBALS['ats_search_info'] : array( 'mode' => 'exact' );
		$brand = ! empty( $info['brand'] );
		ats_search_log( get_search_query( false ), $brand ? 0 : (int) $wp_query->found_posts, $brand ? 'brand' : $info['mode'], 'page' );
	}
);

// Live search box: log when it finds nothing (partial typing that finds something is not interesting).
add_filter(
	'rest_post_dispatch',
	function ( $result, $server, $request ) {
		if ( '/ats/v1/search' === $request->get_route() && $result instanceof WP_REST_Response ) {
			$d = $result->get_data();
			$q = (string) $request->get_param( 'query' );
			if ( strlen( $q ) >= 3 && isset( $d['total_found'] ) && 0 === (int) $d['total_found'] ) {
				ats_search_log( $q, 0, 'none', 'live' );
			}
		}
		return $result;
	},
	10,
	3
);

/* ---------- Results page messages ---------- */

add_action(
	'ats_search_empty_state',
	function () {
		if ( ! is_search() ) {
			return;
		}
		$info = isset( $GLOBALS['ats_search_info'] ) ? $GLOBALS['ats_search_info'] : array();
		echo '<div class="ats-search-empty" style="max-width:560px;margin:18px auto 0;text-align:left">';
		echo '<p style="margin:0 0 8px">We could not find anything for &ldquo;' . esc_html( get_search_query( false ) ) . '&rdquo;. Try fewer words, or one of these:</p>';
		echo '<ul style="margin:0 0 14px;padding-left:18px">';
		$cats = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'parent' => 0, 'exclude' => array( get_option( 'default_product_cat' ) ), 'orderby' => 'count', 'order' => 'DESC', 'number' => 8 ) );
		if ( ! is_wp_error( $cats ) ) {
			foreach ( $cats as $c ) {
				if ( in_array( $c->slug, array( 'uncategorized', 'pro-kits' ), true ) ) {
					continue;
				}
				echo '<li><a href="' . esc_url( get_term_link( $c ) ) . '">' . esc_html( $c->name ) . '</a></li>';
			}
		}
		echo '</ul>';
		echo '<p style="margin:0">Cannot find the size or tool you need? Call us on <a href="tel:02031301720">0203 130 1720</a> or email <a href="mailto:info@atsdiamondtools.co.uk">info@atsdiamondtools.co.uk</a>.</p>';
		echo '</div>';
	}
);

add_action(
	'ats_search_notice',
	function () {
		if ( ! is_search() || empty( $GLOBALS['ats_search_info'] ) ) {
			return;
		}
		$i = $GLOBALS['ats_search_info'];
		$m = '';
		if ( ! empty( $i['brand'] ) ) {
			$b = ats_search_brand_redirects();
			$m = 'We do not sell ' . ( $b[ $i['brand'] ]['label'] ?? ucfirst( $i['brand'] ) ) . ' products. Here are our own tile cutting blades.';
		} elseif ( 'without_size' === $i['mode'] ) {
			$m = 'We have no exact match for ' . implode( ', ', $i['sizes'] ) . ', so these are the closest products. Open one to see the sizes it comes in, or call 0203 130 1720.';
		} elseif ( 'any_word' === $i['mode'] ) {
			$m = 'No product matched every word, so these match some of them.';
		}
		if ( $m ) {
			echo '<p class="ats-search-note" style="margin:0 0 14px;width:100%;padding:10px 12px;background:#f6f3f5;border-radius:8px;font-size:14px">' . esc_html( $m ) . '</p>';
		}
	}
);

/* ---------- Admin view ---------- */

add_action(
	'admin_menu',
	function () {
		add_submenu_page( 'woocommerce', 'Search log', 'Search log', 'manage_woocommerce', 'ats-search-log', 'ats_search_log_page' );
	}
);

function ats_search_log_page() {
	global $wpdb;
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$t = ats_search_log_table();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE searched_at < %s", gmdate( 'Y-m-d', strtotime( '-180 days' ) ) ) );
	$days = isset( $_GET['days'] ) ? max( 1, min( 180, (int) $_GET['days'] ) ) : 30;
	$from = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	echo '<div class="wrap"><h1>Search log</h1>';
	echo '<p>What visitors typed into the shop search. &ldquo;Found nothing&rdquo; is what to fix first: add the product, add the word to the product name, or tell me and I will add a synonym. Last ' . (int) $days . ' days. ';
	foreach ( array( 7, 30, 90, 180 ) as $d ) {
		echo '<a href="' . esc_url( add_query_arg( array( 'page' => 'ats-search-log', 'days' => $d ), admin_url( 'admin.php' ) ) ) . '">' . (int) $d . 'd</a> ';
	}
	echo '</p>';
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term, COUNT(*) searches, SUM(results=0) nothing, MAX(searched_at) last_seen, SUM(device='phone') phone FROM {$t} WHERE searched_at >= %s GROUP BY term ORDER BY SUM(results=0) DESC, searches DESC LIMIT 200", $from ) );
	echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Search</th><th>Times searched</th><th>Found nothing</th><th>On a phone</th><th>Last</th></tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="5">No searches logged yet.</td></tr>';
	}
	foreach ( $rows as $r ) {
		echo '<tr><td>' . esc_html( $r->term ) . '</td><td>' . (int) $r->searches . '</td><td>' . ( (int) $r->nothing ? '<strong>' . (int) $r->nothing . '</strong>' : '0' ) . '</td><td>' . (int) $r->phone . '</td><td>' . esc_html( $r->last_seen ) . '</td></tr>';
	}
	echo '</tbody></table></div>';
}
