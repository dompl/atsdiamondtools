# RFS AI SEO 2.0.0: Portal Migration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move the rfs-ai-seo plugin (meta, descriptions, alt text, product images) off its own OpenAI/Gemini keys and credit ledger onto the Red Frog API portal gateway via the `ats-ai-portal` plugin, swap Gemini image generation for OpenAI `gpt-image-1`, and add tone/length/keyword controls to the content generator.

**Architecture:** `OpenAI_Client::make_request()` is the one place text requests leave the plugin; it now posts to `Portal::openai_url('/chat/completions')` with `Portal::headers('content', $purpose, $reference)` and reads the charge from the response. `Image_Generator::call_gemini_api()` becomes `call_image_api()` posting multipart to `/openai/v1/images/edits` (or JSON to `/images/generations` without a source photo) and returns the same `['image_data','mime_type']` shape so the save path is untouched. The credit ledger, Stripe client, currency subsystem and spending cap are deleted; `Usage_Logger` stores the gateway's real charge in a new `charged_gbp` column. Settings gain image quality/size and "Content defaults"; prompt builders take an options array.

**Tech Stack:** WordPress 6.x, PHP 8.2, WooCommerce, Yoast, wp-cli test scripts (no PHPUnit), `ats-ai-portal` plugin (Plan 1), OpenAI via the portal gateway.

**Spec:** `docs/superpowers/specs/2026-10-16-ats-ai-portal-design.md` (§6.1, §6.3, §7, §9). **Depends on Plan 1:** `docs/superpowers/plans/2026-10-16-ats-ai-portal-plugin.md` must be complete and the `ats-ai-portal` plugin active on staging before Task 1.

## Global Constraints

- **Plugin path (staging):** `/var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/rfs-ai-seo/`. Own git repo, branch `master`, remote `git@github.com:dompl/rfs-ai-seo.git`. Site docroot for wp-cli: `/var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools`. Run every `wp` command from that docroot.
- **Namespace** `RFS_AI_SEO`, text domain `rfs-ai-seo`, tabs for indentation (match the files). Main class `RFS_AI_SEO\RFS_AI_SEO` (singleton `::instance()`, bootstrapped by `rfs_ai_seo()` on `plugins_loaded`).
- **Version:** `RFS_AI_SEO_VERSION` becomes `2.0.0` (rfs-ai-seo.php:25). Stored version option `rfs_ai_seo_version` drives the upgrade routine.
- **Dependency:** `ats-ai-portal` must be active. Use its API only through `\RedFrogStudio\AtsAiPortal\Portal`: `Portal::has_key('content'|'images'): bool`, `Portal::openai_url(string $path): string` (path starts with `/`), `Portal::headers(string $feature, string $purpose, string $reference = ''): array` (includes `Content-Type: application/json`, override for multipart), `Portal::observe($response): ?float` (returns `X-Charged-GBP`, remembers the balance), `Portal::error(int $status, string $body = ''): \WP_Error` (codes `ats_portal_out_of_credit`, `ats_portal_model_not_allowed`, `ats_portal_rate_limited`, `ats_portal_unsupported_option`, `ats_portal_http_<status>`), `Portal::balance(): ?float`, `Portal::credits_url(): string`, and the action `do_action('ats_ai_portal_credits_bar')`.
- **Purposes (exact strings):** `ats:content:description`, `ats:content:short-description`, `ats:content:meta`, `ats:content:alt-text`, `ats:content:trainer`, `ats:image:product`. Feature for text = `content`, for images = `images`. Reference = the product/post/attachment id as a string.
- **Models:** text stays `gpt-4o` / `gpt-4o-mini` from the existing `rfs_ai_seo_openai_model` option. Images are `gpt-image-1` only.
- **Secret rule:** no API keys anywhere in this plugin after this plan. No key fields, no constants, no `error_log` of keys. Gateway keys live in `ats-ai-portal` only.
- **Error copy (spec §7):** gateway unreachable or 5xx → message `AI service unavailable, try again.` with error code `ats_portal_unavailable`; 402 → the message from `Portal::error()` (links to AI Credits) with code `ats_portal_out_of_credit`; missing key → code `ats_portal_no_key`, message `AI is not connected. Run: wp ats secret set gateway_key_content` (or `gateway_key_images`). Every AJAX error response includes `'code' => $error->get_error_code()`.
- **Money:** all figures in pounds, formatted `£` + `number_format($x, 2)`. No USD, no multipliers, no currency selector.
- **No production deploy.** Staging only. Prod rollout needs Dom's explicit go-ahead after Plans 2 and 3 are verified.
- **Tests:** plain PHP scripts in `tests/test-*.php` run with `wp eval-file <file> --skip-themes` from the docroot; `tests/run.sh` loops them. Assertions exit non-zero through `WP_CLI::error()`. HTTP is mocked with `pre_http_request`; header names in mocks are lowercase. Tests define `ATS_PORTAL_KEY_CONTENT` / `ATS_PORTAL_KEY_IMAGES` dummy constants (config constants win over sealed secrets inside that process) so they never reach the real gateway. Never write to sealed secrets from tests.
- **Lint:** `php -l` every touched PHP file; `node --check` every touched JS file.
- **Commit trailers:** every `git commit -m` in this plan ends its message with these two lines (omitted below for brevity):

```
Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01LrWYrYeLLuBYfpCpQYSScV
```

## Review Focus

1. **Gateway unreachable twice in a row** (both `wp_remote_post` calls return `WP_Error`): the generator must return code `ats_portal_unavailable` and insert **no** usage log row. Pinned in Task 2's test.
2. **HTTP 200 with a non-JSON or incomplete body** (no `choices[0].message.content`): code `invalid_response`, no log row, no charge recorded. Pinned in Task 2's test.
3. **Image response without `data[0].b64_json`**: code `no_image`, nothing saved to the media library. Pinned in Task 6's test.
4. **Upgrade routine run twice**: second run is a no-op with no SQL errors, `charged_gbp` exists exactly once, the removed options stay gone. Pinned in Task 1's test.
5. **Skip-existing on a product that already has a description**: the bulk handler reports `skipped` and makes **no** HTTP call. Pinned in Task 7's test.

## File Structure

- `rfs-ai-seo.php`: version constant only.
- `includes/class-rfs-ai-seo.php`: dependency guard, `maybe_upgrade()`, `create_tables()` with `charged_gbp`, asset enqueues (credits/cost localisations removed).
- `includes/class-openai-client.php`: gateway transport for text. Owns purpose/reference and `last_charged()`.
- `includes/class-usage-logger.php`: log rows with `charged_gbp`; stats and CSV in pounds; `average_charge()` for the estimate line.
- `includes/class-settings.php`: image quality/size, content defaults, `format_gbp()`. Currency/Stripe/Gemini/cap code removed.
- `includes/class-image-generator.php`: `call_image_api()` (gpt-image-1 via gateway), `size_for()`, charge in responses.
- `includes/class-description-generator.php`: options-aware prompt builders, `resolve_options()`, `should_skip()`, charge/balance in results.
- `includes/class-admin.php`: menu without Buy Credits, settings save for the new options, gateway-based test connection.
- `admin/views/settings-page.php`, `meta-box.php`, `description-bulk-page.php`, `short-description-bulk-page.php`, `dashboard-page.php`, `usage-stats-page.php`: UI.
- `admin/js/description-bulk.js`, `short-description-bulk.js`, `description-generator.js`, `short-description-generator.js`, `product-image-generator.js`, `image-generator.js`, `admin.js`: request fields, charge display, pause/stop handling.
- Deleted: `includes/class-credits-manager.php`, `includes/class-stripe-client.php`, `admin/views/credits-page.php`, `admin/js/credits.js`.
- `tests/lib.php`, `tests/run.sh`, `tests/test-*.php`: harness and tests.

---

### Task 1: Test harness, dependency guard, version and upgrade routine

**Files:**
- Create: `tests/lib.php`, `tests/run.sh`, `tests/test-upgrade.php`
- Modify: `rfs-ai-seo.php:25`, `includes/class-rfs-ai-seo.php` (`init()` 68-95, `check_dependencies()` 125-178, `create_tables()` 572-599)

**Interfaces:**
- Consumes: `\RedFrogStudio\AtsAiPortal\Portal` class existence.
- Produces: `RFS_AI_SEO::VERSION_OPTION = 'rfs_ai_seo_version'`, `RFS_AI_SEO::maybe_upgrade(): void` (public, idempotent), `create_tables()` made `public static`, log table column `charged_gbp decimal(10,4) NOT NULL DEFAULT 0`; test helpers `rfs_assert(bool, string)`, `rfs_assert_same($expected, $actual, string)`, `rfs_mock_http(array $responses)` (records `$GLOBALS['rfs_http_calls']` as `[['url'=>..,'args'=>..], …]`), `rfs_response(int $code, $body, array $headers = []): array`, `rfs_done(string $name)`.

- [ ] **Step 1: Write the harness**

`tests/lib.php`:

```php
<?php
/**
 * Shared helpers for rfs-ai-seo test scripts.
 * Run each test with: wp eval-file wp-content/plugins/rfs-ai-seo/tests/<file>.php --skip-themes
 */
declare(strict_types=1);

if (!defined('WP_CLI') || !WP_CLI) {
	fwrite(STDERR, "Run with: wp eval-file tests/<file>.php --skip-themes\n");
	exit(1);
}

// Dummy gateway keys so Portal::has_key() is true and no sealed secret is touched.
// Config constants win over sealed secrets inside this process only.
if (!defined('ATS_PORTAL_KEY_CONTENT')) {
	define('ATS_PORTAL_KEY_CONTENT', 'rfs_testcontent_' . str_repeat('a', 40));
}
if (!defined('ATS_PORTAL_KEY_IMAGES')) {
	define('ATS_PORTAL_KEY_IMAGES', 'rfs_testimages0_' . str_repeat('b', 40));
}

// Start every test with a clean portal cache so a previous run's backoff cannot short-circuit.
foreach ([\RedFrogStudio\AtsAiPortal\Portal::CACHE, \RedFrogStudio\AtsAiPortal\Portal::BACKOFF, \RedFrogStudio\AtsAiPortal\Portal::ACCOUNT] as $t) {
	delete_transient($t);
}

function rfs_assert(bool $ok, string $what): void {
	if (!$ok) {
		\WP_CLI::error("FAIL: {$what}");
	}
	\WP_CLI::log("ok - {$what}");
}

function rfs_assert_same($expected, $actual, string $what): void {
	if ($expected !== $actual) {
		\WP_CLI::error("FAIL: {$what}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true));
	}
	\WP_CLI::log("ok - {$what}");
}

/**
 * Build a wp_remote_* style response array. Header names must be lowercase.
 */
function rfs_response(int $code, $body, array $headers = []): array {
	return [
		'headers' => $headers,
		'body' => is_string($body) ? $body : wp_json_encode($body),
		'response' => ['code' => $code, 'message' => 'OK'],
		'cookies' => [],
		'filename' => null,
	];
}

/**
 * Answer HTTP requests from a queue. The last entry repeats. An entry may be a
 * response array, a WP_Error, or a callable (url, args) => response.
 */
function rfs_mock_http(array $responses): void {
	$GLOBALS['rfs_http_calls'] = [];
	$GLOBALS['rfs_http_queue'] = array_values($responses);
	remove_all_filters('pre_http_request');
	add_filter('pre_http_request', function ($pre, $args, $url) {
		$GLOBALS['rfs_http_calls'][] = ['url' => $url, 'args' => $args];
		$queue = $GLOBALS['rfs_http_queue'];
		$next = count($queue) > 1 ? array_shift($GLOBALS['rfs_http_queue']) : $queue[0];
		return is_callable($next) ? $next($url, $args) : $next;
	}, 10, 3);
}

function rfs_last_call(): array {
	$calls = $GLOBALS['rfs_http_calls'] ?? [];
	return $calls ? $calls[count($calls) - 1] : [];
}

function rfs_log_count(): int {
	global $wpdb;
	return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}rfs_ai_seo_log");
}

function rfs_done(string $name): void {
	remove_all_filters('pre_http_request');
	\WP_CLI::success("{$name} passed");
}
```

`tests/run.sh`:

```bash
#!/usr/bin/env bash
# Runs every rfs-ai-seo test script against the staging site.
set -u
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools || exit 1
fail=0
for t in wp-content/plugins/rfs-ai-seo/tests/test-*.php; do
	echo "== $t"
	wp eval-file "$t" --skip-themes || fail=1
done
exit $fail
```

Run `chmod +x wp-content/plugins/rfs-ai-seo/tests/run.sh`.

- [ ] **Step 2: Write the failing upgrade test**

`tests/test-upgrade.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\RFS_AI_SEO;

global $wpdb;
$table = $wpdb->prefix . 'rfs_ai_seo_log';

// Seed the old world: old version, a handful of removed options, no charged_gbp column.
update_option('rfs_ai_seo_version', '1.0.0');
update_option('rfs_ai_seo_credits_balance', '12.34');
update_option('rfs_ai_seo_gemini_api_key', 'x');
update_option('rfs_ai_seo_stripe_secret_key', 'x');
update_option('rfs_ai_seo_image_model', 'gemini-2.5-flash-image');
update_option('rfs_ai_seo_cost_multiplier', '3');
update_option('rfs_ai_seo_display_currency', 'USD');
$wpdb->query("ALTER TABLE {$table} DROP COLUMN charged_gbp"); // ignore error if absent

RFS_AI_SEO::instance()->maybe_upgrade();

rfs_assert_same(RFS_AI_SEO_VERSION, get_option(RFS_AI_SEO::VERSION_OPTION), 'version option updated');
rfs_assert_same('2.0.0', RFS_AI_SEO_VERSION, 'plugin version is 2.0.0');
foreach (['rfs_ai_seo_credits_balance', 'rfs_ai_seo_gemini_api_key', 'rfs_ai_seo_stripe_secret_key', 'rfs_ai_seo_image_model', 'rfs_ai_seo_cost_multiplier', 'rfs_ai_seo_display_currency'] as $name) {
	rfs_assert_same(false, get_option($name), "removed option {$name} is gone");
}
$cols = $wpdb->get_col("SHOW COLUMNS FROM {$table} LIKE 'charged_gbp'");
rfs_assert_same(1, count($cols), 'charged_gbp column added once');

// Idempotent: run again, nothing breaks.
$wpdb->suppress_errors(false);
RFS_AI_SEO::instance()->maybe_upgrade();
$cols = $wpdb->get_col("SHOW COLUMNS FROM {$table} LIKE 'charged_gbp'");
rfs_assert_same(1, count($cols), 'second run leaves exactly one charged_gbp column');
rfs_assert_same('', (string) $wpdb->last_error, 'no SQL error on the second run');

rfs_done('upgrade');
```

- [ ] **Step 3: Run it to see it fail**

Run: `cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools && wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-upgrade.php --skip-themes`
Expected: fatal `Call to undefined method RFS_AI_SEO\RFS_AI_SEO::maybe_upgrade()`.

- [ ] **Step 4: Implement**

`rfs-ai-seo.php:25`: `define('RFS_AI_SEO_VERSION', '2.0.0');`

`includes/class-rfs-ai-seo.php`:

1. Add the constant after the class opening line:

```php
	/** Stored plugin version, compared with RFS_AI_SEO_VERSION on load. */
	public const VERSION_OPTION = 'rfs_ai_seo_version';
```

2. In `check_dependencies()`, after the Yoast block and before `return $dependencies_met;`:

```php
		// Check that the ATS AI Portal plugin (gateway keys, credits) is active.
		if (!class_exists('\RedFrogStudio\AtsAiPortal\Portal')) {
			add_action('admin_notices', function () {
				?>
				<div class="notice notice-error">
					<p>
						<?php
						echo wp_kses_post(
							sprintf(
								/* translators: %s: plugin name */
								__('<strong>%s</strong> requires the ATS AI Portal plugin to be installed and activated.', 'rfs-ai-seo'),
								'RFS AI SEO'
							)
						);
						?>
					</p>
				</div>
				<?php
			});
			$dependencies_met = false;
		}
```

3. In `init()`, replace the line `Credits_Manager::register_topup_handler(); // Secret top-up URL handler.` with `$this->maybe_upgrade();` and add the method:

```php
	/**
	 * One-off housekeeping when the stored version differs from the code version.
	 * Safe to run repeatedly.
	 */
	public function maybe_upgrade(): void {
		if (get_option(self::VERSION_OPTION) === RFS_AI_SEO_VERSION) {
			return;
		}

		global $wpdb;

		// Table changes (adds charged_gbp on 1.x installs).
		self::create_tables();

		// Options that 2.0.0 no longer reads: credit ledger, Gemini, Stripe, currency, multipliers, cap.
		$patterns = ['rfs_ai_seo_credits_%', 'rfs_ai_seo_gemini_%', 'rfs_ai_seo_stripe_%'];
		foreach ($patterns as $pattern) {
			$names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern));
			foreach ($names as $name) {
				delete_option($name);
			}
		}
		$fixed = [
			'rfs_ai_seo_image_model',
			'rfs_ai_seo_image_aspect_ratio',
			'rfs_ai_seo_cost_multiplier',
			'rfs_ai_seo_gpt_multiplier',
			'rfs_ai_seo_spending_cap',
			'rfs_ai_seo_display_currency',
			'rfs_ai_seo_currency',
			'rfs_ai_seo_topup_secret',
			'rfs_ai_seo_openai_api_key',
		];
		foreach ($fixed as $name) {
			delete_option($name);
		}
		delete_transient('rfs_ai_seo_exchange_rates');
		delete_transient('rfs_ai_seo_connection_test');

		update_option(self::VERSION_OPTION, RFS_AI_SEO_VERSION, false);
	}
```

Before finalising `$fixed`, open `uninstall.php` and `includes/class-settings.php` and add every `rfs_ai_seo_*` option name they mention that belongs to credits, Gemini, Stripe, currency, multiplier or cap and is not already matched by the three LIKE patterns. Keep `rfs_ai_seo_openai_model`, `rfs_ai_seo_company_name`, `rfs_ai_seo_description_max_length`, the prompt options and `rfs_ai_trainer_business_context`.

4. `create_tables()`: change `private static function create_tables()` to `public static function create_tables()` and add the column after `model varchar(50) NOT NULL,`:

```php
			charged_gbp decimal(10,4) NOT NULL DEFAULT 0,
```

(dbDelta adds the column on existing tables.)

- [ ] **Step 5: Run the test and lint**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-upgrade.php --skip-themes && php -l wp-content/plugins/rfs-ai-seo/includes/class-rfs-ai-seo.php`
Expected: all `ok -` lines, `Success: upgrade passed`.

Also confirm the guard sees the portal class: `wp eval 'var_dump(class_exists("\\RedFrogStudio\\AtsAiPortal\\Portal"));'` → `bool(true)`.

- [ ] **Step 6: Commit**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/rfs-ai-seo
git add rfs-ai-seo.php includes/class-rfs-ai-seo.php tests/
git commit -m "feat: 2.0.0 upgrade routine, charged_gbp column, ATS AI Portal dependency, test harness"
```

---

### Task 2: OpenAI_Client through the gateway

**Files:**
- Modify: `includes/class-openai-client.php` (constructor 59-62, `test_connection()` 110, `make_request()` 313-374, `handle_api_error()` 383-418, the three `generate_*` return arrays), callers `includes/class-generator.php:138`, `includes/class-admin.php:772`, `includes/class-description-generator.php:80` and `:494`, `includes/class-alt-text-generator.php:90`
- Test: `tests/test-openai-client.php`

**Interfaces:**
- Produces: `new OpenAI_Client(string $model = 'gpt-4o', string $purpose = 'ats:content:description', string $reference = '')`; `OpenAI_Client::last_charged(): ?float`; `generate_meta()`, `generate_description()`, `generate_alt_text()` results gain `'charged_gbp' => ?float`; `test_connection(): true|\WP_Error`.

- [ ] **Step 1: Write the failing test**

`tests/test-openai-client.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\OpenAI_Client;

$ok = rfs_response(200, [
	'choices' => [['message' => ['content' => '{"description":"<p>Hello</p>"}']]],
	'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
], ['x-charged-gbp' => '0.0123', 'x-balance-gbp' => '41.50']);

// 1. Happy path: gateway URL, headers, charge.
rfs_mock_http([$ok]);
$client = new OpenAI_Client('gpt-4o', 'ats:content:description', '123');
$result = $client->generate_description('Write something');
rfs_assert(!is_wp_error($result), 'generate_description succeeds');
$call = rfs_last_call();
rfs_assert(str_ends_with($call['url'], '/openai/v1/chat/completions'), 'posts to the gateway chat completions URL');
rfs_assert(str_contains($call['url'], 'api-portal.rfsdev.co.uk'), 'URL is the portal host');
rfs_assert_same('Bearer ' . ATS_PORTAL_KEY_CONTENT, $call['args']['headers']['Authorization'], 'content key in Authorization');
rfs_assert_same('ats:content:description', $call['args']['headers']['X-Purpose'], 'purpose header');
rfs_assert_same('123', $call['args']['headers']['X-Reference'], 'reference header');
rfs_assert_same('application/json', $call['args']['headers']['Content-Type'], 'JSON content type');
rfs_assert_same(0.0123, $result['charged_gbp'], 'charge comes from X-Charged-GBP');
rfs_assert_same(0.0123, $client->last_charged(), 'last_charged() remembers it');
rfs_assert_same('<p>Hello</p>', $result['description'], 'description parsed');

// 2. 402 maps to the portal out-of-credit error.
rfs_mock_http([rfs_response(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'Out of credit']])]);
$result = (new OpenAI_Client('gpt-4o', 'ats:content:meta', '1'))->generate_description('x');
rfs_assert(is_wp_error($result), '402 is an error');
rfs_assert_same('ats_portal_out_of_credit', $result->get_error_code(), '402 code');
rfs_assert(str_contains($result->get_error_message(), 'ats-ai-credits'), '402 message links to AI Credits');

// 3. Unreachable twice: ats_portal_unavailable, two attempts, nothing logged.
$before = rfs_log_count();
rfs_mock_http([new WP_Error('http_request_failed', 'cURL error 28')]);
$result = (new OpenAI_Client())->generate_description('x');
rfs_assert_same('ats_portal_unavailable', $result->get_error_code(), 'network failure code');
rfs_assert_same('AI service unavailable, try again.', $result->get_error_message(), 'network failure copy');
rfs_assert_same(2, count($GLOBALS['rfs_http_calls']), 'retried once');
rfs_assert_same($before, rfs_log_count(), 'nothing logged on failure');

// 4. 503 from the gateway: same unavailable code after one retry.
rfs_mock_http([rfs_response(503, 'upstream down')]);
$result = (new OpenAI_Client())->generate_description('x');
rfs_assert_same('ats_portal_unavailable', $result->get_error_code(), '5xx maps to unavailable');
rfs_assert_same(2, count($GLOBALS['rfs_http_calls']), '5xx retried once');

// 5. 200 with a body that is not JSON.
rfs_mock_http([rfs_response(200, 'not json at all')]);
$result = (new OpenAI_Client())->generate_description('x');
rfs_assert_same('invalid_response', $result->get_error_code(), 'non-JSON 200 body');

// 6. No key: ats_portal_no_key without any HTTP call.
add_filter('pre_option_rfs_ai_seo_openai_model', fn() => 'gpt-4o');
rfs_mock_http([$ok]);
add_filter('ats_ai_portal_connected', '__return_false'); // only affects CreditsBar; the client checks has_key directly
remove_filter('ats_ai_portal_connected', '__return_false');

// 7. test_connection() uses the free /models endpoint.
rfs_mock_http([rfs_response(200, ['data' => [['id' => 'gpt-4o']]])]);
rfs_assert_same(true, (new OpenAI_Client())->test_connection(), 'test_connection true on 200');
$call = rfs_last_call();
rfs_assert(str_ends_with($call['url'], '/openai/v1/models'), 'test_connection hits /models');
rfs_assert_same('GET', $call['args']['method'] ?? 'GET', 'test_connection is a GET');

rfs_done('openai-client');
```

(Block 6 is intentionally inert; the no-key branch cannot be exercised while the test constant is defined. It is covered by the manual check in Step 6.)

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-openai-client.php --skip-themes`
Expected: fails at the first assertion (the client still needs an API key argument and posts to api.openai.com).

- [ ] **Step 3: Implement the client**

`includes/class-openai-client.php`:

1. Add `use RedFrogStudio\AtsAiPortal\Portal;` under the namespace line. Delete the `API_ENDPOINT` constant (line 27) and the `$api_key` property.

2. Add properties and replace the constructor:

```php
	/** Gateway purpose header, e.g. ats:content:description. */
	private string $purpose;

	/** Gateway reference header (product/post/attachment id). */
	private string $reference;

	/** Charge in pounds reported by the gateway for the last successful request. */
	private ?float $last_charged = null;

	/**
	 * @param string $model     OpenAI text model (gpt-4o or gpt-4o-mini).
	 * @param string $purpose   One of the ats:content:* purposes.
	 * @param string $reference Product/post/attachment id for the portal activity log.
	 */
	public function __construct(string $model = 'gpt-4o', string $purpose = 'ats:content:description', string $reference = '') {
		$this->model = $model;
		$this->purpose = $purpose;
		$this->reference = $reference;
	}

	/** Pounds charged by the gateway for the last successful request, null before any. */
	public function last_charged(): ?float {
		return $this->last_charged;
	}
```

3. Replace `make_request()` (313-374) and `handle_api_error()` (383-418) with:

```php
	/**
	 * Post a chat completion to the Red Frog portal gateway.
	 *
	 * Network failures and 5xx responses are retried once, then surface as
	 * ats_portal_unavailable. 4xx responses map through Portal::error().
	 *
	 * @param array $payload     Chat completion payload.
	 * @param int   $retry_count Internal retry counter.
	 * @return array|\WP_Error Decoded response with 'charged_gbp' added.
	 */
	private function make_request(array $payload, int $retry_count = 0): array|\WP_Error {
		if (!Portal::has_key('content')) {
			return new \WP_Error(
				'ats_portal_no_key',
				__('AI is not connected. Run: wp ats secret set gateway_key_content', 'rfs-ai-seo')
			);
		}

		$response = wp_remote_post(
			Portal::openai_url('/chat/completions'),
			[
				'headers' => Portal::headers('content', $this->purpose, $this->reference),
				'body' => wp_json_encode($payload),
				'timeout' => self::TIMEOUT,
			]
		);

		$code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

		if (is_wp_error($response) || $code >= 500) {
			if ($retry_count < self::MAX_RETRIES) {
				return $this->make_request($payload, $retry_count + 1);
			}
			return new \WP_Error('ats_portal_unavailable', __('AI service unavailable, try again.', 'rfs-ai-seo'));
		}

		$body = (string) wp_remote_retrieve_body($response);

		if ($code !== 200) {
			return Portal::error($code, $body);
		}

		$data = json_decode($body, true);
		if (!is_array($data) || !isset($data['choices'][0]['message']['content'])) {
			return new \WP_Error('invalid_response', __('Invalid response structure from the AI service.', 'rfs-ai-seo'));
		}

		$this->last_charged = Portal::observe($response);
		$data['charged_gbp'] = $this->last_charged;

		return $data;
	}
```

Make sure `MAX_RETRIES` is `1` (one retry, two attempts). Remove every `error_log()` line that mentions the API key or the response body.

4. In `generate_meta()`, `generate_description()` and `generate_alt_text()`, add `'charged_gbp' => $data['charged_gbp'] ?? null,` to the returned array (where `$data` is the `make_request()` result; use the local variable name each method already uses).

5. Replace `test_connection()` with a free GET against `/models`:

```php
	/**
	 * Check the gateway accepts this site's content key. Free: /models is not charged.
	 *
	 * @return true|\WP_Error
	 */
	public function test_connection(): true|\WP_Error {
		if (!Portal::has_key('content')) {
			return new \WP_Error('ats_portal_no_key', __('AI is not connected. Run: wp ats secret set gateway_key_content', 'rfs-ai-seo'));
		}
		$response = wp_remote_get(
			Portal::openai_url('/models'),
			['headers' => Portal::headers('content', 'ats:content:meta'), 'timeout' => 15]
		);
		if (is_wp_error($response)) {
			return new \WP_Error('ats_portal_unavailable', __('AI service unavailable, try again.', 'rfs-ai-seo'));
		}
		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code !== 200) {
			return Portal::error($code, (string) wp_remote_retrieve_body($response));
		}
		return true;
	}
```

If callers of `test_connection()` expected an array, adjust them to `is_wp_error()` / `true`.

- [ ] **Step 4: Update the five callers**

In each, delete the `$api_key = $settings->get_api_key();` line and the `if (empty($api_key)) { … }` block, keep `$model`, and construct:

| File:line | Constructor |
|---|---|
| `includes/class-generator.php:138` | `new OpenAI_Client($model, 'ats:content:meta', (string) $post_id)` (use the post id variable in scope) |
| `includes/class-admin.php:772` | `new OpenAI_Client($model, 'ats:content:meta')` |
| `includes/class-description-generator.php:80` | `new OpenAI_Client($model, 'ats:content:description', (string) $product_id)` |
| `includes/class-description-generator.php:494` | `new OpenAI_Client($model, 'ats:content:short-description', (string) $product_id)` |
| `includes/class-alt-text-generator.php:90` | `new OpenAI_Client($model, 'ats:content:alt-text', (string) $attachment_id)` (use the attachment id variable in scope) |

Run `grep -rn "new OpenAI_Client" includes/` afterwards; any other site uses `'ats:content:trainer'`.

- [ ] **Step 5: Run the test and lint**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-openai-client.php --skip-themes && for f in includes/class-openai-client.php includes/class-generator.php includes/class-admin.php includes/class-description-generator.php includes/class-alt-text-generator.php; do php -l wp-content/plugins/rfs-ai-seo/$f; done`
Expected: `Success: openai-client passed`, no syntax errors.

- [ ] **Step 6: Manual check of the no-key path**

Run: `wp eval 'echo (new RFS_AI_SEO\OpenAI_Client())->generate_description("x")->get_error_code();'` while a real key is sealed → prints nothing useful (it would hit the gateway, so skip); instead run `wp eval 'var_dump(\RedFrogStudio\AtsAiPortal\Portal::has_key("content"));'` to confirm the key is present on staging. The message copy is pinned by code review.

- [ ] **Step 7: Commit**

```bash
git add includes/class-openai-client.php includes/class-generator.php includes/class-admin.php includes/class-description-generator.php includes/class-alt-text-generator.php tests/test-openai-client.php
git commit -m "feat(client): route text generation through the Red Frog portal gateway"
```

---

### Task 3: Usage_Logger stores the real charge

**Files:**
- Modify: `includes/class-usage-logger.php` (`log()` 32-66, `get_stats()` ~100-130, `get_recent_logs()` ~140-160, `export_csv()` ~200-230, remove `calculate_total_cost()` ~310-335, `calculate_cost()` ~349, `check_spending_cap()` 395-450)
- Modify (remove cap-check blocks): `includes/class-alt-text-generator.php:42-44`, `includes/class-description-generator.php:50-52` and `:464-466`, `includes/class-image-generator.php:326`, `:1235`, `:1576`, `includes/class-generator.php:94-98`
- Test: `tests/test-logger.php`

**Interfaces:**
- Produces: `Usage_Logger::log(int $object_id, string $object_type, array $data): int|false` where `$data['charged_gbp']` (float, default 0) is stored; `get_stats()` returns `'charged_gbp' => float` (no `estimated_cost`); `get_recent_logs()` rows carry `charged_gbp`; `export_csv()` column "Charged (GBP)"; new `average_charge(string $object_type, int $last = 20): ?float`.

- [ ] **Step 1: Write the failing test**

`tests/test-logger.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\Usage_Logger;

global $wpdb;
$table = $wpdb->prefix . 'rfs_ai_seo_log';
$logger = new Usage_Logger();

// Clean slate for the test object type.
$wpdb->delete($table, ['object_type' => 'test_type']);

$id = $logger->log(999001, 'test_type', [
	'tokens_prompt' => 10, 'tokens_completion' => 5, 'tokens_total' => 15,
	'model' => 'gpt-4o', 'charged_gbp' => 0.0125,
]);
rfs_assert(is_int($id) && $id > 0, 'log() returns an insert id');
rfs_assert_same('0.0125', $wpdb->get_var($wpdb->prepare("SELECT charged_gbp FROM {$table} WHERE id = %d", $id)), 'charged_gbp stored');

$logger->log(999002, 'test_type', ['model' => 'gpt-4o']);
rfs_assert_same('0.0000', $wpdb->get_var("SELECT charged_gbp FROM {$table} WHERE object_id = 999002"), 'charged_gbp defaults to 0');

$logger->log(999003, 'test_type', ['model' => 'gpt-4o', 'charged_gbp' => 0.0375]);

// average_charge ignores zero rows and limits to the last N.
rfs_assert_same(0.025, round((float) $logger->average_charge('test_type'), 4), 'average over charged rows only');
rfs_assert_same(0.0375, round((float) $logger->average_charge('test_type', 1), 4), 'last-N limit applies');
rfs_assert_same(null, $logger->average_charge('no_such_type'), 'null when nothing charged');

// Stats sum the real charge.
$stats = $logger->get_stats();
rfs_assert(array_key_exists('charged_gbp', $stats), 'stats expose charged_gbp');
rfs_assert(!array_key_exists('estimated_cost', $stats), 'estimated_cost is gone');

// The old helpers are gone.
rfs_assert(!method_exists($logger, 'check_spending_cap'), 'check_spending_cap removed');
rfs_assert(!method_exists($logger, 'calculate_cost'), 'calculate_cost removed');

$wpdb->delete($table, ['object_type' => 'test_type']);
rfs_done('logger');
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-logger.php --skip-themes`
Expected: fails at `charged_gbp stored` (column present from Task 1 but the insert does not populate it) or at `average_charge` undefined.

- [ ] **Step 3: Implement**

`includes/class-usage-logger.php`:

1. In `log()`, add to `$insert_data` after `'tokens_total'`: `'charged_gbp' => round((float) ($data['charged_gbp'] ?? 0), 4),` and add `'%f'` in the matching position of the format array if one is passed. Delete the lines after the insert that compute `$cost_usd` and call `Credits_Manager::deduct_cost(...)`. The method returns `$wpdb->insert_id` or `false` as before.

2. In `get_stats()`, replace the `'estimated_cost' => $this->calculate_total_cost($by_model)` entry with:

```php
			'charged_gbp' => (float) $wpdb->get_var("SELECT COALESCE(SUM(charged_gbp), 0) FROM {$table}"),
```

(use the same `$table` variable / `$where` clause the method already uses for its date range, if any).

3. In `get_recent_logs()`, remove the per-row `calculate_cost` call; rows already contain `charged_gbp` from `SELECT *`. If the method builds an explicit column list, add `charged_gbp`.

4. In `export_csv()`, replace the "Est. Cost (USD)" header with `'Charged (GBP)'` and the per-row cost expression with `number_format((float) $row->charged_gbp, 4, '.', '')`.

5. Delete `calculate_total_cost()`, `calculate_cost()`, `check_spending_cap()` and any `PRICING`/`MODEL_PRICING` constant used only by them.

6. Add:

```php
	/**
	 * Average gateway charge for the last N charged rows of one type.
	 * Used for the "about £x per product" estimate on bulk pages.
	 */
	public function average_charge(string $object_type, int $last = 20): ?float {
		global $wpdb;
		$table = $wpdb->prefix . 'rfs_ai_seo_log';
		$avg = $wpdb->get_var($wpdb->prepare(
			"SELECT AVG(charged_gbp) FROM (SELECT charged_gbp FROM {$table} WHERE object_type = %s AND charged_gbp > 0 ORDER BY id DESC LIMIT %d) t",
			$object_type,
			max(1, $last)
		));
		return $avg === null ? null : (float) $avg;
	}
```

7. Remove the cap-check blocks at the seven call sites listed in **Files**. Each looks like:

```php
		$cap_check = $logger->check_spending_cap();   // or Usage_Logger::check_spending_cap()
		if (is_wp_error($cap_check)) { return $cap_check; }
```

or in `class-generator.php:94-98` a `spending_cap_reached` error. Delete the whole block, nothing replaces it (the gateway's 402 is the cap now).

- [ ] **Step 4: Run the test and lint**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-logger.php --skip-themes && grep -rn "check_spending_cap\|calculate_cost\|deduct_cost" wp-content/plugins/rfs-ai-seo/includes/ ; php -l wp-content/plugins/rfs-ai-seo/includes/class-usage-logger.php`
Expected: test passes, grep prints nothing, no syntax errors. (`get_stats()` callers in views are updated in Task 8; until then the dashboard shows a PHP notice for `estimated_cost`, which is expected.)

- [ ] **Step 5: Commit**

```bash
git add includes/ tests/test-logger.php
git commit -m "feat(logger): store the gateway charge in pounds, drop cost estimates and spending cap"
```

---

### Task 4: Remove the credit ledger, Stripe, currency and Gemini settings

**Files:**
- Delete: `includes/class-credits-manager.php`, `includes/class-stripe-client.php`, `admin/views/credits-page.php`, `admin/js/credits.js`
- Modify: `includes/class-rfs-ai-seo.php` (requires for the two deleted classes, `$plugin_pages` credits entry, credits.js enqueue + localisation ~457-481, image cost localisations ~407-421 and ~483-497, `activate()` `maybe_init_balance()` call), `includes/class-admin.php` (submenu 141-148, `render_credits_page()`, `handle_stripe_return()` 410-484, `ajax_create_checkout()` 491-535, `ajax_test_stripe()` 542-572 and their `add_action` lines, `save_settings()` blocks for openai key 585-590, stripe, currency, gemini, multiplier, cap), `admin/views/settings-page.php` (28-31 key notice vars, OpenAI API key row, 259-341 Stripe, 343-370 currency), `admin/js/admin.js:66-98` (Stripe test), `includes/class-settings.php` (`get_api_key` 314-322, `get_cost_multiplier` 393-411, cap 418-433, gemini key 449-464, `get_image_model` 471-472, `get_image_aspect_ratio` ~480, currency subsystem 500-689 incl. stripe 619-656, encrypt list entries), `uninstall.php`
- Test: `tests/test-removed.php`

**Interfaces:**
- Produces: `Settings::format_gbp(float $gbp): string` (`£12.34`). Removes: `Credits_Manager`, `Stripe_Client`, `Settings::get_api_key()`, `get_cost_multiplier()`, `has_spending_cap()`, `get_spending_cap()`, `get_gemini_api_key()`, `get_image_model()`, `get_image_aspect_ratio()`, `format_cost()`, `get_display_currency()` and the rest of the currency block, admin AJAX actions `rfs_ai_create_checkout`, `rfs_ai_test_stripe`, submenu `rfs-ai-credits`.

- [ ] **Step 1: Write the failing test**

`tests/test-removed.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

$base = dirname(__DIR__);

rfs_assert(!class_exists('RFS_AI_SEO\Credits_Manager'), 'Credits_Manager class gone');
rfs_assert(!class_exists('RFS_AI_SEO\Stripe_Client'), 'Stripe_Client class gone');
foreach (['includes/class-credits-manager.php', 'includes/class-stripe-client.php', 'admin/views/credits-page.php', 'admin/js/credits.js'] as $f) {
	rfs_assert(!file_exists("{$base}/{$f}"), "{$f} deleted");
}

$admin = file_get_contents("{$base}/includes/class-admin.php");
rfs_assert(!str_contains($admin, 'rfs-ai-credits'), 'Buy Credits submenu removed');
rfs_assert(!str_contains($admin, 'stripe'), 'no Stripe code left in class-admin.php');

$settings = new RFS_AI_SEO\Settings();
rfs_assert_same('£12.34', $settings->format_gbp(12.345), 'format_gbp rounds to pence');
rfs_assert_same('£0.00', $settings->format_gbp(0.0), 'format_gbp zero');
foreach (['get_api_key', 'get_cost_multiplier', 'get_spending_cap', 'get_gemini_api_key', 'get_image_model', 'get_display_currency', 'format_cost'] as $m) {
	rfs_assert(!method_exists($settings, $m), "Settings::{$m} removed");
}

rfs_assert(!has_action('wp_ajax_rfs_ai_create_checkout'), 'checkout AJAX unhooked');
rfs_assert(!has_action('wp_ajax_rfs_ai_test_stripe'), 'stripe test AJAX unhooked');

rfs_done('removed');
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-removed.php --skip-themes`
Expected: fails at `Credits_Manager class gone`.

- [ ] **Step 3: Delete the files and their references**

```bash
cd /var/www/vhosts/rfsdev.co.uk/httpdocs/atsdiamondtools/wp-content/plugins/rfs-ai-seo
git rm includes/class-credits-manager.php includes/class-stripe-client.php admin/views/credits-page.php admin/js/credits.js
grep -rn "Credits_Manager\|Stripe_Client\|credits-page\|credits\.js\|rfs-ai-credits\|stripe\|Stripe\|gemini\|Gemini\|cost_multiplier\|spending_cap\|display_currency\|format_cost\|get_api_key\|get_image_model\|get_image_aspect_ratio" --include=*.php --include=*.js . | grep -v "^./tests/\|^./uninstall.php"
```

Work through every hit the grep prints, in these files:

`includes/class-rfs-ai-seo.php`
- `load_classes()`: remove the two `require_once` lines for the deleted classes.
- `$plugin_pages` (admin page slug list used for asset loading): remove the `rfs-ai-credits` entry.
- Remove the `wp_enqueue_script('rfs-ai-credits', …)` block and its `wp_localize_script` (~457-481).
- Remove the `imageCost*` / `costEstimate` keys from the localisation arrays (~407-421 and ~483-497). Replace them with one key on the main `rfsAiSeo` object: `'imageEstimate' => (new Usage_Logger())->average_charge('image_generation'),` (null when unknown).
- `activate()`: remove `Credits_Manager::maybe_init_balance();`.

`includes/class-admin.php`
- Remove the submenu registration 141-148 and `render_credits_page()`.
- Remove `handle_stripe_return()`, `ajax_create_checkout()`, `ajax_test_stripe()` and their `add_action('wp_ajax_…')` / `admin_init` registrations.
- In `save_settings()`: remove the blocks that save the OpenAI API key, Stripe keys, currency, Gemini key, image model, image aspect ratio, cost multiplier and spending cap. Keep `rfs_ai_seo_openai_model`, company name, prompt options and `rfs_ai_seo_description_max_length` (the last is replaced in Task 5).
- The test-connection AJAX (`ajax_test_connection` around 772) now does `$result = (new OpenAI_Client($model, 'ats:content:meta'))->test_connection(); if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message(), 'code' => $result->get_error_code()]); wp_send_json_success(['message' => __('Connected to the Red Frog AI portal.', 'rfs-ai-seo')]);`.

`admin/views/settings-page.php`
- Remove the `$is_api_key_constant` / `$api_key` / Gemini variables (28-31) and the OpenAI API key row. Keep the model `<select>` and the Test connection button.
- Remove the Stripe section (259-341) and the currency section (343-370). The image/content sections (158-256) are rewritten in Task 5; leave them for now.

`admin/js/admin.js:66-98`: remove the Stripe test handler.

`includes/class-settings.php`
- Remove `get_api_key()`, `get_cost_multiplier()`, `has_spending_cap()`, `get_spending_cap()`, `get_gemini_api_key()`, `get_image_model()`, `get_image_aspect_ratio()`, and the whole currency subsystem 500-689 (`get_display_currency()`, exchange rate fetch, `format_cost()`, stripe accessors 619-656).
- Remove the API-key entries from the encrypt/decrypt option list; if the list becomes empty, remove the encrypt/decrypt helpers too.
- Add:

```php
	/**
	 * Format a pound amount for display.
	 */
	public function format_gbp(float $gbp): string {
		return '£' . number_format($gbp, 2);
	}
```

- Replace every `->format_cost(` call in `admin/views/*.php` and `includes/*.php` with `->format_gbp(` (the argument becomes the `charged_gbp` value; Task 8 fixes the dashboard/stat views that still read `estimated_cost`).

`uninstall.php`: keep its existing option deletes (they clean 1.x installs) and add `rfs_ai_seo_version`, `rfs_ai_seo_image_quality`, `rfs_ai_seo_image_size`, `rfs_ai_seo_content_tone`, `rfs_ai_seo_description_words`, `rfs_ai_seo_short_sentences`, `rfs_ai_seo_include_features`.

- [ ] **Step 4: Run the test, the whole suite and lint**

Run: `bash wp-content/plugins/rfs-ai-seo/tests/run.sh && for f in $(git -C wp-content/plugins/rfs-ai-seo diff --name-only HEAD -- '*.php'); do php -l wp-content/plugins/rfs-ai-seo/$f; done && node --check wp-content/plugins/rfs-ai-seo/admin/js/admin.js`
Expected: every test passes (`test-upgrade`, `test-openai-client`, `test-logger`, `test-removed`), no syntax errors. Then load `/wp-admin/admin.php?page=rfs-ai-seo` and `…page=rfs-ai-seo-settings` on staging with `WP_DEBUG` and confirm no fatal error (`wp option get siteurl` gives the host; use `curl -s -o /dev/null -w '%{http_code}'` with a logged-in cookie or check `wp-content/debug.log`).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "refactor: remove credit ledger, Stripe, currency and Gemini settings (credits live on the portal)"
```

---

### Task 5: Image and content settings

**Files:**
- Modify: `includes/class-settings.php` (new accessors), `includes/class-admin.php` `save_settings()`, `admin/views/settings-page.php:158-256`
- Test: `tests/test-settings.php`

**Interfaces:**
- Produces on `Settings`: `get_image_quality(): string` (`low|medium|high`, default `medium`), `get_image_size(): string` (`1024x1024|1536x1024|1024x1536`, default `1024x1024`), `get_content_tone(): string` (`professional|friendly|technical`, default `professional`), `get_description_words(): int` (50-1000, default 150), `get_short_sentences(): int` (1-6, default 2), `get_include_features(): bool` (default true), `public static function tones(): array` (`['professional' => 'Professional', 'friendly' => 'Friendly', 'technical' => 'Technical']`). Options: `rfs_ai_seo_image_quality`, `rfs_ai_seo_image_size`, `rfs_ai_seo_content_tone`, `rfs_ai_seo_description_words`, `rfs_ai_seo_short_sentences`, `rfs_ai_seo_include_features` (`'1'`/`'0'`).

- [ ] **Step 1: Write the failing test**

`tests/test-settings.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\Settings;

$s = new Settings();
foreach (['rfs_ai_seo_image_quality', 'rfs_ai_seo_image_size', 'rfs_ai_seo_content_tone', 'rfs_ai_seo_description_words', 'rfs_ai_seo_short_sentences', 'rfs_ai_seo_include_features'] as $o) {
	delete_option($o);
}

rfs_assert_same('medium', $s->get_image_quality(), 'quality default');
rfs_assert_same('1024x1024', $s->get_image_size(), 'size default');
rfs_assert_same('professional', $s->get_content_tone(), 'tone default');
rfs_assert_same(150, $s->get_description_words(), 'words default');
rfs_assert_same(2, $s->get_short_sentences(), 'sentences default');
rfs_assert_same(true, $s->get_include_features(), 'features default on');

update_option('rfs_ai_seo_image_quality', 'ultra');
rfs_assert_same('medium', $s->get_image_quality(), 'unknown quality falls back');
update_option('rfs_ai_seo_image_quality', 'high');
rfs_assert_same('high', $s->get_image_quality(), 'valid quality read');
update_option('rfs_ai_seo_image_size', '1536x1024');
rfs_assert_same('1536x1024', $s->get_image_size(), 'landscape size read');
update_option('rfs_ai_seo_content_tone', 'friendly');
rfs_assert_same('friendly', $s->get_content_tone(), 'tone read');
update_option('rfs_ai_seo_description_words', '5000');
rfs_assert_same(1000, $s->get_description_words(), 'words clamped high');
update_option('rfs_ai_seo_description_words', '10');
rfs_assert_same(50, $s->get_description_words(), 'words clamped low');
update_option('rfs_ai_seo_short_sentences', '9');
rfs_assert_same(6, $s->get_short_sentences(), 'sentences clamped');
update_option('rfs_ai_seo_include_features', '0');
rfs_assert_same(false, $s->get_include_features(), 'features off');
rfs_assert_same(['professional', 'friendly', 'technical'], array_keys(Settings::tones()), 'tones list');

foreach (['rfs_ai_seo_image_quality', 'rfs_ai_seo_image_size', 'rfs_ai_seo_content_tone', 'rfs_ai_seo_description_words', 'rfs_ai_seo_short_sentences', 'rfs_ai_seo_include_features'] as $o) {
	delete_option($o);
}
rfs_done('settings');
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-settings.php --skip-themes`
Expected: `Call to undefined method RFS_AI_SEO\Settings::get_image_quality()`.

- [ ] **Step 3: Implement the accessors**

Add to `includes/class-settings.php` (where the removed image accessors were):

```php
	public const IMAGE_QUALITIES = ['low', 'medium', 'high'];
	public const IMAGE_SIZES = ['1024x1024', '1536x1024', '1024x1536'];

	/** Tone keys and labels for the content generator. */
	public static function tones(): array {
		return [
			'professional' => __('Professional', 'rfs-ai-seo'),
			'friendly' => __('Friendly', 'rfs-ai-seo'),
			'technical' => __('Technical', 'rfs-ai-seo'),
		];
	}

	public function get_image_quality(): string {
		$v = (string) get_option('rfs_ai_seo_image_quality', 'medium');
		return in_array($v, self::IMAGE_QUALITIES, true) ? $v : 'medium';
	}

	public function get_image_size(): string {
		$v = (string) get_option('rfs_ai_seo_image_size', '1024x1024');
		return in_array($v, self::IMAGE_SIZES, true) ? $v : '1024x1024';
	}

	public function get_content_tone(): string {
		$v = (string) get_option('rfs_ai_seo_content_tone', 'professional');
		return array_key_exists($v, self::tones()) ? $v : 'professional';
	}

	public function get_description_words(): int {
		return max(50, min(1000, (int) get_option('rfs_ai_seo_description_words', 150) ?: 150));
	}

	public function get_short_sentences(): int {
		return max(1, min(6, (int) get_option('rfs_ai_seo_short_sentences', 2) ?: 2));
	}

	public function get_include_features(): bool {
		return get_option('rfs_ai_seo_include_features', '1') === '1';
	}
```

Delete `get_description_max_length()` (and the `rfs_ai_seo_description_max_length` save line in `class-admin.php`) if nothing else reads it after Task 7; `grep -rn description_max_length` to confirm.

- [ ] **Step 4: Save the options**

In `includes/class-admin.php::save_settings()`, next to the `rfs_ai_seo_openai_model` save:

```php
		foreach (['rfs_ai_seo_image_quality', 'rfs_ai_seo_image_size', 'rfs_ai_seo_content_tone'] as $name) {
			if (isset($_POST[$name])) {
				update_option($name, sanitize_text_field(wp_unslash($_POST[$name])));
			}
		}
		foreach (['rfs_ai_seo_description_words', 'rfs_ai_seo_short_sentences'] as $name) {
			if (isset($_POST[$name])) {
				update_option($name, (string) absint($_POST[$name]));
			}
		}
		update_option('rfs_ai_seo_include_features', empty($_POST['rfs_ai_seo_include_features']) ? '0' : '1');
		if (isset($_POST['rfs_ai_seo_company_name'])) {
			update_option('rfs_ai_seo_company_name', sanitize_text_field(wp_unslash($_POST['rfs_ai_seo_company_name'])));
		}
```

(Remove the older company-name save at 638-639 if it duplicates this.)

- [ ] **Step 5: Rewrite the settings sections**

Replace `admin/views/settings-page.php` lines 158-256 (the `Image Generation (Nano Banana / Gemini)` section through the end of the old image/aspect-ratio rows) with:

```php
		<hr>
		<h2><?php esc_html_e('Image generation', 'rfs-ai-seo'); ?></h2>
		<p class="description"><?php esc_html_e('Product images are generated with OpenAI gpt-image-1 through the Red Frog AI portal. Each image is charged to the AI Credits balance.', 'rfs-ai-seo'); ?></p>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="rfs_ai_seo_image_quality"><?php esc_html_e('Quality', 'rfs-ai-seo'); ?></label></th>
				<td>
					<select name="rfs_ai_seo_image_quality" id="rfs_ai_seo_image_quality">
						<?php foreach (['low' => __('Low (cheapest)', 'rfs-ai-seo'), 'medium' => __('Medium', 'rfs-ai-seo'), 'high' => __('High (most detail)', 'rfs-ai-seo')] as $value => $label) : ?>
							<option value="<?php echo esc_attr($value); ?>" <?php selected($settings->get_image_quality(), $value); ?>><?php echo esc_html($label); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="rfs_ai_seo_image_size"><?php esc_html_e('Size', 'rfs-ai-seo'); ?></label></th>
				<td>
					<select name="rfs_ai_seo_image_size" id="rfs_ai_seo_image_size">
						<?php foreach (['1024x1024' => __('Square 1024 × 1024', 'rfs-ai-seo'), '1536x1024' => __('Landscape 1536 × 1024', 'rfs-ai-seo'), '1024x1536' => __('Portrait 1024 × 1536', 'rfs-ai-seo')] as $value => $label) : ?>
							<option value="<?php echo esc_attr($value); ?>" <?php selected($settings->get_image_size(), $value); ?>><?php echo esc_html($label); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
		</table>

		<hr>
		<h2><?php esc_html_e('Content defaults', 'rfs-ai-seo'); ?></h2>
		<p class="description"><?php esc_html_e('Starting values for the description generators. Each bulk page and product box can override them per run.', 'rfs-ai-seo'); ?></p>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="rfs_ai_seo_company_name"><?php esc_html_e('Company name', 'rfs-ai-seo'); ?></label></th>
				<td><input type="text" class="regular-text" name="rfs_ai_seo_company_name" id="rfs_ai_seo_company_name" value="<?php echo esc_attr(get_option('rfs_ai_seo_company_name', '')); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="rfs_ai_seo_content_tone"><?php esc_html_e('Tone of voice', 'rfs-ai-seo'); ?></label></th>
				<td>
					<select name="rfs_ai_seo_content_tone" id="rfs_ai_seo_content_tone">
						<?php foreach (\RFS_AI_SEO\Settings::tones() as $value => $label) : ?>
							<option value="<?php echo esc_attr($value); ?>" <?php selected($settings->get_content_tone(), $value); ?>><?php echo esc_html($label); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="rfs_ai_seo_description_words"><?php esc_html_e('Description length (words)', 'rfs-ai-seo'); ?></label></th>
				<td><input type="number" min="50" max="1000" step="10" name="rfs_ai_seo_description_words" id="rfs_ai_seo_description_words" value="<?php echo esc_attr((string) $settings->get_description_words()); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="rfs_ai_seo_short_sentences"><?php esc_html_e('Short description (sentences)', 'rfs-ai-seo'); ?></label></th>
				<td><input type="number" min="1" max="6" name="rfs_ai_seo_short_sentences" id="rfs_ai_seo_short_sentences" value="<?php echo esc_attr((string) $settings->get_short_sentences()); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e('Key features list', 'rfs-ai-seo'); ?></th>
				<td><label><input type="checkbox" name="rfs_ai_seo_include_features" value="1" <?php checked($settings->get_include_features()); ?>> <?php esc_html_e('Include a bullet-point list of key features in descriptions', 'rfs-ai-seo'); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e('Business context', 'rfs-ai-seo'); ?></th>
				<td><p class="description"><?php printf(wp_kses_post(__('Set on the <a href="%s">AI Trainer</a> page. It is sent with every description request.', 'rfs-ai-seo')), esc_url(admin_url('admin.php?page=rfs-ai-trainer'))); ?></p></td>
			</tr>
		</table>
```

Remove the older company-name row elsewhere on the page if one exists (search `rfs_ai_seo_company_name` in the view). Check the AI Trainer page slug with `grep -n "rfs-ai-trainer\|add_submenu_page" includes/class-admin.php` and use the real slug.

- [ ] **Step 6: Run the test, lint, save once in the browser**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-settings.php --skip-themes && php -l wp-content/plugins/rfs-ai-seo/admin/views/settings-page.php && php -l wp-content/plugins/rfs-ai-seo/includes/class-settings.php && php -l wp-content/plugins/rfs-ai-seo/includes/class-admin.php`
Expected: pass, no syntax errors. Then on staging save the settings page with quality `high`, size landscape, tone friendly, 200 words, 3 sentences, features unticked; `wp option get rfs_ai_seo_image_quality` → `high`, `wp option get rfs_ai_seo_include_features` → `0`. Reset to defaults afterwards.

- [ ] **Step 7: Commit**

```bash
git add includes/class-settings.php includes/class-admin.php admin/views/settings-page.php tests/test-settings.php
git commit -m "feat(settings): image quality/size and content defaults"
```

---

### Task 6: Image generator on gpt-image-1 via the gateway

**Files:**
- Modify: `includes/class-image-generator.php` (`call_gemini_api()` → `call_image_api()`, the three call sites 405-445, 1280-1296, 1596-1640, `get_source_image_data()` 526-555, `render_regenerate_button()` 241-277, remove `GEMINI_API_BASE`, `IMAGE_PRICING`, `estimate_cost_per_image()`, `calculate_image_cost()`, `get_image_cost_estimate()`), `admin/js/product-image-generator.js:22,103-109,140,186-187`, `admin/js/image-generator.js:99-119`
- Test: `tests/test-image-api.php`

**Interfaces:**
- Consumes: `Settings::get_image_quality()`, `get_image_size()` (Task 5); `Usage_Logger::log()` with `charged_gbp` (Task 3); `Settings::format_gbp()` (Task 4).
- Produces: `private function call_image_api(string $prompt, string $size, ?array $source_image, string $reference = ''): array|\WP_Error` returning `['image_data' => base64 string, 'mime_type' => 'image/png', 'charged_gbp' => ?float]`; `private function size_for(string $aspect_ratio): string`; `const IMAGE_TIMEOUT = 120`. AJAX success payloads keep `cost_formatted` (now pounds) and add `balance_gbp`.

- [ ] **Step 1: Write the failing test**

`tests/test-image-api.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\Image_Generator;
use RFS_AI_SEO\Settings;

$gen = new Image_Generator(new Settings());
$call = \Closure::bind(function (string $prompt, string $size, ?array $source, string $ref = '') {
	return $this->call_image_api($prompt, $size, $source, $ref);
}, $gen, Image_Generator::class);
$size_for = \Closure::bind(fn(string $r) => $this->size_for($r), $gen, Image_Generator::class);

$png = ['data' => base64_encode('fakepng'), 'mime_type' => 'image/png'];
$ok = rfs_response(200, ['data' => [['b64_json' => base64_encode('outputpng')]]], ['x-charged-gbp' => '0.0400', 'x-balance-gbp' => '9.96']);

// 1. With a source photo: multipart edit.
rfs_mock_http([$ok]);
$r = $call('Clean studio shot', '1024x1024', $png, '555');
rfs_assert(!is_wp_error($r), 'edit succeeds');
$c = rfs_last_call();
rfs_assert(str_ends_with($c['url'], '/openai/v1/images/edits'), 'edits endpoint with a source');
rfs_assert(str_starts_with($c['args']['headers']['Content-Type'], 'multipart/form-data; boundary='), 'multipart content type');
rfs_assert_same('Bearer ' . ATS_PORTAL_KEY_IMAGES, $c['args']['headers']['Authorization'], 'images key used');
rfs_assert_same('ats:image:product', $c['args']['headers']['X-Purpose'], 'image purpose');
rfs_assert_same('555', $c['args']['headers']['X-Reference'], 'reference');
rfs_assert(str_contains($c['args']['body'], 'name="image[]"; filename="source.png"'), 'image[] part present');
rfs_assert(str_contains($c['args']['body'], "name=\"model\"\r\n\r\ngpt-image-1"), 'model field present');
rfs_assert(str_contains($c['args']['body'], "name=\"size\"\r\n\r\n1024x1024"), 'size field present');
rfs_assert(str_contains($c['args']['body'], "name=\"quality\"\r\n\r\n"), 'quality field present');
rfs_assert(str_contains($c['args']['body'], 'fakepng'), 'decoded source bytes in body');
rfs_assert_same(base64_encode('outputpng'), $r['image_data'], 'b64 passed through');
rfs_assert_same('image/png', $r['mime_type'], 'png mime');
rfs_assert_same(0.04, $r['charged_gbp'], 'charge read');
rfs_assert_same(Image_Generator::IMAGE_TIMEOUT, $c['args']['timeout'], 'long timeout');

// 2. No source: JSON generation.
rfs_mock_http([$ok]);
$r = $call('A diamond blade on white', '1536x1024', null);
$c = rfs_last_call();
rfs_assert(str_ends_with($c['url'], '/openai/v1/images/generations'), 'generations endpoint without a source');
rfs_assert_same('application/json', $c['args']['headers']['Content-Type'], 'JSON for generations');
$body = json_decode($c['args']['body'], true);
rfs_assert_same('gpt-image-1', $body['model'], 'model in JSON');
rfs_assert_same('1536x1024', $body['size'], 'size in JSON');

// 3. Errors.
rfs_mock_http([rfs_response(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'no']])]);
$r = $call('x', '1024x1024', null);
rfs_assert_same('ats_portal_out_of_credit', $r->get_error_code(), '402 maps');

rfs_mock_http([rfs_response(200, ['data' => []])]);
$r = $call('x', '1024x1024', null);
rfs_assert_same('no_image', $r->get_error_code(), 'empty data → no_image');

rfs_mock_http([new WP_Error('http_request_failed', 'timeout')]);
$r = $call('x', '1024x1024', null);
rfs_assert_same('ats_portal_unavailable', $r->get_error_code(), 'network → unavailable');

// 4. Aspect ratio mapping.
rfs_assert_same('1024x1024', $size_for('1:1'), 'square');
rfs_assert_same('1536x1024', $size_for('16:9'), 'landscape');
rfs_assert_same('1024x1536', $size_for('9:16'), 'portrait');
rfs_assert_same((new Settings())->get_image_size(), $size_for('weird'), 'unknown → settings size');

rfs_done('image-api');
```

- [ ] **Step 2: Run it to see it fail**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-image-api.php --skip-themes`
Expected: `Call to undefined method RFS_AI_SEO\Image_Generator::call_image_api()`.

- [ ] **Step 3: Implement the transport**

In `includes/class-image-generator.php` add `use RedFrogStudio\AtsAiPortal\Portal;`, delete `GEMINI_API_BASE`, `IMAGE_PRICING`, `estimate_cost_per_image()`, `calculate_image_cost()`, `get_image_cost_estimate()` and `call_gemini_api()`, and add:

```php
	/** Seconds to wait for gpt-image-1 (slow at high quality). */
	public const IMAGE_TIMEOUT = 120;

	private const IMAGE_MODEL = 'gpt-image-1';

	/**
	 * Generate one image through the Red Frog portal gateway.
	 *
	 * With a source photo the request is a multipart edit; without one it is a
	 * JSON generation. Either way the result carries base64 PNG data.
	 *
	 * @param string     $prompt       Full prompt.
	 * @param string     $size         1024x1024 | 1536x1024 | 1024x1536.
	 * @param array|null $source_image ['data' => base64, 'mime_type' => image/jpeg|png|webp] or null.
	 * @param string     $reference    Attachment or product id for the portal log.
	 * @return array|\WP_Error ['image_data' => base64, 'mime_type' => 'image/png', 'charged_gbp' => ?float]
	 */
	private function call_image_api(string $prompt, string $size, ?array $source_image, string $reference = ''): array|\WP_Error {
		if (!Portal::has_key('images')) {
			return new \WP_Error('ats_portal_no_key', __('AI is not connected. Run: wp ats secret set gateway_key_images', 'rfs-ai-seo'));
		}

		$quality = $this->settings->get_image_quality();
		$headers = Portal::headers('images', 'ats:image:product', $reference);

		if ($source_image) {
			$boundary = 'rfs' . wp_generate_password(24, false);
			$ext = match ($source_image['mime_type']) {
				'image/jpeg' => 'jpg',
				'image/webp' => 'webp',
				default => 'png',
			};
			$fields = [
				'model' => self::IMAGE_MODEL,
				'prompt' => $prompt,
				'size' => $size,
				'quality' => $quality,
				'n' => '1',
			];
			$body = '';
			foreach ($fields as $name => $value) {
				$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
			}
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"image[]\"; filename=\"source.{$ext}\"\r\n";
			$body .= "Content-Type: {$source_image['mime_type']}\r\n\r\n" . base64_decode($source_image['data']) . "\r\n";
			$body .= "--{$boundary}--\r\n";
			$headers['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
			$url = Portal::openai_url('/images/edits');
		} else {
			$body = wp_json_encode([
				'model' => self::IMAGE_MODEL,
				'prompt' => $prompt,
				'size' => $size,
				'quality' => $quality,
				'n' => 1,
			]);
			$url = Portal::openai_url('/images/generations');
		}

		$response = wp_remote_post($url, ['headers' => $headers, 'body' => $body, 'timeout' => self::IMAGE_TIMEOUT]);
		$code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

		if (is_wp_error($response) || $code >= 500) {
			return new \WP_Error('ats_portal_unavailable', __('AI service unavailable, try again.', 'rfs-ai-seo'));
		}
		$raw = (string) wp_remote_retrieve_body($response);
		if ($code !== 200) {
			return Portal::error($code, $raw);
		}
		$data = json_decode($raw, true);
		$b64 = $data['data'][0]['b64_json'] ?? '';
		if (!is_string($b64) || $b64 === '') {
			return new \WP_Error('no_image', __('The AI service returned no image.', 'rfs-ai-seo'));
		}

		return [
			'image_data' => $b64,
			'mime_type' => 'image/png',
			'charged_gbp' => Portal::observe($response),
		];
	}

	/**
	 * Map the legacy aspect-ratio setting onto a gpt-image-1 size.
	 */
	private function size_for(string $aspect_ratio): string {
		return match ($aspect_ratio) {
			'1:1' => '1024x1024',
			'16:9', '4:3', '3:2' => '1536x1024',
			'9:16', '3:4', '2:3' => '1024x1536',
			default => $this->settings->get_image_size(),
		};
	}
```

(Images are not retried: a second attempt at a slow 120-second request would hold the admin page too long. Spec §7 copy is kept.)

Then in `get_source_image_data()` remove `image/gif` from the supported list (gpt-image-1 edits accept png, jpeg, webp).

- [ ] **Step 4: Replace the three call sites**

For each of the three sites (single attachment ~405-445, featured ~1280-1296, product image ~1596-1640):

1. Delete the `$api_key = $this->settings->get_gemini_api_key();` line and its `if (empty($api_key)) { return new \WP_Error(…'Gemini API key is not configured.'…) }` block.
2. Replace `$this->call_gemini_api($api_key, $prompt, $aspect_ratio, $source_image_data)` with `$this->call_image_api($prompt, $this->size_for($aspect_ratio), $source_image_data, (string) $attachment_id)` (use the id variable in scope: `$attachment_id`, the featured source id, or `$original_attachment->ID`). Where the site has no `$aspect_ratio`, pass `$this->settings->get_image_size()` directly.
3. The `save_base64_image($response['image_data'], $response['mime_type'], …)` line stays.
4. Replace the cost/usage block (`$model = $this->settings->get_image_model(); $usage = …; $cost = $this->calculate_image_cost(…)`) with:

```php
			$charged = (float) ($response['charged_gbp'] ?? 0);
			$logger->log($new_attachment_id, 'image_generation', [
				'tokens_prompt' => 0,
				'tokens_completion' => 0,
				'tokens_total' => 0,
				'model' => self::IMAGE_MODEL,
				'charged_gbp' => $charged,
				'generated_title' => $attachment->post_title,
				'generated_description' => mb_substr($prompt, 0, 500),
			]);
```

(keep whatever extra keys the existing log call passes, such as `user_id`).

5. In the AJAX success payloads that used `'cost_formatted' => $this->settings->format_cost($cost)` return `'cost_formatted' => $this->settings->format_gbp($charged), 'balance_gbp' => Portal::balance(),`.
6. The AJAX error branches add `'code' => $result->get_error_code()`.

`render_regenerate_button()` (241-277): change the label to `Regenerate with AI`, drop the Gemini wording, and when `!Portal::has_key('images')` render the button with `disabled` and `title="AI not connected"`.

JS:
- `admin/js/product-image-generator.js` 103-109: replace the cost-estimate fetch with `var est = rfsAiSeo.imageEstimate; $('#rfs-cost-estimate').text(est ? 'About £' + Number(est).toFixed(2) + ' per image, based on recent runs' : '').toggle(!!est);`. Lines 140 and 186-187 keep reading `response.data.cost_formatted` and additionally show `response.data.balance_gbp` as `Balance £x.xx` when it is a number.
- `admin/js/image-generator.js` 99-119: same `cost_formatted` + `balance_gbp` handling; remove any `usd`/`tokens` wording.

- [ ] **Step 5: Run the test, lint, one real image on staging**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-image-api.php --skip-themes && php -l wp-content/plugins/rfs-ai-seo/includes/class-image-generator.php && node --check wp-content/plugins/rfs-ai-seo/admin/js/product-image-generator.js && node --check wp-content/plugins/rfs-ai-seo/admin/js/image-generator.js && grep -n "gemini\|Gemini\|calculate_image_cost\|IMAGE_PRICING" wp-content/plugins/rfs-ai-seo/includes/class-image-generator.php`
Expected: pass, no syntax errors, grep empty.

Then, only if the staging wallet has credit (`wp eval 'var_dump(\RedFrogStudio\AtsAiPortal\Portal::balance());'` > 0.10), generate one product image from a product edit screen at quality `low` and confirm: a new attachment appears, the log row has `charged_gbp > 0`, and the portal activity shows purpose `ats:image:product`. If the wallet is at £0, note that in the task report and skip; the mocked test is the gate.

- [ ] **Step 6: Commit**

```bash
git add includes/class-image-generator.php admin/js/product-image-generator.js admin/js/image-generator.js tests/test-image-api.php
git commit -m "feat(images): generate product images with gpt-image-1 through the portal"
```

---

### Task 7: Content controls (tone, length, keywords, features, skip-existing, pause/stop)

**Files:**
- Modify: `includes/class-description-generator.php` (`generate_for_product()` 47-118, `build_description_prompt()` 119-179, the short-description equivalents ~440-540, `ajax_generate_description()` 238, `ajax_bulk_generate_description()` 333 and the short-description AJAX pair), `admin/views/description-bulk-page.php`, `admin/views/short-description-bulk-page.php`, `admin/views/meta-box.php:129-160` (and the short-description block below it), `admin/js/description-bulk.js:250-280`, `admin/js/short-description-bulk.js`, `admin/js/description-generator.js`, `admin/js/short-description-generator.js`
- Test: `tests/test-prompts.php`, `tests/test-generate.php`

**Interfaces:**
- Consumes: `OpenAI_Client` (Task 2), `Settings` accessors (Task 5), `Usage_Logger::average_charge()` (Task 3), `Portal::balance()`, `Portal::credits_url()`.
- Produces on `Description_Generator`: `const TONE_GUIDE`; `build_description_prompt(array $data, string $business_context, array $options = []): string`; `build_short_description_prompt(array $data, string $business_context, array $options = []): string`; `generate_for_product(int $product_id, array $options = []): array|\WP_Error` and `generate_short_for_product(int $product_id, array $options = []): array|\WP_Error` (match the existing short-description method name; rename only if it is private) returning `['success' => true, 'description' => string, 'tokens' => [...], 'charged_gbp' => ?float, 'balance_gbp' => ?float, 'current_description' => string]`; `private function resolve_options(array $options, string $kind, int $product_id): array` with keys `tone`, `words` (description) or `sentences` (short), `keywords` (string), `features` (bool); `private function should_skip(int $product_id, string $kind): bool`. AJAX request fields: `tone`, `words`, `sentences`, `keywords`, `features` (`'1'`/`'0'`), `skip_existing` (`'1'`/`'0'`, bulk only). Skipped bulk items respond `wp_send_json_success(['skipped' => true, 'message' => 'Already has content'])`. Error responses carry `code`.

- [ ] **Step 1: Write the failing prompt test**

`tests/test-prompts.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\Description_Generator;

$gen = new Description_Generator();
$data = ['product_name' => 'Test Blade', 'product_url' => 'https://example.test/p', 'product_description' => '', 'short_description' => '', 'categories' => 'Blades', 'attributes' => '', 'acf_all' => '', 'similar_products' => ''];

$p = $gen->build_description_prompt($data, 'We sell diamond tools.', ['tone' => 'technical', 'words' => 320, 'keywords' => 'diamond blade, 115mm', 'features' => true]);
rfs_assert(str_contains($p, 'Tone of voice: ' . Description_Generator::TONE_GUIDE['technical']), 'tone line');
rfs_assert(str_contains($p, 'Length: about 320 words'), 'length line');
rfs_assert(str_contains($p, 'focus keywords in naturally: diamond blade, 115mm'), 'keywords line');
rfs_assert(str_contains($p, 'Include a bullet-point list of key features'), 'features on');
rfs_assert(!str_contains($p, '200-400 words'), 'old fixed length removed');
rfs_assert(str_contains($p, 'We sell diamond tools.'), 'business context kept');
rfs_assert(str_contains($p, 'RESPOND IN JSON FORMAT ONLY'), 'JSON instruction kept');

$p = $gen->build_description_prompt($data, '', ['tone' => 'friendly', 'words' => 150, 'keywords' => '', 'features' => false]);
rfs_assert(str_contains($p, 'Do not use bullet lists'), 'features off');
rfs_assert(!str_contains($p, 'focus keywords'), 'no keywords line when empty');

$s = $gen->build_short_description_prompt($data, '', ['tone' => 'professional', 'sentences' => 3, 'keywords' => 'blade']);
rfs_assert(str_contains($s, 'exactly 3 sentences'), 'sentence count');
rfs_assert(str_contains($s, 'Tone of voice: ' . Description_Generator::TONE_GUIDE['professional']), 'short tone line');

rfs_done('prompts');
```

- [ ] **Step 2: Write the failing generate test**

`tests/test-generate.php`:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

use RFS_AI_SEO\Description_Generator;

$product = new WC_Product_Simple();
$product->set_name('Harness Test Product');
$product->set_description('');
$product->set_status('draft');
$pid = $product->save();
rfs_assert($pid > 0, 'test product created');

$gen = new Description_Generator();
$ok = rfs_response(200, [
	'choices' => [['message' => ['content' => '{"description":"<p>Generated</p>"}']]],
	'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
], ['x-charged-gbp' => '0.0200', 'x-balance-gbp' => '5.00']);

// Happy path with options and charge.
$before = rfs_log_count();
rfs_mock_http([$ok]);
$r = $gen->generate_for_product($pid, ['tone' => 'friendly', 'words' => 120, 'keywords' => 'harness']);
rfs_assert(!is_wp_error($r), 'generate ok');
rfs_assert_same(0.02, $r['charged_gbp'], 'charge returned');
rfs_assert_same(5.0, $r['balance_gbp'], 'balance returned');
rfs_assert_same($before + 1, rfs_log_count(), 'one log row');
$sent = json_decode(rfs_last_call()['args']['body'], true);
$prompt = $sent['messages'][count($sent['messages']) - 1]['content'];
rfs_assert(str_contains($prompt, 'about 120 words'), 'option reached the prompt');
rfs_assert(str_contains($prompt, 'harness'), 'keywords reached the prompt');

// 402 mid-run: error with code, no log row.
$before = rfs_log_count();
rfs_mock_http([rfs_response(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'no']])]);
$r = $gen->generate_for_product($pid);
rfs_assert_same('ats_portal_out_of_credit', $r->get_error_code(), '402 surfaces');
rfs_assert_same($before, rfs_log_count(), 'no log row on 402');

// Yoast focus keyword is the default keywords.
update_post_meta($pid, '_yoast_wpseo_focuskw', 'yoastkw');
rfs_mock_http([$ok]);
$gen->generate_for_product($pid);
$sent = json_decode(rfs_last_call()['args']['body'], true);
rfs_assert(str_contains($sent['messages'][count($sent['messages']) - 1]['content'], 'yoastkw'), 'Yoast focus keyword used by default');

// should_skip: empty → false, has content → true, and the bulk AJAX path makes no HTTP call.
$skip = \Closure::bind(fn(int $id, string $k) => $this->should_skip($id, $k), $gen, Description_Generator::class);
rfs_assert_same(false, $skip($pid, 'description'), 'no description → not skipped');
$product = wc_get_product($pid);
$product->set_description('<p>Existing</p>');
$product->save();
rfs_assert_same(true, $skip($pid, 'description'), 'existing description → skipped');

wp_delete_post($pid, true);
rfs_done('generate');
```

- [ ] **Step 3: Run both to see them fail**

Run: `wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-prompts.php --skip-themes; wp eval-file wp-content/plugins/rfs-ai-seo/tests/test-generate.php --skip-themes`
Expected: `TONE_GUIDE` undefined / `build_description_prompt` argument count or missing option lines; generate test fails on `charged_gbp`.

- [ ] **Step 4: Implement the generator**

In `includes/class-description-generator.php` add `use RedFrogStudio\AtsAiPortal\Portal;` and:

```php
	/** Tone keys → prompt guidance. */
	public const TONE_GUIDE = [
		'professional' => 'professional and confident, written for trade buyers',
		'friendly' => 'warm and conversational, plain English',
		'technical' => 'precise and specification-led, for engineers and specifiers',
	];

	/**
	 * Merge request options with the Settings defaults and the Yoast focus keyword.
	 *
	 * @param string $kind 'description' or 'short'.
	 */
	private function resolve_options(array $options, string $kind, int $product_id): array {
		$settings = new Settings();
		$tone = (string) ($options['tone'] ?? '');
		$keywords = trim((string) ($options['keywords'] ?? ''));
		if ($keywords === '') {
			$keywords = trim((string) get_post_meta($product_id, '_yoast_wpseo_focuskw', true));
		}
		$resolved = [
			'tone' => array_key_exists($tone, self::TONE_GUIDE) ? $tone : $settings->get_content_tone(),
			'keywords' => $keywords,
			'features' => array_key_exists('features', $options) ? (bool) $options['features'] : $settings->get_include_features(),
		];
		if ($kind === 'short') {
			$resolved['sentences'] = max(1, min(6, (int) ($options['sentences'] ?? 0) ?: $settings->get_short_sentences()));
		} else {
			$resolved['words'] = max(50, min(1000, (int) ($options['words'] ?? 0) ?: $settings->get_description_words()));
		}
		return $resolved;
	}

	/**
	 * True when the product already has content of this kind (used by skip-existing).
	 */
	private function should_skip(int $product_id, string $kind): bool {
		$product = wc_get_product($product_id);
		if (!$product) {
			return false;
		}
		$text = $kind === 'short' ? $product->get_short_description() : $product->get_description();
		return trim(wp_strip_all_tags((string) $text)) !== '';
	}
```

`generate_for_product(int $product_id, array $options = [])`:
- after collecting `$data` and `$business_context`: `$opts = $this->resolve_options($options, 'description', $product_id); $prompt = $this->build_description_prompt($data, $business_context, $opts);`
- construct `new OpenAI_Client($model, 'ats:content:description', (string) $product_id)` (already from Task 2);
- after logging, return `['success' => true, 'description' => …, 'tokens' => …, 'charged_gbp' => $result['charged_gbp'] ?? null, 'balance_gbp' => Portal::balance(), 'current_description' => $product->get_description()]`.
- Pass `'charged_gbp' => $result['charged_gbp'] ?? 0` into `$logger->log(...)`.

Same for the short-description method with `'short'`, `build_short_description_prompt`, purpose `ats:content:short-description`, `current_description` = `$product->get_short_description()`.

`build_description_prompt(array $data, string $business_context, array $options = [])`: inside the REQUIREMENTS list replace the `- Length: 200-400 words` line with these lines (built before the heredoc/string):

```php
		$tone = self::TONE_GUIDE[$options['tone'] ?? 'professional'] ?? self::TONE_GUIDE['professional'];
		$words = (int) ($options['words'] ?? 150);
		$lines = [
			"- Tone of voice: {$tone}",
			"- Length: about {$words} words",
		];
		if (!empty($options['keywords'])) {
			$lines[] = '- Work these focus keywords in naturally: ' . $options['keywords'];
		}
		$lines[] = !empty($options['features'])
			? '- Include a bullet-point list of key features'
			: '- Do not use bullet lists; write flowing paragraphs';
		$control_block = implode("\n", $lines);
```

and splice `$control_block` where the length line was. Keep every other requirement line and the closing `RESPOND IN JSON FORMAT ONLY: {"description": "..."}`.

`build_short_description_prompt(array $data, string $business_context, array $options = [])`: same tone line, keywords line, and `- Length: exactly {$sentences} sentences` where `$sentences = (int) ($options['sentences'] ?? 2)`.

AJAX handlers (`ajax_generate_description`, `ajax_bulk_generate_description` and the two short-description handlers): after the nonce/capability checks, read

```php
		$options = [
			'tone' => sanitize_key($_POST['tone'] ?? ''),
			'words' => absint($_POST['words'] ?? 0),
			'sentences' => absint($_POST['sentences'] ?? 0),
			'keywords' => sanitize_text_field(wp_unslash($_POST['keywords'] ?? '')),
		];
		if (isset($_POST['features'])) {
			$options['features'] = $_POST['features'] === '1';
		}
```

Bulk handlers only, before generating:

```php
		$skip_existing = ($_POST['skip_existing'] ?? '1') === '1';
		if ($skip_existing && $this->should_skip($product_id, 'description')) { // 'short' in the short handler
			wp_send_json_success(['skipped' => true, 'message' => __('Already has content', 'rfs-ai-seo')]);
		}
```

Every `wp_send_json_error(['message' => $result->get_error_message()])` becomes `wp_send_json_error(['message' => $result->get_error_message(), 'code' => $result->get_error_code()])`.

- [ ] **Step 5: Bulk pages**

In `admin/views/description-bulk-page.php` (and the short-description page with `rfs_short_desc_bulk_*` ids, `sentences` instead of `words`, `average_charge('product_short_description')`), directly under the page `<h1>`:

```php
<?php
$settings = new \RFS_AI_SEO\Settings();
$estimate = (new \RFS_AI_SEO\Usage_Logger())->average_charge('product_description');
$connected = \RedFrogStudio\AtsAiPortal\Portal::has_key('content');
do_action('ats_ai_portal_credits_bar');
?>
<div class="rfs-bulk-controls" style="display:flex;gap:16px;flex-wrap:wrap;align-items:end;margin:12px 0">
	<label><?php esc_html_e('Tone', 'rfs-ai-seo'); ?><br>
		<select id="rfs_desc_bulk_tone">
			<?php foreach (\RFS_AI_SEO\Settings::tones() as $value => $label) : ?>
				<option value="<?php echo esc_attr($value); ?>" <?php selected($settings->get_content_tone(), $value); ?>><?php echo esc_html($label); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<label><?php esc_html_e('Words', 'rfs-ai-seo'); ?><br>
		<input type="number" id="rfs_desc_bulk_words" min="50" max="1000" step="10" value="<?php echo esc_attr((string) $settings->get_description_words()); ?>" style="width:90px">
	</label>
	<label><input type="checkbox" id="rfs_desc_bulk_skip_existing" checked> <?php esc_html_e('Skip products that already have a description', 'rfs-ai-seo'); ?></label>
	<span id="rfs_desc_bulk_estimate" class="description">
		<?php if ($estimate) : ?>
			<?php printf(esc_html__('About %s per product, based on your last 20', 'rfs-ai-seo'), esc_html($settings->format_gbp($estimate))); ?>
		<?php endif; ?>
	</span>
</div>
<div id="rfs_desc_bulk_out_of_credit" class="notice notice-error inline" style="display:none"><p>
	<?php esc_html_e('Out of AI credit. The run has stopped.', 'rfs-ai-seo'); ?>
	<a class="button button-primary" href="<?php echo esc_url(\RedFrogStudio\AtsAiPortal\Portal::credits_url()); ?>"><?php esc_html_e('Top up', 'rfs-ai-seo'); ?></a>
</p></div>
<div id="rfs_desc_bulk_paused" class="notice notice-warning inline" style="display:none"><p>
	<?php esc_html_e('AI service unavailable. The run is paused.', 'rfs-ai-seo'); ?>
	<button type="button" class="button" id="rfs_desc_bulk_resume_btn"><?php esc_html_e('Resume', 'rfs-ai-seo'); ?></button>
</p></div>
```

Next to the existing Stop button add `<span id="rfs_desc_bulk_total" class="description" style="margin-left:8px"></span>`. Add `<?php disabled(!$connected); ?>` to the Generate/Start button.

- [ ] **Step 6: Bulk JS**

In `admin/js/description-bulk.js` (mirror in `short-description-bulk.js` with the short ids and `sentences`):

1. In `this.results` add `skipped: 0, charged: 0`.
2. In the `data:` object of the AJAX call (250-280) add:

```js
tone: $('#rfs_desc_bulk_tone').val(),
words: $('#rfs_desc_bulk_words').val(),
skip_existing: $('#rfs_desc_bulk_skip_existing').is(':checked') ? '1' : '0',
```

3. In `success`:

```js
if (response.success && response.data.skipped) {
	this.results.skipped++;
	this.logResult(itemName, true, 'Skipped (already has content)');
} else if (response.success) {
	this.results.success++;
	this.results.tokens += response.data.tokens.total;
	var charged = Number(response.data.charged_gbp || 0);
	this.results.charged += charged;
	$('#rfs_desc_bulk_total').text('Spent £' + this.results.charged.toFixed(2) + ' this run');
	this.logResult(itemName, true, 'Generated (£' + charged.toFixed(3) + ')');
} else {
	var code = response.data && response.data.code;
	if (code === 'ats_portal_out_of_credit') {
		this.logResult(itemName, false, response.data.message);
		this.halted = 'credit';
		$('#rfs_desc_bulk_out_of_credit').show();
		this.stopGeneration();          // the existing Stop-button method; use its real name
		return;
	}
	if (code === 'ats_portal_unavailable') {
		this.logResult(itemName, false, response.data.message);
		this.halted = 'paused';
		$('#rfs_desc_bulk_paused').show();
		return;                         // do not advance currentIndex; Resume retries this item
	}
	this.results.failed++;
	this.logResult(itemName, false, (response.data && response.data.message) || 'Unknown error');
}
```

4. In `complete`: `if (this.halted) { return; } this.currentIndex++; …` (the existing advance), and reset `this.halted = null` at the start of each item.
5. Resume handler: `$('#rfs_desc_bulk_resume_btn').on('click', function () { $('#rfs_desc_bulk_paused').hide(); self.halted = null; self.processNext(); });` (use the real "process next item" method name).
6. Summary line includes skipped count.

- [ ] **Step 7: Meta box**

`admin/views/meta-box.php` 129-160 (and the short-description block): above `.rfs-generate-btn-wrap` insert a controls row:

```php
<?php $settings = new \RFS_AI_SEO\Settings(); $connected = \RedFrogStudio\AtsAiPortal\Portal::has_key('content'); $focuskw = get_post_meta($post->ID, '_yoast_wpseo_focuskw', true); ?>
<div class="rfs-generate-controls" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:6px">
	<select id="rfs_description_tone" title="<?php esc_attr_e('Tone', 'rfs-ai-seo'); ?>">
		<?php foreach (\RFS_AI_SEO\Settings::tones() as $value => $label) : ?>
			<option value="<?php echo esc_attr($value); ?>" <?php selected($settings->get_content_tone(), $value); ?>><?php echo esc_html($label); ?></option>
		<?php endforeach; ?>
	</select>
	<input type="number" id="rfs_description_words" min="50" max="1000" step="10" value="<?php echo esc_attr((string) $settings->get_description_words()); ?>" title="<?php esc_attr_e('Words', 'rfs-ai-seo'); ?>" style="width:80px">
	<input type="text" id="rfs_description_keywords" value="<?php echo esc_attr((string) $focuskw); ?>" placeholder="<?php esc_attr_e('Focus keywords', 'rfs-ai-seo'); ?>" style="flex:1;min-width:160px">
</div>
```

Short block: ids `rfs_short_description_tone`, `rfs_short_description_sentences` (min 1 max 6), `rfs_short_description_keywords`. Add `<?php disabled(!$connected); ?>` to `#rfs_generate_description_btn` and the short button. Relabel the existing preview buttons: the one that saves → `Apply`, the one that closes → `Discard`. Restore is unchanged.

`admin/js/description-generator.js` (and short): send `tone`, `words`/`sentences`, `keywords` from those inputs; on success append `Charged £` + `Number(response.data.charged_gbp || 0).toFixed(3)` to `#rfs_description_token_info` (short: its own info span); on error show `response.data.message` and, when `response.data.code === 'ats_portal_out_of_credit'`, append an `<a>` to `rfsAiSeo.creditsUrl` reading "Top up". Add `'creditsUrl' => \RedFrogStudio\AtsAiPortal\Portal::credits_url()` to the `rfsAiSeo` localisation in `class-rfs-ai-seo.php`.

- [ ] **Step 8: Run tests, lint, browser check**

Run: `bash wp-content/plugins/rfs-ai-seo/tests/run.sh && for f in description-bulk short-description-bulk description-generator short-description-generator; do node --check wp-content/plugins/rfs-ai-seo/admin/js/$f.js; done && php -l wp-content/plugins/rfs-ai-seo/includes/class-description-generator.php && for v in meta-box description-bulk-page short-description-bulk-page; do php -l wp-content/plugins/rfs-ai-seo/admin/views/$v.php; done`
Expected: all pass, no syntax errors. Open the description bulk page on staging: credits bar renders, controls present, estimate line present or empty. Run a bulk of 2 products with skip-existing on against products that already have descriptions: both log "Skipped", portal activity unchanged.

- [ ] **Step 9: Commit**

```bash
git add includes/class-description-generator.php includes/class-rfs-ai-seo.php admin/ tests/test-prompts.php tests/test-generate.php
git commit -m "feat(content): tone, length, keywords, features and skip-existing controls; charge and pause/stop handling"
```

---

### Task 8: Dashboard, stats, credits bar, docs, leftovers, push

**Files:**
- Modify: `admin/views/dashboard-page.php:38-42,105-108`, `admin/views/usage-stats-page.php`, every `admin/views/*bulk*.php` not already carrying the credits bar, `README.md`, `CHANGELOG.md` (create if absent)
- Test: run the whole suite + grep gate

**Interfaces:**
- Consumes: `Portal::balance()`, `Portal::credits_url()`, `do_action('ats_ai_portal_credits_bar')`, `Usage_Logger::get_stats()['charged_gbp']`, `Settings::format_gbp()`.

- [ ] **Step 1: Dashboard and stats**

`admin/views/dashboard-page.php` 38-42: replace the `Credits_Manager::maybe_init_balance(); $credit_balance = Credits_Manager::get_balance();` block and its display with:

```php
<?php
$balance = \RedFrogStudio\AtsAiPortal\Portal::balance();
$connected = \RedFrogStudio\AtsAiPortal\Portal::has_key('content') && \RedFrogStudio\AtsAiPortal\Portal::has_key('images');
?>
<div class="rfs-dashboard-credits">
	<h3><?php esc_html_e('AI credit', 'rfs-ai-seo'); ?></h3>
	<?php if (!$connected) : ?>
		<p><strong><?php esc_html_e('Not connected', 'rfs-ai-seo'); ?></strong></p>
	<?php elseif ($balance === null) : ?>
		<p><?php esc_html_e('Balance not available right now.', 'rfs-ai-seo'); ?></p>
	<?php else : ?>
		<p class="rfs-dashboard-balance"><?php echo esc_html($settings->format_gbp($balance)); ?></p>
	<?php endif; ?>
	<a class="button" href="<?php echo esc_url(\RedFrogStudio\AtsAiPortal\Portal::credits_url()); ?>"><?php esc_html_e('AI Credits', 'rfs-ai-seo'); ?></a>
</div>
```

Lines 105-108: `$settings->format_cost($stats['estimated_cost'])` with label "Est. Cost" → `$settings->format_gbp($stats['charged_gbp'])` with label `Spent`. Same substitution in `admin/views/usage-stats-page.php` (grep `estimated_cost` and `format_cost`).

Add `<?php do_action('ats_ai_portal_credits_bar'); ?>` under the `<h1>` of the dashboard, usage stats page, the alt-text bulk page, the meta bulk page and the image bulk page (any `admin/views/*bulk*.php` without it after Task 7).

- [ ] **Step 2: Docs**

`README.md`: replace the setup section about OpenAI/Gemini keys and Stripe with: requires the ATS AI Portal plugin; keys are sealed with `wp ats secret set gateway_key_content` / `gateway_key_images`; credits are topped up on AI Tools → AI Credits; text models gpt-4o/gpt-4o-mini, images gpt-image-1; settings described (quality, size, content defaults). `CHANGELOG.md` entry `2.0.0 (2026-10-16)`: gateway migration, gpt-image-1, content controls, charge logging, removed credit ledger/Stripe/Gemini/currency, upgrade routine.

- [ ] **Step 3: Leftover gate and full suite**

Run from the plugin dir:

```bash
grep -rn "Gemini\|gemini\|Stripe\|stripe\|Credits_Manager\|calculate_cost\|check_spending_cap\|cost_multiplier\|display_currency\|RFS_AI_SEO_GEMINI\|RFS_AI_SEO_OPEN_AI_KEY\|api.openai.com" --include=*.php --include=*.js --include=*.md . | grep -v "^./uninstall.php\|^./CHANGELOG.md\|maybe_upgrade\|^./tests/"
bash tests/run.sh
for f in $(git ls-files '*.php'); do php -l "$f" | grep -v "No syntax errors"; done
for f in $(git ls-files '*.js'); do node --check "$f"; done
```

Expected: first grep prints nothing (the only allowed mentions are the option names deleted in `uninstall.php` and `maybe_upgrade()`, and the changelog), every test passes, no lint output. Then `wp plugin list --name=rfs-ai-seo --field=version` → `2.0.0` and `wp option get rfs_ai_seo_version` → `2.0.0` after loading any admin page once.

- [ ] **Step 4: Commit and push**

```bash
git add -A
git commit -m "feat: 2.0.0 dashboard on portal balance, docs, leftover cleanup"
git push origin master
```

---

## Out of scope for this plan

- Production deployment (needs Dom's go-ahead; backups go in `ai-backups/ai-portal-20261016/` on prod).
- Removing `RFS_AI_SEO_GEMINI_API_KEY` / `RFS_AI_SEO_OPENAI_API_KEY` constants from `wp-config.php` on either site (listed in the spec's rollout; done by hand after prod is verified).
- The Brevo email generator (Plan 3).
