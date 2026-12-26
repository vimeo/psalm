<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\Provider\AddRemoveTaints\HtmlFunctionTainter;
use Psalm\Internal\Provider\AddRemoveTaints\JsonFunctionTainter;
use Psalm\Plugin\EventHandler\AddCallTaintsInterface;
use Psalm\Plugin\EventHandler\AddTaintsInterface;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterAssignmentAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeExistenceCheckInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\AfterEveryFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterMethodCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeAddIssueInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeFileAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\ClassFilePathProviderInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterAssignmentAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeExistenceCheckEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Plugin\EventHandler\Event\AfterEveryFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterMethodCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeAddIssueEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\StringInterpreterEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Plugin\EventHandler\StringInterpreterInterface;
use Psalm\Plugin\EventHandler\WorkerDataInterface;
use Psalm\Type\Atomic\TLiteralString;
use Throwable;

use function file_exists;
use function is_bool;
use function is_subclass_of;

/**
 * @internal
 */
final class EventDispatcher
{
    /**
     * Static methods to be called after method checks have completed
     *
     * @var list<class-string<AfterMethodCallAnalysisInterface>>
     */
    private array $after_method_checks = [];

    /**
     * Static methods to be called after project function checks have completed
     *
     * Called after function calls to functions defined in the project.
     *
     * Allows adding of modifications, but not influencing the return type.
     *
     * @var list<class-string<AfterFunctionCallAnalysisInterface>>
     */
    public array $after_function_checks = [];

    /**
     * Static methods to be called after every function call
     *
     * Called after each function call, including php internal functions.
     *
     * Cannot change the call or influence its return type
     *
     * @var list<class-string<AfterEveryFunctionCallAnalysisInterface>>
     */
    public array $after_every_function_checks = [];

    /**
     * Static methods to be called before expression checks are completed
     *
     * @var list<class-string<BeforeExpressionAnalysisInterface>>
     */
    public array $before_expression_checks = [];

    /**
     * Static methods to be called after expression checks have completed
     *
     * @var list<class-string<AfterExpressionAnalysisInterface>>
     */
    public array $after_expression_checks = [];

    /**
     * Static methods to be called after a value was assigned to a target
     *
     * @var list<class-string<AfterAssignmentAnalysisInterface>>
     */
    public array $after_assignment_checks = [];

    /**
     * The handlers that collect data in the worker processes
     *
     * @var list<class-string<WorkerDataInterface>>
     */
    private array $worker_data_handlers = [];

    /**
     * Static methods to be called before statement checks are processed
     *
     * @var list<class-string<BeforeStatementAnalysisInterface>>
     */
    public array $before_statement_checks = [];

    /**
     * Static methods to be called after statement checks have completed
     *
     * @var list<class-string<AfterStatementAnalysisInterface>>
     */
    public array $after_statement_checks = [];

    /**
     * Static methods to be called to get the type of a literal string
     *
     * @var list<class-string<StringInterpreterInterface>>
     */
    public array $string_interpreters = [];

    /**
     * Static methods to be called after classlike exists checks have completed
     *
     * @var list<class-string<AfterClassLikeExistenceCheckInterface>>
     */
    public array $after_classlike_exists_checks = [];

    /**
     * Static methods to be called after classlike checks have completed
     *
     * @var list<class-string<AfterClassLikeAnalysisInterface>>
     */
    private array $after_classlike_checks = [];

    /**
     * Static methods to be called after classlikes have been scanned
     *
     * @var list<class-string<AfterClassLikeVisitInterface>>
     */
    private array $after_visit_classlikes = [];

    /**
     * Static methods to be called after codebase has been populated
     *
     * @var list<class-string<AfterCodebasePopulatedInterface>>
     */
    public array $after_codebase_populated = [];

    /**
     * @var list<class-string<BeforeAddIssueInterface>>
     */
    private array $before_add_issue = [];

    /**
     * Static methods to be called after the analysis has completed
     *
     * @var list<class-string<AfterAnalysisInterface>>
     */
    public array $after_analysis = [];

    /**
     * Static methods to be called after a file has been analyzed
     *
     * @var list<class-string<AfterFileAnalysisInterface>>
     */
    public array $after_file_checks = [];

    /**
     * Static methods to be called before a file is analyzed
     *
     * @var list<class-string<BeforeFileAnalysisInterface>>
     */
    public array $before_file_checks = [];

    /**
     * Static methods to be called to determine the file path of a class
     * not autoloadable using composer, but autoloadable through another autoloader
     * (to avoid actually autoloading and parsing the class).
     *
     * @var list<class-string<ClassFilePathProviderInterface>>
     */
    private array $file_path_provider_interface = [];

    /**
     * Static methods to be called after functionlike checks have completed
     *
     * @var list<class-string<AfterFunctionLikeAnalysisInterface>>
     */
    private array $after_functionlike_checks = [];

    /**
     * Static methods to be called to see if taints should be added
     *
     * @var list<class-string<AddTaintsInterface>>
     */
    private array $add_taints_checks = [];

    /**
     * Static methods to be called to see if taints should be removed
     *
     * @var list<class-string<RemoveTaintsInterface>>
     */
    private array $remove_taints_checks = [];

    /**
     * Whether $add_taints_checks or $remove_taints_checks has the handler of a plugin: those Psalm registers only
     * change the taints of function calls
     */
    public bool $plugins_change_taints = false;

    /**
     * Static methods to be called to see what taints the values going into and coming out of a call take
     *
     * @var list<class-string<AddCallTaintsInterface>>
     */
    private array $add_call_taints_checks = [];

    /**
     * Static methods to be called to see what taints the values going into and coming out of a call lose
     *
     * @var list<class-string<RemoveCallTaintsInterface>>
     */
    private array $remove_call_taints_checks = [];

    /**
     * @param class-string $class
     * @psalm-external-mutation-free
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, AfterMethodCallAnalysisInterface::class)) {
            $this->after_method_checks[] = $class;
        }

        if (is_subclass_of($class, AfterFunctionCallAnalysisInterface::class)) {
            $this->after_function_checks[] = $class;
        }

        if (is_subclass_of($class, AfterEveryFunctionCallAnalysisInterface::class)) {
            $this->after_every_function_checks[] = $class;
        }

        if (is_subclass_of($class, BeforeExpressionAnalysisInterface::class)) {
            $this->before_expression_checks[] = $class;
        }

        if (is_subclass_of($class, AfterExpressionAnalysisInterface::class)) {
            $this->after_expression_checks[] = $class;
        }

        if (is_subclass_of($class, AfterAssignmentAnalysisInterface::class)) {
            $this->after_assignment_checks[] = $class;
        }

        if (is_subclass_of($class, WorkerDataInterface::class)) {
            $this->worker_data_handlers[] = $class;
        }

        if (is_subclass_of($class, BeforeStatementAnalysisInterface::class)) {
            $this->before_statement_checks[] = $class;
        }

        if (is_subclass_of($class, AfterStatementAnalysisInterface::class)) {
            $this->after_statement_checks[] = $class;
        }

        if (is_subclass_of($class, StringInterpreterInterface::class)) {
            $this->string_interpreters[] = $class;
        }

        if (is_subclass_of($class, AfterClassLikeExistenceCheckInterface::class)) {
            $this->after_classlike_exists_checks[] = $class;
        }

        if (is_subclass_of($class, AfterClassLikeAnalysisInterface::class)) {
            $this->after_classlike_checks[] = $class;
        }

        if (is_subclass_of($class, AfterClassLikeVisitInterface::class)) {
            $this->after_visit_classlikes[] = $class;
        }

        if (is_subclass_of($class, AfterCodebasePopulatedInterface::class)) {
            $this->after_codebase_populated[] = $class;
        }

        if (is_subclass_of($class, BeforeAddIssueInterface::class)) {
            $this->before_add_issue[] = $class;
        }

        if (is_subclass_of($class, AfterAnalysisInterface::class)) {
            $this->after_analysis[] = $class;
        }

        if (is_subclass_of($class, AfterFileAnalysisInterface::class)) {
            $this->after_file_checks[] = $class;
        }

        if (is_subclass_of($class, BeforeFileAnalysisInterface::class)) {
            $this->before_file_checks[] = $class;
        }

        if (is_subclass_of($class, AfterFunctionLikeAnalysisInterface::class)) {
            $this->after_functionlike_checks[] = $class;
        }

        if (is_subclass_of($class, AddTaintsInterface::class)) {
            $this->add_taints_checks[] = $class;
            $this->plugins_change_taints = true;
        }

        if (is_subclass_of($class, RemoveTaintsInterface::class)) {
            $this->remove_taints_checks[] = $class;

            if ($class !== HtmlFunctionTainter::class && $class !== JsonFunctionTainter::class) {
                $this->plugins_change_taints = true;
            }
        }

        if (is_subclass_of($class, AddCallTaintsInterface::class)) {
            $this->add_call_taints_checks[] = $class;
        }

        if (is_subclass_of($class, RemoveCallTaintsInterface::class)) {
            $this->remove_call_taints_checks[] = $class;
        }

        if (is_subclass_of($class, ClassFilePathProviderInterface::class)) {
            $this->file_path_provider_interface[] = $class;
        }
    }

    /**
     * Whether scanning a file may call a handler
     *
     * @psalm-mutation-free
     */
    public function hasScanHandlers(): bool
    {
        return $this->after_visit_classlikes !== []
            || $this->string_interpreters !== []
            || $this->before_add_issue !== []
            || $this->file_path_provider_interface !== [];
    }

    /**
     * @psalm-mutation-free
     */
    public function hasAfterMethodCallAnalysisHandlers(): bool
    {
        return $this->after_method_checks !== [];
    }

    public function dispatchAfterMethodCallAnalysis(AfterMethodCallAnalysisEvent $event): void
    {
        foreach ($this->after_method_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterMethodCallAnalysis'],
                        $event,
                        $handler,
                        'AfterMethodCallAnalysis',
                    );
                } else {
                    $handler::afterMethodCallAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterMethodCallAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
    {
        foreach ($this->after_function_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterFunctionCallAnalysis'],
                        $event,
                        $handler,
                        'AfterFunctionCallAnalysis',
                    );
                } else {
                    $handler::afterFunctionCallAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterFunctionCallAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterEveryFunctionCallAnalysis(AfterEveryFunctionCallAnalysisEvent $event): void
    {
        foreach ($this->after_every_function_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterEveryFunctionCallAnalysis'],
                        $event,
                        $handler,
                        'AfterEveryFunctionCallAnalysis',
                    );
                } else {
                    $handler::afterEveryFunctionCallAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterEveryFunctionCallAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchBeforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?false
    {
        foreach ($this->before_expression_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'beforeExpressionAnalysis'],
                        $event,
                        $handler,
                        'BeforeExpressionAnalysis',
                    )
                    : $handler::beforeExpressionAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeExpressionAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAfterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?false
    {
        foreach ($this->after_expression_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterExpressionAnalysis'],
                        $event,
                        $handler,
                        'AfterExpressionAnalysis',
                    )
                    : $handler::afterExpressionAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterExpressionAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchBeforeStatementAnalysis(BeforeStatementAnalysisEvent $event): ?false
    {
        foreach ($this->before_statement_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'beforeStatementAnalysis'],
                        $event,
                        $handler,
                        'BeforeStatementAnalysis',
                    )
                    : $handler::beforeStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeStatementAnalysisInterface::class, $handler);
                throw $e;
            }
        }
        return null;
    }

    public function dispatchAfterStatementAnalysis(AfterStatementAnalysisEvent $event): ?false
    {
        foreach ($this->after_statement_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterStatementAnalysis'],
                        $event,
                        $handler,
                        'AfterStatementAnalysis',
                    )
                    : $handler::afterStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterStatementAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchStringInterpreter(StringInterpreterEvent $event): ?TLiteralString
    {
        foreach ($this->string_interpreters as $handler) {
            try {
                if ($type = Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'getTypeFromValue'], $event, $handler, 'StringInterpreter')
                    : $handler::getTypeFromValue($event)
                ) {
                    return $type;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, StringInterpreterInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAfterClassLikeExistenceCheck(AfterClassLikeExistenceCheckEvent $event): void
    {
        foreach ($this->after_classlike_exists_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterClassLikeExistenceCheck'],
                        $event,
                        $handler,
                        'AfterClassLikeExistenceCheck',
                    );
                } else {
                    $handler::afterClassLikeExistenceCheck($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterClassLikeExistenceCheckInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterClassLikeAnalysis(AfterClassLikeAnalysisEvent $event): void
    {
        foreach ($this->after_classlike_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterStatementAnalysis'],
                        $event,
                        $handler,
                        'AfterClassLikeAnalysis',
                    )
                    : $handler::afterStatementAnalysis($event)) === false
                ) {
                    return;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterClassLikeAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        foreach ($this->after_visit_classlikes as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'afterClassLikeVisit'], $event, $handler, 'AfterClassLikeVisit');
                } else {
                    $handler::afterClassLikeVisit($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterClassLikeVisitInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
    {
        foreach ($this->after_codebase_populated as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterCodebasePopulated'],
                        $event,
                        $handler,
                        'AfterCodebasePopulated',
                    );
                } else {
                    $handler::afterCodebasePopulated($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterCodebasePopulatedInterface::class, $handler);
                throw $e;
            }
        }
    }

    /** @psalm-mutation-free */
    public function hasBeforeAddIssueHandlers(): bool
    {
        return $this->before_add_issue !== [];
    }

    public function dispatchBeforeAddIssue(BeforeAddIssueEvent $event): ?bool
    {
        foreach ($this->before_add_issue as $handler) {
            try {
                $result = Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'beforeAddIssue'], $event, $handler, 'BeforeAddIssue')
                    : $handler::beforeAddIssue($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeAddIssueInterface::class, $handler);
                throw $e;
            }
            if (is_bool($result)) {
                return $result;
            }
        }
        return null;
    }

    public function dispatchAfterAssignmentAnalysis(AfterAssignmentAnalysisEvent $event): void
    {
        foreach ($this->after_assignment_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed(
                        [$handler, 'afterAssignmentAnalysis'],
                        $event,
                        $handler,
                        'AfterAssignmentAnalysis',
                    );
                } else {
                    $handler::afterAssignmentAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterAssignmentAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    /**
     * @return array<class-string<WorkerDataInterface>, array>
     */
    public function getWorkerData(): array
    {
        $data = [];

        foreach ($this->worker_data_handlers as $handler) {
            try {
                $data[$handler] = $handler::getWorkerData();
            } catch (Throwable $e) {
                CrashContext::recordHook($e, WorkerDataInterface::class, $handler);
                throw $e;
            }
        }

        return $data;
    }

    /**
     * @param array<class-string<WorkerDataInterface>, array> $data
     */
    public function mergeWorkerData(array $data): void
    {
        foreach ($data as $handler => $handler_data) {
            try {
                $handler::mergeWorkerData($handler_data);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, WorkerDataInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterAnalysis(AfterAnalysisEvent $event): void
    {
        foreach ($this->after_analysis as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'afterAnalysis'], $event, $handler, 'AfterAnalysis');
                } else {
                    $handler::afterAnalysis($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchAfterFileAnalysis(AfterFileAnalysisEvent $event): void
    {
        foreach ($this->after_file_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'afterAnalyzeFile'], $event, $handler, 'AfterFileAnalysis');
                } else {
                    $handler::afterAnalyzeFile($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterFileAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    public function dispatchBeforeFileAnalysis(BeforeFileAnalysisEvent $event): void
    {
        foreach ($this->before_file_checks as $handler) {
            try {
                if (Perf\Collector::$enabled) {
                    Perf\Collector::timed([$handler, 'beforeAnalyzeFile'], $event, $handler, 'BeforeFileAnalysis');
                } else {
                    $handler::beforeAnalyzeFile($event);
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, BeforeFileAnalysisInterface::class, $handler);
                throw $e;
            }
        }
    }

    /**
     * The first existing file a handler gives for a class
     */
    public function dispatchClassFilePath(string $class): ?string
    {
        foreach ($this->file_path_provider_interface as $handler) {
            try {
                /** @psalm-suppress ArgumentTypeCoercion */
                $file_path = Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'getClassFilePath'], $class, $handler, 'ClassFilePathProvider')
                    : $handler::getClassFilePath($class);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, ClassFilePathProviderInterface::class, $handler);
                throw $e;
            }

            if ($file_path !== null && file_exists($file_path)) {
                return $file_path;
            }
        }

        return null;
    }

    public function dispatchAfterFunctionLikeAnalysis(AfterFunctionLikeAnalysisEvent $event): ?false
    {
        foreach ($this->after_functionlike_checks as $handler) {
            try {
                if ((Perf\Collector::$enabled
                    ? Perf\Collector::timed(
                        [$handler, 'afterStatementAnalysis'],
                        $event,
                        $handler,
                        'AfterFunctionLikeAnalysis',
                    )
                    : $handler::afterStatementAnalysis($event)) === false
                ) {
                    return false;
                }
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AfterFunctionLikeAnalysisInterface::class, $handler);
                throw $e;
            }
        }

        return null;
    }

    public function dispatchAddTaints(AddRemoveTaintsEvent $event): int
    {
        $added_taints = 0;

        foreach ($this->add_taints_checks as $handler) {
            try {
                $added_taints |= Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'addTaints'], $event, $handler, 'AddTaints')
                    : $handler::addTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AddTaintsInterface::class, $handler);
                throw $e;
            }
        }

        return $added_taints;
    }

    public function dispatchRemoveTaints(AddRemoveTaintsEvent $event): int
    {
        $removed_taints = 0;

        foreach ($this->remove_taints_checks as $handler) {
            try {
                $removed_taints |= Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'removeTaints'], $event, $handler, 'RemoveTaints')
                    : $handler::removeTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, RemoveTaintsInterface::class, $handler);
                throw $e;
            }
        }

        return $removed_taints;
    }

    /**
     * The taints the handlers add to and remove from a value going into or coming out of a call
     *
     * @return array{int, int} added, removed
     */
    public function dispatchAddRemoveCallTaints(AddRemoveCallTaintsEvent $event): array
    {
        $added_taints = 0;
        foreach ($this->add_call_taints_checks as $handler) {
            try {
                $added_taints |= Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'addCallTaints'], $event, $handler, 'AddCallTaints')
                    : $handler::addCallTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, AddCallTaintsInterface::class, $handler);
                throw $e;
            }
        }

        $removed_taints = 0;
        foreach ($this->remove_call_taints_checks as $handler) {
            try {
                $removed_taints |= Perf\Collector::$enabled
                    ? Perf\Collector::timed([$handler, 'removeCallTaints'], $event, $handler, 'RemoveCallTaints')
                    : $handler::removeCallTaints($event);
            } catch (Throwable $e) {
                CrashContext::recordHook($e, RemoveCallTaintsInterface::class, $handler);
                throw $e;
            }
        }

        return [$added_taints, $removed_taints];
    }
}
