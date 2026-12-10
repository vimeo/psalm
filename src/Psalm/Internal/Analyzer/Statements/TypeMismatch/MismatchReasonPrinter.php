<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

use Psalm\Codebase;
use Psalm\Internal\Type\Comparator\MismatchKind;
use Psalm\Internal\Type\Comparator\MismatchPart;
use Psalm\Internal\Type\Comparator\MismatchReason;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_slice;
use function count;
use function implode;
use function is_int;
use function usort;

/**
 * Names the parts of a type that do not fit the type expected of it, as the lines that follow the message of the
 * issue
 *
 * @internal
 */
final class MismatchReasonPrinter
{
    private const MAX_LINES = 5;

    private const MAX_KEYS_PER_LINE = 5;

    /**
     * The lines that explain why $input_type does not fit $container_type, to append to the message of an issue.
     * Pass the null and false options of the comparison that found the mismatch.
     */
    public static function explain(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null = true,
        bool $ignore_false = true,
    ): MismatchExplanation {
        if (!self::mayNameParts($container_type)) {
            return new MismatchExplanation();
        }

        $reasons = self::collect($codebase, $input_type, $container_type, $ignore_null, $ignore_false);
        [$lines, $names_each_key] = self::getLines($reasons);

        if ($reasons === null || $lines === []) {
            return new MismatchExplanation();
        }

        $input_shape = $input_type->isSingleAtomic() ? $input_type->getSingleAtomic() : null;

        return new MismatchExplanation(
            "\n  " . implode("\n  ", $lines),
            $names_each_key
                && self::nameKeys($reasons)
                && !self::leaveOutOthers($reasons)
                && $input_shape instanceof TKeyedArray
                && !$input_shape->isGenericList()
                && !$input_shape->is_callable
                && !$input_shape->hasDisjointMembers()
                ? ($input_shape->is_list ? 'list{…}' : 'array{…}')
                : null,
        );
    }

    /**
     * Whether the comparison with the type may name a part that does not fit: only that of an array, a generic object
     * or a callable does
     *
     * @psalm-pure
     */
    private static function mayNameParts(Union $container_type): bool
    {
        foreach ($container_type->getAtomicTypes() as $container_type_part) {
            if ($container_type_part instanceof TKeyedArray
                || $container_type_part instanceof TArray
                || $container_type_part instanceof TGenericObject
                || $container_type_part instanceof TIterable
                || $container_type_part instanceof TCallable
                || $container_type_part instanceof TClosure
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the reasons are about the keys of an array shape: the provided shape then needs no entries to read them
     *
     * @param list<MismatchReason> $reasons
     * @psalm-pure
     */
    private static function nameKeys(array $reasons): bool
    {
        foreach ($reasons as $reason) {
            if ($reason->part !== MismatchPart::Offset) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the reasons, or those of an entry, are only those every shape gives, of several the value or the
     * expected type may be
     *
     * @param list<MismatchReason> $reasons
     * @psalm-pure
     */
    private static function leaveOutOthers(array $reasons): bool
    {
        foreach ($reasons as $reason) {
            if ($reason->among_others || ($reason->because !== null && self::leaveOutOthers($reason->because))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compares the two types once more, as the comparison that found the mismatch did, with a result that has the
     * comparators record the parts that do not fit
     *
     * @return ?non-empty-list<MismatchReason> null if the parts that do not fit are not all named
     */
    private static function collect(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null,
        bool $ignore_false,
    ): ?array {
        $comparison_result = new TypeComparisonResult();
        $comparison_result->mismatch_reasons = [];

        if (UnionTypeComparator::isContainedBy(
            $codebase,
            $input_type,
            $container_type,
            $ignore_null,
            $ignore_false,
            $comparison_result,
        )) {
            return null;
        }

        return $comparison_result->mismatch_reasons === [] ? null : $comparison_result->mismatch_reasons;
    }

    /**
     * @param ?list<MismatchReason> $reasons
     * @return string a line for each way the parts fail, each after a line break and two spaces
     * @psalm-external-mutation-free
     */
    public static function print(?array $reasons): string
    {
        $lines = self::getLines($reasons)[0];

        return $lines === [] ? '' : "\n  " . implode("\n  ", $lines);
    }

    /**
     * Prints the keys that fail in the same way on one line, the lines in the order of MismatchKind's cases, and the
     * keys of a line in the order the shape that has them prints them
     *
     * @param ?list<MismatchReason> $reasons
     * @return array{list<string>, bool} the lines, and whether they name each key that fails
     * @psalm-external-mutation-free
     */
    private static function getLines(?array $reasons): array
    {
        if ($reasons === null || $reasons === []) {
            return [[], false];
        }

        $leaves = [];
        self::flatten($reasons, [], null, $leaves);

        /**
         * @var list<array{MismatchReason, ?MismatchReason, non-empty-list<string>}> the first reason of each line, the
         *                                                                           part its paths are within, and its
         *                                                                           paths
         */
        $groups = [];
        /** @var array<string, int> the group of each line, by the line without its keys */
        $groups_by_line = [];
        /** @var array<string, array<string, true>> the paths each line names */
        $paths_by_line = [];

        foreach ($leaves as [$reason, $path, $within]) {
            $expected_id = $reason->expected?->getId();
            $provided_id = $reason->provided?->getId();

            // the ids of two different types can read the same (a long literal is cut): such a line would not say
            // what differs, and the others would not be the whole of the mismatch
            if ($expected_id !== null && $expected_id === $provided_id) {
                return [[], false];
            }

            $names_offset = self::isOffset($reason->part);
            $path = $path === [] ? '' : self::getPath($path, $within !== null);

            // a part is printed with its path on a line of its own, and the values of an array share a line only
            // with other values
            $line_key = $reason->kind->name . ' ' . $reason->part->name
                . ' ' . ($within === null ? '' : self::getName($within))
                . ' ' . ($names_offset ? '' : self::getName($reason) . ' ' . $path)
                . ' ' . ($expected_id ?? '') . ' ' . ($provided_id ?? '');

            if (isset($groups_by_line[$line_key])) {
                $i = $groups_by_line[$line_key];

                // two lines would read the same for keys that fail differently
                if (!$groups[$i][0]->failsLike($reason)) {
                    return [[], false];
                }

                // a variadic param fails the same way for each argument passed to it
                if (!isset($paths_by_line[$line_key][$path])) {
                    $paths_by_line[$line_key][$path] = true;
                    $groups[$i][2][] = $path;
                }

                continue;
            }

            $groups_by_line[$line_key] = count($groups);
            $paths_by_line[$line_key] = [$path => true];
            $groups[] = [$reason, $within, [$path]];
        }

        $lines = [];
        $names_each_key = true;

        foreach (MismatchKind::cases() as $kind) {
            foreach ($groups as [$reason, $within, $paths]) {
                if ($reason->kind === $kind) {
                    $lines[] = self::isOffset($reason->part)
                        ? self::getLine($reason, $within, $paths)
                        : self::getPartLine($reason, $paths[0]);
                    $names_each_key = $names_each_key && count($paths) <= self::MAX_KEYS_PER_LINE;
                }
            }
        }

        $more = count($lines) - self::MAX_LINES;

        if ($more > 0) {
            $lines = array_slice($lines, 0, self::MAX_LINES);
            $lines[] = '…and ' . $more . ' more';

            return [$lines, false];
        }

        return [$lines, $names_each_key];
    }

    /**
     * The line of the offsets that fail as $reason says
     *
     * @param ?MismatchReason $within the part (a type param, a parameter of a callable) the offsets are within
     * @param non-empty-list<string> $paths
     * @psalm-pure
     */
    private static function getLine(MismatchReason $reason, ?MismatchReason $within, array $paths): string
    {
        $more = count($paths) - self::MAX_KEYS_PER_LINE;
        $of = $within === null ? '' : ' of ' . self::getName($within);
        $subject = implode(', ', array_slice($paths, 0, self::MAX_KEYS_PER_LINE))
            . ($more > 0 ? ' and ' . $more . ' more' : '') . $of;
        $values = $paths === ['[*]'];
        $several = $values || count($paths) > 1;

        return match ($reason->kind) {
            MismatchKind::Missing => ($several ? 'keys ' . $subject . ' are' : 'key ' . $subject . ' is') . ' missing',
            MismatchKind::PossiblyUndefined => ($several ? 'keys ' . $subject . ' are' : 'key ' . $subject . ' is')
                . ' possibly undefined',
            MismatchKind::Unexpected => ($several ? 'extra keys ' : 'extra key ') . $subject,
            default => ($values ? 'values' . $of : ($several ? 'offsets ' : 'offset ') . $subject)
                . self::getTypes($reason, $several, $within?->part === MismatchPart::CallableParam),
        };
    }

    /**
     * The line of a type param, the keys of an array, a parameter or the return type of a callable, within the
     * offsets of $path
     *
     * @psalm-mutation-free
     */
    private static function getPartLine(MismatchReason $reason, string $path): string
    {
        $expected = $reason->expected?->getId() ?? '';
        $provided = $reason->provided?->getId() ?? '';
        $of = $path === '' ? '' : ' of offset ' . $path;
        $at = $path === '' ? '' : ' at offset ' . $path;

        return match ($reason->part) {
            MismatchPart::TemplateParam => self::getName($reason) . $of . match ($reason->kind) {
                MismatchKind::NotIdentical => ' expects exactly ' . $expected . ', ' . $provided . ' provided',
                MismatchKind::NotAccepted => ' must accept ' . $expected . ', ' . $provided . ' provided',
                default => ' expects ' . $expected . ', ' . $provided . ' provided',
            },
            MismatchPart::CallableParam => self::getName($reason) . $at . ($reason->kind === MismatchKind::Missing
                ? ' is required, but ' . self::getArgumentsPassed($reason->owner)
                : ' takes ' . $expected . ', ' . $provided . ' is passed'),
            MismatchPart::CallableReturn => 'the callable' . $at . ' returns ' . $provided . ', ' . $expected
                . ' expected',
            default => 'keys' . $of . ' expect ' . $expected . ', ' . $provided . ' provided',
        };
    }

    /**
     * What an offset expects and what it is given: within a parameter of a callable, the expected type is the type
     * the callable takes, the other one is what is passed to it
     *
     * @psalm-pure
     */
    private static function getTypes(MismatchReason $reason, bool $several, bool $within_a_parameter): string
    {
        $types = ' ' . ($reason->expected?->getId() ?? '') . ', ' . ($reason->provided?->getId() ?? '');

        return $within_a_parameter
            ? ($several ? ' take' : ' takes') . $types . ' is passed'
            : ($several ? ' expect' : ' expects') . $types . ' provided';
    }

    /**
     * How many arguments the callable passes: at most one for each of its params, when some may be left out
     *
     * @psalm-mutation-free
     */
    private static function getArgumentsPassed(Atomic $callable): string
    {
        $params = $callable instanceof TCallable || $callable instanceof TClosure ? $callable->params ?? [] : [];
        $count = count($params);
        $some_optional = false;

        foreach ($params as $param) {
            $some_optional = $some_optional || $param->is_optional;
        }

        return match (true) {
            $count === 0 => 'no argument is passed',
            $count === 1 => ($some_optional ? 'at most' : 'only') . ' 1 argument is passed',
            default => ($some_optional ? 'at most ' : 'only ') . $count . ' arguments are passed',
        };
    }

    /**
     * The name of a part that is not an offset
     *
     * @psalm-pure
     */
    private static function getName(MismatchReason $reason): string
    {
        return match ($reason->part) {
            MismatchPart::TemplateParam => '@template ' . $reason->name,
            MismatchPart::CallableParam => 'parameter ' . (is_int($reason->name) ? '' : '$') . $reason->name
                . ' of the callable',
            MismatchPart::CallableReturn => 'the callable\'s return type',
            default => 'the keys',
        };
    }

    /**
     * @psalm-pure
     */
    private static function isOffset(MismatchPart $part): bool
    {
        return $part === MismatchPart::Offset || $part === MismatchPart::Values;
    }

    /**
     * The offsets a part is within: `'user'` for one key alone, else `['user']['zip']`, with `[*]` for the values of
     * an array
     *
     * @param non-empty-list<string> $path
     * @psalm-pure
     */
    private static function getPath(array $path, bool $bracketed): string
    {
        return !$bracketed && count($path) === 1 && $path[0] !== '*' ? $path[0] : '[' . implode('][', $path) . ']';
    }

    /**
     * Adds the reasons that name a part without naming the parts within it, with the offsets that lead to them, and
     * the part (a type param, a parameter of a callable) the offsets are within. A reason whose part fails by the
     * parts within it is replaced by them, but a part within an offset or within another part, which would need a
     * line with two of them, is named itself.
     *
     * @param list<MismatchReason> $reasons
     * @param list<string> $path the offsets the reasons are within: each key as the shape that has it prints it, `*`
     *                           for the values of an array
     * @param ?MismatchReason $within the part the offsets are within
     * @param list<array{MismatchReason, list<string>, ?MismatchReason}> $leaves
     * @psalm-external-mutation-free
     */
    private static function flatten(array $reasons, array $path, ?MismatchReason $within, array &$leaves): void
    {
        foreach (self::sort($reasons) as $reason) {
            if (self::isOffset($reason->part)) {
                $reason_path = [
                    ...$path,
                    $reason->part === MismatchPart::Values ? '*' : self::getKey($reason->owner, $reason->name),
                ];

                if ($reason->because !== null) {
                    self::flatten($reason->because, $reason_path, $within, $leaves);
                } else {
                    $leaves[] = [$reason, $reason_path, $within];
                }
            } elseif ($reason->because !== null
                && $path === []
                && self::nameOffsetsOnly($reason->because, $reason->part === MismatchPart::CallableParam)
            ) {
                self::flatten($reason->because, [], $reason, $leaves);
            } else {
                $leaves[] = [$reason, $path, null];
            }
        }
    }

    /**
     * Whether the reasons name offsets only, all the way down. Within a parameter of a callable, the value passed
     * is compared with what the parameter takes, so only a wrong type reads right there.
     *
     * @param list<MismatchReason> $reasons
     * @psalm-pure
     */
    private static function nameOffsetsOnly(array $reasons, bool $types_only): bool
    {
        foreach ($reasons as $reason) {
            if (!self::isOffset($reason->part)
                || ($reason->because === null
                    ? $types_only && $reason->kind !== MismatchKind::NotContained
                    : !self::nameOffsetsOnly($reason->because, $types_only))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Puts the reasons of each run of reasons about the keys of one shape in the order that shape prints its keys
     *
     * @param list<MismatchReason> $reasons
     * @return list<MismatchReason>
     * @psalm-pure
     */
    private static function sort(array $reasons): array
    {
        $sorted = [];
        $run = [];

        foreach ($reasons as $reason) {
            if ($run !== [] && $run[0]->owner !== $reason->owner) {
                usort($run, self::compare(...));
                $sorted = [...$sorted, ...$run];
                $run = [];
            }

            $run[] = $reason;
        }

        usort($run, self::compare(...));

        return [...$sorted, ...$run];
    }

    /**
     * @psalm-pure
     */
    private static function compare(MismatchReason $reason, MismatchReason $other_reason): int
    {
        return self::getOrder($reason) <=> self::getOrder($other_reason);
    }

    /**
     * Where the shape that has the key prints it: the offset of a list entry, or the start of the text a shape's id
     * sorts its entries by (`a0: int` before `a: int`), which never compares as a number. The `?` of an optional key
     * never changes the order: it follows the key where `:` would, and both sort after digits, before letters and `_`.
     * The other parts stay in the order they fail in.
     *
     * @psalm-pure
     */
    private static function getOrder(MismatchReason $reason): int|string
    {
        $owner = $reason->owner;

        if ($reason->part !== MismatchPart::Offset || !$owner instanceof TKeyedArray) {
            return 0;
        }

        if ($owner->is_list && is_int($reason->name)) {
            return $reason->name;
        }

        return $owner->getKeyId($reason->name) . ':';
    }

    /**
     * A key as the shape's id prints it, but a string key it prints bare quoted
     *
     * @psalm-pure
     */
    private static function getKey(Atomic $owner, int|string $name): string
    {
        $key_id = $owner instanceof TKeyedArray ? $owner->getKeyId($name) : (string) $name;

        return $key_id === $name ? '\'' . $key_id . '\'' : $key_id;
    }
}
