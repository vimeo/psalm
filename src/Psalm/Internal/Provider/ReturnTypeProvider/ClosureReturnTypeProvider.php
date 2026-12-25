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
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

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
            $codebase = $source->getCodebase();
            $context = $event->getContext();
            $closure_types = [];
            $parent_nodes = [];

            if (isset($call_args[0])
                && ($input_type = $type_provider->getType($call_args[0]->value))
            ) {
                foreach ($input_type->getAtomicTypes() as $atomic_type) {
                    // the closure holds the object, whose `$this` its call takes
                    // (see FunctionCallReturnTypeFetcher::taintCallableReceiver())
                    $parent_nodes += match (true) {
                        $atomic_type instanceof TNamedObject => $input_type->parent_nodes,
                        $atomic_type instanceof TKeyedArray => $atomic_type->properties[0]->parent_nodes ?? [],
                        default => [],
                    };

                    if ($atomic_type instanceof TClosure) {
                        $closure_types[] = $atomic_type;

                        continue;
                    }

                    $candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                        $codebase,
                        $atomic_type,
                        null,
                        $source,
                        $context,
                        true,
                    );

                    if ($candidate_callable) {
                        $closure_types[] = self::bindMethodTemplates($codebase, new TClosure(
                            $candidate_callable->params,
                            $candidate_callable->return_type,
                            $candidate_callable->purity,
                            callable_id: $candidate_callable->callable_id,
                            templates: $candidate_callable->templates,
                        ));
                    } else {
                        return Type::getClosure();
                    }
                }
            }

            if ($closure_types !== []) {
                return TypeCombiner::combine($closure_types, $codebase)->setParentNodes($parent_nodes);
            }

            return Type::getClosure();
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
