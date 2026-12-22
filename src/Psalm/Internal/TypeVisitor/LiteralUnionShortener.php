<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeVariableBounds;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_diff_key;
use function count;

/**
 * Replaces the literals of a union by `int` or `string` when it has more than three of a kind, to keep the inferred
 * types Psalter writes readable
 *
 * @internal
 */
final class LiteralUnionShortener extends MutableTypeVisitor
{
    private const MAX_LITERALS = 3;

    /**
     * The type variables whose type is being shortened: that type can hold the variable again
     *
     * @var array<string, true>
     */
    private array $shortening = [];

    public static function shorten(Union $type): Union
    {
        (new self())->traverse($type);

        return $type;
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TTypeVariable) {
            $this->shortenVariable($type);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if (!$type instanceof Union) {
            return null;
        }

        $literal_ints = [];
        $literal_strings = [];
        $atomic_types = $type->getAtomicTypes();

        foreach ($atomic_types as $key => $atomic_type) {
            if ($atomic_type instanceof TLiteralInt) {
                $literal_ints[$key] = true;
            } elseif ($atomic_type instanceof TLiteralString) {
                $literal_strings[$key] = true;
            }
        }

        $shortened_types = $atomic_types;

        if (count($literal_ints) > self::MAX_LITERALS) {
            $shortened_types = [...array_diff_key($shortened_types, $literal_ints), 'int' => new TInt()];
        }

        if (count($literal_strings) > self::MAX_LITERALS) {
            $shortened_types = [...array_diff_key($shortened_types, $literal_strings), 'string' => new TString()];
        }

        if ($shortened_types !== $atomic_types) {
            $type = $type->setTypes($shortened_types);
        }

        return null;
    }

    /**
     * A type variable is written as the type it stands for
     *
     * @param-out TTypeVariable $variable
     */
    private function shortenVariable(TTypeVariable &$variable): void
    {
        $type = isset($this->shortening[$variable->name]) ? null : $variable->getResolvedType(null, false);

        if ($type === null) {
            return;
        }

        $this->shortening[$variable->name] = true;
        $this->traverse($type);
        unset($this->shortening[$variable->name]);

        $variable = new TTypeVariable(
            $variable->name,
            new TypeVariableBounds([], [new TemplateBound($type)]),
            $variable->from_docblock,
        );
    }
}
