<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_filter;
use function end;
use function is_string;
use function strtolower;

/**
 * Types what the nodes found by SharedVariableWritesVisitor leave in a variable, as far as it can be told before they
 * are analysed
 *
 * @internal
 */
final class SharedVariableWriteAnalyzer
{
    /**
     * @param list<PhpParser\Node> $writes
     */
    public static function addWrittenTypes(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $type,
        string $var_name,
        array $writes,
    ): Union {
        $codebase = $statements_analyzer->getCodebase();
        $writes_offset = false;

        foreach ($writes as $write) {
            if (self::isOffsetWrite($write)) {
                $writes_offset = true;
                continue;
            }

            $written_type = $write instanceof Expr\CallLike
                ? self::getTypeWrittenByCall($statements_analyzer, $context, $write, $var_name)
                : self::getWrittenType($statements_analyzer, $context, $write);

            if ($written_type !== null) {
                $type = Type::combineUnionTypes($type, $written_type, $codebase);
            }
        }

        if (!$writes_offset || $type->hasMixed()) {
            return $type;
        }

        // an offset is written to an array, whose other offsets are not known anymore, to an object or to null, which
        // becomes an array
        $other_types = array_filter(
            $type->getAtomicTypes(),
            static fn(Type\Atomic $atomic): bool => !$atomic instanceof TArray && !$atomic instanceof TKeyedArray,
        );

        if ($other_types === $type->getAtomicTypes() && $type->hasObjectType()) {
            return $type;
        }

        return Type::combineUnionTypes(
            $other_types === [] ? null : $type->setTypes($other_types),
            Type::getArray(),
            $codebase,
        );
    }

    /**
     * @psalm-mutation-free
     */
    private static function isOffsetWrite(PhpParser\Node $write): bool
    {
        return ($write instanceof Expr\Assign
                || $write instanceof Expr\AssignOp
                || $write instanceof Expr\PreInc
                || $write instanceof Expr\PostInc
                || $write instanceof Expr\PreDec
                || $write instanceof Expr\PostDec)
            && $write->var instanceof Expr\ArrayDimFetch;
    }

    private static function getWrittenType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node $write,
    ): Union {
        if ($write instanceof PhpParser\Node\Stmt\Catch_) {
            $caught_types = [];

            foreach ($write->types as $name) {
                $caught_types[] = new TNamedObject(
                    ClassLikeAnalyzer::getFQCLNFromNameObject($name, $statements_analyzer->getAliases()),
                );
            }

            return $caught_types === [] ? Type::getMixed() : new Union($caught_types);
        }

        if ($write instanceof Expr\PreInc || $write instanceof Expr\PostInc) {
            return Type::getInt();
        }

        if ($write instanceof Expr\AssignOp\Concat) {
            return Type::getString();
        }

        if ($write instanceof Expr\AssignOp && !$write instanceof Expr\AssignOp\Coalesce) {
            return new Union([new TInt(), new TFloat()]);
        }

        // foreach, destructuring and references
        if ((!$write instanceof Expr\Assign && !$write instanceof Expr\AssignOp\Coalesce)
            || !$write->var instanceof Expr\Variable
        ) {
            return Type::getMixed();
        }

        $value = $write->expr;

        while ($value instanceof Expr\Assign) {
            $value = $value->expr;
        }

        if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
            return new Union([new TNamedObject('Closure')]);
        }

        if ($value instanceof Expr\New_
            && $value->class instanceof PhpParser\Node\Name
            && $value->class->isSpecialClassName()
        ) {
            $class_name = strtolower($value->class->toString());

            return $context->self !== null && $class_name !== 'parent'
                ? new Union([new TNamedObject($context->self, $class_name === 'static')])
                : Type::getMixed();
        }

        $type = $value instanceof Expr\CallLike && !$value instanceof Expr\New_
            ? self::getDeclaredReturnType($statements_analyzer, $context, $value)
            : SimpleTypeInferer::infer(
                $statements_analyzer->getCodebase(),
                new NodeDataProvider(),
                $value,
                $statements_analyzer->getAliases(),
                fq_classlike_name: $context->self,
            );

        return $type ?? Type::getMixed();
    }

    /**
     * What the call leaves in the variable, null when it is not known to take it by reference
     */
    private static function getTypeWrittenByCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr\CallLike $call,
        string $var_name,
    ): ?Union {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $params = self::getCallee($statements_analyzer, $context, $call)[0]?->params ?? [];
        $last_param = end($params) ?: null;

        foreach ($call->getArgs() as $offset => $arg) {
            if ($arg->value instanceof Expr\Variable && $arg->value->name === $var_name) {
                $param = ArgumentsAnalyzer::getParamOfArg($params, $last_param, $arg, $offset);

                if ($param?->by_ref) {
                    return $param->out_type !== null && !self::containsTemplate($param->out_type)
                        ? $param->out_type
                        : Type::getMixed();
                }
            }
        }

        return null;
    }

    private static function getDeclaredReturnType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr\CallLike $call,
    ): ?Union {
        if ($call->isFirstClassCallable()) {
            return new Union([new TNamedObject('Closure')]);
        }

        [$callee, $class_name] = self::getCallee($statements_analyzer, $context, $call);

        // the templates are bound by the arguments, not analysed yet
        $return_type = $callee?->return_type !== null && !self::containsTemplate($callee->return_type)
            ? $callee->return_type
            : $callee?->signature_return_type;

        if ($return_type === null) {
            return null;
        }

        if ($return_type->isVoid()) {
            return Type::getNull();
        }

        $return_type = TypeExpander::expandUnion(
            $statements_analyzer->getCodebase(),
            $return_type,
            $class_name,
            $class_name,
            null,
        );

        return $call instanceof Expr\NullsafeMethodCall
            ? Type::combineUnionTypes($return_type, Type::getNull())
            : $return_type;
    }

    /**
     * The function or method called, and the class it is called on
     *
     * @return array{?FunctionLikeStorage, ?string}
     */
    private static function getCallee(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr\CallLike $call,
    ): array {
        $codebase = $statements_analyzer->getCodebase();

        if ($call instanceof Expr\FuncCall) {
            $function_id = AssertionFinder::getCalledFunctionId($call, $statements_analyzer);

            return [
                // a native function gets its storage when it is first looked up
                $function_id !== null && $codebase->functions->functionExists($statements_analyzer, $function_id)
                    ? GlobalAnalyzer::getCalleeStorage($codebase, $statements_analyzer, $function_id)
                    : null,
                null,
            ];
        }

        $class_name = null;

        if ($call instanceof Expr\New_ || $call instanceof Expr\StaticCall) {
            if ($call->class instanceof PhpParser\Node\Name) {
                $class_name = match (strtolower($call->class->toString())) {
                    'self', 'static' => $context->self,
                    'parent' => null,
                    default => ClassLikeAnalyzer::getFQCLNFromNameObject(
                        $call->class,
                        $statements_analyzer->getAliases(),
                    ),
                };
            }
        } elseif (($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)
            && $call->var instanceof Expr\Variable
            && is_string($call->var->name)
        ) {
            $object_type = $context->vars_in_scope['$' . $call->var->name] ?? null;

            if ($object_type?->isSingle() && ($object = $object_type->getSingleAtomic()) instanceof TNamedObject) {
                $class_name = $object->value;
            }
        }

        $method_name = $call instanceof Expr\New_ ? '__construct' : null;

        if (!$call instanceof Expr\New_ && $call->name instanceof PhpParser\Node\Identifier) {
            $method_name = $call->name->toLowerString();
        }

        return $class_name !== null && $method_name !== null
            ? [
                GlobalAnalyzer::getCalleeStorage(
                    $codebase,
                    $statements_analyzer,
                    strtolower($class_name) . '::' . $method_name,
                ),
                $class_name,
            ]
            : [null, null];
    }

    private static function containsTemplate(Union $type): bool
    {
        $collector = new TemplateTypeCollector(with_derived: true);
        $collector->traverse($type);

        return $collector->getTemplateTypes() !== [];
    }
}
