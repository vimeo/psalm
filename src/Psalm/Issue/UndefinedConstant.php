<?php

declare(strict_types=1);

namespace Psalm\Issue;

use Psalm\CodeLocation;

/**
 * @api
 */
final class UndefinedConstant extends CodeIssue
{
    public const ERROR_LEVEL = -1;
    public const SHORTCODE = 20;

    /**
     * @param ?string $fq_classlike_name the class-like that lacks the constant, for a class constant
     * @psalm-mutation-free
     */
    public function __construct(
        string $message,
        CodeLocation $code_location,
        public readonly ?string $fq_classlike_name = null,
    ) {
        parent::__construct($message, $code_location);
    }
}
