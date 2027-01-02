<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\PhpVisitor\Reflector\TemplateTagParser;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use UnexpectedValueException;

use function array_fill_keys;
use function array_keys;
use function array_pop;
use function end;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function preg_split;
use function rtrim;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * Renames the classes where the analysis does not migrate them: in the docblock tags of class-likes (`@mixin`,
 * `@property`, `@extends`...), the assertions, the references to other code (`@see`) and the tags that a `@psalm-` one
 * hides, in the `use` of traits, the cases of enums, and the properties and the constants of traits. Only the names
 * change, the rest stays as written.
 *
 * @internal
 */
final class ClassReferencesMigrator extends NodeVisitorAbstract
{
    /** The tags starting with a type, with or without a `psalm-` or `phpstan-` prefix */
    private const TYPE_TAGS = [
        'mixin', 'extends', 'template-extends', 'inherits', 'implements', 'template-implements', 'use', 'template-use',
        'property', 'property-read', 'property-write', 'require-extends', 'require-implements', 'inheritors', 'sealed',
        'yield', 'param-out', 'param-closure-this', 'self-out', 'this-out', 'if-this-is', 'assert', 'assert-if-true',
        'assert-if-false', 'global', 'scope-this',
    ];

    /** The tags the analysis migrates, unless one with a stronger prefix hides them */
    private const ANALYSED_TAGS = ['param', 'return', 'var'];

    /** The template tags whose bounds and defaults the analysis migrates */
    private const TEMPLATE_TAGS = ['template', 'template-covariant', 'template-contravariant'];

    /** Class tags that ClassLikes migrates separately when moving a method */
    private const MOVED_CLASS_ANALYSED_TAGS = [
        'template', 'template-covariant', 'template-contravariant', 'property', 'property-read', 'property-write',
    ];

    /** Standalone type tags that can use the docblock tokenizer in move mode */
    private const MOVED_CLASS_TYPE_TAGS = [
        'mixin', 'extends', 'template-extends', 'inherits', 'implements', 'template-implements',
    ];

    private const NAME = '\\\\?[a-zA-Z_\x80-\xff][\w\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][\w\x80-\xff]*)*';

    private const QUOTED = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"';

    private const TYPE_SPACE = '(?:\n[ \t]*\*|\s)';

    private const INT_RANGE = '(?<![\w\x80-\xff\\\\$-])(?:(?i:int)|integer)' . self::TYPE_SPACE . '*<[^<>,]+,[^<>]+>';

    private const CONDITIONAL_OPERATOR = '(?<=[\w\x80-\xff)\]>])' . self::TYPE_SPACE
        . '+is(?:' . self::TYPE_SPACE . '+not)?(?=' . self::TYPE_SPACE . ')';

    /** @var list<?string> the named class-likes around the node, null if there is none */
    private array $class_names = [];

    /** @var list<array<string, true>> the names of the templates and of the type aliases, in each scope around the node */
    private array $type_names;

    /** @var list<?string> the trait name of each class-like around the node, null when it is not a trait */
    private array $trait_names = [];

    /** @var list<bool> whether the enclosing trait method is not analysed, empty outside a trait method */
    private array $unanalysed_method_flags = [];

    private ?Aliases $destination_aliases = null;

    /**
     * @param array<lowercase-string, true> $used_traits the traits a class-like uses, directly or through another trait
     * @param array<lowercase-string, true> $analysed_trait_methods the trait methods the analysis migrates
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly StatementsSource $source,
        private readonly array $used_traits,
        private readonly array $analysed_trait_methods,
    ) {
        $file_storage = $codebase->file_storage_provider->get($source->getFilePath());
        $this->type_names = [array_fill_keys(array_keys($file_storage->type_aliases), true)];
    }

    /**
     * @param array<Stmt> $stmts the statements of the file or of the namespace that $source analyses
     */
    public static function migrate(Codebase $codebase, StatementsSource $source, array $stmts): void
    {
        $trait_usage = $codebase->classlikes->getTraitUsageForMigration();

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new self(
            $codebase,
            $source,
            $trait_usage['used_traits'],
            $trait_usage['analysed_trait_methods'],
        ));
        $traverser->traverse($stmts);
    }

    /** Migrate class tags that the analyzer does not rewrite when the surrounding method moves. */
    public static function migrateMovedClassDocblock(
        Codebase $codebase,
        StatementsSource $source,
        Doc $docblock,
        string $destination_class,
    ): void {
        $destination_storage = $codebase->classlike_storage_provider->get($destination_class);
        $aliases = $destination_storage->aliases;
        if ($aliases === null) {
            throw new UnexpectedValueException('Aliases should not be null');
        }

        $trait_usage = $codebase->classlikes->getTraitUsageForMigration();
        $migrator = new self(
            $codebase,
            $source,
            $trait_usage['used_traits'],
            $trait_usage['analysed_trait_methods'],
        );
        [$outer_class] = $codebase->classlikes->getCodeAroundAnonymousClasses($source, null);
        $migrator->class_names = [$outer_class];

        $namespace = $migrator->getMovedNamespace($destination_storage);
        if ($namespace !== null) {
            $aliases = clone $aliases;
            $aliases->namespace = $namespace;
        }

        $migrator->destination_aliases = $aliases;
        $migrator->type_names = [self::getTemplateNames($docblock) + ($migrator->type_names[0] ?? [])];
        $migrator->migrateDocblock($docblock);
    }

    #[Override]
    public function enterNode(Node $node): ?int
    {
        // a namespace has its own `use` statements
        if ($node instanceof Stmt\Namespace_) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof Stmt\ClassLike) {
            $outer_class_name = end($this->class_names);
            $class_name = $node->name === null
                ? ($outer_class_name === false ? null : $outer_class_name)
                : Type::getFQCLNFromString($node->name->name, new Aliases($this->source->getNamespace()));
            $this->class_names[] = $class_name;
            $this->trait_names[] = $node instanceof Stmt\Trait_ ? $class_name : null;
        }

        if ($node instanceof Stmt\ClassMethod) {
            $trait_name = end($this->trait_names);
            $this->unanalysed_method_flags[] = $trait_name !== false
                && $trait_name !== null
                && $this->isUnanalysedMethod($trait_name, $node);
        }

        if ($node instanceof Stmt\ClassLike || $node instanceof FunctionLike) {
            $outer_type_names = end($this->type_names);
            $this->type_names[] = self::getTemplateNames($node->getDocComment())
                + ($outer_type_names === false ? [] : $outer_type_names);
        }

        $migrates_analysed = $this->needsSyntacticMigration($node);

        foreach ($node->getComments() as $comment) {
            if ($comment instanceof Doc) {
                $this->migrateDocblock($comment, false, $migrates_analysed);
            }
        }

        if ($node instanceof Stmt\ClassLike) {
            $this->migrateMembers($node);
            if ($node instanceof Stmt\Trait_) {
                $this->migrateUnanalysedTraitReferences($node);
            }
        }

        return null;
    }

    private function migrateMembers(Stmt\ClassLike $class): void
    {
        $members = $class->getConstants();

        if ($class instanceof Stmt\Trait_) {
            $members = [...$members, ...$class->getProperties()];
        }

        foreach ($members as $member) {
            $docblock = $member->getDocComment();

            if ($docblock !== null) {
                $this->migrateDocblock($docblock, true);
            }
        }

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\EnumCase || ($class instanceof Stmt\Trait_ && in_array($stmt, $members, true))) {
                foreach ((new NodeFinder())->findInstanceOf($stmt, ClassConstFetch::class) as $fetch) {
                    $this->migrateNode($fetch->class);
                }
            } elseif ($stmt instanceof Stmt\TraitUse) {
                foreach ((new NodeFinder())->findInstanceOf($stmt, Name::class) as $trait) {
                    $this->migrateNode($trait);
                }
            }
        }
    }

    /** @psalm-capabilities read-props */
    private function isUnanalysedMethod(string $trait_name, Stmt\ClassMethod $method): bool
    {
        return !isset($this->analysed_trait_methods[strtolower($trait_name . '::' . $method->name->name)]);
    }

    /**
     * Whether the syntactic pass must migrate names skipped by analysis.
     *
     * Analysis decides per method: a trait method is analysed only when a non-trait class-like has it as a
     * declaring method, and trait properties/constants are only migrated when a class-like uses the trait.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function needsSyntacticMigration(Node $node): bool
    {
        $unanalysed_method = end($this->unanalysed_method_flags);
        if ($unanalysed_method !== false) {
            return $unanalysed_method;
        }

        $trait_name = end($this->trait_names);
        if ($trait_name === false || $trait_name === null) {
            return false;
        }

        if ($node instanceof Stmt\ClassLike) {
            return !isset($this->used_traits[strtolower($trait_name)]);
        }

        return false;
    }

    /**
     * Migrates the names the analysis would migrate in the unanalysed members of a trait
     */
    private function migrateUnanalysedTraitReferences(Stmt\Trait_ $trait): void
    {
        $trait_name = end($this->trait_names);
        if ($trait_name === false || $trait_name === null) {
            return;
        }

        $trait_is_used = isset($this->used_traits[strtolower($trait_name)]);
        $unanalysed_stmts = [];

        foreach ($trait->stmts as $stmt) {
            if ($stmt instanceof Stmt\ClassMethod) {
                if ($this->isUnanalysedMethod($trait_name, $stmt)) {
                    $unanalysed_stmts[] = $stmt;
                }
            } elseif ((!$trait_is_used)
                && ($stmt instanceof Stmt\Property || $stmt instanceof Stmt\ClassConst)
            ) {
                $unanalysed_stmts[] = $stmt;
            }
        }

        $nodes = (new NodeFinder())->find(
            $unanalysed_stmts,
            static fn(Node $node): bool => $node instanceof Param
                || $node instanceof FunctionLike
                || $node instanceof Stmt\Property
                || $node instanceof Stmt\ClassConst
                || $node instanceof New_
                || $node instanceof Instanceof_
                || $node instanceof StaticCall
                || $node instanceof ClassConstFetch
                || $node instanceof StaticPropertyFetch
                || $node instanceof Stmt\Catch_
                || $node instanceof Attribute
                || $node instanceof Stmt\Class_,
        );

        foreach ($nodes as $node) {
            if ($node instanceof Param) {
                $this->migrateTypeNode($node->type);
            } elseif ($node instanceof FunctionLike) {
                if (!$node instanceof PropertyHook) {
                    $this->migrateTypeNode($node->getReturnType());
                }
            } elseif ($node instanceof Stmt\Property || $node instanceof Stmt\ClassConst) {
                $this->migrateTypeNode($node->type);
            } elseif ($node instanceof Stmt\Catch_) {
                foreach ($node->types as $type) {
                    $this->migrateNode($type);
                }
            } elseif ($node instanceof Attribute) {
                $this->migrateNode($node->name);
            } elseif ($node instanceof Stmt\Class_) {
                if ($node->extends !== null) {
                    $this->migrateNode($node->extends);
                }
                foreach ($node->implements as $interface) {
                    $this->migrateNode($interface);
                }
            } elseif ($node instanceof New_
                || $node instanceof Instanceof_
                || $node instanceof StaticCall
                || $node instanceof ClassConstFetch
                || $node instanceof StaticPropertyFetch
            ) {
                if ($node->class instanceof Name) {
                    $this->migrateNode($node->class);
                }
            }
        }
    }

    private function migrateTypeNode(?Node $type): void
    {
        if ($type instanceof Name) {
            $this->migrateNode($type);
        } elseif ($type instanceof NullableType) {
            $this->migrateTypeNode($type->type);
        } elseif ($type instanceof UnionType || $type instanceof IntersectionType) {
            foreach ($type->types as $inner_type) {
                $this->migrateTypeNode($inner_type);
            }
        }
    }

    private function migrateNode(Node $name): void
    {
        if ($name instanceof Name) {
            $this->migrateName($name->toCodeString(), $name->getStartFilePos(), false);
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassMethod) {
            array_pop($this->unanalysed_method_flags);
        }

        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->class_names);
            array_pop($this->trait_names);
        }

        if ($node instanceof Stmt\ClassLike || $node instanceof FunctionLike) {
            array_pop($this->type_names);
        }

        return null;
    }

    /**
     * @return array<string, true>
     */
    private static function getTemplateNames(?Doc $docblock): array
    {
        if ($docblock === null) {
            return [];
        }

        $names = [];
        $tags = DocComment::parsePreservingLength($docblock, true)->combined_tags;

        foreach (self::TEMPLATE_TAGS as $tag) {
            foreach ($tags[$tag] ?? [] as $declaration) {
                $names[DocblockParser::getFirstWord($declaration)] = true;
            }
        }

        return $names;
    }

    /**
     * @param bool $migrates_var whether `@var` is to migrate, as the analysis does not do it
     * @param bool $migrates_analysed whether this pass migrates the tags the analysis migrates elsewhere: the member
     *     is in a trait method no class declares, or in a trait no class uses
     */
    private function migrateDocblock(
        Doc $docblock,
        bool $migrates_var = false,
        bool $migrates_analysed = false,
    ): void {
        $text = $docblock->getText();
        $start = $docblock->getStartFilePos();

        // the first word of the tag may also be a URL, a file or the start of a sentence
        preg_match_all(
            '~(?:^[ \t]*(?:/\*)?\*+[ \t]*|\{)@(?:see|link|uses|covers)[ \t]+(' . self::NAME . ')'
                . '(?=::|[\s},;]|\.(?:\s|$)|\*/|$)~m',
            $text,
            $references,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
        );

        foreach ($references as $reference) {
            if (isset($reference[1])) {
                [$name, $offset] = $reference[1];
                $this->migrateName($name, $start + $offset);
            }
        }

        $tags = DocComment::parsePreservingLength($docblock, true)->tags;
        $moving = $this->destination_aliases !== null;
        $hidden_offsets = $moving ? [] : self::getHiddenOffsets($tags);

        foreach ($tags as $tag => $declarations) {
            $tag = (string) preg_replace('/^(?:psalm|phpstan)-/', '', (string) $tag);

            if ($moving && in_array($tag, self::MOVED_CLASS_ANALYSED_TAGS, true)) {
                continue;
            }

            foreach ($declarations as $offset => $_) {
                if (!$moving
                    && !$migrates_analysed
                    && (
                        in_array($tag, self::TEMPLATE_TAGS, true)
                        || (
                            in_array($tag, self::ANALYSED_TAGS, true)
                            && !isset($hidden_offsets[$offset])
                            && !($migrates_var && $tag === 'var')
                        )
                    )
                ) {
                    continue;
                }

                $this->migrateTag($docblock, $tag, $offset);
            }
        }
    }

    private function migrateTag(Doc $docblock, string $tag, int $offset): void
    {
        // up to the next tag or empty line, where DocblockParser ends it
        $declaration = preg_split(
            '/\n(?=[ \t]*\*?[ \t]*@\w|\s*\n)/',
            substr($docblock->getText(), $offset - $docblock->getStartFilePos(), -strlen('*/')),
            2,
        )[0] ?? '';

        foreach (self::getTypeRanges($tag, $declaration) as $type_offset => $length) {
            $type = substr($declaration, $type_offset, $length);
            $start = $offset + $type_offset;
            if ($this->destination_aliases !== null
                && in_array($tag, self::MOVED_CLASS_TYPE_TAGS, true)
            ) {
                $this->migrateTypeTokens($type, $start);
            } else {
                $this->migrateNames($type, $start);
            }
        }
    }

    private function migrateTypeTokens(string $type, int $start): void
    {
        // Keep byte offsets while stripping line prefixes and hiding the integer range bounds.
        $tokenizable_type = (string) preg_replace_callback(
            '~(' . self::QUOTED . ')|(' . self::INT_RANGE . ')|\R[ \t]*\*|[\r\n\t]~',
            static function (array $match): string {
                if (($match[1] ?? '') !== '') {
                    return $match[1];
                }

                $int_range = isset($match[2]) ? 'int' : '';

                return $int_range . str_repeat(' ', strlen($match[0]) - strlen($int_range));
            },
            self::blankComments($type),
        );

        try {
            $tokens = TypeTokenizer::getFullyQualifiedTokens(
                $tokenizable_type,
                $this->source->getAliases(),
                end($this->type_names) ?: [],
            );
        } catch (TypeParseTreeException) {
            // The scanner reports malformed types.
            return;
        }

        foreach ($tokens as $token) {
            $name = $token[2] ?? null;
            $offset = $token[1];

            // An imported constant can have a synthetic spelling in the tokenizer's metadata.
            if ($name !== null && substr($type, $offset, strlen($name)) === $name) {
                $this->migrateName($name, $start + $offset, false);
            }
        }
    }

    /**
     * Where the tags are that another one replaces: `@param A[] $a` before `@psalm-param list<A> $a`
     *
     * @param array<string, array<int, string>> $tags
     * @return array<int, true>
     * @psalm-pure
     */
    private static function getHiddenOffsets(array $tags): array
    {
        $hidden_offsets = [];

        foreach (self::ANALYSED_TAGS as $tag) {
            $declared = [];

            foreach (['psalm-' . $tag, 'phpstan-' . $tag, $tag] as $prefixed_tag) {
                $names = [];

                foreach ($tags[$prefixed_tag] ?? [] as $offset => $declaration) {
                    $has_name = $tag !== 'return' && preg_match(
                        '/\$[\w\x80-\xff]+/',
                        substr($declaration, self::getTypeLength($declaration)),
                        $matches,
                    ) === 1;
                    $name = $has_name ? ($matches[0] ?? '') : '';
                    $names[$name] = true;

                    if (isset($declared[$name])) {
                        $hidden_offsets[$offset] = true;
                    }
                }

                $declared += $names;
            }
        }

        return $hidden_offsets;
    }

    /**
     * Where the types of the tag are in what follows it
     *
     * @return array<int, int> the length of each by its offset
     * @psalm-pure
     */
    private static function getTypeRanges(string $tag, string $declaration): array
    {
        if (in_array($tag, self::TEMPLATE_TAGS, true)) {
            try {
                $types = TemplateTagParser::getWrittenTypes($declaration);
            } catch (DocblockParseException) {
                return [];
            }

            $ranges = [];
            foreach ($types as $offset => $type) {
                $ranges[$offset] = strlen($type);
            }

            return $ranges;
        }

        if ($tag === 'method') {
            return self::getMethodRanges($declaration);
        }

        if ($tag === 'import-type') {
            return preg_match('/^\S+\s+from\s+(?=(\S+))/', $declaration, $matches) === 1
                ? [strlen($matches[0]) => strlen($matches[1])]
                : [];
        }

        $before_type = match (true) {
            $tag === 'type' => '/^[\w\x80-\xff]+\s*=?\s*/',
            $tag === 'check-type' || $tag === 'check-type-exact' => '/^\$[^=]+=\s*/',
            in_array($tag, self::TYPE_TAGS, true), in_array($tag, self::ANALYSED_TAGS, true)
                => '/^[!= \t]*(?:\r?\n[ \t]*\*?[ \t]*)?(?=[^\s*])/',
            default => null,
        };

        if ($before_type === null
            || preg_match($before_type, $declaration, $matches) !== 1
            || !isset($matches[0])
        ) {
            return [];
        }

        $offset = strlen($matches[0]);

        return [$offset => self::getTypeLength(substr($declaration, $offset))];
    }

    /**
     * The return type and the parameters in `static Foo bar(Baz $baz = Baz::A)`, and all of `bar(Baz $baz): Foo`
     *
     * @return array<int, int>
     * @psalm-pure
     */
    private static function getMethodRanges(string $declaration): array
    {
        $offset = preg_match('/^static\s+/', $declaration, $matches) === 1 ? strlen($matches[0]) : 0;
        $length = self::getTypeLength(substr($declaration, $offset));
        $ranges = [$offset => $length];

        $params = '(?<params>\((?:' . self::QUOTED . '|[^()\'"]|(?&params))*+\))';

        if ($length !== 0
            && preg_match(
                '/\G\s*&?\s*[a-zA-Z_\x80-\xff][\w\x80-\xff]*\s*(?:<[^()]*>\s*)?' . $params . '/',
                $declaration,
                $matches,
                PREG_OFFSET_CAPTURE,
                $offset + $length,
            ) === 1
            && isset($matches['params'])
        ) {
            [$params, $params_offset] = $matches['params'];
            $ranges[$params_offset] = strlen($params);
        }

        return $ranges;
    }

    /**
     * The length of the type that $text starts with, 0 if it has an invalid string
     *
     * @psalm-pure
     */
    private static function getTypeLength(string $text): int
    {
        try {
            // splitDocLine() removes the comments
            return strlen(CommentAnalyzer::splitDocLine(self::blankComments($text))[0]);
        } catch (DocblockParseException) {
            // the scanner reports it
            return 0;
        }
    }

    /**
     * Replaces the `//` comments with as many spaces
     *
     * @psalm-pure
     */
    private static function blankComments(string $type): string
    {
        return (string) preg_replace_callback(
            '~' . self::QUOTED . '|//[^\n]*~',
            static function (array $matches): string {
                $match = $matches[0];

                return str_starts_with($match, '/') ? str_repeat(' ', strlen($match)) : $match;
            },
            $type,
        );
    }

    private function migrateNames(string $type, int $start): void
    {
        $type = self::blankComments($type);

        preg_match_all(
            '~' . self::QUOTED . '|' . self::INT_RANGE . '|' . self::CONDITIONAL_OPERATOR
                . '|(?<![\w\x80-\xff\\\\$-])(?<!::)(' . self::NAME . ')(?![\w\x80-\xff\\\\-]|\s*\()~',
            $type,
            $matches,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
        );

        foreach ($matches as $match) {
            if (!isset($match[1])) {
                continue;
            }

            [$name, $offset] = $match[1];

            if (isset(TypeTokenizer::PSALM_RESERVED_WORDS[$name]) || isset(end($this->type_names)[$name])) {
                continue;
            }

            $is_shape_key = preg_match('/\G\??\s*:(?!:)/', $type, $_, 0, $offset + strlen($name)) === 1
                && in_array(substr(rtrim(substr($type, 0, $offset), " \t\r\n*"), -1), ['{', ','], true);

            if (!$is_shape_key) {
                $this->migrateName($name, $start + $offset, $this->destination_aliases === null);
            }
        }
    }

    /**
     * @param bool $may_be_text whether $name may be a word, `a` in `@extends a class`, which only its case tells
     *                          from a class
     */
    private function migrateName(string $name, int $start, bool $may_be_text = true): void
    {
        $fq_class_name = Type::getFQCLNFromString($name, $this->source->getAliases());
        $class_storage_provider = $this->codebase->classlike_storage_provider;

        if (!$class_storage_provider->has($fq_class_name)) {
            return;
        }

        $storage = $class_storage_provider->get($fq_class_name);
        $new_fq_class_name = $this->codebase->class_transforms[strtolower($fq_class_name)] ?? null;

        if ($may_be_text && !$this->isWrittenLike($name, $storage->name)) {
            return;
        }

        $move_and_rename = $this->destination_aliases !== null && $new_fq_class_name !== null;

        if ($new_fq_class_name === null && ($namespace = $this->getMovedNamespace($storage)) !== null) {
            if ($this->destination_aliases === null) {
                return;
            }

            $short_name = ClassLikes::getShortName($fq_class_name);
            $new_fq_class_name = $namespace === '' ? $short_name : $namespace . '\\' . $short_name;
        }

        $new_fq_class_name ??= $fq_class_name;

        if (str_starts_with($name, '\\')) {
            $new_name = '\\' . $new_fq_class_name;
        } else {
            $aliases = $this->destination_aliases;
            if ($aliases === null) {
                $class_name = end($this->class_names);
                [$namespace, $uses_flipped] = ClassLikes::getMigratedNames(
                    $this->codebase,
                    $this->source,
                    $class_name === false ? null : $class_name,
                );
                $uses = [];

                foreach ($uses_flipped as $used_class => $alias) {
                    $uses[strtolower($alias)] = $used_class;
                }

                $aliases = new Aliases($namespace, $uses, uses_flipped: $uses_flipped);
            }

            // the name may still stand for the class, as the alias of an import does
            if (strtolower(Type::getFQCLNFromString($name, $aliases)) === strtolower($new_fq_class_name)) {
                $new_name = $name;
            } else {
                $new_name = Type::getStringFromFQCLN(
                    $new_fq_class_name,
                    $aliases->namespace,
                    $aliases->uses_flipped,
                    null,
                );

                // the new name may already belong to a template, type alias or destination import
                if (isset(end($this->type_names)[$new_name])
                    || strtolower(Type::getFQCLNFromString($new_name, $aliases)) !== strtolower($new_fq_class_name)
                ) {
                    $new_name = '\\' . $new_fq_class_name;
                }
            }
        }

        // The rename pass may have recorded a replacement for the source scope at this same range.
        if ($new_name !== $name || $move_and_rename) {
            FileManipulationBuffer::add(
                $this->source->getFilePath(),
                [new FileManipulation($start, $start + strlen($name), $new_name)],
            );
        }
    }

    /**
     * Whether $name has the case of the import it goes through and of the class
     */
    private function isWrittenLike(string $name, string $fq_class_name): bool
    {
        $parts = explode('\\', $name, 2);
        $import = $this->source->getAliases()->uses[strtolower($parts[0])] ?? null;

        if ($import === null) {
            $written_name = in_array(strtolower($parts[0]), ['', 'namespace'], true) ? $parts[1] ?? '' : $name;

            return str_ends_with('\\' . $fq_class_name, '\\' . $written_name);
        }

        // of two imports of the same class, only the last alias is known as it is written
        $alias = $this->source->getAliasedClassesFlipped()[strtolower($import)] ?? null;

        return ($alias === $parts[0] || str_ends_with('\\' . $import, '\\' . $parts[0]))
            && (!isset($parts[1]) || str_ends_with($fq_class_name, '\\' . $parts[1]));
    }

    /**
     * The new namespace of $storage when moving the enclosing class also moves it
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getMovedNamespace(ClassLikeStorage $storage): ?string
    {
        $class_name = end($this->class_names);
        if ($class_name === false || $class_name === null) {
            return null;
        }

        $destination = $this->codebase->classes_to_move[strtolower($class_name)] ?? null;
        if ($destination === null) {
            return null;
        }

        $class_storage = $this->codebase->classlike_storage_provider->get($class_name);

        return $storage->location?->file_path === $class_storage->location?->file_path
            && $storage->namespace_name_location?->raw_file_start
                === $class_storage->namespace_name_location?->raw_file_start
            ? implode('\\', explode('\\', $destination, -1))
            : null;
    }
}
