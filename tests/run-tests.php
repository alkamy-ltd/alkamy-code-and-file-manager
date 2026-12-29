<?php
/**
 * Standalone unit test suite for Alkamy Code and File Manager (v1.0.0).
 *
 * Runs with plain PHP 8.1+ (no WordPress database required) so CI and local
 * environments can verify all pure security, validation, targeting, import,
 * and jailed filesystem invariants deterministically.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

// Minimal WordPress function stubs for pure-logic classes.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/alkamy-cfm-wp/' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/alkamy-cfm-wp-content' );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public string $code;
		public string $message;
		/** @var mixed */
		public $data;

		/** @param mixed $data */
		public function __construct( string $code = '', string $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		/** @return mixed */
		public function get_error_data() {
			return $this->data;
		}
	}
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}
function sanitize_text_field( string $str ): string {
	return trim( preg_replace( '/[\r\n\t]+/', ' ', strip_tags( $str ) ) );
}
function sanitize_key( string $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}
function sanitize_file_name( string $filename ): string {
	return preg_replace( '/[^a-zA-Z0-9._\-]/', '-', $filename );
}
function wp_mkdir_p( string $target ): bool {
	return is_dir( $target ) || @mkdir( $target, 0777, true );
}
function wp_is_writable( string $path ): bool {
	return is_writable( $path );
}
function wp_delete_file( string $file ): void {
	if ( is_file( $file ) || is_link( $file ) ) {
		@unlink( $file );
	}
}

require_once __DIR__ . '/../src/PhpValidator.php';
require_once __DIR__ . '/../src/ConditionEvaluator.php';
require_once __DIR__ . '/../src/SnippetStore.php';
require_once __DIR__ . '/../src/FileManager.php';
require_once __DIR__ . '/../src/Runner.php';
require_once __DIR__ . '/../src/GitHubUpdater.php';
require_once __DIR__ . '/../src/Migration/Adapters/LegacyCptAdapter.php';

use Alkamy\CodeAndFileManager\ConditionEvaluator;
use Alkamy\CodeAndFileManager\FileManager;
use Alkamy\CodeAndFileManager\GitHubUpdater;
use Alkamy\CodeAndFileManager\Migration\Adapters\LegacyCptAdapter;
use Alkamy\CodeAndFileManager\PhpValidator;
use Alkamy\CodeAndFileManager\Runner;
use Alkamy\CodeAndFileManager\SnippetStore;

$passed = 0;
$failed = 0;

function assert_true( bool $cond, string $label ): void {
	global $passed, $failed;
	if ( $cond ) {
		++$passed;
	} else {
		++$failed;
		fwrite( STDERR, "FAIL: {$label}\n" );
	}
}

function assert_same( $expected, $actual, string $label ): void {
	global $passed, $failed;
	if ( $expected === $actual ) {
		++$passed;
	} else {
		++$failed;
		fwrite( STDERR, "FAIL: {$label}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n" );
	}
}

// ---- 1. Runner::parse_page_ids() legacy invariants ---------------------------
assert_same( array(), Runner::parse_page_ids( '' ), 'Empty pages = sitewide' );
assert_same( array(), Runner::parse_page_ids( '   ' ), 'Whitespace pages = sitewide' );
assert_same( array( 12, 45, 99 ), Runner::parse_page_ids( '12, 45,99' ), 'Valid CSV page IDs' );
assert_same( array( 7 ), Runner::parse_page_ids( 7 ), 'Integer page ID' );
assert_same( null, Runner::parse_page_ids( '0, 12' ), 'Reject zero page ID' );
assert_same( null, Runner::parse_page_ids( '00' ), 'Reject all-zero page ID' );
assert_same( null, Runner::parse_page_ids( '-5' ), 'Reject negative page ID' );
assert_same( null, Runner::parse_page_ids( 'abc' ), 'Reject non-numeric page ID' );

// ---- 2. PhpValidator --------------------------------------------------------
$ok_php = PhpValidator::validate( "add_filter( 'the_title', fn( \$t ) => \$t );" );
assert_true( $ok_php['valid'], 'Valid tag-free PHP passes' );

$ok_with_tag = PhpValidator::validate( "<?php\n\$x = 1 + 2;\n" );
assert_true( $ok_with_tag['valid'], 'Valid PHP with leading <?php passes' );

$bad_php = PhpValidator::validate( "\$x = 1\n\$y = 2;" );
assert_true( ! $bad_php['valid'], 'Missing semicolon PHP fails validation' );
assert_same( 2, $bad_php['line'], 'Syntax error line number is adjusted accurately' );

$unclosed_php = PhpValidator::validate( "function broken() {\n  return 1;\n" );
assert_true( ! $unclosed_php['valid'], 'Unclosed brace PHP fails validation' );

$full_file_ok = PhpValidator::validate( "<?php\ndeclare(strict_types=1);\nreturn 42;\n", true );
assert_true( $full_file_ok['valid'], 'Full-file valid PHP passes' );

$full_file_bad = PhpValidator::validate( "<?php\nfunction bad( {\n", true );
assert_true( ! $full_file_bad['valid'], 'Full-file invalid PHP fails' );

// ---- 3. ConditionEvaluator --------------------------------------------------
$sanitized_ok = ConditionEvaluator::sanitize(
	array(
		'match' => 'all',
		'rules' => array(
			array(
				'type'     => 'wc_page',
				'operator' => 'is_not',
				'value'    => 'checkout',
			),
			array(
				'type'     => 'url_path',
				'operator' => 'starts_with',
				'value'    => '/sailing',
			),
		),
	)
);
assert_true( ! is_wp_error( $sanitized_ok ), 'Valid conditions sanitize cleanly' );

$sanitized_bad_regex = ConditionEvaluator::sanitize(
	array(
		'match' => 'all',
		'rules' => array(
			array(
				'type'     => 'url_path',
				'operator' => 'regex',
				'value'    => '[unclosed',
			),
		),
	)
);
assert_true( is_wp_error( $sanitized_bad_regex ), 'Invalid regex condition is rejected' );

$ctx_sailing = array(
	'queried_id'   => 42,
	'is_singular'  => true,
	'post_type'    => 'page',
	'url_path'     => '/sailing/sunset-dinner/',
	'wc_pages'     => array(),
	'is_logged_in' => false,
	'user_roles'   => array(),
	'is_mobile'    => false,
	'now_gmt'      => strtotime( '2026-06-15T12:00:00Z' ),
);
assert_true( ConditionEvaluator::evaluate( $sanitized_ok, $ctx_sailing ), 'ALL condition passes on sailing page' );

$ctx_checkout = array_merge(
	$ctx_sailing,
	array(
		'url_path' => '/checkout/',
		'wc_pages' => array( 'checkout' ),
	)
);
assert_true( ! ConditionEvaluator::evaluate( $sanitized_ok, $ctx_checkout ), 'ALL condition blocks checkout page' );

$any_cond = array(
	'match' => 'any',
	'rules' => array(
		array(
			'type'     => 'device',
			'operator' => 'is',
			'value'    => 'mobile',
		),
		array(
			'type'     => 'schedule',
			'operator' => 'after',
			'value'    => '2026-01-01T00:00:00Z',
		),
	),
);
assert_true( ConditionEvaluator::evaluate( $any_cond, $ctx_sailing ), 'ANY condition passes when schedule rule matches' );

// ---- 4. SnippetStore backwards compatibility & Code Snippets import ---------
$legacy = SnippetStore::normalize_meta(
	array(
		'enabled'  => 'on',
		'position' => 'header',
		'pages'    => '10, 20',
		'code'     => '<script>console.log(1);</script>',
	)
);
assert_same( 'html', $legacy['language'], 'Legacy v2.0.0 record defaults to html' );
assert_same( 'frontend', $legacy['scope'], 'Legacy v2.0.0 record defaults to frontend' );
assert_same( 99, $legacy['priority'], 'Legacy header script preserves priority 99' );
assert_same( false, $legacy['locked'], 'Legacy script defaults to unlocked' );

$imported_cs = SnippetStore::normalize_import_item(
	array(
		'name'     => 'Disable XML-RPC',
		'desc'     => 'Hardening snippet',
		'scope'    => 'global',
		'priority' => 5,
		'tags'     => array( 'security', 'hardening' ),
		'code'     => "add_filter( 'xmlrpc_enabled', '__return_false' );",
		'active'   => true,
	)
);
assert_same( 'Disable XML-RPC', $imported_cs['title'], 'Code Snippets JSON name maps to title' );
assert_same( 'php', $imported_cs['meta']['language'], 'Code Snippets global scope maps to php' );
assert_same( 'everywhere', $imported_cs['meta']['scope'], 'Code Snippets global scope maps to everywhere' );
assert_same( '', $imported_cs['meta']['enabled'], 'Imported snippets always start disabled' );

// ---- 5. FileManager jailed security & full operations -----------------------
$tmp_base = sys_get_temp_dir() . '/alkamy-cfm-test-' . uniqid( '', true );
$jail_dir = $tmp_base . '/jail';
$outside  = $tmp_base . '/outside';
mkdir( $jail_dir, 0777, true );
mkdir( $outside, 0777, true );
file_put_contents( $outside . '/secret.txt', 'TOP_SECRET' );
symlink( $outside, $jail_dir . '/escape-link' );

FileManager::set_test_roots(
	array(
		array(
			'id'    => 'jail',
			'label' => 'Test Jail',
			'path'  => $jail_dir,
		),
	)
);

// Security jail checks
assert_true( is_wp_error( FileManager::resolve( 'unknown', '' ) ), 'Unknown root rejected' );
assert_true( is_wp_error( FileManager::resolve( 'jail', '../outside/secret.txt' ) ), 'Dot-dot traversal rejected' );
assert_true( is_wp_error( FileManager::resolve( 'jail', "bad\0path.txt" ) ), 'Null byte rejected' );
assert_true( is_wp_error( FileManager::resolve( 'jail', 'escape-link/secret.txt', true ) ), 'Symlink escape on read rejected' );
assert_true( is_wp_error( FileManager::resolve( 'jail', 'escape-link/newfile.txt', false ) ), 'Symlink escape on create rejected' );

// Create folder & file, read, write, syntax guard
$mk = FileManager::create_entry( 'jail', 'sub', 'dir' );
assert_true( ! is_wp_error( $mk ), 'Create subfolder succeeds' );

$cf = FileManager::create_entry( 'jail', 'sub/hello.php', 'file' );
assert_true( ! is_wp_error( $cf ), 'Create PHP file succeeds' );

$bad_write = FileManager::write_file( 'jail', 'sub/hello.php', "<?php\nfunction oops( {\n" );
assert_true( is_wp_error( $bad_write ) && 'fs_php_syntax_error' === $bad_write->get_error_code(), 'Invalid PHP write is blocked' );

$ok_write = FileManager::write_file( 'jail', 'sub/hello.php', "<?php\n// Alkamy marker\necho 'ok';\n" );
assert_true( ! is_wp_error( $ok_write ), 'Valid PHP write succeeds' );

$read = FileManager::read_file( 'jail', 'sub/hello.php' );
assert_true( ! is_wp_error( $read ) && str_contains( $read['content'], 'Alkamy marker' ), 'Read returns written content' );

// Sensitive file guard (wp-config.php)
$sens_blocked = FileManager::write_file( 'jail', 'wp-config.php', "<?php\n// test\n", false );
assert_true( is_wp_error( $sens_blocked ) && 'fs_sensitive_file' === $sens_blocked->get_error_code(), 'wp-config.php write requires explicit confirmation' );
$sens_confirmed = FileManager::write_file( 'jail', 'wp-config.php', "<?php\n// test\n", true );
assert_true( ! is_wp_error( $sens_confirmed ), 'wp-config.php write succeeds with explicit confirmation' );
$sens_del = FileManager::delete_entry( 'jail', 'wp-config.php' );
assert_true( is_wp_error( $sens_del ) && 'fs_refuse_sensitive' === $sens_del->get_error_code(), 'wp-config.php delete refused' );
$root_del = FileManager::delete_entry( 'jail', '' );
assert_true( is_wp_error( $root_del ) && 'fs_refuse_root' === $root_del->get_error_code(), 'Root delete refused' );

// List & recursive search (name + content)
$listing = FileManager::list_dir( 'jail', '' );
assert_true( ! is_wp_error( $listing ) && 'sub' === $listing['entries'][0]['name'] && 'dir' === $listing['entries'][0]['type'], 'Directories sort before files' );

$search_content = FileManager::search( 'jail', '', 'Alkamy marker', true );
assert_true( ! is_wp_error( $search_content ) && count( $search_content['results'] ) === 1 && 'content' === $search_content['results'][0]['match'], 'Recursive content search finds snippet match' );

// Copy, rename, chmod
$copy_ok = FileManager::copy_entry( 'jail', 'sub/hello.php', 'sub/hello-copy.php' );
assert_true( ! is_wp_error( $copy_ok ), 'File copy succeeds' );
$copy_self = FileManager::copy_entry( 'jail', 'sub', 'sub/inside' );
assert_true( is_wp_error( $copy_self ) && 'fs_recursive_copy' === $copy_self->get_error_code(), 'Recursive copy into self blocked' );
$move_ok = FileManager::move_entry( 'jail', 'sub/hello-copy.php', 'sub/renamed.php' );
assert_true( ! is_wp_error( $move_ok ), 'File rename succeeds' );
$chmod_bad = FileManager::chmod_entry( 'jail', 'sub/renamed.php', '999' );
assert_true( is_wp_error( $chmod_bad ) && 'fs_bad_mode' === $chmod_bad->get_error_code(), 'Non-octal chmod rejected' );
$chmod_ok = FileManager::chmod_entry( 'jail', 'sub/renamed.php', '644' );
assert_true( ! is_wp_error( $chmod_ok ), 'Valid octal chmod succeeds' );

// Archive, extract & zip-slip defense
if ( class_exists( '\ZipArchive' ) ) {
	$arch = FileManager::archive_entries( 'jail', array( 'sub' ), 'sub.zip' );
	assert_true( ! is_wp_error( $arch ) && is_file( $jail_dir . '/sub.zip' ), 'ZIP archive created' );
	$ext = FileManager::extract_archive( 'jail', 'sub.zip', 'extracted' );
	assert_true( ! is_wp_error( $ext ) && is_file( $jail_dir . '/extracted/sub/hello.php' ), 'ZIP archive extracted cleanly' );

	// Build a malicious zip-slip archive and verify rejection.
	$slip_zip = new \ZipArchive();
	$slip_zip->open( $jail_dir . '/evil.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
	$slip_zip->addFromString( '../pwned.txt', 'nope' );
	$slip_zip->close();
	$slip_res = FileManager::extract_archive( 'jail', 'evil.zip', 'slip-out' );
	assert_true( is_wp_error( $slip_res ) && 'fs_zip_slip' === $slip_res->get_error_code(), 'Zip-slip archive is blocked' );
}

// Cleanup temp test dir
FileManager::set_test_roots( null );
$clean_dir = static function ( string $path ) use ( &$clean_dir ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		@unlink( $path );
		return;
	}
	if ( is_dir( $path ) ) {
		foreach ( scandir( $path ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$clean_dir( $path . DIRECTORY_SEPARATOR . $item );
		}
		@rmdir( $path );
	}
};
$clean_dir( $tmp_base );

if ( ! defined( 'Alkamy\CodeAndFileManager\SLUG' ) ) {
	define( 'Alkamy\CodeAndFileManager\SLUG', 'alkamy-code-and-file-manager' );
}

// ---- 6. GitHubUpdater pure parsing & security invariants ---------------------
assert_same( '1.1.0', GitHubUpdater::normalize_version( 'v1.1.0' ), 'GitHub tag v1.1.0 normalizes cleanly' );
assert_same( '2.0.0-rc.1', GitHubUpdater::normalize_version( 'V2.0.0-rc.1' ), 'Prerelease tag normalizes cleanly' );
assert_same( null, GitHubUpdater::normalize_version( 'not-a-version' ), 'Invalid tag name rejected' );

$valid_release_json = array(
	'tag_name'     => 'v1.2.0',
	'draft'        => false,
	'prerelease'   => false,
	'html_url'     => 'https://github.com/alkamy-ltd/alkamy-code-and-file-manager/releases/tag/v1.2.0',
	'published_at' => '2026-12-25T08:00:00Z',
	'body'         => 'Release notes line 1',
	'assets'       => array(
		array(
			'name'                 => 'checksums.txt',
			'browser_download_url' => 'https://github.com/alkamy-ltd/alkamy-code-and-file-manager/releases/download/v1.2.0/checksums.txt',
		),
		array(
			'name'                 => 'alkamy-code-and-file-manager-1.2.0.zip',
			'browser_download_url' => 'https://github.com/alkamy-ltd/alkamy-code-and-file-manager/releases/download/v1.2.0/alkamy-code-and-file-manager-1.2.0.zip',
		),
	),
);
$parsed_release = GitHubUpdater::parse_release_payload( $valid_release_json );
assert_true( is_array( $parsed_release ), 'Valid GitHub release parses cleanly' );
assert_same( '1.2.0', $parsed_release['version'], 'Parsed release version matches' );
assert_same(
	'https://github.com/alkamy-ltd/alkamy-code-and-file-manager/releases/download/v1.2.0/alkamy-code-and-file-manager-1.2.0.zip',
	$parsed_release['package'],
	'Exact release ZIP asset selected'
);

$update_payload = GitHubUpdater::build_update_payload( $parsed_release, '1.1.0' );
assert_true( is_array( $update_payload ) && '1.2.0' === $update_payload['version'], 'Newer release returns update payload' );
assert_same( false, GitHubUpdater::build_update_payload( $parsed_release, '1.2.0' ), 'Equal version returns false' );
assert_same( false, GitHubUpdater::build_update_payload( $parsed_release, '1.3.0' ), 'Older remote version returns false' );

$draft_release = array_merge( $valid_release_json, array( 'draft' => true ) );
assert_same( null, GitHubUpdater::parse_release_payload( $draft_release ), 'Draft release is ignored' );

$pre_release = array_merge( $valid_release_json, array( 'prerelease' => true ) );
assert_same( null, GitHubUpdater::parse_release_payload( $pre_release ), 'Prerelease is ignored' );

$no_zip_release = array_merge( $valid_release_json, array( 'assets' => array() ) );
assert_same( null, GitHubUpdater::parse_release_payload( $no_zip_release ), 'Release without attached ZIP asset is ignored (never uses zipball)' );

$spoofed_zip_release = array_merge(
	$valid_release_json,
	array(
		'assets' => array(
			array(
				'name'                 => 'alkamy-code-and-file-manager-1.2.0.zip',
				'browser_download_url' => 'https://evil.example/alkamy-code-and-file-manager-1.2.0.zip',
			),
		),
	)
);
assert_same( null, GitHubUpdater::parse_release_payload( $spoofed_zip_release ), 'Asset URL outside alkamy-ltd repo is rejected' );

// ---- 7. LegacyCptAdapter pure mapping & safety invariants -------------------
assert_same( array( 101, 202, 303 ), LegacyCptAdapter::parse_id_list( '101, 202, 0, -5, abc, 202, 303' ), 'parse_id_list extracts unique positive IDs only' );
assert_same( array(), LegacyCptAdapter::parse_id_list( '' ), 'parse_id_list handles empty string' );

// Legacy CPT record with pages => null (coerces cleanly to sitewide '') and active enabled='on'.
$mapped_null_pages = LegacyCptAdapter::map_post_record(
	array(
		'ID'          => 101,
		'post_title'  => 'Sample Lead Listener',
		'post_name'   => 'sample-lead-listener',
		'post_status' => 'publish',
		'menu_order'  => 2,
	),
	array(
		'enabled'  => 'on',
		'position' => 'footer',
		'pages'    => null,
		'code'     => '<script>window.dataLayer = window.dataLayer || [];</script>',
	),
	'legacy-snippets'
);
assert_same( 'legacy-snippets:101', $mapped_null_pages['source_key'], 'Source key encodes source tag and CPT ID' );
assert_same( true, $mapped_null_pages['source_enabled'], 'Legacy enabled=on flagged as source_enabled' );
assert_same( '', $mapped_null_pages['meta']['pages'], 'Legacy pages=null coerces cleanly to sitewide empty string' );
assert_same( 'html', $mapped_null_pages['meta']['language'], 'Legacy record defaults to html for verbatim output' );
assert_same( 9999, $mapped_null_pages['meta']['priority'], 'Legacy footer snippet keeps priority 9999' );
assert_same( '', $mapped_null_pages['meta']['enabled'], 'Normalised preview stays disabled until build_target_meta' );

// Default import keeps snippet disabled; explicit preserve_enabled enables valid HTML record.
$meta_safe_default = LegacyCptAdapter::build_target_meta( $mapped_null_pages, false );
assert_same( '', $meta_safe_default['meta']['enabled'], 'build_target_meta disables by default' );
$meta_preserve = LegacyCptAdapter::build_target_meta( $mapped_null_pages, true );
assert_same( 'on', $meta_preserve['meta']['enabled'], 'build_target_meta enables valid record when preserve_enabled=true' );

// Mixed <link> + <style> header record preserves verbatim html output and normalised CSV page IDs.
$mapped_header = LegacyCptAdapter::map_post_record(
	array(
		'ID'          => 102,
		'post_title'  => 'Sample Preload Header',
		'post_name'   => 'sample-preload-header',
		'post_status' => 'publish',
		'menu_order'  => 0,
	),
	array(
		'enabled'  => 'on',
		'position' => 'header',
		'pages'    => '501, 502',
		'code'     => '<link rel="preload" as="font" href="https://example.com/font.woff2"><style>.hero{min-height:100svh}</style>',
	),
	'legacy-snippets'
);
assert_same( '501,502', $mapped_header['meta']['pages'], 'Valid CSV page IDs normalised cleanly' );
assert_same( 99, $mapped_header['meta']['priority'], 'Legacy header snippet keeps priority 99' );
assert_same( 'html', $mapped_header['meta']['language'], 'Mixed link+style snippet stays html' );

// Malformed page restriction clears pages AND refuses auto-enable even with preserve_enabled=true.
$mapped_bad_pages = LegacyCptAdapter::map_post_record(
	array(
		'ID'          => 103,
		'post_title'  => 'Malformed Pages Snippet',
		'post_status' => 'publish',
	),
	array(
		'enabled'  => 'on',
		'position' => 'footer',
		'pages'    => 'abc, 0',
		'code'     => '<script>console.log(1);</script>',
	),
	'legacy-snippets'
);
assert_true( $mapped_bad_pages['pages_invalid'], 'Malformed legacy pages flagged' );
assert_same( '', $mapped_bad_pages['meta']['pages'], 'Malformed legacy pages cleared' );
$bad_pages_built = LegacyCptAdapter::build_target_meta( $mapped_bad_pages, true );
assert_same( '', $bad_pages_built['meta']['enabled'], 'Malformed pages snippet forced disabled even with preserve_enabled=true' );

// Invalid PHP snippet forced disabled even with preserve_enabled=true.
$mapped_bad_php = LegacyCptAdapter::map_post_record(
	array(
		'ID'          => 104,
		'post_title'  => 'Broken PHP Snippet',
		'post_status' => 'publish',
	),
	array(
		'enabled'  => 'on',
		'language' => 'php',
		'scope'    => 'everywhere',
		'code'     => "function broken( {\n",
	),
	'legacy-snippets'
);
$bad_php_built = LegacyCptAdapter::build_target_meta( $mapped_bad_php, true );
assert_same( '', $bad_php_built['meta']['enabled'], 'Broken PHP snippet forced disabled even with preserve_enabled=true' );

// Legacy option row fallback.
$mapped_opt = LegacyCptAdapter::map_option_row(
	array(
		'enabled'     => false,
		'position'    => 'header',
		'pages'       => '',
		'description' => 'Sample Legacy Tag',
		'code'        => '<!-- G-XXXXXXXXXX -->',
	),
	4,
	'legacy_code_options'
);
assert_same( 'legacy_code_options:4', $mapped_opt['source_key'], 'Option fallback encodes option key and row index' );
assert_same( 'Sample Legacy Tag', $mapped_opt['title'], 'Option fallback uses description as title' );
assert_same( false, $mapped_opt['source_enabled'], 'Disabled option row maps source_enabled=false' );

// Selection & filtering logic (ids, exclude_ids, include_disabled, auto-draft, empty_code).
assert_same( false, LegacyCptAdapter::should_include_record( $mapped_opt, array() )['include'], 'Disabled record skipped by default' );
assert_same( 'disabled_in_source', LegacyCptAdapter::should_include_record( $mapped_opt, array() )['reason'], 'Disabled skip reason is explicit' );
assert_same( true, LegacyCptAdapter::should_include_record( $mapped_opt, array( 'include_disabled' => true ) )['include'], 'Disabled record included when requested' );
assert_same( false, LegacyCptAdapter::should_include_record( $mapped_header, array( 'ids' => array( 101 ) ) )['include'], 'Unselected ID skipped' );
assert_same( true, LegacyCptAdapter::should_include_record( $mapped_header, array( 'ids' => array( 102 ) ) )['include'], 'Selected ID included' );
assert_same( false, LegacyCptAdapter::should_include_record( $mapped_header, array( 'exclude_ids' => array( 102 ) ) )['include'], 'Excluded ID skipped' );
$auto_draft = LegacyCptAdapter::map_post_record(
	array(
		'ID'          => 105,
		'post_title'  => 'Auto Draft',
		'post_status' => 'auto-draft',
	),
	array(),
	'legacy-snippets'
);
assert_same( false, LegacyCptAdapter::should_include_record( $auto_draft, array( 'include_disabled' => true ) )['include'], 'Empty auto-draft skipped' );

echo sprintf( "Alkamy Code and File Manager unit tests: %d passed, %d failed.\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
