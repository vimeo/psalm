<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TString;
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

    public static function shorten(Union $type): Union
    {
        // a type variable is written as the type it stands for
        (new TypeVariableResolver(null, construction_site_only: false))->traverse($type);
        (new self())->traverse($type);

        return $type;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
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
}
