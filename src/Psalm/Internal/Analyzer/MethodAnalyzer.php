<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use LogicException;
use PhpParser;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodVisibilityAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidEnumMethod;
use Psalm\Issue\InvalidStaticInvocation;
use Psalm\Issue\MethodSignatureMustOmitReturnType;
use Psalm\Issue\NonStaticSelfCall;
use Psalm\Issue\UndefinedMagicMethod;
use Psalm\Issue\UndefinedMethod;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use UnexpectedValueException;

use function in_array;
use function is_string;
use function strtolower;

/**
 * @internal
 * @extends FunctionLikeAnalyzer<PhpParser\Node\Stmt\ClassMethod>
 */
final class MethodAnalyzer extends FunctionLikeAnalyzer
{
    use UnserializeMemoryUsageSuppressionTrait;
    // https://github.com/php/php-src/blob/a83923044c48982c80804ae1b45e761c271966d3/Zend/zend_enum.c#L77-L95
    private const FORBIDDEN_ENUM_METHODS = [
        '__construct',
        '__destruct',
        '__clone',
        '__get',
        '__set',
        '__unset',
        '__isset',
        '__tostring',
        '__debuginfo',
        '__serialize',
        '__unserialize',
        '__sleep',
        '__wakeup',
        '__set_state',
    ];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        PhpParser\Node\Stmt\ClassMethod $function,
        SourceAnalyzer $source,
        ?MethodStorage $storage = null,
    ) {
        if (!$storage) {
            $codebase = $source->getCodebase();

            $method_name_lc = strtolower((string) $function->name);

            $source_fqcln = (string) $source->getFQCLN();

            $source_fqcln_lc = strtolower($source_fqcln);

            $method_id = new MethodIdentifier($source_fqcln, $method_name_lc);

            try {
                $storage = $codebase->methods->getStorage($method_id);
            } catch (UnexpectedValueException $e) {
                $class_storage = $codebase->classlike_storage_provider->get($source_fqcln_lc);

                if (!$class_storage->parent_classes) {
                    throw $e;
                }

                $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

                if (!$declaring_method_id) {
                    throw $e;
                }

                // happens for fake constructors
                $storage = $codebase->methods->getStorage($declaring_method_id);
            }
        }

        parent::__construct($function, $source, $storage);
    }

    /**
     * Analyses the method as called on `$this` by the constructor whose initialisations $context collects. A body that
     * depends on nothing of `$this` initialises nothing, and has the same issues whatever the class of the object is:
     * it is analysed once.
     */
    public function collectInitializations(Context $context): void
    {
        $self = $context->self ?? (string) $this->getFQCLN();
        $body_id = $self . ' ' . (string) $this->getMethodId();

        // where the constructor returns depends on whether the method does
        if ($context->constructor_exits === null && (self::$bodies_without_this[$body_id] ?? false)) {
            self::forgetLocalVariables($context);

            return;
        }

        if ($this->source instanceof TraitAnalyzer) {
            ClosureAnalyzer::resetInferredParamTypesInRange(
                $this->codebase,
                $this->getFilePath(),
                $this->function->getStartFilePos(),
                $this->function->getEndFilePos(),
            );
        }

        $this->analyze($context, new NodeDataProvider(), null, true);

        // issues being recorded may be dropped
        if (!IssueBuffer::isRecording()) {
            self::$bodies_without_this[$body_id] ??= !$this->mayDependOnThis(
                $this->codebase->classlike_storage_provider->get($self),
            );
        }
    }

    private function mayDependOnThis(ClassLikeStorage $class_storage): bool
    {
        // the templates and `static` of the docblock of a param, which can be inherited, are those of the object
        return !$this->storage instanceof MethodStorage
            || $this->storage->has_docblock_param_types
            || ($class_storage->overridden_method_ids[strtolower($this->function->name->name)] ?? []) !== []
            || (new NodeFinder())->findFirst(
                $this->function->getStmts() ?? [],
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\StaticCall
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || $node instanceof PhpParser\Node\Expr\Eval_
                    || ($node instanceof PhpParser\Node\Expr\Variable
                        && (!is_string($node->name) || $node->name === 'this')),
            ) !== null;
    }

    /**
     * Determines whether a given method is static or not
     *
     * @param  array<string>   $suppressed_issues
     */
    public static function checkStatic(
        MethodIdentifier $method_id,
        bool $self_call,
        bool $is_context_dynamic,
        Codebase $codebase,
        CodeLocation $code_location,
        array $suppressed_issues,
        ?bool &$is_dynamic_this_method = false,
    ): void {
        $codebase_methods = $codebase->methods;

        if ($method_id->fq_class_name === 'Closure'
            && $method_id->method_name === 'fromcallable'
        ) {
            return;
        }

        $original_method_id = $method_id;

        $method_id = $codebase_methods->getDeclaringMethodId($method_id, true);

        if (!$method_id) {
            if (InternalCallMapHandler::inCallMap((string) $original_method_id)) {
                return;
            }

            throw new LogicException('Declaring method for ' . $original_method_id . ' should not be null');
        }

        if ($codebase_methods->getStorage($method_id, true)->is_static) {
            return;
        }

        if ($self_call && $is_context_dynamic) {
            $is_dynamic_this_method = true;

            return;
        }

        IssueBuffer::maybeAdd(
            $self_call
                ? new NonStaticSelfCall(
                    'Method ' . $codebase_methods->getCasedMethodId($method_id)
                        . ' is not static, but is called using self::',
                    $code_location,
                )
                : new InvalidStaticInvocation(
                    'Method ' . $codebase_methods->getCasedMethodId($method_id)
                        . ' is not static, but is called statically',
                    $code_location,
                ),
            $suppressed_issues,
        );
    }

    /**
     * The `analysis_php_version_id` that introduced a native method, unless a polyfill provides it.
     *
     * A method inherits the availability of its declaring class (a class introduced in PHP 8.1 has
     * no method available before 8.1) unless the method itself carries a later `@since`, which then
     * takes priority.
     */
    public static function getMethodSincePhpVersionId(
        Codebase $codebase,
        MethodIdentifier $method_id,
        bool $with_pseudo = false,
    ): ?int {
        $method_id = $codebase->methods->getDeclaringMethodId($method_id, $with_pseudo) ?? $method_id;

        try {
            $method_storage = $codebase->methods->getStorage($method_id, $with_pseudo);
        } catch (UnexpectedValueException) {
            return null;
        }

        $defining_class = $method_storage->defining_fqcln ?? $method_id->fq_class_name;

        $method_since_id = $method_storage->since_php_version_id;
        if ($method_since_id === null && $codebase->classlike_storage_provider->has($defining_class)) {
            $defining_class_storage = $codebase->classlike_storage_provider->get($defining_class);
            $method_since_id = $defining_class_storage->since_php_version_id;

            // A native method with no `@since` on it is dated by the versioned callmaps when they date it later than
            // its class (ReflectionClass::isEnum(), added in PHP 8.1 to a pre-existing class, or
            // ReflectionAttribute::inNamespace(), added in 8.6 to a class of 8.0).
            if (!$defining_class_storage->user_defined) {
                $callmap_since_id = InternalCallMapHandler::getIntroducingPhpVersionId(
                    $defining_class . '::' . $method_id->method_name,
                );

                if ($callmap_since_id !== null && $callmap_since_id > ($method_since_id ?? 0)) {
                    $method_since_id = $callmap_since_id;
                }
            }
        }

        return $method_since_id !== null && !$codebase->isClassLikePolyfilled($defining_class)
            ? $method_since_id
            : null;
    }

    /**
     * Reports a native method used below the PHP version that introduced it.
     *
     * @param  string[]     $suppressed_issues
     */
    public static function checkMethodAvailability(
        Codebase $codebase,
        MethodIdentifier $method_id,
        CodeLocation $code_location,
        array $suppressed_issues,
        bool $with_pseudo = false,
        ?Context $context = null,
    ): void {
        // The method is known to Psalm (its stubbed signature is always loaded so analysis is
        // unaffected), but a native method introduced in a later PHP version is undefined when
        // analysing an older version without a polyfill. The issue is reported without treating
        // the method as unknown, so its stubbed signature is still used for the rest of analysis.
        $method_since_id = self::getMethodSincePhpVersionId($codebase, $method_id, $with_pseudo);

        if ($method_since_id !== null
            && ($codebase->getGuardedPhpVersionId($context) ?? $codebase->analysis_php_version_id) < $method_since_id
        ) {
            IssueBuffer::maybeAdd(
                new UndefinedMethod(
                    'Method ' . $codebase->methods->getCasedMethodId($method_id) . ' '
                        . $codebase->getUnavailableSymbolMessageSuffix($method_since_id),
                    $code_location,
                    (string) $method_id,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * @param  string[]     $suppressed_issues
     * @param  lowercase-string|null  $calling_method_id
     * @param  CodeLocation|null  $reference_location where the reference to the method is, if not at $code_location,
     *                                                the location of the issues
     */
    public static function checkMethodExists(
        Codebase $codebase,
        MethodIdentifier $method_id,
        CodeLocation $code_location,
        array $suppressed_issues,
        ?string $calling_method_id = null,
        bool $with_pseudo = false,
        ?Context $context = null,
        ?CodeLocation $reference_location = null,
    ): ?bool {
        if ($codebase->methodExists(
            method_id: $method_id,
            calling_method_id: $calling_method_id,
            code_location: !$calling_method_id
                || $calling_method_id !== strtolower((string) $method_id)
                ? $reference_location ?? $code_location
                : null,
            source_file_path: $code_location->file_path,
            with_pseudo: $with_pseudo,
        )) {
            self::checkMethodAvailability(
                $codebase,
                $method_id,
                $code_location,
                $suppressed_issues,
                $with_pseudo,
                $context,
            );

            return true;
        }

        if ($with_pseudo) {
            if (IssueBuffer::accepts(
                new UndefinedMagicMethod(
                    'Magic method ' . $method_id . ' does not exist',
                    $code_location,
                    (string) $method_id,
                ),
                $suppressed_issues,
            )) {
                return false;
            }
        } else {
            if (IssueBuffer::accepts(
                new UndefinedMethod('Method ' . $method_id . ' does not exist', $code_location, (string) $method_id),
                $suppressed_issues,
            )) {
                return false;
            }
        }

        return null;
    }

    public static function isMethodVisible(
        MethodIdentifier $method_id,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        $fq_classlike_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;

        if ($codebase->methods->visibility_provider->has($fq_classlike_name)) {
            $method_visible = $codebase->methods->visibility_provider->isMethodVisible(
                $statements_analyzer,
                $fq_classlike_name,
                $method_name,
                $context,
                null,
            );

            if ($method_visible !== null) {
                return $method_visible;
            }
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if (!$declaring_method_id) {
            // this can happen for methods in the callmap that were not reflected
            return true;
        }

        return MethodVisibilityAnalyzer::getInaccessibleMethodMessage(
            $method_id,
            $declaring_method_id,
            $context,
            $statements_analyzer,
            false,
        ) === null;
    }

    /**
     * Check that __clone, __construct, and __destruct do not have a return type
     * hint in their signature.
     */
    /**
     * `__construct` or `__destruct` if the statements are those of one, not of a closure in it
     *
     * @psalm-pure
     */
    public static function getConstructorOrDestructorName(StatementsAnalyzer $statements_analyzer): ?string
    {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof self) {
            return null;
        }

        $method_name = strtolower((string) $source->getMethodName());

        return $method_name === '__construct' || $method_name === '__destruct' ? $method_name : null;
    }

    /**
     * Reports the return types of magic methods PHP deprecates, whatever PHP version is analysed
     *
     * @param array<array-key, string> $suppressed_issues
     */
    public static function checkDeprecatedMagicMethodSignature(
        MethodStorage $method_storage,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        $return_type = $method_storage->signature_return_type;

        if ($method_storage->cased_name === null || $return_type === null) {
            return;
        }

        $message = match (strtolower($method_storage->cased_name)) {
            '__debuginfo' => $return_type->isNullable()
                ? PhpDeprecations::getDeprecatedSinceMessage('A nullable return type of __debugInfo()', 8_06_00, null)
                : null,
            '__sleep' => !$return_type->hasArray() && !$return_type->hasMixed()
                ? PhpDeprecations::getDeprecatedSinceMessage('A __sleep() not returning an array', 8_01_00, null)
                : null,
            default => null,
        };

        if ($message !== null) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    $message . ', declare array',
                    $method_storage->signature_return_type_location ?? $code_location,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * Reports a __sleep() or __wakeup(), which PHP 8.5 soft-deprecates, unless the class has the replacement: then
     * serialize() and unserialize() don't call it, and a subclass may still call it as the parent method
     *
     * @param array<string> $suppressed_issues
     */
    public static function checkSoftDeprecatedMagicMethod(
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        if ($method_storage->cased_name === null) {
            return;
        }

        $replacement = match (strtolower($method_storage->cased_name)) {
            '__sleep' => '__serialize',
            '__wakeup' => '__unserialize',
            default => null,
        };

        if ($replacement === null || isset($class_storage->declaring_method_ids[$replacement])) {
            return;
        }

        IssueBuffer::maybeAdd(
            new DeprecatedSyntax(
                PhpDeprecations::getDeprecatedSinceMessage(
                    'Declaring ' . $method_storage->cased_name . '()',
                    8_05_00,
                    $replacement . '()',
                ),
                $code_location,
            ),
            $suppressed_issues,
        );
    }

    /**
     * @param array<array-key, string> $suppressed_issues
     */
    public static function checkMethodSignatureMustOmitReturnType(
        MethodStorage $method_storage,
        CodeLocation $code_location,
        array $suppressed_issues,
        ?int $analysis_php_version_id = null,
    ): void {
        if ($method_storage->signature_return_type === null) {
            return;
        }

        if ($method_storage->cased_name === null) {
            return;
        }

        $method_name_lc = strtolower($method_storage->cased_name);

        if ($method_name_lc === '__clone') {
            $analysis_php_version_id ??= ProjectAnalyzer::getInstance()->getCodebase()->analysis_php_version_id;

            if ($analysis_php_version_id >= 8_00_00
                && (
                    $method_storage->signature_return_type->isVoid()
                    || ($analysis_php_version_id >= 8_01_00 && $method_storage->signature_return_type->isNever())
                )
            ) {
                return;
            }
        } elseif ($method_name_lc !== '__construct' && $method_name_lc !== '__destruct') {
            return;
        }

        IssueBuffer::maybeAdd(
            new MethodSignatureMustOmitReturnType(
                'Method ' . $method_storage->cased_name . ' must not declare a return type',
                $code_location,
            ),
            $suppressed_issues,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function getMethodId(?string $context_self = null): MethodIdentifier
    {
        $function_name = $context_self !== null && $this->name_in_class !== null
            ? $this->name_in_class
            : (string)$this->function->name;

        return new MethodIdentifier(
            $context_self ?: (string) $this->source->getFQCLN(),
            strtolower($function_name),
        );
    }

    /**
     * A call through a method without a body runs an implementation, so its `@psalm-taint-escape` only removes taints
     * from what the method itself makes flow to its return: a `@psalm-flow` or a taint source, its own or one of the
     * methods it overrides
     */
    protected function checkTaintEscapeWithoutEffect(): void
    {
        $storage = $this->storage;

        if ($this->function->stmts !== null
            || ($storage->removed_taints === 0 && $storage->conditionally_removed_taints === [])
            || $storage->return_source_params !== []
            || $storage->return_source_this !== null
            || $storage->return_source_callable_params !== []
            || $storage->taint_source_types !== 0
            || $storage->taint_source_keys !== []
            || $storage->conditional_taint_sources !== []
            || MethodCallReturnTypeFetcher::getInheritedSources(
                $this->codebase,
                $this->getMethodId(),
                $storage,
            ) !== []
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InvalidDocblock(
                '@psalm-taint-escape on an abstract or interface method has no effect without a @psalm-flow or a'
                    . ' taint source: put it on the implementations',
                new CodeLocation($this, $this->function, null, true),
            ),
            $this->getSuppressedIssues(),
        );
    }

    /**
     * @param array<array-key, string> $suppressed_issues
     */
    public static function checkForbiddenEnumMethod(
        MethodStorage $method_storage,
        ClassLikeStorage $enum_storage,
        int $analysis_php_version_id,
        array $suppressed_issues,
    ): void {
        if ($method_storage->cased_name === null || $method_storage->location === null) {
            return;
        }

        $method_name_lc = strtolower($method_storage->cased_name);
        if (in_array($method_name_lc, self::FORBIDDEN_ENUM_METHODS, true)
            && !($method_name_lc === '__debuginfo' && $analysis_php_version_id >= 8_06_00)
        ) {
            IssueBuffer::maybeAdd(
                new InvalidEnumMethod(
                    'Enums cannot define ' . $method_storage->cased_name,
                    $method_storage->location,
                    $method_storage->defining_fqcln . '::' . $method_storage->cased_name,
                ),
                $suppressed_issues,
            );
        }

        if ($method_name_lc === 'cases') {
            IssueBuffer::maybeAdd(
                new InvalidEnumMethod(
                    'Enums cannot define ' . $method_storage->cased_name,
                    $method_storage->location,
                    $method_storage->defining_fqcln . '::' . $method_storage->cased_name,
                ),
                $suppressed_issues,
            );
        }

        if ($enum_storage->enum_type && ($method_name_lc === 'from' || $method_name_lc === 'tryfrom')) {
            IssueBuffer::maybeAdd(
                new InvalidEnumMethod(
                    'Enums cannot define ' . $method_storage->cased_name,
                    $method_storage->location,
                    $method_storage->defining_fqcln . '::' . $method_storage->cased_name,
                ),
                $suppressed_issues,
            );
        }
    }
}
