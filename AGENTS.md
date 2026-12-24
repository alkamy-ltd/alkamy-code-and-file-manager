# AGENTS.md — `alkamy-code-and-file-manager`

Working guide for developers and AI agents modifying **Alkamy Code and File Manager** (`alkamy-code-and-file-manager`).

## Critical Invariants (Do Not Break)

1. **Strict Capability, Nonce & Jail Enforcement:**
   - Only authorised administrators (`manage_options` + `unfiltered_html`) may create, edit, toggle, run, import, or delete snippets or access File Editor routes (`alkamy-code-and-file-manager/v1/*`). Never weaken capability checks, REST permission callbacks, lock guards, or optimistic concurrency checks.
   - Every File Editor operation MUST resolve through `FileManager::resolve()` (`realpath()` + `within()` prefix verification, rejecting `..`, null bytes, escaping symlinks, and zip-slip). Never expose an arbitrary shell `exec` endpoint.
2. **Safe Screen, Output & PHP Execution Guards:**
   - Always guard `get_current_screen()` against `null` in admin hooks and gate asset enqueues strictly to matching server-routed `$hook_suffix` screens (`snippets`, `editor`, `files`, `tools`).
   - Keep PHP snippet validation (`PhpValidator::validate()`), disk materialisation under `wp-content/alkamy-code-snippets/`, fatal-error circuit breaker (`SnippetStore::trip_circuit_breaker()`), and Safe Mode (`?alkamy_safe_mode=1` / `ALKAMY_CODE_MANAGER_SAFE_MODE`) intact.
3. **WPDS Bundled Assets (`build/`):**
   - `@wordpress/admin-ui`, root `@wordpress/dataviews`, `@wordpress/theme`, `@wordpress/icons`, and CodeMirror 6 are bundled via `webpack.config.js` into compiled `build/` assets. Keep `build/` committed and out of `.distignore`, and re-run `npm run typecheck && npm run build` whenever editing `assets/src/`.

## Development, Testing & Release Rules

- **Issue -> Branch -> PR first:** Track changes via GitHub Issues and PRs. Never push directly to `main`.
- **Version bumps:** Bump SemVer across `alkamy-code-and-file-manager.php` (`Version:` + `VERSION` constant), `readme.txt` (`Stable tag:` + changelog), `README.md`, and `package.json` on every release.
- **Quality gate:** Pass `php tests/run-tests.php`, `npm run typecheck && npm run build`, and `danielk-am/wp-plugin-qa` (`plugin-qa.yml`) before shipping.
