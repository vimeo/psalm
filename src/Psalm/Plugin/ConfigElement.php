<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use InvalidArgumentException;
use Psalm\Internal\Init\ConfigChange;

use function array_diff_key;
use function in_array;
use function is_bool;
use function preg_match;
use function preg_replace;
use function serialize;
use function str_contains;

/**
 * An element of the config file, and what a plugin changes in it (see InitConfig)
 *
 * @api
 */
final class ConfigElement
{
    /** The attributes that say which element is meant, where the config can have several of one name */
    private const KEYS = ['name', 'class', 'filename'];

    /** @var array<self> those of child() by what identifies them, and those of add() */
    private array $children = [];

    /** @var array<string, ?string> without the one that identifies the element */
    private array $attributes = [];

    private string $comment = '';

    private bool $removed = false;

    /**
     * @internal
     * @param array<string, string> $key the attribute that says which element of this name it is
     * @param bool $is_option whether it is below a `<pluginClass>`, whose plugin decides what it means
     * @param bool $is_added whether it is a new element, even if there is one like it
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $name,
        private readonly array $key = [],
        private readonly string $text = '',
        private readonly bool $is_option = false,
        private readonly bool $is_added = false,
    ) {
    }

    /**
     * The child element of this name, added if the config has none. The `name`, `class` or `filename` attribute, the
     * `type` of an `<errorLevel>` and the text tell several elements of one name apart.
     *
     * @param array<string, string|bool|int> $attributes also set on an element the config has
     * @throws InvalidArgumentException if a name, a value or the text can't be in the file
     */
    public function child(string $name, array $attributes = [], string $text = ''): self
    {
        self::checkName($name);
        self::checkText($text);

        $is_option = $this->is_option || $this->name === 'pluginClass';
        $key = [];
        foreach (self::getKeys($name) as $attribute) {
            if (isset($attributes[$attribute])) {
                $value = self::toText($attributes[$attribute]);
                // two plugins that spell a path or a class differently mean the same one
                $key[$attribute] = $is_option
                    ? $value
                    : (string) preg_replace('~^(?:(?:\./+)+(?=.)|\\\\)|(?<=[^/])/+$~', '', $value);
                break;
            }
        }

        $id = serialize([$name, $key, $text]);
        $child = $this->children[$id] ??= new self($name, $key, $text, $is_option);
        foreach (array_diff_key($attributes, $key) as $attribute => $value) {
            $child->set($attribute, $value);
        }

        return $child;
    }

    /**
     * Adds an element to the options of a plugin, also if there is one like it:
     * `<replace from="a" to="b"/><replace from="a" to="c"/>`
     *
     * @param array<string, string|bool|int> $attributes
     * @throws InvalidArgumentException outside of a `<pluginClass>`, or if a name, a value or the text can't be in the
     *     file
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function add(string $name, array $attributes = [], string $text = ''): self
    {
        if (!$this->is_option && $this->name !== 'pluginClass') {
            throw new InvalidArgumentException(
                'Only the options in <pluginClass> can repeat an element: use child() for <' . $name . '>',
            );
        }

        self::checkName($name);
        self::checkText($text);

        $child = new self($name, [], $text, true, true);
        foreach ($attributes as $attribute => $value) {
            $child->set($attribute, $value);
        }

        return $this->children[] = $child;
    }

    /**
     * @param string|bool|int|null $value null removes the attribute
     * @return $this
     * @throws InvalidArgumentException if the attribute says which element it is, or can't be in the file
     * @psalm-external-mutation-free
     */
    public function set(string $attribute, string|bool|int|null $value): self
    {
        self::checkName($attribute);
        if (isset($this->key[$attribute])
            || (!$this->is_option && $this->name !== 'psalm' && in_array($attribute, self::getKeys($this->name), true))
        ) {
            throw new InvalidArgumentException(
                'The attribute "' . $attribute . '" says which <' . $this->name . '> is meant: give it to child()',
            );
        }
        $this->attributes[$attribute] = $value === null ? null : self::toText($value);

        return $this;
    }

    /**
     * Puts a comment above the element, if Psalm adds the element
     *
     * @return $this
     * @throws InvalidArgumentException if the text can't be in a comment
     * @psalm-external-mutation-free
     */
    public function comment(string $text): self
    {
        self::checkText($text);
        if (str_contains($text . '-', '--')) {
            throw new InvalidArgumentException('An XML comment cannot contain "--" or end with "-": ' . $text);
        }
        $this->comment = $text;

        return $this;
    }

    /**
     * Removes the element, one that child() returned, with all it contains
     *
     * @psalm-external-mutation-free
     */
    public function remove(): void
    {
        $this->removed = true;
    }

    /**
     * In the order the plugin named the elements: a change for each attribute of `<psalm>`, and one for each other
     * element with its attributes. An element that only contains others is no change.
     *
     * @internal
     * @param list<array{string, array<string, string>, string}> $path of this element: see ConfigChange
     * @return list<ConfigChange>
     * @psalm-mutation-free
     */
    public function getChanges(array $path = []): array
    {
        $changes = [];
        if ($path === []) {
            foreach ($this->attributes as $attribute => $value) {
                $changes[] = new ConfigChange([], [$attribute => $value]);
            }
        }

        foreach ($this->children as $child) {
            $child_path = [...$path, [$child->name, $child->key, $child->text]];
            if ($child->removed) {
                if (!$child->is_added) {
                    $changes[] = new ConfigChange($child_path, removed: true);
                }
                continue;
            }

            $in_child = $child->getChanges($child_path);
            if ($child->is_added) {
                $changes[] = new ConfigChange(
                    $child_path,
                    $child->attributes,
                    $child->comment,
                    is_added: true,
                    children: $in_child,
                );
                continue;
            }

            // without attributes and children, only an option of a plugin means something
            if ($child->attributes !== []
                || $child->comment !== ''
                || ($in_child === [] && ($child->key !== [] || $child->is_option))
            ) {
                $changes[] = new ConfigChange($child_path, $child->attributes, $child->comment);
            }
            $changes = [...$changes, ...$in_child];
        }

        return $changes;
    }

    /**
     * @return non-empty-list<string>
     * @psalm-pure
     */
    private static function getKeys(string $name): array
    {
        return $name === 'errorLevel' ? ['type'] : self::KEYS;
    }

    /**
     * @psalm-pure
     */
    private static function toText(string|bool|int $value): string
    {
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        self::checkText($text);

        return $text;
    }

    /**
     * @psalm-pure
     */
    private static function checkName(string $name): void
    {
        // XML keeps the names that start with "xml" to itself: xmlns would turn an element into an XInclude
        if (!preg_match('/^(?!xml)[a-z_][\w.-]*\z/i', $name)) {
            throw new InvalidArgumentException('"' . $name . '" is not the name of an element or attribute');
        }
    }

    /**
     * @psalm-pure
     */
    private static function checkText(string $text): void
    {
        if (!preg_match('/^[^\x00-\x1f\x7f-\x{9f}\x{2028}\x{2029}\x{fffe}\x{ffff}]*\z/u', $text)) {
            throw new InvalidArgumentException('A value must be one line of UTF-8 without control characters');
        }
    }
}
