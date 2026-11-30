<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser;
if ( ! defined( 'ABSPATH' ) ) { exit; }

interface Builder
{
    /**
     * Returns the built node.
     *
     * @return Node The built node
     */
    public function getNode(): Node;
}
