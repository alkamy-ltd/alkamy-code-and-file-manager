<?php
/**
 * WP-CLI commands for Alkamy Code and File Manager.
 *
 * Exposes token-cheap read commands (`schema`, `list`, `get`) and the
 * non-destructive `migrate legacy-cpt` adapter command.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

use Alkamy\CodeAndFileManager\Migration\Adapters\LegacyCptAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wp alkamy-code` CLI subcommands when WP-CLI is active.
 */
final class Cli {

	/**
	 * Register the `wp alkamy-code` command group.
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'alkamy-code schema', array( self::class, 'schema' ) );
		\WP_CLI::add_command( 'alkamy-code list', array( self::class, 'list_snippets' ) );
		\WP_CLI::add_command( 'alkamy-code get', array( self::class, 'get_snippet' ) );
		\WP_CLI::add_command( 'alkamy-code migrate', array( self::class, 'migrate' ) );
	}

	/**
	 * Show plugin schema and supported migration adapters.
	 *
	 * ## EXAMPLES
	 *
	 *     wp alkamy-code schema
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public static function schema( array $args, array $assoc_args ): void {
		$payload = array(
			'plugin'    => SLUG,
			'version'   => VERSION,
			'post_type'        => TYPE,
			'snippet_meta_key' => '_alkamy_code_snippet',
			'languages' => SnippetStore::LANGUAGES,
			'positions' => SnippetStore::POSITIONS,
			'scopes'    => SnippetStore::SCOPES,
			'js_modes'  => SnippetStore::JS_MODES,
			'adapters'  => array( LegacyCptAdapter::ADAPTER_SLUG ),
		);

		\WP_CLI::line( (string) wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * List managed snippets.
	 *
	 * ## OPTIONS
	 *
	 * [--language=<language>]
	 * : Filter by language (html, css, js, php).
	 *
	 * [--enabled=<enabled>]
	 * : Filter by enabled flag (true or false).
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to output.
	 *
	 * [--limit=<limit>]
	 * : Maximum rows to return.
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, yaml).
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public static function list_snippets( array $args, array $assoc_args ): void {
		$language = isset( $assoc_args['language'] ) ? sanitize_key( $assoc_args['language'] ) : '';
		$limit    = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 0;
		$format   = isset( $assoc_args['format'] ) ? sanitize_key( $assoc_args['format'] ) : 'table';
		$fields   = isset( $assoc_args['fields'] )
			? sanitize_text_field( $assoc_args['fields'] )
			: 'id,title,language,position,scope,pages,enabled,locked';

		$has_enabled = array_key_exists( 'enabled', $assoc_args );
		$enabled     = $has_enabled ? filter_var( $assoc_args['enabled'], FILTER_VALIDATE_BOOLEAN ) : false;

		$posts = get_posts(
			array(
				'post_type'      => TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'no_found_rows'  => true,
			)
		);

		$rows = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$item = RestController::format_script( $post );
			if ( '' !== $language && (string) $item['language'] !== $language ) {
				continue;
			}
			if ( $has_enabled && (bool) $item['enabled'] !== $enabled ) {
				continue;
			}
			$rows[] = array(
				'id'       => (int) $item['id'],
				'title'    => (string) $item['title'],
				'language' => (string) $item['language'],
				'position' => (string) $item['position'],
				'scope'    => (string) $item['scope'],
				'pages'    => (string) $item['pagesLabel'],
				'enabled'  => ! empty( $item['enabled'] ) ? 'yes' : 'no',
				'locked'   => ! empty( $item['locked'] ) ? 'yes' : 'no',
				'status'   => (string) $item['statusLabel'],
			);
			if ( $limit > 0 && count( $rows ) >= $limit ) {
				break;
			}
		}

		\WP_CLI\Utils\format_items( $format, $rows, explode( ',', $fields ) );
	}

	/**
	 * Read a single managed snippet by ID.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Snippet post ID.
	 *
	 * [--format=<format>]
	 * : Output format (json or yaml).
	 * ---
	 * default: json
	 * ---
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public static function get_snippet( array $args, array $assoc_args ): void {
		$id   = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			\WP_CLI::error( sprintf( 'Snippet #%d not found.', $id ) );
		}

		$data   = RestController::format_script( $post );
		$format = isset( $assoc_args['format'] ) ? sanitize_key( $assoc_args['format'] ) : 'json';

		if ( 'yaml' === $format ) {
			\WP_CLI\Utils\format_items( 'yaml', array( $data ), array_keys( $data ) );
			return;
		}

		\WP_CLI::line( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Non-destructively migrate snippets from a legacy CPT or option-group store.
	 *
	 * ## OPTIONS
	 *
	 * <adapter>
	 * : Legacy source adapter slug (`legacy-cpt`).
	 *
	 * [--source=<source>]
	 * : Legacy storage source (`cpt` or `option`).
	 * ---
	 * default: cpt
	 * ---
	 *
	 * [--post-type=<post_type>]
	 * : Legacy custom post type slug (required when --source=cpt).
	 *
	 * [--meta-key=<meta_key>]
	 * : Legacy post meta key storing the snippet record (required when --source=cpt).
	 *
	 * [--revisions-key=<revisions_key>]
	 * : Optional legacy post meta key storing snippet revisions.
	 *
	 * [--option-key=<option_key>]
	 * : Legacy WordPress option key (required when --source=option).
	 *
	 * [--option-group-key=<option_group_key>]
	 * : Nested array key inside the legacy option.
	 * ---
	 * default: scripts
	 * ---
	 *
	 * [--fs-roots-option=<fs_roots_option>]
	 * : Optional legacy option key holding File Editor roots to copy if target is empty.
	 *
	 * [--list]
	 * : List all source records read-only without importing.
	 *
	 * [--ids=<ids>]
	 * : Comma-separated source IDs (or option indexes) to include.
	 *
	 * [--exclude-ids=<ids>]
	 * : Comma-separated source IDs (or option indexes) to skip.
	 *
	 * [--include-disabled]
	 * : Include snippets that are disabled in the legacy source.
	 *
	 * [--preserve-enabled]
	 * : Keep enabled status from source when valid (default creates all imported snippets disabled).
	 *
	 * [--update-existing]
	 * : Update target snippets that were previously migrated from the same source key.
	 *
	 * [--dry-run]
	 * : Report planned actions without writing posts, post meta, or files.
	 *
	 * [--format=<format>]
	 * : Output format (table or json).
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp alkamy-code migrate legacy-cpt --post-type=my_snippets --meta-key=_my_snippet --list
	 *     wp alkamy-code migrate legacy-cpt --post-type=my_snippets --meta-key=_my_snippet --ids=101,102 --dry-run
	 *     wp alkamy-code migrate legacy-cpt --source=option --option-key=my_code_options --option-group-key=scripts --dry-run
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Associative args.
	 */
	public static function migrate( array $args, array $assoc_args ): void {
		$adapter = isset( $args[0] ) ? sanitize_key( $args[0] ) : '';
		if ( LegacyCptAdapter::ADAPTER_SLUG !== $adapter ) {
			\WP_CLI::error(
				sprintf(
					'Unsupported adapter "%s". Supported: %s.',
					$adapter,
					LegacyCptAdapter::ADAPTER_SLUG
				)
			);
		}

		$source = isset( $assoc_args['source'] ) ? sanitize_key( $assoc_args['source'] ) : 'cpt';
		if ( ! in_array( $source, LegacyCptAdapter::VALID_SOURCES, true ) ) {
			\WP_CLI::error( 'Invalid --source value. Choose "cpt" or "option".' );
		}

		$config = array(
			'source'           => $source,
			'post_type'        => (string) ( $assoc_args['post-type'] ?? '' ),
			'source_meta_key'  => (string) ( $assoc_args['meta-key'] ?? '' ),
			'revisions_key'    => (string) ( $assoc_args['revisions-key'] ?? '' ),
			'option_key'       => (string) ( $assoc_args['option-key'] ?? '' ),
			'option_group_key' => (string) ( $assoc_args['option-group-key'] ?? 'scripts' ),
			'fs_roots_option'  => (string) ( $assoc_args['fs-roots-option'] ?? '' ),
		);

		$format = isset( $assoc_args['format'] ) ? sanitize_key( $assoc_args['format'] ) : 'table';

		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'list', false ) ) {
			$records = LegacyCptAdapter::list_source_records( $config );
			if ( is_wp_error( $records ) ) {
				\WP_CLI::error( $records->get_error_message() );
			}
			$rows = array();
			foreach ( $records as $record ) {
				$rows[] = array(
					'source_id' => (int) $record['source_id'],
					'status'    => (string) $record['post_status'],
					'enabled'   => ! empty( $record['source_enabled'] ) ? 'yes' : 'no',
					'language'  => (string) ( $record['meta']['language'] ?? 'html' ),
					'position'  => (string) ( $record['meta']['position'] ?? 'footer' ),
					'pages'     => '' !== (string) ( $record['meta']['pages'] ?? '' ) ? (string) $record['meta']['pages'] : 'sitewide',
					'bytes'     => strlen( (string) ( $record['meta']['code'] ?? '' ) ),
					'title'     => (string) $record['title'],
				);
			}
			\WP_CLI\Utils\format_items(
				'json' === $format ? 'json' : 'table',
				$rows,
				array( 'source_id', 'status', 'enabled', 'language', 'position', 'pages', 'bytes', 'title' )
			);
			return;
		}

		$result = LegacyCptAdapter::run(
			array_merge(
				$config,
				array(
					'ids'              => LegacyCptAdapter::parse_id_list( (string) ( $assoc_args['ids'] ?? '' ) ),
					'exclude_ids'      => LegacyCptAdapter::parse_id_list( (string) ( $assoc_args['exclude-ids'] ?? '' ) ),
					'include_disabled' => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'include-disabled', false ),
					'preserve_enabled' => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'preserve-enabled', false ),
					'update_existing'  => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'update-existing', false ),
					'dry_run'          => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ),
				)
			)
		);

		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$rows = array();
		foreach ( $result['items'] as $item ) {
			$rows[] = array(
				'source_id'      => (int) $item['source_id'],
				'action'         => (string) $item['action'],
				'reason'         => (string) $item['reason'],
				'target_id'      => (int) $item['target_id'],
				'source_enabled' => ! empty( $item['source_enabled'] ) ? 'yes' : 'no',
				'target_enabled' => ! empty( $item['target_enabled'] ) ? 'yes' : 'no',
				'position'       => (string) $item['position'],
				'pages'          => '' !== (string) $item['pages'] ? (string) $item['pages'] : 'sitewide',
				'title'          => (string) $item['title'],
			);
		}

		\WP_CLI\Utils\format_items(
			'table',
			$rows,
			array( 'source_id', 'action', 'reason', 'target_id', 'source_enabled', 'target_enabled', 'position', 'pages', 'title' )
		);

		foreach ( $result['items'] as $item ) {
			foreach ( (array) ( $item['warnings'] ?? array() ) as $warning ) {
				\WP_CLI::warning( sprintf( '#%d %s', (int) $item['source_id'], (string) $warning ) );
			}
		}

		\WP_CLI::success(
			sprintf(
				'%s (%s): scanned=%d created=%d updated=%d skipped=%d failed=%d fs_roots=%s',
				$result['dry_run'] ? 'Dry run complete' : 'Migration complete',
				$result['source'],
				(int) $result['scanned'],
				(int) $result['created'],
				(int) $result['updated'],
				(int) $result['skipped'],
				(int) $result['failed'],
				(string) $result['fs_roots']
			)
		);
	}
}
