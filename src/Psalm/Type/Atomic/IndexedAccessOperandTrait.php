<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Psalm\Internal\TypeVisitor\LongLiteralStringCollector;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_map;
use function implode;
use function sort;
use function str_contains;
use function strlen;

/**
 * The key and the docblock text of the operands of `X[offset]`
 *
 * @internal
 * @psalm-immutable
 */
trait IndexedAccessOperandTrait
{
    /**
     * The exact id tells refinements and the scopes of templates apart, and only the key holds a long literal whole,
     * also in a shape or a generic; the length keeps a literal that looks like a list of them apart from it
     *
     * @psalm-pure
     */
    private static function getOperandKey(Union $type): string
    {
        $keys = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralString) {
                $key = $atomic_type->getKey();
            } else {
                $key = $atomic_type->getId();

                // an id shortens a long literal string with `...`
                if (str_contains($key, '...')) {
                    $literal_collector = new LongLiteralStringCollector();
                    $literal_collector->traverse($atomic_type);

                    foreach ($literal_collector->getKeys() as $literal_key) {
                        $key .= ',' . strlen($literal_key) . ':' . $literal_key;
                    }
                }
            }

            $keys[] = strlen($key) . ':' . $key;
        }

        sort($keys);

        return implode(',', $keys);
    }

    /**
     * The operand as a docblock type, which reads back as it was written: a template by its name and a literal string
     * whole (so that ids differing by a literal differ), one atomic type at a time as a union prints many literals
     * as their type
     *
     * @param array<lowercase-string, string>|null $aliased_classes
     * @psalm-pure
     */
    private static function printOperand(
        Union $type,
        bool $exact,
        ?string $namespace = null,
        ?array $aliased_classes = null,
        ?string $this_class = null,
    ): string {
        $parts = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $template_collector = new TemplateTypeCollector(true);
            $template_collector->traverse($atomic_type);

            $parts[] = match (true) {
                // an id of a template names its scope, which the docblock does not
                $atomic_type instanceof TTemplateParam && $aliased_classes === null => implode('&', [
                    $atomic_type->param_name,
                    ...array_map(
                        static fn(Atomic $extra_type): string => $extra_type->getId($exact),
                        $atomic_type->extra_types,
                    ),
                ]),
                $template_collector->getTemplateTypes() !== [],
                $exact && ($aliased_classes !== null || $atomic_type instanceof TLiteralString)
                    => $atomic_type->toNamespacedString($namespace, $aliased_classes ?? [], $this_class, false),
                default => $atomic_type->getId($exact),
            };
        }

        sort($parts);

        return implode('|', $parts);
    }
}
