<?php
/**
 * Namespaced REST API for managing Code Manager snippets, revisions,
 * import/export, safety status, and the jailed File Editor.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

defined( 'ABSPATH' ) || exit;

/**
 * Compute an optimistic concurrency hash for a snippet record.
 *
 * @param array<string, mixed> $row         Script meta row.
 * @param string               $title       Post title.
 * @param string               $post_status Post status.
 */
function script_version( array $row, string $title = '', string $post_status = '' ): string {
	$norm = SnippetStore::normalize_meta( $row );
	return wp_hash(
		wp_json_encode(
			array(
				'title'       => $title,
				'post_status' => $post_status,
				'enabled'     => (string) $norm['enabled'],
				'language'    => (string) $norm['language'],
				'position'    => (string) $norm['position'],
				'scope'       => (string) $norm['scope'],
				'priority'    => (int) $norm['priority'],
				'js_mode'     => (string) $norm['js_mode'],
				'pages'       => (string) $norm['pages'],
				'description' => (string) $norm['description'],
				'tags'        => $norm['tags'],
				'locked'      => (bool) $norm['locked'],
				'conditions'  => $norm['conditions'],
				'code'        => (string) $norm['code'],
			)
		)
	);
}

/**
 * REST controller for alkamy-code-and-file-manager/v1.
 */
final class RestController {
	public const REST_NAMESPACE = 'alkamy-code-and-file-manager/v1';

	/**
	 * Register REST hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register snippet CRUD, safety, import/export, and jailed File Editor routes.
	 */
	public function register_routes(): void {
		// ---- Snippets CRUD --------------------------------------------------
		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_scripts' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_script' ),
					'permission_callback' => array( $this, 'can_write' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_script' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_script' ),
					'permission_callback' => array( $this, 'can_write' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_script' ),
					'permission_callback' => array( $this, 'can_write' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/(?P<id>\d+)/duplicate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'duplicate_script' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/(?P<id>\d+)/run-once',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_once_script' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/(?P<id>\d+)/clear-error',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'clear_script_error' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/(?P<id>\d+)/revisions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_revisions' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/(?P<id>\d+)/revisions/(?P<rev>[a-zA-Z0-9_-]+)/restore',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore_revision' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/scripts/validate-php',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'validate_php' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		// ---- Status, Rebuild, Export & Import -------------------------------
		register_rest_route(
			self::REST_NAMESPACE,
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/rebuild-files',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rebuild_files' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export_scripts' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/import',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_scripts' ),
				'permission_callback' => array( $this, 'can_write' ),
			)
		);

		// ---- Jailed File Editor (all manage_options + unfiltered_html) ------
		$root_arg = array(
			'required'          => true,
			'sanitize_callback' => 'sanitize_key',
		);
		$rel_arg  = array(
			'default'           => '',
			'sanitize_callback' => array( FileManager::class, 'sanitize_rel' ),
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/roots',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'files_get_roots' ),
					'permission_callback' => array( $this, 'can_write' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'files_set_roots' ),
					'permission_callback' => array( $this, 'can_write' ),
					'args'                => array(
						'roots' => array(
							'required' => true,
							'type'     => 'array',
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/list',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'files_list' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => $rel_arg,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'files_search' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root'    => $root_arg,
					'path'    => $rel_arg,
					'q'       => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'content' => array( 'default' => false ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/read',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'files_read' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => array_merge( $rel_arg, array( 'required' => true ) ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/write',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_write' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root'              => $root_arg,
					'path'              => array_merge( $rel_arg, array( 'required' => true ) ),
					'content'           => array(
						'required' => true,
						'type'     => 'string',
					),
					'confirm_sensitive' => array(
						'default' => false,
						'type'    => 'boolean',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/create',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_create' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => array_merge( $rel_arg, array( 'required' => true ) ),
					'type' => array(
						'default' => 'file',
						'enum'    => array( 'file', 'dir' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/move',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_move' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'from' => array_merge( $rel_arg, array( 'required' => true ) ),
					'to'   => array_merge( $rel_arg, array( 'required' => true ) ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/copy',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_copy' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'from' => array_merge( $rel_arg, array( 'required' => true ) ),
					'to'   => array_merge( $rel_arg, array( 'required' => true ) ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/delete',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_delete' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => array_merge( $rel_arg, array( 'required' => true ) ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/chmod',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_chmod' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => array_merge( $rel_arg, array( 'required' => true ) ),
					'mode' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/upload',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_upload' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => $rel_arg,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/archive',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_archive' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root'  => $root_arg,
					'paths' => array(
						'required' => true,
						'type'     => 'array',
					),
					'dest'  => array_merge( $rel_arg, array( 'required' => true ) ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/extract',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'files_extract' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => array_merge( $rel_arg, array( 'required' => true ) ),
					'dest' => $rel_arg,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/files/download',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'files_download' ),
				'permission_callback' => array( $this, 'can_write' ),
				'args'                => array(
					'root' => $root_arg,
					'path' => array_merge( $rel_arg, array( 'required' => true ) ),
				),
			)
		);
	}

	/**
	 * Check read capability.
	 */
	public function can_read(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Check write capability (administrators with unfiltered_html).
	 */
	public function can_write(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	}

	/* =========================================================================
	 * Snippet Endpoints
	 * ========================================================================= */

	/**
	 * Return all managed script records.
	 */
	public function list_scripts(): \WP_REST_Response {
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

		$items = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$items[] = self::format_script( $post );
			}
		}

		return new \WP_REST_Response( $items, 200 );
	}

	/**
	 * Return a single snippet record.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_script( \WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return new \WP_Error( 'alkamy_cfm_not_found', __( 'Script not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		return new \WP_REST_Response( self::format_script( $post ), 200 );
	}

	/**
	 * Create a new snippet post and save its validated meta.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_script( \WP_REST_Request $request ) {
		$validated = $this->validate_fields(
			array(
				'title'       => $request->get_param( 'title' ) ?? '',
				'enabled'     => $request->get_param( 'enabled' ) ?? false,
				'language'    => $request->get_param( 'language' ) ?? 'html',
				'position'    => $request->get_param( 'position' ) ?? 'footer',
				'scope'       => $request->get_param( 'scope' ),
				'priority'    => $request->get_param( 'priority' ),
				'js_mode'     => $request->get_param( 'jsMode' ) ?? $request->get_param( 'js_mode' ) ?? 'inline',
				'pages'       => $request->get_param( 'pages' ) ?? '',
				'description' => $request->get_param( 'description' ) ?? '',
				'tags'        => $request->get_param( 'tags' ) ?? array(),
				'locked'      => $request->get_param( 'locked' ) ?? false,
				'conditions'  => $request->get_param( 'conditions' ) ?? array(),
				'code'        => $request->get_param( 'code' ) ?? '',
			)
		);
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => TYPE,
					'post_status' => 'publish',
					'post_title'  => $validated['title'],
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			log_event( 'Failed to create script record via REST.' );
			return new \WP_Error(
				'alkamy_cfm_create_failed',
				__( 'Could not create the script.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 500 )
			);
		}

		$row = $validated['row'];
		update_post_meta( (int) $post_id, '_alkamy_code_snippet', wp_slash( $row ) );
		if ( get_post_meta( (int) $post_id, '_alkamy_code_snippet', true ) !== $row ) {
			wp_delete_post( (int) $post_id, true );
			log_event( "Meta save failed when creating script ID {$post_id}." );
			return new \WP_Error(
				'alkamy_cfm_save_failed',
				__( 'Could not save script settings.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 500 )
			);
		}

		SnippetStore::materialise( (int) $post_id );
		SnippetStore::record_revision( (int) $post_id, $validated['title'], $row, 'Created' );

		$post = get_post( (int) $post_id );
		return new \WP_REST_Response( $post instanceof \WP_Post ? self::format_script( $post ) : array(), 201 );
	}

	/**
	 * Update an existing script with optimistic concurrency validation, lock guard,
	 * PHP syntax validation, materialisation, and revision capture.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_script( \WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return new \WP_Error(
				'alkamy_cfm_not_found',
				__( 'Script not found.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error(
				'alkamy_cfm_forbidden',
				__( 'You do not have permission to edit this script.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 403 )
			);
		}

		$raw_existing = get_post_meta( $id, '_alkamy_code_snippet', true );
		$raw_existing = is_array( $raw_existing ) ? $raw_existing : array();
		$existing     = SnippetStore::normalize_meta( $raw_existing );

		$expected_version = (string) ( $request->get_param( 'version' ) ?? '' );
		if ( '' !== $expected_version && script_version( $raw_existing, $post->post_title, $post->post_status ) !== $expected_version ) {
			return new \WP_Error(
				'alkamy_cfm_conflict',
				__( 'This script changed elsewhere. Reload before trying again.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 409 )
			);
		}

		// Lock guard: locked snippets only permit explicit unlock (locked: false).
		$requesting_unlock = $request->has_param( 'locked' ) && false === filter_var( $request->get_param( 'locked' ), FILTER_VALIDATE_BOOLEAN );
		if ( ! empty( $existing['locked'] ) && ! $requesting_unlock ) {
			return new \WP_Error(
				'alkamy_cfm_locked',
				__( 'This snippet is locked. Unlock it before editing or toggling.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 423 )
			);
		}

		$merged = array(
			'title'       => $request->has_param( 'title' ) ? $request->get_param( 'title' ) : $post->post_title,
			'enabled'     => $request->has_param( 'enabled' ) ? $request->get_param( 'enabled' ) : ( 'on' === $existing['enabled'] ),
			'language'    => $request->has_param( 'language' ) ? $request->get_param( 'language' ) : $existing['language'],
			'position'    => $request->has_param( 'position' ) ? $request->get_param( 'position' ) : $existing['position'],
			'scope'       => $request->has_param( 'scope' ) ? $request->get_param( 'scope' ) : $existing['scope'],
			'priority'    => $request->has_param( 'priority' ) ? $request->get_param( 'priority' ) : $existing['priority'],
			'js_mode'     => $request->has_param( 'jsMode' ) ? $request->get_param( 'jsMode' ) : ( $request->has_param( 'js_mode' ) ? $request->get_param( 'js_mode' ) : $existing['js_mode'] ),
			'pages'       => $request->has_param( 'pages' ) ? $request->get_param( 'pages' ) : $existing['pages'],
			'description' => $request->has_param( 'description' ) ? $request->get_param( 'description' ) : $existing['description'],
			'tags'        => $request->has_param( 'tags' ) ? $request->get_param( 'tags' ) : $existing['tags'],
			'locked'      => $request->has_param( 'locked' ) ? $request->get_param( 'locked' ) : $existing['locked'],
			'conditions'  => $request->has_param( 'conditions' ) ? $request->get_param( 'conditions' ) : $existing['conditions'],
			'code'        => $request->has_param( 'code' ) ? $request->get_param( 'code' ) : $existing['code'],
		);

		$validated = $this->validate_fields( $merged );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		// Prevent toggling non-published posts on via quick toggle unless edited cleanly.
		if ( 'publish' !== $post->post_status && ! $request->has_param( 'code' ) && ! $request->has_param( 'title' ) && ! $request->has_param( 'locked' ) ) {
			return new \WP_Error(
				'alkamy_cfm_unpublished',
				__( 'Only published scripts can be toggled from the list.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 403 )
			);
		}

		$should_publish = false;
		if ( 'publish' !== $post->post_status && 'on' === $validated['row']['enabled'] ) {
			$publish_param = $request->get_param( 'publish' );
			if ( true !== $publish_param && '1' !== (string) $publish_param ) {
				return new \WP_Error(
					'alkamy_cfm_unpublished_enable',
					__( 'Unpublished scripts cannot be enabled without publishing. Publish the script first.', 'alkamy-code-and-file-manager' ),
					array( 'status' => 400 )
				);
			}
			if ( ! current_user_can( 'publish_posts' ) ) {
				return new \WP_Error(
					'alkamy_cfm_forbidden',
					__( 'You do not have permission to publish this script.', 'alkamy-code-and-file-manager' ),
					array( 'status' => 403 )
				);
			}
			$should_publish = true;
		}

		$row = $validated['row'];
		if ( $row !== $raw_existing ) {
			update_post_meta( $id, '_alkamy_code_snippet', wp_slash( $row ) );
			if ( get_post_meta( $id, '_alkamy_code_snippet', true ) !== $row ) {
				log_event( "Settings update failed for script ID {$id}." );
				return new \WP_Error(
					'alkamy_cfm_save_failed',
					__( 'Could not save script settings. Reload and try again.', 'alkamy-code-and-file-manager' ),
					array( 'status' => 409 )
				);
			}
		}

		$post_updates = array();
		if ( $validated['title'] !== $post->post_title ) {
			$post_updates['post_title'] = $validated['title'];
		}
		if ( $should_publish ) {
			$post_updates['post_status'] = 'publish';
		}

		if ( ! empty( $post_updates ) ) {
			$post_updates['ID'] = $id;
			$updated            = wp_update_post( wp_slash( $post_updates ), true );
			if ( is_wp_error( $updated ) ) {
				log_event( "Post update failed for script ID {$id}." );
				return new \WP_Error(
					'alkamy_cfm_update_failed',
					__( 'Could not update the script.', 'alkamy-code-and-file-manager' ),
					array( 'status' => 500 )
				);
			}
		}

		// Clear circuit-breaker error whenever code is saved cleanly or re-enabled.
		if ( $request->has_param( 'code' ) || 'on' === $row['enabled'] ) {
			SnippetStore::clear_error( $id );
		}

		SnippetStore::materialise( $id );

		$note = sanitize_text_field( (string) ( $request->get_param( 'revisionNote' ) ?? '' ) );
		SnippetStore::record_revision( $id, $validated['title'], $row, $note );

		$fresh = get_post( $id );
		return new \WP_REST_Response( $fresh instanceof \WP_Post ? self::format_script( $fresh ) : array(), 200 );
	}

	/**
	 * Move a script to the trash (respects lock).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_script( \WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return new \WP_Error( 'alkamy_cfm_not_found', __( 'Script not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'delete_post', $id ) ) {
			return new \WP_Error( 'alkamy_cfm_forbidden', __( 'You do not have permission to delete this script.', 'alkamy-code-and-file-manager' ), array( 'status' => 403 ) );
		}

		$existing = SnippetStore::normalize_meta( get_post_meta( $id, '_alkamy_code_snippet', true ) );
		if ( ! empty( $existing['locked'] ) ) {
			return new \WP_Error( 'alkamy_cfm_locked', __( 'Unlock this snippet before moving it to Trash.', 'alkamy-code-and-file-manager' ), array( 'status' => 423 ) );
		}

		$trashed = wp_trash_post( $id );
		if ( ! $trashed ) {
			log_event( "Trash failed for script ID {$id}." );
			return new \WP_Error( 'alkamy_cfm_delete_failed', __( 'Could not move script to trash.', 'alkamy-code-and-file-manager' ), array( 'status' => 500 ) );
		}

		SnippetStore::remove_files( $id );
		SnippetStore::clear_error( $id );

		return new \WP_REST_Response(
			array(
				'id'      => (string) $id,
				'trashed' => true,
			),
			200
		);
	}

	/**
	 * Duplicate a snippet (disabled and unlocked by default).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate_script( \WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return new \WP_Error( 'alkamy_cfm_not_found', __( 'Script not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		$meta            = SnippetStore::normalize_meta( get_post_meta( $id, '_alkamy_code_snippet', true ) );
		$meta['enabled'] = '';
		$meta['locked']  = false;

		$title  = sprintf( '%s (Copy)', $post->post_title );
		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => TYPE,
					'post_status' => 'publish',
					'post_title'  => $title,
				)
			),
			true
		);

		if ( is_wp_error( $new_id ) || ! $new_id ) {
			return new \WP_Error( 'alkamy_cfm_duplicate_failed', __( 'Could not duplicate snippet.', 'alkamy-code-and-file-manager' ), array( 'status' => 500 ) );
		}

		update_post_meta( (int) $new_id, '_alkamy_code_snippet', wp_slash( $meta ) );
		SnippetStore::materialise( (int) $new_id );
		SnippetStore::record_revision( (int) $new_id, $title, $meta, sprintf( 'Duplicated from #%d', $id ) );

		$created = get_post( (int) $new_id );
		return new \WP_REST_Response( $created instanceof \WP_Post ? self::format_script( $created ) : array(), 201 );
	}

	/**
	 * Execute a run-once PHP snippet immediately and return captured output.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_once_script( \WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return new \WP_Error( 'alkamy_cfm_not_found', __( 'Script not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		$meta = SnippetStore::normalize_meta( get_post_meta( $id, '_alkamy_code_snippet', true ) );
		if ( 'php' !== $meta['language'] ) {
			return new \WP_Error( 'alkamy_cfm_not_php', __( 'Run once is only available for PHP snippets.', 'alkamy-code-and-file-manager' ), array( 'status' => 400 ) );
		}

		if ( SnippetStore::is_safe_mode() ) {
			return new \WP_Error( 'alkamy_cfm_safe_mode', __( 'Cannot execute PHP snippets while Safe Mode is active.', 'alkamy-code-and-file-manager' ), array( 'status' => 409 ) );
		}

		SnippetStore::clear_error( $id );
		SnippetStore::materialise( $id );
		$result = SnippetStore::execute_php_snippet( $id, true );

		return new \WP_REST_Response( $result, $result['ok'] ? 200 : 422 );
	}

	/**
	 * Clear a snippet's circuit-breaker error.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function clear_script_error( \WP_REST_Request $request ): \WP_REST_Response {
		$id = absint( $request->get_param( 'id' ) );
		SnippetStore::clear_error( $id );
		$post = get_post( $id );
		return new \WP_REST_Response(
			array(
				'ok'     => true,
				'script' => $post instanceof \WP_Post ? self::format_script( $post ) : null,
			),
			200
		);
	}

	/**
	 * List stored revisions for a snippet.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_revisions( \WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return new \WP_Error( 'alkamy_cfm_not_found', __( 'Script not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		return new \WP_REST_Response( SnippetStore::get_revisions( $id ), 200 );
	}

	/**
	 * Restore a previous snippet revision.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_revision( \WP_REST_Request $request ) {
		$id     = absint( $request->get_param( 'id' ) );
		$rev_id = (string) $request->get_param( 'rev' );
		$post   = get_post( $id );
		if ( ! $post instanceof \WP_Post || TYPE !== $post->post_type ) {
			return new \WP_Error( 'alkamy_cfm_not_found', __( 'Script not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		$existing = SnippetStore::normalize_meta( get_post_meta( $id, '_alkamy_code_snippet', true ) );
		if ( ! empty( $existing['locked'] ) ) {
			return new \WP_Error( 'alkamy_cfm_locked', __( 'Unlock this snippet before restoring a revision.', 'alkamy-code-and-file-manager' ), array( 'status' => 423 ) );
		}

		$target = null;
		foreach ( SnippetStore::get_revisions( $id ) as $rev ) {
			if ( ( $rev['id'] ?? '' ) === $rev_id ) {
				$target = $rev;
				break;
			}
		}

		if ( null === $target ) {
			return new \WP_Error( 'alkamy_cfm_rev_not_found', __( 'Revision not found.', 'alkamy-code-and-file-manager' ), array( 'status' => 404 ) );
		}

		$restored_meta = SnippetStore::normalize_meta(
			array(
				'enabled'     => $existing['enabled'],
				'language'    => $target['language'] ?? $existing['language'],
				'position'    => $target['position'] ?? $existing['position'],
				'scope'       => $target['scope'] ?? $existing['scope'],
				'priority'    => $target['priority'] ?? $existing['priority'],
				'js_mode'     => $target['js_mode'] ?? $existing['js_mode'],
				'pages'       => $target['pages'] ?? $existing['pages'],
				'description' => $target['description'] ?? $existing['description'],
				'tags'        => $target['tags'] ?? $existing['tags'],
				'locked'      => false,
				'conditions'  => $target['conditions'] ?? $existing['conditions'],
				'code'        => $target['code'] ?? '',
			)
		);

		if ( 'php' === $restored_meta['language'] ) {
			$check = PhpValidator::validate( (string) $restored_meta['code'], false );
			if ( ! $check['valid'] ) {
				$restored_meta['enabled'] = '';
			}
		}

		$restored_title = '' !== trim( (string) ( $target['title'] ?? '' ) ) ? (string) $target['title'] : $post->post_title;
		update_post_meta( $id, '_alkamy_code_snippet', wp_slash( $restored_meta ) );
		if ( $restored_title !== $post->post_title ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $id,
						'post_title' => $restored_title,
					)
				)
			);
		}

		SnippetStore::clear_error( $id );
		SnippetStore::materialise( $id );
		SnippetStore::record_revision( $id, $restored_title, $restored_meta, sprintf( 'Restored revision %s', $rev_id ) );

		$fresh = get_post( $id );
		return new \WP_REST_Response( $fresh instanceof \WP_Post ? self::format_script( $fresh ) : array(), 200 );
	}

	/**
	 * Live PHP syntax check endpoint for the CodeMirror editor.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function validate_php( \WP_REST_Request $request ): \WP_REST_Response {
		$code         = (string) ( $request->get_param( 'code' ) ?? '' );
		$is_full_file = (bool) $request->get_param( 'isFullFile' );
		return new \WP_REST_Response( PhpValidator::validate( $code, $is_full_file ), 200 );
	}

	/* =========================================================================
	 * Status, Rebuild, Export & Import Endpoints
	 * ========================================================================= */

	/**
	 * Return Safe Mode, circuit breaker, filesystem, and summary statistics.
	 */
	public function get_status(): \WP_REST_Response {
		$posts = get_posts(
			array(
				'post_type'   => TYPE,
				'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'numberposts' => -1,
			)
		);

		$by_lang = array(
			'html' => 0,
			'css'  => 0,
			'js'   => 0,
			'php'  => 0,
		);
		$active  = 0;
		$locked  = 0;
		$titles  = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$titles[ $post->ID ] = '' !== $post->post_title ? $post->post_title : '(Untitled)';
			$meta                = SnippetStore::normalize_meta( get_post_meta( $post->ID, '_alkamy_code_snippet', true ) );
			++$by_lang[ $meta['language'] ];
			if ( 'publish' === $post->post_status && 'on' === $meta['enabled'] ) {
				++$active;
			}
			if ( ! empty( $meta['locked'] ) ) {
				++$locked;
			}
		}

		$raw_errors = SnippetStore::get_errors();
		$errors     = array();
		foreach ( $raw_errors as $snippet_id => $err ) {
			if ( ! is_array( $err ) ) {
				continue;
			}
			$sid      = (int) $snippet_id;
			$errors[] = array(
				'id'      => (string) $sid,
				'title'   => $titles[ $sid ] ?? sprintf( 'Snippet #%d', $sid ),
				'time'    => (string) ( $err['time'] ?? '' ),
				'message' => (string) ( $err['message'] ?? '' ),
				'file'    => (string) ( $err['file'] ?? '' ),
				'line'    => (int) ( $err['line'] ?? 0 ),
			);
		}

		$dir = SnippetStore::snippets_dir();

		return new \WP_REST_Response(
			array(
				'version'             => VERSION,
				'safeMode'            => SnippetStore::is_safe_mode(),
				'safeModeConstant'    => defined( 'ALKAMY_CODE_MANAGER_SAFE_MODE' ) && ALKAMY_CODE_MANAGER_SAFE_MODE,
				'safeModeUrl'         => add_query_arg( 'alkamy_safe_mode', '1', admin_url( 'admin.php?page=' . AdminScreen::TOP_PAGE_SLUG ) ),
				'snippetsDir'         => $dir,
				'snippetsDirWritable' => SnippetStore::ensure_dir(),
				'totalSnippets'       => count( $posts ),
				'activeSnippets'      => $active,
				'lockedSnippets'      => $locked,
				'byLanguage'          => $by_lang,
				'errors'              => $errors,
				'woocommerceActive'   => class_exists( 'WooCommerce' ),
			),
			200
		);
	}

	/**
	 * Rebuild all materialised snippet files on disk.
	 */
	public function rebuild_files(): \WP_REST_Response {
		return new \WP_REST_Response( SnippetStore::rebuild_all_files(), 200 );
	}

	/**
	 * Export all or selected snippets as portable JSON.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function export_scripts( \WP_REST_Request $request ): \WP_REST_Response {
		$ids_param = (string) ( $request->get_param( 'ids' ) ?? '' );
		$args      = array(
			'post_type'   => TYPE,
			'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'numberposts' => -1,
			'orderby'     => array(
				'menu_order' => 'ASC',
				'ID'         => 'ASC',
			),
		);
		if ( '' !== trim( $ids_param ) ) {
			$ids = Runner::parse_page_ids( $ids_param );
			if ( is_array( $ids ) && ! empty( $ids ) ) {
				$args['post__in'] = $ids;
			}
		}

		$posts = get_posts( $args );
		return new \WP_REST_Response( SnippetStore::build_export_payload( $posts ), 200 );
	}

	/**
	 * Import snippets from portable JSON (disabled by default for safety).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_scripts( \WP_REST_Request $request ) {
		$snippets = $request->get_param( 'snippets' );
		if ( ! is_array( $snippets ) || empty( $snippets ) ) {
			return new \WP_Error( 'alkamy_cfm_invalid_import', __( 'JSON must contain a non-empty "snippets" array.', 'alkamy-code-and-file-manager' ), array( 'status' => 400 ) );
		}

		$skip_duplicates = (bool) ( $request->get_param( 'skipDuplicates' ) ?? true );
		$existing_titles = array();
		if ( $skip_duplicates ) {
			$existing_posts = get_posts(
				array(
					'post_type'   => TYPE,
					'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ),
					'numberposts' => -1,
				)
			);
			foreach ( $existing_posts as $ep ) {
				if ( $ep instanceof \WP_Post ) {
					$existing_titles[ strtolower( trim( $ep->post_title ) ) ] = true;
				}
			}
		}

		$imported = array();
		$skipped  = 0;

		foreach ( $snippets as $raw_item ) {
			if ( ! is_array( $raw_item ) ) {
				++$skipped;
				continue;
			}
			$normalized = SnippetStore::normalize_import_item( $raw_item );
			if ( is_wp_error( $normalized ) ) {
				++$skipped;
				continue;
			}

			$key = strtolower( trim( $normalized['title'] ) );
			if ( $skip_duplicates && isset( $existing_titles[ $key ] ) ) {
				++$skipped;
				continue;
			}

			$post_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'   => TYPE,
						'post_status' => 'publish',
						'post_title'  => $normalized['title'],
					)
				),
				true
			);
			if ( is_wp_error( $post_id ) || ! $post_id ) {
				++$skipped;
				continue;
			}

			update_post_meta( (int) $post_id, '_alkamy_code_snippet', wp_slash( $normalized['meta'] ) );
			SnippetStore::materialise( (int) $post_id );
			SnippetStore::record_revision( (int) $post_id, $normalized['title'], $normalized['meta'], 'Imported from JSON' );
			$existing_titles[ $key ] = true;

			$created = get_post( (int) $post_id );
			if ( $created instanceof \WP_Post ) {
				$imported[] = self::format_script( $created );
			}
		}

		return new \WP_REST_Response(
			array(
				'importedCount' => count( $imported ),
				'skippedCount'  => $skipped,
				'snippets'      => $imported,
			),
			200
		);
	}

	/* =========================================================================
	 * Jailed File Editor Endpoints
	 * ========================================================================= */

	/** Return configured jailed roots with live status. */
	public function files_get_roots(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'roots' => FileManager::get_roots_with_status(),
			),
			200
		);
	}

	/**
	 * Update configured jailed roots.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 */
	public function files_set_roots( \WP_REST_Request $request ): \WP_REST_Response {
		FileManager::set_roots( (array) $request->get_param( 'roots' ) );
		return $this->files_get_roots();
	}

	/**
	 * List directory entries inside a jailed root.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_list( \WP_REST_Request $request ) {
		$out = FileManager::list_dir( (string) $request->get_param( 'root' ), (string) $request->get_param( 'path' ) );
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Search files recursively inside a jailed directory.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_search( \WP_REST_Request $request ) {
		$content = filter_var( $request->get_param( 'content' ), FILTER_VALIDATE_BOOLEAN );
		$out     = FileManager::search(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'path' ),
			(string) $request->get_param( 'q' ),
			$content
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Read a jailed text file.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_read( \WP_REST_Request $request ) {
		$out = FileManager::read_file( (string) $request->get_param( 'root' ), (string) $request->get_param( 'path' ) );
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Write a jailed text file (with PHP syntax validation on .php files).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_write( \WP_REST_Request $request ) {
		$out = FileManager::write_file(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'path' ),
			(string) $request->get_param( 'content' ),
			(bool) $request->get_param( 'confirm_sensitive' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Create a new jailed file or folder.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_create( \WP_REST_Request $request ) {
		$out = FileManager::create_entry(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'path' ),
			(string) $request->get_param( 'type' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 201 );
	}

	/**
	 * Move or rename a jailed file or folder.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_move( \WP_REST_Request $request ) {
		$out = FileManager::move_entry(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'from' ),
			(string) $request->get_param( 'to' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Copy a jailed file or folder.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_copy( \WP_REST_Request $request ) {
		$out = FileManager::copy_entry(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'from' ),
			(string) $request->get_param( 'to' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Delete a jailed file or folder.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_delete( \WP_REST_Request $request ) {
		$out = FileManager::delete_entry(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'path' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Change octal permissions on a jailed file or folder.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_chmod( \WP_REST_Request $request ) {
		$out = FileManager::chmod_entry(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'path' ),
			(string) $request->get_param( 'mode' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Upload a file into a jailed directory.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_upload( \WP_REST_Request $request ) {
		$root = (string) $request->get_param( 'root' );
		$rel  = (string) $request->get_param( 'path' );
		$dir  = FileManager::resolve( $root, $rel, true );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! is_dir( $dir ) ) {
			return new \WP_Error( 'fs_not_dir', 'Upload target is not a directory.', array( 'status' => 400 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST nonce verified by WordPress core.
		if ( empty( $_FILES['file'] ) || ! is_array( $_FILES['file'] ) ) {
			return new \WP_Error( 'fs_no_file', 'No file uploaded (field name must be "file").', array( 'status' => 400 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated via is_uploaded_file() and sanitize_file_name() below.
		$tmp  = (string) ( $_FILES['file']['tmp_name'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sanitized via sanitize_file_name() below.
		$name = sanitize_file_name( (string) wp_unslash( $_FILES['file']['name'] ?? '' ) );
		if ( '' === $name || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'fs_bad_upload', 'Invalid upload.', array( 'status' => 400 ) );
		}

		$dest_rel = FileManager::sanitize_rel( ( '' !== $rel ? $rel . '/' : '' ) . $name );
		$dest     = FileManager::resolve( $root, $dest_rel, false );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found,WordPress.PHP.NoSilencedErrors.Discouraged -- Jailed upload outside wp-content/uploads.
		if ( ! @move_uploaded_file( $tmp, $dest ) ) {
			return new \WP_Error( 'fs_upload_failed', 'Could not save the uploaded file.', array( 'status' => 500 ) );
		}

		return new \WP_REST_Response(
			array(
				'ok'   => true,
				'root' => $root,
				'path' => $dest_rel,
				'name' => $name,
			),
			201
		);
	}

	/**
	 * Archive jailed paths to a ZIP file.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_archive( \WP_REST_Request $request ) {
		$out = FileManager::archive_entries(
			(string) $request->get_param( 'root' ),
			(array) $request->get_param( 'paths' ),
			(string) $request->get_param( 'dest' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Extract a jailed ZIP archive.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files_extract( \WP_REST_Request $request ) {
		$out = FileManager::extract_archive(
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'path' ),
			(string) $request->get_param( 'dest' )
		);
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out, 200 );
	}

	/**
	 * Stream a jailed file download.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_Error|void
	 */
	public function files_download( \WP_REST_Request $request ) {
		$file = FileManager::resolve( (string) $request->get_param( 'root' ), (string) $request->get_param( 'path' ), true );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return new \WP_Error( 'fs_not_file', 'Not a readable file.', array( 'status' => 400 ) );
		}

		$name = basename( $file );
		$ft   = wp_check_filetype( $name );
		nocache_headers();
		header( 'Content-Type: ' . ( $ft['type'] ? $ft['type'] : 'application/octet-stream' ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $name ) . '"' );
		header( 'Content-Length: ' . (int) filesize( $file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming jailed local file.
		readfile( $file );
		exit;
	}

	/* =========================================================================
	 * Validation & Formatting Helpers
	 * ========================================================================= */

	/**
	 * Validate snippet title and structured meta fields using strict allowlists.
	 *
	 * @param array<string, mixed> $input Raw field values.
	 * @return array{title:string,row:array<string,mixed>}|\WP_Error
	 */
	private function validate_fields( array $input ) {
		$title = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		if ( '' === trim( $title ) ) {
			return new \WP_Error(
				'alkamy_cfm_missing_title',
				__( 'Enter a snippet name before saving.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		$language = (string) ( $input['language'] ?? 'html' );
		if ( ! in_array( $language, SnippetStore::LANGUAGES, true ) ) {
			return new \WP_Error(
				'alkamy_cfm_invalid_language',
				__( 'Choose HTML, CSS, JavaScript, or PHP.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		$enabled_raw = $input['enabled'] ?? false;
		$enabled     = ( true === $enabled_raw || 'on' === $enabled_raw || '1' === (string) $enabled_raw ) ? 'on' : '';

		$position = (string) ( $input['position'] ?? 'footer' );
		if ( ! in_array( $position, SnippetStore::POSITIONS, true ) ) {
			return new \WP_Error(
				'alkamy_cfm_invalid_position',
				__( 'Choose a valid placement position.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		$default_scope = 'php' === $language ? 'everywhere' : ( in_array( $position, array( 'admin_head', 'admin_footer' ), true ) ? 'admin' : 'frontend' );
		$scope         = isset( $input['scope'] ) && '' !== (string) $input['scope'] ? (string) $input['scope'] : $default_scope;
		if ( ! in_array( $scope, SnippetStore::SCOPES, true ) ) {
			return new \WP_Error(
				'alkamy_cfm_invalid_scope',
				__( 'Choose a valid execution scope.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		$priority = isset( $input['priority'] ) && is_numeric( $input['priority'] )
			? max( -1000, min( 99999, (int) $input['priority'] ) )
			: SnippetStore::default_priority_for( $language, $position );

		$js_mode = (string) ( $input['js_mode'] ?? 'inline' );
		if ( ! in_array( $js_mode, SnippetStore::JS_MODES, true ) ) {
			$js_mode = 'inline';
		}

		$pages = $input['pages'] ?? '';
		if ( ! is_string( $pages ) || null === Runner::parse_page_ids( $pages ) ) {
			return new \WP_Error(
				'alkamy_cfm_invalid_pages',
				__( 'Enter positive page IDs separated by commas, or leave blank for sitewide.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		$code = $input['code'] ?? '';
		if ( ! is_string( $code ) ) {
			return new \WP_Error(
				'alkamy_cfm_invalid_code',
				__( 'Snippet code must be text.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		if ( 'on' === $enabled && '' === trim( $code ) ) {
			return new \WP_Error(
				'alkamy_cfm_empty_code',
				__( 'Add code before enabling this snippet.', 'alkamy-code-and-file-manager' ),
				array( 'status' => 400 )
			);
		}

		if ( 'php' === $language && '' !== trim( $code ) ) {
			$check = PhpValidator::validate( $code, false );
			if ( ! $check['valid'] ) {
				return new \WP_Error(
					'alkamy_cfm_php_syntax_error',
					sprintf(
						/* translators: 1: line number, 2: parser message */
						__( 'PHP syntax error on line %1$d: %2$s', 'alkamy-code-and-file-manager' ),
						$check['line'],
						$check['message']
					),
					array(
						'status' => 400,
						'line'   => $check['line'],
					)
				);
			}

			if ( 'on' === $enabled && ! SnippetStore::ensure_dir() ) {
				return new \WP_Error(
					'alkamy_cfm_dir_not_writable',
					__( 'Cannot activate PHP snippet because wp-content/alkamy-code-snippets is not writable.', 'alkamy-code-and-file-manager' ),
					array( 'status' => 500 )
				);
			}
		}

		$conditions = ConditionEvaluator::sanitize( $input['conditions'] ?? array() );
		if ( is_wp_error( $conditions ) ) {
			return $conditions;
		}

		$tags = array();
		if ( is_array( $input['tags'] ?? null ) ) {
			foreach ( $input['tags'] as $tag ) {
				$clean = trim( sanitize_text_field( (string) $tag ) );
				if ( '' !== $clean && ! in_array( $clean, $tags, true ) ) {
					$tags[] = $clean;
				}
			}
		} elseif ( is_string( $input['tags'] ?? null ) && '' !== trim( $input['tags'] ) ) {
			foreach ( explode( ',', $input['tags'] ) as $tag ) {
				$clean = trim( sanitize_text_field( $tag ) );
				if ( '' !== $clean && ! in_array( $clean, $tags, true ) ) {
					$tags[] = $clean;
				}
			}
		}

		$locked = filter_var( $input['locked'] ?? false, FILTER_VALIDATE_BOOLEAN );

		return array(
			'title' => $title,
			'row'   => array(
				'enabled'     => $enabled,
				'language'    => $language,
				'position'    => $position,
				'scope'       => $scope,
				'priority'    => $priority,
				'js_mode'     => $js_mode,
				'pages'       => trim( $pages ),
				'description' => sanitize_text_field( (string) ( $input['description'] ?? '' ) ),
				'tags'        => $tags,
				'locked'      => $locked,
				'conditions'  => $conditions,
				'code'        => $code,
			),
		);
	}

	/**
	 * Format a snippet post into a REST response item (backwards compatible with v2.0.0).
	 *
	 * @param \WP_Post $post Script post.
	 * @return array<string, mixed>
	 */
	public static function format_script( \WP_Post $post ): array {
		$raw_row = get_post_meta( $post->ID, '_alkamy_code_snippet', true );
		$raw_row = is_array( $raw_row ) ? $raw_row : array();
		$row     = SnippetStore::normalize_meta( $raw_row );
		$error   = SnippetStore::get_error( $post->ID );

		$status_object = get_post_status_object( $post->post_status );
		if ( null !== $error ) {
			$status_label = 'Error';
		} elseif ( 'publish' !== $post->post_status ) {
			$status_label = $status_object ? $status_object->label : ucfirst( $post->post_status );
		} else {
			$status_label = 'on' === $row['enabled'] ? 'Enabled' : 'Disabled';
		}

		$pages       = (string) $row['pages'];
		$rules_count = count( $row['conditions']['rules'] ?? array() );
		if ( '' !== $pages && $rules_count > 0 ) {
			$pages_label = sprintf( '%s + %d rule(s)', $pages, $rules_count );
		} elseif ( '' !== $pages ) {
			$pages_label = $pages;
		} elseif ( $rules_count > 0 ) {
			$pages_label = sprintf( '%d rule(s)', $rules_count );
		} else {
			$pages_label = 'Sitewide';
		}

		$can_edit  = current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' ) && current_user_can( 'edit_post', $post->ID );
		$revisions = SnippetStore::get_revisions( $post->ID );
		$rel_path  = SnippetStore::relative_file_path( $post->ID, (string) $post->post_name, (string) $row['language'] );

		return array(
			'id'             => (string) $post->ID,
			'slug'           => (string) $post->post_name,
			'title'          => '' !== $post->post_title ? $post->post_title : '(Untitled)',
			'description'    => (string) $row['description'],
			'language'       => (string) $row['language'],
			'postStatus'     => $post->post_status,
			'status'         => $status_label,
			'enabled'        => 'publish' === $post->post_status && 'on' === $row['enabled'],
			'position'       => (string) $row['position'],
			'placement'      => (string) $row['position'],
			'scope'          => (string) $row['scope'],
			'priority'       => (int) $row['priority'],
			'jsMode'         => (string) $row['js_mode'],
			'pages'          => $pages,
			'pagesLabel'     => $pages_label,
			'tags'           => $row['tags'],
			'locked'         => (bool) $row['locked'],
			'conditions'     => $row['conditions'],
			'code'           => (string) $row['code'],
			'error'          => $error,
			'filePath'       => $rel_path,
			'shortcode'      => sprintf( '[alkamy_code id="%d"]', $post->ID ),
			'revisionsCount' => count( $revisions ),
			'version'        => script_version( $raw_row, $post->post_title, $post->post_status ),
			'editable'       => $can_edit,
			'toggleable'     => 'publish' === $post->post_status && $can_edit && empty( $row['locked'] ),
			'editorUrl'      => admin_url( 'admin.php?page=' . AdminScreen::EDITOR_PAGE_SLUG . '&id=' . $post->ID ),
			'editUrl'        => (string) get_edit_post_link( $post->ID, 'raw' ),
			'modified'       => (string) $post->post_modified,
		);
	}
}
