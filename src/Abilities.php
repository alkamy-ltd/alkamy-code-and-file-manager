<?php
/**
 * WordPress Abilities API (6.9+) read-only integration for Code Manager.
 *
 * Exposes safe read-only snippet inspection and safety status to MCP Adapter
 * without permitting remote PHP activation or arbitrary disk writes.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Code Manager abilities when WordPress Abilities API is present.
 */
final class Abilities {

	/**
	 * Hook into Abilities API init actions.
	 */
	public function register_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the Code Manager ability category.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			'alkamy-code-and-file-manager',
			array(
				'label'       => __( 'Code Manager', 'alkamy-code-and-file-manager' ),
				'description' => __( 'Inspect managed code snippets and safety status.', 'alkamy-code-and-file-manager' ),
			)
		);
	}

	/**
	 * Register read-only inspection abilities.
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$can_read = static function (): bool {
			return current_user_can( 'manage_options' );
		};

		wp_register_ability(
			'alkamy-code-and-file-manager/list-snippets',
			array(
				'label'               => __( 'List Code Snippets', 'alkamy-code-and-file-manager' ),
				'description'         => __( 'List all managed code snippets with language, status, scope, position, tags, and error state.', 'alkamy-code-and-file-manager' ),
				'category'            => 'alkamy-code-and-file-manager',
				'permission_callback' => $can_read,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'language' => array(
							'type' => 'string',
							'enum' => SnippetStore::LANGUAGES,
						),
						'enabled'  => array(
							'type' => 'boolean',
						),
					),
				),
				'output_schema'       => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'execute_callback'    => static function ( array $input = array() ): array {
					$posts = get_posts(
						array(
							'post_type'   => TYPE,
							'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
							'numberposts' => -1,
							'orderby'     => array(
								'menu_order' => 'ASC',
								'ID'         => 'ASC',
							),
						)
					);
					$out = array();
					foreach ( $posts as $post ) {
						if ( ! $post instanceof \WP_Post ) {
							continue;
						}
						$item = RestController::format_script( $post );
						if ( isset( $input['language'] ) && $item['language'] !== $input['language'] ) {
							continue;
						}
						if ( isset( $input['enabled'] ) && (bool) $item['enabled'] !== (bool) $input['enabled'] ) {
							continue;
						}
						$out[] = $item;
					}
					return $out;
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);

		wp_register_ability(
			'alkamy-code-and-file-manager/get-snippet',
			array(
				'label'               => __( 'Get Code Snippet', 'alkamy-code-and-file-manager' ),
				'description'         => __( 'Read a single managed code snippet by ID, including its source code and targeting rules.', 'alkamy-code-and-file-manager' ),
				'category'            => 'alkamy-code-and-file-manager',
				'permission_callback' => $can_read,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array( 'type' => 'integer' ),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function ( array $input ) {
					$id   = absint( $input['id'] ?? 0 );
					$post = get_post( $id );
					if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
						return new \WP_Error( 'alkamy_cfm_not_found', 'Snippet not found.', array( 'status' => 404 ) );
					}
					return RestController::format_script( $post );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);

		wp_register_ability(
			'alkamy-code-and-file-manager/get-status',
			array(
				'label'               => __( 'Get Code Manager Status', 'alkamy-code-and-file-manager' ),
				'description'         => __( 'Inspect Safe Mode state, PHP circuit-breaker errors, and snippet counts.', 'alkamy-code-and-file-manager' ),
				'category'            => 'alkamy-code-and-file-manager',
				'permission_callback' => $can_read,
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function (): array {
					$controller = new RestController();
					$response   = $controller->get_status();
					return (array) $response->get_data();
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);
	}
}
