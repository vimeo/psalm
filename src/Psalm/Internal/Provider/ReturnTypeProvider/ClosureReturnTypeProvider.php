<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Expr\MethodCall;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_map;

/**
 * The return types of `Closure::fromCallable()`, `Closure::bind()` and `bindTo()`: the closure
 * they create, or rebind, keeps its signature and purity. `Closure::getCurrent()` returns the closure it is called in.
 *
 * @internal
 */
final class ClosureReturnTypeProvider implements MethodReturnTypeProviderInterface
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['Closure'];
    }

    #[Override]
    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getSource();
        $method_name_lowercase = $event->getMethodNameLowercase();
        $call_args = $event->getCallArgs();
        if (!$source instanceof StatementsAnalyzer) {
            return null;
        }

        $type_provider = $source->getNodeTypeProvider();

        if ($method_name_lowercase === 'fromcallable') {
            $input_type = isset($call_args[0]) ? $type_provider->getType($call_args[0]->value) : null;
            $closures = $input_type === null ? null : ClosureAnalyzer::getClosuresOfCallable(
                $source,
                $event->getContext(),
                $event->getStmt(),
                $input_type,
                false,
            );

            if ($closures === null || $closures[0] === []) {
                return Type::getClosure();
            }

            $codebase = $source->getCodebase();

            return TypeCombiner::combine(
                array_map(
                    static fn(TClosure $closure): TClosure => self::bindMethodTemplates($codebase, $closure),
                    $closures[0],
                ),
                $codebase,
            )->setParentNodes($closures[1]);
        }

        if ($method_name_lowercase === 'getcurrent') {
            $closure_analyzer = $source->getSource();

            // outside a closure it throws
            return $closure_analyzer instanceof ClosureAnalyzer && $closure_analyzer->closure_type !== null
                ? new Union([$closure_analyzer->closure_type])
                : null;
        }

        if ($method_name_lowercase === 'bind' || $method_name_lowercase === 'bindto') {
            $stmt = $event->getStmt();

            $closure = $method_name_lowercase === 'bindto'
                ? ($stmt instanceof MethodCall ? $stmt->var : null)
                : (ArgumentsAnalyzer::getCallMapArgs('closure::bind', $call_args)[0] ?? null)?->value;

            $closure_type = $closure !== null ? $type_provider->getType($closure) : null;

            if ($closure_type === null) {
                return null;
            }

            $closure_types = [];

            foreach ($closure_type->getAtomicTypes() as $atomic_type) {
                if (!$atomic_type instanceof TClosure) {
                    return null;
                }

                $closure_types[] = $atomic_type;
            }

            // null when the closure cannot be bound to the new $this or scope
            return new Union([...$closure_types, new TNull()]);
        }

        return null;
    }

    /**
     * The closure of a method with templates of its own: generic, as `Closure<T>(T): T` is, as no argument binds them
     * where it is created
     */
    private static function bindMethodTemplates(Codebase $codebase, TClosure $closure): TClosure
    {
        if ($closure->templates !== null
            || $closure->callable_id === null
            || !MethodIdentifier::isValidMethodIdReference($closure->callable_id)
        ) {
            return $closure;
        }

        $method_id = MethodIdentifier::wrap($closure->callable_id);

        if (!$codebase->methods->hasStorage($method_id)) {
            return $closure;
        }

        return CallableTemplates::bind($codebase, $closure, $codebase->methods->getStorage($method_id));
    }
}
