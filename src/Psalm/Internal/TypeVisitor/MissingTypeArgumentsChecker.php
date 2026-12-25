<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Type\PurityArguments;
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

use function array_fill;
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
    /** @var list<TNamedObject> */
    private array $objects_without_arguments = [];

    /** @var list<string> */
    private array $iterables_without_value_type = [];

    /**
     * @param Union $type the type as declared: expanding it gives the classes their omitted arguments
     * @param string $subject what has the type, for the messages
     * @param array<string> $suppressed_issues
     */
    public static function check(
        Codebase $codebase,
        Union $type,
        string $subject,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        $checker = new self();
        $checker->traverse($type);

        foreach ($checker->objects_without_arguments as $object) {
            $storage = $codebase->classlikes->getStorageFor($object->value);
            $required_param_count = $storage?->getRequiredTemplateParamCount() ?? 0;

            if ($storage === null || $required_param_count === 0) {
                continue;
            }

            $template_names = array_slice(array_keys($storage->template_types ?? []), 0, $required_param_count);

            IssueBuffer::maybeAdd(
                new MissingTypeArguments(
                    'The type of ' . $subject . ' names ' . $storage->name . ' without its type arguments '
                        . implode(', ', $template_names) . ': write them in the docblock, or use '
                        . $storage->name . '<' . implode(', ', array_fill(0, $required_param_count, '*')) . '>'
                        . ' to leave the type arguments unspecified',
                    $code_location,
                ),
                $suppressed_issues,
            );
        }

        if (!$codebase->config->report_missing_iterable_value_type) {
            return;
        }

        foreach ($checker->iterables_without_value_type as $iterable) {
            IssueBuffer::maybeAdd(
                new MissingIterableValueType(
                    'The type of ' . $subject . ' does not say what the ' . $iterable . ' holds',
                    $code_location,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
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
            $type_args = PurityArguments::split($type->type_params)[0];

            // `Coll[pure]`, and `Iterator[pure]`, whose key and value types the parser fills in
            if ($type_args === [] || (isset($type_args[1]) && self::isOmitted($type_args[1]))) {
                $this->objects_without_arguments[] = $type;
            }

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
            if (!$type->is_static) {
                $this->objects_without_arguments[] = $type;
            }
        } elseif ($type instanceof TIterable || $type instanceof TArray) {
            if (self::isOmitted($type->type_params[1])) {
                $this->iterables_without_value_type[] = $type->value;
            }
        } elseif ($type instanceof TKeyedArray
            && $type->fallback_params !== null
            && self::isOmitted($type->fallback_params[1])
        ) {
            $this->iterables_without_value_type[] = $type->is_list ? 'list' : 'array';
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    private static function isOmitted(Union $value_type): bool
    {
        $value = $value_type->isSingleAtomic() ? $value_type->getSingleAtomic() : null;

        return $value instanceof TMixed && $value->is_omitted;
    }
}
