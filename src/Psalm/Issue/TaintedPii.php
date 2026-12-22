<?php

declare(strict_types=1);

namespace Psalm\Issue;

/**
 * @api
 */
final class TaintedPii extends TaintedInput
{
    public const SHORTCODE = 400;
    public const CWE_IDS = [359, 532, 209];
}
