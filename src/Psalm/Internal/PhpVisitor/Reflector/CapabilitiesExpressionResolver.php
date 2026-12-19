<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Psalm\Aliases;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Storage\Capabilities;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function ltrim;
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
     * @param bool $excluded set when the capabilities are a set excluding some (see self::excludes())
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

        $type = TypeParser::parseTokens(
            TypeTokenizer::getFullyQualifiedTokens(
                $type_string,
                $aliases,
                $template_types,
                $type_aliases,
                $self_fqcln,
            ),
            null,
            $template_types,
            $type_aliases,
        );

        $excluded = $excluded || self::excludes($type);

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
     * Whether a purity type gives capabilities as a set excluding some (`!write-globals`), directly, as the bound of a
     * purity template or as a branch of a conditional (not as its condition)
     *
     * @psalm-pure
     */
    public static function excludes(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if (($atomic instanceof TCapabilities && $atomic->excluded)
                || ($atomic instanceof TTemplateParam && self::excludes($atomic->as))
                || ($atomic instanceof TConditional
                    && (self::excludes($atomic->if_type) || self::excludes($atomic->else_type)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a `@psalm-capabilities` value gives the capabilities a set excludes (`!write-globals`), which the
     * scanner reads. Such a value must be the only tag: the tags are unioned, which would allow what each excludes.
     *
     * @throws DocblockParseException
     * @psalm-pure
     */
    public static function isExclusionTag(string $value, int $tag_count): bool
    {
        if (!str_starts_with(ltrim($value), '!')) {
            return false;
        }

        if ($tag_count > 1) {
            throw new DocblockParseException(
                'A set that excludes capabilities (' . trim($value) . ') must be the only @psalm-capabilities tag:'
                . ' join them with &, as in !write-globals&!write-caches',
            );
        }

        return true;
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
