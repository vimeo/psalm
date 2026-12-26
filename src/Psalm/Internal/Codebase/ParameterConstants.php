<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use function dirname;
use function explode;
use function str_contains;
use function strtolower;

/**
 * The builtin constants the parameters of builtin functions and methods take
 * (dictionaries/ParameterConstantsMap.php).
 *
 * A constant is named by its key (see getKey()): the constant's name, or the lowercase class name, `::` and the
 * constant's name.
 *
 * @internal
 */
final class ParameterConstants
{
    /**
     * @var null|array<lowercase-string, array<string, array{
     *     bitmask: bool,
     *     constants: array<string, true>,
     *     exclusive: list<list<string>>,
     * }>>
     */
    private static ?array $parameters = null;

    /** @var array<string, string> the name of each constant of the map, by key */
    private static array $names = [];

    /**
     * The constants each parameter of $function_id (`Class::method` for a method) takes, by parameter name: whether
     * the parameter takes several of them combined with `|`, the keys of the constants, and the groups of keys that
     * exclude each other. Null if the map has none of its parameters.
     *
     * @return null|array<string, array{
     *     bitmask: bool,
     *     constants: array<string, true>,
     *     exclusive: list<list<string>>,
     * }>
     * @psalm-capabilities read-globals|write-globals
     */
    public static function getParameters(string $function_id): ?array
    {
        return self::load()[strtolower($function_id)] ?? null;
    }

    /**
     * The name of a constant of the map, or null if no parameter of the map takes it.
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function getName(string $key): ?string
    {
        self::load();

        return self::$names[$key] ?? null;
    }

    /**
     * @psalm-pure
     */
    public static function getKey(string $constant_name): string
    {
        if (!str_contains($constant_name, '::')) {
            return $constant_name;
        }

        [$class_name, $name] = explode('::', $constant_name, 2);

        return strtolower($class_name) . '::' . $name;
    }

    /**
     * @return array<lowercase-string, array<string, array{
     *     bitmask: bool,
     *     constants: array<string, true>,
     *     exclusive: list<list<string>>,
     * }>>
     * @psalm-capabilities read-globals|write-globals
     */
    private static function load(): array
    {
        if (self::$parameters !== null) {
            return self::$parameters;
        }

        /**
         * @var array<string, array<string, array{
         *     type: 'single'|'bitmask',
         *     constants: list<string>,
         *     exclusiveGroups?: list<list<string>>,
         * }>>
         */
        $map = require(dirname(__DIR__, 4) . '/dictionaries/ParameterConstantsMap.php');

        $parameters = [];

        foreach ($map as $function_id => $function_parameters) {
            foreach ($function_parameters as $parameter_name => $parameter) {
                $constants = [];

                foreach ($parameter['constants'] as $constant_name) {
                    $key = self::getKey($constant_name);
                    $constants[$key] = true;
                    self::$names[$key] = $constant_name;
                }

                $exclusive = [];

                foreach ($parameter['exclusiveGroups'] ?? [] as $group) {
                    $keys = [];

                    foreach ($group as $constant_name) {
                        $keys[] = self::getKey($constant_name);
                    }

                    $exclusive[] = $keys;
                }

                $parameters[strtolower($function_id)][$parameter_name] = [
                    'bitmask' => $parameter['type'] === 'bitmask',
                    'constants' => $constants,
                    'exclusive' => $exclusive,
                ];
            }
        }

        return self::$parameters = $parameters;
    }
}
