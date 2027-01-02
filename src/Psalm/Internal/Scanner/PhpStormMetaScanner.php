<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\StatementsSource;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;
use ReflectionProperty;

use function count;
use function explode;
use function ltrim;
use function str_contains;
use function str_replace;
use function strtolower;

/**
 * @internal
 */
final class PhpStormMetaScanner
{
    /**
     * @param  list<PhpParser\Node\Arg> $args
     */
    public static function handleOverride(array $args, Codebase $codebase): void
    {
        if (count($args) < 2) {
            return;
        }

        $identifier = $args[0]->value;
        $override = $args[1]->value;

        if ((!$identifier instanceof PhpParser\Node\Expr\StaticCall
                && !$identifier instanceof PhpParser\Node\Expr\FuncCall)
            || !$override instanceof PhpParser\Node\Expr\FuncCall
            || !$override->name instanceof PhpParser\Node\Name
        ) {
            return;
        }

        $override_name = $override->name->toString();
        $map = [];

        if ($override_name === 'map') {
            $map = self::getMap($override->getArgs(), $codebase);
            $offset = $map === [] ? null : self::getOffset($identifier->getArgs(), 0);
        } elseif ($override_name === 'type' || $override_name === 'elementType') {
            $offset = self::getOffset($override->getArgs(), null);
        } else {
            return;
        }

        if ($offset === null) {
            return;
        }

        if ($identifier instanceof PhpParser\Node\Expr\StaticCall) {
            if (!$identifier->class instanceof PhpParser\Node\Name
                || !$identifier->name instanceof PhpParser\Node\Identifier
            ) {
                return;
            }

            $method_name = strtolower($identifier->name->name);

            $codebase->methods->return_type_provider->registerMetaClosure(
                self::getResolvedName($identifier->class),
                static fn(MethodReturnTypeProviderEvent $event): ?Union
                    => $method_name === $event->getMethodNameLowercase()
                        ? self::resolveOverride(
                            $event->getSource(),
                            $event->getContext(),
                            $event->getCodeLocation(),
                            $event->getCallArgs(),
                            $override_name,
                            $offset,
                            $map,
                        )
                        : null,
            );
        } elseif ($identifier->name instanceof PhpParser\Node\Name\FullyQualified) {
            $codebase->functions->return_type_provider->registerMetaClosure(
                $identifier->name->toString(),
                static fn(FunctionReturnTypeProviderEvent $event): ?Union
                    => self::resolveOverride(
                        $event->getStatementsSource(),
                        $event->getContext(),
                        $event->getCodeLocation(),
                        $event->getCallArgs(),
                        $override_name,
                        $offset,
                        $map,
                    ),
            );
        }
    }

    /**
     * The offset given as first argument, `$default` without arguments, null if it isn't a literal
     *
     * @param list<PhpParser\Node\Arg> $args
     * @psalm-mutation-free
     */
    private static function getOffset(array $args, ?int $default): ?int
    {
        if ($args === []) {
            return $default;
        }

        return $args[0]->value instanceof PhpParser\Node\Scalar\Int_ ? $args[0]->value->value : null;
    }

    /**
     * The pattern map() gives for each value of the argument, see resolveMapOverride()
     *
     * @param list<PhpParser\Node\Arg> $args
     * @return array<string>
     */
    private static function getMap(array $args, Codebase $codebase): array
    {
        if ($args === [] || !$args[0]->value instanceof PhpParser\Node\Expr\Array_) {
            return [];
        }

        $map = [];

        foreach ($args[0]->value->items as $array_item) {
            $key = $array_item->key === null ? null : self::getMapString($array_item->key, $codebase);
            $pattern = self::getMapString($array_item->value, $codebase);

            if ($key === null || $pattern === null) {
                continue;
            }

            $map[$key] = $pattern;

            // nothing else may name the classes of a pattern
            foreach (explode('|', $pattern) as $part) {
                if (!str_contains($part, '@')) {
                    $codebase->scanner->queueClassLikeForScanning($part, store_failure: false);
                }
            }
        }

        return $map;
    }

    /**
     * A key or a pattern of a map(): a literal, a `\Foo::class`, or a class constant that is a literal
     */
    private static function getMapString(PhpParser\Node\Expr $expr, Codebase $codebase): ?string
    {
        if ($expr instanceof PhpParser\Node\Scalar\String_) {
            return $expr->value;
        }

        if (!$expr instanceof PhpParser\Node\Expr\ClassConstFetch
            || !$expr->class instanceof PhpParser\Node\Name
            || !$expr->name instanceof PhpParser\Node\Identifier
        ) {
            return null;
        }

        $class_name = self::getResolvedName($expr->class);

        if (strtolower($expr->name->name) === 'class') {
            return $class_name;
        }

        $constant_type = $codebase->classlikes->getClassConstantType(
            $class_name,
            $expr->name->name,
            ReflectionProperty::IS_PRIVATE,
        );

        return $constant_type?->isSingleStringLiteral()
            ? $constant_type->getSingleStringLiteral()->value
            : null;
    }

    /**
     * @psalm-pure
     */
    private static function getResolvedName(PhpParser\Node\Name $name): string
    {
        return $name->getAttribute('resolvedName') ?? $name->toString();
    }

    /**
     * Returns null when the override does not apply, so that the call's return type is inferred as usual.
     *
     * @param list<PhpParser\Node\Arg> $call_args
     * @param array<string> $map
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function resolveOverride(
        StatementsSource $source,
        Context $context,
        CodeLocation $code_location,
        array $call_args,
        string $override_name,
        int $offset,
        array $map,
    ): ?Union {
        if (!$source instanceof StatementsAnalyzer
            || !isset($call_args[$offset])
            || !($call_arg_type = $source->node_data->getType($call_args[$offset]->value))
        ) {
            return null;
        }

        return match ($override_name) {
            'map' => self::resolveMapOverride($call_arg_type, $map, $source->codebase, $context, $code_location),
            'type' => $call_arg_type,
            default => self::resolveElementTypeOverride($call_arg_type),
        };
    }

    /**
     * The pattern of the value of the argument, or the default one of `''`, is a union such as `@Factory|\Foo|null`,
     * where `@` is that value. It doesn't apply if one of its classes doesn't exist.
     *
     * @param array<string> $map
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function resolveMapOverride(
        Union $call_arg_type,
        array $map,
        Codebase $codebase,
        Context $context,
        CodeLocation $code_location,
    ): ?Union {
        if (!$call_arg_type->isSingleStringLiteral()) {
            return null;
        }

        $value = $call_arg_type->getSingleStringLiteral()->value;
        $pattern = $map[$value] ?? $map[''] ?? null;

        if ($pattern === null) {
            return null;
        }

        $types = [];

        foreach (explode('|', $pattern) as $part) {
            if ($part === 'null') {
                $types[] = new TNull();
                continue;
            }

            $class_name = ltrim(str_replace('@', $value, $part), '\\');

            if (!$codebase->classlikes->classOrInterfaceOrEnumExists($class_name, $code_location, $context)) {
                return null;
            }

            $types[] = new TNamedObject($class_name);
        }

        return new Union($types);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function resolveElementTypeOverride(Union $call_arg_type): ?Union
    {
        if (!$call_arg_type->hasArray()) {
            return null;
        }

        /**
         * @var TArray|TKeyedArray
         */
        $array_atomic_type = $call_arg_type->getArray();

        $element_type = $array_atomic_type instanceof TKeyedArray
            ? $array_atomic_type->getGenericValueType()
            : $array_atomic_type->type_params[1];

        return $element_type->isNever() ? null : $element_type;
    }
}
