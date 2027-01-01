<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Type\Union;

use function implode;
use function sort;

/**
 * Represents a string whose value is a fully-qualified class found by get_class($var)
 *
 * @psalm-immutable
 * @api
 */
final class TDependentGetClass extends TString implements DependentType
{
    /**
     * @param string $typeof the variable id
     */
    public function __construct(public string $typeof, public Union $as_type)
    {
        parent::__construct();
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->as_type->isMixed()
            || $this->as_type->hasObject()
            ? 'class-string'
            : 'class-string<' . $this->as_type->getId($exact) . '>';
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'get-class-of<' . $this->typeof
            . (!$this->as_type->isMixed() && !$this->as_type->hasObject() ? ', ' . $this->as_type->getId() : '')
            . '>';
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        $class_names = [];

        foreach ($this->as_type->getAtomicTypes() as $type) {
            if ($type::class !== TNamedObject::class || $type->getIntersectionTypes()) {
                return parent::toNamespacedString($namespace, $aliased_classes, $this_class, $use_phpdoc_format);
            }

            if ($type->value === 'static' || ($type->is_static && $type->value === $this_class)) {
                $class_names[] = 'static';
            } else {
                // the full name, which no import or type alias of the file can change
                $class_names[] = '\\' . $type->value . ($type->is_static && !$use_phpdoc_format ? '&static' : '');
            }
        }

        // in the order of Union::getId()
        sort($class_names);

        return 'class-string<' . implode('|', $class_names) . '>';
    }

    #[Override]
    public function getVarId(): string
    {
        return $this->typeof;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getReplacement(): TClassString
    {
        return new TClassString();
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }
}
