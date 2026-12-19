<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\PhpVisitor\SimpleNameResolver;
use Psalm\Issue\UndefinedConstant;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Union;

use function assert;
use function dirname;
use function strpos;
use function substr;

/**
 * @internal
 */
final class MagicConstAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Scalar\MagicConst $stmt,
        Context $context,
    ): void {
        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Line) {
            $statements_analyzer->node_data->setType($stmt, Type::getIntRange(1, null));
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Class_) {
            if (!$context->self) {
                IssueBuffer::maybeAdd(
                    new UndefinedConstant(
                        'Cannot get __class__ outside a class',
                        new CodeLocation($statements_analyzer->getSource(), $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                $statements_analyzer->node_data->setType($stmt, Type::getClassString());
            } else {
                $codebase = $statements_analyzer->getCodebase();

                if ($codebase->alter_code) {
                    $codebase->classlikes->handleClassLikeReferenceInMigration(
                        $codebase,
                        $statements_analyzer,
                        $stmt,
                        $context->self,
                        $context,
                    );
                }

                $statements_analyzer->node_data->setType($stmt, Type::getLiteralClassString($context->self));
            }
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Namespace_) {
            $namespace = $statements_analyzer->getNamespace();
            if ($namespace === null) {
                IssueBuffer::maybeAdd(
                    new UndefinedConstant(
                        'Cannot get __namespace__ outside a namespace',
                        new CodeLocation($statements_analyzer->getSource(), $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $statements_analyzer->node_data->setType($stmt, Type::getString($namespace));
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Method
            || $stmt instanceof PhpParser\Node\Scalar\MagicConst\Function_
        ) {
            $source = $statements_analyzer->getSource();
            if ($source instanceof MethodAnalyzer) {
                $method = $source->getFunctionLikeNode();
                assert($method instanceof PhpParser\Node\Stmt\ClassMethod);
                $method_name = SimpleNameResolver::getWrittenMethodName($method);
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::getString($stmt instanceof PhpParser\Node\Scalar\MagicConst\Function_
                        ? $method_name
                        : $source->getFQCLN() . '::' . $method_name),
                );
            } elseif ($source instanceof FunctionAnalyzer) {
                $statements_analyzer->node_data->setType($stmt, Type::getString($source->getCorrectlyCasedMethodId()));
            } elseif ($source instanceof ClosureAnalyzer && ($hook_id = $source->getPropertyHookId()) !== null) {
                // `A::$property::get`, and `$property::get` for __FUNCTION__
                $property_offset = strpos($hook_id, '::$');
                $is_function = $stmt instanceof PhpParser\Node\Scalar\MagicConst\Function_;
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::getString($is_function && $property_offset !== false
                        ? substr($hook_id, $property_offset + 2)
                        : $hook_id),
                );
            } else {
                $statements_analyzer->node_data->setType($stmt, new Union([new TCallableString]));
            }
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Dir) {
            $statements_analyzer->node_data->setType(
                $stmt,
                Type::getString(dirname($statements_analyzer->getSource()->getFilePath())),
            );
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\File) {
            $statements_analyzer->node_data->setType(
                $stmt,
                Type::getString($statements_analyzer->getSource()->getFilePath()),
            );
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Trait_) {
            if ($statements_analyzer->getSource() instanceof TraitAnalyzer) {
                $statements_analyzer->node_data->setType($stmt, new Union([new TNonEmptyString()]));
            } else {
                $statements_analyzer->node_data->setType($stmt, Type::getString());
            }
        }
    }
}
