<?php
/**
 * Checkout helpers (sales recovery batch 2). Classic checkout only.
 *
 *  - Terms error: shown in plain English right above the Place order button, the
 *    box is highlighted and the page scrolls to it (it used to be a message at the
 *    top of a long form).
 *  - Phone and email: checked as the customer leaves the field, with a clear
 *    message under the field.
 *  - "Session expired" message reworded so people know what to do.
 *  - WP Rocket: basket, checkout, account and order pages are never page-cached.
 *
 * Does not touch payment gateways, Stripe or the order process.
 * Kill switch: define( 'ATS_CHECKOUT_HELPERS_DISABLED', true );
 *
 * @package skylinewp-dev-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'ATS_CHECKOUT_HELPERS_DISABLED' ) && ATS_CHECKOUT_HELPERS_DISABLED ) {
	return;
}

// Never serve these from the page cache (stale pages carry stale nonces and basket data).
add_filter(
	'rocket_cache_reject_uri',
	function ( $uris ) {
		return array_values( array_unique( array_merge( (array) $uris, array( '/cart/(.*)', '/checkout/(.*)', '/my-account/(.*)' ) ) ) );
	}
);

// Plain wording for the WooCommerce "session expired" notice (empty basket when the form was sent).
add_filter(
	'gettext',
	function ( $translated, $text, $domain ) {
		if ( 'woocommerce' !== $domain ) {
			return $translated;
		}
		if ( 'Sorry, your session has expired. <a href="%s" class="wc-backward">Return to shop</a>' === $text ) {
			return 'Your basket timed out, so we could not place the order and no payment was taken. <a href="%s" class="wc-backward">Go back to the shop</a> and add your items again, or call us on 0203 130 1720.';
		}
		if ( 'Sorry, your session has expired.' === $text ) {
			return 'Your basket timed out and no payment was taken.';
		}
		return $translated;
	},
	10,
	3
);

add_action(
	'wp_footer',
	function () {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		?>
<style id="ats-checkout-helpers-css">
.ats-field-error{display:block;margin:6px 0 0;color:#b42318;font-size:13px;line-height:1.35}
.ats-terms-error{margin:0 0 10px;padding:10px 12px;border:2px solid #b42318;border-radius:8px;background:#fef3f2;color:#7a1710;font-weight:600;font-size:14px;line-height:1.4}
.ats-terms-error[hidden]{display:none}
.ats-terms-highlight{outline:3px solid #b42318;outline-offset:3px;border-radius:6px}
</style>
<script id="ats-checkout-helpers-js" data-no-optimize="1" nowprocket>
(function(){try{
	var $=window.jQuery; if(!$) return;
	var MSG={
		billing_email:{empty:'Please enter your email address so we can send your order confirmation.',bad:'That email address does not look right. It should look like name@example.com.'},
		billing_phone:{empty:'Please enter a phone number in case the courier needs to reach you.',bad:'That phone number does not look right. Please check it and use numbers only.'}
	};
	function check(id){
		var el=document.getElementById(id); if(!el) return;
		var row=el.closest('.form-row'); if(!row) return;
		var v=(el.value||'').trim(), m='';
		if(!v){ m=MSG[id].empty; }
		else if(id==='billing_email' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v)){ m=MSG[id].bad; }
		else if(id==='billing_phone' && (!/^[0-9+()\-.\s]+$/.test(v) || v.replace(/\D/g,'').length<7)){ m=MSG[id].bad; }
		var old=row.querySelector('.ats-field-error'); if(old) old.remove();
		el.removeAttribute('aria-invalid');
		if(m){ var s=document.createElement('span'); s.className='ats-field-error'; s.id=id+'-err'; s.setAttribute('role','alert'); s.textContent=m; row.appendChild(s); el.setAttribute('aria-invalid','true'); el.setAttribute('aria-describedby',id+'-err'); }
	}
	$(document.body).on('blur change','#billing_email,#billing_phone',function(){ check(this.id); });
	$(document.body).on('input','#billing_email,#billing_phone',function(){ if(this.closest('.form-row').querySelector('.ats-field-error')) check(this.id); });

	function termsBox(){ return document.getElementById('terms'); }
	function showTermsError(){
		var box=termsBox(); if(!box) return;
		var wrap=document.querySelector('#place_order'); if(!wrap) return;
		var p=document.getElementById('ats-terms-error');
		if(!p){ p=document.createElement('p'); p.id='ats-terms-error'; p.className='ats-terms-error'; p.setAttribute('role','alert'); p.textContent='Please tick the box to agree to the terms and conditions, then press Place order again.'; wrap.parentNode.insertBefore(p,wrap); }
		p.hidden=false;
		var row=box.closest('.form-row')||box.parentNode; row.classList.add('ats-terms-highlight');
		p.scrollIntoView({block:'center',behavior:'smooth'});
	}
	function clearTermsError(){ var p=document.getElementById('ats-terms-error'); if(p) p.hidden=true; var b=termsBox(); if(b){ var r=b.closest('.form-row')||b.parentNode; r.classList.remove('ats-terms-highlight'); } }
	// Our own check before WooCommerce posts the form, so people are told right at the button.
	$(document).on('click','#place_order',function(e){
		var b=termsBox(); if(b && !b.checked){ e.preventDefault(); e.stopImmediatePropagation(); showTermsError(); return false; }
	});
	$(document.body).on('change','#terms',function(){ if(this.checked) clearTermsError(); });
	// If the server still reports a terms error, show it by the button as well.
	$(document.body).on('checkout_error',function(){
		var t=($('.woocommerce-NoticeGroup-checkout').text()||'').toLowerCase();
		if(t.indexOf('terms')>-1){ showTermsError(); }
	});
}catch(e){}})();
</script>
		<?php
	},
	99
);
