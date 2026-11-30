<?php
/**
 * Phone first screen (sales recovery batch 2).
 *
 * On a phone the product page used to open with a tall clearance bar, a big logo
 * row, the search box and a category bar, so no product image, name or price was
 * visible. This trims the header and puts the image, name, price and add to
 * basket first. Phones only (767px and under). Desktop is untouched.
 *
 * CSS only (printed in the head), so it needs no build step. Kill switch:
 * define( 'ATS_MOBILE_FIRST_SCREEN_DISABLED', true );
 *
 * @package skylinewp-dev-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'ATS_MOBILE_FIRST_SCREEN_DISABLED' ) && ATS_MOBILE_FIRST_SCREEN_DISABLED ) {
	return;
}

add_action(
	'wp_head',
	function () {
		if ( is_admin() ) {
			return;
		}
		?>
<style id="ats-mobile-first-screen-css">
@media (max-width:767px){
	/* Clearance bar: one slim row. */
	#ats-clearance-bar .ats-clearance-bar__inner{flex-direction:row!important;align-items:center!important;justify-content:center!important;padding:5px 40px 5px 12px!important;gap:8px!important;flex-wrap:nowrap!important}
	#ats-clearance-bar .ats-clearance-bar__text{font-size:12px!important;line-height:1.2!important;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0;flex:0 1 auto}
	#ats-clearance-bar .ats-clearance-bar__flash{display:none!important}
	#ats-clearance-bar .ats-clearance-bar__cta{font-size:11px!important;padding:5px 10px!important;min-height:0!important;line-height:1.2!important;flex:0 0 auto;white-space:nowrap}
	#ats-clearance-bar .ats-clearance-bar__close{top:50%!important;transform:translateY(-50%)}
	/* Header: smaller logo row and search. */
	.md\:hidden > .container.my-2{margin-top:2px;margin-bottom:2px}
	.md\:hidden .rfs-ref-header-logo{width:46px!important;height:46px!important}
	.md\:hidden > .container.pt-2{padding-top:2px;padding-bottom:4px}
	.md\:hidden .rfs-ref-search-bar{height:40px}
	.md\:hidden .js-search-category-btn{height:40px}
	/* Product page: image, name, price, add to basket come first. */
	body.single-product .rfs-ref-single-product-container{padding-top:6px;padding-bottom:24px}
	body.single-product .rfs-ref-single-product-container .lg\:col-span-5 > .mb-10{display:none}
	body.single-product .grid.lg\:grid-cols-10{display:flex;flex-direction:column;gap:10px;margin-bottom:24px}
	body.single-product .grid.lg\:grid-cols-10 > div:first-child,
	body.single-product #ats-single-product-info,
	body.single-product #ats-single-product-info > .space-y-4{display:contents}
	body.single-product #ats-single-product-info > .space-y-4 > *{margin-top:0!important;margin-bottom:0;order:20}
	body.single-product .grid.lg\:grid-cols-10 > div:first-child > *{order:1}
	body.single-product #ats-single-product-info > .space-y-4 > :first-child{order:2}
	body.single-product #ats-single-product-info > .space-y-4 > .rfs-ref-price-stock-row{order:4}
	body.single-product #ats-single-product-info > .space-y-4 > #ats-product-price-inc-vat{order:5}
	body.single-product #ats-single-product-info > .space-y-4 > .ats-product-form{order:6}
	body.single-product #ats-single-product-info > .space-y-4 > .ats-trust-strip{order:7}
	body.single-product .rfs-ref-product-gallery{margin-bottom:0}
	body.single-product .rfs-ref-product-main-slider{margin-bottom:6px!important}
	body.single-product .rfs-ref-product-main-slider .splide__slide{aspect-ratio:auto!important;height:min(33vh,250px)}
	body.single-product .rfs-ref-product-main-image{object-fit:contain!important;max-height:min(33vh,250px)}
	body.single-product .single-product-title{font-size:1.15rem;line-height:1.3}
}
</style>
		<?php
	},
	30
);
