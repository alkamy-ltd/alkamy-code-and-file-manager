<?php
/**
 * Safe, zero-execution PHP syntax validator using PHP's native tokenizer/parser.
 *
 * @package Alkamy\CodeAndFileManager
 */

declare(strict_types=1);

namespace Alkamy\CodeAndFileManager;

/**
 * Validates PHP snippet and file source code before saving or activating.
 */
final class PhpValidator {

	/**
	 * Strip an optional leading <?php opening tag from snippet code so it can
	 * be safely wrapped in a single canonical file header when materialised.
	 *
	 * @param string $code Raw snippet code.
	 * @return string Tag-free PHP body.
	 */
	public static function strip_opening_tag( string $code ): string {
		$code = str_replace( array( "\r\n", "\r" ), "\n", $code );
		$code = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $code );
		$code = (string) preg_replace( '/^\s*<\?(?:php)?(?:\s+|$)/i', '', $code, 1 );
		return $code;
	}

	/**
	 * Validate PHP code without executing it.
	 *
	 * Uses token_get_all(..., TOKEN_PARSE) which invokes PHP's real parser and
	 * throws \ParseError on syntax errors without running any code or spawning
	 * subprocesses.
	 *
	 * @param string $code         PHP source code.
	 * @param bool   $is_full_file True when validating a full .php file (may already have <?php).
	 * @return array{valid:bool,message:string,line:int}
	 */
	public static function validate( string $code, bool $is_full_file = false ): array {
		$normalized = str_replace( array( "\r\n", "\r" ), "\n", $code );
		$normalized = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $normalized );

		if ( '' === trim( $normalized ) ) {
			return array(
				'valid'   => true,
				'message' => '',
				'line'    => 0,
			);
		}

		$line_offset = 0;
		if ( $is_full_file ) {
			$source = $normalized;
		} else {
			$stripped = self::strip_opening_tag( $normalized );
			if ( '' === trim( $stripped ) ) {
				return array(
					'valid'   => true,
					'message' => '',
					'line'    => 0,
				);
			}
			// Add 1 header line so line numbers map cleanly back to user lines.
			$source      = "<?php\n" . $stripped . "\n";
			$line_offset = 1;
		}

		try {
			$tokens = \token_get_all( $source, TOKEN_PARSE );
		} catch ( \ParseError $error ) {
			$line = max( 1, $error->getLine() - $line_offset );
			return array(
				'valid'   => false,
				'message' => $error->getMessage(),
				'line'    => $line,
			);
		} catch ( \Throwable $error ) {
			return array(
				'valid'   => false,
				'message' => $error->getMessage(),
				'line'    => 1,
			);
		}

		// Secondary structural balance check for unmatched delimiters that
		// token_get_all may accept only in partial contexts.
		$balance = self::check_brace_balance( $tokens, $line_offset );
		if ( ! $balance['valid'] ) {
			return $balance;
		}

		return array(
			'valid'   => true,
			'message' => '',
			'line'    => 0,
		);
	}

	/**
	 * Verify balanced {}, (), [] delimiters across parsed PHP tokens.
	 *
	 * @param array<int, mixed> $tokens      Tokens from token_get_all().
	 * @param int               $line_offset Line offset to subtract.
	 * @return array{valid:bool,message:string,line:int}
	 */
	private static function check_brace_balance( array $tokens, int $line_offset ): array {
		$stack        = array();
		$current_line = 1;
		$pairs        = array(
			'{' => '}',
			'(' => ')',
			'[' => ']',
		);
		$closers      = array(
			'}' => '{',
			')' => '(',
			']' => '[',
		);

		foreach ( $tokens as $token ) {
			if ( is_array( $token ) ) {
				$id           = $token[0];
				$text         = $token[1];
				$current_line = (int) $token[2];

				// ${var} and {$var} open a curly scope via T_CURLY_OPEN or T_DOLLAR_OPEN_CURLY_BRACES.
				if ( T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
					$stack[] = array( '{', $current_line );
				} elseif ( str_contains( $text, "\n" ) ) {
					$current_line += substr_count( $text, "\n" );
				}
				continue;
			}

			if ( isset( $pairs[ $token ] ) ) {
				$stack[] = array( $token, $current_line );
			} elseif ( isset( $closers[ $token ] ) ) {
				if ( empty( $stack ) ) {
					return array(
						'valid'   => false,
						'message' => sprintf( 'Unexpected closing "%s".', $token ),
						'line'    => max( 1, $current_line - $line_offset ),
					);
				}
				$last = array_pop( $stack );
				if ( $last[0] !== $closers[ $token ] ) {
					return array(
						'valid'   => false,
						'message' => sprintf( 'Mismatched "%s" (expected "%s").', $token, $pairs[ $last[0] ] ),
						'line'    => max( 1, $current_line - $line_offset ),
					);
				}
			}
		}

		if ( ! empty( $stack ) ) {
			$unclosed = array_pop( $stack );
			return array(
				'valid'   => false,
				'message' => sprintf( 'Unclosed "%s".', $unclosed[0] ),
				'line'    => max( 1, (int) $unclosed[1] - $line_offset ),
			);
		}

		return array(
			'valid'   => true,
			'message' => '',
			'line'    => 0,
		);
	}
}
