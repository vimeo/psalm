<?php

declare(strict_types=1);

namespace Psalm\Issue;

/**
 * @api
 */
final class TaintedStackTrace extends TaintedInput
{
    public const SHORTCODE = 397;
    public const CWE_IDS = [209, 532];
}
