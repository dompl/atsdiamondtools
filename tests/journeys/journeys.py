# Visitor journeys: real browser runs on STAGING only.
# uv run --with playwright python journeys.py <scenario|all>
# Each visit is tagged with utm_campaign=jt-<name>-<run> so it can be found in the journeys table.
import json, os, sys, time, urllib.parse
from playwright.sync_api import sync_playwright

BASE = 'http://atsdiamondtools.rfsdev.co.uk'
SIMPLE = BASE + '/product/250mm-j-slot-precision-blade/'
VARIABLE = BASE + '/product/sintered-metal-bonded-grinding-pads/'
RUN = os.environ.get('JT_RUN', str(int(time.time()))[-6:])
SHOTS = '/var/www/vhosts/rfsdev.co.uk/private/ats-journey-shots/'
CHROME = os.path.expanduser('~/.cache/ms-playwright/chromium-1237/chrome-linux64/chrome')
PHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'
DESK_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
os.makedirs(SHOTS, exist_ok=True)


def consent(a=1):
    v = urllib.parse.quote(json.dumps({'v': 1, 'a': a, 'm': a, 't': int(time.time() * 1000)}, separators=(',', ':')))
    return [{'name': 'ats_consent', 'value': v, 'domain': 'atsdiamondtools.rfsdev.co.uk', 'path': '/'}]


def ctx(b, phone, a=1, ua=None):
    c = b.new_context(
        viewport={'width': 390, 'height': 844} if phone else {'width': 1280, 'height': 900},
        user_agent=ua or (PHONE_UA if phone else DESK_UA),
        is_mobile=phone, has_touch=phone, device_scale_factor=2 if phone else 1,
    )
    c.add_cookies(consent(a))
    return c


def tag(url, name, extra=''):
    sep = '&' if '?' in url else '?'
    return url + sep + 'utm_campaign=jt-' + name + '-' + RUN + extra


def leave(p, wait=1.5):
    # Headless Chromium drops beacons sent while a page unloads (real browsers send them), so the
    # last page's leave is fired by hand first. Earlier pages' leave batches are resent by the next page.
    p.evaluate("() => window.dispatchEvent(new Event('pagehide'))")
    time.sleep(1)
    p.goto('about:blank')
    time.sleep(wait)


def add_simple(p):
    p.goto(SIMPLE, wait_until='load')
    time.sleep(2)
    p.click('button.single_add_to_cart_button')
    time.sleep(4)


def s_search(b):
    c = ctx(b, True); p = c.new_page()
    p.goto(tag(BASE + '/', 'search'), wait_until='load'); time.sleep(2)
    p.goto(BASE + '/?s=zqxwvnothing&post_type=product', wait_until='load'); time.sleep(3)
    leave(p); c.close()


def s_ad(b):
    c = ctx(b, False); p = c.new_page()
    p.goto(tag(SIMPLE, 'ad', '&gclid=TEST123'), wait_until='load'); time.sleep(4)
    leave(p); c.close()


def s_price(b):
    c = ctx(b, True); p = c.new_page()
    p.goto(tag(BASE + '/', 'price'), wait_until='load'); time.sleep(2)
    p.goto(SIMPLE, wait_until='load'); p.mouse.wheel(0, 900); time.sleep(23)
    leave(p); c.close()


def s_variation(b):
    c = ctx(b, False); p = c.new_page()
    p.goto(tag(BASE + '/', 'variation'), wait_until='load'); time.sleep(2)
    p.goto(VARIABLE, wait_until='load'); time.sleep(3)
    p.evaluate("""() => { document.querySelectorAll('form.variations_form select').forEach(s => {
        const o = [...s.options].find(o => o.value); if (o) { s.value = o.value; jQuery(s).trigger('change'); } }); }""")
    time.sleep(3)
    p.screenshot(path=SHOTS + 'run-variation-desktop.png', clip={'x': 0, 'y': 0, 'width': 1280, 'height': 900})
    leave(p); c.close()


def s_basket(b):
    c = ctx(b, True); p = c.new_page()
    p.goto(tag(BASE + '/', 'basket'), wait_until='load'); time.sleep(2)
    add_simple(p)
    p.goto(BASE + '/cart/', wait_until='load'); time.sleep(5)
    p.screenshot(path=SHOTS + 'run-basket-phone.png')
    leave(p); c.close()


def s_coupon(b):
    c = ctx(b, False); p = c.new_page()
    p.goto(tag(BASE + '/', 'coupon'), wait_until='load'); time.sleep(2)
    add_simple(p)
    p.goto(BASE + '/cart/', wait_until='load'); time.sleep(3)
    p.evaluate("""() => { const i = document.querySelector('input[name=coupon_code]'); if (i) { i.value = 'NOTAREALCODE'; } }""")
    btn = p.query_selector('button[name=apply_coupon]')
    if btn:
        p.evaluate("() => document.querySelector('button[name=apply_coupon]').click()")
    time.sleep(5)
    leave(p); c.close()


def s_checkout_error(b):
    c = ctx(b, False); p = c.new_page()
    p.goto(tag(BASE + '/', 'coerror'), wait_until='load'); time.sleep(2)
    add_simple(p)
    p.goto(BASE + '/checkout/', wait_until='load'); time.sleep(5)
    p.evaluate("() => document.querySelector('#place_order') && document.querySelector('#place_order').click()")
    time.sleep(7)
    p.screenshot(path=SHOTS + 'run-checkout-error-desktop.png')
    leave(p); c.close()


def s_address(b):
    c = ctx(b, True); p = c.new_page()
    p.goto(tag(BASE + '/', 'address'), wait_until='load'); time.sleep(2)
    add_simple(p)
    p.goto(BASE + '/checkout/', wait_until='load'); time.sleep(5)
    for f, v in (('#billing_first_name', 'Typedname'), ('#billing_postcode', 'ZZ99 9ZZ')):
        if p.query_selector(f):
            p.focus(f); p.keyboard.type(v); time.sleep(1)
    time.sleep(3)
    leave(p); c.close()


def s_declined(b):
    c = ctx(b, False, a=0); p = c.new_page()
    p.goto(tag(BASE + '/', 'declined'), wait_until='load'); time.sleep(2)
    add_simple(p)
    jid = [k for k in c.cookies() if k['name'] == 'ats_jid']
    print('declined: ats_jid cookie set =', bool(jid))
    leave(p); c.close()


def s_bot(b):
    c = ctx(b, False, ua='Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'); p = c.new_page()
    p.goto(tag(BASE + '/', 'bot'), wait_until='load'); time.sleep(2)
    p.goto(SIMPLE, wait_until='load'); time.sleep(3)
    leave(p); c.close()


def s_order(b):
    c = ctx(b, False); p = c.new_page()
    p.goto(tag(BASE + '/', 'order'), wait_until='load'); time.sleep(2)
    add_simple(p)
    p.goto(BASE + '/checkout/', wait_until='load'); time.sleep(5)
    vals = {'#billing_first_name': 'Journey', '#billing_last_name': 'Test', '#billing_address_1': '1 Test Street',
            '#billing_city': 'Testtown', '#billing_postcode': 'SW1A 1AA', '#billing_phone': '07700900123',
            '#billing_email': 'journey-test@example.com'}
    for f, v in vals.items():
        if p.query_selector(f):
            p.fill(f, v)
    p.evaluate("() => document.querySelector('#billing_postcode').dispatchEvent(new Event('change', {bubbles:true}))")
    time.sleep(6)
    p.evaluate("() => { const r = document.querySelector('#payment_method_cheque'); if (r) { r.click(); } }")
    time.sleep(2)
    p.evaluate("() => { const t = document.querySelector('#terms'); if (t && !t.checked) t.click(); }")
    p.evaluate("() => document.querySelector('#place_order').click()")
    try:
        p.wait_for_url('**/order-received/**', timeout=45000)
    except Exception as e:
        print('order: no thank-you page', p.url)
        p.screenshot(path=SHOTS + 'run-order-fail.png')
    time.sleep(4)
    print('order: landed on', p.url.split('?')[0])
    leave(p); c.close()


def admin(b):
    ck = json.load(open('' + os.environ.get("JT_ADMIN_COOKIES", "jt-admin-cookies.json") + ''))
    c = b.new_context(viewport={'width': 1440, 'height': 1000}, user_agent=DESK_UA)
    d = 'atsdiamondtools.rfsdev.co.uk'
    c.add_cookies([{'name': ck['n_li'], 'value': ck['logged_in'], 'domain': d, 'path': '/'},
                   {'name': ck['n_auth'], 'value': ck['auth'], 'domain': d, 'path': '/wp-admin'},
                   {'name': ck['n_auth'], 'value': ck['auth'], 'domain': d, 'path': '/wp-content/plugins'}])
    p = c.new_page()
    A = BASE + '/wp-admin/admin.php?page=ats-journeys'
    for name, url in (('dropped', A + '&min=0'), ('funnel', A + '&view=funnel'), ('week', A + '&view=week'), ('reports', A + '&view=reports'), ('help', A + '&view=help')):
        p.goto(url, wait_until='load'); time.sleep(1)
        p.screenshot(path=SHOTS + 'admin-' + name + '.png', full_page=True)
    sid = os.environ.get('JT_SESSION')
    if sid:
        for s in sid.split(','):
            n, j = s.split(':')
            p.goto(A + '&view=session&j=' + j, wait_until='load'); time.sleep(1)
            p.screenshot(path=SHOTS + 'admin-timeline-' + n + '.png', full_page=True)
    c.close()


SCEN = {'search': s_search, 'ad': s_ad, 'price': s_price, 'variation': s_variation, 'basket': s_basket,
        'coupon': s_coupon, 'coerror': s_checkout_error, 'address': s_address, 'declined': s_declined,
        'bot': s_bot, 'order': s_order, 'admin': admin}

if __name__ == '__main__':
    which = sys.argv[1:] or ['all']
    with sync_playwright() as pw:
        b = pw.chromium.launch(executable_path=CHROME, args=['--no-sandbox'])
        for n in (list(SCEN) if which == ['all'] else which):
            if n == 'admin' and which == ['all']:
                continue
            t = time.time()
            try:
                SCEN[n](b)
                print(f'{n}: done in {time.time()-t:.0f}s')
            except Exception as e:
                print(f'{n}: ERROR {str(e)[:200]}')
        b.close()
    print('run', RUN)
