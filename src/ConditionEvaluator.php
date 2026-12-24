<?php
/**
 * Conditional logic validator and runtime evaluator for Code Manager snippets.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

/**
 * Evaluates structured conditional logic rules against a WordPress request context.
 */
final class ConditionEvaluator {

	public const VALID_MATCH = array( 'all', 'any' );

	/**
	 * Allowed operators per rule type.
	 *
	 * @var array<string, array<int, string>>
	 */
	public const RULE_OPERATORS = array(
		'page_ids'       => array( 'is', 'is_not' ),
		'post_type'      => array( 'is', 'is_not' ),
		'url_path'       => array( 'contains', 'not_contains', 'starts_with', 'equals', 'regex' ),
		'wc_page'        => array( 'is', 'is_not' ),
		'user_logged_in' => array( 'is' ),
		'user_role'      => array( 'is', 'is_not' ),
		'device'         => array( 'is' ),
		'schedule'       => array( 'after', 'before' ),
	);

	public const WC_PAGES = array(
		'shop',
		'product',
		'cart',
		'checkout',
		'account',
		'order_received',
	);

	/**
	 * Return the default empty condition group.
	 *
	 * @return array{match:string,rules:array<int,array{type:string,operator:string,value:string}>}
	 */
	public static function empty_conditions(): array {
		return array(
			'match' => 'all',
			'rules' => array(),
		);
	}

	/**
	 * Validate and normalise raw condition input.
	 *
	 * @param mixed $raw Raw condition payload.
	 * @return array{match:string,rules:array<int,array{type:string,operator:string,value:string}>}|\WP_Error
	 */
	public static function sanitize( $raw ) {
		if ( null === $raw || '' === $raw || array() === $raw ) {
			return self::empty_conditions();
		}

		if ( ! is_array( $raw ) ) {
			return self::error( 'alkamy_cfm_invalid_conditions', 'Conditions must be an object with match and rules.' );
		}

		$match = (string) ( $raw['match'] ?? 'all' );
		if ( ! in_array( $match, self::VALID_MATCH, true ) ) {
			return self::error( 'alkamy_cfm_invalid_condition_match', 'Condition match mode must be "all" or "any".' );
		}

		$raw_rules = $raw['rules'] ?? array();
		if ( ! is_array( $raw_rules ) ) {
			return self::error( 'alkamy_cfm_invalid_condition_rules', 'Condition rules must be a list.' );
		}

		$rules = array();
		foreach ( $raw_rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_rule', 'Each condition rule must be an object.' );
			}

			$type     = trim( (string) ( $rule['type'] ?? '' ) );
			$operator = trim( (string) ( $rule['operator'] ?? '' ) );
			$value    = trim( (string) ( $rule['value'] ?? '' ) );

			if ( ! isset( self::RULE_OPERATORS[ $type ] ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_type', sprintf( 'Unsupported condition type "%s".', $type ) );
			}

			if ( ! in_array( $operator, self::RULE_OPERATORS[ $type ], true ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_operator', sprintf( 'Unsupported operator "%s" for "%s".', $operator, $type ) );
			}

			if ( '' === $value ) {
				return self::error( 'alkamy_cfm_empty_condition_value', sprintf( 'Enter a value for the "%s" condition.', $type ) );
			}

			if ( 'page_ids' === $type && null === Runner::parse_page_ids( $value ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_page_ids', 'Page IDs condition must contain comma-separated positive integers.' );
			}

			if ( 'wc_page' === $type && ! in_array( $value, self::WC_PAGES, true ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_wc_page', 'Choose a valid WooCommerce page target.' );
			}

			if ( 'user_logged_in' === $type && ! in_array( $value, array( 'yes', 'no' ), true ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_logged_in', 'Logged-in condition value must be "yes" or "no".' );
			}

			if ( 'device' === $type && ! in_array( $value, array( 'mobile', 'desktop' ), true ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_device', 'Device condition value must be "mobile" or "desktop".' );
			}

			if ( 'url_path' === $type && 'regex' === $operator ) {
				$pattern = self::build_regex( $value );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Validate user-supplied regex safely.
				if ( false === @preg_match( $pattern, '' ) ) {
					return self::error( 'alkamy_cfm_invalid_condition_regex', 'URL path regex is invalid.' );
				}
			}

			if ( 'schedule' === $type && false === strtotime( $value ) ) {
				return self::error( 'alkamy_cfm_invalid_condition_schedule', 'Schedule date/time must be a valid ISO date/time (UTC).' );
			}

			$rules[] = array(
				'type'     => $type,
				'operator' => $operator,
				'value'    => $value,
			);
		}

		return array(
			'match' => $match,
			'rules' => $rules,
		);
	}

	/**
	 * Evaluate a condition group against an explicit request context.
	 *
	 * @param array<string, mixed> $conditions Normalised condition structure.
	 * @param array<string, mixed> $context    Request context array.
	 */
	public static function evaluate( array $conditions, array $context ): bool {
		$rules = $conditions['rules'] ?? array();
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return true;
		}

		$match = ( 'any' === ( $conditions['match'] ?? 'all' ) ) ? 'any' : 'all';

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$passed = self::evaluate_rule( $rule, $context );
			if ( 'any' === $match && $passed ) {
				return true;
			}
			if ( 'all' === $match && ! $passed ) {
				return false;
			}
		}

		return 'all' === $match;
	}

	/**
	 * Build the live WordPress / WooCommerce request context for runtime evaluation.
	 *
	 * @return array<string, mixed>
	 */
	public static function build_wp_context(): array {
		$request_uri = '';
		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			$request_uri = wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed via wp_parse_url below.
		}
		$parsed_path = function_exists( 'wp_parse_url' )
			? (string) wp_parse_url( $request_uri, PHP_URL_PATH )
			: (string) parse_url( $request_uri, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url

		$user_roles   = array();
		$is_logged_in = function_exists( 'is_user_logged_in' ) && is_user_logged_in();
		if ( $is_logged_in && function_exists( 'wp_get_current_user' ) ) {
			$user = wp_get_current_user();
			if ( $user && is_array( $user->roles ) ) {
				$user_roles = array_values( $user->roles );
			}
		}

		$wc_pages = array();
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			$wc_pages[] = 'shop';
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			$wc_pages[] = 'product';
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			$wc_pages[] = 'cart';
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			$wc_pages[] = 'checkout';
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			$wc_pages[] = 'account';
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			$wc_pages[] = 'order_received';
		}

		$queried_id  = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		$is_singular = function_exists( 'is_singular' ) && is_singular();
		$post_type   = '';
		if ( $is_singular && function_exists( 'get_post_type' ) ) {
			$pt        = get_post_type( $queried_id );
			$post_type = is_string( $pt ) ? $pt : '';
		} elseif ( function_exists( 'get_post_type' ) ) {
			$pt        = get_post_type();
			$post_type = is_string( $pt ) ? $pt : '';
		}

		return array(
			'queried_id'   => $queried_id,
			'is_singular'  => $is_singular,
			'post_type'    => $post_type,
			'url_path'     => '' !== $parsed_path ? $parsed_path : '/',
			'wc_pages'     => $wc_pages,
			'is_logged_in' => $is_logged_in,
			'user_roles'   => $user_roles,
			'is_mobile'    => function_exists( 'wp_is_mobile' ) && wp_is_mobile(),
			'now_gmt'      => time(),
		);
	}

	/**
	 * Evaluate one condition rule.
	 *
	 * @param array<string, mixed> $rule    Rule definition.
	 * @param array<string, mixed> $context Request context.
	 */
	private static function evaluate_rule( array $rule, array $context ): bool {
		$type     = (string) ( $rule['type'] ?? '' );
		$operator = (string) ( $rule['operator'] ?? '' );
		$value    = (string) ( $rule['value'] ?? '' );

		switch ( $type ) {
			case 'page_ids':
				$ids        = Runner::parse_page_ids( $value );
				$queried_id = (int) ( $context['queried_id'] ?? 0 );
				$singular   = ! empty( $context['is_singular'] );
				$matched    = $singular && is_array( $ids ) && in_array( $queried_id, $ids, true );
				return 'is_not' === $operator ? ! $matched : $matched;

			case 'post_type':
				$current = (string) ( $context['post_type'] ?? '' );
				$targets = array_filter( array_map( 'trim', explode( ',', $value ) ) );
				$matched = '' !== $current && in_array( $current, $targets, true );
				return 'is_not' === $operator ? ! $matched : $matched;

			case 'url_path':
				$path = (string) ( $context['url_path'] ?? '/' );
				switch ( $operator ) {
					case 'contains':
						return str_contains( $path, $value );
					case 'not_contains':
						return ! str_contains( $path, $value );
					case 'starts_with':
						return str_starts_with( $path, $value );
					case 'equals':
						return rtrim( $path, '/' ) === rtrim( $value, '/' );
					case 'regex':
						$pattern = self::build_regex( $value );
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Validated on save.
						return 1 === @preg_match( $pattern, $path );
				}
				return false;

			case 'wc_page':
				$active  = is_array( $context['wc_pages'] ?? null ) ? $context['wc_pages'] : array();
				$matched = in_array( $value, $active, true );
				return 'is_not' === $operator ? ! $matched : $matched;

			case 'user_logged_in':
				$logged_in = ! empty( $context['is_logged_in'] );
				return 'yes' === $value ? $logged_in : ! $logged_in;

			case 'user_role':
				$roles   = is_array( $context['user_roles'] ?? null ) ? $context['user_roles'] : array();
				$targets = array_filter( array_map( 'trim', explode( ',', $value ) ) );
				$matched = ! empty( array_intersect( $roles, $targets ) );
				return 'is_not' === $operator ? ! $matched : $matched;

			case 'device':
				$is_mobile = ! empty( $context['is_mobile'] );
				return 'mobile' === $value ? $is_mobile : ! $is_mobile;

			case 'schedule':
				$ts  = strtotime( $value );
				$now = (int) ( $context['now_gmt'] ?? time() );
				if ( false === $ts ) {
					return false;
				}
				return 'after' === $operator ? $now >= $ts : $now <= $ts;
		}

		return true;
	}

	/**
	 * Wrap a user pattern into a PCRE regex safely.
	 *
	 * @param string $raw Raw regex string.
	 */
	private static function build_regex( string $raw ): string {
		$escaped = str_replace( '~', '\\~', $raw );
		return '~' . $escaped . '~i';
	}

	/**
	 * Build a WP_Error with HTTP 400 status (or fallback in standalone unit tests).
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @return \WP_Error
	 */
	private static function error( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
