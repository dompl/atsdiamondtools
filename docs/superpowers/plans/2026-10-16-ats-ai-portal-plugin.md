# ATS AI Portal plugin Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the `ats-ai-portal` WordPress plugin: sealed portal credentials, a `Portal` gateway client every ATS generator will call, a credits bar, a low-balance notice, and one "AI Credits" page where Paul tops up by Stripe Checkout; then create the ATS client, keys and top-up token on the API portal and seal them into staging and production.

**Architecture:** Port of the proven `wicked-ai-portal` plugin (Wicked Coatings) with three feature keys instead of two (images, email, content), a `Portal::error()` helper that turns gateway refusals into `WP_Error`s, a `CreditsBar` class, and an AI Credits page that also lists recent activity and top-ups from the portal's `/v1/account`. Secrets are sodium-sealed in one option and only ever entered via `wp ats secret set` on sealed stdin.

**Tech Stack:** PHP 8.2 (WordPress 6.x, sodium), WP-CLI, Stripe Checkout REST (no SDK), API portal gateway (`https://api-portal.rfsdev.co.uk`), portal scripts in TypeScript run with `npx vite-node`.

**Spec:** `docs/superpowers/specs/2026-10-16-ats-ai-portal-design.md` (theme repo). Sections 3, 4, 5, 7, 8 and 9 govern this plan.

## Global Constraints

- Plugin lives at `/var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/ats-ai-portal/` (its own git repo, GitHub `dompl/ats-ai-portal`, private). Namespace `RedFrogStudio\AtsAiPortal`, text domain `ats-ai-portal`, `Requires PHP 8.1`, `Requires at least 6.4`.
- Reference implementation to port from: `/var/www/vhosts/rfsdev.co.uk/wickedcoatings.co.uk/wp-content/plugins/wicked-ai-portal/` (read it, copy it, never edit it).
- SECRET RULE: client keys (`rfs_…`), top-up tokens (`rft_…`), Stripe secrets and webhook secrets never appear in chat, in git, in logs, in plain files or in wp-config.php. Secrets are created in a script, held in shell variables inside ONE Bash call and piped with `printf %s` into `wp ats secret set <name>`. Never `echo` them, never write them to disk, never print the `full` field. If a seal fails after the variables are gone, create replacement keys instead of trying to retrieve the old ones.
- Secret names (spec §4.2): `gateway_key_images`, `gateway_key_email`, `gateway_key_content`, `portal_topup_token`, `stripe_secret`, `stripe_webhook`. Config constants: `ATS_PORTAL_KEY_IMAGES`, `ATS_PORTAL_KEY_EMAIL`, `ATS_PORTAL_KEY_CONTENT`, `ATS_PORTAL_TOPUP_TOKEN`, `ATS_STRIPE_SECRET`, `ATS_STRIPE_WEBHOOK_SECRET`.
- CLI commands: `wp ats secret status|set|remove`, `wp ats portal status|key-id|flush`.
- Menu: top-level "AI Credits", slug `ats-ai-credits`, icon `dashicons-tickets-alt`, capability `manage_options`, position 81.
- Top-up tiers (spec §5): pay £10 → £10.00 credit, pay £25 → £26.25 (5% extra), pay £100 → £115.00 (15% extra). `StripeTopUp::TIERS = [ 10 => 0, 25 => 5, 100 => 15 ]`.
- Stripe test mode (`sk_test_`) logs the payment and never posts a top-up to the portal (Wicked behaviour, keep it).
- Gateway contract: `Authorization: Bearer <key>`, `X-Purpose` ≤ 64 chars, `X-Reference` ≤ 200 chars, response headers `X-Balance-GBP` and `X-Charged-GBP`; refusals 402 (`insufficient_balance`, `monthly_limit_reached`), 403 `model_not_allowed`, 429 `rate_limited`, 400 `unsupported_option`.
- British English, no em dashes in any copy. Keep user-facing copy short and plain (Paul is not technical).
- No PHPUnit on this site. Tests are plain PHP scripts under `tests/` run through `wp eval-file`; a failing assertion calls `WP_CLI::error()` so the exit code is non-zero. HTTP is mocked with `pre_http_request`.
- Staging site: `http://atsdiamondtools.rfsdev.co.uk`, docroot `/var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools`. Production: `ssh atsdiamondtools@77.68.4.231`, docroot `/var/www/vhosts/atsdiamondtools.co.uk/httpdocs`, wp-cli only works inside `bash -lc "…"`. Production deploy of THIS plugin (rsync of the plugin dir + activate) is approved so the credentials can be sealed there; nothing else goes to production in this plan.
- Never run `gulp dist`. Never touch the theme from this plan.

- **Commit trailers:** every `git commit -m` in this plan ends its message with these two lines (add them to the commands below, they are omitted there for brevity):

```
Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01LrWYrYeLLuBYfpCpQYSScV
```

## Review Focus

1. `Portal::balance()` when no key is sealed yet (fresh install): must return `null`, never call the gateway, never warn repeatedly. Pinned in Task 2 (`test-portal.php`, "no key" case).
2. `Portal::error()` for a 402 whose body is not JSON (gateway proxy error page): must still return a `WP_Error` with code `ats_portal_out_of_credit` and the top-up link. Pinned in Task 2.
3. Stripe webhook replay: the same `checkout.session.completed` event delivered twice must credit once (`PAID_PREFIX` marker). Pinned in Task 4 (`fulfil()` twice → `credited` then `already`).
4. A webhook with a bad signature or a stale timestamp must be rejected before any state changes. Pinned in Task 4 (`verify_signature` false cases).
5. Low-balance notice must not show at all when the balance is unknown (no cache, gateway down), only when a real number under £5 is known. Pinned in Task 3.

---

### Task 1: Scaffold `ats-ai-portal` from the Wicked plugin

**Files:**
- Create: `wp-content/plugins/ats-ai-portal/ats-ai-portal.php`, `uninstall.php`, `src/{Portal,Secrets,SecretCli,PortalCli,Log,StripeTopUp,AdminPage}.php` (copied then renamed), `tests/run.sh`, `tests/lib.php`, `tests/test-secrets.php`, `.gitignore`
- Reference (read only): `/var/www/vhosts/rfsdev.co.uk/wickedcoatings.co.uk/wp-content/plugins/wicked-ai-portal/`

**Interfaces:**
- Produces: `Secrets::NAMES` (6 names above), `Secrets::get(name): string`, `Secrets::has(name): bool`, `Secrets::store(name, value, replace=false): true|WP_Error`, `Secrets::seal(string $plain): string`, `Secrets::open(string $stored): string`, `Secrets::delete(name): void`; `Portal::FEATURES = ['images'=>'gateway_key_images','email'=>'gateway_key_email','content'=>'gateway_key_content']`; `Portal::key($feature)`, `Portal::has_key($feature)`, `Portal::headers($feature,$purpose,$reference='')`, `Portal::openai_url($path)`, `Portal::observe($response)`, `Portal::refusal($status,$body)`, `Portal::balance()`, `Portal::topup(float $credit, string $reference, float $paid, string $note='')`; `Log::add($level,$message,$context=[])`, `Log::all()`; test helpers `ats_assert($cond, $label)`, `ats_assert_same($expected, $actual, $label)`, `ats_mock_http(array $responses)`, `ats_done()`.

- [ ] **Step 1: Copy and rename**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins
cp -r /var/www/vhosts/rfsdev.co.uk/wickedcoatings.co.uk/wp-content/plugins/wicked-ai-portal ats-ai-portal
cd ats-ai-portal
git mv 2>/dev/null; mv wicked-ai-portal.php ats-ai-portal.php
find . -name '*.php' -print0 | xargs -0 sed -i \
  -e 's/RedFrogStudio\\WickedAiPortal/RedFrogStudio\\AtsAiPortal/g' \
  -e 's/WickedAiPortal/AtsAiPortal/g' \
  -e 's/WICKED_AI_PORTAL_/ATS_AI_PORTAL_/g' \
  -e 's/WICKED_PORTAL_/ATS_PORTAL_/g' \
  -e 's/WICKED_STRIPE_/ATS_STRIPE_/g' \
  -e 's/wicked_ai_/ats_ai_/g' \
  -e 's/wicked-ai-portal/ats-ai-portal/g' \
  -e 's/wicked_stripe/ats_stripe/g' \
  -e 's/wicked_site/ats_site/g' \
  -e 's/wicked_pay_gbp/ats_pay_gbp/g' \
  -e 's/wicked_credit_gbp/ats_credit_gbp/g' \
  -e 's/wicked_user_id/ats_user_id/g' \
  -e 's/wicked_notice/ats_notice/g' \
  -e 's/wicked secret/ats secret/g' \
  -e 's/wicked portal/ats portal/g' \
  -e 's/Wicked Coatings AI credit/ATS Diamond Tools AI credit/g' \
  -e 's/Wicked AI Portal/ATS AI Portal/g' \
  -e 's/wicked-ai-credit/ats-ai-credits/g' \
  -e 's/wicked_ai_topup/ats_ai_topup/g'
grep -rin wicked . ; echo "remaining wicked refs listed above (fix each by hand)"
```

- [ ] **Step 2: Hand edits that the sed cannot do**

In `ats-ai-portal.php` header: `Plugin Name: ATS AI Portal`, `Description: Runs the ATS Diamond Tools AI generators through the Red Frog API portal and sells AI credit by card.`, `Version: 1.0.0`, `Text Domain: ats-ai-portal`, `@package RedFrogStudio\AtsAiPortal`. Keep the constants, the autoloader and the boot block; the boot block must read:

```php
add_action( 'plugins_loaded', static function (): void {
	\RedFrogStudio\AtsAiPortal\Portal::boot();
	\RedFrogStudio\AtsAiPortal\StripeTopUp::boot();
	if ( is_admin() ) {
		\RedFrogStudio\AtsAiPortal\AdminPage::boot();
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		\WP_CLI::add_command( 'ats secret', \RedFrogStudio\AtsAiPortal\SecretCli::class );
		\WP_CLI::add_command( 'ats portal', \RedFrogStudio\AtsAiPortal\PortalCli::class );
	}
} );
```

In `src/Secrets.php` replace `NAMES` and `SHAPES` and the key label:

```php
public const NAMES = [
	'gateway_key_images' => 'ATS_PORTAL_KEY_IMAGES',
	'gateway_key_email'   => 'ATS_PORTAL_KEY_EMAIL',
	'gateway_key_content' => 'ATS_PORTAL_KEY_CONTENT',
	'portal_topup_token'  => 'ATS_PORTAL_TOPUP_TOKEN',
	'stripe_secret'       => 'ATS_STRIPE_SECRET',
	'stripe_webhook'      => 'ATS_STRIPE_WEBHOOK_SECRET',
];
```

`SHAPES` keeps the Wicked three entries (`portal_topup_token` `/^rft_[A-Za-z0-9]{12}_[A-Za-z0-9_-]{40}$/`, `stripe_secret` `/^(sk|rk)_(live|test)_[A-Za-z0-9]{20,250}$/`, `stripe_webhook` `/^whsec_[A-Za-z0-9]{20,100}$/`); the three gateway keys use the default `/^rfs_[\x21-\x7E]{8,200}$/`. The private `key()` label becomes `'ats-ai-portal secrets|' . wp_salt( 'secure_auth' )`. `OPTION` is `ats_ai_portal_secrets` (sed did it; check).

Then split the sodium code out of `set()` into two public helpers and add `delete()`, so encryption can be tested without touching the saved secrets:

```php
/** Encrypt a value for storage. Returns 'sealed:' + base64(nonce + box). */
public static function seal( string $plain ): string {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
}

/** Decrypt a stored value; '' when it is missing, malformed or sealed under another salt. */
public static function open( string $stored ): string {
	$stored = trim( $stored );
	if ( '' === $stored || ! str_starts_with( $stored, self::PREFIX ) ) {
		return '';
	}
	$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
	if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return '';
	}
	$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
	return false === $plain ? '' : $plain;
}

public static function set( string $name, string $value ): void {
	$all = get_option( self::OPTION, [] );
	$all = is_array( $all ) ? $all : [];
	$all[ $name ] = self::seal( $value );
	update_option( self::OPTION, $all, false );
}

public static function delete( string $name ): void {
	$all = get_option( self::OPTION, [] );
	if ( is_array( $all ) && isset( $all[ $name ] ) ) {
		unset( $all[ $name ] );
		update_option( self::OPTION, $all, false );
	}
}
```

and make `get()` call `self::open( (string) ( $all[ $name ] ?? '' ) )` instead of repeating the sodium code. Point `SecretCli::remove()` at `Secrets::delete()` if it currently unsets the option inline.

In `src/Portal.php`:

```php
private const FEATURES = [
	'images'  => 'gateway_key_images',
	'email'   => 'gateway_key_email',
	'content' => 'gateway_key_content',
];

/** The key whose wallet holds the shared balance: images first, then email, then content. */
private static function client_key(): string {
	foreach ( [ 'images', 'email', 'content' ] as $feature ) {
		$key = self::key( $feature );
		if ( '' !== $key ) {
			return $key;
		}
	}
	return '';
}
```

In `src/StripeTopUp.php`: `private const TIERS = [ 10 => 0, 25 => 5, 100 => 15 ];` and the Checkout product name `'ATS Diamond Tools AI credit: ' . self::money( $credit )`.

In `src/AdminPage.php`: `SLUG = 'ats-ai-credits'`, `ACTION = 'ats_ai_topup'`, `add_menu_page( 'AI Credits', 'AI Credits', 'manage_options', self::SLUG, [ self::class, 'render' ], 'dashicons-tickets-alt', 81 )`, and the `$_GET` keys `ats_stripe` / `ats_notice`. Leave the render body as it is for now (Task 4 rewrites it).

In `uninstall.php`: the option names must be `ats_ai_portal_secrets`, `ats_ai_portal_log`, `ats_ai_portal_balance_last`, `ats_ai_portal_topup_key_id`, `ats_ai_stripe_pending` and the transients `ats_ai_portal_balance`, `ats_ai_portal_backoff`, `ats_ai_portal_account`. Check with `grep -n "option\|transient" uninstall.php`.

- [ ] **Step 3: Lint and confirm no Wicked strings remain**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/ats-ai-portal
for f in ats-ai-portal.php uninstall.php src/*.php; do php -l "$f" | grep -v "No syntax errors"; done
grep -rin "wicked" . && echo "FAIL: wicked strings remain" || echo "OK: no wicked strings"
```

Expected: no lint output, "OK: no wicked strings".

- [ ] **Step 4: Write the test harness**

`tests/lib.php`:

```php
<?php
/**
 * Shared helpers for the ats-ai-portal tests. Run through `wp eval-file`.
 * Each test file does `require __DIR__ . '/lib.php';` first.
 */
declare( strict_types=1 );

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( "Run with: wp eval-file tests/<file>.php\n" );
}

$GLOBALS['ats_test_failures'] = 0;
$GLOBALS['ats_test_count']    = 0;

function ats_assert( bool $condition, string $label ): void {
	$GLOBALS['ats_test_count']++;
	if ( $condition ) {
		WP_CLI::log( '  ok   ' . $label );
		return;
	}
	$GLOBALS['ats_test_failures']++;
	WP_CLI::warning( 'FAIL ' . $label );
}

function ats_assert_same( $expected, $actual, string $label ): void {
	ats_assert( $expected === $actual, $label . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}

/**
 * Mock HTTP. $responses is a list; each request consumes the next entry.
 * Entry: [ 'code' => 200, 'body' => '...', 'headers' => [ 'x-balance-gbp' => '4.00' ] ]
 * Requests are recorded in $GLOBALS['ats_http_calls'] as [ 'url' => ..., 'args' => ... ].
 */
function ats_mock_http( array $responses ): void {
	$GLOBALS['ats_http_queue'] = $responses;
	$GLOBALS['ats_http_calls'] = [];
	remove_all_filters( 'pre_http_request' );
	add_filter( 'pre_http_request', static function ( $pre, array $args, string $url ) {
		$GLOBALS['ats_http_calls'][] = [ 'url' => $url, 'args' => $args ];
		$next = array_shift( $GLOBALS['ats_http_queue'] );
		if ( null === $next ) {
			return new WP_Error( 'ats_test', 'no mocked response left for ' . $url );
		}
		return [
			'headers'  => $next['headers'] ?? [],
			'body'     => $next['body'] ?? '',
			'response' => [ 'code' => $next['code'] ?? 200, 'message' => 'OK' ],
			'cookies'  => [],
			'filename' => null,
		];
	}, 10, 3 );
}

function ats_done(): void {
	$f = $GLOBALS['ats_test_failures'];
	$n = $GLOBALS['ats_test_count'];
	if ( $f > 0 ) {
		WP_CLI::error( $f . ' of ' . $n . ' assertions failed' );
	}
	WP_CLI::success( $n . ' assertions passed' );
}
```

`tests/run.sh`:

```bash
#!/usr/bin/env bash
# Runs every tests/test-*.php through wp eval-file. Exit non-zero on the first failing file.
set -u
cd "$(dirname "$0")/.." || exit 1
status=0
for t in tests/test-*.php; do
  echo "== $t"
  if ! wp eval-file "$t" --skip-themes; then status=1; fi
done
exit $status
```

`chmod +x tests/run.sh`. Note `--skip-themes` keeps theme code (and its hooks) out of the tests; plugins still load.

- [ ] **Step 5: Write the secrets test**

`tests/test-secrets.php`:

```php
<?php
declare( strict_types=1 );
require __DIR__ . '/lib.php';

use RedFrogStudio\AtsAiPortal\Secrets;

// Names and constants (spec §4.2).
ats_assert_same(
	[ 'gateway_key_images', 'gateway_key_email', 'gateway_key_content', 'portal_topup_token', 'stripe_secret', 'stripe_webhook' ],
	array_keys( Secrets::NAMES ),
	'six secret names in spec order'
);
ats_assert_same( 'ATS_PORTAL_KEY_CONTENT', Secrets::NAMES['gateway_key_content'], 'content key constant name' );

// Seal / open round trip without touching the saved secrets.
$plain  = 'rfs_abcdefghijkl_' . str_repeat( 'x', 40 );
$sealed = Secrets::seal( $plain );
ats_assert( str_starts_with( $sealed, 'sealed:' ), 'sealed value carries the prefix' );
ats_assert( ! str_contains( $sealed, 'abcdefghijkl' ), 'sealed value does not leak the key id' );
ats_assert_same( $plain, Secrets::open( $sealed ), 'open() returns the original' );
ats_assert_same( '', Secrets::open( 'sealed:' . base64_encode( 'short' ) ), 'open() of a truncated blob is empty' );
ats_assert_same( '', Secrets::open( 'plain text' ), 'open() of an unsealed value is empty' );

// store() shape checks never write.
$before = get_option( Secrets::OPTION, [] );
$r = Secrets::store( 'gateway_key_images', 'not-a-key', true );
ats_assert( is_wp_error( $r ) && 'shape' === $r->get_error_code(), 'bad gateway key shape is refused' );
$r = Secrets::store( 'portal_topup_token', 'rfs_wrongprefix_' . str_repeat( 'x', 40 ), true );
ats_assert( is_wp_error( $r ) && 'shape' === $r->get_error_code(), 'top-up token must start rft_' );
$r = Secrets::store( 'stripe_secret', 'pk_test_' . str_repeat( 'x', 30 ), true );
ats_assert( is_wp_error( $r ) && 'shape' === $r->get_error_code(), 'publishable key is not a Stripe secret' );
$r = Secrets::store( 'nope', 'x' );
ats_assert( is_wp_error( $r ) && 'unknown' === $r->get_error_code(), 'unknown name is refused' );
ats_assert_same( $before, get_option( Secrets::OPTION, [] ), 'refused stores wrote nothing' );

// get() of an unknown name is empty, never an error.
ats_assert_same( '', Secrets::get( 'nope' ), 'get() of unknown name is empty' );

ats_done();
```

- [ ] **Step 6: Activate on staging and run the tests**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools
wp plugin activate ats-ai-portal
wp ats secret status
wp ats portal status
wp-content/plugins/ats-ai-portal/tests/run.sh
```

Expected: activation succeeds; `secret status` lists the six names all "not set"; `portal status` says no key / balance unknown without throwing; test run ends with "Success: N assertions passed".

- [ ] **Step 7: Init git and commit**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/ats-ai-portal
printf '.DS_Store\n*.log\n' > .gitignore
git init -b master
git add -A
git commit -m "feat: scaffold ats-ai-portal from the Wicked portal plugin

Three gateway keys (images, email, content), ats secret / ats portal
CLI, sealed secrets with seal()/open() helpers, wp eval-file test harness."
```

---

### Task 2: Portal client additions

**Files:**
- Modify: `src/Portal.php`
- Test: `tests/test-portal.php`

**Interfaces:**
- Consumes: Task 1 `Portal`, `Secrets`, `Log`, test helpers.
- Produces: `Portal::observe(array|\WP_Error $response): ?float` (returns the charged amount from `x-charged-gbp`, `null` if absent); `Portal::error(int $status, string $body = ''): \WP_Error` (codes `ats_portal_out_of_credit`, `ats_portal_model_not_allowed`, `ats_portal_rate_limited`, `ats_portal_unsupported_option`, `ats_portal_http_<status>`); `Portal::account(): array|\WP_Error` (GET `/v1/account` for the wallet key, cached 60 s in transient `ats_ai_portal_account`); `Portal::purpose_label(string $purpose): string`; `Portal::credits_url(): string`; `Portal::ACCOUNT = 'ats_ai_portal_account'`.

- [ ] **Step 1: Write the failing test**

`tests/test-portal.php`:

```php
<?php
declare( strict_types=1 );
require __DIR__ . '/lib.php';

use RedFrogStudio\AtsAiPortal\Portal;

// Fresh install: no key sealed and no constant → balance() is null and no HTTP call is made.
if ( ! defined( 'ATS_PORTAL_KEY_IMAGES' ) && ! Portal::has_key( 'images' ) && ! Portal::has_key( 'email' ) && ! Portal::has_key( 'content' ) ) {
	ats_mock_http( [] );
	ats_assert_same( null, Portal::balance(), 'balance() is null with no key' );
	ats_assert_same( 0, count( $GLOBALS['ats_http_calls'] ), 'no gateway call without a key' );
}

// From here on use dummy keys via the config constants (they win over the sealed option, nothing is overwritten).
if ( ! defined( 'ATS_PORTAL_KEY_IMAGES' ) ) {
	define( 'ATS_PORTAL_KEY_IMAGES', 'rfs_testimages1_' . str_repeat( 'a', 40 ) );
}
if ( ! defined( 'ATS_PORTAL_KEY_CONTENT' ) ) {
	define( 'ATS_PORTAL_KEY_CONTENT', 'rfs_testcontent_' . str_repeat( 'c', 40 ) );
}
Portal::flush();

// headers()
$h = Portal::headers( 'content', 'ats:content:description', 'product:123' );
ats_assert_same( 'Bearer ' . ATS_PORTAL_KEY_CONTENT, $h['Authorization'], 'content feature uses the content key' );
ats_assert_same( 'ats:content:description', $h['X-Purpose'], 'purpose header' );
ats_assert_same( 'product:123', $h['X-Reference'], 'reference header' );
ats_assert( ! isset( Portal::headers( 'images', 'ats:image:product' )['X-Reference'] ), 'no reference header when empty' );
ats_assert_same( 64, strlen( Portal::headers( 'images', str_repeat( 'p', 100 ) )['X-Purpose'] ), 'purpose is cut to 64 chars' );
ats_assert_same( 'https://api-portal.rfsdev.co.uk/openai/v1/images/generations', Portal::openai_url( '/images/generations' ), 'openai_url' );

// observe(): records the balance, returns the charge.
$resp = [ 'headers' => [ 'x-balance-gbp' => '12.50', 'x-charged-gbp' => '0.4000' ], 'body' => '{}', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
ats_assert_same( 0.4, Portal::observe( $resp ), 'observe() returns the charged amount' );
ats_assert_same( 12.5, Portal::balance(), 'observe() cached the balance' );
ats_assert_same( null, Portal::observe( [ 'headers' => [], 'body' => '', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ] ), 'observe() without charge header is null' );
ats_assert_same( null, Portal::observe( new WP_Error( 'x', 'y' ) ), 'observe() of a WP_Error is null' );

// error(): refusal mapping.
$e = Portal::error( 402, '{"error":{"code":"insufficient_balance","message":"out"}}' );
ats_assert_same( 'ats_portal_out_of_credit', $e->get_error_code(), '402 → out of credit' );
ats_assert( str_contains( $e->get_error_message(), Portal::credits_url() ), '402 message links to the AI Credits page' );
$e = Portal::error( 402, '<html>Bad gateway</html>' );
ats_assert_same( 'ats_portal_out_of_credit', $e->get_error_code(), '402 with non-JSON body is still out of credit' );
ats_assert_same( 'ats_portal_model_not_allowed', Portal::error( 403, '{"error":{"code":"model_not_allowed"}}' )->get_error_code(), '403' );
ats_assert_same( 'ats_portal_rate_limited', Portal::error( 429, '' )->get_error_code(), '429' );
ats_assert_same( 'ats_portal_unsupported_option', Portal::error( 400, '{"error":{"code":"unsupported_option","message":"no"}}' )->get_error_code(), '400 unsupported_option' );
ats_assert_same( 'ats_portal_http_500', Portal::error( 500, 'boom' )->get_error_code(), 'other statuses' );

// account(): one GET, cached for a minute, balance remembered.
Portal::flush();
$account = [ 'label' => 'ATS Images', 'currency' => 'GBP', 'balance' => '7.25', 'status' => 'active', 'activity' => [ [ 'id' => 1, 'at' => '2026-10-16T10:00:00Z', 'purpose' => 'ats:image:product', 'reference' => 'product:5', 'model' => 'gpt-image-1', 'charged' => '0.40', 'ok' => true ] ], 'next_before' => null, 'topups' => [] ];
ats_mock_http( [ [ 'code' => 200, 'body' => wp_json_encode( $account ) ] ] );
$a = Portal::account();
ats_assert( is_array( $a ) && 7.25 === (float) $a['balance'], 'account() returns the decoded account' );
ats_assert_same( 'https://api-portal.rfsdev.co.uk/v1/account', $GLOBALS['ats_http_calls'][0]['url'], 'account() hits /v1/account' );
ats_assert_same( 'Bearer ' . ATS_PORTAL_KEY_IMAGES, $GLOBALS['ats_http_calls'][0]['args']['headers']['Authorization'], 'account() uses the images (wallet) key' );
Portal::account();
ats_assert_same( 1, count( $GLOBALS['ats_http_calls'] ), 'second account() call is served from cache' );
ats_assert_same( 7.25, Portal::balance(), 'balance() reads the account balance' );

// account() failure → WP_Error, balance falls back to the last known value.
Portal::flush();
ats_mock_http( [ [ 'code' => 503, 'body' => 'down' ] ] );
ats_assert( is_wp_error( Portal::account() ), 'account() 503 is a WP_Error' );
ats_assert_same( 7.25, Portal::balance(), 'balance() falls back to the last known figure' );

// purpose labels.
ats_assert_same( 'Product image', Portal::purpose_label( 'ats:image:product' ), 'image label' );
ats_assert_same( 'Email copy', Portal::purpose_label( 'ats:email:copy' ), 'email copy label' );
ats_assert_same( 'Product description', Portal::purpose_label( 'ats:content:description' ), 'description label' );
ats_assert_same( 'something:else', Portal::purpose_label( 'something:else' ), 'unknown purpose is returned as is' );

Portal::flush();
ats_done();
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/ats-ai-portal/tests/test-portal.php --skip-themes`
Expected: fatal "Call to undefined method …::error()" or failed assertions on `observe()` returning void.

- [ ] **Step 3: Implement**

In `src/Portal.php` (keep every Wicked method; change/add the following):

```php
public const ACCOUNT = 'ats_ai_portal_account';

/** Record the balance header from any gateway response. Returns what the call cost, if the gateway said. */
public static function observe( $response ): ?float {
	if ( is_wp_error( $response ) || ! is_array( $response ) ) {
		return null;
	}
	$balance = wp_remote_retrieve_header( $response, 'x-balance-gbp' );
	if ( is_numeric( $balance ) ) {
		self::remember( (float) $balance );
	}
	$charged = wp_remote_retrieve_header( $response, 'x-charged-gbp' );
	return is_numeric( $charged ) ? (float) $charged : null;
}

public static function credits_url(): string {
	return admin_url( 'admin.php?page=ats-ai-credits' );
}

/** Turn a gateway refusal into a WP_Error the generators can show as is. */
public static function error( int $status, string $body = '' ): \WP_Error {
	$data = json_decode( $body, true );
	$code = is_array( $data ) ? (string) ( $data['error']['code'] ?? '' ) : '';
	$said = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';
	if ( 402 === $status ) {
		$what = 'monthly_limit_reached' === $code ? 'This month\'s AI spending limit has been reached.' : 'The AI credit has run out.';
		return new \WP_Error( 'ats_portal_out_of_credit', $what . ' Top up on the <a href="' . esc_url( self::credits_url() ) . '">AI Credits</a> page and try again.', [ 'status' => 402 ] );
	}
	if ( 403 === $status && 'model_not_allowed' === $code ) {
		return new \WP_Error( 'ats_portal_model_not_allowed', 'This AI model is not enabled for the site. Ask Red Frog to allow it.', [ 'status' => 403 ] );
	}
	if ( 429 === $status ) {
		return new \WP_Error( 'ats_portal_rate_limited', 'Too many AI requests at once. Wait a minute and try again.', [ 'status' => 429 ] );
	}
	if ( 400 === $status && 'unsupported_option' === $code ) {
		return new \WP_Error( 'ats_portal_unsupported_option', 'The AI gateway rejected an option in this request: ' . $said, [ 'status' => 400 ] );
	}
	return new \WP_Error( 'ats_portal_http_' . $status, 'The AI gateway returned an error (' . $status . '). ' . ( '' !== $said ? $said : self::refusal( $status, $body ) ), [ 'status' => $status ] );
}

/** The wallet account: label, balance, recent activity and top-ups. Cached for a minute. */
public static function account() {
	$key = self::client_key();
	if ( '' === $key ) {
		return new \WP_Error( 'ats_portal_no_key', 'No portal key is set yet.' );
	}
	$cached = get_transient( self::ACCOUNT );
	if ( is_array( $cached ) && isset( $cached['for'] ) && hash_equals( md5( $key ), (string) $cached['for'] ) ) {
		return $cached['account'];
	}
	$account = self::fetch_account( $key );
	if ( is_wp_error( $account ) ) {
		return $account;
	}
	self::remember( (float) $account['balance'] );
	set_transient( self::ACCOUNT, [ 'for' => md5( $key ), 'account' => $account ], MINUTE_IN_SECONDS );
	return $account;
}

public static function purpose_label( string $purpose ): string {
	$labels = [
		'ats:image:product'               => 'Product image',
		'ats:content:description'         => 'Product description',
		'ats:content:short-description'   => 'Short description',
		'ats:content:meta'                => 'SEO title and meta',
		'ats:content:alt-text'            => 'Image alt text',
		'ats:content:trainer'             => 'AI trainer',
		'ats:email:copy'                  => 'Email copy',
		'ats:email:hero-image'            => 'Email hero image',
		'ats:email:product-image'         => 'Email product image',
	];
	return $labels[ $purpose ] ?? $purpose;
}
```

Rename Wicked's `account( string $key )` to `private static function fetch_account( string $key )` and make `balance()` call `self::account()` (it already handles backoff; keep the `BACKOFF` transient logic, just swap the call so both paths share the 60 s cache). `flush()` must also `delete_transient( self::ACCOUNT )`. Keep `refusal()` (string version) because `PortalCli` and `error()` use it.

- [ ] **Step 4: Run the tests**

Run: `wp-content/plugins/ats-ai-portal/tests/run.sh`
Expected: both files pass.

- [ ] **Step 5: Commit**

```bash
git add src/Portal.php tests/test-portal.php
git commit -m "feat(portal): observe() returns the charge, error() maps refusals, cached account()"
```

---

### Task 3: Credits bar and low-balance notice

**Files:**
- Create: `src/CreditsBar.php`
- Modify: `ats-ai-portal.php` (boot block: `if ( is_admin() ) { AdminPage::boot(); CreditsBar::boot(); }`)
- Test: `tests/test-credits-bar.php`

**Interfaces:**
- Consumes: `Portal::balance()`, `Portal::credits_url()`, `Portal::CACHE`.
- Produces: action `ats_ai_portal_credits_bar` (echoes the bar; generators call `do_action( 'ats_ai_portal_credits_bar' )` at the top of their pages); `CreditsBar::render(): void`; `CreditsBar::LOW = 5.0`; `CreditsBar::notice(): void` on `admin_notices`; admin-post action `ats_ai_hide_low_balance` storing user meta `ats_ai_portal_low_hidden_until` (unix time, +1 day).

- [ ] **Step 1: Write the failing test**

`tests/test-credits-bar.php`:

```php
<?php
declare( strict_types=1 );
require __DIR__ . '/lib.php';

use RedFrogStudio\AtsAiPortal\CreditsBar;
use RedFrogStudio\AtsAiPortal\Portal;

if ( ! defined( 'ATS_PORTAL_KEY_IMAGES' ) ) {
	define( 'ATS_PORTAL_KEY_IMAGES', 'rfs_testimages1_' . str_repeat( 'a', 40 ) );
}
CreditsBar::boot();
$admin = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 1;
wp_set_current_user( (int) $admin );
delete_user_meta( (int) $admin, 'ats_ai_portal_low_hidden_until' );

function ats_seed_balance( ?float $gbp ): void {
	Portal::flush();
	if ( null !== $gbp ) {
		set_transient( Portal::CACHE, [ 'for' => md5( ATS_PORTAL_KEY_IMAGES ), 'gbp' => $gbp ], MINUTE_IN_SECONDS );
	}
}

// Bar with a known balance.
ats_seed_balance( 42.5 );
ob_start(); do_action( 'ats_ai_portal_credits_bar' ); $html = ob_get_clean();
ats_assert( str_contains( $html, '£42.50' ), 'bar shows the balance' );
ats_assert( str_contains( $html, Portal::credits_url() ), 'bar links to AI Credits' );
ats_assert( str_contains( $html, 'ats-ai-credits-bar' ), 'bar has its CSS class' );

// Bar when the balance is unknown (gateway down, nothing cached).
ats_seed_balance( null );
ats_mock_http( [ [ 'code' => 503, 'body' => 'down' ] ] );
delete_option( Portal::LAST );
ob_start(); do_action( 'ats_ai_portal_credits_bar' ); $html = ob_get_clean();
ats_assert( str_contains( $html, 'not available' ), 'bar says the balance is not available' );

// Low-balance notice: shown under £5, not at £5, not when unknown.
ats_seed_balance( 4.99 );
ob_start(); CreditsBar::notice(); $html = ob_get_clean();
ats_assert( str_contains( $html, 'notice-warning' ) && str_contains( $html, 'ats_ai_hide_low_balance' ), 'notice shows under £5 with a hide link' );
ats_seed_balance( 5.0 );
ob_start(); CreditsBar::notice(); $html = ob_get_clean();
ats_assert_same( '', $html, 'no notice at exactly £5' );
ats_seed_balance( null );
delete_option( Portal::LAST );
ats_mock_http( [ [ 'code' => 503, 'body' => 'down' ] ] );
ob_start(); CreditsBar::notice(); $html = ob_get_clean();
ats_assert_same( '', $html, 'no notice when the balance is unknown' );

// Hidden for a day.
ats_seed_balance( 1.0 );
update_user_meta( (int) $admin, 'ats_ai_portal_low_hidden_until', time() + 3600 );
ob_start(); CreditsBar::notice(); $html = ob_get_clean();
ats_assert_same( '', $html, 'notice hidden while the hide-for-a-day meta is in the future' );
update_user_meta( (int) $admin, 'ats_ai_portal_low_hidden_until', time() - 10 );
ob_start(); CreditsBar::notice(); $html = ob_get_clean();
ats_assert( str_contains( $html, 'notice-warning' ), 'notice returns once the hide period passed' );

delete_user_meta( (int) $admin, 'ats_ai_portal_low_hidden_until' );

// Not connected: no key sealed at all.
ats_assert( CreditsBar::connected(), 'connected() is true with the test key defined' );
add_filter( 'ats_ai_portal_connected', '__return_false' );
ob_start(); CreditsBar::render(); $html = ob_get_clean();
ats_assert( str_contains( $html, 'Not connected' ), 'bar says Not connected without a key' );
ats_assert( str_contains( $html, 'wp ats secret set gateway_key_images' ), 'bar names the CLI command' );
ats_assert( ! str_contains( $html, 'Top up' ), 'no Top up button when not connected' );
ob_start(); CreditsBar::notice(); $html = ob_get_clean();
ats_assert( str_contains( $html, 'notice-error' ) && str_contains( $html, 'gateway_key_images' ), 'admin notice names the secret command when not connected' );
remove_filter( 'ats_ai_portal_connected', '__return_false' );

Portal::flush();
ats_done();
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/ats-ai-portal/tests/test-credits-bar.php --skip-themes`
Expected: fatal, class `CreditsBar` not found.

- [ ] **Step 3: Implement `src/CreditsBar.php`**

```php
<?php
/**
 * The slim credits bar the generators show, plus the site-wide low-balance notice.
 *
 * @package RedFrogStudio\AtsAiPortal
 */

declare( strict_types=1 );

namespace RedFrogStudio\AtsAiPortal;

final class CreditsBar {

	public const LOW         = 5.0;
	public const HIDE_ACTION = 'ats_ai_hide_low_balance';
	public const HIDE_META   = 'ats_ai_portal_low_hidden_until';

	public static function boot(): void {
		add_action( 'ats_ai_portal_credits_bar', [ self::class, 'render' ] );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
		add_action( 'admin_post_' . self::HIDE_ACTION, [ self::class, 'hide' ] );
	}

	/** Echo the bar. Generators call do_action( 'ats_ai_portal_credits_bar' ) at the top of their pages. */
	public static function render(): void {
		$url = esc_url( Portal::credits_url() );
		echo '<div class="ats-ai-credits-bar" style="display:flex;gap:12px;align-items:center;margin:12px 0;padding:8px 12px;background:#fff;border:1px solid #c3c4c7;border-left:4px solid #594652;">';
		echo '<span class="dashicons dashicons-tickets-alt" style="color:#594652"></span>';
		if ( ! self::connected() ) {
			echo '<span class="ats-ai-not-connected">AI credit: <strong>Not connected</strong>. Run <code>wp ats secret set gateway_key_images</code> on the server.</span>';
			echo '</div>';
			return;
		}
		$balance = Portal::balance();
		if ( null === $balance ) {
			echo '<span>AI credit: balance not available right now.</span>';
		} else {
			echo '<span>AI credit: <strong>£' . esc_html( number_format( $balance, 2 ) ) . '</strong></span>';
		}
		echo '<a class="button button-small" href="' . $url . '">Top up</a>';
		echo '</div>';
	}

	/** True when at least one gateway key is sealed. Generators disable their buttons when this is false. */
	public static function connected(): bool {
		$connected = false;
		foreach ( array_keys( Portal::FEATURES ) as $feature ) {
			if ( Portal::has_key( $feature ) ) {
				$connected = true;
				break;
			}
		}
		/** Tests and future gating use this; nothing else should. */
		return (bool) apply_filters( 'ats_ai_portal_connected', $connected );
	}

	/** Site-wide warning: "Not connected" when no key is sealed, low balance when the known balance is under £5. Silent when the balance is unknown. */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::connected() ) {
			echo '<div class="notice notice-error"><p>The AI tools are not connected to the Red Frog AI portal. On the server run <code>wp ats secret set gateway_key_images</code> (and <code>gateway_key_email</code>, <code>gateway_key_content</code>) and paste the key when prompted.</p></div>';
			return;
		}
		$hidden_until = (int) get_user_meta( get_current_user_id(), self::HIDE_META, true );
		if ( $hidden_until > time() ) {
			return;
		}
		$balance = Portal::balance();
		if ( null === $balance || $balance >= self::LOW ) {
			return;
		}
		$hide = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::HIDE_ACTION ), self::HIDE_ACTION );
		echo '<div class="notice notice-warning"><p>';
		echo 'AI credit is down to <strong>£' . esc_html( number_format( $balance, 2 ) ) . '</strong>. The AI tools stop working when it reaches £0. ';
		echo '<a href="' . esc_url( Portal::credits_url() ) . '">Top up now</a> or <a href="' . esc_url( $hide ) . '">hide this for a day</a>.';
		echo '</p></div>';
	}

	public static function hide(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( self::HIDE_ACTION );
		update_user_meta( get_current_user_id(), self::HIDE_META, time() + DAY_IN_SECONDS );
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}
}
```

Add `\RedFrogStudio\AtsAiPortal\CreditsBar::boot();` next to `AdminPage::boot()` in the main file's `is_admin()` branch.

- [ ] **Step 4: Run the tests**

Run: `wp-content/plugins/ats-ai-portal/tests/run.sh`
Expected: all three files pass.

- [ ] **Step 5: Commit**

```bash
git add src/CreditsBar.php ats-ai-portal.php tests/test-credits-bar.php
git commit -m "feat: credits bar action and low-balance admin notice"
```

---

### Task 4: AI Credits page and Stripe tiers

**Files:**
- Modify: `src/StripeTopUp.php`, `src/AdminPage.php`
- Test: `tests/test-stripe.php`

**Interfaces:**
- Consumes: `Portal::account()`, `Portal::balance()`, `Portal::purpose_label()`, `Portal::topup()`, `Log`, `Secrets::get('stripe_secret')`.
- Produces: `StripeTopUp::credit_for( int $pay ): ?float`; `StripeTopUp::tiers(): array` (`[ pay => [ 'credit' => float, 'extra' => int ] ]`); `StripeTopUp::fulfil( array $session ): array{status:string, …}` with statuses `ignored|pending|error|already|credited`; `StripeTopUp::verify_signature( string $payload, string $header, string $secret, ?int $now = null ): bool`; REST route `POST /wp-json/ats-ai-portal/v1/stripe`; `AdminPage::render()` with sections Balance, Top up, Recent activity (last 25), Top-ups, plus `wp ats portal status`-style key hints for Red Frog only (`info@redfrogstudio.co.uk`).

- [ ] **Step 1: Write the failing test**

`tests/test-stripe.php`:

```php
<?php
declare( strict_types=1 );
require __DIR__ . '/lib.php';

use RedFrogStudio\AtsAiPortal\StripeTopUp;
use RedFrogStudio\AtsAiPortal\Portal;

// Tiers (spec §5).
ats_assert_same( 10.0, StripeTopUp::credit_for( 10 ), '£10 buys £10.00' );
ats_assert_same( 26.25, StripeTopUp::credit_for( 25 ), '£25 buys £26.25' );
ats_assert_same( 115.0, StripeTopUp::credit_for( 100 ), '£100 buys £115.00' );
ats_assert_same( null, StripeTopUp::credit_for( 7 ), 'other amounts are not tiers' );
ats_assert_same( [ 10, 25, 100 ], array_keys( StripeTopUp::tiers() ), 'three tiers in order' );
ats_assert_same( 15, StripeTopUp::tiers()[100]['extra'], 'top tier is 15% extra' );

// fulfil(): a test-mode session is logged, marked paid, and never posted to the portal.
$sid = 'cs_test_' . wp_generate_password( 24, false );
delete_option( StripeTopUp::PAID_PREFIX . $sid );
$session = [
	'id'             => $sid,
	'livemode'       => false,
	'payment_status' => 'paid',
	'currency'       => 'gbp',
	'amount_total'   => 2500,
	'metadata'       => [ 'ats_site' => home_url(), 'ats_pay_gbp' => '25', 'ats_credit_gbp' => '26.25', 'ats_user_id' => '1' ],
];
ats_mock_http( [] );
$r = StripeTopUp::fulfil( $session );
ats_assert_same( 'credited', $r['status'], 'test-mode session is credited (logged only)' );
ats_assert_same( 0, count( $GLOBALS['ats_http_calls'] ), 'test mode never calls the portal' );
$r = StripeTopUp::fulfil( $session );
ats_assert_same( 'already', $r['status'], 'replaying the same session does not credit twice' );
delete_option( StripeTopUp::PAID_PREFIX . $sid );

$other = $session;
$other['id'] = $sid . 'x';
$other['metadata']['ats_site'] = 'https://example.org';
ats_assert_same( 'ignored', StripeTopUp::fulfil( $other )['status'], 'another site\'s session is ignored' );
$unpaid = $session;
$unpaid['id'] = $sid . 'y';
$unpaid['payment_status'] = 'unpaid';
ats_assert_same( 'pending', StripeTopUp::fulfil( $unpaid )['status'], 'unpaid session is pending' );
$odd = $session;
$odd['id'] = $sid . 'z';
$odd['amount_total'] = 777;
ats_assert_same( 'ignored', StripeTopUp::fulfil( $odd )['status'], 'non-tier amount is ignored' );

// verify_signature(): Stripe's v1 scheme.
$secret  = 'whsec_' . str_repeat( 'k', 32 );
$payload = '{"id":"evt_1","type":"checkout.session.completed"}';
$now     = 1760000000;
$sig     = hash_hmac( 'sha256', $now . '.' . $payload, $secret );
ats_assert( StripeTopUp::verify_signature( $payload, 't=' . $now . ',v1=' . $sig, $secret, $now + 30 ), 'valid signature passes' );
ats_assert( ! StripeTopUp::verify_signature( $payload, 't=' . $now . ',v1=' . str_repeat( '0', 64 ), $secret, $now + 30 ), 'wrong signature fails' );
ats_assert( ! StripeTopUp::verify_signature( $payload, 't=' . $now . ',v1=' . $sig, $secret, $now + 600 ), 'stale timestamp (over 5 min) fails' );
ats_assert( ! StripeTopUp::verify_signature( $payload . ' ', 't=' . $now . ',v1=' . $sig, $secret, $now + 30 ), 'altered payload fails' );
ats_assert( ! StripeTopUp::verify_signature( $payload, '', $secret, $now ), 'missing header fails' );

// REST route exists.
$routes = rest_get_server()->get_routes();
ats_assert( isset( $routes['/ats-ai-portal/v1/stripe'] ), 'webhook route is registered' );

Portal::flush();
ats_done();
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/ats-ai-portal/tests/test-stripe.php --skip-themes`
Expected: `tiers()` undefined, or tier assertions failing on the Wicked values (250/500/1000).

- [ ] **Step 3: Implement the Stripe side**

In `src/StripeTopUp.php`:

```php
private const TIERS = [ 10 => 0, 25 => 5, 100 => 15 ];

/** Pay £N → credit, or null when N is not a tier. */
public static function credit_for( int $pay ): ?float {
	if ( ! isset( self::TIERS[ $pay ] ) ) {
		return null;
	}
	return round( $pay * ( 100 + self::TIERS[ $pay ] ) / 100, 2 );
}

/** @return array<int, array{credit: float, extra: int}> keyed by the amount paid */
public static function tiers(): array {
	$out = [];
	foreach ( self::TIERS as $pay => $extra ) {
		$out[ $pay ] = [ 'credit' => (float) self::credit_for( $pay ), 'extra' => $extra ];
	}
	return $out;
}
```

Check `fulfil()` against the test's session shape: it must read `metadata.ats_site` (compare with `home_url()`), `currency` (`gbp`), `amount_total` in pence (`2500` → `credit_for( 25 )`), `payment_status` (`paid`, else `pending`), mark `PAID_PREFIX . id` with `add_option( …, time(), '', false )` (the `add_option` return value is the "already" guard), and in test mode (`empty( $session['livemode'] )`) log `Log::add( 'info', 'Stripe test payment, not sent to the portal', [...] )` and return `[ 'status' => 'credited', 'credit' => …, 'test' => true ]`. In live mode it calls `Portal::topup( $credit, 'stripe:' . $session['id'], $pay, sprintf( 'Paid £%s by card, %d%% extra', number_format( $pay, 2 ), $extra ) )` and returns `error` (and deletes the paid marker) when that returns false. `verify_signature()` keeps Wicked's implementation (300 s tolerance, `hash_equals`). The REST namespace is `ats-ai-portal/v1`, route `/stripe`.

- [ ] **Step 4: Rewrite `AdminPage::render()`**

```php
public static function render(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	$notice  = isset( $_GET['ats_notice'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ats_notice'] ) ) : '';
	$stripe  = isset( $_GET['ats_stripe'] ) ? sanitize_key( (string) $_GET['ats_stripe'] ) : '';
	$account = Portal::account();
	$balance = Portal::balance();
	$ready   = '' !== Secrets::get( 'stripe_secret' );
	$test    = str_starts_with( Secrets::get( 'stripe_secret' ), 'sk_test_' );
	echo '<div class="wrap ats-ai-credits"><h1>AI Credits</h1>';
	if ( 'success' === $stripe ) {
		echo '<div class="notice notice-success"><p>Thank you. The payment went through and the credit is being added. It can take a minute to show here.</p></div>';
	} elseif ( 'cancel' === $stripe ) {
		echo '<div class="notice notice-info"><p>The payment was cancelled. Nothing was charged.</p></div>';
	}
	if ( '' !== $notice ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $notice ) . '</p></div>';
	}
	if ( $test ) {
		echo '<div class="notice notice-warning"><p>Stripe is in test mode. Card payments here are not real and do not add credit.</p></div>';
	}
	echo '<p>The AI tools (product images, descriptions, SEO text, alt text and the newsletter generator) draw from one shared pot of credit. Top it up here when it runs low.</p>';

	echo '<h2>Balance</h2>';
	echo '<p style="font-size:2em;margin:0 0 1em">' . ( null === $balance ? 'Not available right now' : '£' . esc_html( number_format( $balance, 2 ) ) ) . '</p>';

	echo '<h2>Top up</h2>';
	if ( ! $ready ) {
		echo '<p>Card payments are not switched on yet. Red Frog will enable them.</p>';
	} else {
		echo '<div style="display:flex;gap:16px;flex-wrap:wrap">';
		foreach ( StripeTopUp::tiers() as $pay => $tier ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="border:1px solid #c3c4c7;background:#fff;padding:16px;min-width:180px;text-align:center">';
			wp_nonce_field( self::ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
			echo '<input type="hidden" name="pay" value="' . (int) $pay . '">';
			echo '<p style="font-size:1.6em;margin:0">£' . (int) $pay . '</p>';
			echo '<p style="margin:4px 0 12px">gets <strong>£' . esc_html( number_format( $tier['credit'], 2 ) ) . '</strong> credit' . ( $tier['extra'] > 0 ? '<br><span style="color:#2e7d32">' . (int) $tier['extra'] . '% extra</span>' : '' ) . '</p>';
			echo '<button class="button button-primary">Pay £' . (int) $pay . ' by card</button>';
			echo '</form>';
		}
		echo '</div><p class="description">Payments are taken by Stripe. The credit is added automatically once the payment clears.</p>';
	}

	echo '<h2>Recent activity</h2>';
	if ( is_wp_error( $account ) ) {
		echo '<p>Activity is not available right now.</p>';
	} else {
		$rows = array_slice( (array) ( $account['activity'] ?? [] ), 0, 25 );
		if ( ! $rows ) {
			echo '<p>No AI usage yet.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>When</th><th>What</th><th>Reference</th><th>Cost</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td>' . esc_html( wp_date( 'j M Y H:i', strtotime( (string) $row['at'] ) ) ) . '</td>';
				echo '<td>' . esc_html( Portal::purpose_label( (string) ( $row['purpose'] ?? '' ) ) ) . ( empty( $row['ok'] ) ? ' <span style="color:#b32d2e">(failed)</span>' : '' ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['reference'] ?? '' ) ) . '</td>';
				echo '<td>£' . esc_html( number_format( (float) ( $row['charged'] ?? 0 ), 2 ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		$topups = (array) ( $account['topups'] ?? [] );
		echo '<h2>Top-ups</h2>';
		if ( ! $topups ) {
			echo '<p>No top-ups yet.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>When</th><th>Credit added</th><th>Note</th></tr></thead><tbody>';
			foreach ( $topups as $t ) {
				echo '<tr><td>' . esc_html( wp_date( 'j M Y H:i', strtotime( (string) $t['at'] ) ) ) . '</td><td>£' . esc_html( number_format( (float) $t['amount'], 2 ) ) . '</td><td>' . esc_html( (string) ( $t['note'] ?? '' ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}
	echo '</div>';
}
```

`start_topup()` (admin-post `ats_ai_topup`) must read `pay` (int), refuse non-tiers with `ats_notice=That amount is not available.`, and redirect to Stripe Checkout with `success_url = admin_url( 'admin.php?page=ats-ai-credits&ats_stripe=success&session_id={CHECKOUT_SESSION_ID}' )` and `cancel_url = admin_url( 'admin.php?page=ats-ai-credits&ats_stripe=cancel' )`. Keep `on_load()` confirming the session on `ats_stripe=success` (Wicked `confirm()`), which handles the case where the webhook has not arrived yet.

- [ ] **Step 5: Run the tests and view the page**

Run: `wp-content/plugins/ats-ai-portal/tests/run.sh`
Expected: all four files pass.

Then: `curl -s -o /dev/null -w '%{http_code}\n' http://atsdiamondtools.rfsdev.co.uk/wp-admin/admin.php?page=ats-ai-credits` returns 302 (login) and `php -l src/AdminPage.php` is clean. Log in once in a browser and confirm the page renders with "Card payments are not switched on yet." (no Stripe secret yet).

- [ ] **Step 6: Commit**

```bash
git add src/StripeTopUp.php src/AdminPage.php tests/test-stripe.php
git commit -m "feat: AI Credits page with £10/£25/£100 tiers, activity and top-up history"
```

---

### Task 5: Portal credentials, sealed into staging and production

**Files:**
- Create: `/var/www/vhosts/rfsdev.co.uk/api-portal.rfsdev.co.uk/scripts/client-create-ats.ts`
- Production: rsync the plugin dir, activate, seal.

**Interfaces:**
- Consumes: portal `createClient`, `createKey`, `createTopupToken`, `changeBalanceSource`, `getDb`, `closeDb`; `wp ats secret set`, `wp ats portal key-id`.
- Produces: portal client "ATS Diamond Tools" (id printed), keys "ATS Images" (markup 10), "ATS Email" (10), "ATS Content" (50) sharing the Images wallet, one top-up token; all six sealed on staging and production (Stripe ones left to Dom).

- [ ] **Step 1: Write the portal script**

`scripts/client-create-ats.ts` (prints ONLY non-secret values on stdout as JSON; the secrets go to fd 3 so the caller can capture them without them touching stdout):

```ts
// One-off: create the ATS Diamond Tools client, three keys sharing one wallet, and a top-up token.
// Usage: npx vite-node scripts/client-create-ats.ts 3>secrets.fd
// stdout: JSON with ids only. fd 3: three lines "images=<full>", "email=<full>", "content=<full>", "topup=<full>".
import { writeSync } from 'node:fs';
import { eq } from 'drizzle-orm';
import { adminUsers } from '$core/db/schema';
import { closeDb, getDb } from '../src/lib/server/db';
import { createClient, createTopupToken } from '../src/lib/server/queries/clients';
import { changeBalanceSource, createKey } from '../src/lib/server/queries/keys';
import type { KeySettings } from '../src/lib/server/input';

const settings = (label: string, markup: string): KeySettings => ({
	label,
	markup,
	monthlyCapGbp: null,
	maxChargeGbp: null,
	allowedModels: null,
	rateLimitPerMin: 60,
	lowBalanceGbp: '5.00000000',
	licenceProduct: null,
});

async function main() {
	const db = getDb();
	const [admin] = await db.select({ id: adminUsers.id }).from(adminUsers).where(eq(adminUsers.email, 'info@redfrogstudio.co.uk')).limit(1);
	if (!admin) throw new Error('admin info@redfrogstudio.co.uk not found');
	const clientId = await createClient(db, { name: 'ATS Diamond Tools', contactEmail: 'info@redfrogstudio.co.uk', notes: 'WordPress admin AI tools (images, email, content). One shared wallet on the Images key.' });
	const images = await createKey(db, admin.id, clientId, settings('ATS Images', '10'));
	const email = await createKey(db, admin.id, clientId, settings('ATS Email', '10'));
	const content = await createKey(db, admin.id, clientId, settings('ATS Content', '50'));
	await changeBalanceSource(db, admin.id, email.id, images.id);
	await changeBalanceSource(db, admin.id, content.id, images.id);
	const topup = await createTopupToken(db, admin.id, clientId);
	writeSync(3, `images=${images.full}\nemail=${email.full}\ncontent=${content.full}\ntopup=${topup.full}\n`);
	console.log(JSON.stringify({ clientId, keys: { images: images.id, email: email.id, content: content.id }, imagesKeyId: images.full.split('_')[1] }));
}

main().finally(() => closeDb());
```

Check two things before running: `createKey()` returns `{ id, full, display }` where `id` is the `api_keys` row pk (keys.ts:12-30 `.returning({ id: apiKeys.id })`), and `$core` resolves from `scripts/` the same way `src/lib/server/queries/keys.ts` imports it (if vite-node cannot resolve `$core` from a script, import `adminUsers` from `'../src/core/db/schema'` instead).

- [ ] **Step 2: Put the plugin on production (approved) so `wp ats secret set` exists there**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins
rsync -az --exclude .git --exclude tests ats-ai-portal/ atsdiamondtools@77.68.4.231:/var/www/vhosts/atsdiamondtools.co.uk/httpdocs/wp-content/plugins/ats-ai-portal/
ssh atsdiamondtools@77.68.4.231 'bash -lc "cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp plugin activate ats-ai-portal && wp ats secret status"'
```

Expected: activated, six names "not set".

- [ ] **Step 3: Create and seal in ONE Bash call (secrets stay in shell variables)**

```bash
set -e
cd /var/www/vhosts/rfsdev.co.uk/api-portal.rfsdev.co.uk
tmp=$(mktemp -p /dev/shm 2>/dev/null || mktemp)
out=$(npx vite-node scripts/client-create-ats.ts 3>"$tmp")
echo "portal: $out"
IMAGES=$(grep '^images=' "$tmp" | cut -d= -f2-)
EMAIL=$(grep '^email=' "$tmp" | cut -d= -f2-)
CONTENT=$(grep '^content=' "$tmp" | cut -d= -f2-)
TOPUP=$(grep '^topup=' "$tmp" | cut -d= -f2-)
shred -u "$tmp" 2>/dev/null || rm -f "$tmp"
for v in IMAGES EMAIL CONTENT; do [[ "${!v}" =~ ^rfs_[A-Za-z0-9]{12}_[A-Za-z0-9_-]{40}$ ]] || { echo "bad shape for $v"; exit 1; }; done
[[ "$TOPUP" =~ ^rft_[A-Za-z0-9]{12}_[A-Za-z0-9_-]{40}$ ]] || { echo "bad shape for TOPUP"; exit 1; }
KEYID=${IMAGES#rfs_}; KEYID=${KEYID%%_*}
S="cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools && wp ats secret set"
printf %s "$IMAGES"  | bash -c "$S gateway_key_images"
printf %s "$EMAIL"   | bash -c "$S gateway_key_email"
printf %s "$CONTENT" | bash -c "$S gateway_key_content"
printf %s "$TOPUP"   | bash -c "$S portal_topup_token"
printf %s "$IMAGES"  | ssh atsdiamondtools@77.68.4.231 "bash -lc 'cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp ats secret set gateway_key_images'"
printf %s "$EMAIL"   | ssh atsdiamondtools@77.68.4.231 "bash -lc 'cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp ats secret set gateway_key_email'"
printf %s "$CONTENT" | ssh atsdiamondtools@77.68.4.231 "bash -lc 'cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp ats secret set gateway_key_content'"
printf %s "$TOPUP"   | ssh atsdiamondtools@77.68.4.231 "bash -lc 'cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp ats secret set portal_topup_token'"
unset IMAGES EMAIL CONTENT TOPUP
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools && wp ats portal key-id "$KEYID"
ssh atsdiamondtools@77.68.4.231 "bash -lc 'cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp ats portal key-id $KEYID'"
echo "sealed; images key id $KEYID"
```

The `$P` variable above is unused scaffolding; delete it. If any `set` line fails, do NOT retry with the same variables from a later call (they are gone): run `scripts/client-create-ats.ts` again is wrong too (it would create a second client). Instead create replacement keys for client 4 with a smaller script that only calls `createKey`/`createTopupToken` for the existing `clientId`, and seal with `--replace`.

- [ ] **Step 4: Verify from both sites without printing secrets**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools && wp ats secret status && wp ats portal status
ssh atsdiamondtools@77.68.4.231 'bash -lc "cd /var/www/vhosts/atsdiamondtools.co.uk/httpdocs && wp ats secret status && wp ats portal status"'
```

Expected: four names "set", two "not set" (stripe); `portal status` shows label "ATS Images", balance £0.00, status active on both.

Then a £0 smoke call through the gateway from staging to prove the key and purpose headers work end to end (`/openai/v1/models` is free):

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools && wp eval 'use RedFrogStudio\AtsAiPortal\Portal; $r = wp_remote_get( Portal::openai_url("/models"), [ "headers" => Portal::headers("content","ats:content:smoke") ] ); echo wp_remote_retrieve_response_code($r), " balance=", wp_remote_retrieve_header($r,"x-balance-gbp"), "\n";'
```

Expected: `200 balance=0.00000000` (or similar zero).

- [ ] **Step 5: Commit the portal script (no secrets in it) and record the ids**

```bash
cd /var/www/vhosts/rfsdev.co.uk/api-portal.rfsdev.co.uk && git add scripts/client-create-ats.ts && git commit -m "chore(scripts): one-off ATS Diamond Tools client, keys and top-up token"
```

Then add a memory note (theme memory dir) `ats-ai-portal-credentials.md`: client id, the three key pks, the Images key id (12 chars, not secret), sealed on staging + prod on 2026-10-16, Stripe secrets pending from Dom.

---

### Task 6: README, Stripe webhook instructions, GitHub repo

**Files:**
- Create: `README.md`
- Push: private repo `dompl/ats-ai-portal`

- [ ] **Step 1: README**

```markdown
# ATS AI Portal

Runs the ATS Diamond Tools admin AI tools through the Red Frog API portal (`https://api-portal.rfsdev.co.uk`) and sells AI credit by card.

## What it does
- Holds the three portal client keys (images, email, content) and the top-up token, sealed with sodium in one option. Set them with `wp ats secret set <name>` (paste on stdin, nothing is echoed).
- `Portal` is the gateway client the generator plugins use: `Portal::headers()`, `Portal::openai_url()`, `Portal::observe()`, `Portal::error()`, `Portal::balance()`, `Portal::account()`.
- "AI Credits" admin page (slug `ats-ai-credits`): balance, Stripe Checkout tiers (£10, £25 → £26.25, £100 → £115), recent activity, top-ups.
- Credits bar (`do_action( 'ats_ai_portal_credits_bar' )`) and a low-balance notice under £5.

## Commands
- `wp ats secret status|set <name> [--replace]|remove <name>` with names `gateway_key_images`, `gateway_key_email`, `gateway_key_content`, `portal_topup_token`, `stripe_secret`, `stripe_webhook`.
- `wp ats portal status|key-id <id>|flush`.

## Stripe
1. `printf %s 'sk_live_…' | wp ats secret set stripe_secret` (or `sk_test_…` to rehearse; test payments add no credit).
2. In the Stripe dashboard add a webhook endpoint `https://www.atsdiamondtools.co.uk/wp-json/ats-ai-portal/v1/stripe` for `checkout.session.completed`, then `printf %s 'whsec_…' | wp ats secret set stripe_webhook`.

## Tests
`tests/run.sh` (plain PHP through `wp eval-file`, HTTP mocked).
```

- [ ] **Step 2: Commit and push**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/ats-ai-portal
git add README.md && git commit -m "docs: README"
gh repo create dompl/ats-ai-portal --private --source=. --remote=origin --push
```

Expected: repo created, master pushed. Run `git grep -n 'rfs_[A-Za-z0-9]\{12\}_\|rft_\|whsec_\|sk_live' -- . ':!README.md' ':!tests'` and confirm the only hits are regex patterns and dummy test keys.
