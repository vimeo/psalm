<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use AssertionError;
use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\IncorrectDocblockException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\FunctionDocblockComment;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\MissingDocblockType;
use Psalm\Storage\Capabilities;
use Psalm\Storage\CapabilitiesParseException;
use Psalm\Storage\TemplateVariance;
use RuntimeException;

use function array_filter;
use function array_keys;
use function array_shift;
use function array_values;
use function count;
use function ctype_space;
use function explode;
use function implode;
use function preg_last_error_msg;
use function preg_match;
use function preg_split;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stripos;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * @internal
 * @psalm-import-type VariableTag from FunctionDocblockComment
 */
final readonly class FunctionLikeDocblockParser
{
    /**
     * The assertion target of `PHP_SAPI` and `php_sapi_name()`. The `$` of a parameter target is dropped, so
     * `PHP_SAPI` itself would clash with a parameter named `$PHP_SAPI`; this can't.
     */
    public const PHP_SAPI_ASSERTION_TARGET = '\\PHP_SAPI';

    private FunctionDocblockComment $info;

    /**
     * @psalm-capabilities read-props
     */
    private function __construct(
        private Codebase $codebase,
        private ParsedDocblock $parsed_docblock,
        private PhpParser\Comment\Doc $comment,
        private CodeLocation $code_location,
        private string $cased_function_id,
    ) {
        $this->info = new FunctionDocblockComment();
    }

    /**
     * A malformed tag is added to the docblock issues and the rest of the docblock is read, except for a template:
     * the types of the other tags may use it.
     *
     * @throws DocblockParseException if a template is malformed
     */
    public static function parse(
        Codebase $codebase,
        PhpParser\Comment\Doc $comment,
        CodeLocation $code_location,
        string $cased_function_id,
    ): FunctionDocblockComment {
        $parser = new self(
            $codebase,
            // invalid @psalm annotations are already reported by the StatementsAnalyzer
            DocComment::parsePreservingLength($comment, true),
            $comment,
            $code_location,
            $cased_function_id,
        );
        $parser->readDocblock();

        return $parser->info;
    }

    private function readDocblock(): void
    {
        $info = $this->info;
        $parsed_docblock = $this->parsed_docblock;

        $this->checkUnexpectedTags();

        // which of the duplicated tags is meant is not known: the type of the signature stands
        if (self::hasDuplicatedReturn($parsed_docblock)) {
            $this->addIssue('Found duplicated @return or prefixed @return tag');
        } else {
            $this->readTags($parsed_docblock->combined_tags['return'] ?? [], $this->readReturnTag(...));
        }

        if (isset($parsed_docblock->combined_tags['param'])) {
            $info->params = $this->readTags(
                $parsed_docblock->combined_tags['param'],
                fn(string $param, int $offset): ?array => $this->readVariableTag('param', $param, $offset),
            );

            $this->dropDuplicatedParams();
        }

        $info->params_out = $this->readTags(
            $parsed_docblock->combined_tags['param-out'] ?? [],
            fn(string $param, int $offset): ?array => $this->readVariableTag('param-out', $param, $offset),
        );
        $info->params_closure_this = $this->readTags(
            $parsed_docblock->combined_tags['param-closure-this'] ?? [],
            fn(string $param, int $offset): ?array => $this->readVariableTag('param-closure-this', $param, $offset),
        );

        foreach (['psalm-self-out', 'psalm-this-out', 'phpstan-self-out', 'phpstan-this-out'] as $alias) {
            if (isset($parsed_docblock->tags[$alias])) {
                $self_out_tags = $this->readTags(
                    $parsed_docblock->tags[$alias],
                    fn(string $self_out, int $offset): array => [
                        'type' => ClassLikeDocblockParser::getTagType($self_out),
                        'line_number' => DocblockParser::getTagLineNumber($this->comment, $offset),
                    ],
                );
                $info->self_out = $self_out_tags[count($self_out_tags) - 1] ?? null;
                break;
            }
        }

        if (isset($parsed_docblock->tags['psalm-flow'])) {
            foreach ($parsed_docblock->tags['psalm-flow'] as $param) {
                $info->flows[] = trim($param);
            }
        }

        foreach ($parsed_docblock->tags['psalm-overload'] ?? [] as $offset => $overload_entry) {
            $info->overloads[] = ['entry' => trim($overload_entry), 'offset' => $offset];
        }

        foreach (['query', 'prepare', 'execute', 'bind', 'insert', 'update', 'select', 'fetch'] as $kind) {
            foreach ($parsed_docblock->tags['psalm-database-' . $kind] ?? [] as $text) {
                $info->database_calls[] = [$kind, trim($text)];
            }
        }

        if (isset($parsed_docblock->tags['psalm-if-this-is'])) {
            $if_this_is_types = $this->readTags(
                $parsed_docblock->tags['psalm-if-this-is'],
                ClassLikeDocblockParser::getTagType(...),
            );
            $info->if_this_is = $if_this_is_types[count($if_this_is_types) - 1] ?? null;
        }

        $this->readTaintSinks();
        $this->readTaintSources();
        $this->readOtherTaintTags();

        if (isset($parsed_docblock->tags['psalm-cli-only'])) {
            $info->cli_only = true;
        }

        $info->globals = $this->readTags(
            $parsed_docblock->tags['global'] ?? [],
            fn(string $global, int $offset): ?array => $this->readVariableTag('global', $global, $offset, false),
        );

        $info->since_php_version_id = $parsed_docblock->parseSincePhpVersionId($this->code_location->file_name, true);

        if (isset($parsed_docblock->tags['deprecated'])) {
            $info->deprecated = true;
        }

        if (isset($parsed_docblock->tags['internal'])) {
            $info->internal = true;
        }

        try {
            $info->psalm_internal = DocblockParser::handlePsalmInternal($parsed_docblock);
        } catch (DocblockParseException $e) {
            $this->addException($e);
        }

        $info->suppressed_issues = DocblockParser::getSuppressedIssues($parsed_docblock->tags['psalm-suppress'] ?? []);

        $info->throws = $this->readTags($parsed_docblock->tags['throws'] ?? [], $this->readThrowsTag(...));

        if (stripos($parsed_docblock->description, '@inheritdoc') !== false
            || isset($parsed_docblock->tags['inheritdoc'])
            || isset($parsed_docblock->tags['inheritDoc'])
        ) {
            $info->inheritdoc = true;
        }

        $templates = [];

        if (isset($parsed_docblock->tags['psalm-purity-template'])) {
            // a purity template is a template whose values are capability sets
            foreach ($parsed_docblock->tags['psalm-purity-template'] as $offset => $purity_template_line) {
                foreach (PurityTemplateParser::parse($purity_template_line) as $purity_template) {
                    if ($purity_template['default'] !== null || $purity_template['lower'] !== null) {
                        throw new IncorrectDocblockException(
                            'Only the purity templates of a class can have a default or a lower bound',
                        );
                    }

                    $templates[$purity_template['name']]['psalm'] = new TemplateTag(
                        $purity_template['name'],
                        $purity_template['bound'],
                        null,
                        null,
                        TemplateVariance::Invariant,
                        // before the type templates, wherever it is declared
                        0,
                        DocblockParser::getTagLineNumber($this->comment, $offset),
                    );
                    $info->purity_templates[] = $purity_template['name'];
                }
            }
        }

        $info->templates = TemplateTagParser::parseTags(
            $parsed_docblock,
            $this->comment,
            ['template' => TemplateVariance::Invariant],
            $templates,
        );

        $info->assertions = $this->readAssertions('psalm-assert', 'phpstan-assert');
        $info->if_true_assertions = $this->readAssertions('psalm-assert-if-true', 'phpstan-assert-if-true');
        $info->if_false_assertions = $this->readAssertions('psalm-assert-if-false', 'phpstan-assert-if-false');

        $info->variadic = isset($parsed_docblock->tags['psalm-variadic']);
        if (isset($parsed_docblock->tags['psalm-pure'])) {
            $info->capabilities = Capabilities::NONE;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-mutation-free'])) {
            $info->capabilities = Capabilities::MUTATION_FREE;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-external-mutation-free'])) {
            $info->capabilities = Capabilities::EXTERNAL_MUTATION_FREE;
            $info->has_mutations_annotation = true;
        } elseif (isset($parsed_docblock->tags['psalm-impure'])) {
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
        } elseif (isset($parsed_docblock->tags['phpstan-pure']) || isset($parsed_docblock->tags['pure'])) {
            $info->capabilities = Capabilities::NONE;
            $info->has_mutations_annotation = true;
        }

        if (isset($parsed_docblock->tags['psalm-purity-from-template'])) {
            foreach ($parsed_docblock->tags['psalm-purity-from-template'] as $param) {
                foreach (preg_split('/[\s,]+/', trim($param)) ?: [] as $token) {
                    if ($token === '') {
                        continue;
                    }
                    $info->purity_from_templates[] = $token;
                }
            }
        }

        try {
            $info->named_arguments = DocblockParser::getNamedArguments($parsed_docblock);
        } catch (DocblockParseException $e) {
            $this->addException($e);
        }

        $info->ignore_nullable_return = isset($parsed_docblock->tags['psalm-ignore-nullable-return']);
        $info->ignore_falsable_return = isset($parsed_docblock->tags['psalm-ignore-falsable-return']);
        $info->stub_override = isset($parsed_docblock->tags['psalm-stub-override']);

        if (!empty($parsed_docblock->description)) {
            $info->description = $parsed_docblock->description;
        }

        $info->public_api = isset($parsed_docblock->tags['psalm-api']) || isset($parsed_docblock->tags['api']);
    }

    /**
     * What $read makes of each of the $tags. A tag it can't read is reported, and the others still count.
     *
     * @template T
     * @param array<int, string> $tags
     * @param Closure(string, int): ?T $read
     * @return list<T>
     */
    private function readTags(array $tags, Closure $read): array
    {
        return DocblockParser::readTags($tags, $read, $this->addException(...));
    }

    private function addIssue(string $message): void
    {
        $this->info->docblock_issues[] = new InvalidDocblock(
            $message . ' in docblock for ' . $this->cased_function_id,
            $this->code_location,
        );
    }

    private function addException(DocblockParseException $e): void
    {
        $this->info->docblock_issues[] = self::getDocblockIssue($e, $this->cased_function_id, $this->code_location);
    }

    /**
     * @param string|null $cased_function_id the function whose docblock it is, or null for another docblock
     * @psalm-pure
     */
    public static function getDocblockIssue(
        DocblockParseException $e,
        ?string $cased_function_id,
        CodeLocation $location,
    ): InvalidDocblock|MissingDocblockType {
        $message = $e->getMessage()
            . ($cased_function_id !== null ? ' in docblock for ' . $cased_function_id : '');

        return $e instanceof IncorrectDocblockException
            ? new MissingDocblockType($message, $location)
            : new InvalidDocblock($message, $location);
    }

    /**
     * Registers the taint a docblock names. What is wrong with it is added to the issues found while scanning.
     *
     * @param list<CodeIssue> $scan_issues
     * @param bool $escaped whether the docblock escapes the taint (see Codebase::getOrRegisterEscapedTaint())
     */
    public static function registerTaint(
        Codebase $codebase,
        string $taint_type,
        CodeLocation $code_location,
        array &$scan_issues,
        bool $escaped = false,
    ): ?int {
        try {
            return $escaped
                ? $codebase->getOrRegisterEscapedTaint($taint_type)
                : $codebase->getOrRegisterTaint($taint_type);
        } catch (RuntimeException $e) {
            $scan_issues[] = new InvalidDocblock($e->getMessage(), $code_location);

            return null;
        }
    }

    /**
     * The taints of `@psalm-taint-source` in the docblock of a $declaration (a constant, a property, a parameter):
     * what reading it is a source of. Null without the annotation, and 0 for `@psalm-taint-source none` where
     * $allows_none (a property: none of the sources of the property it overrides or implements).
     *
     * @param list<CodeIssue> $docblock_issues
     * @param list<CodeIssue> $scan_issues
     */
    public static function getDeclarationTaintSources(
        Codebase $codebase,
        ParsedDocblock $docblock,
        CodeLocation $location,
        string $declaration,
        bool $allows_none,
        array &$docblock_issues,
        array &$scan_issues,
    ): ?int {
        $sources = $docblock->tags['psalm-taint-source'] ?? [];

        if ($sources === []) {
            return null;
        }

        $taints = 0;

        foreach ($sources as $source) {
            $taint_type = DocblockParser::getFirstWord($source);

            if ($allows_none && $taint_type === 'none' && count($sources) === 1) {
                return 0;
            }

            if ($taint_type === '' || $taint_type[0] === '(') {
                $docblock_issues[] = new InvalidDocblock(
                    '@psalm-taint-source of a ' . $declaration . ' expects a taint',
                    $location,
                );

                continue;
            }

            $taints |= self::registerTaint($codebase, $taint_type, $location, $scan_issues) ?? 0;
        }

        return $taints;
    }

    private function registerTaintOfTag(string $taint_type): ?int
    {
        return self::registerTaint($this->codebase, $taint_type, $this->code_location, $this->info->scan_issues);
    }

    /**
     * Reads `@psalm-taint-sink (<conditional>) $param`
     *
     * @return array{name: string, type: string}|null
     * @throws DocblockParseException
     */
    private function readConditionalTaintSink(string $sink): ?array
    {
        $line_parts = CommentAnalyzer::splitDocLine($sink);

        if (!isset($line_parts[1]) || !str_starts_with($line_parts[1], '$')) {
            $this->addIssue('@psalm-taint-sink expects 2 arguments');

            return null;
        }

        return ['name' => $line_parts[1], 'type' => CommentAnalyzer::sanitizeDocblockType($line_parts[0])];
    }

    /**
     * The assertions of the first of $tags the docblock has
     *
     * @return list<array{type: string, param_name: string}>
     */
    private function readAssertions(string ...$tags): array
    {
        foreach ($tags as $tag) {
            if (isset($this->parsed_docblock->tags[$tag])) {
                return $this->readTags($this->parsed_docblock->tags[$tag], self::parseAssertion(...));
            }
        }

        return [];
    }

    /**
     * The taint type and the parameter name of `@psalm-assert-untainted-if-true <taint-type> $<param-name>`
     *
     * @return array{string, string}
     * @throws DocblockParseException
     * @psalm-capabilities read-globals
     */
    private static function parseUntaintedAssertion(string $tag_name, string $assertion): array
    {
        $parts = self::splitWords($assertion);

        if (!isset($parts[1]) || !str_starts_with($parts[1], '$') || $parts[1] === '$') {
            throw new DocblockParseException($tag_name . ' expects a taint type and a parameter');
        }

        return [$parts[0], substr($parts[1], 1)];
    }

    /**
     * @return array{type: string, param_name: string}
     * @throws DocblockParseException
     * @psalm-pure
     */
    private static function parseAssertion(string $assertion): array
    {
        $line_parts = CommentAnalyzer::splitDocLine($assertion);

        if (isset($line_parts[1]) && str_contains($line_parts[1], '(')) {
            $line_parts[1] = self::getCallTarget($assertion, $line_parts[1]);
        }

        [$type, $target] = self::sanitizeAssertionLineParts($line_parts);

        if (self::isPhpSapiAssertionTarget($target)) {
            $target = self::PHP_SAPI_ASSERTION_TARGET;
        } elseif (str_starts_with($target, '$')) {
            $target = substr($target, 1);
        }

        return ['type' => $type, 'param_name' => $target];
    }

    /**
     * The target of an assertion naming a call, which goes on to the first space outside of its parentheses and quotes
     * (`$this->get($ns, 'my app')`): $start is its first word
     *
     * @psalm-pure
     */
    private static function getCallTarget(string $assertion, string $start): string
    {
        $offset = strpos($assertion, $start);

        if ($offset === false) {
            return $start;
        }

        $depth = 0;

        for ($i = $offset, $l = strlen($assertion); $i < $l; ++$i) {
            $char = $assertion[$i];

            if ($char === '"' || $char === '\'') {
                $quote_end = strpos($assertion, $char, $i + 1);

                if ($quote_end === false) {
                    break;
                }

                $i = $quote_end;
            } elseif ($char === '(') {
                ++$depth;
            } elseif ($char === ')') {
                --$depth;
            } elseif ($depth === 0 && ctype_space($char)) {
                break;
            }
        }

        return substr($assertion, $offset, $i - $offset);
    }

    /**
     * @return non-empty-list<string>
     * @psalm-capabilities read-globals
     */
    private static function splitWords(string $text): array
    {
        return preg_split('/\s+/', trim($text)) ?: throw new AssertionError(preg_last_error_msg());
    }

    private function readTaintSinks(): void
    {
        $conditional_sinks = [];

        foreach ($this->parsed_docblock->tags['psalm-taint-sink'] ?? [] as $offset => $sink) {
            $sink = trim($sink);

            // a conditional type: the taints the parameter is a sink of depend on the arguments of the call
            if (str_starts_with($sink, '(')) {
                $conditional_sinks[$offset] = $sink;

                continue;
            }

            $words = self::splitWords($sink);

            if (!isset($words[1])) {
                $this->addIssue('@psalm-taint-sink expects 2 arguments');

                continue;
            }

            $taint = $words[0] === 'none' ? 0 : $this->registerTaintOfTag($words[0]);

            if ($taint !== null) {
                $this->info->taint_sink_params[] = ['name' => $words[1], 'taint' => $taint];
            }
        }

        $this->info->conditional_taint_sink_params = $this->readTags(
            $conditional_sinks,
            $this->readConditionalTaintSink(...),
        );

        // support for MediaWiki taint plugin
        foreach ($this->parsed_docblock->tags['param-taint'] ?? [] as $param) {
            $words = self::splitWords($param);

            if (count($words) === 2 && str_starts_with($words[1], 'exec_')) {
                $taint = $this->registerTaintOfTag(substr($words[1], strlen('exec_')));

                if ($taint !== null) {
                    $this->info->taint_sink_params[] = ['name' => $words[0], 'taint' => $taint];
                }
            }
        }
    }

    private function readTaintSources(): void
    {
        $info = $this->info;
        $conditional_sources = [];
        $return_source_count = 0;

        foreach ($this->parsed_docblock->tags['psalm-taint-source'] ?? [] as $offset => $source) {
            $source = trim($source);

            if (str_starts_with($source, '(')) {
                $conditional_sources[$offset] = $source;
                ++$return_source_count;

                continue;
            }

            $words = self::splitWords($source);
            $target = $words[1] ?? '';

            if (str_starts_with($target, '$')) {
                $taint = $this->registerTaintOfTag($words[0]);
                if ($taint !== null) {
                    $info->taint_source_params[] = ['name' => $target, 'taint' => $taint];
                }

                continue;
            }

            ++$return_source_count;

            $names_keys = str_starts_with($target, 'return[');

            if ($words[0] === 'none' && !$names_keys) {
                $info->no_taint_source = true;
            } elseif ($words[0]) {
                $taint = $this->registerTaintOfTag($words[0]) ?? 0;
                $keys = $names_keys ? self::parseReturnKeys($target) : [];

                if ($keys !== []) {
                    if ($taint !== 0) {
                        $info->taint_source_keys[] = [$keys, $taint];
                    }

                    continue;
                }

                if ($names_keys) {
                    // the whole of what is returned is a source, as the annotation says no key it can read
                    $this->addIssue('@psalm-taint-source expects keys of the return like return[\'key\']');
                }

                $info->taint_source_types |= $taint;
            } else {
                $this->addIssue('@psalm-taint-source expects 1 argument');
            }
        }

        $info->conditional_taint_sources = $this->readTags(
            $conditional_sources,
            ClassLikeDocblockParser::getTagType(...),
        );

        if ($info->no_taint_source && $return_source_count > 1) {
            $this->addIssue('@psalm-taint-source none can\'t be combined with another source');
            $info->no_taint_source = false;
        }

        // a `@psalm-taint-source` naming a parameter says nothing of what the function-like returns
        if ($return_source_count === 0) {
            // support for MediaWiki taint plugin
            foreach ($this->parsed_docblock->tags['return-taint'] ?? [] as $source) {
                $taint_type = DocblockParser::getFirstWord($source);

                if ($taint_type === 'escaped') {
                    $info->removed_taints = [...$info->removed_taints, 'html', 'has_quotes'];
                } elseif ($taint_type && $taint_type !== 'none') {
                    $info->taint_source_types |= $this->registerTaintOfTag($taint_type) ?? 0;
                }
            }
        }
    }

    /**
     * Reads the taint annotations that are neither sinks nor sources
     */
    private function readOtherTaintTags(): void
    {
        $info = $this->info;
        $tags = $this->parsed_docblock->tags;

        foreach ($tags['psalm-taint-unescape'] ?? [] as $taint) {
            $taint = DocblockParser::getFirstWord($taint);

            if ($taint === '') {
                $this->addIssue('@psalm-taint-unescape expects 1 argument');
            } else {
                $info->added_taints[] = $taint;
            }
        }

        $conditional_escapes = [];

        foreach ($tags['psalm-taint-escape'] ?? [] as $offset => $taint) {
            $taint = trim($taint);

            if ($taint === '') {
                $this->addIssue('@psalm-taint-escape expects 1 argument');
            } elseif ($taint[0] === '(') {
                $conditional_escapes[$offset] = $taint;
            } else {
                $info->removed_taints[] = DocblockParser::getFirstWord($taint);
            }
        }

        $info->conditionally_removed_taints = $this->readTags(
            $conditional_escapes,
            ClassLikeDocblockParser::getTagType(...),
        );

        foreach ($tags['psalm-assert-untainted'] ?? [] as $assertion) {
            $words = self::splitWords($assertion);

            $info->assert_untainted_params[] = !str_starts_with($words[0], '$')
                && isset($words[1])
                && str_starts_with($words[1], '$')
                ? [$words[0], $words[1]]
                : [null, $words[0]];
        }

        $info->assert_untainted_if_true_params = $this->readTags(
            $tags['psalm-assert-untainted-if-true'] ?? [],
            static fn(string $tag): array => self::parseUntaintedAssertion('@psalm-assert-untainted-if-true', $tag),
        );
        $info->assert_untainted_if_false_params = $this->readTags(
            $tags['psalm-assert-untainted-if-false'] ?? [],
            static fn(string $tag): array => self::parseUntaintedAssertion('@psalm-assert-untainted-if-false', $tag),
        );

        if (isset($tags['psalm-taint-specialize'])) {
            $info->specialize_call = true;
        }

        if (isset($tags['psalm-return-fresh'])) {
            $info->returns_fresh = true;
        }
    }

    /**
     * Reads a `<type> $name` tag
     *
     * @param 'param'|'param-out'|'param-closure-this'|'global' $tag
     * @return VariableTag|null null when the tag carries no type, or is not in the `<type> $name` shape
     * @throws DocblockParseException
     */
    private function readVariableTag(string $tag, string $text, int $offset, bool $allow_variadic = true): ?array
    {
        $parsed = CommentAnalyzer::parseVariableDocLine($text, $allow_variadic);

        if ($parsed === false) {
            $this->addIssue('Badly-formatted @' . $tag);

            return null;
        }

        if ($parsed === null) {
            return null;
        }

        return [
            // the `...` of a `@param` says that its type is the one of each argument
            'name' => $tag === 'param' ? $parsed['name'] : self::getDocumentedParamName($parsed['name']),
            'type' => $parsed['type'],
            'line_number' => DocblockParser::getTagLineNumber($this->comment, $offset),
            'start' => $offset,
            'end' => $offset + $parsed['type_length'],
            'description' => $parsed['description'],
        ];
    }

    /**
     * @return array{string, int, int}|null the type, its offset and its line
     * @throws IncorrectDocblockException
     * @psalm-capabilities read-props
     */
    private function readThrowsTag(string $throws_entry, int $offset): ?array
    {
        // Take everything up to the first whitespace that is not inside generic parameters or next to
        // a `|`, e.g. `Foo<int, string> | Bar description`
        preg_match(
            '/^(?:[^\s<|]++|(<(?:[^<>]++|(?1))*+>)|(?: |\n *\*?)*\|(?: |\n *\*?)*)++/',
            $throws_entry,
            $matches,
        );
        $throws_class = $matches[0] ?? '';

        if ($throws_class === '') {
            throw new IncorrectDocblockException('Unexpectedly empty @throws');
        }

        // `@throws void` says that nothing is thrown
        if (strtolower($throws_class) === 'void') {
            return null;
        }

        return [$throws_class, $offset, DocblockParser::getTagLineNumber($this->comment, $offset)];
    }

    /**
     * The keys of `return['key']['other']` (quoted with ' or ", or digits), outermost first, or [] if it isn't
     * that
     *
     * @return list<string>
     * @psalm-pure
     */
    private static function parseReturnKeys(string $target): array
    {
        if (preg_match('/^return(?:\[(?:\'[^\'\]]*\'|"[^"\]]*"|\d+)\])+$/', $target) !== 1) {
            return [];
        }

        // `'a']['b'`, split on `][`: the keys can't hold `]`
        $keys = [];
        foreach (explode('][', substr($target, strlen('return['), -1)) as $key) {
            $keys[] = str_starts_with($key, '\'') || str_starts_with($key, '"') ? substr($key, 1, -1) : $key;
        }

        return $keys;
    }

    /**
     * @psalm-pure
     * @param list<string> $line_parts
     * @return array{string, string}&array<int<0, max>, string> $line_parts
     */
    private static function sanitizeAssertionLineParts(array $line_parts): array
    {
        if (count($line_parts) < 2
            || (!str_contains($line_parts[1], '$') && !self::isPhpSapiAssertionTarget($line_parts[1]))
        ) {
            throw new IncorrectDocblockException('Misplaced variable');
        }

        $line_parts[0] = CommentAnalyzer::sanitizeDocblockType($line_parts[0]);

        if (str_starts_with($line_parts[1], '$')) {
            $param_name_parts = explode('->', $line_parts[1]);

            foreach ($param_name_parts as $i => $param_name_part) {
                if (str_ends_with($param_name_part, ')')) {
                    $call_start = (int) strpos($param_name_part, '(');
                    $param_name_parts[$i] = strtolower(substr($param_name_part, 0, $call_start))
                        . substr($param_name_part, $call_start);
                }
            }

            $line_parts[1] = implode('->', $param_name_parts);
        }

        return $line_parts;
    }

    /**
     * Whether an assertion targets the SAPI PHP runs in, `PHP_SAPI` or `php_sapi_name()`, as comparing them inline
     * narrows it (e.g. `@psalm-assert 'cli' PHP_SAPI` on a function that throws outside the command line)
     *
     * @psalm-pure
     */
    private static function isPhpSapiAssertionTarget(string $target): bool
    {
        $target = str_starts_with($target, '\\') ? substr($target, 1) : $target;

        return $target === 'PHP_SAPI' || strtolower($target) === 'php_sapi_name()';
    }

    /**
     * @throws DocblockParseException
     */
    private function readReturnTag(string $return_block, int $offset): null
    {
        if (trim(explode("\n", $return_block, 2)[0]) === '') {
            return null;
        }

        $line_parts = CommentAnalyzer::splitDocLine(trim($return_block));
        $written_type = array_shift($line_parts);
        $type = CommentAnalyzer::sanitizeDocblockType($written_type);

        if (CommentAnalyzer::startsWithMisplacedVariable($type)) {
            throw new IncorrectDocblockException('Misplaced variable');
        }

        if ($type === '' || $type[0] === '{') {
            $this->addIssue('Badly-formatted @return');

            return null;
        }

        $this->info->return_type = $type;
        $this->info->return_type_description = $line_parts !== [] ? implode(' ', $line_parts) : null;
        $this->info->return_type_line_number = DocblockParser::getTagLineNumber($this->comment, $offset);
        $this->info->return_type_start = $offset;
        $this->info->return_type_end = $offset + strlen($written_type);

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    private static function hasDuplicatedReturn(ParsedDocblock $parsed_docblock): bool
    {
        return count($parsed_docblock->tags['return'] ?? []) > 1
            || count($parsed_docblock->tags['psalm-return'] ?? []) > 1
            || count($parsed_docblock->tags['phpstan-return'] ?? []) > 1;
    }

    /**
     * The same name may be documented once per tag kind (`@param` and `@psalm-param`). Which of the duplicated tags
     * is meant is not known, so the parameter keeps the type of the signature; the other parameters keep theirs.
     */
    private function dropDuplicatedParams(): void
    {
        $duplicated_names = [];

        foreach (['param', 'psalm-param', 'phpstan-param'] as $tag) {
            $offsets = $this->parsed_docblock->tags[$tag] ?? [];
            $names = [];

            foreach ($this->info->params as $param) {
                if (!isset($offsets[$param['start']])) {
                    continue;
                }

                $name = self::getDocumentedParamName($param['name']);

                if (isset($names[$name])) {
                    $duplicated_names[$name] = true;
                }

                $names[$name] = true;
            }
        }

        if ($duplicated_names === []) {
            return;
        }

        $this->addIssue('Found duplicated @param or prefixed @param tag');

        $this->info->params = array_values(array_filter(
            $this->info->params,
            static fn(array $param): bool => !isset($duplicated_names[self::getDocumentedParamName($param['name'])]),
        ));
    }

    /**
     * @psalm-pure
     */
    private static function getDocumentedParamName(string $name): string
    {
        return str_starts_with($name, '...') ? substr($name, 3) : $name;
    }

    private function checkUnexpectedTags(): void
    {
        $info = $this->info;
        $parsed_docblock = $this->parsed_docblock;

        if (isset($parsed_docblock->tags['psalm-import-type'])) {
            $info->unexpected_tags['psalm-import-type']['lines'] = self::tagOffsetsToLines(
                array_keys($parsed_docblock->tags['psalm-import-type']),
                $this->comment,
            );
        }

        if (isset($parsed_docblock->combined_tags['var'])) {
            $info->unexpected_tags['var'] = [
                'lines' => self::tagOffsetsToLines(
                    array_keys($parsed_docblock->combined_tags['var']),
                    $this->comment,
                ),
                'suggested_replacement' => 'param',
            ];
        }

        if (isset($parsed_docblock->tags['psalm-consistent-constructor'])) {
            $info->unexpected_tags['psalm-consistent-constructor'] = [
                'lines' => self::tagOffsetsToLines(
                    array_keys($parsed_docblock->tags['psalm-consistent-constructor']),
                    $this->comment,
                ),
                'suggested_replacement' => 'psalm-consistent-constructor on a class level',
            ];
        }
    }

    /**
     * @param list<int> $offsets
     * @return list<int>
     * @psalm-pure
     */
    private static function tagOffsetsToLines(array $offsets, PhpParser\Comment\Doc $comment): array
    {
        $ret = [];
        foreach ($offsets as $offset) {
            $ret[] = DocblockParser::getTagLineNumber($comment, $offset);
        }
        return $ret;
    }
}
