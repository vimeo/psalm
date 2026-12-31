<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use function array_intersect_key;
use function array_key_last;
use function array_map;
use function array_slice;
use function count;
use function implode;
use function preg_match;
use function preg_quote;
use function strtr;

/**
 * One change of a plugin to the config `psalm --init` creates: applied as a whole or not at all
 *
 * @internal
 * @psalm-immutable
 * @psalm-type Step = array{string, array<string, string>, string} the name of an element, the attribute that says which
 *     element of this name it is, and its text
 * @psalm-type ChangeData = array{
 *     path: list<Step>,
 *     attributes: array<string, ?string>,
 *     comment: string,
 *     removed: bool,
 *     is_added: bool,
 *     children: list<array<string, mixed>>,
 * }
 */
final readonly class ConfigChange
{
    /**
     * @param list<Step> $path from below `<psalm>` to the element
     * @param array<string, ?string> $attributes to set, or to remove if null
     * @param bool $is_added whether it is a new element, even if there is one like it
     * @param list<self> $children what is in the new element, with the whole path
     */
    public function __construct(
        public array $path,
        public array $attributes = [],
        public string $comment = '',
        public bool $removed = false,
        public bool $is_added = false,
        public array $children = [],
    ) {
    }

    /**
     * @param ChangeData $data decoded from JSON
     * @psalm-pure
     */
    public static function fromData(array $data): self
    {
        /** @var list<ChangeData> $children */
        $children = $data['children'];

        return new self(
            $data['path'],
            $data['attributes'],
            $data['comment'],
            $data['removed'],
            $data['is_added'],
            array_map(self::fromData(...), $children),
        );
    }

    /**
     * Whether the change of another plugin stands against this one: it gives an attribute another value, or one of
     * them adds what the other removes. An element is not removed if another plugin changes something in it, and a path
     * is not listed if another plugin ignores it.
     */
    public function isContradictedBy(self $other): bool
    {
        if ($this->removed) {
            return !$other->removed && array_slice($other->path, 0, count($this->path)) === $this->path;
        }

        if ($this->path !== $other->path) {
            return !$other->removed && $other->ignores($this);
        }

        if ($other->removed) {
            return true;
        }

        if ($this->is_added || $other->is_added) {
            return false;
        }

        foreach (array_intersect_key($this->attributes, $other->attributes) as $name => $value) {
            if ($other->attributes[$name] !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether it ignores what the other change lists: Psalm doesn't analyse a path that is both
     */
    private function ignores(self $other): bool
    {
        if (!isset($this->path[2][1]['name'], $other->path[1][1]['name'])
            || $this->path[0][0] !== 'projectFiles'
            || $other->path[0][0] !== 'projectFiles'
        ) {
            return false;
        }

        $pattern = preg_quote($this->path[2][1]['name'], '~');
        $pattern = strtr($pattern, ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*']);

        return preg_match('~^' . $pattern . '(?:/|$)~i', $other->path[1][1]['name']) === 1;
    }

    /** The element the change is in, for the user */
    public function getPlace(): string
    {
        $names = [];
        foreach (array_slice($this->path, 0, -1) as [$name, $key]) {
            $names[] = $name . ($key === [] ? '' : '[' . implode('', $key) . ']');
        }

        return $names === [] ? 'psalm' : implode('/', $names);
    }

    public function describe(): string
    {
        $words = $this->removed ? ['removes'] : [];
        if ($this->path !== []) {
            [$name, $key, $text] = $this->path[array_key_last($this->path)];
            $words[] = $key === [] ? $name : implode('', $key);
            if ($text !== '') {
                $words[] = $text;
            }
        }

        foreach ($this->attributes as $name => $value) {
            $words[] = $value === null ? 'no ' . $name : $name . '="' . $value . '"';
        }

        return implode(' ', $words);
    }
}
