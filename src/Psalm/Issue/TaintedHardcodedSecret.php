<?php

declare(strict_types=1);

namespace Psalm\Issue;

/**
 * @api
 */
final class TaintedHardcodedSecret extends TaintedInput
{
    public const SHORTCODE = 397;
    public const CWE_IDS = [321, 329, 760];
}
