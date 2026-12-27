<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\PhpVisitor\PartialApplicationVisitor;
use Psalm\Internal\PhpVisitor\Reflector\TypeHintResolver;
use Psalm\Issue\ParseError;
use Psalm\IssueBuffer;

/**
 * Reports the syntax the parser accepts whatever PHP version is analysed, when that version does not support it
 *
 * @internal
 */
final class SyntaxVersionAnalyzer
{
    public const FIRST_CLASS_CALLABLE = 'First-class callable syntax';
    public const NEW_IN_INITIALIZER = 'new in initializers';
    public const NEW_WITHOUT_PARENTHESES = 'Accessing a new object without parentheses around it';
    public const PROPERTY_HOOKS = 'Property hook syntax';
    public const TYPED_CLASS_CONSTANT = 'Typed class constant syntax';

    /** The PHP version that added each syntax */
    private const PHP_VERSION_IDS = [
        self::FIRST_CLASS_CALLABLE => 8_01_00,
        self::NEW_IN_INITIALIZER => 8_01_00,
        self::NEW_WITHOUT_PARENTHESES => 8_04_00,
        self::PROPERTY_HOOKS => 8_04_00,
        self::TYPED_CLASS_CONSTANT => 8_03_00,
    ];

    /**
     * @param key-of<self::PHP_VERSION_IDS> $syntax
     * @return string|null null if the PHP version supports the syntax
     * @psalm-pure
     */
    public static function getMessage(string $syntax, int $php_version_id): ?string
    {
        $since_php_version_id = self::PHP_VERSION_IDS[$syntax];

        return $php_version_id < $since_php_version_id
            ? $syntax . ' is only available in PHP ' . Codebase::getPhpVersionString($since_php_version_id)
                . ' and later'
            : null;
    }

    public static function analyzeExpression(
        StatementsAnalyzer $statements_analyzer,
        Expr $stmt,
        Context $context,
    ): void {
        // PHP 7 reads an attribute as a comment, and PHP 8 accepts neither syntax in one until PHP 8.5
        if ($context->inside_attribute) {
            return;
        }

        if (($stmt instanceof Expr\FuncCall || $stmt instanceof Expr\MethodCall || $stmt instanceof Expr\StaticCall)
            && $stmt->isFirstClassCallable()
            && $stmt->getAttribute(PartialApplicationVisitor::CALLEE) !== true
        ) {
            self::report(
                self::FIRST_CLASS_CALLABLE,
                $statements_analyzer,
                $stmt,
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $object = match (true) {
            $stmt instanceof Expr\MethodCall,
            $stmt instanceof Expr\NullsafeMethodCall,
            $stmt instanceof Expr\PropertyFetch,
            $stmt instanceof Expr\NullsafePropertyFetch,
            $stmt instanceof Expr\ArrayDimFetch => $stmt->var,
            $stmt instanceof Expr\StaticCall,
            $stmt instanceof Expr\StaticPropertyFetch,
            $stmt instanceof Expr\ClassConstFetch => $stmt->class,
            $stmt instanceof Expr\FuncCall => $stmt->name,
            default => null,
        };

        // the parser drops the parentheses, but the access starts at the opening one
        if ($object instanceof Expr\New_ && $object->getStartFilePos() === $stmt->getStartFilePos()) {
            self::report(
                self::NEW_WITHOUT_PARENTHESES,
                $statements_analyzer,
                $object,
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param array<PhpParser\Node> $nodes the constant expressions of a parameter default, a static variable, a
     *     constant or an attribute
     * @param array<array-key, string> $suppressed_issues
     */
    public static function analyzeInitializer(SourceAnalyzer $source, array $nodes, array $suppressed_issues): void
    {
        // the body of a closure is not part of the initializer
        $node = (new PhpParser\NodeFinder())->findFirst(
            $nodes,
            static fn(PhpParser\Node $node): bool => $node instanceof Expr\New_
                || $node instanceof PhpParser\Node\FunctionLike,
        );

        if ($node instanceof Expr\New_) {
            self::report(self::NEW_IN_INITIALIZER, $source, $node, $suppressed_issues);
        }
    }

    /**
     * @param key-of<self::PHP_VERSION_IDS> $syntax
     * @param array<array-key, string> $suppressed_issues
     */
    private static function report(
        string $syntax,
        SourceAnalyzer $source,
        PhpParser\Node $node,
        array $suppressed_issues,
    ): void {
        $message = self::getMessage(
            $syntax,
            TypeHintResolver::getPhpVersionIdOfHints($source->getCodebase(), $source->getFilePath()),
        );

        if ($message !== null) {
            IssueBuffer::maybeAdd(new ParseError($message, new CodeLocation($source, $node)), $suppressed_issues);
        }
    }
}
