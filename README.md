# Alkamy Code and File Manager

Version 1.2.0 · WordPress Design System (WPDS) · CodeMirror 6 · Jailed File Editor · GitHub Releases Auto-Updates

Robust multi-language code snippet manager, conditional targeting engine, PHP circuit breaker, and jailed server File Editor for authorised WordPress administrators (`manage_options` + `unfiltered_html`).

## Architecture

- **Snippet Runner & Safety (`src/Runner.php`, `src/SnippetStore.php`, `src/PhpValidator.php`, `src/ConditionEvaluator.php`):**
  - Supports HTML, CSS, JavaScript (`inline`/`defer`/`module`), and guarded PHP snippets across `header`, `body`, `footer`, `admin_head`, `admin_footer`, `[alkamy_code]` shortcode, and PHP `everywhere`/`frontend`/`admin`/`run_once` scopes.
  - Protects PHP snippets with pre-save `TOKEN_PARSE` syntax validation, disk materialisation under `wp-content/alkamy-code-snippets/` (with `.htaccess` deny guard), `try/catch (\Throwable)` + shutdown fatal-error circuit breaker, and Safe Mode (`?alkamy_safe_mode=1` or `ALKAMY_CODE_MANAGER_SAFE_MODE`).
  - Visual conditional logic (page IDs, post type, URL path/regex, WooCommerce pages, user login/role, device, UTC schedule), snippet locking, tags, structured revision history with diff/restore, and JSON import/export (supports Code Snippets JSON format).
- **Jailed File Editor (`src/FileManager.php`, `assets/src/components/FileEditorScreen.tsx`):**
  - Strictly gated by `manage_options` + `unfiltered_html` + REST nonce.
  - Enforces `realpath()` + `within()` root jailing (blocking `..`, null bytes, symlink escapes, and zip-slip), PHP syntax verification before saving `.php` files, explicit confirmation before overwriting `wp-config.php`, recursive name & content search, and split/full-width CodeMirror 6 editing.
- **Server-Routed WPDS Admin UI (`src/AdminScreen.php`, `assets/src/`, `build/`):**
  - Four server-routed non-SPA screens under the top-level **Code & Files** menu (`Snippets`, 2-column `Snippet Editor`, `File Editor`, `Tools & Safety`) built with `@wordpress/admin-ui` `Page`, root `@wordpress/dataviews`, `@wordpress/theme` tokens, CodeMirror 6, and the canonical Alkamy brand footer.
- **REST API & WordPress Abilities (`src/RestController.php`, `src/Abilities.php`):**
  - Namespaced `alkamy-code-and-file-manager/v1` REST API and WordPress 6.9+ read-only Abilities API integration.
- **Native GitHub Releases Updater (`src/GitHubUpdater.php`):**
  - Uses WordPress's built-in `Update URI` (`update_plugins_github.com`) and `plugins_api` hooks to check `alkamy-ltd/alkamy-code-and-file-manager` GitHub Releases (6-hour site transient cache, verified built `.zip` assets only, cleared on upgrade and `Dashboard -> Updates -> Check again`).
- **WP-CLI & Non-Destructive Legacy Migrator (`src/Cli.php`, `src/Migration/Adapters/LegacyCptAdapter.php`):**
  - `wp alkamy-code schema|list|get` for deterministic JSON/table inspection.
  - `wp alkamy-code migrate legacy-cpt --post-type=<cpt> --meta-key=<key> --list|--dry-run|--ids=...|--exclude-ids=...|--include-disabled|--preserve-enabled|--update-existing` (or `--source=option --option-key=<opt>`) migrates legacy snippets idempotently without modifying source records (imports disabled by default).

## Installation & Updates

1. Download the latest built `alkamy-code-and-file-manager-<version>.zip` from [GitHub Releases](https://github.com/alkamy-ltd/alkamy-code-and-file-manager/releases).
2. In WordPress admin, go to **Plugins -> Add New Plugin -> Upload Plugin**, upload the ZIP, and activate.
3. Subsequent releases appear natively in **Plugins** and **Dashboard -> Updates** for one-click updates.

## Development, Testing & Build

```sh
npm install
npm run typecheck
npm run build
php tests/run-tests.php
```
