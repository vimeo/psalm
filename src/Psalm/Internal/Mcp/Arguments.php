<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Psalm\Internal\CliUtils;

use function array_map;
use function array_values;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;

/**
 * Reads the arguments of a tool call
 *
 * @internal
 * @psalm-pure
 */
final class Arguments
{
    /**
     * @param array<array-key, mixed> $arguments
     * @return list<string>
     * @psalm-pure
     */
    public static function getPaths(array $arguments): array
    {
        return self::getStrings($arguments, 'paths');
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @return list<string>
     * @psalm-pure
     */
    public static function getStrings(array $arguments, string $name): array
    {
        /** @var mixed $values */
        $values = $arguments[$name] ?? [];

        if (is_string($values)) {
            $values = [$values];
        }

        if (!is_array($values)) {
            throw new ToolError('`' . $name . '` must be a list of strings.');
        }

        return array_values(array_map(
            static fn(mixed $value): string => is_string($value) && $value !== ''
                ? CliUtils::chosenByOperator($value)
                : throw new ToolError('`' . $name . '` must be a list of strings.'),
            $values,
        ));
    }

    /**
     * The agent that started this server asks for the files and symbols of the project for its user, like the
     * arguments of `psalm` do, so its arguments are the operator's
     *
     * @param array<array-key, mixed> $arguments
     * @psalm-pure
     */
    public static function getString(array $arguments, string $name): ?string
    {
        /** @var mixed $value */
        $value = $arguments[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new ToolError('`' . $name . '` must be a string.');
        }

        return CliUtils::chosenByOperator($value);
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @psalm-pure
     */
    public static function getInt(array $arguments, string $name): ?int
    {
        /** @var mixed $value */
        $value = $arguments[$name] ?? null;

        if ($value === null) {
            return null;
        }

        // some clients send numbers as strings
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }

        if (!is_int($value)) {
            throw new ToolError('`' . $name . '` must be an integer.');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @psalm-pure
     */
    public static function getBool(array $arguments, string $name): ?bool
    {
        /** @var mixed $value */
        $value = $arguments[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_bool($value)) {
            throw new ToolError('`' . $name . '` must be a boolean.');
        }

        return $value;
    }
}
