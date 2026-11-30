<?php
/**
 * CSS parsing into comparable rules.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Vendor\Sabberworm\CSS\CSSList\AtRuleBlockList;
use Strata\Vendor\Sabberworm\CSS\CSSList\CSSList;
use Strata\Vendor\Sabberworm\CSS\OutputFormat;
use Strata\Vendor\Sabberworm\CSS\Parser;
use Strata\Vendor\Sabberworm\CSS\Renderable;
use Strata\Vendor\Sabberworm\CSS\RuleSet\DeclarationBlock;
use Strata\Vendor\Sabberworm\CSS\Settings;
use Strata\Domain\CssRule;

/**
 * Parses CSS leniently into one CssRule per selector and declaration, and reports syntax errors from a strict pass.
 * Each rule and error also carries the lines to delete to remove it (see CssStructure).
 */
class CssAnalyzer {
	const MAX_BYTES = 1048576;

	/** @var CssStructure|null Block boundaries of the CSS being walked. */
	private $structure = null;

	/** @var array<int,int[]> Rule blocks not yet matched, by the line their selector starts on. */
	private $queues = array();

	/**
	 * The CSS as the strict check reads it: valid CSS the parser refuses is written in a form it accepts, so it
	 * is not reported as a syntax error (and its rule is not offered for deletion). Only the check reads this
	 * copy; the rules are read from the CSS as written. No line break is added or removed, so an error after one
	 * of these still names its own line.
	 *
	 * - A keyframe step with a decimal (`33.3% {`).
	 * - A custom property with an empty value (`--tw-pan-x: ;`, which Tailwind writes).
	 * - var() with an empty fallback (`var(--tw-ring-inset,)`).
	 * - A relative color (`rgb(from var(--c) r g b / 50%)`): the value from there to its end is read as a name.
	 *
	 * @param string $css CSS.
	 */
	private static function readable( string $css ): string {
		$out = preg_replace(
			array(
				'/(?<![\w.%-])(\d*)\.(\d+)%(?=\s*[,{])/',
				'/(--[\w-]+\s*:)([ \t]*)(?=[;}])/',
				'/(\bvar\(\s*--[\w-]+\s*,)(\s*\))/i',
			),
			array( '${1}0${2}%', '${1}0${2}', '${1}0${2}' ),
			$css
		);
		if ( ! is_string( $out ) ) {
			return $css;
		}
		$out = preg_replace_callback(
			'/\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\(\s*from\s[^;{}]*/i',
			static function ( array $m ): string {
				return 'red' . str_repeat( "\n", substr_count( $m[0], "\n" ) );
			},
			$out
		);
		return is_string( $out ) ? $out : $css;
	}

	/**
	 * Parses CSS.
	 *
	 * CSS that is only the first part of a longer source ($cut) is read up to its last complete top-level
	 * block. Its end is not a syntax error of the source, so no error is reported, and no rule or declaration
	 * gets lines to delete: nothing is offered for removal in code that was not read to the end.
	 *
	 * @param string $css    CSS.
	 * @param string $source Code unit id.
	 * @param bool   $cut    Whether the CSS is the first part of a longer source.
	 * @return array{rules: CssRule[], errors: array<int,array{message:string,line:int,start_line?:int,end_line?:int}>, important_ratio: float, declarations: int}
	 */
	public function parse( string $css, string $source, bool $cut = false ): array {
		$out = array(
			'rules'           => array(),
			'errors'          => array(),
			'important_ratio' => 0.0,
			'declarations'    => 0,
		);
		if ( '' === trim( $css ) ) {
			return $out;
		}
		if ( strlen( $css ) > self::MAX_BYTES ) {
			$out['errors'][] = array(
				'message' => 'File too large to analyze',
				'line'    => 0,
			);
			return $out;
		}
		if ( 0 === strncmp( $css, "\xEF\xBB\xBF", 3 ) ) {
			// A byte order mark is not part of the first statement: left in, "@media" after it reads as a
			// selector, and the rules inside as nested. Three spaces keep every offset and line.
			$css = '   ' . substr( $css, 3 );
		}
		$structure = new CssStructure( $css );
		if ( $cut ) {
			$css = substr( $css, 0, $structure->closed_length() );
			if ( '' === trim( $css ) ) {
				return $out;
			}
			$structure = new CssStructure( $css );
		}
		// Native nesting (blocks inside a style rule, every block closed) is valid CSS the parser cannot read.
		// The nested blocks are blanked, lines kept: what is outside them is parsed and checked as written, and
		// the rules inside them are left out. A block left open is a missing brace instead, and stays an error.
		// With a block left open the block structure cannot be trusted: a rule may run into the rules after it,
		// or what looks like one rule may be two. The error is reported, and nothing in the unit gets lines.
		// A declaration whose value holds a brace that is no block (a brace in an unquoted url(), a custom
		// property whose value is a block) is valid CSS the parser cannot read either, and it loses the
		// declarations after it. It is blanked in the same way, and the rule it is in is treated as a rule that
		// holds nested rules: more than what was read, so never a copy of another rule and never offered whole.
		$unsafe = $structure->any_open();
		$nested = $unsafe ? array() : $structure->nested();
		$values = $unsafe ? array() : $structure->unread_values();
		if ( array() !== $nested || array() !== $values ) {
			$structure = $structure->without( $nested, $values );
			$css       = $structure->css();
		}
		try {
			if ( ! $cut ) {
				( new Parser( self::readable( $css ), Settings::create()->withMultibyteSupport( true )->beStrict() ) )->parse();
			}
		} catch ( \Throwable $e ) {
			$line            = method_exists( $e, 'getLineNo' ) ? (int) $e->getLineNo() : ( method_exists( $e, 'getLineNumber' ) ? (int) $e->getLineNumber() : 0 );
			$out['errors'][] = array(
				'message' => $e->getMessage(),
				'line'    => $line,
			);
		}
		foreach ( $out['errors'] as $i => $error ) {
			$rule = $error['line'] > 0 ? $structure->rule_at_line( (int) $error['line'] ) : -1;
			// No lines when the rule is nested in, or left open around, other rules: it is a missing brace, and deleting
			// would take valid code. None either for a rule that holds nested rules (rule_lines() gives none).
			if ( ! $unsafe && $rule >= 0 && $structure->deletable( $rule ) ) {
				list( $start, $end ) = $structure->rule_lines( $rule );
				if ( $start > 0 ) {
					$out['errors'][ $i ] += array(
						'start_line' => $start,
						'end_line'   => $end,
					);
				}
			}
		}
		try {
			$doc = ( new Parser( $css, Settings::create()->withMultibyteSupport( true ) ) )->parse();
		} catch ( \Throwable $e ) {
			return $out;
		}
		$important = 0;
		$queues    = array();
		foreach ( $structure->nodes() as $i => $node ) {
			if ( ! $node['at'] ) {
				$queues[ $structure->line( $i ) ][] = $i;
			}
		}
		// Without the structure no rule is matched to a block, so none gets lines.
		$this->structure = $cut || $unsafe ? null : $structure;
		$this->queues    = $cut || $unsafe ? array() : $queues;
		$this->walk( $doc, '', $source, $out['rules'], $important, $out['declarations'] );
		$this->structure        = null;
		$this->queues           = array();
		$out['important_ratio'] = $out['declarations'] > 0 ? round( $important / $out['declarations'], 4 ) : 0.0;
		return $out;
	}

	/**
	 * Walks a list, tracking the enclosing media query.
	 *
	 * @param CSSList   $list         List.
	 * @param string    $media        Media text.
	 * @param string    $source       Source.
	 * @param CssRule[] $rules        Output rules.
	 * @param int       $important    Important counter.
	 * @param int       $declarations Declaration counter.
	 */
	private function walk( CSSList $list, string $media, string $source, array &$rules, int &$important, int &$declarations ): void {
		$format = OutputFormat::createCompact();
		foreach ( $list->getContents() as $item ) {
			if ( $item instanceof AtRuleBlockList ) {
				$name = strtolower( $item->atRuleName() );
				if ( in_array( $name, array( 'media', 'supports', 'layer', 'container' ), true ) ) {
					$scope = trim( ( 'media' === $name ? '' : '@' . $name . ' ' ) . $item->atRuleArgs() );
					$this->walk( $item, trim( $media . ' ' . $scope ), $source, $rules, $important, $declarations );
				}
				continue;
			}
			if ( ! $item instanceof DeclarationBlock ) {
				continue;
			}
			$selectors = array();
			foreach ( $item->getSelectors() as $sel ) {
				$selectors[] = trim( is_object( $sel ) ? $sel->getSelector() : (string) $sel );
			}
			// The scanned block this rule is: the next one not yet matched that starts on the same line.
			$rule_line = (int) $item->getLineNumber();
			$node      = null;
			if ( isset( $this->queues[ $rule_line ] ) && array() !== $this->queues[ $rule_line ] ) {
				$node = array_shift( $this->queues[ $rule_line ] );
			}
			// A rule that holds nested rules never offers its whole block: deleting it would take them too.
			$nested = null !== $node && null !== $this->structure && $this->structure->holds_hidden( $node );
			$whole  = null === $node || null === $this->structure ? array( 0, 0 ) : $this->structure->rule_lines( $node );
			$decls  = array();
			$cursor = 0;
			foreach ( $item->getDeclarations() as $decl ) {
				++$declarations;
				if ( $decl->getIsImportant() ) {
					++$important;
				}
				$value = $decl->getValue();
				$name  = strtolower( $decl->getPropertyName() );
				$line  = (int) $decl->getLineNumber();
				$own   = array( 0, 0 );
				if ( null !== $node && null !== $this->structure ) {
					$found = $this->structure->nodes()[ $node ]['decls'];
					$count = count( $found );
					for ( $k = $cursor; $k < $count; $k++ ) {
						if ( $found[ $k ][2] === $name && $this->structure->decl_line( $node, $k ) === $line ) {
							$own    = $this->structure->decl_lines( $node, $k );
							$cursor = $k + 1;
							break;
						}
					}
				}
				$decls[] = array( $name, trim( $value instanceof Renderable ? $value->render( $format ) : (string) $value ), $decl->getIsImportant(), $line, $own );
			}
			foreach ( $selectors as $selector ) {
				$spec = Specificity::of( $selector );
				foreach ( $decls as $d ) {
					$rule               = new CssRule( $selector, $d[0], $d[1], $d[2], $spec, $media, $d[3], $source );
					$rule->block_start  = $whole[0];
					$rule->block_end    = $whole[1];
					$rule->decl_start   = $d[4][0];
					$rule->decl_end     = $d[4][1];
					$rule->rule_line    = $rule_line;
					$rule->selectors    = count( $selectors );
					$rule->declarations = count( $decls );
					$rule->nested       = $nested;
					$rules[]            = $rule;
				}
			}
		}
	}
}
