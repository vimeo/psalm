<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Union;

use function array_keys;
use function array_map;
use function array_values;
use function hash;
use function implode;
use function sort;
use function spl_object_id;

/**
 * Tells types apart like their ids, and the closures and callables their arrays hold too, whose ids only show
 * signatures. An array or object shape that is held many times is read once, while an id prints it each time. Recursive
 * aliases are not unfolded.
 *
 * @internal
 * @psalm-external-mutation-free
 */
final class StructureHasher
{
    /** @var array<int, string> by the object id of the union, all of which the hashed one holds */
    private array $hashes = [];

    /**
     * @psalm-pure
     */
    public static function hash(Union $type): string
    {
        return (new self())->hashUnion($type);
    }

    private function hashUnion(Union $union): string
    {
        $object_id = spl_object_id($union);

        if (isset($this->hashes[$object_id])) {
            return $this->hashes[$object_id];
        }

        $parts = [];

        foreach ($union->getRecursiveParts() ?? $union->getAtomicTypes() as $atomic) {
            $parts[] = $this->describe($atomic);
        }

        sort($parts);

        return $this->hashes[$object_id] = hash('xxh128', implode('|', $parts));
    }

    private function describe(Atomic $atomic): string
    {
        if ($atomic instanceof TArray) {
            return $atomic::class . ' ' . $this->hashUnion($atomic->type_params[0])
                . ' ' . $this->hashUnion($atomic->type_params[1]);
        }

        if ($atomic instanceof TKeyedArray && $atomic->hasDisjointMembers()) {
            return implode('|', array_map($this->describe(...), $atomic->getDisjointMembers()));
        }

        if ($atomic instanceof TKeyedArray) {
            $items = [
                $atomic::class,
                $atomic->is_list ? 'list' : 'array',
                ...$this->describeItems($atomic->properties),
            ];

            foreach ($atomic->fallback_params ?? [] as $fallback_param) {
                $items[] = $this->hashUnion($fallback_param);
            }

            return implode(', ', $items);
        }

        if ($atomic instanceof TObjectWithProperties) {
            return implode(', ', [
                $atomic::class,
                ...$this->describeItems($atomic->properties),
                ...array_keys($atomic->methods),
                ...array_map($this->describe(...), array_values($atomic->extra_types)),
            ]);
        }

        return $atomic->getId() . ' ' . match (true) {
            $atomic instanceof TClosure, $atomic instanceof TCallable => $atomic->callable_id ?? '',
            // its id is cut
            $atomic instanceof TLiteralString => $atomic->value,
            default => '',
        };
    }

    /**
     * @param array<int|string, Union> $items
     * @return list<string>
     */
    private function describeItems(array $items): array
    {
        $descriptions = [];

        foreach ($items as $key => $item) {
            $descriptions[] = ($item->possibly_undefined ? '?' : '!') . $key . ': ' . $this->hashUnion($item);
        }

        return $descriptions;
    }
}
