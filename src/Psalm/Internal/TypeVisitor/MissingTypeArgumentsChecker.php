<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Issue\MissingIterableValueType;
use Psalm\Issue\MissingTypeArguments;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

use function array_keys;
use function array_slice;
use function implode;

/**
 * Reports the templated classes and the iterables a declared type names without saying what they hold
 *
 * @internal
 */
final class MissingTypeArgumentsChecker extends TypeVisitor
{
    /**
     * @param string $subject what has the type, for the messages
     * @param array<string> $suppressed_issues
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly string $subject,
        private readonly CodeLocation $code_location,
        private readonly array $suppressed_issues,
    ) {
    }

    /**
     * @param Union $type the type as declared: expanding it gives the classes their omitted arguments
     * @param array<string> $suppressed_issues
     */
    public static function check(
        Codebase $codebase,
        Union $type,
        string $subject,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        if (!$codebase->config->report_missing_type_arguments) {
            return;
        }

        (new self($codebase, $subject, $code_location, $suppressed_issues))->traverse($type);
    }

    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        // the bound of a template is not part of what is declared here, and a class-string has no type arguments
        if ($type instanceof TTemplateParam || $type instanceof TClassString) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TConditional) {
            $this->traverse($type->if_type);
            $this->traverse($type->else_type);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TGenericObject) {
            foreach ($type->type_params as $i => $type_param) {
                // what a `*` holds is the bound of its template
                if ($type->getProjection($i) !== TypeArgumentProjection::Star) {
                    $this->traverse($type_param);
                }
            }

            foreach ($type->extra_types as $extra_type) {
                $this->traverse($extra_type);
            }

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TNamedObject) {
            $this->checkNamedObject($type);
        } elseif ($type instanceof TIterable || $type instanceof TArray) {
            $this->checkValueType($type->type_params[1], $type->value);
        } elseif ($type instanceof TKeyedArray && $type->fallback_params !== null) {
            $this->checkValueType($type->fallback_params[1], $type->is_list ? 'list' : 'array');
        }

        return null;
    }

    private function checkNamedObject(TNamedObject $type): void
    {
        if ($type->is_static) {
            return;
        }

        $storage = $this->codebase->classlikes->getStorageFor($type->value);
        $required_param_count = $storage?->getRequiredTemplateParamCount() ?? 0;

        if ($storage === null || $required_param_count === 0) {
            return;
        }

        $template_names = array_slice(array_keys($storage->template_types ?? []), 0, $required_param_count);

        IssueBuffer::maybeAdd(
            new MissingTypeArguments(
                'The type of ' . $this->subject . ' names ' . $storage->name . ' without its type arguments: '
                    . $storage->name . '<' . implode(', ', $template_names) . '>',
                $this->code_location,
            ),
            $this->suppressed_issues,
        );
    }

    private function checkValueType(Union $value_type, string $iterable): void
    {
        $value = $value_type->isSingleAtomic() ? $value_type->getSingleAtomic() : null;

        if (!$value instanceof TMixed || !$value->is_omitted) {
            return;
        }

        IssueBuffer::maybeAdd(
            new MissingIterableValueType(
                'The type of ' . $this->subject . ' does not say what the ' . $iterable . ' holds',
                $this->code_location,
            ),
            $this->suppressed_issues,
        );
    }
}
