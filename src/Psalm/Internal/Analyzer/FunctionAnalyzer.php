<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use Psalm\Config;
use Psalm\Context;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use UnexpectedValueException;

use function is_string;
use function strtolower;

/**
 * @internal
 * @extends FunctionLikeAnalyzer<PhpParser\Node\Stmt\Function_>
 */
final class FunctionAnalyzer extends FunctionLikeAnalyzer
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function __construct(PhpParser\Node\Stmt\Function_ $function, SourceAnalyzer $source)
    {
        $codebase = $source->getCodebase();

        $file_storage_provider = $codebase->file_storage_provider;

        $file_storage = $file_storage_provider->get($source->getFilePath());

        $namespace = $source->getNamespace();

        $function_id = ($namespace ? strtolower($namespace) . '\\' : '') . strtolower($function->name->name);

        if (!isset($file_storage->functions[$function_id])) {
            throw new UnexpectedValueException(
                'Function ' . $function_id . ' should be defined in ' . $source->getFilePath(),
            );
        }

        $storage = $file_storage->functions[$function_id];

        parent::__construct($function, $source, $storage);
    }

    /**
     * Whether the storage was built from this declaration. The scanner skips a declaration under a guard it knows
     * to be false (`if (\PHP_VERSION_ID >= 80000)` at PHP 7.4) and takes the function from another one, e.g. in
     * the `else`.
     *
     * @psalm-capabilities read-props
     */
    public function isStorageDeclaration(): bool
    {
        $stmt_location = $this->storage->stmt_location;

        return $stmt_location === null
            || $stmt_location->raw_file_start === (int) $this->function->getAttribute('startFilePos');
    }

    /**
     * @return non-empty-lowercase-string
     * @throws UnexpectedValueException if function is closure or arrow function.
     * @psalm-mutation-free
     */
    public function getFunctionId(): string
    {
        $namespace = $this->source->getNamespace();

        /** @var non-empty-lowercase-string */
        return ($namespace ? strtolower($namespace) . '\\' : '') . strtolower($this->function->name->name);
    }

    public static function analyzeStatement(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Function_ $stmt,
        Context $context,
    ): void {
        foreach ($stmt->stmts as $function_stmt) {
            if ($function_stmt instanceof PhpParser\Node\Stmt\Global_) {
                foreach ($function_stmt->vars as $var) {
                    if ($var instanceof PhpParser\Node\Expr\Variable) {
                        if (is_string($var->name)) {
                            $var_id = '$' . $var->name;

                            // registers variable in global context
                            $context->hasVariable($var_id);
                        }
                    }
                }
            } elseif (!$function_stmt instanceof PhpParser\Node\Stmt\Nop) {
                break;
            }
        }

        $codebase = $statements_analyzer->codebase;

        if (!$codebase->register_stub_files
            && !$codebase->register_autoload_files
        ) {
            $function_name = strtolower($stmt->name->name);

            if ($ns = $statements_analyzer->getNamespace()) {
                $fq_function_name = strtolower($ns) . '\\' . $function_name;
            } else {
                $fq_function_name = $function_name;
            }

            $function_context = new Context($context->self);
            $function_context->strict_types = $context->strict_types;
            $config = Config::getInstance();
            $function_context->collect_exceptions = $config->check_for_throws_docblock;

            $function_analyzer = $statements_analyzer->getFunctionAnalyzer($fq_function_name);

            if ($function_analyzer && $function_analyzer->getFunctionLikeNode() === $stmt) {
                $analyze = static function () use (
                    $codebase,
                    $statements_analyzer,
                    $function_analyzer,
                    $function_context,
                    $stmt,
                    $context,
                ): void {
                    $function_analyzer->analyze(
                        $function_context,
                        $statements_analyzer->node_data,
                        $context,
                    );

                    $function_storage = $codebase->functions->getStorage(
                        $statements_analyzer,
                        strtolower($function_analyzer->getId()),
                    );

                    $function_analyzer->verifyReturnType(
                        $stmt->getStmts(),
                        $statements_analyzer,
                        $function_storage->return_type,
                        $statements_analyzer->getFQCLN(),
                        $function_storage->return_type_location,
                        $function_context->has_returned,
                        context: $function_context,
                    );
                };

                IncludedBodies::analyze(
                    $statements_analyzer->getFilePath() . "\0" . $stmt->getStartFilePos(),
                    $function_analyzer,
                    $function_context,
                    $context,
                    $analyze,
                );
            }
        }
    }
}
