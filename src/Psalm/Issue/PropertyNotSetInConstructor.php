<?php

declare(strict_types=1);

namespace Psalm\Issue;

use Psalm\CodeLocation;

/**
 * @api
 */
final class PropertyNotSetInConstructor extends PropertyIssue
{
    public const ERROR_LEVEL = 2;
    public const SHORTCODE = 74;

    /**
     * @param string|null $class_property_id the property as the class whose constructor doesn't set it has it
     *                                       (`B::$foo` for a property `A::$foo` that `B` inherits), which the
     *                                       message names
     * @psalm-mutation-free
     */
    public function __construct(
        string $message,
        CodeLocation $code_location,
        string $property_id,
        public readonly ?string $class_property_id = null,
    ) {
        parent::__construct($message, $code_location, $property_id);
        $this->dupe_key = $property_id;
    }
}
