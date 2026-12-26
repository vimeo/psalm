<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use Override;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Stmt\ClassMethod;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\TypeReport\TypeCollector;
use Psalm\Internal\TypeReport\TypeReport;
use Psalm\Internal\TypeReport\TypeSiteVisitor;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterAssignmentAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterAssignmentAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\Plugin\EventHandler\WorkerDataInterface;

/**
 * Writes the types a run infers, for `--type-report`
 *
 * An analysis whose results are dropped has the same events as any other: they are ignored here.
 *
 * @internal
 * @psalm-import-type TypeReportData from TypeReport
 */
final class TypeReporter implements
    BeforeFileAnalysisInterface,
    AfterFileAnalysisInterface,
    AfterFunctionLikeAnalysisInterface,
    AfterExpressionAnalysisInterface,
    AfterAssignmentAnalysisInterface,
    AfterAnalysisInterface,
    WorkerDataInterface
{
    private static ?TypeCollector $collector = null;

    public static function start(Codebase $codebase): TypeReport
    {
        self::$collector = new TypeCollector($codebase);

        return self::$collector->report;
    }

    #[Override]
    public static function beforeAnalyzeFile(BeforeFileAnalysisEvent $event): void
    {
        $source = $event->getStatementsSource();

        // an included file is reported by its own analysis
        if ($source->getRootFilePath() === $source->getFilePath()) {
            self::$collector?->startFile($source->getFilePath(), $event->getStmts());
        }
    }

    #[Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        $source = $event->getStatementsSource();
        $node_data = $source->getNodeTypeProvider();

        if ($source->getRootFilePath() !== $source->getFilePath()) {
            self::$collector?->forgetFile($source->getFilePath());
        } elseif ($node_data instanceof NodeDataProvider) {
            self::$collector?->endFile($source->getFilePath(), $event->getStmts(), $node_data);
        }
    }

    #[Override]
    public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): ?bool
    {
        $function = $event->getStmt();
        $analyzer = $event->getStatementsSource();
        $node_data = $event->getNodeTypeProvider();
        $context = $event->getContext();

        if (self::$collector === null
            || !$analyzer instanceof FunctionLikeAnalyzer
            || !$node_data instanceof NodeDataProvider
            || $function->getStmts() === null
        ) {
            return null;
        }

        if ($context->collect_initializations || IssueBuffer::isRecordingDiscarded()) {
            self::$collector->forgetClassesIn($analyzer->getFilePath(), $function);

            return null;
        }

        self::$collector->getBody($node_data)->give($function, self::$collector->inferReturnType(
            $function,
            $analyzer,
            $node_data,
            $event->getFunctionlikeStorage()->has_yield,
            $context->has_returned,
        ));

        if ($context->self !== null
            && ($function instanceof ClassMethod || TypeCollector::isPropertyHook($function))
        ) {
            self::$collector->addMember($function, $analyzer, $context->self, $node_data);
        }

        return null;
    }

    #[Override]
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        $expr = $event->getExpr();
        $kind = TypeSiteVisitor::getKind($expr);

        $statements_analyzer = $event->getStatementsSource();

        if (self::$collector === null
            || !$statements_analyzer instanceof StatementsAnalyzer
            || ($kind === null && !$expr instanceof Pipe)
            || IssueBuffer::isRecordingDiscarded()
        ) {
            return null;
        }

        $node_data = $statements_analyzer->node_data;
        $body = self::$collector->getBody($node_data);

        if ($kind !== null) {
            $body->setLastAnalysed($kind, $expr);
        } elseif ($node_data->getType($expr->right) === null) {
            // the closure of `|> f(...)` is never created: PHP makes a call, which is analysed last
            $call = $body->getLastExpr();
            $type = $call !== null ? $node_data->getType($call) : null;

            if ($type !== null) {
                $body->give($expr->right, $type);
            }
        }

        return null;
    }

    /**
     * Records what the assigned variable or property holds after the assignment. For an item of an array that is the
     * array.
     */
    #[Override]
    public static function afterAssignmentAnalysis(AfterAssignmentAnalysisEvent $event): void
    {
        if (self::$collector === null || IssueBuffer::isRecordingDiscarded()) {
            return;
        }

        $statements_analyzer = $event->statements_analyzer;
        $container = $event->target;

        while ($container instanceof ArrayDimFetch) {
            $container = $container->var;
        }

        $var_id = ExpressionIdentifier::getExtendedVarId(
            $container,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $type = $var_id !== null ? $event->context->vars_in_scope[$var_id] ?? null : null;
        $type ??= $container === $event->target
            ? $event->assigned_type
            : $statements_analyzer->node_data->getType($container);

        if ($type !== null) {
            self::$collector->getBody($statements_analyzer->node_data)->give($event->target, $type);
        }
    }

    /**
     * @return TypeReportData|array<never, never>
     */
    #[Override]
    public static function getWorkerData(): array
    {
        return self::$collector?->report->getData() ?? [];
    }

    #[Override]
    public static function mergeWorkerData(array $data): void
    {
        /** @var TypeReportData $data */
        self::$collector?->report->addData($data);
    }

    #[Override]
    public static function afterAnalysis(AfterAnalysisEvent $event): void
    {
        $codebase = $event->getCodebase();

        if ($codebase->config->type_report_path !== null) {
            self::$collector?->report->write($codebase->config->type_report_path, $codebase);
        }
    }
}
