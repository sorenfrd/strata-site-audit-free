<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser\Node\Stmt;
if ( ! defined( 'ABSPATH' ) ) { exit; }

use Strata\Vendor\PhpParser\Node\DeclareItem;
require __DIR__ . '/../DeclareItem.php';
if (\false) {
    /**
     * For classmap-authoritative support.
     *
     * @deprecated use \PhpParser\Node\DeclareItem instead.
     */
    class DeclareDeclare extends DeclareItem
    {
    }
}
