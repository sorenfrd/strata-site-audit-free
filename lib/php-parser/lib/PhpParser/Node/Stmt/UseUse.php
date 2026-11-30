<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser\Node\Stmt;
if ( ! defined( 'ABSPATH' ) ) { exit; }

use Strata\Vendor\PhpParser\Node\UseItem;
require __DIR__ . '/../UseItem.php';
if (\false) {
    /**
     * For classmap-authoritative support.
     *
     * @deprecated use \PhpParser\Node\UseItem instead.
     */
    class UseUse extends UseItem
    {
    }
}
