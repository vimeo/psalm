<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\MethodIdentifier;

use function in_array;
use function preg_match;
use function strtolower;

/**
 * What the code that isn't analysed uses: it isn't unused
 *
 * The objects it uses aren't known, so a method or property is used when its name is there
 *
 * @internal
 */
final class UnanalyzedCodeReferences
{
    /** Can't start a name, so that this is no name of a member used on a mixed value */
    private const PREFIX = '?';

    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements of a scope the analysis stopped in
     */
    public static function add(StatementsAnalyzer $statements_analyzer, array $stmts, Context $context): void
    {
        $codebase = $statements_analyzer->getCodebase();
        $aliases = $statements_analyzer->getAliases();
        $caller = $context->calling_method_id ?? $statements_analyzer->getFileName();

        foreach ((new PhpParser\NodeFinder())->find($stmts, self::isReference(...)) as $node) {
            $member = null;

            if ($node instanceof PhpParser\Node\Name) {
                if (!in_array(strtolower($node->toString()), ['self', 'static', 'parent'], true)) {
                    $codebase->addReferenceToClass(
                        strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($node, $aliases)),
                        null,
                        $context,
                    );
                }
            } elseif ($node instanceof Expr\New_) {
                self::addReferenceToConstructor($node, $statements_analyzer, $context);
            } elseif ($node instanceof PhpParser\Node\Scalar\String_) {
                // a callable: `'name'` in `[$object, 'name']`, or `'A::name'`
                if (preg_match('/^(?:.*::)?(\w+)$/D', $node->value, $matches) === 1) {
                    $member = strtolower($matches[1]);
                }
            } elseif (($node instanceof Expr\MethodCall
                    || $node instanceof Expr\NullsafeMethodCall
                    || $node instanceof Expr\StaticCall)
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $member = $node->name->toLowerString();
            } elseif (($node instanceof Expr\PropertyFetch
                    || $node instanceof Expr\NullsafePropertyFetch
                    || $node instanceof Expr\StaticPropertyFetch)
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $member = '$' . $node->name->name;
            }

            if ($member !== null) {
                $codebase->analyzer->addMixedMemberName($member, $caller);
                $codebase->analyzer->addMixedMemberName(self::PREFIX . $member, $caller);
            }
        }
    }

    /**
     * @param string $member a method name in lower case, or a property name with its `$`
     * @psalm-mutation-free
     */
    public static function mayUse(Codebase $codebase, string $member): bool
    {
        return $codebase->analyzer->hasMixedMemberName(self::PREFIX . $member);
    }

    private static function addReferenceToConstructor(
        Expr\New_ $node,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
    ): void {
        if (!$node->class instanceof PhpParser\Node\Name) {
            return;
        }

        $codebase = $statements_analyzer->getCodebase();

        $fq_class_name = match (strtolower($node->class->toString())) {
            'self', 'static' => $context->self,
            'parent' => $statements_analyzer->getParentFQCLN(),
            default => ClassLikeAnalyzer::getFQCLNFromNameObject($node->class, $statements_analyzer->getAliases()),
        };

        if ($fq_class_name === null || !$codebase->classlike_storage_provider->has($fq_class_name)) {
            return;
        }

        $constructor_id = $codebase->methods->getDeclaringMethodId(new MethodIdentifier($fq_class_name, '__construct'));

        if ($constructor_id !== null) {
            $codebase->addReferenceToFunctionLike(strtolower((string) $constructor_id), null, $context, true);
        }
    }

    /**
     * @psalm-pure
     */
    private static function isReference(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Name
            || $node instanceof PhpParser\Node\Scalar\String_
            || $node instanceof Expr\New_
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\StaticCall
            || $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\StaticPropertyFetch;
    }
}
