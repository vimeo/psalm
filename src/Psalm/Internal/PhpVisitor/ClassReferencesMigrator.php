<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;

use function array_fill_keys;
use function array_keys;
use function array_pop;
use function end;
use function explode;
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

    private const NAME = '\\\\?[a-zA-Z_\x80-\xff][\w\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][\w\x80-\xff]*)*';

    private const QUOTED = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"';

    /** @var list<?string> the named class-likes around the node, null if there is none */
    private array $class_names = [];

    /** @var list<array<string, true>> the names of the templates and of the type aliases, in each scope around the node */
    private array $type_names;

    /** @var list<bool> whether each class-like around the node is a trait that no class-like uses */
    private array $unused_trait_flags = [];

    /** @var int the number of unused traits around the node */
    private int $unused_trait_depth = 0;

    /** @var array<lowercase-string, true>|null the traits a class-like uses, directly or through another trait */
    private ?array $used_traits = null;

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly StatementsSource $source,
    ) {
        $file_storage = $codebase->file_storage_provider->get($source->getFilePath());
        $this->type_names = [array_fill_keys(array_keys($file_storage->type_aliases), true)];
    }

    /**
     * @param array<Stmt> $stmts the statements of the file or of the namespace that $source analyses
     */
    public static function migrate(Codebase $codebase, StatementsSource $source, array $stmts): void
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new self($codebase, $source));
        $traverser->traverse($stmts);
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
            $unused_trait = $node instanceof Stmt\Trait_
                && $class_name !== null
                && $this->isUnusedTrait($class_name);
            $this->unused_trait_flags[] = $unused_trait;
            if ($unused_trait) {
                $this->unused_trait_depth++;
            }
        }

        if ($node instanceof Stmt\ClassLike || $node instanceof FunctionLike) {
            $outer_type_names = end($this->type_names);
            $this->type_names[] = self::getTemplateNames($node->getDocComment())
                + ($outer_type_names === false ? [] : $outer_type_names);
        }

        foreach ($node->getComments() as $comment) {
            if ($comment instanceof Doc) {
                $this->migrateDocblock($comment, false, $this->unused_trait_depth > 0);
            }
        }

        if ($node instanceof Stmt\ClassLike) {
            $this->migrateMembers($node);
            if ($node instanceof Stmt\Trait_ && $this->unused_trait_depth > 0) {
                $this->migrateUnusedTraitReferences($node);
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

    /**
     * Whether no class-like in the codebase uses the trait, so the analysis never analyses its methods and
     * properties and does not migrate the names in them.
     */
    private function isUnusedTrait(string $fq_trait_name): bool
    {
        $storage_provider = $this->codebase->classlike_storage_provider;
        if (!$storage_provider->has($fq_trait_name)) {
            return false;
        }
        if ($this->used_traits === null) {
            /** @var list<string> $queue */
            $queue = [];
            foreach ($storage_provider->getAll() as $storage) {
                if ($storage->is_trait) {
                    continue;
                }
                foreach ($storage->used_traits as $used_trait) {
                    $queue[] = strtolower($used_trait);
                }
            }
            $used_traits = [];
            while ($queue) {
                $trait = array_pop($queue);
                if (isset($used_traits[$trait])) {
                    continue;
                }
                $used_traits[$trait] = true;
                if ($storage_provider->has($trait)) {
                    foreach ($storage_provider->get($trait)->used_traits as $nested_trait) {
                        $queue[] = strtolower($nested_trait);
                    }
                }
            }
            /** @var array<lowercase-string, true> $used_traits */
            $this->used_traits = $used_traits;
        }
        return !isset($this->used_traits[strtolower($fq_trait_name)]);
    }

    /**
     * Migrates the names the analysis migrates in the methods and properties of a trait that no class-like uses
     */
    private function migrateUnusedTraitReferences(Stmt\Trait_ $trait): void
    {
        $nodes = (new NodeFinder())->find(
            $trait->stmts,
            static fn(Node $node): bool => $node instanceof Param
                || $node instanceof Stmt\ClassMethod
                || $node instanceof Stmt\Property
                || $node instanceof Stmt\ClassConst
                || $node instanceof Closure
                || $node instanceof ArrowFunction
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
            } elseif ($node instanceof Stmt\ClassMethod
                || $node instanceof Closure
                || $node instanceof ArrowFunction
            ) {
                $this->migrateTypeNode($node->returnType);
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
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->class_names);
            if (array_pop($this->unused_trait_flags)) {
                $this->unused_trait_depth--;
            }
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

        foreach (['template', 'template-covariant', 'template-contravariant'] as $tag) {
            foreach ($tags[$tag] ?? [] as $declaration) {
                $names[DocblockParser::getFirstWord($declaration)] = true;
            }
        }

        return $names;
    }

    /**
     * @param bool $migrates_var whether `@var` is to migrate, as the analysis does not do it
     * @param bool $migrates_analysed whether the tags the analysis migrates are to migrate, as no class uses the trait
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
        $hidden_offsets = self::getHiddenOffsets($tags);

        foreach ($tags as $tag => $declarations) {
            $tag = (string) preg_replace('/^(?:psalm|phpstan)-/', '', (string) $tag);

            foreach ($declarations as $offset => $_) {
                if (in_array($tag, self::ANALYSED_TAGS, true)
                    && !isset($hidden_offsets[$offset])
                    && !$migrates_analysed
                    && !($migrates_var && $tag === 'var')
                ) {
                    continue;
                }

                // up to the next tag or empty line, where DocblockParser ends it
                $declaration = preg_split(
                    '/\n(?=[ \t]*\*?[ \t]*@\w|\s*\n)/',
                    substr($text, $offset - $start, -strlen('*/')),
                    2,
                )[0] ?? '';

                foreach (self::getTypeRanges($tag, $declaration) as $type_offset => $length) {
                    $this->migrateNames(substr($declaration, $type_offset, $length), $offset + $type_offset);
                }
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
                $match = $matches[0] ?? '';

                return str_starts_with($match, '/') ? str_repeat(' ', strlen($match)) : $match;
            },
            $type,
        );
    }

    private function migrateNames(string $type, int $start): void
    {
        $type = self::blankComments($type);

        preg_match_all(
            '~' . self::QUOTED . '|(?<![\w\x80-\xff\\\\$-])(?<!::)(' . self::NAME . ')(?![\w\x80-\xff\\\\-]|\s*\()~',
            $type,
            $matches,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
        );

        foreach ($matches as $match) {
            if (!isset($match[1])) {
                continue;
            }

            [$name, $offset] = $match[1];

            $is_shape_key = preg_match('/\G\??\s*:(?!:)/', $type, $_, 0, $offset + strlen($name)) === 1
                && in_array(substr(rtrim(substr($type, 0, $offset), " \t\r\n*"), -1), ['{', ','], true);

            if (!$is_shape_key && !isset(end($this->type_names)[$name])) {
                $this->migrateName($name, $start + $offset);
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

        if (($may_be_text && !$this->isWrittenLike($name, $storage->name))
            || ($new_fq_class_name === null && $this->isMovedWithItsFile($storage))
        ) {
            return;
        }

        $new_fq_class_name ??= $fq_class_name;

        if (str_starts_with($name, '\\')) {
            $new_name = '\\' . $new_fq_class_name;
        } else {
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

            // the name may still stand for the class, as the alias of an import does
            if (strtolower(Type::getFQCLNFromString($name, new Aliases($namespace, $uses)))
                === strtolower($new_fq_class_name)
            ) {
                return;
            }

            $new_name = Type::getStringFromFQCLN($new_fq_class_name, $namespace, $uses_flipped, null);

            // the new name may already be the one of a template or of a type alias
            if (isset(end($this->type_names)[$new_name])) {
                $new_name = '\\' . $new_fq_class_name;
            }
        }

        if ($new_name !== $name) {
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
     * Whether the namespace that the class around the node declares, which its move renames, is the one of $storage too
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function isMovedWithItsFile(ClassLikeStorage $storage): bool
    {
        $class_name = end($this->class_names);

        if ($class_name === false
            || $class_name === null
            || !isset($this->codebase->classes_to_move[strtolower($class_name)])
        ) {
            return false;
        }

        $class_storage = $this->codebase->classlike_storage_provider->get($class_name);

        return $storage->location?->file_path === $class_storage->location?->file_path
            && $storage->namespace_name_location?->raw_file_start
                === $class_storage->namespace_name_location?->raw_file_start;
    }
}
