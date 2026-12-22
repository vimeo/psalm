<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Perf;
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
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayUniqueReturnTypeProvider;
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
use Psalm\Internal\Provider\ReturnTypeProvider\FirstArgStringReturnTypeProvider;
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
    /**
     * @var array<
     *   lowercase-string,
     *   array<Closure(FunctionReturnTypeProviderEvent): ?Union>
     * >
     */
    private static array $handlers = [];

    public function __construct()
    {
        self::$handlers = [];

        $this->registerClass(ArrayChangeKeyCaseReturnTypeProvider::class);
        $this->registerClass(ArrayChunkReturnTypeProvider::class);
        $this->registerClass(ArrayColumnReturnTypeProvider::class);
        $this->registerClass(ArrayCombineReturnTypeProvider::class);
        $this->registerClass(ArrayFilterReturnTypeProvider::class);
        $this->registerClass(ArrayFlipReturnTypeProvider::class);
        $this->registerClass(ArrayFindReturnTypeProvider::class);
        $this->registerClass(ArrayFirstLastReturnTypeProvider::class);
        $this->registerClass(ArrayIntersectKeyReturnTypeProvider::class);
        $this->registerClass(ArrayDiffKeyReturnTypeProvider::class);
        $this->registerClass(ArrayKeyFirstLastReturnTypeProvider::class);
        $this->registerClass(ArrayKeysValuesReturnTypeProvider::class);
        $this->registerClass(ArrayMapReturnTypeProvider::class);
        $this->registerClass(ArrayMergeReturnTypeProvider::class);
        $this->registerClass(ArrayPadReturnTypeProvider::class);
        $this->registerClass(ArrayPointerAdjustmentReturnTypeProvider::class);
        $this->registerClass(ArrayPopReturnTypeProvider::class);
        $this->registerClass(ArrayRandReturnTypeProvider::class);
        $this->registerClass(ArrayReduceReturnTypeProvider::class);
        $this->registerClass(ArrayReplaceRecursiveReturnTypeProvider::class);
        $this->registerClass(ArraySliceReturnTypeProvider::class);
        $this->registerClass(ArraySpliceReturnTypeProvider::class);
        $this->registerClass(ArraySumReturnTypeProvider::class);
        $this->registerClass(ArrayUserCompareDiffReturnTypeProvider::class);
        $this->registerClass(ArrayReverseReturnTypeProvider::class);
        $this->registerClass(ArrayUniqueReturnTypeProvider::class);
        $this->registerClass(ArrayFillReturnTypeProvider::class);
        $this->registerClass(ArrayFillKeysReturnTypeProvider::class);
        $this->registerClass(FilterArrayReturnTypeProvider::class);
        $this->registerClass(FilterInputReturnTypeProvider::class);
        $this->registerClass(FilterVarReturnTypeProvider::class);
        $this->registerClass(IteratorToArrayReturnTypeProvider::class);
        $this->registerClass(ScalarCastFunctionReturnTypeProvider::class);
        $this->registerClass(ParseUrlReturnTypeProvider::class);
        $this->registerClass(PropertyExistsReturnTypeProvider::class);
        $this->registerClass(StrReplaceReturnTypeProvider::class);
        $this->registerClass(StrlenReturnTypeProvider::class);
        $this->registerClass(StrtolowerReturnTypeProvider::class);
        $this->registerClass(StrTrReturnTypeProvider::class);
        $this->registerClass(StrvalReturnTypeProvider::class);
        $this->registerClass(TrimReturnTypeProvider::class);
        $this->registerClass(UnpackReturnTypeProvider::class);
        $this->registerClass(VersionCompareReturnTypeProvider::class);
        $this->registerClass(MktimeReturnTypeProvider::class);
        $this->registerClass(StrtotimeReturnTypeProvider::class);
        $this->registerClass(BasenameReturnTypeProvider::class);
        $this->registerClass(DirnameReturnTypeProvider::class);
        $this->registerClass(DateCreateReturnTypeProvider::class);
        $this->registerClass(GetObjectVarsReturnTypeProvider::class);
        $this->registerClass(GetClassMethodsReturnTypeProvider::class);
        $this->registerClass(FirstArgStringReturnTypeProvider::class);
        $this->registerClass(HexdecReturnTypeProvider::class);
        $this->registerClass(HtmlSpecialCharsReturnTypeProvider::class);
        $this->registerClass(ImplodeReturnTypeProvider::class);
        $this->registerClass(MinMaxReturnTypeProvider::class);
        $this->registerClass(TriggerErrorReturnTypeProvider::class);
        $this->registerClass(RandReturnTypeProvider::class);
        $this->registerClass(RangeReturnTypeProvider::class);
        $this->registerClass(InArrayReturnTypeProvider::class);
        $this->registerClass(RequestParseBodyReturnTypeProvider::class);
        $this->registerClass(RoundReturnTypeProvider::class);
        $this->registerClass(MbInternalEncodingReturnTypeProvider::class);
        $this->registerClass(DateReturnTypeProvider::class);
        $this->registerClass(PowReturnTypeProvider::class);
        $this->registerClass(SprintfReturnTypeProvider::class);
        $this->registerClass(CountReturnTypeProvider::class);
        $this->registerClass(FgetcsvReturnTypeProvider::class);
        $this->registerClass(GetCalledClassReturnTypeProvider::class);
        $this->registerClass(GetParentClassReturnTypeProvider::class);
        $this->registerClass(HrtimeReturnTypeProvider::class);
        $this->registerClass(CurlGetinfoReturnTypeProvider::class);
        $this->registerClass(HashReturnTypeProvider::class);
        $this->registerClass(MbStrtolowerReturnTypeProvider::class);
        $this->registerClass(IniGetReturnTypeProvider::class);
    }

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, FunctionReturnTypeProviderInterface::class, true)) {
            $callable = $class::getFunctionReturnType(...);

            foreach ($class::getFunctionIds() as $function_id) {
                $this->registerClosure($function_id, $callable);
            }
        }
    }

    /**
     * @param Closure(FunctionReturnTypeProviderEvent): ?Union $c
     */
    public function registerClosure(string $function_id, Closure $c): void
    {
        self::$handlers[strtolower($function_id)][] = Perf\Collector::wrap($c, 'FunctionReturnType');
    }

    /**
     * @psalm-external-mutation-free
     */
    public function has(string $function_id): bool
    {
        $function_id = strtolower($function_id);

        return isset(self::$handlers[$function_id]) || LiteralCallEvaluator::has($function_id);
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

        foreach (self::$handlers[$function_id] ?? [] as $function_handler) {
            $return_type = $function_handler($event);

            if ($return_type) {
                return self::markProvidedType($statements_source, $stmt, $return_type);
            }
        }

        // after the plugins, which can give these functions another return type
        return LiteralCallEvaluator::has($function_id) ? LiteralCallEvaluator::evaluate($event) : null;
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
