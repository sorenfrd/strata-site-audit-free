<?php

declare (strict_types=1);
namespace Strata\Vendor\PhpParser\Lexer\TokenEmulator;
if ( ! defined( 'ABSPATH' ) ) { exit; }

use Strata\Vendor\PhpParser\PhpVersion;
// Retained for reverse emulation support only.
final class FnTokenEmulator extends KeywordEmulator
{
    public function getPhpVersion(): PhpVersion
    {
        return PhpVersion::fromString('7.4');
    }
    public function getKeywordString(): string
    {
        return 'fn';
    }
    public function getKeywordToken(): int
    {
        return \T_FN;
    }
}
