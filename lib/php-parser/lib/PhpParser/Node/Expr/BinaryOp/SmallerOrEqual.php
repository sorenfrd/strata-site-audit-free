<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser\Node\Expr\BinaryOp;
if ( ! defined( 'ABSPATH' ) ) { exit; }

use Strata\Vendor\PhpParser\Node\Expr\BinaryOp;
class SmallerOrEqual extends BinaryOp
{
    public function getOperatorSigil(): string
    {
        return '<=';
    }
    public function getType(): string
    {
        return 'Expr_BinaryOp_SmallerOrEqual';
    }
}
