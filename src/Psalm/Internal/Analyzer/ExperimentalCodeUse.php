<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\CodeLocation;
use Psalm\Codebase;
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
     * Whether a use of experimental code that $declaring_class declares, at $location, is reported: not inside that
     * class or a class using it as a trait, nor inside code that is itself experimental
     */
    public static function isReported(
        StatementsSource $source,
        ?string $context_self,
        ?string $declaring_class,
        CodeLocation $location,
    ): bool {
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
                || self::isInExperimentalMember($codebase, $class_storage, $location)
            ) {
                return false;
            }
        }

        // the signature is checked with the function-like itself as the source, its body with its statements
        while ($source instanceof StatementsAnalyzer || $source instanceof ClosureAnalyzer) {
            $source = $source->getSource();
        }

        if ($source instanceof MethodAnalyzer) {
            if ($source->getFunctionLikeStorage()->experimental) {
                return false;
            }

            $source = $source->getSource();
        } elseif ($source instanceof FunctionAnalyzer) {
            return !$codebase->functions->getStorage(
                null,
                $source->getFunctionId(),
                $source->getRootFilePath(),
                $source->getFilePath(),
            )->experimental;
        }

        // an anonymous class is part of the function-like that creates it
        if ($source instanceof ClassAnalyzer && $source->getSource() instanceof FunctionLikeAnalyzer) {
            return self::isReported($source->getSource(), null, $declaring_class, $location);
        }

        return true;
    }

    /**
     * Whether the location is in the declaration of a property or a constant of the class marked experimental: a
     * property a trait declares keeps its storage on the trait
     *
     * @psalm-mutation-free
     */
    private static function isInExperimentalMember(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        CodeLocation $location,
    ): bool {
        $properties = [];

        foreach ($class_storage->declaring_property_ids as $name => $declaring_class) {
            $property = $codebase->classlike_storage_provider->has($declaring_class)
                ? $codebase->classlike_storage_provider->get($declaring_class)->properties[$name] ?? null
                : null;

            if ($property !== null) {
                $properties[] = $property;
            }
        }

        foreach ([$properties, $class_storage->constants] as $members) {
            foreach ($members as $member) {
                $member_location = $member->stmt_location;

                if ($member->experimental
                    && $member_location !== null
                    && $member_location->file_path === $location->file_path
                    && ($member_location->docblock_start ?? $member_location->raw_file_start)
                        <= $location->raw_file_start
                    && $location->raw_file_start <= $member_location->raw_file_end
                ) {
                    return true;
                }
            }
        }

        return false;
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
        if ($storage->experimental && self::isReported($source, $context_self, $storage->name, $code_location)) {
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
