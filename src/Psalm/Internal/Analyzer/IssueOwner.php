<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\MethodIssue;
use Psalm\Issue\PropertyIssue;
use Psalm\Issue\UndefinedConstant;

use function explode;
use function ltrim;
use function str_starts_with;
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
     * @param array<array-key, string> $suppressed_issues the suppressions of the class, by their offsets in its file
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
     * The owner of the issues of $foreign_fq_class_name's code analysed for the class at $location, if that class is
     * in the project and $foreign_fq_class_name is not
     *
     * @param array<array-key, string> $suppressed_issues
     * @psalm-capabilities read-props
     */
    public static function of(
        Codebase $codebase,
        CodeLocation $location,
        string $fq_class_name,
        string $foreign_fq_class_name,
        array $suppressed_issues,
        string $label,
    ): ?self {
        $foreign_file_path = $codebase->classlike_storage_provider->get($foreign_fq_class_name)->location?->file_path;

        if ($foreign_file_path === null
            || $codebase->config->isInProjectDirs($foreign_file_path)
            || !$codebase->config->isInProjectDirs($location->file_path)
        ) {
            return null;
        }

        return new self($location, $fq_class_name, $suppressed_issues, $label);
    }

    /**
     * Whether the issue, found outside the project, is about the class: about a member it lacks or doesn't initialize
     *
     * @psalm-capabilities read-props
     */
    public function owns(CodeIssue $e, Codebase $codebase): bool
    {
        if ($codebase->config->isInProjectDirs($e->code_location->file_path)) {
            return false;
        }

        if ($e instanceof PropertyIssue) {
            if (str_starts_with($e->property_id, '$this->')) {
                return true;
            }

            $subject = $e->property_id;
        } elseif ($e instanceof MethodIssue) {
            $subject = $e->method_id;
        } elseif ($e instanceof UndefinedConstant && $e->fq_classlike_name !== null) {
            $subject = $e->fq_classlike_name;
        } else {
            return false;
        }

        return strtolower(ltrim(explode('::', $subject)[0], '\\')) === strtolower($this->fq_class_name);
    }
}
