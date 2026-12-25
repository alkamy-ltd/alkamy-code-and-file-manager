<?php
/**
 * Lightweight native GitHub Releases updater using WordPress Update URI.
 *
 * Queries GitHub Releases for `alkamy-ltd/alkamy-code-and-file-manager` and
 * surfaces one-click updates and plugin details natively in wp-admin without
 * depending on WordPress.org or bundling third-party updater libraries.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates GitHub Releases with WordPress's native `Update URI` API.
 */
final class GitHubUpdater {
	public const REPO          = 'alkamy-ltd/alkamy-code-and-file-manager';
	public const UPDATE_URI    = 'https://github.com/alkamy-ltd/alkamy-code-and-file-manager';
	public const API_URL       = 'https://api.github.com/repos/alkamy-ltd/alkamy-code-and-file-manager/releases/latest';
	public const TRANSIENT_KEY = 'alkamy_cfm_github_release';
	public const CACHE_TTL     = 21600; // 6 hours.
	public const ERROR_TTL     = 900;   // 15 minutes.
	public const TESTED_WP     = '7.2';
	public const REQUIRES_WP   = '6.6';
	public const REQUIRES_PHP  = '8.1';

	/**
	 * Plugin basename (e.g. `alkamy-code-and-file-manager/alkamy-code-and-file-manager.php`).
	 *
	 * @var string
	 */
	private string $plugin_basename;

	/**
	 * Current installed plugin version.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Constructor.
	 *
	 * @param string $plugin_file Full path to the main plugin file.
	 * @param string $version     Installed SemVer version.
	 */
	public function __construct( string $plugin_file, string $version ) {
		$this->plugin_basename = function_exists( 'plugin_basename' )
			? plugin_basename( $plugin_file )
			: SLUG . '/' . SLUG . '.php';
		$this->version         = $version;
	}

	/**
	 * Register WordPress update and plugin-information hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'filter_update' ), 10, 4 );
		add_filter( 'plugins_api', array( $this, 'filter_plugin_info' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrader_complete' ), 10, 2 );
		add_action( 'delete_site_transient_update_plugins', array( $this, 'clear_cache' ) );
	}

	/**
	 * Provide update metadata for WordPress's native `Update URI` hook.
	 *
	 * @param array|false $update      Existing update payload.
	 * @param array       $plugin_data Plugin header data.
	 * @param string      $plugin_file Plugin basename.
	 * @param string[]    $locales     Requested locales.
	 * @return array|false
	 */
	public function filter_update( $update, array $plugin_data, string $plugin_file, array $locales ) {
		unset( $locales );

		if ( $plugin_file !== $this->plugin_basename ) {
			return $update;
		}

		$update_uri = isset( $plugin_data['UpdateURI'] ) ? trim( (string) $plugin_data['UpdateURI'] ) : '';
		if ( self::UPDATE_URI !== $update_uri ) {
			return $update;
		}

		$release = $this->get_latest_release();
		if ( null === $release ) {
			return $update;
		}

		$payload = self::build_update_payload( $release, $this->version );
		return false !== $payload ? $payload : $update;
	}

	/**
	 * Populate the "View version X.Y.Z details" modal in wp-admin.
	 *
	 * @param false|object|array $result Existing result.
	 * @param string             $action API action.
	 * @param object             $args   Request arguments.
	 * @return false|object|array
	 */
	public function filter_plugin_info( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) ) {
			return $result;
		}

		if ( empty( $args->slug ) || SLUG !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( null === $release ) {
			return $result;
		}

		$changelog = '' !== $release['notes']
			? nl2br( esc_html( $release['notes'] ) )
			: esc_html__( 'See the GitHub release page for full release notes.', 'alkamy-code-and-file-manager' );

		$info                 = new \stdClass();
		$info->name           = TITLE;
		$info->slug           = SLUG;
		$info->version        = $release['version'];
		$info->author         = '<a href="https://alkamy.com">Alkamy</a>';
		$info->author_profile = 'https://github.com/alkamy-ltd';
		$info->homepage       = self::UPDATE_URI;
		$info->requires       = self::REQUIRES_WP;
		$info->requires_php   = self::REQUIRES_PHP;
		$info->tested         = self::TESTED_WP;
		$info->last_updated   = $release['published_at'];
		$info->download_link  = $release['package'];
		$info->icons          = self::get_asset_icons();
		$info->banners        = self::get_asset_banners();
		$info->sections       = array(
			'description' => '<p>' . esc_html__(
				'Multi-language code snippet manager, conditional targeting engine, PHP circuit breaker, and jailed File Editor built with WPDS and CodeMirror 6.',
				'alkamy-code-and-file-manager'
			) . '</p>',
			'changelog'   => '<p>' . $changelog . '</p>',
		);

		return $info;
	}

	/**
	 * Clear cached release data after this plugin is upgraded.
	 *
	 * @param \WP_Upgrader $upgrader Upgrader instance.
	 * @param array        $options  Upgrade options.
	 */
	public function on_upgrader_complete( $upgrader, array $options ): void {
		unset( $upgrader );

		if (
			( $options['action'] ?? '' ) !== 'update'
			|| ( $options['type'] ?? '' ) !== 'plugin'
			|| empty( $options['plugins'] )
			|| ! is_array( $options['plugins'] )
		) {
			return;
		}

		if ( in_array( $this->plugin_basename, $options['plugins'], true ) ) {
			$this->clear_cache();
		}
	}

	/**
	 * Clear the cached GitHub release transient.
	 */
	public function clear_cache(): void {
		delete_site_transient( self::TRANSIENT_KEY );
	}

	/**
	 * Fetch and cache the latest published GitHub release metadata.
	 *
	 * @return array{version:string,package:string,url:string,published_at:string,notes:string}|null
	 */
	public function get_latest_release(): ?array {
		$cached = get_site_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) ) {
			if ( ! empty( $cached['error'] ) ) {
				return null;
			}
			if ( ! empty( $cached['version'] ) && ! empty( $cached['package'] ) ) {
				return $cached;
			}
		}

		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'Alkamy-Code-and-File-Manager/' . $this->version . '; ' . home_url( '/' ),
		);

		/**
		 * Filters HTTP headers sent when checking GitHub Releases for updates.
		 *
		 * @param array<string, string> $headers Request headers.
		 */
		$headers = apply_filters( 'alkamy_cfm_github_updater_headers', $headers );

		$response = wp_remote_get(
			self::API_URL,
			array(
				'timeout' => 10,
				'headers' => is_array( $headers ) ? $headers : array(),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::TRANSIENT_KEY, array( 'error' => true ), self::ERROR_TTL );
			return null;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$parsed  = is_array( $decoded ) ? self::parse_release_payload( $decoded ) : null;

		if ( null === $parsed ) {
			set_site_transient( self::TRANSIENT_KEY, array( 'error' => true ), self::ERROR_TTL );
			return null;
		}

		set_site_transient( self::TRANSIENT_KEY, $parsed, self::CACHE_TTL );
		return $parsed;
	}

	/**
	 * Normalize a GitHub tag name (e.g. `v1.1.0` -> `1.1.0`).
	 *
	 * @param string $tag Raw tag name.
	 * @return string|null Valid SemVer string, or null when invalid.
	 */
	public static function normalize_version( string $tag ): ?string {
		$clean = ltrim( trim( $tag ), "vV \t\n\r\0\x0B" );
		if ( '' === $clean || 1 !== preg_match( '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $clean ) ) {
			return null;
		}
		return $clean;
	}

	/**
	 * Select the built plugin ZIP attachment from a GitHub release's assets.
	 *
	 * Never falls back to GitHub's source `zipball_url` because auto-generated
	 * source archives omit compiled `build/` assets and do not use the plugin
	 * slug root folder.
	 *
	 * @param array  $assets  GitHub release `assets` list.
	 * @param string $version Normalized SemVer version.
	 * @return string|null Verified HTTPS download URL, or null if none found.
	 */
	public static function select_zip_asset( array $assets, string $version ): ?string {
		$expected_prefix = self::UPDATE_URI . '/releases/download/';
		$preferred_name  = SLUG . '-' . $version . '.zip';
		$fallback_url    = null;

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
			$url  = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';

			if ( '' === $name || '' === $url ) {
				continue;
			}

			if ( ! str_starts_with( $url, $expected_prefix ) || ! str_ends_with( strtolower( $name ), '.zip' ) ) {
				continue;
			}

			if ( $name === $preferred_name ) {
				return $url;
			}

			if ( null === $fallback_url && str_starts_with( $name, SLUG ) ) {
				$fallback_url = $url;
			}
		}

		return $fallback_url;
	}

	/**
	 * Parse a decoded GitHub `/releases/latest` JSON payload into normalized fields.
	 *
	 * @param array $data Decoded JSON object.
	 * @return array{version:string,package:string,url:string,published_at:string,notes:string}|null
	 */
	public static function parse_release_payload( array $data ): ?array {
		if ( ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}

		$version = self::normalize_version( (string) ( $data['tag_name'] ?? '' ) );
		if ( null === $version ) {
			return null;
		}

		$assets  = isset( $data['assets'] ) && is_array( $data['assets'] ) ? $data['assets'] : array();
		$package = self::select_zip_asset( $assets, $version );
		if ( null === $package ) {
			return null;
		}

		$raw_url = isset( $data['html_url'] ) ? (string) $data['html_url'] : '';
		$url     = str_starts_with( $raw_url, self::UPDATE_URI . '/releases/' )
			? $raw_url
			: self::UPDATE_URI . '/releases/tag/v' . $version;

		return array(
			'version'      => $version,
			'package'      => $package,
			'url'          => $url,
			'published_at' => sanitize_text_field( (string) ( $data['published_at'] ?? '' ) ),
			'notes'        => trim( (string) ( $data['body'] ?? '' ) ),
		);
	}

	/**
	 * Build the WordPress `update_plugins_{$hostname}` array when remote is newer.
	 *
	 * @param array{version:string,package:string,url:string,published_at:string,notes:string} $release         Parsed release.
	 * @param string                                                                           $current_version Installed version.
	 * @return array<string, mixed>|false
	 */
	public static function build_update_payload( array $release, string $current_version ) {
		if ( ! version_compare( $release['version'], $current_version, '>' ) ) {
			return false;
		}

		return array(
			'id'           => self::UPDATE_URI,
			'slug'         => SLUG,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'tested'       => self::TESTED_WP,
			'requires'     => self::REQUIRES_WP,
			'requires_php' => self::REQUIRES_PHP,
			'icons'        => self::get_asset_icons(),
			'banners'      => self::get_asset_banners(),
		);
	}

	/**
	 * Raw GitHub URLs for plugin icons displayed in the WordPress updater UI.
	 *
	 * @return array<string, string>
	 */
	private static function get_asset_icons(): array {
		$base = 'https://raw.githubusercontent.com/' . self::REPO . '/main/.wordpress-org';
		return array(
			'svg' => $base . '/icon.svg',
			'2x'  => $base . '/icon-256x256.png',
			'1x'  => $base . '/icon-128x128.png',
		);
	}

	/**
	 * Raw GitHub URLs for plugin banners displayed in the details modal.
	 *
	 * @return array<string, string>
	 */
	private static function get_asset_banners(): array {
		$base = 'https://raw.githubusercontent.com/' . self::REPO . '/main/.wordpress-org';
		return array(
			'high' => $base . '/banner-1544x500.png',
			'low'  => $base . '/banner-772x250.png',
		);
	}
}
