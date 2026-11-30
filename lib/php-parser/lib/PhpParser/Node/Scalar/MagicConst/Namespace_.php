<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser\Node\Scalar\MagicConst;
if ( ! defined( 'ABSPATH' ) ) { exit; }

use Strata\Vendor\PhpParser\Node\Scalar\MagicConst;
class Namespace_ extends MagicConst
{
    public function getName(): string
    {
        return '__NAMESPACE__';
    }
    public function getType(): string
    {
        return 'Scalar_MagicConst_Namespace';
    }
}
