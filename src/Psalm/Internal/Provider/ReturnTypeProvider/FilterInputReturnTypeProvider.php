<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;
use UnexpectedValueException;

use function in_array;
use function is_array;

use const FILTER_REQUIRE_ARRAY;
use const FILTER_VALIDATE_REGEXP;
use const INPUT_ENV;
use const INPUT_SERVER;

/**
 * @internal
 */
final class FilterInputReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['filter_input'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_analyzer = $event->getStatementsSource();
        if (! $statements_analyzer instanceof StatementsAnalyzer) {
            throw new UnexpectedValueException('Expected StatementsAnalyzer not StatementsSource');
        }

        $args = FilterUtils::getArgsByName($event->getCallArgs(), ['type', 'var_name', 'filter', 'options']);
        if ($args === null) {
            return null;
        }

        $function_id = $event->getFunctionId();
        $code_location = $event->getCodeLocation();
        $codebase = $statements_analyzer->codebase;

        if (!isset($args['type'], $args['var_name'])) {
            return FilterUtils::getInvalidArgType($codebase);
        }

        $input = $statements_analyzer->node_data->getType($args['type']->value);
        if ($input && !FilterUtils::canBeInt($input, $codebase)) {
            // default option won't be used in this case
            return FilterUtils::getInvalidArgType($codebase);
        }

        $filter = FilterUtils::getFilterFlagsAndOptions(
            $args['filter'] ?? null,
            $args['options'] ?? null,
            $statements_analyzer,
            $event->getContext(),
            $code_location,
            $function_id,
        );

        if (!is_array($filter)) {
            return $filter;
        }

        [$filter_int_used, $flags_int_used, $options] = $filter;

        $filter_options = FilterUtils::getOptions(
            $filter_int_used,
            $options,
            $statements_analyzer,
            $code_location,
            $codebase,
            $function_id,
        );

        $wants_two_shapes = FilterUtils::checkRedundantFlags(
            $filter_int_used,
            $flags_int_used,
            $statements_analyzer,
            $code_location,
            $codebase,
        );

        // only return now, as we still want to report errors above
        if (!$input?->isSingleIntLiteral()) {
            // eventually complex cases can be handled too, however practically this is irrelevant
            return null;
        }

        $throws_on_failure = FilterUtils::throwsOnFailure($codebase, $flags_int_used);

        [$fails_type, $not_set_type, $fails_or_not_set_type] = FilterUtils::getFailsNotSetTypeWithDefault(
            $flags_int_used,
            $throws_on_failure,
            $filter_options->default,
            $filter_options->default_possibly_undefined,
        );

        if ($filter_int_used === FILTER_VALIDATE_REGEXP && $filter_options->regexp === null) {
            if ($codebase->analysis_php_version_id >= 8_00_00) {
                // throws
                return Type::getNever();
            }

            // any "array" flags are ignored by this filter!
            return $fails_or_not_set_type;
        }

        $input_id = $input->getSingleIntLiteral()->value;
        $global_name = FilterUtils::INPUT_GLOBALS[$input_id] ?? null;
        if ($global_name === null) {
            // invalid
            if ($codebase->analysis_php_version_id >= 8_00_00) {
                // throws
                return Type::getNever();
            }

            // the "not set type" is never in an array, even if FILTER_FORCE_ARRAY is set!
            return $not_set_type;
        }

        $var_name = $statements_analyzer->node_data->getType($args['var_name']->value);

        if ($var_name?->isInt(true)) {
            // for filter_input there can only be string array keys
            return $not_set_type;
        }

        if (!$var_name?->isString(true)) {
            // already reports an error by default
            return null;
        }

        // $_SERVER and $_ENV can never be an array
        if ($wants_two_shapes
            || (FilterUtils::hasFlag($flags_int_used, FILTER_REQUIRE_ARRAY)
                && in_array($input_id, [INPUT_SERVER, INPUT_ENV], true))
        ) {
            // it can fail or be not set, depending on whether the variable is set or not
            // the "default" option is used for a variable that isn't set, not for a value of the wrong shape
            return Type::combineUnionTypes(
                $not_set_type,
                FilterUtils::getFailsNotSetType($flags_int_used, $throws_on_failure)[0],
            );
        }

        // @todo eventually this needs to be changed when we fully support filter_has_var
        $global_type = VariableFetchAnalyzer::getGlobalType($global_name, $codebase->analysis_php_version_id);
        $global_array = $global_type->isArray() ? $global_type->getArray() : null;

        if ($global_array instanceof TKeyedArray) {
            $key = $var_name->isSingleStringLiteral() ? $var_name->getSingleStringLiteral()->value : null;
            $input_type = $key === null
                ? $global_array->getGenericValueType()->setPossiblyUndefined(true)
                : $global_array->properties[$key]
                    ?? ($global_array->fallback_params[1] ?? $global_array->getGenericValueType())
                        ->setPossiblyUndefined(true);
        } elseif ($global_array instanceof TArray) {
            $input_type = $global_array->type_params[1]->setPossiblyUndefined(true);
        } else {
            return null;
        }

        FilterUtils::reportRedundantNullOnFailure(
            $filter_int_used,
            $flags_int_used,
            $filter_options,
            $input_type,
            $statements_analyzer,
            $code_location,
        );

        return FilterUtils::getReturnType(
            $filter_int_used,
            $flags_int_used,
            $filter_options,
            $input_type,
            $fails_type,
            $not_set_type,
            $statements_analyzer,
            $code_location,
            $function_id,
        );
    }
}
