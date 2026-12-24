<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use Psalm\Exception\DocblockParseException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Type\PurityWildcardPaths;
use Psalm\Storage\Capabilities;

use function array_key_first;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function ltrim;
use function preg_match;
use function rtrim;
use function sort;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class FunctionDocblockManipulator extends DocblockManipulator
{
    /**
     * Manipulators keyed by function-like start offset
     *
     * @var array<string, array<int, FunctionDocblockManipulator>>
     */
    private static array $manipulators = [];

    private readonly int $return_typehint_area_start;

    private ?int $return_typehint_colon_start = null;

    private ?int $return_typehint_start = null;

    private ?int $return_typehint_end = null;

    private ?string $new_php_return_type = null;

    private bool $return_type_is_php_compatible = false;

    private bool $keep_php_return_type = false;

    private ?string $new_phpdoc_return_type = null;

    private ?string $new_psalm_return_type = null;

    /** @var array<string, string> */
    private array $new_php_param_types = [];

    /** @var array<string, string> */
    private array $new_phpdoc_param_types = [];

    /** @var array<string, string> */
    private array $new_psalm_param_types = [];

    /**
     * The variadic params whose new type is the one of all the arguments, not of each
     *
     * @var array<string, true>
     */
    private array $all_arguments_types = [];

    /** @var array<string, int> */
    private array $param_offsets = [];

    /**
     * A bitmask of {@see Capabilities} constants
     *
     * @var CapabilitySet|null
     */
    private ?int $capabilities = null;

    /** @var list<string> */
    private array $throwsExceptions = [];

    /**
     * Where to give the parameters the `_` purity (param name => paths, {@see PurityWildcardPaths})
     *
     * @var array<string, list<string>>
     */
    private array $purity_wildcards = [];

    public static function getForFunction(
        ProjectAnalyzer $project_analyzer,
        string $file_path,
        Closure|Function_|ClassMethod|ArrowFunction $stmt,
    ): FunctionDocblockManipulator {
        $function_start = (int) $stmt->getAttribute('startFilePos');

        if (isset(self::$manipulators[$file_path][$function_start])) {
            // the caller changes it: the one FileManipulationBuffer::restoreEdits() may restore is left alone
            return self::$manipulators[$file_path][$function_start]
                = clone self::$manipulators[$file_path][$function_start];
        }

        $manipulator
            = self::$manipulators[$file_path][$function_start]
            = new self($file_path, $stmt, $project_analyzer);

        return $manipulator;
    }

    private function __construct(
        private readonly string $file_path,
        private readonly Closure|Function_|ClassMethod|ArrowFunction $stmt,
        ProjectAnalyzer $project_analyzer,
    ) {
        $file_contents = $project_analyzer->getCodebase()->getFileContents($file_path);

        parent::__construct($stmt, $file_contents);

        $function_start = (int)$stmt->getAttribute('startFilePos');

        $attributes = $stmt->getAttrGroups();
        foreach ($attributes as $attribute) {
            // if we have attribute groups, we need to consider that the function starts after them
            if ((int) $attribute->getAttribute('endFilePos') > $function_start) {
                $function_start = (int) $attribute->getAttribute('endFilePos');
            }
        }

        foreach ($stmt->params as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable
                && is_string($param->var->name)
            ) {
                $param_start = (int) $param->getAttribute('startFilePos');

                foreach ($param->attrGroups as $attribute) {
                    $param_start = (int) $attribute->getAttribute('endFilePos') + 1;
                }

                $this->param_offsets[$param->var->name] = self::skipComments($file_contents, $param_start);
            }
        }

        if ($stmt instanceof Closure && $stmt->uses) {
            $last_arg_end = (int) $stmt->uses[count($stmt->uses) - 1]->getAttribute('endFilePos') + 1;
        } elseif ($stmt->params) {
            $last_arg_end = (int) $stmt->params[count($stmt->params) - 1]->getAttribute('endFilePos') + 1;
        } else {
            preg_match('~\G(?:/\*.*?\*/|(?://|\#)[^\n]*|[^(])*+\(~s', $file_contents, $matches, 0, $function_start);
            $last_arg_end = $function_start + strlen($matches[0] ?? '');
        }

        $this->return_typehint_area_start = self::skipComments($file_contents, $last_arg_end) + 1;

        $return_type = $stmt->getReturnType();

        if ($return_type) {
            $this->return_typehint_start = (int) $return_type->getAttribute('startFilePos');
            $this->return_typehint_end = (int) $return_type->getAttribute('endFilePos') + 1;

            $this->return_typehint_colon_start = self::skipComments(
                $file_contents,
                $this->return_typehint_area_start,
            );
        }
    }

    /**
     * The position of the first character that is not whitespace, a comma or a part of a comment
     *
     * @psalm-pure
     */
    private static function skipComments(string $file_contents, int $offset): int
    {
        preg_match('~\G(?:[\s,]+|/\*.*?\*/|(?://|\#)[^\n]*)*+~s', $file_contents, $matches, 0, $offset);

        return $offset + strlen($matches[0] ?? '');
    }

    /**
     * Sets the new return type
     *
     * @param ?string $old_php_type the current native type, printed the same way as $php_type
     * @psalm-external-mutation-free
     */
    public function setReturnType(
        ?string $php_type,
        string $new_type,
        string $phpdoc_type,
        bool $is_php_compatible,
        ?string $old_php_type,
    ): void {
        $new_type = str_replace(['<mixed, mixed>', '<array-key, mixed>'], '', $new_type);

        $this->new_php_return_type = $php_type;
        $this->new_phpdoc_return_type = $phpdoc_type;
        $this->new_psalm_return_type = $new_type;
        $this->return_type_is_php_compatible = $is_php_compatible;
        $this->keep_php_return_type = $php_type !== null
            && $old_php_type !== null
            && self::normalizePhpType($php_type) === self::normalizePhpType($old_php_type);
    }

    /**
     * The members of a native type, whatever their order and the case of the names
     *
     * @return list<string>
     * @psalm-pure
     */
    private static function normalizePhpType(string $php_type): array
    {
        $members = [];

        foreach (explode('|', strtolower($php_type)) as $member) {
            $classes = explode('&', trim($member, '()'));
            sort($classes);
            $members[] = implode('&', $classes);
        }

        sort($members);

        return $members;
    }

    /**
     * Sets a new param type
     *
     * @param bool $is_all_arguments_type whether it is the type of all the arguments of a variadic param, not of each
     * @psalm-external-mutation-free
     */
    public function setParamType(
        string $param_name,
        ?string $php_type,
        string $new_type,
        string $phpdoc_type,
        bool $is_php_compatible,
        bool $is_all_arguments_type = false,
    ): void {
        $new_type = str_replace(['<mixed, mixed>', '<array-key, mixed>', '<never, never>'], '', $new_type);

        if ($is_all_arguments_type) {
            $this->all_arguments_types[$param_name] = true;
        }

        if ($php_type !== null && $php_type !== '') {
            // `static` is only allowed in return types, so a native param type
            // containing it anywhere (`?static`, `static|int`, `A&static`) must
            // be dropped entirely and kept in the docblock only
            foreach (self::normalizePhpType($php_type) as $member) {
                if (in_array('static', explode('&', ltrim($member, '?')), true)) {
                    $php_type = '';
                    break;
                }
            }
        }
        if ($php_type) {
            $this->new_php_param_types[$param_name] = $php_type;
        }

        if ($php_type !== $phpdoc_type && !($php_type !== null && $php_type !== '' && $is_php_compatible)) {
            $this->new_phpdoc_param_types[$param_name] = $phpdoc_type;
        }
        if ($php_type !== $new_type && $phpdoc_type !== $new_type) {
            $this->new_psalm_param_types[$param_name] = $new_type;
        }
    }

    /**
     * Gets a new docblock given the existing docblock, if one exists, and the updated return types
     * and/or parameters, or null if there is nothing to change
     */
    private function getDocblock(): ?string
    {
        $docblock = DocblockFixes::apply($this->stmt->getDocComment(), $this->file_path);
        $parsed_docblock = DocblockFixes::parse($docblock);
        $old_tags = $parsed_docblock->tags;

        $this->updateParamTags($parsed_docblock);
        $this->updateParamPurity($parsed_docblock);

        if ($this->capabilities !== null) {
            self::replacePurityTags($parsed_docblock, Capabilities::toFunctionAnnotation($this->capabilities));
        }

        if ($this->throwsExceptions !== []) {
            $parsed_docblock->tags['throws'][] = implode('|', $this->throwsExceptions);
        }

        $this->updateReturnTags($parsed_docblock, $docblock !== null);

        if ($parsed_docblock->tags === $old_tags) {
            return null;
        }

        if (!$parsed_docblock->tags && $parsed_docblock->description === '') {
            return '';
        }

        return $this->renderDocblock($parsed_docblock);
    }

    private function updateParamTags(ParsedDocblock $parsed_docblock): void
    {
        foreach ($this->new_phpdoc_param_types as $param_name => $phpdoc_type) {
            if (!isset($this->new_psalm_param_types[$param_name])) {
                // these tags win over @param, with the type to replace
                foreach (['psalm-param', 'phpstan-param'] as $tag) {
                    $stale_tag = self::findParamTag($parsed_docblock, $tag, $param_name);

                    if ($stale_tag === null) {
                        continue;
                    }

                    unset($parsed_docblock->tags[$tag][$stale_tag['offset']]);

                    if ($parsed_docblock->tags[$tag] === []) {
                        unset($parsed_docblock->tags[$tag]);
                    }

                    $param_tag = self::findParamTag($parsed_docblock, 'param', $param_name);

                    if ($param_tag === null) {
                        $parsed_docblock->tags['param'][] = $phpdoc_type
                            . $stale_tag['name']
                            . $stale_tag['description'];
                    } elseif ($param_tag['description'] === '') {
                        $parsed_docblock->tags['param'][$param_tag['offset']] = $param_tag['text']
                            . $stale_tag['description'];
                    }
                }
            }

            $this->setParamTag($parsed_docblock, 'param', $param_name, $phpdoc_type);
        }

        foreach ($this->new_psalm_param_types as $param_name => $psalm_type) {
            $this->setParamTag($parsed_docblock, 'psalm-param', $param_name, $psalm_type);
        }
    }

    private function updateParamPurity(ParsedDocblock $parsed_docblock): void
    {
        foreach ($this->purity_wildcards as $param_name => $paths) {
            $has_type = false;

            foreach (['psalm-param', 'phpstan-param', 'param'] as $tag) {
                $param_tag = self::findParamTag($parsed_docblock, $tag, $param_name);

                if ($param_tag === null || $param_tag['type'] === '') {
                    continue;
                }

                $has_type = true;
                $new_type = PurityWildcardPaths::addToTypeString($param_tag['type'], $paths);

                if ($new_type !== null) {
                    $parsed_docblock->tags[$tag][$param_tag['offset']] = $new_type
                        . $param_tag['name']
                        . $param_tag['description'];
                }
            }

            $native_type = $this->getParam($param_name)?->type;

            if (!$has_type && $native_type !== null) {
                $new_type = PurityWildcardPaths::addToTypeString(
                    PurityWildcardPaths::getNativeTypeString($native_type) ?? '',
                    $paths,
                );

                if ($new_type !== null) {
                    $this->setParamTag($parsed_docblock, 'param', $param_name, $new_type);
                }
            }
        }
    }

    private function updateReturnTags(ParsedDocblock $parsed_docblock, bool $has_docblock): void
    {
        if ($this->new_phpdoc_return_type === null || $this->new_psalm_return_type === null) {
            return;
        }

        $has_compatible_php_type = $this->new_php_return_type !== null
            && $this->new_php_return_type !== ''
            && $this->return_type_is_php_compatible;

        $description = '';

        foreach (['return', 'psalm-return', 'phpstan-return'] as $tag) {
            $description = self::splitTag(self::getFirstTag($parsed_docblock, $tag) ?? '')[1];

            if ($description !== '') {
                break;
            }
        }

        $new_return_tag = $this->new_phpdoc_return_type . $description;

        if (self::getFirstTag($parsed_docblock, 'return') !== $new_return_tag) {
            //only add the type if it's different than signature or if there's a description
            if ($description !== ''
                || ($this->new_phpdoc_return_type !== $this->new_php_return_type && !$has_compatible_php_type)
            ) {
                self::setFirstTag($parsed_docblock, 'return', $new_return_tag);
            } else {
                unset($parsed_docblock->tags['return']);
            }
        }

        if ($this->new_phpdoc_return_type === $this->new_psalm_return_type) {
            // these tags win over @return, with the type to replace
            unset($parsed_docblock->tags['psalm-return'], $parsed_docblock->tags['phpstan-return']);
        } elseif ($has_docblock || $parsed_docblock->tags || !$has_compatible_php_type) {
            // the native type is enough for a function without a docblock
            self::setFirstTag($parsed_docblock, 'psalm-return', $this->new_psalm_return_type);
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getFirstTag(ParsedDocblock $parsed_docblock, string $tag): ?string
    {
        $texts = $parsed_docblock->tags[$tag] ?? [];

        return $texts === [] ? null : $texts[array_key_first($texts)];
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function setFirstTag(ParsedDocblock $parsed_docblock, string $tag, string $text): void
    {
        $parsed_docblock->tags[$tag] = [array_key_first($parsed_docblock->tags[$tag] ?? []) ?? 0 => $text];
    }

    /**
     * Gives the parameter this type in its tag, which is added if there is none
     */
    private function setParamTag(
        ParsedDocblock $parsed_docblock,
        string $tag,
        string $param_name,
        string $type,
    ): void {
        $param_tag = self::findParamTag($parsed_docblock, $tag, $param_name);

        $name = $param_tag['name'] ?? ' $' . $param_name;

        if ($this->getParam($param_name)?->variadic) {
            // without the `...`, an array is the type of all the arguments
            $name = str_replace('...', '', $name);

            if (!isset($this->all_arguments_types[$param_name])) {
                $name = str_replace('$', '...$', $name);
            }
        }

        if ($param_tag === null) {
            $parsed_docblock->tags[$tag][] = $type . $name;
        } else {
            $parsed_docblock->tags[$tag][$param_tag['offset']] = $type . $name . $param_tag['description'];
        }
    }

    /**
     * The tag of a parameter: its whole text, its type, empty if it has none, its name with the space before it, the
     * `&` and the `...`, and its description with the space before it
     *
     * @return array{offset: int, text: string, type: string, name: string, description: string}|null
     * @psalm-capabilities read-props
     */
    private static function findParamTag(ParsedDocblock $parsed_docblock, string $tag, string $param_name): ?array
    {
        $pattern = '/^([\s*]*(?:&\s*)?(?:\.\.\.\s*)?(?:&\s*)?\$' . $param_name . ')(?![\w\x80-\xff])(.*)$/s';

        foreach ($parsed_docblock->tags[$tag] ?? [] as $offset => $tag_text) {
            [$type, $text] = preg_match($pattern, $tag_text)
                ? ['', ' ' . $tag_text]
                : self::splitTag($tag_text);

            if (preg_match($pattern, $text, $matches) && isset($matches[1], $matches[2])) {
                return [
                    'offset' => $offset,
                    'text' => $tag_text,
                    'type' => $type,
                    'name' => $matches[1],
                    'description' => $matches[2],
                ];
            }
        }

        return null;
    }

    /**
     * The type a tag starts with and the text after it as written, both empty if the type is malformed
     *
     * @return array{string, string}
     * @psalm-pure
     */
    private static function splitTag(string $tag_text): array
    {
        try {
            $parts = CommentAnalyzer::splitDocLine($tag_text);
        } catch (DocblockParseException) {
            return ['', ''];
        }

        $type = $parts[0];

        if (str_starts_with($tag_text, $type)) {
            return [$type, rtrim(substr($tag_text, strlen($type)))];
        }

        // the type lost the comments it had
        return [$type, count($parts) > 1 ? ' ' . implode(' ', array_slice($parts, 1)) : ''];
    }

    /**
     * @return array<int, FileManipulation>
     */
    public static function getManipulationsForFile(string $file_path): array
    {
        if (!isset(self::$manipulators[$file_path])) {
            return [];
        }

        $file_manipulations = [];

        foreach (self::$manipulators[$file_path] as $manipulator) {
            if ($manipulator->keep_php_return_type) {
                // the type is already declared, possibly written in another way
            } elseif ($manipulator->new_php_return_type) {
                if ($manipulator->return_typehint_start && $manipulator->return_typehint_end) {
                    $file_manipulations[$manipulator->return_typehint_start] = new FileManipulation(
                        $manipulator->return_typehint_start,
                        $manipulator->return_typehint_end,
                        $manipulator->new_php_return_type,
                    );
                } else {
                    $file_manipulations[$manipulator->return_typehint_area_start] = new FileManipulation(
                        $manipulator->return_typehint_area_start,
                        $manipulator->return_typehint_area_start,
                        ': ' . $manipulator->new_php_return_type,
                    );
                }
            } elseif ($manipulator->new_php_return_type === ''
                && $manipulator->return_typehint_colon_start
                && $manipulator->new_phpdoc_return_type
                && $manipulator->return_typehint_start
                && $manipulator->return_typehint_end
            ) {
                $file_manipulations[$manipulator->return_typehint_start] = new FileManipulation(
                    $manipulator->return_typehint_colon_start,
                    $manipulator->return_typehint_end,
                    '',
                );
            }

            $new_docblock = $manipulator->getDocblock();

            if ($new_docblock !== null) {
                $file_manipulations[$manipulator->docblock_start] = new FileManipulation(
                    $manipulator->docblock_start,
                    $manipulator->docblock_end,
                    $new_docblock,
                );
            }

            foreach ($manipulator->new_php_param_types as $param_name => $new_php_param_type) {
                if (!isset($manipulator->param_offsets[$param_name])) {
                    continue;
                }

                $param_offset = $manipulator->param_offsets[$param_name];

                $file_manipulations[$param_offset] = new FileManipulation(
                    $param_offset,
                    $param_offset,
                    $new_php_param_type . ' ',
                );
            }
        }

        return $file_manipulations;
    }

    /**
     * @param CapabilitySet $capabilities a bitmask of {@see Capabilities} constants
     * @psalm-external-mutation-free
     */
    public function setCapabilities(int $capabilities): void
    {
        $this->capabilities = $capabilities;
    }

    /**
     * Gives the parameters the `_` purity (`Closure[_]`, `list<Closure[_]>`, `Traversable[_]`) where
     * the paths say ({@see PurityWildcardPaths}).
     *
     * @param array<string, list<string>> $paths_by_param
     * @psalm-external-mutation-free
     */
    public function addPurityWildcards(array $paths_by_param): void
    {
        $this->purity_wildcards = $paths_by_param;
    }

    /**
     * @psalm-mutation-free
     */
    private function getParam(string $param_name): ?Param
    {
        foreach ($this->stmt->params as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable
                && $param->var->name === $param_name
            ) {
                return $param;
            }
        }

        return null;
    }

    /**
     * @param list<string> $exceptions
     * @psalm-external-mutation-free
     */
    public function addThrowsDocblock(array $exceptions): void
    {
        // each class using a trait may find other exceptions in its methods
        if ($this->throwsExceptions !== []) {
            $exceptions = array_values(array_unique([...$this->throwsExceptions, ...$exceptions]));
            // the classes are analysed in any order
            sort($exceptions);
        }

        $this->throwsExceptions = $exceptions;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$manipulators = [];
    }

    /**
     * @param array<string, array<int, FunctionDocblockManipulator>> $manipulators
     * @psalm-capabilities read-props|write-props|read-globals|write-globals
     */
    public static function addManipulators(array $manipulators): void
    {
        // several workers may fix the same file: the one of a trait, and those of the classes using it
        foreach ($manipulators as $file_path => $file_manipulators) {
            foreach ($file_manipulators as $function_start => $manipulator) {
                if (isset(self::$manipulators[$file_path][$function_start])) {
                    self::$manipulators[$file_path][$function_start]->merge($manipulator);
                } else {
                    self::$manipulators[$file_path][$function_start] = $manipulator;
                }
            }
        }
    }

    /**
     * Adds the changes another worker found for the same function
     *
     * @psalm-external-mutation-free
     */
    private function merge(self $other): void
    {
        if ($this->new_phpdoc_return_type === null) {
            $this->new_php_return_type = $other->new_php_return_type;
            $this->new_phpdoc_return_type = $other->new_phpdoc_return_type;
            $this->new_psalm_return_type = $other->new_psalm_return_type;
            $this->return_type_is_php_compatible = $other->return_type_is_php_compatible;
            $this->keep_php_return_type = $other->keep_php_return_type;
        }

        $this->new_php_param_types += $other->new_php_param_types;
        $this->new_phpdoc_param_types += $other->new_phpdoc_param_types;
        $this->new_psalm_param_types += $other->new_psalm_param_types;
        $this->all_arguments_types += $other->all_arguments_types;
        $this->capabilities ??= $other->capabilities;
        $this->purity_wildcards += $other->purity_wildcards;
        $this->addThrowsDocblock($other->throwsExceptions);
    }

    /**
     * @return array<string, array<int, FunctionDocblockManipulator>>
     * @psalm-capabilities read-globals
     */
    public static function getManipulators(): array
    {
        return self::$manipulators;
    }

    /**
     * @param array<string, array<int, FunctionDocblockManipulator>> $manipulators
     * @psalm-capabilities write-globals
     */
    public static function setManipulators(array $manipulators): void
    {
        self::$manipulators = $manipulators;
    }
}
