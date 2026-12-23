<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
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
use Psalm\Type;

use function array_fill_keys;
use function array_keys;
use function array_pop;
use function end;
use function in_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function rtrim;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * Renames the classes in the docblock tags whose types the analysis does not migrate: those of class-likes
 * (`@mixin`, `@property`, `@extends`...), the assertions, and the references to other code (`@see`). Only the names
 * change, the rest of the tag stays as written.
 *
 * @internal
 */
final class DocblockReferencesMigrator extends NodeVisitorAbstract
{
    /** The tags starting with a type, with or without a `psalm-` or `phpstan-` prefix */
    private const TYPE_TAGS = [
        'mixin', 'extends', 'template-extends', 'inherits', 'implements', 'template-implements', 'use', 'template-use',
        'property', 'property-read', 'property-write', 'require-extends', 'require-implements', 'inheritors', 'sealed',
        'yield', 'param-out', 'param-closure-this', 'self-out', 'this-out', 'if-this-is', 'assert', 'assert-if-true',
        'assert-if-false',
    ];

    private const NAME = '\\\\?[a-zA-Z_\x80-\xff][\w\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][\w\x80-\xff]*)*';

    private const QUOTED = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"';

    /** @var list<?string> the class-likes around the node, null for an anonymous class */
    private array $class_names = [];

    /** @var list<array<string, true>> the names of the templates and of the type aliases, in each scope around the node */
    private array $type_names;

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
            $this->class_names[] = $node->name === null
                ? null
                : Type::getFQCLNFromString($node->name->name, new Aliases($this->source->getNamespace()));
        }

        if ($node instanceof Stmt\ClassLike || $node instanceof FunctionLike) {
            $this->type_names[] = self::getTemplateNames($node->getDocComment())
                + (end($this->type_names) ?: []);
        }

        foreach ($node->getComments() as $comment) {
            if ($comment instanceof Doc) {
                $this->migrateDocblock($comment);
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->class_names);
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

    private function migrateDocblock(Doc $docblock): void
    {
        $text = $docblock->getText();
        $start = $docblock->getStartFilePos();

        // the first word of the tag may also be a URL, a file or the start of a sentence
        preg_match_all(
            '~(?:^[ \t]*(?:/\*)?\*+[ \t]*|\{)@(?:see|link|uses)[ \t]+(' . self::NAME . ')'
                . '(?=::|[\s},;]|\.(?:\s|$)|\*/|$)~m',
            $text,
            $references,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
        );

        foreach ($references as $reference) {
            if (isset($reference[1])) {
                [$name, $offset] = $reference[1];
                $this->migrateName($name, $start + $offset, true);
            }
        }

        foreach (DocComment::parsePreservingLength($docblock, true)->tags as $tag => $declarations) {
            $tag = (string) preg_replace('/^(?:psalm|phpstan)-/', '', (string) $tag);

            foreach ($declarations as $offset => $_) {
                $declaration = substr($text, $offset - $start, -strlen('*/'));

                foreach (self::getTypeRanges($tag, $declaration) as $type_offset => $length) {
                    $this->migrateNames(substr($declaration, $type_offset, $length), $offset + $type_offset);
                }
            }
        }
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
            in_array($tag, self::TYPE_TAGS, true) => '/^[!=\s]*/',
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
     * The return type, the name and the parameters in `static Foo bar(Baz $baz = Baz::A)`, and the return type in
     * `bar(): Foo`
     *
     * @return array<int, int>
     * @psalm-pure
     */
    private static function getMethodRanges(string $declaration): array
    {
        $params = '(?<params>\((?:' . self::QUOTED . '|[^()\'"]|(?&params))*+\))';
        $name = '(?:^|[\s&])(?!(?:im)?(?:pure-)?(?:callable|Closure)\b)[a-zA-Z_\x80-\xff][\w\x80-\xff]*\s*';

        if (preg_match('/' . $name . $params . '/', $declaration, $matches, PREG_OFFSET_CAPTURE) !== 1
            || !isset($matches[0])
        ) {
            return [];
        }

        $end = $matches[0][1] + strlen($matches[0][0]);
        $ranges = [0 => $end];

        if (preg_match('/\G\s*:\s*/', $declaration, $matches, 0, $end) === 1) {
            $offset = $end + strlen($matches[0] ?? '');
            $ranges[$offset] = self::getTypeLength(substr($declaration, $offset));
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
        // splitDocLine() removes the comments
        $text = (string) preg_replace_callback(
            '~' . self::QUOTED . '|//[^\n]*~',
            static fn(array $matches): string => str_starts_with($matches[0], '/')
                ? str_repeat(' ', strlen($matches[0]))
                : $matches[0],
            $text,
        );

        try {
            return strlen(CommentAnalyzer::splitDocLine($text)[0]);
        } catch (DocblockParseException) {
            // the scanner reports it
            return 0;
        }
    }

    private function migrateNames(string $type, int $start): void
    {
        preg_match_all(
            '~' . self::QUOTED . '|//[^\n]*'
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

            $is_shape_key = preg_match('/\G\??\s*:(?!:)/', $type, $_, 0, $offset + strlen($name)) === 1
                && in_array(substr(rtrim(substr($type, 0, $offset), " \t\r\n*"), -1), ['{', ','], true);

            if (!$is_shape_key && !isset(end($this->type_names)[$name])) {
                $this->migrateName($name, $start + $offset, false);
            }
        }
    }

    /**
     * @param bool $may_be_text whether $name may be a word, which only its case tells from a class
     */
    private function migrateName(string $name, int $start, bool $may_be_text): void
    {
        $fq_class_name = Type::getFQCLNFromString($name, $this->source->getAliases());
        $class_storage_provider = $this->codebase->classlike_storage_provider;

        if (!$class_storage_provider->has($fq_class_name)
            || ($may_be_text && $class_storage_provider->get($fq_class_name)->name !== $fq_class_name)
        ) {
            return;
        }

        $new_fq_class_name = $this->codebase->class_transforms[strtolower($fq_class_name)] ?? $fq_class_name;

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
        }

        if ($new_name !== $name) {
            FileManipulationBuffer::add(
                $this->source->getFilePath(),
                [new FileManipulation($start, $start + strlen($name), $new_name)],
            );
        }
    }
}
