<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Type\PurityWildcardPaths;
use Psalm\Storage\Capabilities;

use function array_key_exists;
use function array_reduce;
use function array_slice;
use function count;
use function explode;
use function implode;
use function is_string;
use function preg_match;
use function reset;
use function rtrim;
use function sort;
use function str_replace;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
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

    private ?string $return_type_description = null;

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
                // the type goes after the attributes and modifiers, before `&` and `...`
                $param_offset = (int) $param->var->getAttribute('startFilePos');

                if ($param->variadic) {
                    $param_offset = (int) strrpos($file_contents, '...', $param_offset - strlen($file_contents));
                }

                if ($param->byRef) {
                    $param_offset = (int) strrpos($file_contents, '&', $param_offset - strlen($file_contents));
                }

                $this->param_offsets[$param->var->name] = $param_offset;
            }
        }

        if ($stmt instanceof Closure && $stmt->uses) {
            $last_arg_end = (int) $stmt->uses[count($stmt->uses) - 1]->getAttribute('endFilePos') + 1;
        } elseif ($stmt->params) {
            $last_arg_end = (int) $stmt->params[count($stmt->params) - 1]->getAttribute('endFilePos') + 1;
        } else {
            $last_arg_end = (int) strpos($file_contents, '(', $function_start) + 1;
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
        ?string $description,
        ?string $old_php_type,
    ): void {
        $new_type = str_replace(['<mixed, mixed>', '<array-key, mixed>'], '', $new_type);

        $this->new_php_return_type = $php_type;
        $this->new_phpdoc_return_type = $phpdoc_type;
        $this->new_psalm_return_type = $new_type;
        $this->return_type_is_php_compatible = $is_php_compatible;
        $this->return_type_description = $description;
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
     * @psalm-external-mutation-free
     */
    public function setParamType(
        string $param_name,
        ?string $php_type,
        string $new_type,
        string $phpdoc_type,
        bool $is_php_compatible,
    ): void {
        $new_type = str_replace(['<mixed, mixed>', '<array-key, mixed>', '<never, never>'], '', $new_type);

        if ($php_type === 'static') {
            $php_type = '';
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
        $docblock = $this->stmt->getDocComment();
        $parsed_docblock = LegacySyntaxFixes::parse($docblock, $this->file_path);

        $modified_docblock = false;

        foreach ($this->new_phpdoc_param_types as $param_name => $phpdoc_type) {
            $found_in_params = false;
            $new_param_block = $phpdoc_type . ' ' . '$' . $param_name;

            if (isset($parsed_docblock->tags['param'])) {
                foreach ($parsed_docblock->tags['param'] as &$param_block) {
                    $doc_parts = CommentAnalyzer::splitDocLine($param_block);

                    // If there's no type
                    if (($doc_parts[0] ?? null) === '$' . $param_name) {
                        // If the parameter has a description add that back
                        if (count($doc_parts) > 1) {
                            $new_param_block .= " ". implode(" ", array_slice($doc_parts, 1));
                        }

                        if ($param_block !== $new_param_block) {
                            $modified_docblock = true;
                        }

                        $param_block = $new_param_block;
                        $found_in_params = true;
                        break;
                    }

                    // If there is a type
                    if (($doc_parts[1] ?? null) === '$' . $param_name) {
                        // If the parameter has a description add that back
                        if (count($doc_parts) > 2) {
                            $new_param_block .= " ". implode(" ", array_slice($doc_parts, 2));
                        }

                        if ($param_block !== $new_param_block) {
                            $modified_docblock = true;
                        }

                        $param_block = $new_param_block;
                        $found_in_params = true;
                        break;
                    }
                }
                unset($param_block);
            }

            if (!$found_in_params) {
                $modified_docblock = true;
                $parsed_docblock->tags['param'][] = $new_param_block;
            }
        }

        foreach ($this->new_psalm_param_types as $param_name => $psalm_type) {
            $found_in_params = false;
            $new_param_block = $psalm_type . ' ' . '$' . $param_name;

            if (isset($parsed_docblock->tags['psalm-param'])) {
                foreach ($parsed_docblock->tags['psalm-param'] as &$param_block) {
                    $doc_parts = CommentAnalyzer::splitDocLine($param_block);

                    if (($doc_parts[1] ?? null) === '$' . $param_name) {
                        if ($param_block !== $new_param_block) {
                            $modified_docblock = true;
                        }

                        $param_block = $new_param_block;
                        $found_in_params = true;
                        break;
                    }
                }
                unset($param_block);
            }

            if (!$found_in_params) {
                $modified_docblock = true;
                $parsed_docblock->tags['psalm-param'][] = $new_param_block;
            }
        }

        foreach ($this->purity_wildcards as $param_name => $paths) {
            $found_in_params = false;

            foreach (['psalm-param', 'phpstan-param', 'param'] as $tag) {
                foreach ($parsed_docblock->tags[$tag] ?? [] as $offset => $param_block) {
                    $doc_parts = CommentAnalyzer::splitDocLine($param_block);

                    if (($doc_parts[1] ?? null) !== '$' . $param_name
                        && ($doc_parts[1] ?? null) !== '...$' . $param_name
                    ) {
                        continue;
                    }

                    $found_in_params = true;
                    $new_type = PurityWildcardPaths::addToTypeString($doc_parts[0], $paths);

                    if ($new_type !== null) {
                        $modified_docblock = true;
                        $parsed_docblock->tags[$tag][$offset] = rtrim(
                            str_replace($doc_parts[0], $new_type, $param_block),
                        );
                    }
                }
            }

            if (!$found_in_params) {
                $new_type = PurityWildcardPaths::addToTypeString($this->getNativeParamType($param_name) ?? '', $paths);

                if ($new_type !== null) {
                    $modified_docblock = true;
                    $parsed_docblock->tags['param'][] = $new_type . ' $' . $param_name;
                }
            }
        }

        $old_phpdoc_return_type = null;
        if (isset($parsed_docblock->tags['return'])) {
            $old_phpdoc_return_type = reset($parsed_docblock->tags['return']);
        }

        if ($this->capabilities !== null) {
            $modified_docblock = true;
            self::replacePurityTags($parsed_docblock, Capabilities::toFunctionAnnotation($this->capabilities));
        }
        if (count($this->throwsExceptions) > 0) {
            $modified_docblock = true;
            $inferredThrowsClause = array_reduce(
                $this->throwsExceptions,
                static fn(string $throwsClause, string $exception) => $throwsClause === ''
                    ? $exception
                    : $throwsClause.'|'.$exception,
                '',
            );
            if (array_key_exists('throws', $parsed_docblock->tags)) {
                $parsed_docblock->tags['throws'][] = $inferredThrowsClause;
            } else {
                $parsed_docblock->tags['throws'] = [$inferredThrowsClause];
            }
        }


        if ($this->new_phpdoc_return_type && $this->new_phpdoc_return_type !== $old_phpdoc_return_type) {
            if (($this->new_phpdoc_return_type !== $this->new_php_return_type
                    && ($this->new_php_return_type === null
                        || $this->new_php_return_type === ''
                        || !$this->return_type_is_php_compatible))
                || $this->return_type_description
            ) {
                //only add the type if it's different than signature or if there's a description
                $modified_docblock = true;
                $parsed_docblock->tags['return'] = [
                    $this->new_phpdoc_return_type
                    . ($this->return_type_description ? (' ' . $this->return_type_description) : ''),
                ];
            } elseif (isset($parsed_docblock->tags['return'])) {
                // a docblock without a @return to remove is left as written
                $modified_docblock = true;
                unset($parsed_docblock->tags['return']);
            }
        }

        $old_psalm_return_type = null;
        if (isset($parsed_docblock->tags['psalm-return'])) {
            $old_psalm_return_type = reset($parsed_docblock->tags['psalm-return']);
        }

        if ($this->new_psalm_return_type
            && $this->new_phpdoc_return_type !== $this->new_psalm_return_type
            && $this->new_psalm_return_type !== $old_psalm_return_type
            // the native type is enough for a function without a docblock
            && ($docblock
                || $modified_docblock
                || $this->new_php_return_type === null
                || $this->new_php_return_type === ''
                || !$this->return_type_is_php_compatible)
        ) {
            $modified_docblock = true;
            $parsed_docblock->tags['psalm-return'] = [$this->new_psalm_return_type];
        }

        if (!$modified_docblock) {
            return null;
        }

        if (!$parsed_docblock->tags && !$parsed_docblock->description) {
            return '';
        }

        return $parsed_docblock->render($this->indentation);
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
     * The native type of the parameter as written.
     */
    private function getNativeParamType(string $param_name): ?string
    {
        foreach ($this->stmt->getParams() as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable
                && $param->var->name === $param_name
                && $param->type !== null
            ) {
                return PurityWildcardPaths::getNativeTypeString($param->type);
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
     * @psalm-external-mutation-free
     */
    public static function addManipulators(array $manipulators): void
    {
        self::$manipulators = [...$manipulators, ...self::$manipulators];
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
