<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Internal\Type\CallableTemplates;

/**
 * Denotes a `class-string` corresponding to a template parameter previously specified in a `@template` tag.
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateParamClass extends TClassString
{
    public function __construct(
        public string $param_name,
        string $as,
        ?TNamedObject $as_type,
        public string $defining_class,
        bool $from_docblock = false,
    ) {
        parent::__construct(
            $as,
            $as_type,
            false,
            false,
            false,
            $from_docblock,
        );
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'class-string<' . $this->param_name . ':' . $this->defining_class . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        // a template of a callable type is declared by the callable it is in, which prints it
        if (CallableTemplates::isCallableTemplateOwner($this->defining_class)) {
            return 'class-string<' . CallableTemplates::getPrintedName($this->param_name, $this->defining_class) . '>';
        }

        return 'class-string<' . $this->param_name . ':' . $this->defining_class
            . ' as ' . ($this->as_type ? $this->as_type->getId($exact) : $this->as) . '>';
    }

    #[Override]
    public function getAssertionString(): string
    {
        return 'class-string<' . $this->param_name . '>';
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        return CallableTemplates::getPrintedName($this->param_name, $this->defining_class) . '::class';
    }
}
