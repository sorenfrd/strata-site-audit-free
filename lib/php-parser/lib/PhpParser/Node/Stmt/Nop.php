<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser\Node\Stmt;
if ( ! defined( 'ABSPATH' ) ) { exit; }

use Strata\Vendor\PhpParser\Node;
/** Nop/empty statement (;). */
class Nop extends Node\Stmt
{
    public function getSubNodeNames(): array
    {
        return [];
    }
    public function getType(): string
    {
        return 'Stmt_Nop';
    }
}
