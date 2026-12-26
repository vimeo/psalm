<?php

declare(strict_types=1);

namespace Psalm\Issue;

use Psalm\CodeLocation;

/**
 * @api
 */
final class PossiblyUnusedClassConstant extends ClassConstantIssue
{
    public const ERROR_LEVEL = -2;
    public const SHORTCODE = 422;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        string $message,
        CodeLocation $code_location,
        string $const_id,
    ) {
        parent::__construct($message, $code_location, $const_id);
        $this->dupe_key = $const_id;
    }
}
