# WordPress.org submission notes — Alkamy Code and File Manager

Working notes for first-time submission at https://wordpress.org/plugins/developers/add/. Excluded from the release ZIP via `.distignore`. The upload form, its declaration checkboxes, and the ZIP upload are strictly for the account owner (`danielkam1`) to complete.

Rules checked on 25 December 2026: WordPress.org Detailed Plugin Guidelines, Plugin Assets documentation, and How Your `readme.txt` Works.

## Identity & Name Clearance

- **Display name:** `Alkamy Code and File Manager`
- **Proposed slug:** `alkamy-code-and-file-manager`
- **WordPress.org slug status:** **FREE** (checked 25 December 2026 via `plugin_name_check.py`)
- **Web search verdict:** Exact search for `"Alkamy Code and File Manager"` found zero competing software projects or plugins.
- **Name check verdict:** `SIMILAR` (generic descriptive terms `File Manager` and `Code Manager` appear in existing directory slugs; leading with the distinctive `Alkamy` brand avoids confusion).
- **Nearest existing plugins and how this differs:**
  - **File Manager (`wp-file-manager`) / File Manager (`file-manager`)**: Standalone file browsers without a multi-language snippet runner, conditional logic engine, or PHP fatal-error circuit breaker.
  - **WPIDE – File Manager & Code Editor (`wpide`)**: Separate custom UI framework without WordPress Design System (`@wordpress/admin-ui` / `@wordpress/dataviews`) screens, visual WooCommerce/URL conditional rules, or WordPress Abilities API read-only integration.
  - **Code Manager (`code-manager`)**: Legacy snippet tool without CodeMirror 6, jailed File Editor, or circuit-breaker recovery.

## Form Confirmations & Supporting Evidence

| Confirmation on the form | Evidence |
| --- | --- |
| "I have read the Frequently Asked Questions." | Owner to confirm and tick. |
| "I have read and make sure that this plugin complies with all of the Plugins Directory Guidelines." | GPL-2.0-or-later code and assets. Zero external HTTP requests, zero tracking/telemetry, zero remote code loading, zero trialware/locked features, zero upsell admin notices. Owner to confirm. |
| "I confirm that the plugin has been tested with the Plugin Check plugin, and all indicated issues resolved." | Verified via `danielk-am/wp-plugin-qa` (`Plugin QA` GitHub Actions workflow): Plugin Check (PCP) ran on the installed distributable archive on disposable WordPress + PHP 8.3 with **0 errors and 0 warnings**. |
| "I have chosen a plugin name that is not confusingly similar to existing plugins, projects, organizations, or trademarks." | Branded with `Alkamy` (`alkamy-code-and-file-manager` slug FREE on WordPress.org; zero exact web matches). Owner to confirm. |
| "I have permission to upload this plugin ... using a WordPress.org account that accurately represents the plugin owner." | `readme.txt` lists contributor `danielkam1`. Owner to confirm. |
| "I confirm that my plugin code does not include artificial limitations to the included functionality." | Every feature (multi-language snippets, conditional logic, revisions, import/export, jailed File Editor, Abilities API) works with no licence check or artificial cap. |

## Common Rejection Reasons Mapped to Code

| Rejection reason | Code evidence in `alkamy-code-and-file-manager` |
| --- | --- |
| Output that is not escaped | All admin PHP output uses `esc_html`, `esc_attr`, `esc_url`, and `wp_json_encode(..., JSON_HEX_TAG)`. Snippet frontend/admin output is explicitly restricted to administrator-authored code requiring `manage_options` + `unfiltered_html`. |
| Data that is not sanitised | Every REST payload passes through strict allowlist validation (`RestController::validate_fields()`, `ConditionEvaluator::sanitize()`, `PhpValidator::validate()`, `FileManager::sanitize_rel()` + `realpath()` jail). `$_GET['alkamy_safe_mode']` is unslashed and sanitised via `sanitize_key( wp_unslash( ... ) )`. |
| Form/API data processed without nonce or capability checks | All write/file REST routes enforce `current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' )` plus WordPress REST cookie/nonce authentication, per-post capability checks, optimistic concurrency hashes, and lock guards (HTTP 423). |
| Arbitrary remote code or `eval()` | Zero `eval()` calls, zero remote fetches, zero shell execution (`proc_open`/`exec`). PHP snippets are syntax-checked with `token_get_all(..., TOKEN_PARSE)` and materialised locally inside `wp-content/alkamy-code-snippets/` (protected by `.htaccess` deny + `index.php`) and run via isolated `include` behind a `try/catch` + shutdown circuit breaker. |
| Trialware or locked features | None. 100% of features are unlocked and GPL-2.0-or-later. |
| Unsafe direct file access | Every File Editor operation resolves through `FileManager::resolve()` (`realpath()` + canonical `within()` prefix verification), rejecting `..`, null bytes, escaping symlinks, and zip-slip entries, syntax-checking `.php` writes, and requiring explicit confirmation before modifying `wp-config.php`. |

## Additional Information (Draft for WordPress.org Reviewer Note)

Alkamy Code and File Manager is a standalone WordPress Design System (WPDS) code snippet manager and jailed File Editor for site administrators. Snippets are stored in a private custom post type (`alkamy_code_snippet`) with structured post meta (`_alkamy_code_snippet` and `_alkamy_code_snippet_revisions`) and materialised locally to `wp-content/alkamy-code-snippets/` (protected with `.htaccess` deny rules and `index.php`). Enabled PHP snippets execute from those local files behind a pre-save `TOKEN_PARSE` syntax validator, a `try/catch` + shutdown fatal-error circuit breaker, and Safe Mode (`?alkamy_safe_mode=1` or `ALKAMY_CODE_MANAGER_SAFE_MODE`).

Nearest existing plugins on WordPress.org include File Manager (`wp-file-manager` / `file-manager`), WPIDE (`wpide`), and Code Manager (`code-manager`). Alkamy Code and File Manager differentiates itself by combining a WordPress-native WPDS admin UI (`@wordpress/admin-ui` + `@wordpress/dataviews`), CodeMirror 6 editing, visual conditional targeting (including WooCommerce pages and UTC schedules), structured revision diff/restore, read-only WordPress 6.9+ Abilities API integration, and a `realpath()`-jailed File Editor with zero shell execution.

Reviewer technical facts: makes zero external HTTP requests and includes zero tracking or licence checks. Stores two non-autoloaded options (`alkamy_code_manager_errors`, `alkamy_code_manager_fs_roots`) and two post meta keys on its private CPT. Registers namespaced REST endpoints under `alkamy-code-and-file-manager/v1` gated by `manage_options` + `unfiltered_html`. Front-end JS/CSS in `build/` is compiled from TypeScript/SCSS sources in `assets/src/` using `@wordpress/scripts` (`npm install && npm run build`) and bundles `@wordpress/admin-ui`, `@wordpress/dataviews`, `@wordpress/theme`, `@wordpress/icons`, and CodeMirror 6 (MIT licensed).

Source code and standalone PHP unit tests (`php tests/run-tests.php`, 52 assertions) live at https://github.com/alkamy-ltd/alkamy-code-and-file-manager (flip to public before submitting). To test: activate the plugin, open **Code & Files -> New Snippet** to create an HTML, CSS, JS, or PHP snippet with conditional rules, and open **Code & Files -> File Editor** to browse and edit files inside the jailed `Code Snippets` or `wp-content` roots.

## Listing Assets Included (`.wordpress-org/`)

- `icon.svg`, `icon-256x256.png`, `icon-128x128.png` (rendered from `design/icon.html`)
- `banner-1544x500.png`, `banner-772x250.png` (rendered from `design/banner.html`)
- `screenshot-1.png` — Snippets DataViews manager
- `screenshot-2.png` — 2-column CodeMirror 6 Snippet Editor with Conditional Logic
- `screenshot-3.png` — Jailed File Editor with split CodeMirror 6 PHP view
- `screenshot-4.png` — Tools & Safety dashboard (Safe Mode, Circuit Breaker, JSON Import/Export)
