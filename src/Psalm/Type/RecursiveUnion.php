<?php

declare(strict_types=1);

namespace Psalm\Type;

use LogicException;
use Override;
use Psalm\Internal\SerializedProperties;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\RecursiveUnionCollector;
use Psalm\Type\Atomic\TTypeAlias;

use function array_all;
use function array_keys;
use function array_values;

/**
 * The types of a union inside a recursive type alias, where the aliases are not unfolded. Reading the atomic types
 * unfolds them one level.
 *
 * It is a class of its own so that the other unions, which are many, have neither its property nor its __get(), which
 * takes room in each object.
 *
 * @internal
 * @psalm-immutable
 * @psalm-import-type TProperties from Union
 */
final class RecursiveUnion extends Union
{
    /** the properties computed when one of them is first read */
    private const UNFOLDED_PROPERTIES = [
        'types' => true,
        'literal_string_types' => true,
        'typed_class_strings' => true,
        'literal_int_types' => true,
        'literal_float_types' => true,
    ];

    /**
     * @var non-empty-list<Atomic>
     */
    private array $recursive_parts;

    /**
     * Use Union::makeRecursive(), which leaves the properties that depend on the atomic types unset
     *
     * @param non-empty-list<Atomic> $parts
     * @param TProperties $properties
     * @psalm-mutation-free
     */
    public function __construct(array $parts, array $properties = [])
    {
        parent::__construct($parts, $properties);
        $this->recursive_parts = $parts;
    }

    /**
     * @return non-empty-list<Atomic>
     * @psalm-mutation-free
     */
    #[Override]
    public function getRecursiveParts(): array
    {
        return $this->recursive_parts;
    }

    /**
     * Gives the properties that depend on the atomic types, which makeRecursive() leaves unset
     *
     * @psalm-mutation-free
     */
    public function __get(string $name): mixed
    {
        if (!isset(self::UNFOLDED_PROPERTIES[$name])) {
            throw new LogicException('Undefined property ' . self::class . '::$' . $name);
        }

        /** @psalm-suppress ImpureMethodCall Cache */
        return self::readProperty(TypeExpander::unfoldRecursive($this), $name);
    }

    /**
     * @psalm-mutation-free
     */
    public function __isset(string $name): bool
    {
        return isset(self::UNFOLDED_PROPERTIES[$name]);
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function __serialize(): array
    {
        $properties = parent::__serialize();
        $properties[SerializedProperties::UNSET_KEY] = array_keys(self::UNFOLDED_PROPERTIES);

        return $properties;
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     * @psalm-mutation-free
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        // the alias can't be named out of the class that declares it
        return 'mixed';
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function isMixed(bool $check_templates = false): bool
    {
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function isVanillaMixed(): bool
    {
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function isNever(): bool
    {
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function forgetMixedNumber(): Union
    {
        return $this;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function layerHoldsNoObject(bool $is_layer): bool
    {
        return $is_layer || array_all(
            RecursiveUnionCollector::collect($this),
            static fn(self $layer): bool => $layer->unfoldedHoldsNoObject(),
        );
    }

    /**
     * @psalm-mutation-free
     */
    private function unfoldedHoldsNoObject(): bool
    {
        return parent::layerHoldsNoObject(true);
    }

    #[Override]
    public function getTaintsToRemoveOfLayer(int $input_taints, bool $is_layer): int
    {
        if ($is_layer) {
            return $input_taints;
        }

        $taints_to_remove = $input_taints;
        foreach (RecursiveUnionCollector::collect($this) as $layer) {
            $taints_to_remove &= $layer->getTaintsToRemoveOfUnfolded($input_taints);
        }

        return $taints_to_remove;
    }

    private function getTaintsToRemoveOfUnfolded(int $input_taints): int
    {
        return parent::getTaintsToRemoveOfLayer($input_taints, true);
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        $result = true;
        $changed = false;
        $parts = $node->getRecursiveParts() ?? array_values($node->getAtomicTypes());
        foreach ($parts as &$part) {
            // an alias can't hold a template, or anything else to replace: only the types next to it can
            if ($part instanceof TTypeAlias) {
                continue;
            }

            $part_orig = $part;
            $result = $visitor->traverse($part);
            $changed = $changed || $part_orig !== $part;
            if (!$result) {
                break;
            }
        }
        unset($part);

        if ($changed) {
            $node = $node->setRecursiveParts($parts);
        }

        return $result;
    }
}
