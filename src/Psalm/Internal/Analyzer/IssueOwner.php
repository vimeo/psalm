<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\PossiblyUndefinedMethod;
use Psalm\Issue\UndefinedConstant;
use Psalm\Issue\UndefinedMagicMethod;
use Psalm\Issue\UndefinedMethod;
use Psalm\Issue\UndefinedPropertyFetch;
use Psalm\Issue\UndefinedThisPropertyFetch;
use Psalm\Issue\UninitializedProperty;

use function explode;
use function ltrim;
use function strtolower;

/**
 * A class of the project, for the issues about it that Psalm finds in code from outside the project that it analyses
 * for the class (a trait it uses, the constructor of a parent): they are reported at its location, which the user can
 * act on, and its suppressions apply to them
 *
 * @psalm-immutable
 * @internal
 */
final readonly class IssueOwner
{
    /**
     * @param array<array-key, string> $suppressed_issues the suppressions of the class, by their offsets in the file
     *                                                    of $location
     * @param string $label what the reference to the place of the issue in the code from outside the project says
     */
    public function __construct(
        public CodeLocation $location,
        public string $fq_class_name,
        public array $suppressed_issues,
        public string $label,
    ) {
    }

    /**
     * Whether the issues Psalm finds in the code of $foreign_fq_class_name, analysed for the class in $file_path, need
     * an owner: the class is in the project and $foreign_fq_class_name is not
     *
     * @psalm-capabilities read-props
     */
    public static function isNeeded(Codebase $codebase, string $file_path, string $foreign_fq_class_name): bool
    {
        if (!$codebase->config->isInProjectDirs($file_path)) {
            return false;
        }

        $foreign_file_path = $codebase->classlike_storage_provider->get($foreign_fq_class_name)->location?->file_path;

        return $foreign_file_path !== null && !$codebase->config->isInProjectDirs($foreign_file_path);
    }

    /**
     * Whether the issue, found outside the project, is about the class: a member the class lacks, or a property of
     * the class that is read before it is initialized
     *
     * @psalm-capabilities read-props
     */
    public function owns(CodeIssue $e, Codebase $codebase): bool
    {
        if ($codebase->config->isInProjectDirs($e->code_location->file_path)) {
            return false;
        }

        $subject = match (true) {
            $e instanceof UndefinedMethod,
            $e instanceof UndefinedMagicMethod,
            $e instanceof PossiblyUndefinedMethod => $e->method_id,
            $e instanceof UndefinedThisPropertyFetch,
            $e instanceof UndefinedPropertyFetch => $e->property_id,
            $e instanceof UndefinedConstant,
            $e instanceof UninitializedProperty => $e->fq_classlike_name,
            default => null,
        };

        return $subject !== null
            && strtolower(ltrim(explode('::', $subject)[0], '\\')) === strtolower($this->fq_class_name);
    }
}
