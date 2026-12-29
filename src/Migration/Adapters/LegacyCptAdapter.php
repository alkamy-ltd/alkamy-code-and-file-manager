<?php
/**
 * Generic, non-destructive, idempotent migration adapter for legacy CPT-based
 * or option-group code snippet managers.
 *
 * Callers supply the legacy post type, meta key, optional revisions meta key,
 * or option key/group key explicitly so this reusable plugin never hardcodes
 * site-specific prefixes. Never deletes or modifies source records.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager\Migration\Adapters;

use Alkamy\CodeAndFileManager\PhpValidator;
use Alkamy\CodeAndFileManager\Runner;
use Alkamy\CodeAndFileManager\SnippetStore;

use const Alkamy\CodeAndFileManager\TYPE;

defined( 'ABSPATH' ) || exit;

/**
 * Migrates snippets from legacy CPT or option-group storage into Alkamy Code and File Manager.
 */
final class LegacyCptAdapter {

	public const ADAPTER_SLUG      = 'legacy-cpt';
	public const MIGRATED_META_KEY = '_alkamy_migrated_from';
	public const TARGET_FS_OPTION  = 'alkamy_code_manager_fs_roots';
	public const VALID_SOURCES     = array( 'cpt', 'option' );

	/**
	 * Parse a comma-separated list of positive integer IDs.
	 *
	 * @param string $raw Raw CSV string.
	 * @return array<int, int>
	 */
	public static function parse_id_list( string $raw ): array {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return array();
		}

		$ids = array();
		foreach ( explode( ',', $raw ) as $part ) {
			$part = trim( $part );
			if ( '' === $part || ! ctype_digit( $part ) ) {
				continue;
			}
			$id = (int) $part;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Map a legacy CPT post and its meta array into a normalised target record.
	 *
	 * Pure method safe to unit-test without WordPress database APIs.
	 *
	 * @param array<string, mixed> $post       Legacy post fields (`ID`, `post_title`, `post_name`, `post_status`, `menu_order`).
	 * @param mixed                $raw_meta   Legacy snippet meta value.
	 * @param string               $source_tag Prefix used in `_alkamy_migrated_from` (typically the legacy post type).
	 * @return array<string, mixed>
	 */
	public static function map_post_record( array $post, $raw_meta, string $source_tag = 'legacy-cpt' ): array {
		$source_id   = (int) ( $post['ID'] ?? 0 );
		$post_status = (string) ( $post['post_status'] ?? 'publish' );
		$row         = is_array( $raw_meta ) ? $raw_meta : array();
		$tag         = '' !== trim( $source_tag ) ? trim( $source_tag ) : 'legacy-cpt';

		$title = trim( (string) ( $post['post_title'] ?? '' ) );
		if ( '' === $title ) {
			$title = trim( (string) ( $row['description'] ?? '' ) );
		}
		if ( '' === $title ) {
			$title = sprintf( 'Migrated Snippet %d', $source_id );
		}

		return self::normalize_legacy_record(
			array(
				'source'      => 'cpt',
				'source_id'   => $source_id,
				'source_key'  => $tag . ':' . $source_id,
				'post_status' => $post_status,
				'menu_order'  => (int) ( $post['menu_order'] ?? 0 ),
				'title'       => $title,
				'slug'        => (string) ( $post['post_name'] ?? '' ),
			),
			$row
		);
	}

	/**
	 * Map a legacy option-group row into a normalised target record.
	 *
	 * Pure method safe to unit-test without WordPress database APIs.
	 *
	 * @param array<string, mixed> $row        Raw option row.
	 * @param int                  $index      Zero-based row index.
	 * @param string               $source_tag Prefix used in `_alkamy_migrated_from` (typically the legacy option key).
	 * @return array<string, mixed>
	 */
	public static function map_option_row( array $row, int $index, string $source_tag = 'legacy-option' ): array {
		$tag   = '' !== trim( $source_tag ) ? trim( $source_tag ) : 'legacy-option';
		$title = trim( (string) ( $row['description'] ?? '' ) );
		if ( '' === $title ) {
			$title = sprintf( 'Legacy Script %d', $index + 1 );
		}

		return self::normalize_legacy_record(
			array(
				'source'      => 'option',
				'source_id'   => $index,
				'source_key'  => $tag . ':' . $index,
				'post_status' => 'publish',
				'menu_order'  => $index,
				'title'       => $title,
				'slug'        => '',
			),
			$row
		);
	}

	/**
	 * Decide whether a mapped record should be included for a given filter configuration.
	 *
	 * @param array<string, mixed> $record  Mapped record from `map_post_record()` / `map_option_row()`.
	 * @param array<string, mixed> $options Filter options (`ids`, `exclude_ids`, `include_disabled`).
	 * @return array{include:bool,reason:string}
	 */
	public static function should_include_record( array $record, array $options ): array {
		$source_id        = (int) ( $record['source_id'] ?? 0 );
		$ids              = is_array( $options['ids'] ?? null ) ? $options['ids'] : array();
		$exclude_ids      = is_array( $options['exclude_ids'] ?? null ) ? $options['exclude_ids'] : array();
		$include_disabled = ! empty( $options['include_disabled'] );

		if ( ! empty( $ids ) && ! in_array( $source_id, $ids, true ) ) {
			return array(
				'include' => false,
				'reason'  => 'not_selected',
			);
		}

		if ( ! empty( $exclude_ids ) && in_array( $source_id, $exclude_ids, true ) ) {
			return array(
				'include' => false,
				'reason'  => 'excluded',
			);
		}

		$code = (string) ( $record['meta']['code'] ?? '' );
		if ( '' === trim( $code ) ) {
			return array(
				'include' => false,
				'reason'  => 'empty_code',
			);
		}

		$post_status = (string) ( $record['post_status'] ?? 'publish' );
		if ( in_array( $post_status, array( 'auto-draft', 'trash' ), true ) ) {
			return array(
				'include' => false,
				'reason'  => 'ignored_status_' . $post_status,
			);
		}

		if ( ! $include_disabled && empty( $record['source_enabled'] ) ) {
			return array(
				'include' => false,
				'reason'  => 'disabled_in_source',
			);
		}

		return array(
			'include' => true,
			'reason'  => 'selected',
		);
	}

	/**
	 * Build the target meta array for import, applying safety guards for enabled state.
	 *
	 * @param array<string, mixed> $record           Mapped legacy record.
	 * @param bool                 $preserve_enabled Preserve enabled flag from source when safe.
	 * @return array{meta:array<string,mixed>,warnings:array<int,string>}
	 */
	public static function build_target_meta( array $record, bool $preserve_enabled = false ): array {
		$meta     = is_array( $record['meta'] ?? null ) ? $record['meta'] : SnippetStore::normalize_meta( array() );
		$warnings = is_array( $record['warnings'] ?? null ) ? array_values( $record['warnings'] ) : array();

		$should_enable = $preserve_enabled && ! empty( $record['source_enabled'] );

		if ( $should_enable && ! empty( $record['pages_invalid'] ) ) {
			$should_enable = false;
			$warnings[]    = 'Kept disabled because legacy pages restriction was malformed.';
		}

		if ( $should_enable && 'php' === (string) ( $meta['language'] ?? 'html' ) ) {
			$check = PhpValidator::validate( (string) ( $meta['code'] ?? '' ), false );
			if ( ! $check['valid'] ) {
				$should_enable = false;
				$warnings[]    = sprintf(
					'Kept disabled due to PHP syntax error on line %d: %s',
					(int) $check['line'],
					(string) $check['message']
				);
			}
		}

		$meta['enabled'] = $should_enable ? 'on' : '';

		return array(
			'meta'     => SnippetStore::normalize_meta( $meta ),
			'warnings' => $warnings,
		);
	}

	/**
	 * List legacy records from WordPress storage without modifying anything.
	 *
	 * @param array<string, mixed> $config {
	 *     Source configuration.
	 *
	 *     @type string $source           `cpt` (default) or `option`.
	 *     @type string $post_type        Legacy post type (required for `cpt`).
	 *     @type string $meta_key         Legacy snippet post meta key (required for `cpt`).
	 *     @type string $revisions_key    Optional legacy revisions post meta key.
	 *     @type string $option_key       Legacy option key (required for `option`).
	 *     @type string $option_group_key Optional nested array key inside the option (default `scripts`).
	 * }
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function list_source_records( array $config ) {
		$source = in_array( (string) ( $config['source'] ?? 'cpt' ), self::VALID_SOURCES, true )
			? (string) ( $config['source'] ?? 'cpt' )
			: 'cpt';

		$items = array();

		if ( 'option' === $source ) {
			$option_key = sanitize_key( (string) ( $config['option_key'] ?? '' ) );
			if ( '' === $option_key ) {
				return new \WP_Error( 'alkamy_cfm_missing_option_key', 'Provide --option-key when using --source=option.' );
			}
			$group_key = sanitize_key( (string) ( $config['option_group_key'] ?? 'scripts' ) );
			$option    = get_option( $option_key, array() );
			$rows      = array();
			if ( is_array( $option ) ) {
				$rows = ( '' !== $group_key && isset( $option[ $group_key ] ) && is_array( $option[ $group_key ] ) )
					? $option[ $group_key ]
					: ( '' === $group_key ? $option : array() );
			}
			foreach ( array_values( $rows ) as $index => $row ) {
				if ( is_array( $row ) ) {
					$items[] = self::map_option_row( $row, (int) $index, $option_key );
				}
			}
			return $items;
		}

		$post_type = sanitize_key( (string) ( $config['post_type'] ?? '' ) );
		$meta_key  = trim( (string) ( $config['source_meta_key'] ?? $config['meta_key'] ?? '' ) );
		$rev_key   = trim( (string) ( $config['revisions_key'] ?? '' ) );

		if ( '' === $post_type || '' === $meta_key ) {
			return new \WP_Error( 'alkamy_cfm_missing_cpt_config', 'Provide both --post-type and --meta-key when using --source=cpt.' );
		}

		$posts = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private', 'trash', 'auto-draft' ),
				'posts_per_page' => -1,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'no_found_rows'  => true,
			)
		);

		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$raw_meta = get_post_meta( $post->ID, $meta_key, true );
			$record   = self::map_post_record(
				array(
					'ID'          => $post->ID,
					'post_title'  => $post->post_title,
					'post_name'   => $post->post_name,
					'post_status' => $post->post_status,
					'menu_order'  => $post->menu_order,
				),
				$raw_meta,
				$post_type
			);

			if ( '' !== $rev_key ) {
				$raw_revs = get_post_meta( $post->ID, $rev_key, true );
				if ( is_array( $raw_revs ) && ! empty( $raw_revs ) ) {
					$record['revisions'] = array_values( $raw_revs );
				}
			}

			$items[] = $record;
		}

		return $items;
	}

	/**
	 * Run a non-destructive, idempotent migration from a legacy snippet store.
	 *
	 * @param array<string, mixed> $args Migration configuration and filter options.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run( array $args ) {
		$source_records = self::list_source_records( $args );
		if ( is_wp_error( $source_records ) ) {
			return $source_records;
		}

		$source           = in_array( (string) ( $args['source'] ?? 'cpt' ), self::VALID_SOURCES, true ) ? (string) $args['source'] : 'cpt';
		$ids              = is_array( $args['ids'] ?? null ) ? array_values( array_unique( array_map( 'intval', $args['ids'] ) ) ) : array();
		$exclude_ids      = is_array( $args['exclude_ids'] ?? null ) ? array_values( array_unique( array_map( 'intval', $args['exclude_ids'] ) ) ) : array();
		$include_disabled = ! empty( $args['include_disabled'] );
		$preserve_enabled = ! empty( $args['preserve_enabled'] );
		$update_existing  = ! empty( $args['update_existing'] );
		$fs_roots_option  = sanitize_key( (string) ( $args['fs_roots_option'] ?? '' ) );
		$dry_run          = ! empty( $args['dry_run'] );

		$existing_map = self::load_migrated_map();

		$filter_opts = array(
			'ids'              => $ids,
			'exclude_ids'      => $exclude_ids,
			'include_disabled' => $include_disabled,
		);

		$summary = array(
			'adapter'          => self::ADAPTER_SLUG,
			'source'           => $source,
			'dry_run'          => $dry_run,
			'preserve_enabled' => $preserve_enabled,
			'scanned'          => count( $source_records ),
			'created'          => 0,
			'updated'          => 0,
			'skipped'          => 0,
			'failed'           => 0,
			'fs_roots'         => 'not_requested',
			'items'            => array(),
		);

		foreach ( $source_records as $record ) {
			$decision   = self::should_include_record( $record, $filter_opts );
			$source_key = (string) $record['source_key'];
			$source_id  = (int) $record['source_id'];

			if ( ! $decision['include'] ) {
				++$summary['skipped'];
				$summary['items'][] = array(
					'source_id'      => $source_id,
					'source_key'     => $source_key,
					'title'          => (string) $record['title'],
					'position'       => (string) ( $record['meta']['position'] ?? '' ),
					'pages'          => (string) ( $record['meta']['pages'] ?? '' ),
					'source_enabled' => ! empty( $record['source_enabled'] ),
					'target_enabled' => false,
					'action'         => 'skip',
					'reason'         => $decision['reason'],
					'target_id'      => $existing_map[ $source_key ] ?? 0,
					'warnings'       => (array) ( $record['warnings'] ?? array() ),
				);
				continue;
			}

			$built       = self::build_target_meta( $record, $preserve_enabled );
			$target_meta = $built['meta'];
			$warnings    = $built['warnings'];
			$existing_id = $existing_map[ $source_key ] ?? 0;

			if ( $existing_id > 0 && ! $update_existing ) {
				++$summary['skipped'];
				$summary['items'][] = array(
					'source_id'      => $source_id,
					'source_key'     => $source_key,
					'title'          => (string) $record['title'],
					'position'       => (string) $target_meta['position'],
					'pages'          => (string) $target_meta['pages'],
					'source_enabled' => ! empty( $record['source_enabled'] ),
					'target_enabled' => 'on' === $target_meta['enabled'],
					'action'         => 'skip',
					'reason'         => 'already_migrated',
					'target_id'      => $existing_id,
					'warnings'       => $warnings,
				);
				continue;
			}

			if ( $dry_run ) {
				$action = $existing_id > 0 ? 'would_update' : 'would_create';
				if ( $existing_id > 0 ) {
					++$summary['updated'];
				} else {
					++$summary['created'];
				}
				$summary['items'][] = array(
					'source_id'      => $source_id,
					'source_key'     => $source_key,
					'title'          => (string) $record['title'],
					'position'       => (string) $target_meta['position'],
					'pages'          => (string) $target_meta['pages'],
					'source_enabled' => ! empty( $record['source_enabled'] ),
					'target_enabled' => 'on' === $target_meta['enabled'],
					'action'         => $action,
					'reason'         => 'selected',
					'target_id'      => $existing_id,
					'warnings'       => $warnings,
				);
				continue;
			}

			$target_status = in_array( (string) $record['post_status'], array( 'publish', 'draft', 'pending', 'future', 'private' ), true )
				? (string) $record['post_status']
				: 'publish';

			if ( $existing_id > 0 ) {
				$updated_id = wp_update_post(
					wp_slash(
						array(
							'ID'          => $existing_id,
							'post_title'  => (string) $record['title'],
							'post_status' => $target_status,
							'menu_order'  => (int) $record['menu_order'],
						)
					),
					true
				);
				if ( is_wp_error( $updated_id ) || ! $updated_id ) {
					++$summary['failed'];
					$summary['items'][] = array(
						'source_id'      => $source_id,
						'source_key'     => $source_key,
						'title'          => (string) $record['title'],
						'position'       => (string) $target_meta['position'],
						'pages'          => (string) $target_meta['pages'],
						'source_enabled' => ! empty( $record['source_enabled'] ),
						'target_enabled' => 'on' === $target_meta['enabled'],
						'action'         => 'error',
						'reason'         => is_wp_error( $updated_id ) ? $updated_id->get_error_message() : 'update_failed',
						'target_id'      => $existing_id,
						'warnings'       => $warnings,
					);
					continue;
				}
				$target_id = (int) $updated_id;
				$action    = 'updated';
				++$summary['updated'];
			} else {
				$insert_args = array(
					'post_type'   => TYPE,
					'post_status' => $target_status,
					'post_title'  => (string) $record['title'],
					'menu_order'  => (int) $record['menu_order'],
				);
				if ( '' !== (string) $record['slug'] ) {
					$insert_args['post_name'] = (string) $record['slug'];
				}
				$inserted_id = wp_insert_post( wp_slash( $insert_args ), true );
				if ( is_wp_error( $inserted_id ) || ! $inserted_id ) {
					++$summary['failed'];
					$summary['items'][] = array(
						'source_id'      => $source_id,
						'source_key'     => $source_key,
						'title'          => (string) $record['title'],
						'position'       => (string) $target_meta['position'],
						'pages'          => (string) $target_meta['pages'],
						'source_enabled' => ! empty( $record['source_enabled'] ),
						'target_enabled' => 'on' === $target_meta['enabled'],
						'action'         => 'error',
						'reason'         => is_wp_error( $inserted_id ) ? $inserted_id->get_error_message() : 'insert_failed',
						'target_id'      => 0,
						'warnings'       => $warnings,
					);
					continue;
				}
				$target_id = (int) $inserted_id;
				$action    = 'created';
				++$summary['created'];
				$existing_map[ $source_key ] = $target_id;
			}

			update_post_meta( $target_id, '_alkamy_code_snippet', wp_slash( $target_meta ) );
			update_post_meta( $target_id, self::MIGRATED_META_KEY, $source_key );

			if ( 'created' === $action && ! empty( $record['revisions'] ) && is_array( $record['revisions'] ) ) {
				update_post_meta( $target_id, SnippetStore::REVISIONS_KEY, wp_slash( $record['revisions'] ) );
			}

			SnippetStore::materialise( $target_id );
			SnippetStore::record_revision(
				$target_id,
				(string) $record['title'],
				$target_meta,
				sprintf( 'Migrated from %s', $source_key )
			);

			$summary['items'][] = array(
				'source_id'      => $source_id,
				'source_key'     => $source_key,
				'title'          => (string) $record['title'],
				'position'       => (string) $target_meta['position'],
				'pages'          => (string) $target_meta['pages'],
				'source_enabled' => ! empty( $record['source_enabled'] ),
				'target_enabled' => 'on' === $target_meta['enabled'],
				'action'         => $action,
				'reason'         => 'selected',
				'target_id'      => $target_id,
				'warnings'       => $warnings,
			);
		}

		if ( '' !== $fs_roots_option ) {
			$summary['fs_roots'] = self::migrate_fs_roots( $fs_roots_option, $dry_run );
		}

		return $summary;
	}

	/**
	 * Copy legacy File Editor roots only when the target option is not yet set.
	 *
	 * @param string $legacy_option Legacy option key containing File Editor roots.
	 * @param bool   $dry_run       Skip writing when true.
	 */
	private static function migrate_fs_roots( string $legacy_option, bool $dry_run ): string {
		$legacy = get_option( $legacy_option, null );
		if ( ! is_array( $legacy ) || empty( $legacy ) ) {
			return 'none_in_source';
		}

		$existing = get_option( self::TARGET_FS_OPTION, null );
		if ( is_array( $existing ) && ! empty( $existing ) ) {
			return 'skipped_target_not_empty';
		}

		if ( $dry_run ) {
			return 'would_copy';
		}

		update_option( self::TARGET_FS_OPTION, $legacy, false );
		return 'copied';
	}

	/**
	 * Load a map of `_alkamy_migrated_from` source keys => target post IDs in one pass.
	 *
	 * @return array<string, int>
	 */
	private static function load_migrated_map(): array {
		$posts = get_posts(
			array(
				'post_type'      => TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$map = array();
		foreach ( $posts as $post_id ) {
			$key = get_post_meta( (int) $post_id, self::MIGRATED_META_KEY, true );
			if ( is_string( $key ) && '' !== $key ) {
				$map[ $key ] = (int) $post_id;
			}
		}

		return $map;
	}

	/**
	 * Shared normalisation for legacy CPT and option records.
	 *
	 * @param array<string, mixed> $envelope Post/row envelope fields.
	 * @param array<string, mixed> $row      Legacy meta array.
	 * @return array<string, mixed>
	 */
	private static function normalize_legacy_record( array $envelope, array $row ): array {
		$warnings       = array();
		$source_enabled = in_array( $row['enabled'] ?? '', array( 'on', true, 1, '1' ), true );

		// Some legacy snippet stores persist `pages => null`; coerce cleanly to sitewide ''.
		$raw_pages     = $row['pages'] ?? '';
		$pages_invalid = false;
		$pages         = '';

		if ( null !== $raw_pages ) {
			if ( is_int( $raw_pages ) ) {
				$raw_pages = (string) $raw_pages;
			}
			if ( is_string( $raw_pages ) ) {
				$trimmed = trim( $raw_pages );
				if ( '' !== $trimmed ) {
					$parsed = Runner::parse_page_ids( $trimmed );
					if ( null === $parsed ) {
						$pages_invalid = true;
						$warnings[]    = sprintf( 'Invalid legacy pages restriction "%s" cleared.', $trimmed );
					} else {
						$pages = implode( ',', $parsed );
					}
				}
			} else {
				$pages_invalid = true;
				$warnings[]    = 'Non-string legacy pages restriction cleared.';
			}
		}

		$normalized = SnippetStore::normalize_meta(
			array(
				// Always keep normalised preview disabled until `build_target_meta()` decides.
				'enabled'     => '',
				'language'    => $row['language'] ?? 'html',
				'position'    => $row['position'] ?? 'footer',
				'scope'       => $row['scope'] ?? null,
				'priority'    => $row['priority'] ?? null,
				'js_mode'     => $row['js_mode'] ?? 'inline',
				'pages'       => $pages,
				'code'        => is_string( $row['code'] ?? null ) ? $row['code'] : '',
				'description' => $row['description'] ?? '',
				'tags'        => $row['tags'] ?? array(),
				'locked'      => ! empty( $row['locked'] ),
				'conditions'  => $row['conditions'] ?? array(),
			)
		);

		return array_merge(
			$envelope,
			array(
				'source_enabled' => $source_enabled,
				'pages_invalid'  => $pages_invalid,
				'warnings'       => $warnings,
				'meta'           => $normalized,
				'revisions'      => array(),
			)
		);
	}
}
