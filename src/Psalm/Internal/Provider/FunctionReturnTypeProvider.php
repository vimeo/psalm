<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Provider\CallEffects\ArrayUniqueCallEffects;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayChangeKeyCaseReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayChunkReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayColumnReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayCombineReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayDiffKeyReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayFillKeysReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayFillReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayFilterReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayFindReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayFirstLastReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayFlipReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayIntersectKeyReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayKeyFirstLastReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayKeysValuesReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayMapReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayMergeReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayPadReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayPointerAdjustmentReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayPopReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayRandReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayReduceReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayReplaceRecursiveReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayReverseReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArraySliceReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArraySpliceReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArraySumReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayUserCompareDiffReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\BasenameReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\CountReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\CurlGetinfoReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\DateCreateReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\DateReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\DirnameReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\FgetcsvReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\FilterArrayReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\FilterInputReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\FilterVarReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\GetCalledClassReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\GetClassMethodsReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\GetObjectVarsReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\GetParentClassReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\HashReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\HexdecReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\HrtimeReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\HtmlSpecialCharsReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ImplodeReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\InArrayReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\IniGetReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\IteratorToArrayReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\MbInternalEncodingReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\MbStrtolowerReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\MinMaxReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\MktimeReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ParseUrlReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\PowReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\PropertyExistsReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\RandReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\RangeReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\RequestParseBodyReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\RoundReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\ScalarCastFunctionReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\SprintfReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\StrReplaceReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\StrTrReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\StrlenReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\StrtolowerReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\StrtotimeReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\StrvalReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\TriggerErrorReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\TrimReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\UnpackReturnTypeProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\VersionCompareReturnTypeProvider;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\StatementsSource;
use Psalm\Type\Union;

use function is_subclass_of;
use function strtolower;

/**
 * @internal
 */
final class FunctionReturnTypeProvider
{
    /** @use HookHandlersTrait<FunctionReturnTypeProviderEvent, ?Union> */
    use HookHandlersTrait;

    /** @var array<lowercase-string, list<Closure(FunctionReturnTypeProviderEvent): array<string, DataFlowNode>>> */
    private array $call_effects = [];

    /**
     * The functions with a provider of Psalm's own that also reports issues or adds data flow: it is asked even when a
     * plugin gives the type, until these are moved to a FunctionCallEffectsInterface
     *
     * @var array<lowercase-string, true>
     */
    private array $mixed_functions = [];

    public function __construct()
    {
        $this->registerOwnClass(ArrayChangeKeyCaseReturnTypeProvider::class);
        $this->registerOwnClass(ArrayChunkReturnTypeProvider::class);
        $this->registerOwnClass(ArrayColumnReturnTypeProvider::class);
        $this->registerOwnClass(ArrayCombineReturnTypeProvider::class);
        $this->registerOwnClass(ArrayFilterReturnTypeProvider::class);
        $this->registerOwnClass(ArrayFlipReturnTypeProvider::class);
        $this->registerOwnClass(ArrayFindReturnTypeProvider::class);
        $this->registerOwnClass(ArrayFirstLastReturnTypeProvider::class);
        $this->registerOwnClass(ArrayIntersectKeyReturnTypeProvider::class);
        $this->registerOwnClass(ArrayDiffKeyReturnTypeProvider::class);
        $this->registerOwnClass(ArrayKeyFirstLastReturnTypeProvider::class);
        $this->registerOwnClass(ArrayKeysValuesReturnTypeProvider::class);
        $this->registerOwnClass(ArrayMapReturnTypeProvider::class);
        $this->registerOwnClass(ArrayMergeReturnTypeProvider::class);
        $this->registerOwnClass(ArrayPadReturnTypeProvider::class);
        $this->registerOwnClass(ArrayPointerAdjustmentReturnTypeProvider::class);
        $this->registerOwnClass(ArrayPopReturnTypeProvider::class);
        $this->registerOwnClass(ArrayRandReturnTypeProvider::class);
        $this->registerOwnClass(ArrayReduceReturnTypeProvider::class);
        $this->registerOwnClass(ArrayReplaceRecursiveReturnTypeProvider::class);
        $this->registerOwnClass(ArraySliceReturnTypeProvider::class);
        $this->registerOwnClass(ArraySpliceReturnTypeProvider::class);
        $this->registerOwnClass(ArraySumReturnTypeProvider::class);
        $this->registerOwnClass(ArrayUserCompareDiffReturnTypeProvider::class);
        $this->registerOwnClass(ArrayReverseReturnTypeProvider::class);
        $this->registerOwnClass(ArrayFillReturnTypeProvider::class);
        $this->registerOwnClass(ArrayFillKeysReturnTypeProvider::class);
        $this->registerOwnClass(FilterArrayReturnTypeProvider::class);
        $this->registerOwnClass(FilterInputReturnTypeProvider::class);
        $this->registerOwnClass(FilterVarReturnTypeProvider::class);
        $this->registerOwnClass(IteratorToArrayReturnTypeProvider::class);
        $this->registerOwnClass(ScalarCastFunctionReturnTypeProvider::class);
        $this->registerOwnClass(ParseUrlReturnTypeProvider::class);
        $this->registerOwnClass(PropertyExistsReturnTypeProvider::class);
        $this->registerOwnClass(StrReplaceReturnTypeProvider::class);
        $this->registerOwnClass(StrlenReturnTypeProvider::class);
        $this->registerOwnClass(StrtolowerReturnTypeProvider::class);
        $this->registerOwnClass(StrTrReturnTypeProvider::class);
        $this->registerOwnClass(StrvalReturnTypeProvider::class);
        $this->registerOwnClass(TrimReturnTypeProvider::class);
        $this->registerOwnClass(UnpackReturnTypeProvider::class);
        $this->registerOwnClass(VersionCompareReturnTypeProvider::class);
        $this->registerOwnClass(MktimeReturnTypeProvider::class);
        $this->registerOwnClass(StrtotimeReturnTypeProvider::class);
        $this->registerOwnClass(BasenameReturnTypeProvider::class);
        $this->registerOwnClass(DirnameReturnTypeProvider::class);
        $this->registerOwnClass(DateCreateReturnTypeProvider::class);
        $this->registerOwnClass(GetObjectVarsReturnTypeProvider::class);
        $this->registerOwnClass(GetClassMethodsReturnTypeProvider::class);
        $this->registerOwnClass(HexdecReturnTypeProvider::class);
        $this->registerOwnClass(HtmlSpecialCharsReturnTypeProvider::class);
        $this->registerOwnClass(ImplodeReturnTypeProvider::class);
        $this->registerOwnClass(MinMaxReturnTypeProvider::class);
        $this->registerOwnClass(TriggerErrorReturnTypeProvider::class);
        $this->registerOwnClass(RandReturnTypeProvider::class);
        $this->registerOwnClass(RangeReturnTypeProvider::class);
        $this->registerOwnClass(InArrayReturnTypeProvider::class);
        $this->registerOwnClass(RequestParseBodyReturnTypeProvider::class);
        $this->registerOwnClass(RoundReturnTypeProvider::class);
        $this->registerOwnClass(MbInternalEncodingReturnTypeProvider::class);
        $this->registerOwnClass(DateReturnTypeProvider::class);
        $this->registerOwnClass(PowReturnTypeProvider::class);
        $this->registerOwnClass(SprintfReturnTypeProvider::class);
        $this->registerOwnClass(CountReturnTypeProvider::class);
        $this->registerOwnClass(FgetcsvReturnTypeProvider::class);
        $this->registerOwnClass(GetCalledClassReturnTypeProvider::class);
        $this->registerOwnClass(GetParentClassReturnTypeProvider::class);
        $this->registerOwnClass(HrtimeReturnTypeProvider::class);
        $this->registerOwnClass(CurlGetinfoReturnTypeProvider::class);
        $this->registerOwnClass(HashReturnTypeProvider::class);
        $this->registerOwnClass(MbStrtolowerReturnTypeProvider::class);
        $this->registerOwnClass(IniGetReturnTypeProvider::class);
        $this->registerOwnClass(LiteralCallEvaluator::class);

        $this->registerCallEffects(ArrayUniqueCallEffects::class);
        $this->registerCallEffects(SprintfReturnTypeProvider::class);
        $this->registerCallEffects(StrReplaceReturnTypeProvider::class);
        $this->registerCallEffects(StrTrReturnTypeProvider::class);
    }

    /**
     * @param class-string<FunctionReturnTypeProviderInterface> $class
     */
    private function registerOwnClass(string $class): void
    {
        $function_ids = $class::getFunctionIds();
        $this->registerOwnHandler($function_ids, $class::getFunctionReturnType(...));

        if (!is_subclass_of($class, TypeOnlyReturnTypeProviderInterface::class, true)) {
            foreach ($function_ids as $function_id) {
                $this->mixed_functions[$function_id] = true;
            }
        }
    }

    /**
     * @param class-string<FunctionCallEffectsInterface> $class
     */
    private function registerCallEffects(string $class): void
    {
        foreach ($class::getFunctionIds() as $function_id) {
            $this->call_effects[$function_id][] = $class::applyCallEffects(...);
        }
    }

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, FunctionReturnTypeProviderInterface::class, true)) {
            $this->registerHandler($class::getFunctionIds(), $class::getFunctionReturnType(...));
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function has(string $function_id): bool
    {
        $function_id = strtolower($function_id);

        return isset($this->handlers[$function_id])
            || isset($this->own_handlers[$function_id])
            || isset($this->meta_handlers[$function_id])
            || isset($this->call_effects[$function_id]);
    }

    /**
     * @param  non-empty-string $function_id
     */
    public function getReturnType(
        StatementsSource $statements_source,
        string $function_id,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
        CodeLocation $code_location,
    ): ?Union {
        $function_id = strtolower($function_id);

        $event = new FunctionReturnTypeProviderEvent(
            $statements_source,
            $function_id,
            $stmt,
            $context,
            $code_location,
        );

        $return_nodes = [];

        foreach ($this->call_effects[$function_id] ?? [] as $apply_effects) {
            $return_nodes += $apply_effects($event);
        }

        $return_type = $this->ask($this->handlers[$function_id] ?? [], $event);

        if ($return_type === null || isset($this->mixed_functions[$function_id])) {
            $own_type = $this->ask($this->own_handlers[$function_id] ?? [], $event);
            $return_type = $return_type?->addParentNodes($own_type->parent_nodes ?? []) ?? $own_type;
        }

        $return_type ??= $this->ask($this->meta_handlers[$function_id] ?? [], $event);

        return $return_type === null
            ? null
            : self::markProvidedType($statements_source, $stmt, $return_type->addParentNodes($return_nodes));
    }

    /**
     * What a provider makes of the types of the arguments is not all the value can be if they aren't either; a number
     * the function returns is one whatever they are, or comes from them
     */
    private static function markProvidedType(
        StatementsSource $statements_source,
        PhpParser\Node\Expr\FuncCall $stmt,
        Union $provided_type,
    ): Union {
        if ($stmt->isFirstClassCallable()) {
            return $provided_type;
        }

        $node_type_provider = $statements_source->getNodeTypeProvider();

        foreach ($stmt->getArgs() as $arg) {
            $arg_type = $node_type_provider->getType($arg->value);

            if ($arg_type?->containsFromTypeVariable() === true) {
                return $provided_type->setFromTypeVariable(true, false);
            }
        }

        return $provided_type;
    }
}
