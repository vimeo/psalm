<?php

declare(strict_types=1);

namespace Psalm\Issue;

use Psalm\CodeLocation;

/**
 * @api
 */
final class UninitializedProperty extends PropertyIssue
{
    public const ERROR_LEVEL = 7;
    public const SHORTCODE = 186;

    /**
     * @param ?string $fq_classlike_name the class of the object whose property is read
     * @psalm-mutation-free
     */
    public function __construct(
        string $message,
        CodeLocation $code_location,
        string $property_id,
        public readonly ?string $fq_classlike_name = null,
    ) {
        parent::__construct($message, $code_location, $property_id);
    }
}
