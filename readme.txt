=== Alkamy Code and File Manager ===
Contributors: alkamy
Tags: code snippets, php snippets, file editor, code editor, conditional logic
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multi-language code snippet manager, conditional targeting engine, PHP circuit breaker, and jailed File Editor built with WPDS and CodeMirror 6.

== Description ==

**Alkamy Code and File Manager** brings together a modern WordPress Design System (WPDS) code snippet manager and a jailed server File Editor in one clean, standalone plugin.

= Key Features =

* **Multi-language snippets:** Author HTML, CSS, JavaScript (`inline`, `DOMContentLoaded`, or ES `module`), and guarded PHP snippets (`everywhere`, `frontend`, `admin`, or manual `run_once`).
* **PHP syntax guard & fatal-error circuit breaker:** Pre-save `TOKEN_PARSE` syntax validation, disk materialisation under `wp-content/alkamy-code-snippets/` (with `.htaccess` deny guard), automatic disable on uncaught error/fatal, and Safe Mode (`?alkamy_safe_mode=1` or `ALKAMY_CODE_MANAGER_SAFE_MODE`).
* **CodeMirror 6 editor:** Dedicated 2-column WPDS editor with syntax highlighting, search/replace, line numbers, code folding, light/dark toggle, word wrap, fullscreen mode, and `Cmd/Ctrl+S` save.
* **Visual conditional logic:** Target by page IDs, URL path (including regex), post type, WooCommerce page (`shop`, `product`, `cart`, `checkout`, `account`, `order_received`), logged-in state, user role, device, and UTC schedule (`ALL` / `ANY`).
* **Shortcodes, revisions & locking:** Embed snippets via `[alkamy_code id="..." slug="..."]`, lock critical snippets, inspect line diffs across revisions with one-click restore, and import/export portable JSON (including Code Snippets JSON format).
* **Jailed File Editor:** Browse and edit files inside admin-configured `realpath()`-jailed roots with recursive name and content search, list/grid views, split/full-width CodeMirror 6 editing, PHP syntax verification on `.php` saves, sensitive-file confirmation (`wp-config.php`), upload/download, chmod, and zip-slip-protected ZIP archive/extract.
* **WordPress Abilities API:** Registers read-only inspection abilities (`alkamy-code-and-file-manager/*`) for WordPress 6.9+ and MCP Adapter.

== Changelog ==

= 1.0.1 =
* Fix WordPress Plugin Check (PCP) warnings: unslash/sanitize `alkamy_safe_mode` query parameter and keep `readme.txt` short description under 150 characters.

= 1.0.0 =
* Initial release of Alkamy Code and File Manager.
