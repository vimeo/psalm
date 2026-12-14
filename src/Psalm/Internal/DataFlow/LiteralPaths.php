<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use function array_combine;
use function array_keys;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function pack;
use function str_split;
use function strlen;
use function substr;
use function unpack;

/**
 * The paths from the values written in the code (see HardcodedSecrets) of a TaintFlowGraph, until it is resolved.
 *
 * Nearly every string of a code base has one, and hardly any reaches a key: with the id of its source, its row and an
 * array of the paths from it, each would take about 600 bytes of the graph during the whole analysis. Here, a path is a
 * record of RECORD_LENGTH bytes, kept by the node it goes to: the row of its source (see NodeTable), whose id is made
 * of its label and its place, then the index of what the path does in $steps, and the length of the path.
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class LiteralPaths
{
    private const RECORD_LENGTH = NodeTable::TAINT_ROW_LENGTH + 8;

    /** The most records of a node joined into one string, which is searched for the record of a source */
    private const MAX_JOINED = 16;

    /**
     * The records of the paths to each node, joined, for those with up to MAX_JOINED of them
     *
     * @var array<string, string>
     */
    private array $joined = [];

    /**
     * The records of the paths to each of the other nodes, by the row of their source. Once graphs are merged, a source
     * can have more than one path to a node: the records are then by themselves.
     *
     * @var array<string, array<string, string>>
     */
    private array $by_source = [];

    /**
     * The type of a path, the taints it adds and removes, and those it gives back
     *
     * @var list<array{string, int, int, int}>
     */
    private array $steps = [];

    /** @var array<string, int> */
    private array $step_ids = [];

    /**
     * Adds the path from the source of row $row to the node $to_id, in place of the one it has
     */
    public function add(
        string $to_id,
        string $row,
        string $type,
        int $length,
        int $added_taints,
        int $removed_taints,
        int $restored_taints,
    ): void {
        $record = $row . pack(
            'VV',
            $this->getStepId([$type, $added_taints, $removed_taints, $restored_taints]),
            $length,
        );

        if (isset($this->by_source[$to_id])) {
            $this->by_source[$to_id][$row] = $record;

            return;
        }

        $records = $this->joined[$to_id] ?? '';
        $offset = self::find($records, $row);

        if ($offset !== null) {
            $this->joined[$to_id] = substr($records, 0, $offset) . $record
                . substr($records, $offset + self::RECORD_LENGTH);
        } elseif (strlen($records) < self::MAX_JOINED * self::RECORD_LENGTH) {
            $this->joined[$to_id] = $records . $record;
        } else {
            $by_source = [];

            foreach (str_split($records, self::RECORD_LENGTH) as $other_record) {
                $by_source[substr($other_record, 0, NodeTable::TAINT_ROW_LENGTH)] = $other_record;
            }

            $by_source[$row] = $record;
            $this->by_source[$to_id] = $by_source;
            unset($this->joined[$to_id]);
        }
    }

    /**
     * Removes the path from the source of row $row to the node $to_id, if it has one
     */
    public function remove(string $to_id, string $row): void
    {
        unset($this->by_source[$to_id][$row]);

        $records = $this->joined[$to_id] ?? '';
        $offset = self::find($records, $row);

        if ($offset !== null) {
            $this->joined[$to_id] = substr($records, 0, $offset) . substr($records, $offset + self::RECORD_LENGTH);
        }
    }

    /**
     * Adds the paths of another graph, whose sources may have other paths to the same nodes: then both are kept
     *
     * @param list<int> $strings see NodeTable::importTables()
     * @param list<int> $files
     */
    public function merge(self $other, array $strings, array $files): void
    {
        $step_ids = [];

        foreach ($other->steps as $step) {
            $step_ids[] = pack('V', $this->getStepId($step));
        }

        foreach ($other->getTargets() as $to_id) {
            $records = [];

            foreach ($this->getRecords($to_id) as $record) {
                $records[$record] = $record;
            }

            foreach ($other->getRecords($to_id) as $record) {
                $row = substr($record, 0, NodeTable::TAINT_ROW_LENGTH);
                $record = NodeTable::importTaintRow($row, $strings, $files)
                    . $step_ids[self::uint32($record, NodeTable::TAINT_ROW_LENGTH)]
                    . substr($record, NodeTable::TAINT_ROW_LENGTH + 4);
                $records[$record] = $record;
            }

            if (count($records) <= self::MAX_JOINED) {
                $this->joined[$to_id] = implode('', $records);
            } else {
                $this->by_source[$to_id] = $records;
                unset($this->joined[$to_id]);
            }
        }
    }

    /**
     * The nodes the paths go to
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getTargets(): array
    {
        return array_keys($this->joined + $this->by_source);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasTarget(string $to_id): bool
    {
        return isset($this->joined[$to_id]) || isset($this->by_source[$to_id]);
    }

    /**
     * The records, in the order of getTargets(), and the steps they refer to (see import())
     *
     * @return array{list<string>, list<array<string, string>>, list<array{string, int, int, int}>}
     * @psalm-mutation-free
     */
    public function export(): array
    {
        return [array_values($this->joined), array_values($this->by_source), $this->steps];
    }

    /**
     * @param list<string> $targets
     * @param list<string> $joined
     * @param list<array<string, string>> $by_source
     * @param list<array{string, int, int, int}> $steps
     * @psalm-pure
     */
    public static function import(array $targets, array $joined, array $by_source, array $steps): self
    {
        $paths = new self();
        $count = count($joined);
        $paths->joined = array_combine(array_slice($targets, 0, $count), $joined);
        $paths->by_source = array_combine(array_slice($targets, $count), $by_source);

        foreach ($steps as $step) {
            $paths->getStepId($step);
        }

        return $paths;
    }

    /**
     * Removes the paths to the node $to_id
     *
     * @return list<array{string, string, int, int, int, int}> for each, the row of its source, its type, its length,
     *                                                         and the taints it adds, removes and gives back
     */
    public function take(string $to_id): array
    {
        $paths = [];

        foreach ($this->getRecords($to_id) as $record) {
            [$type, $added_taints, $removed_taints, $restored_taints]
                = $this->steps[self::uint32($record, NodeTable::TAINT_ROW_LENGTH)];

            $paths[] = [
                substr($record, 0, NodeTable::TAINT_ROW_LENGTH),
                $type,
                self::uint32($record, NodeTable::TAINT_ROW_LENGTH + 4),
                $added_taints,
                $removed_taints,
                $restored_taints,
            ];
        }

        unset($this->joined[$to_id], $this->by_source[$to_id]);

        return $paths;
    }

    /**
     * @param array{string, int, int, int} $step
     */
    private function getStepId(array $step): int
    {
        $key = implode("\0", $step);
        $id = $this->step_ids[$key] ?? null;

        if ($id === null) {
            $id = count($this->steps);
            $this->steps[] = $step;
            $this->step_ids[$key] = $id;
        }

        return $id;
    }

    /**
     * The offset in $records of the record of the source of row $row
     *
     * @psalm-pure
     */
    private static function find(string $records, string $row): ?int
    {
        $length = strlen($records);

        for ($offset = 0; $offset < $length; $offset += self::RECORD_LENGTH) {
            if (substr($records, $offset, NodeTable::TAINT_ROW_LENGTH) === $row) {
                return $offset;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     * @psalm-mutation-free
     */
    private function getRecords(string $to_id): array
    {
        $records = $this->joined[$to_id] ?? '';

        return $records === ''
            ? array_values($this->by_source[$to_id] ?? [])
            : str_split($records, self::RECORD_LENGTH);
    }

    /**
     * @psalm-pure
     */
    private static function uint32(string $record, int $offset): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('V', $record, $offset);

        return $unpacked[1];
    }
}
