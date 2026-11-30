<?php
/**
 * AST visitor used by PhpAnalyzer.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Vendor\PhpParser\Node;
use Strata\Vendor\PhpParser\Node\Expr;
use Strata\Vendor\PhpParser\Node\Scalar;
use Strata\Vendor\PhpParser\Node\Stmt;
use Strata\Vendor\PhpParser\NodeVisitorAbstract;
use Strata\Domain\PhpFacts;

/**
 * Collects facts while walking the AST. Each fact also records `start_line` and `end_line`: the lines to
 * delete to remove the whole statement or definition it comes from (0 when other code shares those lines).
 *
 * @internal
 */
final class PhpFactsVisitor extends NodeVisitorAbstract {
	const RETURN_HELPERS = array(
		'__return_false'        => 'false',
		'__return_true'         => 'true',
		'__return_zero'         => '0',
		'__return_null'         => 'null',
		'__return_empty_string' => '',
		'__return_empty_array'  => '[]',
	);

	/** @var int */
	private $offset;
	/** @var PhpFacts */
	private $facts;
	/** @var array<int, string[]> Stack of guarded names per enclosing if. */
	private $guards = array();
	/** @var array<int, array{names:string[],version:int}> Guards for the node being walked, from idioms other than an if condition. */
	private $scope_guards = array();
	/** @var array<int, array<int, array{names:string[],version:int}>> Guards to apply when a node (by object id) is entered. */
	private $pending = array();
	/** @var array<int, string[]> Lowercase class names known to be missing where a statement (by object id) runs: it follows `if ( class_exists( 'X' ) ) { return; }`. */
	private $absent = array();
	/** @var string[] */
	private $class_stack = array();
	/** @var array<string, string|null> Function name => literal it returns. */
	private $function_returns = array();
	/** @var array<int, array{eligible:bool,declared:array<string,bool>,assigned:array<string,int>}> Stack of class contexts for dynamic properties. */
	private $compat_classes = array();
	/** @var string Source as parsed (with any added opening tag), for the lines of whole blocks. */
	private $code;
	/** @var int[]|null Offset of the first byte of every line of the source, once a block has asked for it. */
	private $starts;
	/** @var Node[] Nodes from the root to the one being walked. */
	private $stack = array();

	/**
	 * @param int                          $offset Lines added before the source.
	 * @param array<int, \Strata\Vendor\PhpParser\Token> $tokens Tokens of the parsed source.
	 * @param string                       $code   Source as parsed; without it no block lines are recorded.
	 */
	public function __construct( int $offset, array $tokens = array(), string $code = '' ) {
		$this->offset = $offset;
		$this->code   = $code;
		$this->facts  = new PhpFacts();
		foreach ( $tokens as $i => $token ) {
			// Strata\Vendor\PhpParser\Token extends PhpToken, which phpstan does not resolve at the 7.4 target.
			// @phpstan-ignore property.notFound
			if ( T_DOLLAR_OPEN_CURLY_BRACES !== $token->id ) {
				continue;
			}
			$name = '';
			$next = $tokens[ $i + 1 ] ?? null;
			// @phpstan-ignore property.notFound
			if ( null !== $next && T_STRING_VARNAME === $next->id ) {
				$name = $next->text; // @phpstan-ignore property.notFound
			}
			$this->facts->compat[] = array(
				'check' => 'dollar-brace-string',
				'line'  => max( 1, $token->line - $offset ), // @phpstan-ignore property.notFound
				'name'  => $name,
			);
		}
	}

	/**
	 * Result, with named-function return literals resolved.
	 */
	public function facts(): PhpFacts {
		foreach ( $this->facts->hooks_added as $i => $hook ) {
			if ( null === $hook['returns'] && isset( $this->function_returns[ strtolower( $hook['callback'] ) ] ) ) {
				$this->facts->hooks_added[ $i ]['returns'] = $this->function_returns[ strtolower( $hook['callback'] ) ];
			}
		}
		return $this->facts;
	}

	/**
	 * @param Node[] $nodes Top level statements.
	 * @return null
	 */
	public function beforeTraverse( array $nodes ) {
		$this->schedule_early_exits( $nodes );
		return null;
	}

	/**
	 * @param Node $node Node.
	 * @return null
	 */
	public function enterNode( Node $node ) {
		$this->stack[] = $node;
		$id            = spl_object_id( $node );
		if ( isset( $this->pending[ $id ] ) ) {
			foreach ( $this->pending[ $id ] as $guard ) {
				$this->scope_guards[] = $guard;
			}
		}
		$this->schedule_guards( $node );
		if ( $node instanceof Stmt\Class_ ) {
			$this->compat_classes[] = $this->class_context( $node );
		}
		$this->class_refs( $node );
		if ( $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_ ) {
			$this->guards[] = $this->guarded_names( $node->cond );
		} elseif ( $node instanceof Stmt\ClassLike && null !== $node->name ) {
			$this->class_stack[] = $node->name->toString();
			if ( $node instanceof Stmt\Class_ || $node instanceof Stmt\Interface_ || $node instanceof Stmt\Trait_ ) {
				$this->facts->classes[] = $this->definition( self::full_name( $node, $node->name->toString() ), $node );
			}
		} elseif ( $node instanceof Stmt\Function_ ) {
			$name                     = self::full_name( $node, $node->name->toString() );
			$this->facts->functions[] = $this->definition( $name, $node );
			$this->function_returns[ strtolower( $name ) ] = $this->single_return( $node->stmts );
		} elseif ( $node instanceof Stmt\Const_ ) {
			foreach ( $node->consts as $const ) {
				$this->facts->constants[] = $this->definition( self::full_name( $const, $const->name->toString() ), $node );
			}
		} elseif ( $node instanceof Expr\Eval_ ) {
			$this->risky( 'eval', $node );
			if ( $this->contains_base64( $node->expr ) ) {
				$this->risky( 'base64_exec', $node );
			}
		} elseif ( $node instanceof Expr\Include_ ) {
			if ( $node->expr instanceof Scalar\String_ && preg_match( '#^(https?|ftp)://#i', $node->expr->value ) ) {
				$this->risky( 'remote_include', $node );
			}
		} elseif ( $node instanceof Expr\FuncCall && $node->name instanceof Node\Name ) {
			$this->func_call( $node );
		}
		$this->compat_node( $node );
		return null;
	}

	/**
	 * @param Node $node Node.
	 * @return null
	 */
	public function leaveNode( Node $node ) {
		$id = spl_object_id( $node );
		if ( isset( $this->pending[ $id ] ) ) {
			array_splice( $this->scope_guards, -count( $this->pending[ $id ] ) );
			unset( $this->pending[ $id ] );
		}
		if ( $node instanceof Stmt\Class_ ) {
			$this->leave_class();
		}
		if ( $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_ ) {
			array_pop( $this->guards );
		} elseif ( $node instanceof Stmt\ClassLike && null !== $node->name ) {
			array_pop( $this->class_stack );
		}
		array_pop( $this->stack );
		return null;
	}

	/**
	 * Handles a named function call.
	 *
	 * @param Expr\FuncCall $node Call.
	 */
	private function func_call( Expr\FuncCall $node ): void {
		$name  = $node->name instanceof Node\Name ? $node->name->toString() : '';
		$lower = strtolower( $name );
		$args  = $this->args( $node );
		$line  = $this->line( $node );

		$block                = $this->statement_lines();
		$this->facts->calls[] = array(
			'name'       => $name,
			'line'       => $line,
			'start_line' => $block[0],
			'end_line'   => $block[1],
		);

		$this->function_compat( $node, $args );

		if ( 'class_exists' === $lower && isset( $args[0] ) && $args[0]->value instanceof Scalar\String_ ) {
			$this->class_ref( $args[0]->value->value, $node );
		}

		switch ( $lower ) {
			case 'add_action':
			case 'add_filter':
				if ( isset( $args[0], $args[1] ) && null !== $this->string( $args[0]->value ) ) {
					list( $callback, $returns ) = $this->callback( $args[1]->value );
					$this->facts->hooks_added[] = array(
						'kind'       => 'add_action' === $lower ? 'action' : 'filter',
						'hook'       => (string) $this->string( $args[0]->value ),
						'callback'   => $callback,
						'priority'   => isset( $args[2] ) ? $this->int( $args[2]->value, 10 ) : 10,
						'args'       => isset( $args[3] ) ? $this->int( $args[3]->value, 1 ) : 1,
						'line'       => $line,
						'returns'    => $returns,
						'start_line' => $block[0],
						'end_line'   => $block[1],
					);
				}
				break;
			case 'remove_action':
			case 'remove_filter':
				if ( isset( $args[0], $args[1] ) && null !== $this->string( $args[0]->value ) ) {
					list( $callback )             = $this->callback( $args[1]->value );
					$this->facts->hooks_removed[] = array(
						'kind'       => 'remove_action' === $lower ? 'action' : 'filter',
						'hook'       => (string) $this->string( $args[0]->value ),
						'callback'   => $callback,
						'priority'   => isset( $args[2] ) ? $this->int( $args[2]->value, 10 ) : 10,
						'line'       => $line,
						'start_line' => $block[0],
						'end_line'   => $block[1],
					);
				}
				break;
			case 'add_shortcode':
				if ( isset( $args[0], $args[1] ) && null !== $this->string( $args[0]->value ) ) {
					list( $callback )          = $this->callback( $args[1]->value );
					$this->facts->shortcodes[] = array(
						'tag'        => (string) $this->string( $args[0]->value ),
						'callback'   => $callback,
						'line'       => $line,
						'start_line' => $block[0],
						'end_line'   => $block[1],
					);
				}
				break;
			case 'define':
				if ( isset( $args[0] ) && null !== $this->string( $args[0]->value ) ) {
					$this->facts->constants[] = $this->definition( (string) $this->string( $args[0]->value ), $node );
				}
				break;
			case 'wp_enqueue_script':
			case 'wp_register_script':
			case 'wp_enqueue_style':
			case 'wp_register_style':
				if ( isset( $args[0] ) && null !== $this->string( $args[0]->value ) ) {
					$this->facts->enqueues[] = array(
						'type'       => false !== strpos( $lower, 'script' ) ? 'script' : 'style',
						'handle'     => (string) $this->string( $args[0]->value ),
						'src'        => isset( $args[1] ) ? $this->string( $args[1]->value ) : null,
						'line'       => $line,
						'start_line' => $block[0],
						'end_line'   => $block[1],
					);
				}
				break;
			case 'wp_dequeue_script':
			case 'wp_deregister_script':
			case 'wp_dequeue_style':
			case 'wp_deregister_style':
				if ( isset( $args[0] ) && null !== $this->string( $args[0]->value ) ) {
					$this->facts->dequeues[] = array(
						'type'       => false !== strpos( $lower, 'script' ) ? 'script' : 'style',
						'handle'     => (string) $this->string( $args[0]->value ),
						'src'        => null,
						'line'       => $line,
						'start_line' => $block[0],
						'end_line'   => $block[1],
					);
				}
				break;
			case 'create_function':
				$this->risky( 'create_function', $node );
				if ( $this->args_contain_base64( $args ) ) {
					$this->risky( 'base64_exec', $node );
				}
				break;
			case 'assert':
				if ( isset( $args[0] ) && $args[0]->value instanceof Scalar\String_ ) {
					$this->risky( 'assert_string', $node );
				}
				if ( $this->args_contain_base64( $args ) ) {
					$this->risky( 'base64_exec', $node );
				}
				break;
			case 'call_user_func':
			case 'call_user_func_array':
				if ( $this->args_contain_base64( $args ) ) {
					$this->risky( 'base64_exec', $node );
				}
				break;
		}
	}

	/**
	 * Normalized callback name and the literal it returns when knowable.
	 *
	 * @param Expr $expr Callback expression.
	 * @return array{0:string,1:string|null}
	 */
	private function callback( Expr $expr ): array {
		$string = $this->string( $expr );
		if ( null !== $string ) {
			return array( $string, self::RETURN_HELPERS[ strtolower( $string ) ] ?? null );
		}
		if ( $expr instanceof Expr\Closure ) {
			return array( 'closure@' . $this->line( $expr ), $this->single_return( $expr->stmts ) );
		}
		if ( $expr instanceof Expr\ArrowFunction ) {
			return array( 'closure@' . $this->line( $expr ), $this->literal( $expr->expr ) );
		}
		if ( $expr instanceof Expr\Array_ && 2 === count( $expr->items ) && null !== $expr->items[0] && null !== $expr->items[1] ) {
			$target = $expr->items[0]->value;
			$method = $this->string( $expr->items[1]->value );
			$class  = null;
			if ( $target instanceof Expr\Variable && 'this' === $target->name ) {
				$class = end( $this->class_stack );
				$class = false === $class ? 'this' : $class;
			} elseif ( $target instanceof Expr\ClassConstFetch && $target->class instanceof Node\Name ) {
				$class = $target->class->toString();
			} else {
				$class = $this->string( $target );
			}
			if ( null !== $class && null !== $method ) {
				return array( $class . '::' . $method, null );
			}
		}
		return array( 'dynamic@' . $this->line( $expr ), null );
	}

	/**
	 * Literal returned when a body is exactly one return statement.
	 *
	 * @param Node\Stmt[]|null $stmts Statements.
	 */
	private function single_return( ?array $stmts ): ?string {
		if ( null === $stmts || 1 !== count( $stmts ) || ! $stmts[0] instanceof Stmt\Return_ || null === $stmts[0]->expr ) {
			return null;
		}
		return $this->literal( $stmts[0]->expr );
	}

	/**
	 * String form of a scalar or constant expression.
	 *
	 * @param Expr $expr Expression.
	 */
	private function literal( Expr $expr ): ?string {
		if ( $expr instanceof Scalar\Int_ || $expr instanceof Scalar\Float_ ) {
			return (string) $expr->value;
		}
		if ( $expr instanceof Scalar\String_ ) {
			return $expr->value;
		}
		if ( $expr instanceof Expr\ConstFetch ) {
			return strtolower( $expr->name->toString() );
		}
		if ( $expr instanceof Expr\Array_ && 0 === count( $expr->items ) ) {
			return '[]';
		}
		return null;
	}

	/**
	 * String value of a literal string expression.
	 *
	 * @param Expr $expr Expression.
	 */
	private function string( Expr $expr ): ?string {
		return $expr instanceof Scalar\String_ ? $expr->value : null;
	}

	/**
	 * Integer value or default.
	 *
	 * @param Expr $expr    Expression.
	 * @param int  $default Default.
	 */
	private function int( Expr $expr, int $default ): int {
		if ( $expr instanceof Scalar\Int_ ) {
			return $expr->value;
		}
		if ( $expr instanceof Expr\UnaryMinus && $expr->expr instanceof Scalar\Int_ ) {
			return -$expr->expr->value;
		}
		if ( $expr instanceof Expr\ConstFetch && 'php_int_max' === strtolower( $expr->name->toString() ) ) {
			return PHP_INT_MAX;
		}
		return $default;
	}

	/**
	 * Names protected by function_exists, class_exists, interface_exists or defined in an if or elseif condition.
	 *
	 * @param Expr $cond Condition.
	 * @return string[]
	 */
	private function guarded_names( Expr $cond ): array {
		$names = array();
		$stack = array( $cond );
		while ( $stack ) {
			$e = array_pop( $stack );
			if ( $e instanceof Expr\FuncCall && $e->name instanceof Node\Name ) {
				$fn = strtolower( $e->name->toString() );
				if ( in_array( $fn, array( 'function_exists', 'class_exists', 'interface_exists', 'trait_exists', 'defined' ), true ) ) {
					$args = $this->args( $e );
					if ( isset( $args[0] ) && null !== $this->string( $args[0]->value ) ) {
						$names[] = strtolower( ltrim( (string) $this->string( $args[0]->value ), '\\' ) );
					} elseif ( isset( $args[0] ) && $args[0]->value instanceof Expr\ClassConstFetch && $args[0]->value->class instanceof Node\Name
						&& $args[0]->value->name instanceof Node\Identifier && 'class' === strtolower( $args[0]->value->name->toString() ) ) {
						// class_exists( Foo::class ): the name as written (a guard on the short name counts).
						$names[] = strtolower( ltrim( $args[0]->value->class->toString(), '\\' ) );
					}
				}
			} elseif ( $e instanceof Expr\BooleanNot ) {
				$stack[] = $e->expr;
			} elseif ( $e instanceof Expr\BinaryOp ) {
				$stack[] = $e->left;
				$stack[] = $e->right;
			}
		}
		return $names;
	}

	/**
	 * Registers guards that cover a child of $node: the right side of && or ||, the branches of a
	 * ternary, the branch of an if or an elseif whose condition is an existence or PHP version check,
	 * the else of an if whose condition is a negated existence check, and statements after an early exit.
	 * An elseif is guarded by its own condition only, never by the conditions before it.
	 *
	 * @param Node $node Node.
	 */
	private function schedule_guards( Node $node ): void {
		if ( $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\LogicalAnd ) {
			$this->add_pending( $node->right, $this->positive_names( $node->left ), 0 );
		} elseif ( $node instanceof Expr\BinaryOp\BooleanOr || $node instanceof Expr\BinaryOp\LogicalOr ) {
			$this->add_pending( $node->right, $this->negative_names( $node->left ), 0 );
			// `defined( 'X' ) || define( 'X', ... )`: the right side runs only while X is missing.
			$missing = $this->positive_names( $node->left );
			if ( array() !== $missing ) {
				$this->absent[ spl_object_id( $node->right ) ] = $missing;
			}
		} elseif ( $node instanceof Expr\Ternary ) {
			if ( null !== $node->if ) {
				$this->add_pending( $node->if, $this->positive_names( $node->cond ), 0 );
			}
			$this->add_pending( $node->else, $this->negative_names( $node->cond ), 0 );
		} elseif ( $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_ ) {
			$version = $this->version_below( $node->cond );
			$then    = $this->positive_names( $node->cond );
			foreach ( $node->stmts as $stmt ) {
				$this->add_pending( $stmt, $then, $version );
			}
			if ( $node instanceof Stmt\If_ && null !== $node->else ) {
				// The else of `PHP_VERSION_ID >= V` runs only below V. Only for a plain if: after an elseif the
				// else is reached in more ways than one.
				$floor = array() === $node->elseifs ? $this->version_at_least( $node->cond ) : 0;
				foreach ( $node->else->stmts as $stmt ) {
					$this->add_pending( $stmt, $this->negative_names( $node->cond ), $floor );
				}
			}
		}
		if ( isset( $node->stmts ) && is_array( $node->stmts ) ) {
			$this->schedule_early_exits( $node->stmts );
		}
	}

	/**
	 * After `if ( ! function_exists( 'x' ) ) { return; }` the rest of the list is guarded for x.
	 *
	 * @param Node[] $stmts Statement list.
	 */
	private function schedule_early_exits( array $stmts ): void {
		$names  = array();
		$absent = array();
		foreach ( $stmts as $stmt ) {
			if ( array() !== $names ) {
				$this->add_pending( $stmt, $names, 0 );
			}
			if ( array() !== $absent ) {
				$this->absent[ spl_object_id( $stmt ) ] = $absent;
			}
			if ( $stmt instanceof Stmt\If_ && array() === $stmt->elseifs && null === $stmt->else && $this->exits( $stmt->stmts ) ) {
				$names  = array_merge( $names, $this->negative_names( $stmt->cond ) );
				$absent = array_merge( $absent, $this->existing_classes( $stmt->cond ) );
			}
		}
	}

	/**
	 * Lowercase names of the classes a condition is true for when one of them exists: `class_exists( 'X' )`,
	 * alone or joined with `||`. After `if ( <that> ) { return; }` none of them exists, so a class of that name
	 * declared below is the only copy that loads. Only for classes: a function declared at the top of a file
	 * exists before the check runs.
	 *
	 * @param Expr $cond Condition.
	 * @return string[]
	 */
	private function existing_classes( Expr $cond ): array {
		if ( $cond instanceof Expr\BinaryOp\BooleanOr || $cond instanceof Expr\BinaryOp\LogicalOr ) {
			return array_merge( $this->existing_classes( $cond->left ), $this->existing_classes( $cond->right ) );
		}
		if ( $cond instanceof Expr\FuncCall && $cond->name instanceof Node\Name
			&& in_array( strtolower( $cond->name->toString() ), array( 'class_exists', 'interface_exists', 'trait_exists', 'enum_exists' ), true ) ) {
			$args = $this->args( $cond );
			if ( isset( $args[0] ) && null !== $this->string( $args[0]->value ) ) {
				return array( strtolower( ltrim( (string) $this->string( $args[0]->value ), '\\' ) ) );
			}
		}
		return array();
	}

	/**
	 * Whether a statement list ends by leaving the function or file.
	 *
	 * @param Node[] $stmts Statements.
	 */
	private function exits( array $stmts ): bool {
		$last = end( $stmts );
		if ( $last instanceof Stmt\Expression ) {
			return $last->expr instanceof Expr\Exit_ || $last->expr instanceof Expr\Throw_;
		}
		return $last instanceof Stmt\Return_;
	}

	/**
	 * Queues a guard for a node.
	 *
	 * @param Node     $node    Node the guard covers.
	 * @param string[] $names   Guarded names.
	 * @param int      $version PHP_VERSION_ID the code runs below, or 0.
	 */
	private function add_pending( Node $node, array $names, int $version ): void {
		if ( array() === $names && 0 === $version ) {
			return;
		}
		$this->pending[ spl_object_id( $node ) ][] = array(
			'names'   => $names,
			'version' => $version,
		);
	}

	/**
	 * Names a condition proves exist when it is true.
	 *
	 * @param Expr $cond Condition.
	 * @return string[]
	 */
	private function positive_names( Expr $cond ): array {
		if ( $cond instanceof Expr\Assign ) {
			return $this->positive_names( $cond->expr );
		}
		if ( $cond instanceof Expr\BinaryOp\BooleanAnd || $cond instanceof Expr\BinaryOp\LogicalAnd ) {
			return array_merge( $this->positive_names( $cond->left ), $this->positive_names( $cond->right ) );
		}
		return $cond instanceof Expr\FuncCall ? $this->guarded_names( $cond ) : array();
	}

	/**
	 * Names a condition proves exist when it is false (`! function_exists( 'x' )`).
	 *
	 * @param Expr $cond Condition.
	 * @return string[]
	 */
	private function negative_names( Expr $cond ): array {
		if ( $cond instanceof Expr\BooleanNot ) {
			return $this->positive_names( $cond->expr );
		}
		if ( $cond instanceof Expr\BinaryOp\BooleanOr || $cond instanceof Expr\BinaryOp\LogicalOr ) {
			return array_merge( $this->negative_names( $cond->left ), $this->negative_names( $cond->right ) );
		}
		return array();
	}

	/**
	 * Whether an expression is the PHP version the code runs on: PHP_VERSION or phpversion() with no argument.
	 *
	 * @param Expr $e Expression.
	 */
	private function is_running_version( Expr $e ): bool {
		if ( $e instanceof Expr\ConstFetch ) {
			return 'php_version' === strtolower( $e->name->toString() );
		}
		return $e instanceof Expr\FuncCall && $e->name instanceof Node\Name && 'phpversion' === strtolower( $e->name->toString() ) && array() === $this->args( $e );
	}

	/**
	 * PHP_VERSION_ID the condition asks for at least ("this or newer"), or 0 when it is not such a check: its
	 * else branch runs only below that version.
	 *
	 * @param Expr $cond Condition.
	 */
	private function version_at_least( Expr $cond ): int {
		if ( $cond instanceof Expr\BinaryOp\GreaterOrEqual && $cond->left instanceof Expr\ConstFetch && $cond->right instanceof Scalar\Int_ ) {
			$name = strtolower( $cond->left->name->toString() );
			if ( 'php_version_id' === $name ) {
				return $cond->right->value;
			}
			if ( 'php_major_version' === $name ) {
				return $cond->right->value * 10000;
			}
		}
		if ( $cond instanceof Expr\FuncCall && $cond->name instanceof Node\Name && 'version_compare' === strtolower( $cond->name->toString() ) ) {
			$args = $this->args( $cond );
			if ( 3 === count( $args ) && $this->is_running_version( $args[0]->value )
				&& $args[1]->value instanceof Scalar\String_ && $args[2]->value instanceof Scalar\String_
				&& in_array( $args[2]->value->value, array( '>=', 'ge' ), true )
				&& 1 === preg_match( '/^(\d+)\.(\d+)(?:\.(\d+))?/', $args[1]->value->value, $m ) ) {
				return (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) ( $m[3] ?? 0 );
			}
		}
		return 0;
	}

	/**
	 * PHP_VERSION_ID the condition limits the code to ("below this"), or 0 when it is not such a check.
	 *
	 * @param Expr $cond Condition.
	 */
	private function version_below( Expr $cond ): int {
		if ( $cond instanceof Expr\BinaryOp\BooleanAnd || $cond instanceof Expr\BinaryOp\LogicalAnd ) {
			$bounds = array_filter( array( $this->version_below( $cond->left ), $this->version_below( $cond->right ) ) );
			return array() === $bounds ? 0 : min( $bounds );
		}
		if ( ( $cond instanceof Expr\BinaryOp\Smaller || $cond instanceof Expr\BinaryOp\SmallerOrEqual )
			&& $cond->left instanceof Expr\ConstFetch && 'php_version_id' === strtolower( $cond->left->name->toString() )
			&& $cond->right instanceof Scalar\Int_ ) {
			// "<= V" still runs on V itself.
			return $cond instanceof Expr\BinaryOp\SmallerOrEqual ? $cond->right->value + 1 : $cond->right->value;
		}
		// PHP_MAJOR_VERSION < 8 (or <= 7).
		if ( ( $cond instanceof Expr\BinaryOp\Smaller || $cond instanceof Expr\BinaryOp\SmallerOrEqual )
			&& $cond->left instanceof Expr\ConstFetch && 'php_major_version' === strtolower( $cond->left->name->toString() )
			&& $cond->right instanceof Scalar\Int_ ) {
			return ( $cond->right->value + ( $cond instanceof Expr\BinaryOp\SmallerOrEqual ? 1 : 0 ) ) * 10000;
		}
		// version_compare( PHP_VERSION, '8.0' ) < 0: the two argument form, compared with zero.
		if ( $cond instanceof Expr\BinaryOp\Smaller && $cond->right instanceof Scalar\Int_ && 0 === $cond->right->value
			&& $cond->left instanceof Expr\FuncCall && $cond->left->name instanceof Node\Name && 'version_compare' === strtolower( $cond->left->name->toString() ) ) {
			$args = $this->args( $cond->left );
			if ( 2 === count( $args ) && $this->is_running_version( $args[0]->value ) && $args[1]->value instanceof Scalar\String_
				&& 1 === preg_match( '/^(\d+)\.(\d+)(?:\.(\d+))?/', $args[1]->value->value, $m ) ) {
				return (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) ( $m[3] ?? 0 );
			}
		}
		if ( $cond instanceof Expr\FuncCall && $cond->name instanceof Node\Name && 'version_compare' === strtolower( $cond->name->toString() ) ) {
			$args = $this->args( $cond );
			if ( 3 === count( $args ) && $this->is_running_version( $args[0]->value )
				&& $args[1]->value instanceof Scalar\String_ && $args[2]->value instanceof Scalar\String_
				&& in_array( $args[2]->value->value, array( '<', '<=', 'lt', 'le' ), true )
				&& 1 === preg_match( '/^(\d+)\.(\d+)(?:\.(\d+))?/', $args[1]->value->value, $m ) ) {
				return (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) ( $m[3] ?? 0 ) + ( in_array( $args[2]->value->value, array( '<=', 'le' ), true ) ? 1 : 0 );
			}
		}
		return 0;
	}

	/**
	 * Whether a removed function is protected where it is called.
	 *
	 * @param string $lower   Lowercase function name.
	 * @param int    $removed PHP_VERSION_ID of the release that removed it.
	 */
	private function call_guarded( string $lower, int $removed ): bool {
		foreach ( $this->scope_guards as $guard ) {
			// Code under `PHP_VERSION_ID < V` runs only below V, so it never meets a function removed at or after V.
			if ( in_array( $lower, $guard['names'], true ) || ( $guard['version'] > 0 && $guard['version'] <= $removed ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Definition entry with guard flag and the lines of the whole definition: a function or class with its
	 * doc comment, and with the existence check around it when that check holds nothing else; the statement
	 * for a constant.
	 *
	 * @param string $name Name.
	 * @param Node   $node Node.
	 * @return array{name:string,line:int,guarded:bool,start_line:int,end_line:int}
	 */
	private function definition( string $name, Node $node ): array {
		if ( $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike ) {
			$target = $node;
			$parent = $this->stack[ count( $this->stack ) - 2 ] ?? null;
			if ( $parent instanceof Stmt\If_ && 1 === count( $parent->stmts ) && array() === $parent->elseifs && null === $parent->else && $parent->stmts[0] === $node ) {
				$target = $parent;
			}
			$block = $this->lines_of( $target );
		} else {
			$block = $this->statement_lines();
		}
		return array(
			'name'       => $name,
			'line'       => $this->line( $node ),
			// A guard on the short name counts too: a site where the guard is written that way is not told it fatals.
			'guarded'    => $this->guarded( strtolower( $name ) ) || $this->guarded( strtolower( (string) substr( (string) strrchr( '\\' . $name, '\\' ), 1 ) ) ) || $this->declared_where_absent( $name, $node ),
			'start_line' => $block[0],
			'end_line'   => $block[1],
		);
	}

	/**
	 * The namespaced name NameResolver gave a declaration (Theme\Admin\Settings), or the name as written.
	 *
	 * @param Node   $node    Class, function or constant declaration.
	 * @param string $written Name as written.
	 */
	private static function full_name( Node $node, string $written ): string {
		$full = property_exists( $node, 'namespacedName' ) ? $node->namespacedName : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PhpParser API.
		return $full instanceof Node\Name ? $full->toString() : $written;
	}

	/**
	 * Lines of the innermost statement around the node being walked, or [0, 0].
	 *
	 * @return array{0:int,1:int}
	 */
	private function statement_lines(): array {
		for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
			if ( $this->stack[ $i ] instanceof Stmt ) {
				return $this->lines_of( $this->stack[ $i ] );
			}
		}
		return array( 0, 0 );
	}

	/**
	 * Lines a node covers, its doc comment included, when nothing else shares them; [0, 0] otherwise.
	 *
	 * @param Node $node Node.
	 * @return array{0:int,1:int}
	 */
	private function lines_of( Node $node ): array {
		if ( '' === $this->code ) {
			return array( 0, 0 );
		}
		$start = (int) $node->getStartFilePos();
		$end   = (int) $node->getEndFilePos();
		$doc   = $node->getDocComment();
		if ( null !== $doc && $doc->getStartFilePos() >= 0 ) {
			$start = min( $start, $doc->getStartFilePos() );
		}
		if ( $start < 0 || $end < $start ) {
			return array( 0, 0 );
		}
		// One line index for the file: a big file has thousands of blocks to place.
		if ( null === $this->starts ) {
			$this->starts = CodeBlocks::line_starts( $this->code );
		}
		list( $first, $last ) = CodeBlocks::isolated( $this->code, $start, $end, 'php', $this->starts );
		if ( 0 === $first || $first <= $this->offset ) {
			return array( 0, 0 );
		}
		return array( $first - $this->offset, $last - $this->offset );
	}

	/**
	 * Whether a class is declared after an early exit taken when a class of its name already exists, by its
	 * full or its short name.
	 *
	 * @param string $name Name as recorded.
	 * @param Node   $node The definition.
	 */
	private function declared_where_absent( string $name, Node $node ): bool {
		// A class after an early exit, or a define() on the right of `defined( 'X' ) ||`. Never a function: one
		// declared at the top of a file exists before any check runs.
		if ( ! $node instanceof Stmt\ClassLike && ! $node instanceof Expr\FuncCall ) {
			return false;
		}
		$absent = $this->absent[ spl_object_id( $node ) ] ?? array();
		$short  = strtolower( (string) substr( (string) strrchr( '\\' . $name, '\\' ), 1 ) );
		return in_array( strtolower( $name ), $absent, true ) || in_array( $short, $absent, true );
	}

	/**
	 * Whether a lowercase name is protected by an enclosing existence check.
	 *
	 * @param string $lower Lowercase name.
	 */
	private function guarded( string $lower ): bool {
		foreach ( $this->guards as $set ) {
			if ( in_array( $lower, $set, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Arguments of a call, empty for a first-class callable such as strlen(...).
	 *
	 * @param Expr\FuncCall $call Call.
	 * @return Node\Arg[]
	 */
	private function args( Expr\FuncCall $call ): array {
		return $call->isFirstClassCallable() ? array() : $call->getArgs();
	}

	/**
	 * Records PHP version checks on a named function call.
	 *
	 * @param Expr\FuncCall $node Call.
	 * @param Node\Arg[]    $args Arguments (empty for a first-class callable).
	 */
	private function function_compat( Expr\FuncCall $node, array $args ): void {
		/** @var Node\Name $name */
		$name = $node->name;
		if ( ! $name->isUnqualified() && ! $name->isFullyQualified() ) {
			return;
		}
		$lower = strtolower( $name->toString() );
		// After `use function Legacy\each;` a plain each() is Legacy\each: it never reaches PHP's own function.
		$resolved = $name->isUnqualified() ? $name->getAttribute( 'resolvedName' ) : null;
		if ( $resolved instanceof Node\Name && strtolower( $resolved->toString() ) !== $lower ) {
			return;
		}
		$row = PhpCompat::FUNCTIONS[ $lower ] ?? null;
		// A guard only helps a removed function. A deprecated one still warns when it is called.
		if ( null !== $row && ! ( 'removed' === $row[1] && $this->call_guarded( $lower, PhpCompat::version_id( $row[0] ) ) ) ) {
			$this->compat( 'function', $node, $lower );
			// Inside a namespace an unqualified call reaches the namespace's own function first, when one exists.
			$ns = $name->isUnqualified() ? $name->getAttribute( 'namespacedName' ) : null;
			if ( $ns instanceof Node\Name ) {
				$this->facts->compat[ count( $this->facts->compat ) - 1 ]['ns_name'] = strtolower( $ns->toString() );
			}
		}
		if ( $node->isFirstClassCallable() ) {
			return;
		}
		if ( ( 'get_class' === $lower || 'get_parent_class' === $lower ) && 0 === count( $args ) ) {
			$this->compat( 'no-arg-get-class', $node, $lower );
		} elseif ( 'mb_convert_encoding' === $lower ) {
			foreach ( array_slice( $args, 1, 2 ) as $arg ) {
				if ( $arg->value instanceof Scalar\String_ && 0 === strcasecmp( $arg->value->value, 'HTML-ENTITIES' ) ) {
					$this->compat( 'mb-html-entities', $node, 'mb_convert_encoding' );
					break;
				}
			}
		} elseif ( 'trigger_error' === $lower && isset( $args[1] ) && $args[1]->value instanceof Expr\ConstFetch && 'E_USER_ERROR' === $args[1]->value->name->toString() ) {
			$this->compat( 'constant', $node, 'E_USER_ERROR' );
		}
	}

	/**
	 * Records PHP version checks that are not function calls.
	 *
	 * @param Node $node Node.
	 */
	private function compat_node( Node $node ): void {
		if ( $node instanceof Expr\ConstFetch ) {
			$name = $node->name;
			if ( ( $name->isUnqualified() || $name->isFullyQualified() ) && 'E_USER_ERROR' !== $name->toString() && isset( PhpCompat::CONSTANTS[ $name->toString() ] ) ) {
				$this->compat( 'constant', $node, $name->toString() );
			}
		} elseif ( $node instanceof Expr\Cast\Double && Expr\Cast\Double::KIND_REAL === $node->getAttribute( 'kind' ) ) {
			$this->compat( 'removed-cast', $node, '(real)' );
		} elseif ( $node instanceof Expr\Cast\Unset_ ) {
			$this->compat( 'removed-cast', $node, '(unset)' );
		} elseif ( $node instanceof Expr\Ternary ) {
			$cond = $node->cond;
			if ( $cond instanceof Expr\Ternary && $cond->getStartTokenPos() === $node->getStartTokenPos() && ( null !== $node->if || null !== $cond->if ) ) {
				$this->compat( 'nested-ternary', $node, '' );
			}
		} elseif ( $node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_ || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction ) {
			$this->params( $node->params );
		} elseif ( $node instanceof Expr\Assign && $this->compat_classes ) {
			$var = $node->var;
			while ( $var instanceof Expr\ArrayDimFetch ) {
				$var = $var->var;
			}
			if ( ! $var instanceof Expr\PropertyFetch ) {
				return;
			}
			if ( $var->var instanceof Expr\Variable && 'this' === $var->var->name && $var->name instanceof Node\Identifier ) {
				$top = count( $this->compat_classes ) - 1;
				$key = $var->name->toString();
				if ( ! isset( $this->compat_classes[ $top ]['assigned'][ $key ] ) ) {
					$this->compat_classes[ $top ]['assigned'][ $key ] = $this->line( $node );
				}
			}
		}
	}

	/**
	 * Records parameter list problems.
	 *
	 * @param Node\Param[] $params Parameters.
	 */
	private function params( array $params ): void {
		foreach ( $params as $i => $param ) {
			if ( null === $param->default || ! $param->var instanceof Expr\Variable || ! is_string( $param->var->name ) ) {
				continue;
			}
			$name         = '$' . $param->var->name;
			$default_null = $param->default instanceof Expr\ConstFetch && 'null' === strtolower( $param->default->name->toString() );

			if ( ! ( $default_null && null !== $param->type ) ) {
				foreach ( array_slice( $params, $i + 1 ) as $later ) {
					if ( null === $later->default && ! $later->variadic ) {
						$this->compat( 'optional-before-required', $param, $name );
						break;
					}
				}
			}

			if ( $default_null && ! $param->isPromoted() && $this->implicit_nullable( $param->type ) ) {
				$this->compat( 'implicit-nullable', $param, $name );
			}
		}
	}

	/**
	 * Whether a type rejects null (so a null default makes it implicitly nullable).
	 *
	 * @param Node|null $type Parameter type.
	 */
	private function implicit_nullable( ?Node $type ): bool {
		if ( null === $type || $type instanceof Node\NullableType ) {
			return false;
		}
		if ( $type instanceof Node\UnionType ) {
			foreach ( $type->types as $part ) {
				if ( $part instanceof Node\Identifier && 'null' === strtolower( $part->name ) ) {
					return false;
				}
			}
			return true;
		}
		return ! ( $type instanceof Node\Identifier && in_array( strtolower( $type->name ), array( 'null', 'mixed' ), true ) );
	}

	/**
	 * Context for dynamic property tracking in a class.
	 *
	 * @param Stmt\Class_ $node Class.
	 * @return array{eligible:bool,declared:array<string,bool>,assigned:array<string,int>}
	 */
	private function class_context( Stmt\Class_ $node ): array {
		$eligible = null !== $node->name && null === $node->extends;
		foreach ( $node->attrGroups as $group ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- php-parser API.
			foreach ( $group->attrs as $attr ) {
				if ( 'allowdynamicproperties' === strtolower( $attr->name->getLast() ) ) {
					$eligible = false;
				}
			}
		}
		$declared = array();
		foreach ( $node->stmts as $stmt ) {
			if ( $stmt instanceof Stmt\TraitUse ) {
				$eligible = false;
			} elseif ( $stmt instanceof Stmt\Property ) {
				foreach ( $stmt->props as $prop ) {
					$declared[ $prop->name->toString() ] = true;
				}
			} elseif ( $stmt instanceof Stmt\ClassMethod ) {
				if ( '__set' === strtolower( $stmt->name->toString() ) ) {
					$eligible = false;
				}
				foreach ( $stmt->params as $param ) {
					if ( $param->isPromoted() && $param->var instanceof Expr\Variable && is_string( $param->var->name ) ) {
						$declared[ $param->var->name ] = true;
					}
				}
			}
		}
		return array(
			'eligible' => $eligible,
			'declared' => $declared,
			'assigned' => array(),
		);
	}

	/**
	 * Pops the class context and reports undeclared properties assigned on $this.
	 */
	private function leave_class(): void {
		$context = array_pop( $this->compat_classes );
		if ( null === $context || ! $context['eligible'] ) {
			return;
		}
		foreach ( $context['assigned'] as $name => $line ) {
			if ( ! isset( $context['declared'][ $name ] ) ) {
				$this->facts->compat[] = array(
					'check' => 'dynamic-property',
					'line'  => $line,
					'name'  => (string) $name,
				);
			}
		}
	}

	/**
	 * Records a PHP version finding.
	 *
	 * @param string $check Check id.
	 * @param Node   $node  Node.
	 * @param string $name  Name shown to the user.
	 */
	private function compat( string $check, Node $node, string $name ): void {
		// Checks on a parameter list would point at the whole function: they get no block.
		$block                 = in_array( $check, array( 'optional-before-required', 'implicit-nullable' ), true ) ? array( 0, 0 ) : $this->statement_lines();
		$this->facts->compat[] = array(
			'check'      => $check,
			'line'       => $this->line( $node ),
			'name'       => $name,
			'start_line' => $block[0],
			'end_line'   => $block[1],
		);
	}

	/**
	 * Whether an expression is or directly wraps base64_decode().
	 *
	 * @param Expr $expr Expression.
	 */
	private function contains_base64( Expr $expr ): bool {
		$stack = array( $expr );
		while ( $stack ) {
			$e = array_pop( $stack );
			if ( $e instanceof Expr\FuncCall ) {
				if ( $e->name instanceof Node\Name && 'base64_decode' === strtolower( $e->name->toString() ) ) {
					return true;
				}
				foreach ( $this->args( $e ) as $arg ) {
					$stack[] = $arg->value;
				}
			} elseif ( $e instanceof Expr\BinaryOp\Concat ) {
				$stack[] = $e->left;
				$stack[] = $e->right;
			}
		}
		return false;
	}

	/**
	 * Whether any argument wraps base64_decode().
	 *
	 * @param Node\Arg[] $args Args.
	 */
	private function args_contain_base64( array $args ): bool {
		foreach ( $args as $arg ) {
			if ( $this->contains_base64( $arg->value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Records a risky construct.
	 *
	 * @param string $kind Kind.
	 * @param Node   $node Node.
	 */
	private function risky( string $kind, Node $node ): void {
		$block                = $this->statement_lines();
		$this->facts->risky[] = array(
			'kind'       => $kind,
			'line'       => $this->line( $node ),
			'start_line' => $block[0],
			'end_line'   => $block[1],
		);
	}

	/**
	 * Source line adjusted for the added opening tag.
	 *
	 * @param Node $node Node.
	 */
	private function line( Node $node ): int {
		return max( 1, $node->getStartLine() - $this->offset );
	}

	/**
	 * Records the classes a node refers to: `new`, static calls and properties, class constants,
	 * `instanceof` and class imports. Function and constant imports are not classes.
	 *
	 * @param Node $node Node.
	 */
	private function class_refs( Node $node ): void {
		if ( $node instanceof Expr\New_ || $node instanceof Expr\StaticCall || $node instanceof Expr\StaticPropertyFetch || $node instanceof Expr\ClassConstFetch || $node instanceof Expr\Instanceof_ ) {
			if ( $node->class instanceof Node\Name ) {
				$this->class_ref( $node->class->toString(), $node );
			}
		} elseif ( $node instanceof Stmt\Use_ ) {
			foreach ( $node->uses as $use ) {
				$type = Stmt\Use_::TYPE_UNKNOWN === $node->type ? $use->type : $node->type;
				if ( Stmt\Use_::TYPE_NORMAL === $type ) {
					$this->class_ref( $use->name->toString(), $node );
				}
			}
		} elseif ( $node instanceof Stmt\GroupUse ) {
			foreach ( $node->uses as $use ) {
				$type = Stmt\Use_::TYPE_UNKNOWN === $node->type ? $use->type : $node->type;
				if ( Stmt\Use_::TYPE_NORMAL === $type ) {
					$this->class_ref( $node->prefix->toString() . '\\' . $use->name->toString(), $node );
				}
			}
		}
	}

	/**
	 * Adds one class reference, by name as written without a leading backslash. `self`, `static` and
	 * `parent` name no class of their own.
	 *
	 * @param string $name Class name.
	 * @param Node   $node Node it appears in.
	 */
	private function class_ref( string $name, Node $node ): void {
		$name = ltrim( $name, '\\' );
		if ( '' === $name || in_array( strtolower( $name ), array( 'self', 'static', 'parent' ), true ) ) {
			return;
		}
		$this->facts->class_refs[] = array(
			'name' => $name,
			'line' => $this->line( $node ),
		);
	}
}
