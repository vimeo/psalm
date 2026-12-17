<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;

use function array_all;
use function array_keys;
use function count;
use function explode;
use function implode;
use function preg_match;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

/**
 * The capabilities (permissions to perform side effects) a function-like, a class or a
 * closure type may use, as a bitmask.
 *
 * A function-like may only perform an operation, or call another function-like, when its own
 * capabilities include every capability the operation or callee requires. The empty set is
 * "pure": the return value depends only on the arguments.
 *
 * Being sets, capabilities may only be compared with {@see self::NONE} and {@see self::ALL}:
 * test them with {@see self::allowsAnyOf()}, or with {@see self::equals()} for an exact set.
 *
 * @psalm-type CapabilitySet = int-mask<
 *     Capabilities::READ_PROPS,
 *     Capabilities::WRITE_THIS_PROPS,
 *     Capabilities::WRITE_PROPS,
 *     Capabilities::READ_GLOBALS,
 *     Capabilities::WRITE_OTHER_GLOBALS,
 *     Capabilities::WRITE_REFS,
 *     Capabilities::IO,
 *     Capabilities::TIME,
 *     Capabilities::WRITE_CACHES
 * >
 * @psalm-immutable
 * @api
 */
final class Capabilities
{
    /** No side effects at all: the classic pure function. */
    public const NONE = 0;

    /**
     * Reading instance properties of mutable objects (including `$this`).
     * Reading the properties of `@psalm-immutable` objects never needs a capability.
     */
    public const READ_PROPS = 1 << 0;

    /** Writing or unsetting properties of `$this`. */
    public const WRITE_THIS_PROPS = 1 << 1;

    /** Writing or unsetting properties of objects other than `$this`. */
    public const WRITE_PROPS = 1 << 2;

    /** Reading static properties, superglobals and variables imported with `global`. */
    public const READ_GLOBALS = 1 << 3;

    /**
     * Writing global state other than caches: what {@see self::WRITE_GLOBALS} adds to
     * {@see self::WRITE_CACHES}. Only meaningful as part of the former.
     */
    public const WRITE_OTHER_GLOBALS = 1 << 4;

    /** Writing static properties, superglobals, `global` variables, and using `static` variables. */
    public const WRITE_GLOBALS = self::WRITE_OTHER_GLOBALS | self::WRITE_CACHES;

    /** Writing through by-reference parameters. Writing a variable captured by reference from an outer scope is impure. */
    public const WRITE_REFS = 1 << 5;

    /** Input/output and other side effects: `echo`, `print`, `exit` with a message, impure builtins. */
    public const IO = 1 << 6;

    /** Reading the clock: `time()`, `microtime()`, `date()` without a timestamp, … */
    public const TIME = 1 << 7;

    /**
     * Writing caches, memoized values and telemetry: state whose writes don't change what the code
     * computes. Only a function-like declaring it may use it, and its body may then write global
     * state and the properties of any object; for its callers it stands for those writes alone, so
     * that it may be called where writing other state isn't allowed.
     */
    public const WRITE_CACHES = 1 << 8;

    /** Every capability: the default for unannotated code. */
    public const ALL = (1 << 9) - 1;

    /** What `@psalm-mutation-free` allows. */
    public const MUTATION_FREE = self::READ_PROPS;

    /** What `@psalm-external-mutation-free` allows. */
    public const EXTERNAL_MUTATION_FREE = self::READ_PROPS | self::WRITE_THIS_PROPS | self::WRITE_REFS;

    /**
     * What the methods of a class with `@psalm-taint-specialize` may do. Each instance of such a class
     * holds its own taints, which only follow the variables the instance is assigned to: the instance
     * may not change once constructed, as the change would not reach the other variables holding it,
     * and its methods may not write other objects or global state but caches.
     */
    public const TAINT_SPECIALIZED = self::READ_PROPS
        | self::READ_GLOBALS
        | self::WRITE_REFS
        | self::IO
        | self::TIME
        | self::WRITE_CACHES;

    /**
     * The capabilities a method call still requires from its caller when the receiver's own state
     * may be mutated freely (the receiver is freshly created or otherwise pure-compatible):
     * everything except what only concerns the receiver.
     */
    public const RECEIVER_LOCAL = self::READ_PROPS | self::WRITE_THIS_PROPS | self::WRITE_REFS;

    /**
     * The names usable in `@psalm-capabilities`, in `Closure[...]`/`callable[...]` types and as
     * class template arguments, with the capability set each one denotes. Each capability name
     * denotes that capability alone: `write-props` does not allow reading properties, which
     * needs `read-props` as well.
     *
     * @var array<non-empty-string, int>
     */
    public const NAMES = [
        'pure' => self::NONE,
        'read-props' => self::READ_PROPS,
        'write-this-props' => self::WRITE_THIS_PROPS,
        'write-props' => self::WRITE_PROPS,
        'read-globals' => self::READ_GLOBALS,
        'write-globals' => self::WRITE_GLOBALS,
        'write-refs' => self::WRITE_REFS,
        'io' => self::IO,
        'time' => self::TIME,
        'write-caches' => self::WRITE_CACHES,
        'impure' => self::ALL,
    ];

    /**
     * The name of each capability, in the order they are printed. A name is printed when the set has all
     * the bits of the capability, unless an earlier one covers them.
     *
     * @var array<int, non-empty-string>
     */
    private const BIT_NAMES = [
        self::READ_PROPS => 'read-props',
        self::WRITE_THIS_PROPS => 'write-this-props',
        self::WRITE_PROPS => 'write-props',
        self::READ_GLOBALS => 'read-globals',
        self::WRITE_GLOBALS => 'write-globals',
        self::WRITE_REFS => 'write-refs',
        self::IO => 'io',
        self::TIME => 'time',
        self::WRITE_CACHES => 'write-caches',
    ];

    /**
     * The smallest of the named purity levels (pure, mutation-free, external-mutation-free,
     * impure) that allows a capability set: the granularity at which annotations are suggested.
     *
     * @param CapabilitySet $capabilities
     * @return CapabilitySet
     * @psalm-pure
     */
    public static function toNamedLevel(int $capabilities): int
    {
        foreach ([self::NONE, self::MUTATION_FREE, self::EXTERNAL_MUTATION_FREE] as $level) {
            if (self::allowsAnyOf($level, $capabilities)) {
                return $level;
            }
        }

        return self::ALL;
    }

    /**
     * Whether a context with $available capabilities may perform an operation
     * that requires $required.
     *
     * @param CapabilitySet $available
     * @param CapabilitySet $required
     * @psalm-pure
     */
    public static function allowsAnyOf(int $available, int $required): bool
    {
        return ($required & ~$available) === 0;
    }

    /**
     * What the body of a function-like with $capabilities may do: declaring `write-caches` lets it write
     * global state, and the properties of `$this` and of other objects unless it declares `write-globals`,
     * which its callers see as `write-caches` only. Without the declaration, e.g. in the methods of a class
     * whose capabilities include it, it allows calling such function-likes only.
     *
     * @param CapabilitySet $capabilities
     * @return CapabilitySet
     * @psalm-pure
     */
    public static function forBody(int $capabilities, bool $declared): int
    {
        return $declared && self::writesOnlyCaches($capabilities)
            ? $capabilities | self::WRITE_GLOBALS | self::WRITE_THIS_PROPS | self::WRITE_PROPS
            : $capabilities;
    }

    /**
     * Whether a callee with $capabilities may write the properties of objects: one that writes no global state
     * but caches may keep them in objects
     *
     * @param CapabilitySet $capabilities
     * @psalm-pure
     */
    public static function mayWriteProperties(int $capabilities): bool
    {
        return ($capabilities & (self::WRITE_PROPS | self::WRITE_THIS_PROPS)) !== 0
            || self::writesOnlyCaches($capabilities);
    }

    /**
     * @param CapabilitySet $capabilities
     * @psalm-pure
     */
    private static function writesOnlyCaches(int $capabilities): bool
    {
        return ($capabilities & self::WRITE_CACHES) !== 0 && ($capabilities & self::WRITE_OTHER_GLOBALS) === 0;
    }

    /**
     * Whether two capability sets are exactly the same set, e.g. to tell whether a fixpoint was
     * reached; use {@see self::allowsAnyOf()} to test whether a set is enough for another.
     *
     * The parameters are plain ints: comparing sets by value is what this function is for.
     *
     * @psalm-pure
     */
    public static function equals(int $capabilities, int $other_capabilities): bool
    {
        return $capabilities === $other_capabilities;
    }

    /**
     * Parses the value of a `@psalm-capabilities` tag, e.g. `write-props, io` or `read-globals|io`, or
     * `!write-globals&!write-caches` for every capability but those.
     *
     * @return CapabilitySet
     * @throws CapabilitiesParseException
     * @psalm-pure
     */
    public static function fromList(string $list): int
    {
        if (str_contains($list, '!')) {
            return self::fromExcluded(trim($list));
        }

        $capabilities = self::NONE;

        foreach (preg_split('/[\s,|]+/', trim($list)) ?: [] as $name) {
            if ($name === '') {
                continue;
            }

            $capabilities |= self::fromName(strtolower($name));
        }

        return $capabilities;
    }

    /**
     * Every capability but the ones named, each with `!` and joined with `&`: the complement of each is the
     * largest set that doesn't allow it, and `&` intersects them. `write-globals` includes `write-caches`, so
     * `!write-globals` leaves `write-caches` and `!write-caches` excludes `write-globals` as well.
     *
     * @return CapabilitySet
     * @throws CapabilitiesParseException
     * @psalm-pure
     */
    private static function fromExcluded(string $list): int
    {
        $capabilities = self::ALL;

        foreach (explode('&', $list) as $term) {
            $term = trim($term);

            if (!str_starts_with($term, '!') || preg_match('/[\s,|]/', $term) === 1) {
                $terms = preg_split('/[\s,|&]+/', $list) ?: [];

                throw new CapabilitiesParseException(
                    'Invalid capability set ' . $list . ': '
                    . (array_all($terms, static fn(string $term): bool => str_starts_with($term, '!'))
                        ? 'join the capabilities a set excludes with &, as in ' . implode('&', $terms)
                        : 'a set lists either the capabilities it allows, separated by |, or the ones it excludes,'
                            . ' each with ! and joined with &, as in !write-globals&!write-caches'),
                );
            }

            $excluded = self::NAMES[strtolower(substr($term, 1))] ?? null;

            if ($excluded === null) {
                throw new CapabilitiesParseException(
                    'Invalid capability set ' . $term . ': ! only excludes a capability ('
                    . implode(', ', self::BIT_NAMES) . '), not a type alias or template',
                );
            }

            if ($excluded === self::NONE || $excluded === self::ALL) {
                throw new CapabilitiesParseException(
                    $term . ' excludes no capability: pure and impure are sets, write '
                    . ($excluded === self::NONE ? 'impure' : 'pure') . ' instead',
                );
            }

            $capabilities &= ~match ($excluded) {
                self::WRITE_GLOBALS => self::WRITE_OTHER_GLOBALS,
                self::WRITE_CACHES => self::WRITE_GLOBALS,
                default => $excluded,
            };
        }

        return $capabilities;
    }

    /**
     * @return CapabilitySet
     * @throws CapabilitiesParseException
     * @psalm-pure
     */
    private static function fromName(string $name): int
    {
        if (!isset(self::NAMES[$name])) {
            throw new CapabilitiesParseException(
                'Unknown capability ' . $name . ', expected one of ' . implode(', ', array_keys(self::NAMES)),
            );
        }

        return self::NAMES[$name];
    }

    /**
     * The canonical name of a capability set, e.g. `pure`, `impure` or `read-props|write-props|io`;
     * with $besides, of what the set has beyond those capabilities (`write-props|io` for
     * `read-props|write-props|io` beyond `read-props`).
     *
     * @param CapabilitySet $capabilities
     * @param CapabilitySet $besides
     * @psalm-pure
     */
    public static function toString(int $capabilities, int $besides = self::NONE): string
    {
        if ($besides === self::NONE) {
            if ($capabilities === self::NONE) {
                return 'pure';
            }

            if ($capabilities === self::ALL) {
                return 'impure';
            }
        }

        $names = [];

        $printed = self::NONE;

        foreach (self::BIT_NAMES as $bits => $name) {
            if (($capabilities & $bits) === $bits && ($besides & $bits) !== $bits && ($printed & $bits) !== $bits) {
                $names[] = $name;
                $printed |= $bits;
            }
        }

        return implode('|', $names);
    }

    /**
     * The name of a capability set for a message about a declaration or a context: {@see self::toString()}, or the
     * capabilities the set lacks when they are fewer than those it has (`!write-globals`, `!io&!time`)
     *
     * @internal
     * @param CapabilitySet $capabilities
     * @psalm-pure
     */
    public static function toShortString(int $capabilities): string
    {
        $allowed = self::toString($capabilities);
        $excluded = [];

        foreach (self::BIT_NAMES as $bits => $name) {
            if (($capabilities & $bits) !== $bits) {
                $excluded[] = '!' . $name;
            }
        }

        return $excluded !== [] && count($excluded) < substr_count($allowed, '|') + 1
            ? implode('&', $excluded)
            : $allowed;
    }

    /**
     * The docblock annotation describing a capability set, without the leading `@`:
     * `@psalm-mutation-free` and `@psalm-external-mutation-free` are only accepted.
     *
     * @param CapabilitySet $capabilities
     * @return non-empty-string
     * @psalm-pure
     */
    public static function toFunctionAnnotation(int $capabilities): string
    {
        return match ($capabilities) {
            self::NONE => 'psalm-pure',
            self::ALL => 'psalm-impure',
            default => 'psalm-capabilities ' . self::toString($capabilities),
        };
    }

    /**
     * {@see self::toFunctionAnnotation()} for a message quoting a declaration: with the set as
     * {@see self::toShortString()} prints it when the declaration gives the capabilities the set excludes
     *
     * @internal
     * @param CapabilitySet $capabilities
     * @return non-empty-string
     * @psalm-pure
     */
    public static function toDeclaredFunctionAnnotation(int $capabilities, bool $excluded): string
    {
        return self::quoteAnnotation(self::toFunctionAnnotation($capabilities), $capabilities, $excluded);
    }

    /**
     * The docblock annotation describing a capability set on a class, without the leading `@`.
     *
     * @param CapabilitySet $capabilities
     * @return non-empty-string
     * @psalm-pure
     */
    public static function toClassAnnotation(int $capabilities): string
    {
        // exactly read-props, which also makes the properties readonly
        if (self::equals($capabilities, self::MUTATION_FREE)) {
            return 'psalm-immutable';
        }

        return match ($capabilities) {
            self::NONE => 'psalm-pure',
            self::ALL => 'psalm-mutable',
            default => 'psalm-capabilities ' . self::toString($capabilities),
        };
    }

    /**
     * {@see self::toClassAnnotation()} for a message quoting a declaration: with the set as
     * {@see self::toShortString()} prints it when the declaration gives the capabilities the set excludes
     *
     * @internal
     * @param CapabilitySet $capabilities
     * @return non-empty-string
     * @psalm-pure
     */
    public static function toDeclaredClassAnnotation(int $capabilities, bool $excluded): string
    {
        return self::quoteAnnotation(self::toClassAnnotation($capabilities), $capabilities, $excluded);
    }

    /**
     * @param non-empty-string $annotation
     * @param CapabilitySet $capabilities
     * @return non-empty-string
     * @psalm-pure
     */
    private static function quoteAnnotation(string $annotation, int $capabilities, bool $excluded): string
    {
        return $excluded && str_starts_with($annotation, 'psalm-capabilities ')
            ? 'psalm-capabilities ' . self::toShortString($capabilities)
            : $annotation;
    }

    /**
     * The capabilities denoted by a purity type: the purity slot of a closure type, the argument
     * of a purity template, or a purity template bound. Unbound purity templates count as their
     * upper bound; anything that is not a purity type counts as impure.
     *
     * @return CapabilitySet
     * @psalm-pure
     */
    public static function fromType(Union $type): int
    {
        $capabilities = self::NONE;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCapabilities) {
                $capabilities |= $atomic->capabilities;
            } elseif ($atomic instanceof TTemplateParam) {
                $capabilities |= self::fromType($atomic->as);
            } elseif ($atomic instanceof TClosure || $atomic instanceof TCallable) {
                // a type template bound to a closure type carries the closure's purity
                $capabilities |= self::fromType($atomic->purity);
            } elseif ($atomic instanceof TConditional) {
                // a condition that isn't decided (no call, or arguments that may go either way): either branch
                $capabilities |= self::fromType($atomic->if_type) | self::fromType($atomic->else_type);
            } else {
                // including a type alias that has not been expanded yet
                return self::ALL;
            }
        }

        return $capabilities;
    }

    /**
     * Whether a type only denotes capabilities (directly, or through purity templates), i.e. can
     * be used where a purity is expected.
     *
     * @psalm-pure
     */
    public static function isPurityType(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCapabilities) {
                continue;
            }

            // an imported type alias (`@psalm-import-type`), resolved when the type is expanded
            if ($atomic instanceof TTypeAlias) {
                continue;
            }

            if ($atomic instanceof TTemplateParam && self::isPurityType($atomic->as)) {
                continue;
            }

            // `[$param is array ? pure : P]`, resolved per call like a conditional return type
            if ($atomic instanceof TConditional
                && self::isPurityType($atomic->if_type)
                && self::isPurityType($atomic->else_type)
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Whether a type is a purity argument: capability sets and purity templates only, no type alias.
     * Purity arguments are the trailing type parameters of a generic object, and are written apart
     * from the others (`Traversable[pure]<int, string>`).
     *
     * @psalm-pure
     */
    public static function isPurityArgument(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCapabilities) {
                continue;
            }

            if ($atomic instanceof TTemplateParam && self::isPurityArgument($atomic->as)) {
                continue;
            }

            if ($atomic instanceof TConditional
                && self::isPurityArgument($atomic->if_type)
                && self::isPurityArgument($atomic->else_type)
            ) {
                continue;
            }

            return false;
        }

        return true;
    }
}
