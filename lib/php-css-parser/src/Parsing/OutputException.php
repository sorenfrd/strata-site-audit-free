<?php

declare (strict_types=1);
namespace Strata\Vendor\Sabberworm\CSS\Parsing;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thrown if the CSS parser attempts to print something invalid.
 */
final class OutputException extends SourceException
{
}
