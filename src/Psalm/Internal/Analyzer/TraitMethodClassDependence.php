<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use Psalm\Internal\Type\TypeAlias\ClassTypeAlias;
use Psalm\Storage\ClassLikeStorage;

use function array_any;
use function array_values;
use function in_array;
use function preg_match;
use function spl_object_id;
use function strtolower;

/**
 * Whether the analysis of a method of a trait can differ between the classes using the trait. The taint analysis
 * gives the body of one that can't the same nodes for all of them, as there are many.
 *
 * @internal
 */
final class TraitMethodClassDependence
{
    /** What getSelfCalls() returns, set on the method */
    private const SELF_CALLS_ATTRIBUTE = 'traitMethodSelfCalls';

    /**
     * @param array<lowercase-string, true> $checked the methods being checked, which may call each other
     */
    public static function dependsOnClass(
        ClassMethod $method,
        Trait_ $trait,
        ClassLikeStorage $trait_storage,
        ClassLikeStorage $class_storage,
        array &$checked = [],
    ): bool {
        $method_name = strtolower($method->name->name);

        if (isset($checked[$method_name])) {
            return false;
        }

        $checked[$method_name] = true;

        // the types of the method may be those of a template, or those a method it overrides documents
        if (($trait_storage->template_types ?? []) !== []
            || array_any($trait_storage->details?->type_aliases ?? [], static fn(ClassTypeAlias $type): bool => $type->import === null)
            || ($class_storage->details?->suppressed_issues ?? []) !== []
            || ($class_storage->overridden_method_ids[$method_name] ?? []) !== []
        ) {
            return true;
        }

        $self_calls = self::getSelfCalls($method);

        if ($self_calls === null) {
            return true;
        }

        foreach ($self_calls as $called_name) {
            $declaring_method_id = $class_storage->declaring_method_ids[$called_name] ?? null;
            $called_method = $trait->getMethod($called_name);

            if ($called_method?->stmts === null
                || $declaring_method_id === null
                || strtolower($declaring_method_id->fq_class_name) !== strtolower($trait_storage->name)
                // the class may give the name to another method of the trait (`use T { other as called; }`)
                || $declaring_method_id->method_name !== $called_name
                || self::dependsOnClass($called_method, $trait, $trait_storage, $class_storage, $checked)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The methods $method calls on `self`, or null if it uses its class in another way
     *
     * @return list<lowercase-string>|null
     */
    private static function getSelfCalls(ClassMethod $method): ?array
    {
        /** @var list<lowercase-string>|false|null $self_calls */
        $self_calls = $method->getAttribute(self::SELF_CALLS_ATTRIBUTE);

        if ($self_calls === null) {
            $self_calls = self::findSelfCalls($method) ?? false;
            $method->setAttribute(self::SELF_CALLS_ATTRIBUTE, $self_calls);
        }

        return $self_calls === false ? null : $self_calls;
    }

    /**
     * @return list<lowercase-string>|null
     */
    private static function findSelfCalls(ClassMethod $method): ?array
    {
        $self_calls = [];
        $called_classes = [];

        $use_of_class = (new NodeFinder())->findFirst(
            [$method],
            static function (Node $node) use (&$self_calls, &$called_classes): bool {
                foreach ($node->getComments() as $comment) {
                    if (preg_match('/\$this\b|\b(?:self|static|parent)\b/i', $comment->getText()) === 1) {
                        return true;
                    }
                }

                if ($node instanceof Expr\StaticCall
                    && $node->class instanceof Name
                    && $node->class->toLowerString() === 'self'
                    && $node->name instanceof Identifier
                ) {
                    $name = $node->name->toLowerString();
                    $self_calls[$name] = $name;
                    $called_classes[spl_object_id($node->class)] = true;

                    return false;
                }

                if ($node instanceof Name) {
                    return $node->isSpecialClassName() && !isset($called_classes[spl_object_id($node)]);
                }

                if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
                    // the name an import gives the function
                    $function_name = (string) ($node->name->getAttribute('resolvedName') ?? $node->name);

                    return in_array(
                        strtolower($function_name),
                        ['get_called_class', 'get_class', 'get_parent_class'],
                        true,
                    );
                }

                if ($node instanceof Scalar\String_) {
                    return preg_match('/^(?:self|static|parent)(?:::|$)/iD', $node->value) === 1;
                }

                return ($node instanceof Expr\Variable && $node->name === 'this')
                    || $node instanceof Expr\Include_
                    || $node instanceof Scalar\MagicConst\Class_
                    || $node instanceof Scalar\MagicConst\Method;
            },
        );

        return $use_of_class === null ? array_values($self_calls) : null;
    }
}
