<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\CodeLocation;
use Psalm\Issue\ExperimentalClass;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;

use function strtolower;

/**
 * The use of code marked `@experimental`, reported when `reportExperimentalUsage` is set
 *
 * @internal
 */
final class ExperimentalCodeUse
{
    /**
     * Whether a use of experimental code that $declaring_class declares is reported: not inside that class or a class
     * using it as a trait, nor inside code that is itself experimental
     */
    public static function isReported(StatementsSource $source, ?string $context_self, ?string $declaring_class): bool
    {
        $codebase = $source->getCodebase();

        if (!$codebase->config->report_experimental_usage) {
            return false;
        }

        // the code of a trait is analysed as the code of each class using it
        foreach ([$context_self, $source->getFQCLN()] as $class) {
            if ($class === null) {
                continue;
            }

            if ($declaring_class !== null && strtolower($class) === strtolower($declaring_class)) {
                return false;
            }

            if (!$codebase->classlike_storage_provider->has($class)) {
                continue;
            }

            $class_storage = $codebase->classlike_storage_provider->get($class);

            if ($class_storage->experimental
                || ($declaring_class !== null
                    && MethodComparator::usesTrait($codebase, $class_storage, $declaring_class))
            ) {
                return false;
            }
        }

        // the signature is checked with the function-like itself as the source, its body with its statements
        while ($source instanceof StatementsAnalyzer || $source instanceof ClosureAnalyzer) {
            $source = $source->getSource();
        }

        if ($source instanceof MethodAnalyzer) {
            return !$source->getFunctionLikeStorage()->experimental;
        }

        if ($source instanceof FunctionAnalyzer) {
            return !$codebase->functions->getStorage(
                null,
                $source->getFunctionId(),
                $source->getRootFilePath(),
                $source->getFilePath(),
            )->experimental;
        }

        return true;
    }

    /**
     * Reports the use of an experimental class-like, if it is one and the use is reported
     *
     * @param array<string> $suppressed_issues
     */
    public static function checkClass(
        StatementsSource $source,
        ?string $context_self,
        ClassLikeStorage $storage,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        if ($storage->experimental && self::isReported($source, $context_self, $storage->name)) {
            IssueBuffer::maybeAdd(self::getClassIssue($storage, $code_location), $suppressed_issues);
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function getClassIssue(ClassLikeStorage $storage, CodeLocation $code_location): ExperimentalClass
    {
        $kind = match (true) {
            $storage->is_interface => 'Interface ',
            $storage->is_trait => 'Trait ',
            $storage->is_enum => 'Enum ',
            default => 'Class ',
        };

        return new ExperimentalClass(
            $kind . $storage->name . ' is marked as experimental',
            $code_location,
            $storage->name,
        );
    }
}
