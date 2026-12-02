<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use function array_intersect_key;

/**
 * What holds each of the objects a function-like created, at one point of it
 *
 * @internal
 */
final class HeldObjects
{
    /** A holder of an object that different variables hold on different paths */
    private const UNKNOWN = '#unknown';

    /** @var array<int, array<string, bool>> whether a holder is (true) or holds (false) each object */
    public array $holders = [];

    /** @var array<int, array<string, bool>> the holders of an object that the one being created there replaces */
    public array $replaced = [];

    /** @var array<string, true> the variables whose object something else holds too */
    public array $escaped_vars = [];

    public bool $is_unreachable = false;

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    public function create(int $id, string $holder): void
    {
        $this->replaced[$id] = $this->holders[$id] ?? [];
        $this->hold($id, $holder, true);
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    public function hold(int $id, string $holder, bool $is_object): void
    {
        // an object that escaped is not destroyed
        if (isset($this->holders[$id]) || $is_object) {
            $this->holders[$id][$holder] = $is_object;
        }
    }

    /**
     * The variable now holds nothing but the given objects
     *
     * @param array<int, bool> $objects
     * @return list<int> the objects nothing holds any more, besides those a variable was
     * @psalm-capabilities read-props|write-this-props
     */
    public function assign(string $var_id, array $objects): array
    {
        $destroyed = [];

        foreach ($this->holders as $id => $holders) {
            if (isset($objects[$id])) {
                // the variable may hold the object the previous iteration created there
                if (isset($this->replaced[$id][$var_id])) {
                    $was_object = $this->replaced[$id][$var_id];
                    unset($this->replaced[$id][$var_id]);

                    if ($this->replaced[$id] === [] && !$was_object) {
                        $destroyed[] = $id;
                    }
                }

                $this->holders[$id][$var_id] = $objects[$id];
            } elseif (isset($holders[$var_id])) {
                unset($this->holders[$id][$var_id]);

                if ($this->holders[$id] === []) {
                    unset($this->holders[$id]);

                    // overwriting or unsetting a variable destroys what it is
                    if (!$holders[$var_id] || $var_id[0] === '#') {
                        $destroyed[] = $id;
                    }
                }
            }
        }

        unset($this->escaped_vars[$var_id]);

        return $destroyed;
    }

    /**
     * @param list<self> $others
     * @psalm-capabilities read-props|write-this-props
     */
    public function join(array $others): void
    {
        foreach ($others as $other) {
            if ($other->is_unreachable) {
                continue;
            }

            if ($this->is_unreachable) {
                $this->holders = $other->holders;
                $this->escaped_vars = $other->escaped_vars;
                $this->is_unreachable = false;

                continue;
            }

            foreach ($other->holders as $id => $holders) {
                if (!isset($this->holders[$id])) {
                    $this->holders[$id] = $holders;

                    continue;
                }

                $common_holders = [];

                foreach ($this->holders[$id] as $holder => $is_object) {
                    if (isset($holders[$holder])) {
                        $common_holders[$holder] = $is_object && $holders[$holder];
                    }
                }

                $this->holders[$id] = $common_holders ?: [self::UNKNOWN => false];
            }

            $this->escaped_vars = array_intersect_key($this->escaped_vars, $other->escaped_vars);
        }
    }
}
