<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use Psalm\Codebase;
use Psalm\Type;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_values;
use function count;

/**
 * What the body of a function returns, see ReturnTypeAnalyzer
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class InferredReturn
{
    /**
     * @param list<Union> $parts what the return statements return, and a never for each statement that never ends
     * @param ?Union $generator_type what calling a generator function returns
     * @param bool $returns_implicitly whether the end of the body is reached
     * @param bool $always_exits whether the function always throws, exits or loops
     * @param bool $may_exit whether some path does
     */
    public function __construct(
        public readonly array $parts,
        private readonly ?Union $generator_type,
        public readonly bool $returns_implicitly,
        public readonly bool $always_exits,
        public readonly bool $may_exit,
    ) {
    }

    /**
     * void + never = null, so the type doesn't tell it
     *
     * @psalm-capabilities read-props
     */
    public function mayNotReturn(): bool
    {
        return $this->always_exits
            || array_any($this->parts, static fn(Union $part): bool => $part->explicit_never);
    }

    /**
     * The parts the type is made of, with the void of an implicit return
     *
     * @return list<Union>
     * @psalm-capabilities read-props
     */
    public function getPartsWithEnd(): array
    {
        $parts = $this->returns_implicitly ? [...$this->parts, Type::getVoid()] : $this->parts;

        // we filter TNever that have no bearing on the return type
        return count($parts) > 1
            ? array_values(array_filter($parts, static fn(Union $part): bool => !$part->isNever()))
            : $parts;
    }

    /**
     * @param list<Union> $parts those of getPartsWithEnd()
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getType(array $parts, Codebase $codebase): Union
    {
        return $this->generator_type ?? match (true) {
            $this->always_exits => Type::getNever(),
            $parts !== [] => Type::combineUnionTypeArray($parts, $codebase),
            default => Type::getVoid(),
        };
    }
}
