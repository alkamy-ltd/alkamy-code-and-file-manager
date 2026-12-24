<?php
/**
 * Snippet persistence, disk materialisation, revisions, circuit breaker,
 * safe mode, and portable JSON import/export.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

/**
 * Manages snippet records, materialised files, revisions, and PHP safety state.
 */
final class SnippetStore {

	public const LANGUAGES     = array( 'html', 'css', 'js', 'php' );
	public const POSITIONS     = array( 'header', 'body', 'footer', 'admin_head', 'admin_footer', 'shortcode' );
	public const SCOPES        = array( 'frontend', 'admin', 'everywhere', 'run_once' );
	public const JS_MODES      = array( 'inline', 'defer', 'module' );
	public const ERROR_OPTION  = 'alkamy_code_manager_errors';
	public const REVISIONS_KEY = '_alkamy_code_snippet_revisions';
	public const MAX_REVISIONS = 25;

	/**
	 * Currently executing PHP snippet ID during a request (used by the shutdown tripwire).
	 *
	 * @var int
	 */
	private static int $executing_snippet_id = 0;

	/**
	 * Whether the shutdown circuit-breaker listener is registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Absolute directory where snippets are materialised to disk.
	 */
	public static function snippets_dir(): string {
		$base = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ( defined( 'ABSPATH' ) ? ABSPATH . 'wp-content' : sys_get_temp_dir() );
		return rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'alkamy-code-snippets';
	}

	/**
	 * Ensure the materialised snippets directory exists with direct-access protection.
	 */
	public static function ensure_dir(): bool {
		$dir = self::snippets_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! wp_is_writable( $dir ) ) {
			return false;
		}

		$htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
		if ( ! is_file( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Creating local directory protection file.
			@file_put_contents( $htaccess, $rules );
		}

		$index = $dir . DIRECTORY_SEPARATOR . 'index.php';
		if ( ! is_file( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Creating local directory index guard.
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		return true;
	}

	/**
	 * Return true when Safe Mode is active (skips all PHP snippet execution).
	 */
	public static function is_safe_mode(): bool {
		if ( defined( 'ALKAMY_CODE_MANAGER_SAFE_MODE' ) && ALKAMY_CODE_MANAGER_SAFE_MODE ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Emergency recovery query flag; only honoured for administrators once auth is loaded.
		if ( isset( $_GET['alkamy_safe_mode'] ) && '1' === sanitize_key( wp_unslash( $_GET['alkamy_safe_mode'] ) ) ) {
			if ( function_exists( 'current_user_can' ) && did_action( 'init' ) ) {
				return current_user_can( 'manage_options' );
			}
			// Before pluggable/auth loads, require an existing WordPress logged-in cookie so anonymous visitors cannot bypass PHP snippets.
			foreach ( $_COOKIE as $cookie_name => $unused ) {
				if ( is_string( $cookie_name ) && str_starts_with( $cookie_name, 'wordpress_logged_in_' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Normalise a raw _alkamy_code_snippet meta array into a full, backwards-compatible record.
	 *
	 * Existing v2.0.0 records have only: enabled, position, pages, code.
	 * They normalise to language=html, scope=frontend, legacy priority, unlocked.
	 *
	 * @param mixed $raw Raw post meta value.
	 * @return array<string, mixed>
	 */
	public static function normalize_meta( $raw ): array {
		$row = is_array( $raw ) ? $raw : array();

		$language = (string) ( $row['language'] ?? 'html' );
		if ( ! in_array( $language, self::LANGUAGES, true ) ) {
			$language = 'html';
		}

		$position = (string) ( $row['position'] ?? 'footer' );
		if ( ! in_array( $position, self::POSITIONS, true ) ) {
			$position = 'footer';
		}

		$default_scope = 'php' === $language ? 'everywhere' : ( in_array( $position, array( 'admin_head', 'admin_footer' ), true ) ? 'admin' : 'frontend' );
		$scope         = (string) ( $row['scope'] ?? $default_scope );
		if ( ! in_array( $scope, self::SCOPES, true ) ) {
			$scope = $default_scope;
		}

		$default_priority = self::default_priority_for( $language, $position );
		$priority         = isset( $row['priority'] ) && is_numeric( $row['priority'] )
			? max( -1000, min( 99999, (int) $row['priority'] ) )
			: $default_priority;

		$js_mode = (string) ( $row['js_mode'] ?? 'inline' );
		if ( ! in_array( $js_mode, self::JS_MODES, true ) ) {
			$js_mode = 'inline';
		}

		$tags = array();
		if ( is_array( $row['tags'] ?? null ) ) {
			foreach ( $row['tags'] as $tag ) {
				$clean = trim( sanitize_text_field( (string) $tag ) );
				if ( '' !== $clean && ! in_array( $clean, $tags, true ) ) {
					$tags[] = $clean;
				}
			}
		}

		$conditions = ConditionEvaluator::empty_conditions();
		if ( is_array( $row['conditions'] ?? null ) ) {
			$sanitized = ConditionEvaluator::sanitize( $row['conditions'] );
			if ( ! is_wp_error( $sanitized ) ) {
				$conditions = $sanitized;
			}
		}

		return array(
			'enabled'     => in_array( $row['enabled'] ?? '', array( 'on', true, 1, '1' ), true ) ? 'on' : '',
			'language'    => $language,
			'position'    => $position,
			'scope'       => $scope,
			'priority'    => $priority,
			'js_mode'     => $js_mode,
			'pages'       => trim( (string) ( $row['pages'] ?? '' ) ),
			'code'        => is_string( $row['code'] ?? null ) ? $row['code'] : '',
			'description' => sanitize_text_field( (string) ( $row['description'] ?? '' ) ),
			'tags'        => $tags,
			'locked'      => ! empty( $row['locked'] ),
			'conditions'  => $conditions,
		);
	}

	/**
	 * Default hook priority that preserves legacy v2.0.0 storefront ordering.
	 *
	 * @param string $language Snippet language.
	 * @param string $position Snippet placement.
	 */
	public static function default_priority_for( string $language, string $position ): int {
		if ( 'php' === $language ) {
			return 10;
		}
		if ( 'header' === $position ) {
			return 99;
		}
		if ( 'footer' === $position ) {
			return 9999;
		}
		return 10;
	}

	/**
	 * Compute the relative materialised path for a snippet inside snippets_dir().
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $slug     Post slug.
	 * @param string $language Snippet language.
	 */
	public static function relative_file_path( int $post_id, string $slug, string $language ): string {
		$lang      = in_array( $language, self::LANGUAGES, true ) ? $language : 'html';
		$safe_slug = sanitize_file_name( '' !== $slug ? $slug : ( 'snippet-' . $post_id ) );
		if ( '' === $safe_slug ) {
			$safe_slug = 'snippet-' . $post_id;
		}
		return $lang . '/' . $post_id . '-' . $safe_slug . '.' . $lang;
	}

	/**
	 * Materialise a snippet post onto disk under wp-content/alkamy-code-snippets/<lang>/.
	 *
	 * @param int $post_id Snippet post ID.
	 * @return string|null Absolute path on success, or null if not writable / missing.
	 */
	public static function materialise( int $post_id ): ?string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return null;
		}

		if ( 'trash' === $post->post_status ) {
			self::remove_files( $post_id );
			return null;
		}

		if ( ! self::ensure_dir() ) {
			return null;
		}

		$meta = self::normalize_meta( get_post_meta( $post_id, '_alkamy_code_snippet', true ) );
		$lang = (string) $meta['language'];
		$rel  = self::relative_file_path( $post_id, (string) $post->post_name, $lang );
		$abs  = self::snippets_dir() . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $rel );
		$dir  = dirname( $abs );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		// Clean any previous file for this snippet ID (e.g. language or slug changed).
		self::remove_files( $post_id, $abs );

		$body = (string) $meta['code'];
		if ( 'php' === $lang ) {
			$stripped = PhpValidator::strip_opening_tag( $body );
			$header   = "<?php\n/* Alkamy Code and File Manager snippet #{$post_id} — managed file; edit inside Code Manager. */\nif ( ! defined( 'ABSPATH' ) ) { exit; }\n";
			$content  = $header . $stripped . "\n";
		} else {
			$content = $body;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing managed snippet to wp-content/alkamy-code-snippets.
		$written = @file_put_contents( $abs, $content );
		return false === $written ? null : $abs;
	}

	/**
	 * Remove materialised files belonging to a snippet ID.
	 *
	 * @param int    $post_id   Snippet post ID.
	 * @param string $keep_path Optional absolute path to keep.
	 */
	public static function remove_files( int $post_id, string $keep_path = '' ): void {
		$base = self::snippets_dir();
		if ( ! is_dir( $base ) ) {
			return;
		}
		foreach ( self::LANGUAGES as $lang ) {
			$pattern = $base . DIRECTORY_SEPARATOR . $lang . DIRECTORY_SEPARATOR . $post_id . '-*.' . $lang;
			$matches = glob( $pattern );
			if ( ! is_array( $matches ) ) {
				continue;
			}
			foreach ( $matches as $file ) {
				if ( '' !== $keep_path && $file === $keep_path ) {
					continue;
				}
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}

	/**
	 * Rebuild all materialised snippet files on disk.
	 *
	 * @return array{rebuilt:int,failed:int,dir:string,writable:bool}
	 */
	public static function rebuild_all_files(): array {
		$writable = self::ensure_dir();
		$posts    = get_posts(
			array(
				'post_type'   => TYPE,
				'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		$rebuilt = 0;
		$failed  = 0;
		foreach ( $posts as $post_id ) {
			if ( null !== self::materialise( (int) $post_id ) ) {
				++$rebuilt;
			} else {
				++$failed;
			}
		}

		return array(
			'rebuilt'  => $rebuilt,
			'failed'   => $failed,
			'dir'      => self::snippets_dir(),
			'writable' => $writable,
		);
	}

	/* =========================================================================
	 * Circuit breaker for PHP snippets
	 * ========================================================================= */

	/**
	 * Return all recorded circuit-breaker errors keyed by snippet ID.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_errors(): array {
		$raw = get_option( self::ERROR_OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Return the recorded circuit-breaker error for one snippet, or null.
	 *
	 * @param int $post_id Snippet post ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_error( int $post_id ): ?array {
		$errors = self::get_errors();
		$entry  = $errors[ $post_id ] ?? $errors[ (string) $post_id ] ?? null;
		return is_array( $entry ) ? $entry : null;
	}

	/**
	 * Record a fatal/runtime error for a PHP snippet and auto-disable it.
	 *
	 * @param int    $post_id Snippet post ID.
	 * @param string $message Error message.
	 * @param string $file    Source file path.
	 * @param int    $line    Line number.
	 */
	public static function trip_circuit_breaker( int $post_id, string $message, string $file = '', int $line = 0 ): void {
		$errors             = self::get_errors();
		$errors[ $post_id ] = array(
			'time'    => gmdate( 'c' ),
			'message' => sanitize_text_field( $message ),
			'file'    => basename( $file ),
			'line'    => max( 0, $line ),
		);
		update_option( self::ERROR_OPTION, $errors, false );

		// Auto-disable the offending snippet so subsequent requests recover immediately.
		$existing = get_post_meta( $post_id, '_alkamy_code_snippet', true );
		if ( is_array( $existing ) && ! empty( $existing['enabled'] ) ) {
			$existing['enabled'] = '';
			update_post_meta( $post_id, '_alkamy_code_snippet', wp_slash( $existing ) );
		}

		log_event( sprintf( 'Circuit breaker disabled PHP snippet #%d: %s (%s:%d)', $post_id, $message, basename( $file ), $line ) );
	}

	/**
	 * Clear a snippet's circuit-breaker error.
	 *
	 * @param int $post_id Snippet post ID.
	 */
	public static function clear_error( int $post_id ): void {
		$errors = self::get_errors();
		if ( isset( $errors[ $post_id ] ) || isset( $errors[ (string) $post_id ] ) ) {
			unset( $errors[ $post_id ], $errors[ (string) $post_id ] );
			update_option( self::ERROR_OPTION, $errors, false );
		}
	}

	/**
	 * Execute a single materialised PHP snippet file behind the circuit breaker.
	 *
	 * @param int  $post_id        Snippet post ID.
	 * @param bool $capture_output Whether to capture echoed output (used for run_once).
	 * @return array{ok:bool,output:string,error:string,line:int}
	 */
	public static function execute_php_snippet( int $post_id, bool $capture_output = false ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return array(
				'ok'     => false,
				'output' => '',
				'error'  => 'Snippet not found.',
				'line'   => 0,
			);
		}

		$meta = self::normalize_meta( get_post_meta( $post_id, '_alkamy_code_snippet', true ) );
		if ( 'php' !== $meta['language'] ) {
			return array(
				'ok'     => false,
				'output' => '',
				'error'  => 'Snippet is not a PHP snippet.',
				'line'   => 0,
			);
		}

		$validation = PhpValidator::validate( (string) $meta['code'], false );
		if ( ! $validation['valid'] ) {
			self::trip_circuit_breaker( $post_id, $validation['message'], '', $validation['line'] );
			return array(
				'ok'     => false,
				'output' => '',
				'error'  => $validation['message'],
				'line'   => $validation['line'],
			);
		}

		$rel = self::relative_file_path( $post_id, (string) $post->post_name, 'php' );
		$abs = self::snippets_dir() . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $rel );
		if ( ! is_file( $abs ) ) {
			$abs = self::materialise( $post_id );
		}
		if ( ! is_string( $abs ) || ! is_file( $abs ) ) {
			return array(
				'ok'     => false,
				'output' => '',
				'error'  => 'Materialised PHP snippet file could not be created (check wp-content permissions).',
				'line'   => 0,
			);
		}

		self::register_shutdown_tripwire();
		self::$executing_snippet_id = $post_id;

		if ( $capture_output ) {
			ob_start();
		}

		try {
			// Isolated closure scope so local variables cannot leak into the snippet.
			( static function ( string $snippet_file ): void {
				include $snippet_file;
			} )( $abs );

			$output = $capture_output ? (string) ob_get_clean() : '';
			return array(
				'ok'     => true,
				'output' => $output,
				'error'  => '',
				'line'   => 0,
			);
		} catch ( \Throwable $error ) {
			if ( $capture_output && ob_get_level() > 0 ) {
				ob_end_clean();
			}
			$line = max( 1, $error->getLine() - 3 );
			self::trip_circuit_breaker( $post_id, $error->getMessage(), $error->getFile(), $line );
			return array(
				'ok'     => false,
				'output' => '',
				'error'  => $error->getMessage(),
				'line'   => $line,
			);
		} finally {
			self::$executing_snippet_id = 0;
		}
	}

	/**
	 * Register a PHP shutdown tripwire to catch non-Throwable fatal errors.
	 */
	private static function register_shutdown_tripwire(): void {
		if ( self::$shutdown_registered ) {
			return;
		}
		self::$shutdown_registered = true;

		register_shutdown_function(
			static function (): void {
				if ( self::$executing_snippet_id <= 0 ) {
					return;
				}
				$last = error_get_last();
				if ( ! is_array( $last ) ) {
					return;
				}
				$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
				if ( ! in_array( (int) $last['type'], $fatal_types, true ) ) {
					return;
				}
				self::trip_circuit_breaker(
					self::$executing_snippet_id,
					(string) ( $last['message'] ?? 'Fatal PHP error' ),
					(string) ( $last['file'] ?? '' ),
					max( 1, (int) ( $last['line'] ?? 0 ) - 3 )
				);
			}
		);
	}

	/* =========================================================================
	 * Revision history
	 * ========================================================================= */

	/**
	 * Record a structured revision snapshot for a snippet.
	 *
	 * @param int                  $post_id Snippet post ID.
	 * @param string               $title   Snippet title.
	 * @param array<string, mixed> $meta    Normalised snippet meta.
	 * @param string               $note    Optional revision note.
	 */
	public static function record_revision( int $post_id, string $title, array $meta, string $note = '' ): void {
		$revisions = self::get_revisions( $post_id );

		// Avoid duplicate consecutive snapshots when nothing substantive changed.
		if ( ! empty( $revisions ) ) {
			$latest = $revisions[0];
			if (
				( $latest['title'] ?? '' ) === $title
				&& ( $latest['code'] ?? '' ) === ( $meta['code'] ?? '' )
				&& ( $latest['language'] ?? '' ) === ( $meta['language'] ?? '' )
				&& ( $latest['position'] ?? '' ) === ( $meta['position'] ?? '' )
				&& ( $latest['scope'] ?? '' ) === ( $meta['scope'] ?? '' )
				&& ( $latest['pages'] ?? '' ) === ( $meta['pages'] ?? '' )
				&& ( $latest['conditions'] ?? array() ) === ( $meta['conditions'] ?? array() )
			) {
				return;
			}
		}

		$user        = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$author_id   = $user && isset( $user->ID ) ? (int) $user->ID : 0;
		$author_name = $user && ! empty( $user->display_name ) ? (string) $user->display_name : 'System';

		$snapshot = array(
			'id'          => gmdate( 'YmdHis' ) . '-' . substr( md5( $title . '|' . (string) $meta['code'] . '|' . microtime( true ) ), 0, 8 ),
			'timestamp'   => gmdate( 'c' ),
			'author_id'   => $author_id,
			'author_name' => $author_name,
			'note'        => sanitize_text_field( $note ),
			'title'       => $title,
			'language'    => (string) ( $meta['language'] ?? 'html' ),
			'position'    => (string) ( $meta['position'] ?? 'footer' ),
			'scope'       => (string) ( $meta['scope'] ?? 'frontend' ),
			'priority'    => (int) ( $meta['priority'] ?? 10 ),
			'js_mode'     => (string) ( $meta['js_mode'] ?? 'inline' ),
			'pages'       => (string) ( $meta['pages'] ?? '' ),
			'description' => (string) ( $meta['description'] ?? '' ),
			'tags'        => is_array( $meta['tags'] ?? null ) ? $meta['tags'] : array(),
			'conditions'  => is_array( $meta['conditions'] ?? null ) ? $meta['conditions'] : ConditionEvaluator::empty_conditions(),
			'code'        => (string) ( $meta['code'] ?? '' ),
		);

		array_unshift( $revisions, $snapshot );
		if ( count( $revisions ) > self::MAX_REVISIONS ) {
			$revisions = array_slice( $revisions, 0, self::MAX_REVISIONS );
		}

		update_post_meta( $post_id, self::REVISIONS_KEY, wp_slash( $revisions ) );
	}

	/**
	 * Return all stored revisions for a snippet, newest first.
	 *
	 * @param int $post_id Snippet post ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_revisions( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::REVISIONS_KEY, true );
		return is_array( $raw ) ? array_values( $raw ) : array();
	}

	/* =========================================================================
	 * Portable JSON Export & Import
	 * ========================================================================= */

	/**
	 * Build a portable JSON export payload for a list of snippet posts.
	 *
	 * @param array<int, \WP_Post> $posts Posts to export.
	 * @return array<string, mixed>
	 */
	public static function build_export_payload( array $posts ): array {
		$exported = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
				continue;
			}
			$meta       = self::normalize_meta( get_post_meta( $post->ID, '_alkamy_code_snippet', true ) );
			$exported[] = array(
				'title'       => $post->post_title,
				'slug'        => $post->post_name,
				'description' => $meta['description'],
				'language'    => $meta['language'],
				'position'    => $meta['position'],
				'scope'       => $meta['scope'],
				'priority'    => $meta['priority'],
				'js_mode'     => $meta['js_mode'],
				'pages'       => $meta['pages'],
				'tags'        => $meta['tags'],
				'conditions'  => $meta['conditions'],
				'code'        => $meta['code'],
				'enabled'     => 'on' === $meta['enabled'],
			);
		}

		return array(
			'format'         => 'alkamy-code-and-file-manager',
			'schema_version' => 1,
			'plugin_version' => defined( __NAMESPACE__ . '\\VERSION' ) ? VERSION : '1.0.0',
			'exported_at'    => gmdate( 'c' ),
			'snippets'       => $exported,
		);
	}

	/**
	 * Normalise an imported JSON snippet record (supports Alkamy Code and File Manager
	 * and Code Snippets Pro/Free export formats). Always defaults enabled=false.
	 *
	 * @param array<string, mixed> $item Raw snippet object from JSON.
	 * @return array{title:string,meta:array<string,mixed>}|\WP_Error
	 */
	public static function normalize_import_item( array $item ) {
		$title = sanitize_text_field( (string) ( $item['title'] ?? $item['name'] ?? '' ) );
		if ( '' === trim( $title ) ) {
			$title = 'Imported Snippet';
		}

		// Map Code Snippets Pro/Free scope names cleanly if present.
		$raw_scope = (string) ( $item['scope'] ?? '' );
		$language  = (string) ( $item['language'] ?? '' );
		$position  = (string) ( $item['position'] ?? '' );
		$scope     = '';

		if ( '' === $language ) {
			switch ( $raw_scope ) {
				case 'global':
				case 'admin':
				case 'front-end':
				case 'single-use':
					$language = 'php';
					break;
				case 'site-css':
				case 'admin-css':
					$language = 'css';
					break;
				case 'site-head-js':
				case 'site-footer-js':
					$language = 'js';
					break;
				case 'content':
				case 'head-content':
				case 'footer-content':
				default:
					$language = 'html';
					break;
			}
		}

		if ( '' === $position ) {
			switch ( $raw_scope ) {
				case 'head-content':
				case 'site-head-js':
				case 'site-css':
					$position = 'header';
					break;
				case 'admin-css':
					$position = 'admin_head';
					break;
				case 'content':
					$position = 'shortcode';
					break;
				default:
					$position = 'footer';
					break;
			}
		}

		if ( in_array( $raw_scope, self::SCOPES, true ) ) {
			$scope = $raw_scope;
		} else {
			switch ( $raw_scope ) {
				case 'global':
					$scope = 'everywhere';
					break;
				case 'admin':
				case 'admin-css':
					$scope = 'admin';
					break;
				case 'single-use':
					$scope = 'run_once';
					break;
				default:
					$scope = 'php' === $language ? 'everywhere' : 'frontend';
					break;
			}
		}

		$tags = array();
		if ( is_array( $item['tags'] ?? null ) ) {
			foreach ( $item['tags'] as $tag ) {
				$clean = trim( sanitize_text_field( (string) $tag ) );
				if ( '' !== $clean ) {
					$tags[] = $clean;
				}
			}
		} elseif ( is_string( $item['tags'] ?? null ) && '' !== trim( $item['tags'] ) ) {
			foreach ( explode( ',', $item['tags'] ) as $tag ) {
				$clean = trim( sanitize_text_field( $tag ) );
				if ( '' !== $clean ) {
					$tags[] = $clean;
				}
			}
		}

		$conditions = ConditionEvaluator::sanitize( $item['conditions'] ?? array() );
		if ( is_wp_error( $conditions ) ) {
			$conditions = ConditionEvaluator::empty_conditions();
		}

		$pages = is_string( $item['pages'] ?? null ) ? trim( $item['pages'] ) : '';
		if ( '' !== $pages && null === Runner::parse_page_ids( $pages ) ) {
			$pages = '';
		}

		$code = is_string( $item['code'] ?? null ) ? $item['code'] : '';

		$meta = self::normalize_meta(
			array(
				// Always import disabled by default for safety.
				'enabled'     => '',
				'language'    => $language,
				'position'    => $position,
				'scope'       => $scope,
				'priority'    => isset( $item['priority'] ) && is_numeric( $item['priority'] ) ? (int) $item['priority'] : self::default_priority_for( $language, $position ),
				'js_mode'     => (string) ( $item['js_mode'] ?? 'inline' ),
				'pages'       => $pages,
				'description' => (string) ( $item['description'] ?? $item['desc'] ?? '' ),
				'tags'        => $tags,
				'locked'      => false,
				'conditions'  => $conditions,
				'code'        => $code,
			)
		);

		return array(
			'title' => $title,
			'meta'  => $meta,
		);
	}
}
