<?php
/**
 * Plugin Name:       Alkamy Code and File Manager
 * Plugin URI:        https://github.com/alkamy-ltd/alkamy-code-and-file-manager
 * Update URI:        https://github.com/alkamy-ltd/alkamy-code-and-file-manager
 * Description:       Robust multi-language code snippet manager, conditional targeting engine, PHP circuit breaker, and jailed File Editor built with WPDS and CodeMirror 6.
 * Version:           1.2.0
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Author:            Alkamy
 * Author URI:        https://alkamy.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       alkamy-code-and-file-manager
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

defined( 'ABSPATH' ) || exit;

const TYPE    = 'alkamy_code_snippet';
const SLUG    = 'alkamy-code-and-file-manager';
const TITLE   = 'Alkamy Code and File Manager';
const VERSION = '1.2.0';

/**
 * Record Code and File Manager events safely.
 *
 * @param string $message Message.
 * @param string $level   Severity level.
 */
function log_event( string $message, string $level = 'error' ): void {
	try {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => SLUG ) );
			return;
		}
	} catch ( \Throwable $exception ) {
		// Fall back to standard error_log if WooCommerce logger is unavailable.
	}
	error_log( '[' . SLUG . '] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Audit fallback when WooCommerce logger is unavailable.
}

/**
 * Register the private snippet post type with administrator-only capabilities.
 */
function register_snippets(): void {
	register_post_type(
		TYPE,
		array(
			'labels'           => array(
				'name'          => __( 'Code Snippets', 'alkamy-code-and-file-manager' ),
				'singular_name' => __( 'Snippet', 'alkamy-code-and-file-manager' ),
				'add_new_item'  => __( 'Add Snippet', 'alkamy-code-and-file-manager' ),
				'edit_item'     => __( 'Edit Snippet', 'alkamy-code-and-file-manager' ),
			),
			'public'           => false,
			'show_ui'          => false,
			'show_in_menu'     => false,
			'can_export'       => false,
			'delete_with_user' => false,
			'rewrite'          => false,
			'supports'         => array( 'title' ),
			'map_meta_cap'     => false,
			'capabilities'     => array_fill_keys(
				array(
					'edit_post',
					'read_post',
					'delete_post',
					'edit_posts',
					'edit_others_posts',
					'publish_posts',
					'read_private_posts',
					'create_posts',
					'delete_posts',
					'delete_others_posts',
					'delete_private_posts',
					'delete_published_posts',
					'edit_private_posts',
					'edit_published_posts',
					'read',
				),
				'manage_options'
			),
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_snippets' );

/**
 * Ensure the materialised snippets directory exists on activation.
 */
function activate(): void {
	SnippetStore::ensure_dir();
	SnippetStore::rebuild_all_files();
	log_event( 'Alkamy Code and File Manager activated.', 'info' );
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );

add_action(
	'plugins_loaded',
	static function (): void {
		new Runner();
	},
	20
);

add_action(
	'before_delete_post',
	static function ( $post_id ): void {
		if ( TYPE === get_post_type( $post_id ) ) {
			SnippetStore::remove_files( (int) $post_id );
			SnippetStore::clear_error( (int) $post_id );
		}
	}
);

add_action(
	'trashed_post',
	static function ( $post_id ): void {
		if ( TYPE === get_post_type( $post_id ) ) {
			SnippetStore::remove_files( (int) $post_id );
		}
	}
);

require_once __DIR__ . '/src/PhpValidator.php';
require_once __DIR__ . '/src/ConditionEvaluator.php';
require_once __DIR__ . '/src/SnippetStore.php';
require_once __DIR__ . '/src/FileManager.php';
require_once __DIR__ . '/src/Runner.php';
require_once __DIR__ . '/src/RestController.php';
require_once __DIR__ . '/src/AdminScreen.php';
require_once __DIR__ . '/src/Abilities.php';
require_once __DIR__ . '/src/GitHubUpdater.php';
require_once __DIR__ . '/src/Migration/Adapters/LegacyCptAdapter.php';
require_once __DIR__ . '/src/Cli.php';

( new RestController() )->register_hooks();
( new AdminScreen( __DIR__, plugin_dir_url( __FILE__ ), VERSION ) )->register_hooks();
( new Abilities() )->register_hooks();
( new GitHubUpdater( __FILE__, VERSION ) )->register_hooks();
Cli::register();
