<?php
/**
 * Jailed disk File Editor backend adapted from core-ui (os-wp) filesystem module.
 *
 * Security invariants:
 * - Every operation requires manage_options + unfiltered_html (enforced by REST).
 * - Every path resolves through realpath() and must live inside an explicit
 *   admin-configured root (blocking .., null bytes, symlink escapes, and zip-slip).
 * - Writes to .php files are syntax-checked via PhpValidator before touching disk.
 * - Sensitive core files (wp-config.php) require explicit confirmation.
 * - No arbitrary shell exec (proc_open) is exposed.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

/**
 * Provides jailed filesystem browsing, search, editing, upload, download, and ZIP operations.
 */
final class FileManager {

	public const OPTION_ROOTS   = 'alkamy_code_manager_fs_roots';
	public const MAX_ENTRIES    = 2000;
	public const MAX_READ_BYTES = 2097152; // 2 MiB.

	/**
	 * Optional override roots for standalone unit tests.
	 *
	 * @var array<int, array{id:string,label:string,path:string}>|null
	 */
	private static ?array $test_roots = null;

	/**
	 * Override configured roots in unit tests (pass null to restore WP options).
	 *
	 * @param array<int, array{id:string,label:string,path:string}>|null $roots Test roots.
	 */
	public static function set_test_roots( ?array $roots ): void {
		self::$test_roots = $roots;
	}

	/**
	 * Return normalised configured roots, seeding sensible defaults on first access.
	 *
	 * @return array<int, array{id:string,label:string,path:string}>
	 */
	public static function get_roots(): array {
		if ( null !== self::$test_roots ) {
			return self::$test_roots;
		}

		$raw = get_option( self::OPTION_ROOTS, null );
		if ( null === $raw || ! is_array( $raw ) ) {
			$seed = self::seed_roots();
			update_option( self::OPTION_ROOTS, $seed, false );
			$raw = $seed;
		}

		return self::normalize_roots( $raw );
	}

	/**
	 * Replace configured roots.
	 *
	 * @param array<int, mixed> $raw Raw roots list.
	 * @return array<int, array{id:string,label:string,path:string}>
	 */
	public static function set_roots( array $raw ): array {
		$clean = self::normalize_roots( $raw );
		if ( null !== self::$test_roots ) {
			self::$test_roots = $clean;
			return $clean;
		}
		update_option( self::OPTION_ROOTS, $clean, false );
		return $clean;
	}

	/**
	 * Return roots enriched with live exists/writable flags.
	 *
	 * @return array<int, array{id:string,label:string,path:string,exists:bool,writable:bool}>
	 */
	public static function get_roots_with_status(): array {
		$out = array();
		foreach ( self::get_roots() as $root ) {
			$real  = realpath( $root['path'] );
			$out[] = array(
				'id'       => $root['id'],
				'label'    => $root['label'],
				'path'     => $root['path'],
				'exists'   => false !== $real && is_dir( $real ),
				'writable' => false !== $real && wp_is_writable( $real ),
			);
		}
		return $out;
	}

	/**
	 * Seed default roots: Code Snippets directory + wp-content.
	 *
	 * @return array<int, array{id:string,label:string,path:string}>
	 */
	private static function seed_roots(): array {
		SnippetStore::ensure_dir();
		$content_dir = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ( defined( 'ABSPATH' ) ? ABSPATH . 'wp-content' : sys_get_temp_dir() );
		return array(
			array(
				'id'    => 'snippets',
				'label' => 'Code Snippets',
				'path'  => SnippetStore::snippets_dir(),
			),
			array(
				'id'    => 'wp-content',
				'label' => 'wp-content',
				'path'  => rtrim( $content_dir, DIRECTORY_SEPARATOR ),
			),
		);
	}

	/**
	 * Normalise a roots array.
	 *
	 * @param array<int, mixed> $raw Raw root rows.
	 * @return array<int, array{id:string,label:string,path:string}>
	 */
	private static function normalize_roots( array $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			$path  = trim( (string) ( $row['path'] ?? '' ) );
			if ( '' === $path || str_contains( $path, "\0" ) ) {
				continue;
			}
			$id = sanitize_key( (string) ( $row['id'] ?? '' ) );
			if ( '' === $id ) {
				$id = sanitize_key( '' !== $label ? $label : basename( $path ) );
			}
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = ( '' !== $id ? $id . '-' : 'root-' ) . substr( md5( $path ), 0, 6 );
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'    => $id,
				'label' => '' !== $label ? $label : $id,
				'path'  => rtrim( $path, DIRECTORY_SEPARATOR ),
			);
		}
		return $out;
	}

	/**
	 * Look up one root by ID.
	 *
	 * @param string $id Root ID.
	 * @return array{id:string,label:string,path:string}|null
	 */
	private static function root_by_id( string $id ): ?array {
		foreach ( self::get_roots() as $root ) {
			if ( $root['id'] === $id ) {
				return $root;
			}
		}
		return null;
	}

	/**
	 * Sanitise a relative path argument (preserving valid filename characters).
	 *
	 * @param mixed $value Raw path.
	 */
	public static function sanitize_rel( $value ): string {
		$value = str_replace( "\0", '', (string) $value );
		$value = str_replace( '\\', '/', $value );
		return ltrim( $value, '/' );
	}

	/**
	 * Resolve (root ID, relative path) to an absolute path proven to live inside the root.
	 *
	 * @param string $root_id    Configured root ID.
	 * @param string $rel        Relative path inside root.
	 * @param bool   $must_exist Whether target must already exist on disk.
	 * @return string|\WP_Error
	 */
	public static function resolve( string $root_id, string $rel, bool $must_exist = true ) {
		$root = self::root_by_id( $root_id );
		if ( null === $root ) {
			return new \WP_Error( 'fs_unknown_root', 'Unknown filesystem root.', array( 'status' => 404 ) );
		}

		if ( str_contains( $rel, "\0" ) || str_contains( $root['path'], "\0" ) ) {
			return new \WP_Error( 'fs_bad_path', 'Illegal path.', array( 'status' => 400 ) );
		}

		$base = realpath( $root['path'] );
		if ( false === $base || ! is_dir( $base ) ) {
			return new \WP_Error( 'fs_root_missing', 'Configured root does not exist on disk.', array( 'status' => 500 ) );
		}
		$base = rtrim( $base, DIRECTORY_SEPARATOR );
		$rel  = ltrim( str_replace( '\\', '/', $rel ), '/' );

		$segments = array();
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				return new \WP_Error( 'fs_bad_path', 'Path traversal is not allowed.', array( 'status' => 400 ) );
			}
			$segments[] = $segment;
		}
		$rel    = implode( DIRECTORY_SEPARATOR, $segments );
		$target = '' === $rel ? $base : $base . DIRECTORY_SEPARATOR . $rel;

		$real = realpath( $target );
		if ( false === $real ) {
			if ( $must_exist ) {
				return new \WP_Error( 'fs_not_found', 'No such file or directory.', array( 'status' => 404 ) );
			}

			// Walk up to the deepest existing entry (including dangling symlinks)
			// and verify its canonical location stays inside the jail.
			$probe  = $target;
			$suffix = array();
			while ( ! file_exists( $probe ) && ! is_link( $probe ) ) {
				if ( $probe === $base ) {
					break;
				}
				array_unshift( $suffix, basename( $probe ) );
				$parent = dirname( $probe );
				if ( $parent === $probe ) {
					break;
				}
				$probe = $parent;
			}

			$real_ancestor = realpath( $probe );
			if ( false === $real_ancestor || ! self::within( $base, $real_ancestor ) ) {
				return new \WP_Error( 'fs_escape', 'Path escapes the configured root.', array( 'status' => 403 ) );
			}
			if ( ! is_dir( $real_ancestor ) ) {
				return new \WP_Error( 'fs_not_dir', 'Destination parent is not a directory.', array( 'status' => 400 ) );
			}
			return empty( $suffix )
				? $real_ancestor
				: $real_ancestor . DIRECTORY_SEPARATOR . implode( DIRECTORY_SEPARATOR, $suffix );
		}

		if ( ! self::within( $base, $real ) ) {
			return new \WP_Error( 'fs_escape', 'Path escapes the configured root.', array( 'status' => 403 ) );
		}
		return $real;
	}

	/**
	 * True when $path is $base itself or a descendant of it.
	 *
	 * @param string $base Canonical root directory.
	 * @param string $path Canonical candidate path.
	 */
	public static function within( string $base, string $path ): bool {
		$base = rtrim( $base, DIRECTORY_SEPARATOR );
		$path = rtrim( $path, DIRECTORY_SEPARATOR );
		return $path === $base || str_starts_with( $path, $base . DIRECTORY_SEPARATOR );
	}

	/**
	 * List one jailed directory.
	 *
	 * @param string $root Root ID.
	 * @param string $rel  Relative path.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_dir( string $root, string $rel = '' ) {
		$dir = self::resolve( $root, $rel, true );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! is_dir( $dir ) ) {
			return new \WP_Error( 'fs_not_dir', 'Not a directory.', array( 'status' => 400 ) );
		}

		$entries   = array();
		$truncated = false;
		$count     = 0;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked immediately below.
		$dh = @opendir( $dir );
		if ( false === $dh ) {
			return new \WP_Error( 'fs_unreadable', 'Directory is not readable.', array( 'status' => 403 ) );
		}

		while ( false !== ( $name = readdir( $dh ) ) ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$entry_abs = $dir . DIRECTORY_SEPARATOR . $name;
			if ( is_link( $entry_abs ) ) {
				$entry_real  = realpath( $entry_abs );
				$root_config = self::root_by_id( $root );
				$root_base   = $root_config ? realpath( $root_config['path'] ) : false;
				if ( false === $entry_real || false === $root_base || ! self::within( $root_base, $entry_real ) ) {
					continue;
				}
			}
			if ( ++$count > self::MAX_ENTRIES ) {
				$truncated = true;
				break;
			}
			$entries[] = self::entry_meta( $entry_abs, $name );
		}
		closedir( $dh );

		usort(
			$entries,
			static function ( array $a, array $b ): int {
				if ( $a['type'] !== $b['type'] ) {
					return 'dir' === $a['type'] ? -1 : 1;
				}
				return strcasecmp( (string) $a['name'], (string) $b['name'] );
			}
		);

		return array(
			'root'      => $root,
			'path'      => self::sanitize_rel( $rel ),
			'entries'   => $entries,
			'truncated' => $truncated,
		);
	}

	/**
	 * Bounded recursive search under a jailed directory (name and optional content).
	 *
	 * @param string $root        Root ID.
	 * @param string $rel         Relative start dir.
	 * @param string $query       Search string.
	 * @param bool   $content     Whether to scan text file contents.
	 * @param int    $max_results Max hits returned.
	 * @param int    $max_files   Max entries scanned.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function search( string $root, string $rel, string $query, bool $content = false, int $max_results = 200, int $max_files = 25000 ) {
		$start = self::resolve( $root, $rel, true );
		if ( is_wp_error( $start ) ) {
			return $start;
		}
		if ( ! is_dir( $start ) ) {
			return new \WP_Error( 'fs_not_dir', 'Search root is not a directory.', array( 'status' => 400 ) );
		}
		$query = trim( $query );
		if ( '' === $query ) {
			return new \WP_Error( 'fs_empty_query', 'Search query is required.', array( 'status' => 400 ) );
		}

		$needle  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query ) : strtolower( $query );
		$base    = rtrim( $start, DIRECTORY_SEPARATOR );
		$results = array();
		$scanned = 0;
		$capped  = false;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $info ) {
			if ( $scanned >= $max_files || count( $results ) >= $max_results ) {
				$capped = true;
				break;
			}
			++$scanned;
			$abs  = $info->getPathname();
			$real = realpath( $abs );
			if ( false === $real || ! self::within( $base, $real ) ) {
				continue;
			}

			$name     = $info->getFilename();
			$rel_path = str_replace( '\\', '/', ltrim( str_replace( $base, '', $abs ), DIRECTORY_SEPARATOR ) );
			$hay      = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );

			if ( str_contains( $hay, $needle ) ) {
				$results[] = array_merge(
					self::entry_meta( $abs, $name ),
					array(
						'path'  => $rel_path,
						'match' => 'name',
					)
				);
				continue;
			}

			if ( $content && $info->isFile() && $info->getSize() <= self::MAX_READ_BYTES ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading jailed local file.
				$raw = @file_get_contents( $abs );
				if ( false === $raw || self::looks_binary( $raw ) ) {
					continue;
				}
				$pos = function_exists( 'mb_stripos' ) ? mb_stripos( $raw, $query ) : stripos( $raw, $query );
				if ( false !== $pos ) {
					$snippet   = trim(
						function_exists( 'mb_substr' )
							? mb_substr( $raw, max( 0, $pos - 40 ), 120 )
							: substr( $raw, max( 0, $pos - 40 ), 120 )
					);
					$results[] = array_merge(
						self::entry_meta( $abs, $name ),
						array(
							'path'    => $rel_path,
							'match'   => 'content',
							'snippet' => $snippet,
						)
					);
				}
			}
		}

		return array(
			'root'    => $root,
			'path'    => self::sanitize_rel( $rel ),
			'results' => $results,
			'scanned' => $scanned,
			'capped'  => $capped,
		);
	}

	/**
	 * Read a jailed file as text (or report binary / too_large).
	 *
	 * @param string $root Root ID.
	 * @param string $rel  Relative file path.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function read_file( string $root, string $rel ) {
		$file = self::resolve( $root, $rel, true );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! is_file( $file ) ) {
			return new \WP_Error( 'fs_not_file', 'Not a file.', array( 'status' => 400 ) );
		}

		$size      = (int) filesize( $file );
		$name      = basename( $file );
		$ext       = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$mime      = self::detect_mime( $name );
		$sensitive = self::is_sensitive_file( $name );

		$resp = array(
			'root'      => $root,
			'path'      => self::sanitize_rel( $rel ),
			'name'      => $name,
			'size'      => $size,
			'mime'      => $mime,
			'ext'       => $ext,
			'mtime'     => (int) @filemtime( $file ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'writable'  => wp_is_writable( $file ),
			'sensitive' => $sensitive,
		);

		if ( $size > self::MAX_READ_BYTES ) {
			$resp['too_large'] = true;
			$resp['binary']    = false;
			$resp['content']   = '';
			return $resp;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading jailed local file.
		$raw = @file_get_contents( $file );
		if ( false === $raw ) {
			return new \WP_Error( 'fs_read_failed', 'Could not read file.', array( 'status' => 500 ) );
		}

		$resp['binary']    = self::looks_binary( $raw );
		$resp['too_large'] = false;
		$resp['content']   = $resp['binary'] ? '' : $raw;
		return $resp;
	}

	/**
	 * Write text content to a jailed file, validating PHP syntax for .php files.
	 *
	 * @param string $root              Root ID.
	 * @param string $rel               Relative file path.
	 * @param string $content           File content.
	 * @param bool   $confirm_sensitive Explicit confirmation for sensitive files (e.g. wp-config.php).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function write_file( string $root, string $rel, string $content, bool $confirm_sensitive = false ) {
		$abs = self::resolve( $root, $rel, false );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( is_dir( $abs ) ) {
			return new \WP_Error( 'fs_is_dir', 'Target is a directory.', array( 'status' => 400 ) );
		}
		if ( ! is_dir( dirname( $abs ) ) ) {
			return new \WP_Error( 'fs_no_parent', 'Parent directory does not exist.', array( 'status' => 400 ) );
		}

		$name = basename( $abs );
		if ( self::is_sensitive_file( $name ) && ! $confirm_sensitive ) {
			return new \WP_Error(
				'fs_sensitive_file',
				sprintf( 'Saving "%s" requires explicit confirmation because it can affect site availability.', $name ),
				array( 'status' => 409 )
			);
		}

		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( 'php' === $ext ) {
			$check = PhpValidator::validate( $content, true );
			if ( ! $check['valid'] ) {
				return new \WP_Error(
					'fs_php_syntax_error',
					sprintf( 'PHP syntax error on line %d: %s', $check['line'], $check['message'] ),
					array(
						'status' => 400,
						'line'   => $check['line'],
					)
				);
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing jailed local file.
		$bytes = @file_put_contents( $abs, $content );
		if ( false === $bytes ) {
			return new \WP_Error( 'fs_write_failed', 'Write failed (check file permissions).', array( 'status' => 500 ) );
		}

		return array(
			'ok'    => true,
			'root'  => $root,
			'path'  => self::sanitize_rel( $rel ),
			'bytes' => $bytes,
			'mtime' => (int) @filemtime( $abs ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		);
	}

	/**
	 * Create an empty file or directory inside a jailed root.
	 *
	 * @param string $root Root ID.
	 * @param string $rel  Relative path.
	 * @param string $type 'file' or 'dir'.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_entry( string $root, string $rel, string $type = 'file' ) {
		$abs = self::resolve( $root, $rel, false );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( file_exists( $abs ) || is_link( $abs ) ) {
			return new \WP_Error( 'fs_exists', 'A file or directory with that name already exists.', array( 'status' => 409 ) );
		}

		if ( 'dir' === $type ) {
			if ( ! wp_mkdir_p( $abs ) ) {
				return new \WP_Error( 'fs_mkdir_failed', 'Could not create directory.', array( 'status' => 500 ) );
			}
		} else {
			if ( ! is_dir( dirname( $abs ) ) ) {
				return new \WP_Error( 'fs_no_parent', 'Parent directory does not exist.', array( 'status' => 400 ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Creating jailed local file.
			if ( false === @file_put_contents( $abs, '' ) ) {
				return new \WP_Error( 'fs_create_failed', 'Could not create file.', array( 'status' => 500 ) );
			}
		}

		return array(
			'ok'   => true,
			'root' => $root,
			'path' => self::sanitize_rel( $rel ),
			'type' => $type,
		);
	}

	/**
	 * Rename or move a file/directory within the same jailed root.
	 *
	 * @param string $root Root ID.
	 * @param string $from Source relative path.
	 * @param string $to   Destination relative path.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function move_entry( string $root, string $from, string $to ) {
		$abs_from = self::resolve( $root, $from, true );
		if ( is_wp_error( $abs_from ) ) {
			return $abs_from;
		}
		$abs_to = self::resolve( $root, $to, false );
		if ( is_wp_error( $abs_to ) ) {
			return $abs_to;
		}
		if ( file_exists( $abs_to ) || is_link( $abs_to ) ) {
			return new \WP_Error( 'fs_exists', 'Destination already exists.', array( 'status' => 409 ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Jailed local rename.
		if ( ! @rename( $abs_from, $abs_to ) ) {
			return new \WP_Error( 'fs_move_failed', 'Rename/move failed (check permissions).', array( 'status' => 500 ) );
		}

		return array(
			'ok'   => true,
			'root' => $root,
			'path' => self::sanitize_rel( $to ),
		);
	}

	/**
	 * Copy a file or directory within the same jailed root.
	 *
	 * @param string $root Root ID.
	 * @param string $from Source relative path.
	 * @param string $to   Destination relative path.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function copy_entry( string $root, string $from, string $to ) {
		$abs_from = self::resolve( $root, $from, true );
		if ( is_wp_error( $abs_from ) ) {
			return $abs_from;
		}
		$abs_to = self::resolve( $root, $to, false );
		if ( is_wp_error( $abs_to ) ) {
			return $abs_to;
		}
		if ( file_exists( $abs_to ) || is_link( $abs_to ) ) {
			return new \WP_Error( 'fs_exists', 'Destination already exists.', array( 'status' => 409 ) );
		}
		$root_config = self::root_by_id( $root );
		$root_base   = $root_config ? realpath( $root_config['path'] ) : false;
		if ( false === $root_base ) {
			return new \WP_Error( 'fs_root_missing', 'Configured root does not exist on disk.', array( 'status' => 500 ) );
		}
		if ( is_dir( $abs_from ) && self::within( $abs_from, $abs_to ) ) {
			return new \WP_Error( 'fs_recursive_copy', 'A directory cannot be copied inside itself.', array( 'status' => 400 ) );
		}
		if ( ! self::copy_recursive( $abs_from, $abs_to, $root_base ) ) {
			if ( file_exists( $abs_to ) || is_link( $abs_to ) ) {
				self::delete_recursive( $abs_to );
			}
			return new \WP_Error( 'fs_copy_failed', 'Copy failed (check permissions).', array( 'status' => 500 ) );
		}

		return array(
			'ok'   => true,
			'root' => $root,
			'path' => self::sanitize_rel( $to ),
		);
	}

	/**
	 * Permanently delete a jailed file or directory (refuses to delete a root).
	 *
	 * @param string $root Root ID.
	 * @param string $rel  Relative path.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete_entry( string $root, string $rel ) {
		$clean = trim( self::sanitize_rel( $rel ) );
		if ( '' === $clean ) {
			return new \WP_Error( 'fs_refuse_root', 'Refusing to delete the root itself.', array( 'status' => 400 ) );
		}
		$abs = self::resolve( $root, $clean, true );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( self::is_sensitive_file( basename( $abs ) ) ) {
			return new \WP_Error( 'fs_refuse_sensitive', 'Refusing to delete protected core file via web editor.', array( 'status' => 403 ) );
		}
		if ( ! self::delete_recursive( $abs ) ) {
			return new \WP_Error( 'fs_delete_failed', 'Delete failed (check permissions).', array( 'status' => 500 ) );
		}

		return array(
			'ok'   => true,
			'root' => $root,
			'path' => $clean,
		);
	}

	/**
	 * Change octal permissions on a jailed path.
	 *
	 * @param string $root     Root ID.
	 * @param string $rel      Relative path.
	 * @param string $mode_str Octal mode string (e.g. '644' or '0755').
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function chmod_entry( string $root, string $rel, string $mode_str ) {
		$abs = self::resolve( $root, $rel, true );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		if ( ! preg_match( '/^[0-7]{3,4}$/', $mode_str ) ) {
			return new \WP_Error( 'fs_bad_mode', 'Mode must be octal, e.g. 644 or 0755.', array( 'status' => 400 ) );
		}
		$mode = intval( $mode_str, 8 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.PHP.NoSilencedErrors.Discouraged -- Jailed chmod.
		if ( ! @chmod( $abs, $mode ) ) {
			return new \WP_Error( 'fs_chmod_failed', 'chmod failed (check file ownership).', array( 'status' => 500 ) );
		}

		return array(
			'ok'   => true,
			'root' => $root,
			'path' => self::sanitize_rel( $rel ),
			'mode' => $mode_str,
		);
	}

	/**
	 * Archive one or more jailed paths into a ZIP file inside the same root.
	 *
	 * @param string             $root  Root ID.
	 * @param array<int, string> $paths Relative source paths.
	 * @param string             $dest  Relative destination ZIP path.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function archive_entries( string $root, array $paths, string $dest ) {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return new \WP_Error( 'fs_no_zip', 'PHP ZipArchive extension is required.', array( 'status' => 500 ) );
		}
		$abs_dest = self::resolve( $root, $dest, false );
		if ( is_wp_error( $abs_dest ) ) {
			return $abs_dest;
		}
		if ( file_exists( $abs_dest ) || is_link( $abs_dest ) ) {
			return new \WP_Error( 'fs_exists', 'Destination archive already exists.', array( 'status' => 409 ) );
		}
		$root_config = self::root_by_id( $root );
		$root_base   = $root_config ? realpath( $root_config['path'] ) : false;
		if ( false === $root_base ) {
			return new \WP_Error( 'fs_root_missing', 'Configured root does not exist on disk.', array( 'status' => 500 ) );
		}

		$sources = array();
		foreach ( $paths as $path ) {
			$abs = self::resolve( $root, self::sanitize_rel( (string) $path ), true );
			if ( ! is_wp_error( $abs ) ) {
				$sources[] = $abs;
			}
		}
		if ( empty( $sources ) ) {
			return new \WP_Error( 'fs_no_archive_sources', 'No valid archive sources were provided.', array( 'status' => 400 ) );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $abs_dest, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return new \WP_Error( 'fs_zip_open', 'Could not create archive.', array( 'status' => 500 ) );
		}

		$added            = 0;
		$skipped_symlinks = 0;
		$real_dest        = realpath( $abs_dest );
		$archive_ok       = true;

		try {
			foreach ( $sources as $abs ) {
				$base = basename( $abs );
				if ( is_dir( $abs ) ) {
					if ( ! $zip->addEmptyDir( $base ) ) {
						$archive_ok = false;
						break;
					}
					$it = new \RecursiveIteratorIterator(
						new \RecursiveDirectoryIterator( $abs, \FilesystemIterator::SKIP_DOTS ),
						\RecursiveIteratorIterator::SELF_FIRST
					);
					foreach ( $it as $f ) {
						if ( $f->isLink() ) {
							++$skipped_symlinks;
							continue;
						}
						$real = realpath( $f->getPathname() );
						if (
							false === $real
							|| ! self::within( $root_base, $real )
							|| $f->getPathname() === $abs_dest
							|| ( false !== $real_dest && $real === $real_dest )
						) {
							continue;
						}
						$local = $base . '/' . ltrim( substr( $f->getPathname(), strlen( $abs ) ), DIRECTORY_SEPARATOR );
						$local = str_replace( '\\', '/', $local );
						if ( $f->isDir() ) {
							$archive_ok = $zip->addEmptyDir( $local );
						} else {
							$archive_ok = $zip->addFile( $real, $local );
						}
						if ( ! $archive_ok ) {
							break 2;
						}
						++$added;
					}
				} else {
					$archive_ok = $zip->addFile( $abs, $base );
					if ( ! $archive_ok ) {
						break;
					}
					++$added;
				}
			}
		} catch ( \UnexpectedValueException $unused ) {
			$archive_ok = false;
		}

		$archive_ok = $zip->close() && $archive_ok;
		$real_dest  = realpath( $abs_dest );
		$archive_ok = $archive_ok && false !== $real_dest && self::within( $root_base, $real_dest );
		if ( ! $archive_ok ) {
			wp_delete_file( $abs_dest );
			return new \WP_Error( 'fs_archive_failed', 'Could not finish the archive.', array( 'status' => 500 ) );
		}

		return array(
			'ok'               => true,
			'root'             => $root,
			'path'             => self::sanitize_rel( $dest ),
			'entries'          => $added,
			'skipped_symlinks' => $skipped_symlinks,
		);
	}

	/**
	 * Extract a jailed ZIP archive with zip-slip protection.
	 *
	 * @param string $root     Root ID.
	 * @param string $rel      Relative ZIP path.
	 * @param string $dest_rel Optional relative destination directory.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function extract_archive( string $root, string $rel, string $dest_rel = '' ) {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return new \WP_Error( 'fs_no_zip', 'PHP ZipArchive extension is required.', array( 'status' => 500 ) );
		}
		$abs = self::resolve( $root, $rel, true );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}

		$clean_dest = trim( self::sanitize_rel( $dest_rel ) );
		if ( '' === $clean_dest ) {
			$parent     = dirname( self::sanitize_rel( $rel ) );
			$parent     = '.' === $parent ? '' : $parent;
			$folder     = (string) preg_replace( '/\.[^.]+$/', '', basename( $abs ) );
			$clean_dest = self::sanitize_rel( ( '' !== $parent ? $parent . '/' : '' ) . $folder );
		}

		$abs_dest = self::resolve( $root, $clean_dest, false );
		if ( is_wp_error( $abs_dest ) ) {
			return $abs_dest;
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $abs ) ) {
			return new \WP_Error( 'fs_zip_open', 'Could not open archive.', array( 'status' => 400 ) );
		}

		// Zip-slip defence before touching disk.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = str_replace( '\\', '/', (string) $zip->getNameIndex( $i ) );
			if ( str_contains( $entry, '..' ) || str_starts_with( $entry, '/' ) || preg_match( '/^[a-zA-Z]:/', $entry ) ) {
				$zip->close();
				return new \WP_Error( 'fs_zip_slip', 'Archive contains an unsafe path; extraction aborted.', array( 'status' => 400 ) );
			}
		}

		wp_mkdir_p( $abs_dest );
		$root_config = self::root_by_id( $root );
		$root_base   = $root_config ? realpath( $root_config['path'] ) : false;
		$real_dest   = realpath( $abs_dest );
		if ( false === $root_base || false === $real_dest || ! self::within( $root_base, $real_dest ) ) {
			$zip->close();
			return new \WP_Error( 'fs_escape', 'Extract destination escapes the root.', array( 'status' => 403 ) );
		}

		$ok = $zip->extractTo( $real_dest );
		$zip->close();
		if ( ! $ok ) {
			return new \WP_Error( 'fs_extract_failed', 'Extraction failed.', array( 'status' => 500 ) );
		}

		return array(
			'ok'   => true,
			'root' => $root,
			'path' => $clean_dest,
		);
	}

	/**
	 * Build metadata row for one directory entry.
	 *
	 * @param string $abs  Absolute path.
	 * @param string $name Basename.
	 * @return array<string, mixed>
	 */
	private static function entry_meta( string $abs, string $name ): array {
		$is_link = is_link( $abs );
		$is_dir  = is_dir( $abs );
		$ext     = $is_dir ? '' : strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		$meta = array(
			'name'     => $name,
			'type'     => $is_dir ? 'dir' : 'file',
			'is_link'  => $is_link,
			'ext'      => $ext,
			'size'     => $is_dir ? 0 : (int) @filesize( $abs ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'mtime'    => (int) @filemtime( $abs ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'perms'    => self::perms_string( $abs ),
			'readable' => is_readable( $abs ),
			'writable' => wp_is_writable( $abs ),
		);
		if ( ! $is_dir ) {
			$meta['mime'] = self::detect_mime( $name );
		}
		return $meta;
	}

	/**
	 * Format rwxr-xr-x permission string.
	 *
	 * @param string $abs Absolute path.
	 */
	private static function perms_string( string $abs ): string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$p = @fileperms( $abs );
		if ( false === $p ) {
			return '';
		}
		$info  = ( $p & 0x4000 ) ? 'd' : ( ( ( $p & 0xA000 ) === 0xA000 ) ? 'l' : '-' );
		$info .= ( $p & 0x0100 ) ? 'r' : '-';
		$info .= ( $p & 0x0080 ) ? 'w' : '-';
		$info .= ( $p & 0x0040 ) ? 'x' : '-';
		$info .= ( $p & 0x0020 ) ? 'r' : '-';
		$info .= ( $p & 0x0010 ) ? 'w' : '-';
		$info .= ( $p & 0x0008 ) ? 'x' : '-';
		$info .= ( $p & 0x0004 ) ? 'r' : '-';
		$info .= ( $p & 0x0002 ) ? 'w' : '-';
		$info .= ( $p & 0x0001 ) ? 'x' : '-';
		return $info;
	}

	/**
	 * Detect MIME type with fallback when running outside WordPress.
	 *
	 * @param string $name Filename.
	 */
	private static function detect_mime( string $name ): string {
		if ( function_exists( 'wp_check_filetype' ) ) {
			$ft = wp_check_filetype( $name );
			if ( ! empty( $ft['type'] ) ) {
				return (string) $ft['type'];
			}
		}
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$map = array(
			'png'  => 'image/png',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
			'json' => 'application/json',
			'css'  => 'text/css',
			'js'   => 'application/javascript',
			'php'  => 'text/x-php',
			'html' => 'text/html',
			'md'   => 'text/markdown',
			'txt'  => 'text/plain',
		);
		return $map[ $ext ] ?? '';
	}

	/**
	 * Check whether a filename is a sensitive WordPress core file.
	 *
	 * @param string $name Basename.
	 */
	public static function is_sensitive_file( string $name ): bool {
		return in_array( strtolower( $name ), array( 'wp-config.php', 'wp-config-sample.php' ), true );
	}

	/**
	 * Heuristic: a NUL byte in the first 8 KiB indicates binary content.
	 *
	 * @param string $raw File bytes.
	 */
	private static function looks_binary( string $raw ): bool {
		return str_contains( substr( $raw, 0, 8192 ), "\0" );
	}

	/**
	 * Recursive symlink-safe copy inside a root.
	 *
	 * @param string $src       Source absolute path.
	 * @param string $dst       Destination absolute path.
	 * @param string $root_base Canonical root directory.
	 */
	private static function copy_recursive( string $src, string $dst, string $root_base ): bool {
		if ( is_link( $src ) || is_link( $dst ) || file_exists( $dst ) ) {
			return false;
		}
		$real_src = realpath( $src );
		if ( false === $real_src || ! self::within( $root_base, $real_src ) ) {
			return false;
		}
		if ( is_dir( $real_src ) ) {
			if ( ! wp_mkdir_p( $dst ) ) {
				return false;
			}
			$real_dst = realpath( $dst );
			if ( false === $real_dst || ! self::within( $root_base, $real_dst ) ) {
				return false;
			}
			$dh = opendir( $real_src );
			if ( false === $dh ) {
				return false;
			}
			$ok = true;
			while ( false !== ( $f = readdir( $dh ) ) ) {
				if ( '.' === $f || '..' === $f ) {
					continue;
				}
				$ok = self::copy_recursive( $real_src . DIRECTORY_SEPARATOR . $f, $dst . DIRECTORY_SEPARATOR . $f, $root_base ) && $ok;
			}
			closedir( $dh );
			return $ok;
		}
		$real_parent = realpath( dirname( $dst ) );
		return is_file( $real_src )
			&& false !== $real_parent
			&& self::within( $root_base, $real_parent )
			&& copy( $real_src, $dst );
	}

	/**
	 * Recursive delete inside a root.
	 *
	 * @param string $path Absolute path.
	 */
	private static function delete_recursive( string $path ): bool {
		if ( is_link( $path ) || is_file( $path ) ) {
			wp_delete_file( $path );
			return ! file_exists( $path ) && ! is_link( $path );
		}
		if ( is_dir( $path ) ) {
			$dh = opendir( $path );
			if ( false === $dh ) {
				return false;
			}
			$ok = true;
			while ( false !== ( $f = readdir( $dh ) ) ) {
				if ( '.' === $f || '..' === $f ) {
					continue;
				}
				$ok = self::delete_recursive( $path . DIRECTORY_SEPARATOR . $f ) && $ok;
			}
			closedir( $dh );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- Jailed recursive delete.
			return @rmdir( $path ) && $ok;
		}
		return false;
	}
}
