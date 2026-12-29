=== Alkamy Code and File Manager ===
Contributors: danielkam1
Tags: code snippets, php snippets, file editor, code editor, conditional logic
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multi-language code snippet manager, conditional targeting engine, PHP circuit breaker, and jailed File Editor built with WPDS and CodeMirror 6.

== Description ==

**Alkamy Code and File Manager** brings together a modern WordPress Design System (WPDS) code snippet manager and a jailed server File Editor in one clean, standalone plugin — with zero tracking, zero licence keys, and native one-click updates from GitHub Releases.

= Key Features =

* **Multi-language snippets:** Author HTML, CSS, JavaScript (`inline`, `DOMContentLoaded`, or ES `module`), and guarded PHP snippets (`everywhere`, `frontend`, `admin`, or manual `run_once`) without touching theme files.
* **PHP syntax guard and fatal-error circuit breaker:** Pre-save `TOKEN_PARSE` syntax validation, disk materialisation under `wp-content/alkamy-code-snippets/` (with `.htaccess` deny guard), automatic disable on uncaught error or fatal, and Safe Mode (`?alkamy_safe_mode=1` or `ALKAMY_CODE_MANAGER_SAFE_MODE`).
* **CodeMirror 6 editor:** Dedicated 2-column WPDS editor with syntax highlighting, search and replace, line numbers, code folding, light/dark toggle, word wrap, fullscreen mode, and `Cmd/Ctrl+S` save.
* **Visual conditional logic:** Target snippets by page IDs, URL path (contains, starts with, equals, or regex), post type, WooCommerce page (`shop`, `product`, `cart`, `checkout`, `account`, `order_received`), logged-in state, user role, device, and UTC schedule (`ALL` or `ANY` match).
* **Shortcodes, revisions, locking, and import/export:** Embed snippets via `[alkamy_code id="..." slug="..."]`, lock critical snippets against accidental edits, compare line diffs across stored revisions with one-click restore, and import/export portable JSON (also supports Code Snippets JSON exports, always imported disabled by default).
* **Jailed File Editor:** Browse and edit files inside admin-configured `realpath()`-jailed roots with recursive name and content search, list/grid views, split or full-width CodeMirror 6 editing, PHP syntax verification before writing `.php` files, explicit confirmation before overwriting `wp-config.php`, upload/download, `chmod`, and zip-slip-protected ZIP archive/extract.
* **WordPress Abilities API:** Registers read-only inspection abilities (`alkamy-code-and-file-manager/*`) for WordPress 6.9+ and MCP Adapter.

== Installation ==

1. Upload the `alkamy-code-and-file-manager` folder to `/wp-content/plugins/` or install the ZIP via **Plugins -> Add New Plugin -> Upload Plugin**.
2. Activate **Alkamy Code and File Manager**.
3. Open **Code & Files** in the WordPress admin sidebar to manage snippets, open the CodeMirror 6 editor, browse jailed roots in the File Editor, or inspect Safe Mode and JSON import/export under **Tools & Safety**.

== Frequently Asked Questions ==

= What happens if a PHP snippet throws an error? =

Every PHP snippet is checked with PHP's built-in `token_get_all(..., TOKEN_PARSE)` parser before saving. At runtime, enabled PHP snippets run behind a `try/catch (\Throwable)` and shutdown fatal-error circuit breaker that automatically disables the offending snippet, logs the exact error and line, and keeps the rest of the site online.

= How do I recover if I want to pause all PHP snippets? =

Append `?alkamy_safe_mode=1` to any admin URL while logged in as an administrator, or add `define( 'ALKAMY_CODE_MANAGER_SAFE_MODE', true );` to `wp-config.php`.

= Who can edit code snippets or access the File Editor? =

Both the snippet write endpoints and every File Editor endpoint require the authenticated user to hold both `manage_options` and `unfiltered_html` capabilities plus a valid WordPress REST nonce.

= How does the File Editor restrict disk access? =

Every File Editor request targets an admin-configured root ID and relative path, resolved through `realpath()` and verified to remain strictly inside that root directory. Traversal (`..`), null bytes, escaping symlinks, and zip-slip archive entries are rejected server-side. No shell execution endpoint is exposed.

= Does this plugin send data to external servers? =

All code editing, syntax validation, conditional evaluation, revision history, and file management run strictly on your own WordPress server. The built-in WordPress `Update URI` updater checks `api.github.com/repos/alkamy-ltd/alkamy-code-and-file-manager/releases/latest` (cached for 6 hours) solely to detect new GitHub Releases; no tracking or user data is sent.

== Screenshots ==

1. Snippets manager powered by WordPress DataViews with language badges, instant status toggles, snippet locking, and filters.
2. Dedicated 2-column CodeMirror 6 snippet editor with syntax highlighting, shortcode copy, tags, and visual conditional logic rules.
3. Jailed File Editor browsing `wp-content/alkamy-code-snippets` with split-pane CodeMirror 6 editing and PHP syntax validation.
4. Tools & Safety dashboard with snippet counts, Emergency Safe Mode recovery URL, materialised directory status, and portable JSON import/export.

== Changelog ==

= 1.2.0 - 2026-12-29 =
* Add generic, non-destructive, idempotent `LegacyCptAdapter` migrator (`src/Migration/Adapters/LegacyCptAdapter.php`) supporting custom CPT/meta and option-group sources with selective ID filtering, `--dry-run`, and disabled-by-default safety.
* Add deterministic WP-CLI commands (`wp alkamy-code schema|list|get|migrate legacy-cpt`).
* Add `.woodpecker.yml` for self-hosted CI.

= 1.1.1 - 2026-12-27 =
* Docked the plugin footer flush (0px vertical gap) directly above WordPress's #wpfooter across short and tall screens in both Alkamy Admin Shell and stock wp-admin.

= 1.1.0 =
* Add native WordPress `Update URI` GitHub Releases updater (`src/GitHubUpdater.php`) for one-click plugin updates and version details directly from `alkamy-ltd/alkamy-code-and-file-manager`.
* Update `Plugin URI` and distribution links to `https://github.com/alkamy-ltd/alkamy-code-and-file-manager`.

= 1.0.2 =
* Refine Snippets DataViews title column measure so all columns stay visible without horizontal clipping on standard laptop viewports.
* Add complete WordPress.org directory listing assets (icons, banners, screenshots), FAQ, and installation documentation.

= 1.0.1 =
* Fix WordPress Plugin Check (PCP) warnings: unslash/sanitize `alkamy_safe_mode` query parameter and keep `readme.txt` short description under 150 characters.

= 1.0.0 =
* Initial release of Alkamy Code and File Manager.
