<?php
/**
 * Full-bleed, server-routed multi-screen WPDS admin loader for Alkamy Code and File Manager.
 *
 * Screens (all server-routed wp-admin pages, non-SPA):
 * - admin.php?page=alkamy-code-and-file-manager         -> snippets (DataViews list)
 * - admin.php?page=alkamy-code-and-file-manager-editor  -> editor   (2-column CodeMirror 6 editor)
 * - admin.php?page=alkamy-code-and-file-manager-files   -> files    (Jailed File Editor)
 * - admin.php?page=alkamy-code-and-file-manager-tools   -> tools    (Import/Export & Safety)
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

defined( 'ABSPATH' ) || exit;

/**
 * Registers top-level and submenu wp-admin pages and enqueues the compiled WPDS bundle strictly per screen.
 */
final class AdminScreen {
	public const TOP_PAGE_SLUG    = 'alkamy-code-and-file-manager';
	public const EDITOR_PAGE_SLUG = 'alkamy-code-and-file-manager-editor';
	public const FILES_PAGE_SLUG  = 'alkamy-code-and-file-manager-files';
	public const TOOLS_PAGE_SLUG  = 'alkamy-code-and-file-manager-tools';
	public const SCRIPT_HANDLE    = 'alkamy-cfm-wpds-app';
	public const STYLE_HANDLE     = 'alkamy-cfm-wpds-style';

	/**
	 * Plugin root directory with trailing slash.
	 *
	 * @var string
	 */
	private string $plugin_dir;

	/**
	 * Plugin root URL with trailing slash.
	 *
	 * @var string
	 */
	private string $plugin_url;

	/**
	 * Plugin version string.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Registered hook suffixes mapped to screen keys.
	 *
	 * @var array<string, string>
	 */
	private array $screen_hooks = array();

	/**
	 * Constructor.
	 *
	 * @param string $plugin_dir Plugin root directory.
	 * @param string $plugin_url Plugin root URL.
	 * @param string $version    Plugin version.
	 */
	public function __construct( string $plugin_dir, string $plugin_url, string $version ) {
		$this->plugin_dir = trailingslashit( $plugin_dir );
		$this->plugin_url = trailingslashit( $plugin_url );
		$this->version    = $version;
	}

	/**
	 * Register wp-admin hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_pages' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'filter_admin_body_class' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_safety_admin_bar_node' ), 95 );
	}

	/**
	 * Register top-level Code & Files menu and server-routed sub-pages.
	 */
	public function register_pages(): void {
		$top_hook = add_menu_page(
			__( 'Code & File Manager', 'alkamy-code-and-file-manager' ),
			__( 'Code & Files', 'alkamy-code-and-file-manager' ),
			'manage_options',
			self::TOP_PAGE_SLUG,
			array( $this, 'render_page_root' ),
			'dashicons-editor-code',
			76
		);
		if ( is_string( $top_hook ) ) {
			$this->screen_hooks[ $top_hook ] = 'snippets';
		}

		$submenus = array(
			array( self::TOP_PAGE_SLUG, __( 'Snippets', 'alkamy-code-and-file-manager' ), 'snippets' ),
			array( self::EDITOR_PAGE_SLUG, __( 'New Snippet', 'alkamy-code-and-file-manager' ), 'editor' ),
			array( self::FILES_PAGE_SLUG, __( 'File Editor', 'alkamy-code-and-file-manager' ), 'files' ),
			array( self::TOOLS_PAGE_SLUG, __( 'Tools & Safety', 'alkamy-code-and-file-manager' ), 'tools' ),
		);

		foreach ( $submenus as $item ) {
			$hook = add_submenu_page(
				self::TOP_PAGE_SLUG,
				$item[1] . ' — ' . __( 'Alkamy Code & File Manager', 'alkamy-code-and-file-manager' ),
				$item[1],
				'manage_options',
				$item[0],
				array( $this, 'render_page_root' )
			);
			if ( is_string( $hook ) ) {
				$this->screen_hooks[ $hook ] = $item[2];
			}
		}
	}

	/**
	 * Return the active WPDS screen key ('snippets', 'editor', 'files', 'tools') or null.
	 */
	public function current_wpds_screen(): ?string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return null;
		}
		$screen = get_current_screen();
		if ( null === $screen ) {
			return null;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		if ( ! is_readable( $this->plugin_dir . 'build/index.asset.php' ) ) {
			return null;
		}

		return $this->screen_hooks[ $screen->id ] ?? null;
	}

	/**
	 * Scope the full-bleed WPDS body class strictly to plugin screens.
	 *
	 * @param string $classes Existing wp-admin body classes.
	 */
	public function filter_admin_body_class( string $classes ): string {
		$active = $this->current_wpds_screen();
		if ( null === $active ) {
			return $classes;
		}
		return trim( $classes . ' alkamy-cfm-wpds-screen alkamy-cfm-screen--' . $active );
	}

	/**
	 * Render callback for server-routed admin pages.
	 */
	public function render_page_root(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access Alkamy Code and File Manager.', 'alkamy-code-and-file-manager' ) );
		}
		echo '<div id="alkamy-cfm-root" class="alkamy-cfm-root"></div>';
	}

	/**
	 * Enqueue compiled WPDS bundle strictly on matching plugin screen hook suffixes.
	 *
	 * @param string $hook_suffix Current wp-admin hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$active = $this->current_wpds_screen();
		if ( null === $active || ! isset( $this->screen_hooks[ $hook_suffix ] ) ) {
			return;
		}

		$asset_path = $this->plugin_dir . 'build/index.asset.php';
		if ( ! is_readable( $asset_path ) ) {
			return;
		}

		$asset = require $asset_path;
		$deps  = is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array();
		$ver   = is_string( $asset['version'] ?? null ) ? $asset['version'] : $this->version;

		wp_enqueue_style( 'wp-components' );

		if ( is_readable( $this->plugin_dir . 'build/style-index.css' ) ) {
			wp_enqueue_style(
				self::STYLE_HANDLE . '-vendors',
				$this->plugin_url . 'build/style-index.css',
				array( 'wp-components' ),
				$ver
			);
		}

		if ( is_readable( $this->plugin_dir . 'build/index.css' ) ) {
			wp_enqueue_style(
				self::STYLE_HANDLE,
				$this->plugin_url . 'build/index.css',
				array( 'wp-components' ),
				$ver
			);
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->plugin_url . 'build/index.js',
			$deps,
			$ver,
			true
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only editor route parameter.
		$snippet_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;

		$boot = array(
			'screen'            => $active,
			'snippetId'         => $snippet_id,
			'restBase'          => '/' . RestController::REST_NAMESPACE,
			'restRoot'          => esc_url_raw( rest_url() ),
			'nonce'             => wp_create_nonce( 'wp_rest' ),
			'version'           => $this->version,
			'canWrite'          => current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' ),
			'safeMode'          => SnippetStore::is_safe_mode(),
			'errorCount'        => count( SnippetStore::get_errors() ),
			'woocommerceActive' => class_exists( 'WooCommerce' ),
			'postTypes'         => $this->available_post_types(),
			'roles'             => $this->available_roles(),
			'urls'              => array(
				'snippets'   => admin_url( 'admin.php?page=' . self::TOP_PAGE_SLUG ),
				'editor'     => admin_url( 'admin.php?page=' . self::EDITOR_PAGE_SLUG ),
				'newSnippet' => admin_url( 'admin.php?page=' . self::EDITOR_PAGE_SLUG . '&action=new' ),
				'files'      => admin_url( 'admin.php?page=' . self::FILES_PAGE_SLUG ),
				'tools'      => admin_url( 'admin.php?page=' . self::TOOLS_PAGE_SLUG ),
				'logs'       => current_user_can( 'manage_woocommerce' )
					? admin_url( 'admin.php?page=wc-status&tab=logs&source=' . SLUG )
					: '',
			),
		);

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.alkamyCfmBoot = ' . wp_json_encode( $boot, JSON_HEX_TAG ) . ';',
			'before'
		);
	}

	/**
	 * Show an Admin Bar warning badge whenever Safe Mode is active or a PHP snippet has tripped.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
	 */
	public function add_safety_admin_bar_node( \WP_Admin_Bar $wp_admin_bar ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$safe_mode   = SnippetStore::is_safe_mode();
		$error_count = count( SnippetStore::get_errors() );

		if ( ! $safe_mode && 0 === $error_count ) {
			return;
		}

		$label = $safe_mode
			? __( 'Alkamy Code: Safe Mode', 'alkamy-code-and-file-manager' )
			: sprintf(
				/* translators: %d: tripped PHP snippet count */
				_n( 'Alkamy Code: %d error', 'Alkamy Code: %d errors', $error_count, 'alkamy-code-and-file-manager' ),
				$error_count
			);

		$wp_admin_bar->add_node(
			array(
				'id'    => 'alkamy-cfm-safety',
				'title' => '<span style="color:#ffb3b3;font-weight:600;">' . esc_html( $label ) . '</span>',
				'href'  => admin_url( 'admin.php?page=' . self::TOOLS_PAGE_SLUG ),
			)
		);
	}

	/**
	 * Return public post types for the conditional logic dropdown.
	 *
	 * @return array<int, array{value:string,label:string}>
	 */
	private function available_post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		$out   = array();
		foreach ( $types as $slug => $obj ) {
			$out[] = array(
				'value' => (string) $slug,
				'label' => is_object( $obj ) && ! empty( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name : (string) $slug,
			);
		}
		return $out;
	}

	/**
	 * Return registered WordPress roles for the conditional logic dropdown.
	 *
	 * @return array<int, array{value:string,label:string}>
	 */
	private function available_roles(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}
		$roles = wp_roles();
		$out   = array();
		foreach ( $roles->role_names as $slug => $name ) {
			$out[] = array(
				'value' => (string) $slug,
				'label' => translate_user_role( (string) $name ),
			);
		}
		return $out;
	}
}
