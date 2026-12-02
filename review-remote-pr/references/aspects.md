# Review aspects

Each subagent reads only its own section. The checklists are prompts for attention, not a quota: report only real problems in **changed or directly affected code**, with evidence. Don't report problems in untouched legacy code unless the change makes them worse or depends on them. The project's own rules (CLAUDE.md, phpcs/phpstan/deptrac configs, `.context/lessons`) take precedence over these generic points.

## Contents
1. [OOP in PHP 8.2+](#1-oop-in-php-82)
2. [WordPress rules](#2-wordpress-rules)
3. [Test quality](#3-test-quality)
4. [Security](#4-security)
5. [Performance](#5-performance)

---

## 1. OOP in PHP 8.2+

- **Responsibilities:** each class has one reason to change. Watch for god classes, managers that do everything, and hook callbacks with business logic inline.
- **Dependencies:** constructor injection instead of `new` deep inside methods, static calls to services, globals or singletons, where the project has a better pattern. Depend on interfaces at module boundaries.
- **Types:** `declare(strict_types=1)` where the project uses it. Parameter, return and property types everywhere, nullable types only when null is meaningful, no `mixed` where a precise type is known. PHPDoc generics (`array<int, Foo>`, `list<string>`) for arrays.
- **Modern features used where they fit:** `readonly` properties and classes for value objects, constructor promotion, backed `enum`s instead of string or int constants, `match` instead of `switch` chains, first-class callables, `never`, DNF types (8.2), constants in traits (8.2). Avoid the dynamic properties deprecated in 8.2.
- **Immutability and encapsulation:** no public mutable state, no setters on value objects, `with*()` methods return new instances.
- **`final` by default** for classes not designed for extension. No inheritance used only to share code (prefer composition).
- **Errors:** specific exception types, no swallowed exceptions, no `@` suppression, no `false` or `null` returned to mean "error" when an exception or result object fits better.
- **Boundaries:** domain code free of framework or infrastructure calls where the project separates layers (check deptrac rules if present). No circular dependencies.
- **Naming and readability:** intention-revealing names, small methods, no dead code or commented-out code, no magic numbers or strings.
- **LSP and contracts:** overrides keep parent contracts, and interface implementations don't throw "not supported".

## 2. WordPress rules

- **Hooks:** registered in a dedicated place (a bootstrapper or `register()`), not in constructors as a side effect. Correct priorities and argument counts. Filters always return a value. Callbacks that can be unhooked (no anonymous closures where others may need `remove_action`).
- **Lifecycle timing:** nothing runs too early (`init`, `plugins_loaded`, `rest_api_init`, `admin_init` used correctly). CPTs and taxonomies registered on `init`. No queries at file load.
- **Data APIs:** `WP_Query`, `get_posts`, meta, options and transients APIs before raw SQL. When raw SQL is needed: `$wpdb->prepare()`, `$wpdb->prefix` or proper table names, and no `SELECT *` on large tables.
- **Multisite awareness:** `switch_to_blog()` always paired with `restore_current_blog()` (including on exception paths). Site options versus options used correctly. Network-activated behaviour. Caches keyed per blog.
- **REST API:** `register_rest_route` with a real `permission_callback` (never `__return_true` on non-public data), `args` with `validate_callback` and `sanitize_callback`, `WP_Error` with proper status codes, `WP_REST_Response`.
- **Admin:** capability checks (`current_user_can`) on every screen and action, nonces on forms and AJAX, Settings API where appropriate, and assets enqueued only on the screens that need them (`admin_enqueue_scripts` with a hook check).
- **Assets:** `wp_enqueue_script` and `wp_enqueue_style` with dependencies and versions, `wp_localize_script` or `wp_add_inline_script` for data, no inline `<script>` echoed from PHP.
- **i18n:** user-facing strings wrapped in `__()`, `esc_html__()` and similar, with the correct text domain. No variables inside translation functions. `sprintf` with placeholders.
- **Escaping on output:** late escaping in views (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`). Check this here and in Security, but report it once.
- **ACF and plugins:** fields accessed through the project's abstractions when they exist. Guards for when a dependency plugin is inactive.
- **Coding standards:** follow the project's phpcs ruleset, but report only things a linter would not catch or that the project's linter is not configured for.

## 3. Test quality

The central question: **would this test fail if the production code were broken?** If you can picture a plausible bug in the code under test that the test would still pass, report it.

- **Duplicated logic (tautological tests):** the test recomputes the expected value with the same algorithm as the production code (e.g. it builds the expected SQL or array by calling the same helper, or copies the formula). Expected values should be literal, known-correct examples.
- **Over-mocking:** the class under test, or its key collaborators, mocked so heavily that the test only checks that mocks return what they were told to return. Mocks returning values that are then asserted unchanged.
- **Assertions:** tests with no assertions, `assertTrue(true)`, assertions only on types or counts when values matter, `assertNotNull` where a concrete value is known, and expectations swallowed by `try/catch`.
- **Coverage of the change:** new branches, edge cases and error paths in the diff that have no test. Fixed bugs without a regression test.
- **Wrong level:** a unit test that really needs WordPress or the DB and fakes everything, or an integration test that never touches the integration point.
- **Fragility:** dependence on order, time (`time()` or `date()` without a clock abstraction), random data without a seed, or leaked global state (WP options or hooks not cleaned up, `switch_to_blog` not restored).
- **Data providers:** cases that are all the same equivalence class, or providers that build expectations from production code.
- **Naming:** a test name that doesn't say what behaviour is expected. Arrange/Act/Assert should be readable.
- **Test-only changes to production code:** visibility widened or hooks added only for tests, without a reason.

For each suspect test, name the specific bug it would miss.

## 4. Security

- **Input:** every `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`, `$_SERVER`, `php://input` and REST param is sanitised and validated (`sanitize_text_field`, `absint`, `sanitize_key`, allow-lists for enums or columns). Watch `wp_unslash` before sanitising.
- **Output:** escaped late and for its context (HTML, attribute, URL, JS, SQL). No `echo` of raw data. Use `wp_json_encode` for JS.
- **SQL injection:** raw SQL with interpolated variables, and `ORDER BY` or column or table names from input (these need an allow-list, because `prepare()` doesn't cover identifiers). `LIKE` without `$wpdb->esc_like`.
- **AuthZ and AuthN:** capability checks on every action, REST route and AJAX handler. Ownership checks: can user A read or modify user B's object by changing an ID (IDOR)? `is_admin()` misused as an authorization check. Multisite: is the user allowed on *this* blog?
- **CSRF:** nonces created and verified (`check_admin_referer`, `check_ajax_referer`, `wp_verify_nonce`) for state-changing requests.
- **Files:** path traversal in file paths from input, uploads without type or size checks, `include` or `require` built from variables.
- **Dangerous functions:** `eval`, `unserialize` on untrusted data (use JSON), `extract`, `shell_exec` and similar, `preg_replace` with `/e`, dynamic callables from input.
- **Secrets and data exposure:** credentials or tokens in code or logs. PII in logs, error messages or REST responses. Verbose errors returned to clients. Debug code left in.
- **Redirects and SSRF:** `wp_redirect` with user input (use `wp_safe_redirect`), and remote requests to user-provided URLs (use `wp_safe_remote_*`).
- **Mass assignment:** arrays from the request passed straight to `wp_insert_post`, `update_user_meta`, meta updates or similar, without an allow-list of keys.

For each finding, describe a concrete attack: who the attacker is, what they send and what they get.

## 5. Performance

- **N+1 queries:** a query, `get_post_meta`, `get_field` or a remote call inside a loop over posts or users. Look for priming: `update_meta_cache`, `update_post_caches`, `'update_post_meta_cache' => true`, batch fetching.
- **Unbounded queries:** `posts_per_page => -1`, `numberposts => -1` or queries without `LIMIT` on tables that grow. `no_found_rows => true` missing when pagination isn't needed. `fields => 'ids'` when only IDs are used.
- **Expensive meta and tax queries:** `meta_query` on unindexed values, `LIKE '%…%'`, `orderby => meta_value` on large sets. Suggest a custom table or an index when the pattern repeats.
- **Caching:** results that are repeated and expensive with no object cache or transient. Cache keys missing a blog ID, user or locale. No invalidation on update. Transients used as permanent storage.
- **Work on every request:** heavy logic on `init`, `plugins_loaded`, `admin_init` or `wp_loaded` that is needed only on some screens or routes. Autoloaded options holding large data (`autoload = yes`).
- **Remote calls:** HTTP requests in the request path without timeouts or caching. Calls that could be deferred to cron or a queue.
- **Algorithmic:** nested loops over large collections, `in_array` in loops (use key lookup), and repeated `array_merge` in loops.
- **Memory:** loading whole collections or files into memory when streaming or chunking is possible. Full `WP_Post` objects where IDs would do.
- **Frontend and admin assets:** scripts or styles loaded globally instead of conditionally, and large inline data.
- **Multisite:** `switch_to_blog` in loops over all sites without batching.

Give a rough idea of scale: when does this start to hurt (e.g. "100 queries per page with 100 guests")?
