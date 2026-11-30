<?php
/**
 * AST-based PHP facts extractor. Parses code, never runs it.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Vendor\PhpParser\Error;
use Strata\Vendor\PhpParser\NodeTraverser;
use Strata\Vendor\PhpParser\NodeVisitor\NameResolver;
use Strata\Vendor\PhpParser\Parser;
use Strata\Vendor\PhpParser\ParserFactory;
use Strata\Vendor\PhpParser\PhpVersion;
use Strata\Domain\PhpFacts;

/**
 * Extracts hooks, definitions, enqueues, calls and risky constructs from PHP source.
 */
final class PhpAnalyzer {
	const MAX_BYTES = 1048576;

	/** @var int */
	private $php_version;

	/**
	 * @param int $php_version PHP_VERSION_ID of the PHP the site runs.
	 */
	public function __construct( int $php_version = PHP_VERSION_ID ) {
		$this->php_version = $php_version;
	}

	/**
	 * The PHP version the code is parsed as.
	 */
	public function php_version(): int {
		return $this->php_version;
	}

	/**
	 * Analyzes a piece of PHP. A snippet (not a file) without an opening tag is treated as PHP (snippet plugins store it that way).
	 *
	 * @param string $code    Source.
	 * @param bool   $is_file Whether the source is a whole PHP file (parsed as written) rather than a snippet.
	 */
	public function analyze( string $code, bool $is_file = false ): PhpFacts {
		$facts = new PhpFacts();
		if ( strlen( $code ) > self::MAX_BYTES ) {
			$facts->parse_error = array(
				'message' => 'File too large to analyze',
				'line'    => 0,
			);
			return $facts;
		}

		// A UTF-8 byte order mark is not code.
		if ( 0 === strncmp( $code, "\xEF\xBB\xBF", 3 ) ) {
			$code = substr( $code, 3 );
		}
		$offset = 0;
		// A file is parsed as written (it may start with HTML). A snippet is stored without an open tag, and
		// may close and reopen PHP later, so it gets one unless it already starts with one.
		if ( ! $is_file && 0 !== strpos( ltrim( $code ), '<?' ) ) {
			$code   = "<?php\n" . $code;
			$offset = 1;
		}

		$v      = $this->php_version;
		$parser = $this->parser_for( $v );
		try {
			$ast = $parser->parse( $code );
		} catch ( Error $e ) {
			$facts->parse_error = array(
				'message' => $e->getRawMessage(),
				'line'    => max( 1, $e->getStartLine() - $offset ),
			);
			if ( $v >= 80000 && $this->parses( $this->parser_for( 70400 ), $code ) ) {
				$facts->parse_error['older_php'] = true;
			}
			return $facts;
		}
		if ( null === $ast ) {
			return $facts;
		}

		$removed_line = 0;
		if ( $v < 80000 ) {
			try {
				$this->parser_for( 80000 )->parse( $code );
			} catch ( Error $e ) {
				$removed_line = max( 1, $e->getStartLine() - $offset );
			}
		}

		$visitor   = new PhpFactsVisitor( $offset, $parser->getTokens(), $code );
		$traverser = new NodeTraverser();
		// Names are resolved first, so Theme\Admin\Settings and Theme\Front\Settings stay two classes. The
		// nodes keep the names as written; the full names are added alongside.
		$traverser->addVisitor(
			new NameResolver(
				null,
				array(
					'preserveOriginalNames' => true,
					'replaceNodes'          => false,
				)
			)
		);
		$traverser->addVisitor( $visitor );
		$traverser->traverse( $ast );
		$facts = $visitor->facts();
		if ( $removed_line > 0 ) {
			$facts->compat[] = array(
				'check' => 'removed-syntax',
				'line'  => $removed_line,
				'name'  => '',
			);
		}
		return $facts;
	}

	/**
	 * A fresh parser for a PHP version id.
	 *
	 * @param int $v PHP_VERSION_ID.
	 */
	private function parser_for( int $v ): Parser {
		return ( new ParserFactory() )->createForVersion( PhpVersion::fromComponents( intdiv( $v, 10000 ), intdiv( $v % 10000, 100 ) ) );
	}

	/**
	 * Whether the parser accepts the code.
	 *
	 * @param Parser $parser Parser.
	 * @param string $code   Source.
	 */
	private function parses( Parser $parser, string $code ): bool {
		try {
			$parser->parse( $code );
			return true;
		} catch ( Error $e ) {
			return false;
		}
	}
}
