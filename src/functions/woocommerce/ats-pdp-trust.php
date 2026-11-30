<?php
/**
 * Trust strip under the add to basket button (sales recovery batch 2).
 *
 * Only facts that are already stated on the site:
 *  - UK orders go out tracked and signed for (Delivery page)
 *  - 14 days to cancel and return (Returns page)
 *  - UK based, in Kent (About page)
 *  - Secure payments (already shown in the site footer)
 *
 * No review counts, no years-trading figure and no stock claims. To add a
 * "trading since" line later, use the `ats_trust_items` filter once the year is
 * confirmed.
 *
 * @package skylinewp-dev-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print the strip.
 *
 * @return void
 */
function ats_render_trust_strip() {
	$page = static function ( $slug ) {
		$p = get_page_by_path( $slug );
		return $p ? get_permalink( $p ) : '';
	};

	$items = array(
		array( 'icon' => 'truck', 'text' => 'Tracked and signed for UK delivery', 'url' => $page( 'delivery' ) ),
		array( 'icon' => 'return', 'text' => '14 day returns', 'url' => $page( 'returns' ) ),
		array( 'icon' => 'flag', 'text' => 'UK based, in Kent', 'url' => $page( 'about-us' ) ),
		array( 'icon' => 'lock', 'text' => 'Secure payments', 'url' => '' ),
	);
	$items = apply_filters( 'ats_trust_items', $items );

	$icons = array(
		'truck'  => '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7zM7 19a1.8 1.8 0 100-3.6A1.8 1.8 0 007 19zm10 0a1.8 1.8 0 100-3.6 1.8 1.8 0 000 3.6z"/>',
		'return' => '<path d="M9 14L4 9l5-5M4 9h10a6 6 0 010 12h-3"/>',
		'flag'   => '<path d="M12 21s-7-6.2-7-11a7 7 0 0114 0c0 4.8-7 11-7 11zm0-8.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z"/>',
		'lock'   => '<path d="M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 017 0v3"/>',
	);

	echo '<ul class="ats-trust-strip" aria-label="Why buy from us">';
	foreach ( $items as $item ) {
		$svg  = isset( $icons[ $item['icon'] ] ) ? '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icons[ $item['icon'] ] . '</svg>' : '';
		$text = esc_html( $item['text'] );
		if ( ! empty( $item['url'] ) ) {
			$text = '<a href="' . esc_url( $item['url'] ) . '">' . $text . '</a>';
		}
		echo '<li>' . $svg . '<span>' . $text . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above, static SVG.
	}
	echo '</ul>';
}

add_action(
	'wp_head',
	function () {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		?>
<style id="ats-trust-strip-css">
.ats-trust-strip{list-style:none;margin:14px 0 0!important;padding:12px 14px;display:grid;grid-template-columns:1fr 1fr;gap:8px 14px;background:#f6f3f5;border-radius:8px;font-size:13px;line-height:1.3;color:#373737}
.ats-trust-strip li{display:flex;align-items:center;gap:8px;margin:0;padding:0}
.ats-trust-strip svg{flex:none;color:#594652}
.ats-trust-strip a{color:inherit;text-decoration:none}
.ats-trust-strip a:hover{text-decoration:underline}
@media (max-width:420px){.ats-trust-strip{font-size:12px;padding:10px 12px;gap:6px 10px}}
</style>
		<?php
	},
	31
);
