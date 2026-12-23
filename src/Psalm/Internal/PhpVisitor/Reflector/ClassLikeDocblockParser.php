<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Closure;
use PhpParser\Comment\Doc;
use Psalm\Config;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\IncorrectDocblockException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Scanner\ClassLikeDocblockComment;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Storage\Capabilities;
use Psalm\Storage\CapabilitiesParseException;
use Psalm\Storage\TemplateVariance;

use function count;
use function preg_match;
use function strlen;
use function trim;

/**
 * @internal
 */
final class ClassLikeDocblockParser
{
    /**
     * A malformed tag is added to the errors and the rest of the docblock is read, except for a template: the types
     * of the other tags may use it. The scanner reports the unknown `@psalm-` tags, with those of the other docblocks
     * before the class.
     *
     * @throws DocblockParseException if a template is malformed
     */
    public static function parse(Doc $comment): ClassLikeDocblockComment
    {
        $parsed_docblock = DocComment::parsePreservingLength($comment, true);
        $tags = $parsed_docblock->tags;

        $info = new ClassLikeDocblockComment();

        /** @psalm-capabilities read-props|write-this-props|write-refs */
        $report = static function (DocblockParseException $e) use ($info): void {
            $info->errors[] = $e;
        };
        /**
         * @param array<int, string> $tags
         * @return list<string>
         * @psalm-capabilities read-props|write-this-props|write-refs
         */
        $read_types = static fn(array $tags): array => DocblockParser::readTags($tags, self::getTagType(...), $report);

        $templates = [];

        if (isset($tags['psalm-purity-template'])) {
            // a purity template is a covariant template whose values are capability sets
            foreach ($tags['psalm-purity-template'] as $offset => $purity_template_line) {
                foreach (PurityTemplateParser::parse($purity_template_line) as $purity_template) {
                    $templates[$purity_template['name']]['psalm'] = [
                        $purity_template['name'],
                        'of',
                        $purity_template['bound'],
                        TemplateVariance::Covariant,
                        $offset - $comment->getStartFilePos(),
                    ];
                    $info->purity_templates[] = $purity_template['name'];

                    if ($purity_template['default'] !== null) {
                        $info->purity_template_defaults[$purity_template['name']] = $purity_template['default'];
                    }

                    if ($purity_template['lower'] !== null) {
                        $info->purity_template_lower_bounds[$purity_template['name']] = $purity_template['lower'];
                    }
                }
            }
        }

        [$info->templates, $info->template_defaults] = TemplateTagParser::parseTags(
            $parsed_docblock,
            $comment,
            [
                'template' => TemplateVariance::Invariant,
                'template-covariant' => TemplateVariance::Covariant,
                'template-contravariant' => TemplateVariance::Contravariant,
            ],
            $templates,
        );

        $info->template_extends = $read_types($parsed_docblock->combined_tags['extends'] ?? []);
        $info->template_implements = $read_types($parsed_docblock->combined_tags['implements'] ?? []);

        $info->extension_requirement = $read_types(
            $tags['psalm-require-extends'] ?? $tags['phpstan-require-extends'] ?? [],
        )[0] ?? null;
        $info->implementation_requirements = $read_types(
            $tags['psalm-require-implements'] ?? $tags['phpstan-require-implements'] ?? [],
        );

        $info->yield = $read_types($tags['psalm-yield'] ?? [])[0] ?? null;

        $info->deprecated = isset($tags['deprecated']);
        $info->internal = isset($tags['internal']);
        $info->final = isset($tags['final']);
        $info->consistent_constructor = isset($tags['psalm-consistent-constructor']);
        $info->consistent_templates = isset($tags['psalm-consistent-templates']);

        try {
            $info->named_arguments = DocblockParser::getNamedArguments($parsed_docblock);
        } catch (DocblockParseException $e) {
            $report($e);
        }

        try {
            $info->psalm_internal = DocblockParser::handlePsalmInternal($parsed_docblock);
        } catch (DocblockParseException $e) {
            $report($e);
        }

        $info->mixins = DocblockParser::readTags(
            $tags['mixin'] ?? [],
            static fn(string $mixin): string => self::getTagType(trim($mixin))
                ?: throw new DocblockParseException('@mixin annotation used without specifying class'),
            $report,
        );

        foreach (['', 'psalm-'] as $prefix) {
            if (isset($tags[$prefix . 'seal-properties'])) {
                $info->sealed_properties = true;
            }
            if (isset($tags[$prefix . 'no-seal-properties'])) {
                $info->sealed_properties = false;
            }

            if (isset($tags[$prefix . 'seal-methods'])) {
                $info->sealed_methods = true;
            }
            if (isset($tags[$prefix . 'no-seal-methods'])) {
                $info->sealed_methods = false;
            }
        }

        $inheritors = $read_types($parsed_docblock->combined_tags['psalm-inheritors'] ?? []);
        $info->inheritors = $inheritors[count($inheritors) - 1] ?? null;

        if (isset($parsed_docblock->tags['psalm-pure'])
        ) {
            $info->capabilities = Capabilities::NONE;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-immutable'])
            || isset($parsed_docblock->tags['psalm-mutation-free'])
        ) {
            $info->capabilities = Capabilities::MUTATION_FREE;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-external-mutation-free'])) {
            $info->capabilities = Capabilities::EXTERNAL_MUTATION_FREE;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-mutable'])) {
            $info->capabilities = Capabilities::ALL;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-capabilities'])) {
            $info->capabilities = Capabilities::NONE;
            $info->has_mutations_annotation = true;

            foreach ($parsed_docblock->tags['psalm-capabilities'] as $capabilities_line) {
                try {
                    $info->capabilities |= Capabilities::fromList($capabilities_line);
                } catch (CapabilitiesParseException) {
                    // a purity type, possibly through type aliases: resolved by the scanner
                    $info->capabilities_expressions[] = trim($capabilities_line);
                }
            }
        }

        $info->taint_specialize = isset($tags['psalm-taint-specialize']);
        $info->cli_only = isset($tags['psalm-cli-only']);
        $info->cli_only_instances = isset($tags['psalm-cli-only-instances']);
        $info->taint_property_bag = DocblockParser::readTags(
            $tags['psalm-taint-property-bag'] ?? [],
            self::getPropertyBagName(...),
            $report,
        )[0] ?? null;
        $info->database_table = DocblockParser::readTags(
            $tags['psalm-database-table'] ?? [],
            self::getDatabaseTable(...),
            $report,
        )[0] ?? null;

        $info->override_property_visibility = isset($tags['psalm-override-property-visibility']);
        $info->override_method_visibility = isset($tags['psalm-override-method-visibility']);

        $info->suppressed_issues = DocblockParser::getSuppressedIssues($tags['psalm-suppress'] ?? []);

        $info->imported_types = self::getImportedTypes($parsed_docblock, $comment, $report);

        foreach ($parsed_docblock->combined_tags['method'] ?? [] as $offset => $method_entry) {
            $info->methods[] = [
                'entry' => $method_entry,
                'offset' => $offset,
                'psalm_tag' => isset($tags['psalm-method'][$offset]),
            ];
        }

        $info->stub_override = isset($tags['psalm-stub-override']);

        if ($parsed_docblock->description) {
            $info->description = $parsed_docblock->description;
        }

        $info->public_api = isset($tags['psalm-api']) || isset($tags['api']);

        $error_count = count($info->errors);

        // the later ones win
        foreach (['property', 'property-read', 'property-write'] as $tag) {
            foreach (['', 'psalm-'] as $prefix) {
                $properties = DocblockParser::readTags(
                    $tags[$prefix . $tag] ?? [],
                    static fn(string $property): ?array => self::parseProperty($property, $tag),
                    $report,
                );
                $info->properties = [...$info->properties, ...$properties];
            }
        }

        // a property whose tag can't be read would be undefined in a sealed class
        if (isset($tags['property'])
            && count($info->errors) === $error_count
            && Config::getInstance()->docblock_property_types_seal_properties
        ) {
            $info->sealed_properties ??= true;
        }

        return $info;
    }

    /**
     * The `@psalm-import-type` tags of a docblock before a class
     *
     * @param Closure[_](DocblockParseException): void $report what to do with a malformed tag
     * @return list<array{line_number: int, start_offset: int, end_offset: int, parts: list<string>}>
     * @psalm-capabilities read-props
     */
    public static function getImportedTypes(ParsedDocblock $parsed_docblock, Doc $comment, Closure $report): array
    {
        return DocblockParser::readTags(
            ($parsed_docblock->tags['phpstan-import-type'] ?? []) + ($parsed_docblock->tags['psalm-import-type'] ?? []),
            static fn(string $imported_type, int $offset): array => [
                'line_number' => DocblockParser::getTagLineNumber($comment, $offset),
                'start_offset' => $offset,
                'end_offset' => $offset + strlen($imported_type),
                'parts' => CommentAnalyzer::splitDocLine($imported_type),
            ],
            $report,
        );
    }

    /**
     * The type a tag gives, without the description after it
     *
     * @throws DocblockParseException
     * @psalm-pure
     */
    public static function getTagType(string $tag_text): string
    {
        return CommentAnalyzer::sanitizeDocblockType(CommentAnalyzer::splitDocLine($tag_text)[0]);
    }

    /**
     * @throws IncorrectDocblockException
     * @psalm-pure
     */
    private static function getPropertyBagName(string $tag_text): string
    {
        $property_bag = trim($tag_text);

        if (preg_match('/^\$([A-Za-z_]\w*)$/', $property_bag, $matches) !== 1 || !isset($matches[1])) {
            throw new IncorrectDocblockException(
                '@psalm-taint-property-bag "' . $property_bag . '" does not name a property, like $properties',
            );
        }

        return $matches[1];
    }

    /**
     * The table `@psalm-database-table` names, as the database store names it (see
     * DatabaseTaints::normalizeTableName())
     *
     * @throws IncorrectDocblockException
     * @psalm-pure
     */
    private static function getDatabaseTable(string $tag_text): string
    {
        $table_name = trim($tag_text);
        $part = '(?:[\w$]+|`[^`]+`|"[^"]+")';
        $table = preg_match('/^' . $part . '(?:\.' . $part . ')*$/', $table_name) === 1
            ? DatabaseTaints::normalizeTableName($table_name)
            : null;

        if ($table === null) {
            throw new IncorrectDocblockException(
                '@psalm-database-table "' . $table_name . '" does not name a table, like users',
            );
        }

        return $table;
    }

    /**
     * @param 'property'|'property-read'|'property-write' $tag
     * @return array{name: string, type: string, tag: 'property'|'property-read'|'property-write'}|null
     * @throws DocblockParseException
     * @psalm-pure
     */
    private static function parseProperty(string $property, string $tag): ?array
    {
        $parsed = CommentAnalyzer::parseVariableDocLine($property, false);

        if ($parsed === false) {
            throw new DocblockParseException('Badly-formatted @property');
        }

        if ($parsed === null) {
            return null;
        }

        if (!preg_match('/^\$([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)$/', $parsed['name'])) {
            throw new DocblockParseException('Badly-formatted @property name');
        }

        return ['name' => $parsed['name'], 'type' => $parsed['type'], 'tag' => $tag];
    }
}
