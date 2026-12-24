<?php
/**
 * Multi-language snippet placement, conditional targeting, shortcode, and guarded PHP execution.
 *
 * @package Alkamy\CodeAndFileManager
 */

namespace Alkamy\CodeAndFileManager;

defined( 'ABSPATH' ) || die( 'Can\'t access directly' );

/** Output validated snippet settings at configured positions and run guarded PHP snippets. */
class Runner {

	/**
	 * Request cache of eligible snippets.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $scripts = null;

	/**
	 * Positions already rendered on this page.
	 *
	 * @var array<string, bool>
	 */
	private array $printed_positions = array();

	/**
	 * Whether PHP snippets have already executed in this request.
	 *
	 * @var bool
	 */
	private bool $php_executed = false;

	/** Register storefront, admin, shortcode, and guarded PHP hooks. */
	public function __construct() {
		add_action( 'init', array( $this, 'run_php_snippets' ), 1 );
		add_action( 'wp_head', array( $this, 'print_head_code' ), 99 );
		add_action( 'wp_body_open', array( $this, 'print_body_code' ) );
		add_action( 'wp_footer', array( $this, 'print_footer_code' ), 9999 );
		add_action( 'admin_head', array( $this, 'print_admin_head_code' ), 99 );
		add_action( 'admin_footer', array( $this, 'print_admin_footer_code' ), 9999 );
		add_shortcode( 'alkamy_code', array( $this, 'render_shortcode' ) );
	}

	/** Execute enabled PHP snippets matching the current scope behind the circuit breaker. */
	public function run_php_snippets(): void {
		if ( $this->php_executed ) {
			return;
		}
		$this->php_executed = true;

		if ( SnippetStore::is_safe_mode() ) {
			return;
		}

		$snippets = $this->get_scripts();
		$is_admin = is_admin();
		$errors   = SnippetStore::get_errors();

		foreach ( $snippets as $script ) {
			if ( 'php' !== $script['language'] ) {
				continue;
			}
			if ( 'run_once' === $script['scope'] || 'shortcode' === $script['position'] ) {
				continue;
			}
			if ( isset( $errors[ $script['id'] ] ) || isset( $errors[ (string) $script['id'] ] ) ) {
				continue;
			}
			if ( ! $this->scope_matches( (string) $script['scope'], $is_admin ) ) {
				continue;
			}
			// Do not evaluate singular/WooCommerce frontend conditions on wp-admin requests unless scope is admin.
			if ( ! $is_admin && ! $this->matches_targeting( $script ) ) {
				continue;
			}

			SnippetStore::execute_php_snippet( (int) $script['id'], false );
		}
	}

	/** Output scripts assigned to the document head. */
	public function print_head_code(): void {
		$this->position_script( 'header' );
	}

	/** Output scripts assigned to the opening body hook. */
	public function print_body_code(): void {
		$this->position_script( 'body' );
	}

	/** Output scripts assigned to the page footer. */
	public function print_footer_code(): void {
		$this->position_script( 'footer' );
	}

	/** Output scripts assigned to wp-admin head. */
	public function print_admin_head_code(): void {
		$this->position_script( 'admin_head' );
	}

	/** Output scripts assigned to wp-admin footer. */
	public function print_admin_footer_code(): void {
		$this->position_script( 'admin_footer' );
	}

	/**
	 * Render a snippet via the [alkamy_code id="..." slug="..."] shortcode.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'   => 0,
				'slug' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'alkamy_code'
		);

		$target_id   = absint( $atts['id'] );
		$target_slug = sanitize_title( (string) $atts['slug'] );

		if ( ! $target_id && '' === $target_slug ) {
			return '';
		}

		foreach ( $this->get_scripts() as $script ) {
			$matched = ( $target_id && (int) $script['id'] === $target_id )
				|| ( '' !== $target_slug && $script['slug'] === $target_slug );

			if ( ! $matched ) {
				continue;
			}

			if ( ! $this->matches_targeting( $script ) ) {
				return '';
			}

			if ( 'php' === $script['language'] ) {
				if ( SnippetStore::is_safe_mode() ) {
					return '';
				}
				$result = SnippetStore::execute_php_snippet( (int) $script['id'], true );
				return $result['ok'] ? $result['output'] : '';
			}

			return $this->format_output( $script );
		}

		return '';
	}

	/**
	 * Print each applicable script position at most once per request.
	 *
	 * @param string $position Position.
	 */
	public function position_script( $position = 'footer' ): void {
		if ( isset( $this->printed_positions[ $position ] ) ) {
			return;
		}
		$this->printed_positions[ $position ] = true;

		$is_admin = in_array( $position, array( 'admin_head', 'admin_footer' ), true );

		foreach ( $this->get_scripts() as $script ) {
			if ( 'php' === $script['language'] ) {
				continue;
			}

			if ( $position !== $script['position'] ) {
				continue;
			}

			if ( ! $this->scope_matches( (string) $script['scope'], $is_admin ) ) {
				continue;
			}

			if ( ! $is_admin && ! $this->matches_targeting( $script ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Render administrator-authored snippets verbatim. Saving requires manage_options + unfiltered_html.
			echo $this->format_output( $script );
		}
	}

	/**
	 * Return cached enabled scripts sorted by priority and legacy menu order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_scripts(): array {
		if ( null === $this->scripts ) {
			$this->scripts = $this->load_scripts();
		}
		return $this->scripts;
	}

	/**
	 * Check whether a snippet matches legacy page_ids and optional conditional logic.
	 *
	 * @param array<string, mixed> $script Normalised runtime snippet record.
	 */
	private function matches_targeting( array $script ): bool {
		if ( ! empty( $script['page_ids'] ) ) {
			if ( ! is_singular() || ! in_array( get_queried_object_id(), $script['page_ids'], true ) ) {
				return false;
			}
		}

		$conditions = $script['conditions'] ?? array();
		if ( is_array( $conditions ) && ! empty( $conditions['rules'] ) ) {
			return ConditionEvaluator::evaluate( $conditions, ConditionEvaluator::build_wp_context() );
		}

		return true;
	}

	/**
	 * Check whether a snippet scope matches frontend/admin context.
	 *
	 * @param string $scope    Snippet scope.
	 * @param bool   $is_admin Whether current context is wp-admin.
	 */
	private function scope_matches( string $scope, bool $is_admin ): bool {
		if ( 'everywhere' === $scope ) {
			return true;
		}
		return 'admin' === $scope ? $is_admin : ! $is_admin;
	}

	/**
	 * Format HTML, CSS, or JS snippet output cleanly.
	 *
	 * @param array<string, mixed> $script Normalised runtime snippet record.
	 */
	private function format_output( array $script ): string {
		$code = (string) $script['code'];
		$lang = (string) $script['language'];
		$id   = (int) $script['id'];

		if ( 'css' === $lang ) {
			if ( preg_match( '/^\s*<style\b/i', $code ) ) {
				return "\n" . $code . "\n";
			}
			return "\n<style id=\"alkamy-cfm-css-" . $id . "\">\n" . $code . "\n</style>\n";
		}

		if ( 'js' === $lang ) {
			if ( preg_match( '/^\s*<script\b/i', $code ) ) {
				return "\n" . $code . "\n";
			}
			$mode  = (string) ( $script['js_mode'] ?? 'inline' );
			$attrs = 'id="alkamy-cfm-js-' . $id . '"';
			if ( 'module' === $mode ) {
				$attrs .= ' type="module"';
			} elseif ( 'defer' === $mode ) {
				// Wrap inline script in DOMContentLoaded when deferred mode is chosen.
				return "\n<script " . $attrs . ">\ndocument.addEventListener('DOMContentLoaded',function(){\n" . $code . "\n});\n</script>\n";
			}
			return "\n<script " . $attrs . ">\n" . $code . "\n</script>\n";
		}

		return $code;
	}

	/**
	 * Collect published scripts with valid targeting settings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function load_scripts(): array {
		try {
			$posts         = get_posts(
				array(
					'post_type'     => TYPE,
					'post_status'   => 'publish',
					'numberposts'   => -1,
					'orderby'       => array(
						'menu_order' => 'ASC',
						'ID'         => 'ASC',
					),
					'no_found_rows' => true,
				)
			);
			$saved_scripts = array();
			foreach ( $posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					$saved_scripts[ $post->ID ] = array(
						'slug'       => (string) $post->post_name,
						'menu_order' => (int) $post->menu_order,
						'meta'       => get_post_meta( $post->ID, '_alkamy_code_snippet', true ),
					);
				}
			}
		} catch ( \Throwable $error ) {
			$this->log_error( 'could not read saved scripts' );
			return array();
		}

		$scripts = array();
		foreach ( $saved_scripts as $row_id => $entry ) {
			$script = $entry['meta'];
			if ( ! is_array( $script ) ) {
				$this->log_error( 'invalid script record', (int) $row_id );
				continue;
			}

			if ( empty( $script['enabled'] ) ) {
				continue;
			}

			if ( ! in_array( $script['enabled'], array( 'on', true, 1, '1' ), true ) ) {
				$this->log_error( 'invalid Enable value', (int) $row_id );
				continue;
			}

			$code = $script['code'] ?? '';
			if ( ! is_string( $code ) || '' === trim( $code ) ) {
				$this->log_error( 'missing or invalid Script value', (int) $row_id );
				continue;
			}

			$normalized = SnippetStore::normalize_meta( $script );
			$position   = (string) ( $script['position'] ?? $normalized['position'] );
			if ( 'php' !== $normalized['language'] && ! in_array( $position, SnippetStore::POSITIONS, true ) ) {
				$this->log_error( 'invalid Script position', (int) $row_id );
				continue;
			}

			$page_ids = self::parse_page_ids( $script['pages'] ?? '' );
			if ( null === $page_ids ) {
				$this->log_error( 'Pages must contain comma-separated positive IDs', (int) $row_id );
				continue;
			}

			$scripts[] = array(
				'id'         => (int) $row_id,
				'slug'       => $entry['slug'],
				'menu_order' => $entry['menu_order'],
				'code'       => $code,
				'language'   => $normalized['language'],
				'position'   => $normalized['position'],
				'scope'      => $normalized['scope'],
				'priority'   => (int) $normalized['priority'],
				'js_mode'    => $normalized['js_mode'],
				'page_ids'   => $page_ids,
				'conditions' => $normalized['conditions'],
			);
		}

		usort(
			$scripts,
			static function ( array $a, array $b ): int {
				if ( $a['priority'] !== $b['priority'] ) {
					return $a['priority'] <=> $b['priority'];
				}
				if ( $a['menu_order'] !== $b['menu_order'] ) {
					return $a['menu_order'] <=> $b['menu_order'];
				}
				return $a['id'] <=> $b['id'];
			}
		);

		return $scripts;
	}

	/**
	 * Parse page targeting, returning an empty array for sitewide and null for invalid input.
	 *
	 * @param mixed $pages Comma-separated page IDs.
	 * @return array<int, int>|null
	 */
	public static function parse_page_ids( $pages ): ?array {
		if ( is_int( $pages ) ) {
			$pages = (string) $pages;
		}
		if ( ! is_string( $pages ) ) {
			return null;
		}
		if ( '' === trim( $pages ) ) {
			return array();
		}

		$page_ids = array();
		foreach ( explode( ',', $pages ) as $value ) {
			$value = trim( $value );
			if ( '' === $value ) {
				continue;
			}

			$id = (int) $value;
			if ( ! ctype_digit( $value ) || $id <= 0 || ltrim( $value, '0' ) !== (string) $id ) {
				return null;
			}

			$page_ids[] = $id;
		}

		return $page_ids ? $page_ids : null;
	}

	/**
	 * Record a settings error without exposing the script contents.
	 *
	 * @param string $reason Reason.
	 * @param int    $row Settings row number.
	 */
	private function log_error( string $reason, int $row = 0 ): void {
		$context = $row ? "script ID {$row}" : 'settings';
		$key     = 'alkamy_cfm_' . md5( $context . '|' . $reason );
		if ( get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, HOUR_IN_SECONDS );
		log_event( "Skipped {$context}: {$reason}." );
	}
}
