<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Psalm\Aliases;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Storage\Capabilities;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Union;

use function array_any;
use function preg_replace;
use function str_starts_with;
use function trim;

/**
 * Resolves the value of a `@psalm-capabilities` tag that is not a plain list of capability
 * names: a purity type, which may use the type aliases in scope (`@psalm-type`,
 * `@psalm-import-type`), the way Hack's context constants name a set of capabilities once.
 *
 *     /** @psalm-type Storage = write-props|io *\/
 *     final class Repo {
 *         /** @psalm-capabilities Storage *\/
 *         public function save(): void {}
 *     }
 *
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class CapabilitiesExpressionResolver
{
    /**
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @param bool $excluded set when the expression, or a type alias of the file it names, gives the capabilities
     *                       it excludes (`!io`)
     * @return CapabilitySet|Union the capabilities, or the purity type when it names imported type aliases
     *                   that can only be resolved once every class is scanned
     * @throws TypeParseTreeException
     */
    public static function resolve(
        string $expression,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        ?string $self_fqcln = null,
        bool &$excluded = false,
    ): int|Union {
        // the list separators are all unions of capabilities, but for the `&` joining the ones a set excludes
        $type_string = (string) preg_replace(['/\s*&\s*/', '/[\s,]+/'], ['&', '|'], trim($expression));
        $type_string = trim($type_string, '|');

        $type_tokens = TypeTokenizer::getFullyQualifiedTokens(
            $type_string,
            $aliases,
            $template_types,
            $type_aliases,
            $self_fqcln,
        );

        $excluded = $excluded || self::excludes($type_tokens);

        $type = TypeParser::parseTokens(
            $type_tokens,
            null,
            $template_types,
            $type_aliases,
        );

        if (!Capabilities::isPurityType($type)) {
            throw new TypeParseTreeException(
                '@psalm-capabilities ' . $expression . ' does not denote a set of capabilities',
            );
        }

        if ($type->hasTypeAlias()) {
            return $type;
        }

        return Capabilities::fromType($type);
    }

    /**
     * Whether a type gives capabilities by the ones a set excludes (`!io`), as its tokens show once the type
     * aliases of the file are replaced
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function excludes(array $type_tokens): bool
    {
        return array_any($type_tokens, static fn(array $type_token): bool => str_starts_with($type_token[0], '!'));
    }

    /**
     * The purity type holding both the capabilities already known and the aliases still to be
     * resolved, for the populator.
     *
     * @param CapabilitySet $capabilities
     * @param list<Union> $deferred
     * @psalm-pure
     */
    public static function deferred(int $capabilities, array $deferred): Union
    {
        $atomics = [new TCapabilities($capabilities)];

        foreach ($deferred as $type) {
            foreach ($type->getAtomicTypes() as $atomic) {
                $atomics[] = $atomic;
            }
        }

        return new Union($atomics);
    }
}
