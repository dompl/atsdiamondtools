<?php
/**
 * Pop-up coordinator (sales recovery batch 2).
 *
 * Rules, enforced on every front-end page:
 *  1. No pop-up on product, basket, checkout or account pages (they can hide the
 *     add to basket button).
 *  2. No pop-up until the visitor has made a cookie choice (cookie `ats_consent`).
 *  3. Only one pop-up per page view (the first one wins; the exit-intent one is
 *     last in line because it only ever fires on desktop mouse movement).
 *
 * The pop-ups themselves (clearance modal, Black Friday / Cyber Monday modal,
 * exit-intent modal) are untouched. Pages are cached by WP Rocket, so the
 * cookie and one-at-a-time rules run in the browser: a tiny script in the head
 * removes a pop-up from the page the moment it is added, before its own script
 * starts. Rules 1 is also applied on the server.
 *
 * Also trims the cookie banner and the clearance bar on phones.
 *
 * Kill switch: define( 'ATS_POPUP_COORDINATOR_DISABLED', true );
 *
 * @package skylinewp-dev-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'ATS_POPUP_COORDINATOR_DISABLED' ) && ATS_POPUP_COORDINATOR_DISABLED ) {
	return;
}

/**
 * Pages where no pop-up may appear.
 *
 * @return bool
 */
function ats_popups_blocked_here() {
	if ( is_admin() ) {
		return false;
	}
	$blocked = ( function_exists( 'is_product' ) && is_product() )
		|| ( function_exists( 'is_cart' ) && is_cart() )
		|| ( function_exists( 'is_checkout' ) && is_checkout() )
		|| ( function_exists( 'is_account_page' ) && is_account_page() );
	return (bool) apply_filters( 'ats_popups_blocked_here', $blocked );
}

// The clearance modal asks this filter whether to render at all.
add_filter(
	'ats_clearance_popup_should_render',
	function ( $should ) {
		return ats_popups_blocked_here() ? false : $should;
	}
);

// The exit-intent modal and the Black Friday modal (a plugin) print in wp_footer.
add_action(
	'wp',
	function () {
		if ( ats_popups_blocked_here() ) {
			remove_action( 'wp_footer', 'ats_exit_intent_popup_render' );
		}
	},
	99
);

/**
 * Head script: the gate. Plain JS, no dependencies, wrapped in try/catch so a
 * failure can never stop the page.
 */
add_action(
	'wp_head',
	function () {
		if ( is_admin() ) {
			return;
		}
		$blocked = ats_popups_blocked_here();
		?>
<script id="ats-popup-gate" data-no-optimize="1" nowprocket>
(function(){try{
	var blocked=<?php echo $blocked ? 'true' : 'false'; ?>;
	var IDS={'ats-clearance-popup':1,'ats-bf':1};
	var winner=null;
	function consented(){return /(?:^|; )ats_consent=/.test(document.cookie);}
	function isExit(n){return n.nodeType===1&&n.hasAttribute&&n.hasAttribute('data-exit-popup');}
	function isPopup(n){return n.nodeType===1&&(IDS[n.id]===1||isExit(n));}
	function handle(n){
		if(!isPopup(n)) return;
		var ok=!blocked&&consented();
		if(ok&&!isExit(n)){ if(winner&&winner!==n){ok=false;} else {winner=n;} }
		if(!ok){ n.setAttribute('data-ats-gated','1'); if(n.parentNode) n.parentNode.removeChild(n); }
	}
	new MutationObserver(function(list){
		for(var i=0;i<list.length;i++){var a=list[i].addedNodes;for(var j=0;j<a.length;j++){handle(a[j]);}}
	}).observe(document.documentElement,{childList:true,subtree:true});
	document.addEventListener('DOMContentLoaded',function(){
		var ex=document.querySelectorAll('[data-exit-popup]');
		for(var k=0;k<ex.length;k++){ if(winner||blocked||!consented()){ if(ex[k].parentNode) ex[k].parentNode.removeChild(ex[k]); } }
	});
}catch(e){}})();
</script>
		<?php
	},
	1
);

/**
 * Phone layout: smaller cookie banner and a one-line clearance bar.
 */
add_action(
	'wp_head',
	function () {
		if ( is_admin() ) {
			return;
		}
		?>
<style id="ats-popup-coordinator-css">
@media (max-width:640px){
	.ats-cc{max-height:none!important;border-top-width:3px}
	.ats-cc__inner{padding:10px 14px!important;gap:8px!important}
	.ats-cc__title{display:none}
	.ats-cc__text{flex:1 1 100%!important;font-size:12.5px;line-height:1.4}
	.ats-cc__actions{gap:6px!important;flex-wrap:nowrap!important}
	.ats-cc__btn{font-size:13px;padding:8px 6px;min-height:40px}
	.ats-cc__btn--primary{flex:1 1 0!important;padding-left:4px;padding-right:4px}
	.ats-cc__btn--link{flex:0 0 auto;padding:8px 4px}
	#ats-clearance-bar .ats-clearance-bar__inner{padding-top:4px!important;padding-bottom:4px!important;gap:6px!important;flex-wrap:nowrap!important}
	#ats-clearance-bar .ats-clearance-bar__text{font-size:12px!important;line-height:1.25!important;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}
	#ats-clearance-bar .ats-clearance-bar__flash{display:none}
}
</style>
		<?php
	},
	20
);
