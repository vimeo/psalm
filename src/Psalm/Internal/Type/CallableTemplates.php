<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\CallableTemplateNameCollector;
use Psalm\Internal\TypeVisitor\CallableTemplateRenamer;
use Psalm\Internal\TypeVisitor\TruncatedLiteralCollector;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\CallableTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function assert;
use function count;
use function ctype_digit;
use function end;
use function preg_match_all;
use function preg_split;
use function str_starts_with;
use function substr;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * The templates a callable type declares itself (`Closure<T>(T): T`).
 *
 * In a callable that declares them, a template is a slot: a template param of the name Psalm gives it, of an
 * owner counting the callable binders between the occurrence and the one declaring it. Callables differing only in
 * the names of their templates are then the same type, and substituting a template of an enclosing scope can't
 * capture one of them. Opening a callable gives its templates names again, of an owner of its own, for the
 * template machinery to infer at a call, or to hold rigid in a comparison.
 *
 * @internal
 */
final class CallableTemplates
{
    /** The owners of the templates of callable types start with it, the prefix of a function's templates */
    public const OWNER_PREFIX = 'fn-@';

    /** The owner of a template being parsed, before the callable is bound */
    public const PARSE_OWNER = 'fn-@local';

    /** The owner of the templates of a callable opened to be called */
    public const OPEN_OWNER = 'fn-@open';

    /** The owner of the templates of a callable held rigid: each stands for any type its bound allows */
    public const RIGID_OWNER = 'fn-@rigid';

    /** @psalm-pure */
    public static function getSlotName(int $slot): string
    {
        return '@' . $slot;
    }

    /**
     * Delimits what a slot prints as until the callable declaring it names it: a control character, which no type
     * prints otherwise (a literal string escapes it)
     */
    private const PLACEHOLDER_DELIMITER = "\x7F";

    /**
     * What a slot prints as until the callable declaring it names it
     *
     * @psalm-pure
     */
    public static function getPlaceholder(int $distance, int $slot): string
    {
        return self::PLACEHOLDER_DELIMITER . $distance . ':' . $slot . self::PLACEHOLDER_DELIMITER;
    }

    /**
     * What a template of a callable type prints as: its name, or the placeholder of a slot
     *
     * @psalm-pure
     */
    public static function getPrintedName(string $param_name, string $defining_class): string
    {
        return self::isSlotOwner($defining_class)
            ? self::getPlaceholder((int) substr($defining_class, 4), (int) substr($param_name, 1))
            : $param_name;
    }

    /**
     * Names the `$count` templates of the callable whose printed form is `$printed`: the placeholders of its slots,
     * which no other type prints, become `T`, `T2`, ..., names nothing else in it uses, while those of the callables
     * it is in move one binder closer. The names depend only on the printed type, so callables differing only in
     * the names written print the same, and no name hides a class or another template.
     *
     * @psalm-pure
     */
    public static function nameTemplates(string $printed, int $count): string
    {
        $parts = preg_split('/\x7F(\\d+):(\\d+)\x7F/', $printed, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$printed];

        $used = [];
        for ($i = 0, $l = count($parts); $i < $l; $i += 3) {
            if (preg_match_all('/[a-zA-Z_\\x80-\\xff][a-zA-Z0-9_\\x80-\\xff]*/', $parts[$i] ?? '', $matches) > 0) {
                foreach ($matches[0] ?? [] as $word) {
                    $used[$word] = true;
                }
            }
        }

        $names = self::getUnusedNames($used, $count);
        $named = '';

        for ($i = 0, $l = count($parts); $i < $l; $i += 3) {
            $named .= $parts[$i];

            if (!isset($parts[$i + 2])) {
                break;
            }

            $distance = (int) $parts[$i + 1];
            $slot = (int) $parts[$i + 2];

            $named .= $distance === 0
                ? $names[$slot] ?? self::getPlaceholder(0, $slot)
                : self::getPlaceholder($distance - 1, $slot);
        }

        return $named;
    }

    /**
     * The id of a type, followed by the literal strings it shortens in full, so that types differing only after the
     * shortened part don't have the same id
     *
     * @psalm-pure
     */
    public static function getExactId(TCallable|TClosure|Union $type): string
    {
        $collector = new TruncatedLiteralCollector();
        $collector->traverse($type);

        return $type->getId() . $collector->getLiterals();
    }

    /** @psalm-pure */
    public static function getSlotOwner(int $distance): string
    {
        return self::OWNER_PREFIX . $distance;
    }

    /**
     * Whether a template of this owner is a template of a callable type, of any form
     *
     * @psalm-pure
     */
    public static function isCallableTemplateOwner(string $defining_class): bool
    {
        return str_starts_with($defining_class, self::OWNER_PREFIX);
    }

    /**
     * Whether a template of this owner is a slot of a callable binder
     *
     * @psalm-pure
     */
    public static function isSlotOwner(string $defining_class): bool
    {
        return str_starts_with($defining_class, self::OWNER_PREFIX)
            && ctype_digit($defining_class[4] ?? '');
    }

    /**
     * Makes the templates of `$owner` that `$templates` declare (by the names written) the templates the callable
     * declares, named as Psalm names them
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param non-empty-list<CallableTemplateParam> $templates the declarations, in which they may appear too
     * @return TCallableType
     */
    public static function bind(TCallable|TClosure $callable, string $owner, array $templates): TCallable|TClosure
    {
        $names = [];

        foreach ($templates as $slot => $template) {
            $names[$template->name] = $slot;
        }

        $slot_names = [];

        foreach ($templates as $slot => $_) {
            $slot_names[] = self::getSlotName($slot);
        }

        $renamer = new CallableTemplateRenamer(true, $names, $slot_names, $owner);

        $bound_templates = [];

        foreach ($templates as $slot => $template) {
            $renamer->traverse($template);
            $bound_templates[] = new CallableTemplateParam($slot_names[$slot], $template->as, $template->default);
        }

        $renamer->traverse($callable);

        return $callable->setTemplates($bound_templates);
    }

    /**
     * The closure of a closure literal declaring `@template`, with the templates it declares bound: its type is
     * generic, as `Closure<T>(T): T` is
     *
     * @param TClosure $closure the closure as its storage types it, its templates of the owner the storage gives them
     */
    public static function bindDeclaredTemplates(TClosure $closure, FunctionLikeStorage $storage): TClosure
    {
        $declared = self::getDeclaredTemplates($storage);

        if ($declared === null) {
            return $closure;
        }

        [, $owner, $templates] = $declared;

        try {
            return self::bind($closure, $owner, $templates);
        } catch (TypeParseTreeException) {
            // a template it can't bind, as of a conditional type, leaves the closure as typed by its storage
            return $closure;
        }
    }

    /**
     * The closure of a closure literal declaring `@template` with names for them again, as its storage gives them
     */
    public static function openDeclaredTemplates(TClosure $closure, FunctionLikeStorage $storage): TClosure
    {
        $declared = self::getDeclaredTemplates($storage);

        if ($declared === null || $closure->templates === null) {
            return $closure;
        }

        return self::open($closure, $declared[1], $declared[0])[0];
    }

    /**
     * The templates a closure literal declares with `@template`, not those of its purity
     *
     * @return array{list<string>, string, non-empty-list<CallableTemplateParam>}|null
     * @psalm-capabilities read-props
     */
    private static function getDeclaredTemplates(FunctionLikeStorage $storage): ?array
    {
        $names = [];
        $owner = null;
        $templates = [];

        foreach ($storage->template_types ?? [] as $name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                if (Capabilities::isPurityType($bound)) {
                    continue;
                }

                $names[] = $name;
                $owner = $defining_class;
                $templates[] = new CallableTemplateParam($name, $bound, $storage->template_defaults[$name] ?? null);
            }
        }

        if ($owner === null || $templates === []) {
            return null;
        }

        return [$names, $owner, $templates];
    }

    /**
     * Gives the templates the callable declares names of `$owner`: `$names`, else names no type in it uses
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param ?list<string> $names
     * @return array{TCallableType, list<TTemplateParam>, list<?Union>} the callable without templates of its own,
     *     its templates and their defaults
     */
    public static function open(TCallable|TClosure $callable, string $owner, ?array $names = null): array
    {
        $templates = $callable->templates;

        if ($templates === null) {
            throw new UnexpectedValueException('The callable declares no templates');
        }

        $slot_names = $names ?? self::getFreshNames([$callable], count($templates));
        $slots = [];

        foreach ($templates as $slot => $template) {
            $slots[$template->name] = $slot;
        }

        $bounds = [];
        $defaults = [];
        $template_params = [];

        // a bound or default may use the templates declared before it
        foreach ($templates as $slot => $template) {
            $renamer = new CallableTemplateRenamer(false, $slots, $slot_names, $owner, $bounds);

            $bound = $template->as;
            $renamer->traverse($bound);
            $default = $template->default;

            if ($default) {
                $renamer->traverse($default);
            }

            $bounds[$slot] = $bound;
            $defaults[] = $default;
            $template_params[] = new TTemplateParam($slot_names[$slot], $bound, $owner);
        }

        $renamer = new CallableTemplateRenamer(false, $slots, $slot_names, $owner, $bounds);
        $opened = $callable->setTemplates(null);
        $renamer->traverse($opened);

        return [$opened, $template_params, $defaults];
    }

    /**
     * The instance of a generic callable that a callable of the given parameters calls: its templates are
     * inferred from the parameters, in which the templates of $template_result stand for what it inferred of them,
     * else for their bounds. Where the parameters break a bound of the callable, its templates stand for their
     * defaults or bounds, for the comparison of the instance to report the mismatch.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param list<FunctionLikeParameter>|null $params
     * @return TCallableType
     */
    public static function instantiateFor(
        Codebase $codebase,
        TCallable|TClosure $callable,
        ?array $params,
        ?TemplateResult $template_result = null,
    ): TCallable|TClosure {
        $bounds_result = null;

        if ($template_result && $template_result->template_types) {
            $bounds_result = new TemplateResult([], []);
            $bounds_result->lower_bounds = $template_result->lower_bounds;

            foreach ($template_result->template_types as $template_name => $bounds) {
                foreach ($bounds as $defining_class => $bound) {
                    $bounds_result->lower_bounds[$template_name][$defining_class] ??= [new TemplateBound($bound)];
                }
            }
        }

        $arg_types = [];

        foreach ($params ?? [] as $offset => $param) {
            if ($param->type) {
                $arg_types[$offset] = $bounds_result
                    ? TemplateInferredTypeReplacer::replace($param->type, $bounds_result, $codebase)
                    : $param->type;
            }
        }

        $instance = self::instantiate($codebase, $callable, $arg_types) ?? self::instantiate($codebase, $callable, []);
        assert($instance !== null);

        return $instance;
    }

    /**
     * The instance of a generic callable whose templates stand for their bounds, whatever their defaults: what a
     * call of it may take and return for any type they allow
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @return TCallableType
     */
    public static function instantiateAtBounds(Codebase $codebase, TCallable|TClosure $callable): TCallable|TClosure
    {
        [$opened, $template_params] = self::open($callable, self::OPEN_OWNER);
        $inferred = new TemplateResult([], []);

        foreach ($template_params as $template_param) {
            $inferred->lower_bounds[$template_param->param_name][self::OPEN_OWNER] = [new TemplateBound(
                TemplateInferredTypeReplacer::replace($template_param->as, $inferred, $codebase),
            )];
        }

        return $opened->replaceTemplateTypesWithArgTypes($inferred, $codebase);
    }

    /**
     * The callable that a call with arguments of the given types calls: its templates inferred from the
     * arguments, else their defaults, else their bounds. Null if an inferred type is outside a bound.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<int, ?Union> $arg_types by the offset of the parameter
     * @return TCallableType|null
     */
    public static function instantiate(
        Codebase $codebase,
        TCallable|TClosure $callable,
        array $arg_types,
    ): TCallable|TClosure|null {
        [$opened, $template_params, $defaults] = self::open($callable, self::OPEN_OWNER);

        $template_types = [];

        foreach ($template_params as $template_param) {
            $template_types[$template_param->param_name][self::OPEN_OWNER] = $template_param->as;
        }

        $template_result = new TemplateResult($template_types, []);

        $params = $opened->params ?? [];
        $last_param = end($params) ?: null;

        foreach ($arg_types as $offset => $arg_type) {
            $param = $params[$offset] ?? ($last_param && $last_param->is_variadic ? $last_param : null);

            if ($param === null || $param->type === null || $arg_type === null) {
                continue;
            }

            TemplateStandinTypeReplacer::fillTemplateResult(
                $param->type,
                $template_result,
                $codebase,
                null,
                $arg_type,
            );
        }

        $inferred = new TemplateResult([], []);

        foreach ($template_params as $slot => $template_param) {
            $lower_bounds = $template_result->lower_bounds[$template_param->param_name][self::OPEN_OWNER] ?? null;

            if ($lower_bounds !== null) {
                $type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($lower_bounds, $codebase);

                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type,
                    TemplateInferredTypeReplacer::replace($template_param->as, $inferred, $codebase),
                )) {
                    return null;
                }
            } else {
                $type = TemplateInferredTypeReplacer::replace(
                    $defaults[$slot] ?? $template_param->as,
                    $inferred,
                    $codebase,
                );
            }

            $inferred->lower_bounds[$template_param->param_name][self::OPEN_OWNER] = [new TemplateBound($type)];
        }

        $instance = $opened->replaceTemplateTypesWithArgTypes($inferred, $codebase);
        $instance_params = $instance->params ?? [];
        $last_instance_param = end($instance_params) ?: null;

        // an argument the inference left out of a bound is no argument of the instance
        foreach ($arg_types as $offset => $arg_type) {
            $param = $instance_params[$offset] ?? ($last_instance_param?->is_variadic ? $last_instance_param : null);

            if ($arg_type !== null
                && $param?->type !== null
                && !UnionTypeComparator::isContainedBy($codebase, $arg_type, $param->type)
            ) {
                return null;
            }
        }

        return $instance;
    }

    /**
     * Names for templates of the callables, `T`, `T2`, ..., that no type in their signatures uses
     *
     * @param non-empty-list<TCallable|TClosure> $callables
     * @return list<string>
     * @psalm-pure
     */
    public static function getFreshNames(array $callables, int $count): array
    {
        $collector = new CallableTemplateNameCollector();
        $collector->traverseArray($callables);

        return self::getUnusedNames($collector->getNames(), $count);
    }

    /**
     * @param array<string, true> $used
     * @return list<string>
     * @psalm-pure
     */
    private static function getUnusedNames(array $used, int $count): array
    {
        $names = [];

        for ($i = 1; count($names) < $count; $i++) {
            $name = $i === 1 ? 'T' : 'T' . $i;

            if (!isset($used[$name])) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
