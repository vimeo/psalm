<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Context;

use function in_array;
use function strtolower;

/**
 * What the code that isn't analysed uses: it isn't unused
 *
 * @internal
 */
final class UnanalyzedCodeReferences
{
    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements of a scope the analysis stopped in
     */
    public static function add(StatementsAnalyzer $statements_analyzer, array $stmts, Context $context): void
    {
        $codebase = $statements_analyzer->getCodebase();
        $aliases = $statements_analyzer->getAliases();
        $caller = $context->calling_method_id ?: $statements_analyzer->getFileName();

        foreach ((new PhpParser\NodeFinder())->find($stmts, self::isReference(...)) as $node) {
            if ($node instanceof PhpParser\Node\Name) {
                if (!self::isOwnClassName($node)) {
                    $codebase->addReferenceToClass(
                        strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($node, $aliases)),
                        null,
                        $context,
                    );
                }

                continue;
            }

            if ($node instanceof Expr\MethodCall
                || $node instanceof Expr\NullsafeMethodCall
                || $node instanceof Expr\StaticCall
            ) {
                if ($node->name instanceof PhpParser\Node\Identifier) {
                    $method_name = $node->name->toLowerString();
                    $codebase->analyzer->addMixedMemberName($method_name, $caller);

                    if ($context->self !== null && self::isOnOwnClass($node)) {
                        $codebase->addReferenceToFunctionLike(
                            strtolower($context->self) . '::' . $method_name,
                            null,
                            $context,
                            true,
                        );
                    }
                }
            } elseif (($node instanceof Expr\PropertyFetch
                    || $node instanceof Expr\NullsafePropertyFetch
                    || $node instanceof Expr\StaticPropertyFetch)
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $codebase->analyzer->addMixedMemberName('$' . $node->name->name, $caller);

                if ($context->self !== null && self::isOnOwnClass($node)) {
                    $codebase->addReferenceToProperty(
                        strtolower($context->self),
                        $node->name->name,
                        true,
                        null,
                        $context,
                    );
                }
            }
        }
    }

    /**
     * @psalm-pure
     */
    private static function isOnOwnClass(
        Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall
        |Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $node,
    ): bool {
        if ($node instanceof Expr\StaticCall || $node instanceof Expr\StaticPropertyFetch) {
            return $node->class instanceof PhpParser\Node\Name && self::isOwnClassName($node->class);
        }

        return $node->var instanceof Expr\Variable && $node->var->name === 'this';
    }

    /**
     * @psalm-pure
     */
    private static function isOwnClassName(PhpParser\Node\Name $name): bool
    {
        return in_array(strtolower($name->toString()), ['self', 'static', 'parent'], true);
    }

    /**
     * @psalm-pure
     */
    private static function isReference(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Name
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\StaticCall
            || $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\StaticPropertyFetch;
    }
}
