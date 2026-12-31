<?php

declare(strict_types=1);

namespace Psalm\Internal;

use DOMDocument;
use DOMElement;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Init\ConfigChange;

use function array_filter;
use function array_key_first;
use function array_key_last;
use function array_pop;
use function array_reverse;
use function assert;
use function count;
use function file_get_contents;
use function file_put_contents;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function substr_replace;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;
use const LIBXML_NONET;
use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * Edits the config file as text, so that an edit keeps the formatting and the comments of the rest
 *
 * @internal
 * @psalm-type Element = array{
 *     name: string,
 *     parent: ?int,
 *     start: int,
 *     attributes: int,
 *     tag_end: int,
 *     content_end: ?int,
 *     end: int,
 * } offsets: `tag_end` of the `>` or `/>` of the start tag, `content_end` of the end tag, if it has one
 */
final class ConfigEditor
{
    /**
     * The tags, but not what looks like one in a comment, a processing instruction, CDATA or the document type
     */
    private const TAG_PATTERN = '~(?:<!--.*?-->|<\?.*?\?>|<!\[CDATA\[.*?]]>|<!DOCTYPE[^[>]*+(?:\[.*?]\s*+)?>)'
        . '(*SKIP)(*FAIL)|<(/?)([^\s/>]++)(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~s';

    private const ATTRIBUTE_PATTERN = '~(\s++)([^\s=]++)\s*+=\s*+("[^"]*+"|\'[^\']*+\')~';

    private function __construct(
        private readonly string $path,
        private string $contents,
    ) {
    }

    /**
     * @throws ConfigException
     */
    public static function open(string $path): self
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new ConfigException('Cannot read ' . $path);
        }

        return self::edit($path, $contents);
    }

    /**
     * @param string $path the file the contents are for, which may not exist yet
     * @throws ConfigException
     */
    public static function edit(string $path, string $contents): self
    {
        if (self::parse($contents) === null) {
            throw new ConfigException('Cannot edit ' . $path . ', which is not valid XML');
        }

        return new self($path, $contents);
    }

    /**
     * @return non-empty-string
     * @psalm-mutation-free
     */
    public function getContents(): string
    {
        assert($this->contents !== '', 'It has a root element');

        return $this->contents;
    }

    /**
     * Adds the elements the change names that are not there yet, and sets or removes what it says
     *
     * @param int $index the index in getElements() of the element that the first $depth steps lead to
     * @throws ConfigException if the file cannot hold a value
     */
    public function apply(ConfigChange $change, int $index = 0, int $depth = 0): void
    {
        for (; $depth < count($change->path); ++$depth) {
            [$name, $key, $text] = $change->path[$depth];
            $is_target = $depth === count($change->path) - 1;
            $parent = $index;
            $found = $change->is_added && $is_target ? null : $this->findChild($parent, $name, $key, $text);
            if ($found !== null) {
                $index = $found;
                continue;
            }

            if ($change->removed) {
                return;
            }

            $xml = '<' . $name;
            foreach ($key as $attribute => $value) {
                $xml .= ' ' . $attribute . '="' . self::escape($value) . '"';
            }
            $xml .= $text === '' ? ' />' : '>' . self::escape($text) . '</' . $name . '>';
            $this->insertChild(
                $parent,
                $name,
                $is_target && $change->comment !== '' ? ['<!-- ' . $change->comment . ' -->', $xml] : [$xml],
            );
            // it is the last one of its name
            $index = array_key_last(array_filter(
                $this->getChildren($parent),
                static fn(array $child): bool => $child['name'] === $name,
            )) ?? throw new ConfigException('Cannot write ' . $xml . ' to ' . $this->path);
        }

        if ($change->removed) {
            $this->removeWithItsLine($this->getElements()[$index]);

            return;
        }

        foreach ($change->attributes as $attribute => $value) {
            $this->setAttribute($attribute, $value, $index);
        }

        foreach ($change->children as $child) {
            $this->apply($child, $index, $depth);
        }
    }

    /**
     * Sets an attribute of the root element, or of the one with this index in getElements(). Null removes it.
     *
     * @throws ConfigException if the file cannot hold the value, for example because of its encoding
     */
    public function setAttribute(string $name, ?string $value, int $index = 0): void
    {
        $element = $this->getElements()[$index];
        $space = ' ';
        $start = $end = $element['attributes'];
        $text = null;

        foreach ($this->getAttributes($element) as $attribute) {
            if ($attribute['name'] === $name) {
                if ($value === null) {
                    $this->replace($attribute['start'], $attribute['end'], '');

                    return;
                }

                $quote = $this->contents[$attribute['value']];
                $text = $quote . self::escape($value) . $quote;
                $start = $attribute['value'];
                $end = $attribute['end'];
                break;
            }

            // a new attribute is written like the last one: on the same line, or on its own
            $space = $attribute['space'];
            $start = $end = $attribute['end'];
        }

        if ($value === null) {
            return;
        }

        $contents = substr_replace(
            $this->contents,
            $text ?? $space . $name . '="' . self::escape($value) . '"',
            $start,
            $end - $start,
        );

        $root = self::parse($contents);
        // DOM lists the elements in the order of their start tags too
        $written = $index === 0 ? $root : $root?->getElementsByTagName('*')->item($index - 1);
        if (!$written instanceof DOMElement || $written->getAttribute($name) !== $value) {
            throw new ConfigException('Cannot write ' . $name . ' to ' . $this->path);
        }

        $this->contents = $contents;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addPlugin(string $class): void
    {
        if ($this->getPlugins() === null) {
            $this->appendChild(0, '<plugins></plugins>');
        }

        $this->appendChild(
            (int) $this->getPlugins(),
            '<pluginClass class="' . self::escape($class) . '"' . (str_contains($this->contents, ' />') ? ' />' : '/>'),
        );
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function removePlugin(string $class): void
    {
        $plugins = $this->getPlugins();

        if ($plugins === null) {
            return;
        }

        // from the last one, as a removal moves what follows
        foreach (array_reverse($this->getChildren($plugins)) as $plugin) {
            if ($plugin['name'] !== 'pluginClass') {
                continue;
            }

            foreach ($this->getAttributes($plugin) as $attribute) {
                if ($attribute['name'] === 'class' && self::isSameClass($this->getValue($attribute), $class)) {
                    $this->removeWithItsLine($plugin);
                }
            }
        }

        if ($this->getChildren($plugins) === []) {
            // avoid breaking old psalm binaries, whose schema did not allow empty plugins
            $this->removeWithItsLine($this->getElements()[$plugins]);
        }
    }

    /**
     * Whether two class names are the same whatever their case and leading backslash, as Config compares them
     *
     * @psalm-pure
     */
    public static function isSameClass(string $a, string $b): bool
    {
        return strtolower(ltrim($a, '\\')) === strtolower(ltrim($b, '\\'));
    }

    /**
     * @throws ConfigException
     */
    public function save(): void
    {
        if (self::parse($this->contents) === null || @file_put_contents($this->path, $this->contents) === false) {
            throw new ConfigException('Cannot write to ' . $this->path);
        }
    }

    /**
     * Adds an element after the last one of its name, or else before the ignored files, which follow the paths they are
     * taken from, or else at the end
     *
     * @param non-empty-list<string> $lines the element, and the comment above it
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function insertChild(int $parent, string $name, array $lines): void
    {
        $next = null;
        foreach ($this->getChildren($parent) as $child) {
            if ($child['name'] === $name) {
                $next = $child;
            } elseif ($next === null && $child['name'] === 'ignoreFiles') {
                $next = $child;
            }
        }

        if ($next === null) {
            $this->appendChild($parent, ...$lines);

            return;
        }

        // the line break and the indentation before the other element
        preg_match('/(?:\r?\n[ \t]*)?\z/', substr($this->contents, 0, $next['start']), $matches);
        $space = $matches[0] ?? '';
        if ($next['name'] === $name) {
            $this->replace($next['end'], $next['end'], $space . implode($space, $lines));
        } else {
            $this->replace($next['start'], $next['start'], implode($space, $lines) . $space);
        }
    }

    /**
     * Appends each of the lines to an element on a line of its own, indented like the last child, or one unit deeper
     * than the element, unless the config is written on one line
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function appendChild(int $parent, string ...$lines): void
    {
        $element = $this->getElements()[$parent];

        if ($element['content_end'] === null) {
            $start = strlen(rtrim(substr($this->contents, 0, $element['tag_end'])));
            $this->replace($start, $element['end'], '></' . $element['name'] . '>');
            $element = $this->getElements()[$parent];
        }

        $content_end = (int) $element['content_end'];
        $root_children = $this->getChildren(0);
        $root_child_start = $root_children === [] ? 0 : $root_children[array_key_first($root_children)]['start'];
        $root_child_indent = $this->getIndent($root_child_start);

        if ($root_child_indent === null) {
            $this->replace($content_end, $content_end, implode('', $lines));

            return;
        }

        // the root may be indented itself, as its end tag shows
        $root_indent = $this->getIndent((int) $this->getElements()[0]['content_end']) ?? '';
        if (!str_starts_with($root_child_indent, $root_indent)) {
            $root_indent = '';
        }

        $element_indent = $parent === 0 ? $root_indent : ($this->getIndent($element['start']) ?? $root_indent);

        $children = $this->getChildren($parent);
        $last_child = $children === [] ? null : $children[array_key_last($children)];
        $indent = ($last_child === null ? null : $this->getIndent($last_child['start']))
            ?? $element_indent . substr($root_child_indent, strlen($root_indent));

        $line_end_before = substr($this->contents, 0, $root_child_start - strlen($root_child_indent));
        $line_end = str_ends_with($line_end_before, "\r\n") ? "\r\n" : "\n";
        $this->replace(
            strlen(rtrim(substr($this->contents, 0, $content_end))),
            $content_end,
            $line_end . $indent . implode($line_end . $indent, $lines)
                . $line_end . ($this->getIndent($content_end) ?? $element_indent),
        );
    }

    /**
     * Removes an element with the whitespace before it, so that no empty line is left where it was
     *
     * @param Element $element
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function removeWithItsLine(array $element): void
    {
        $this->replace(strlen(rtrim(substr($this->contents, 0, $element['start']))), $element['end'], '');
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function replace(int $start, int $end, string $text): void
    {
        $this->contents = substr_replace($this->contents, $text, $start, $end - $start);
    }

    /**
     * The whitespace before $offset on its line, or null if something else is before it
     *
     * @psalm-capabilities read-props
     */
    private function getIndent(int $offset): ?string
    {
        $before = substr($this->contents, 0, $offset);
        $line_start = rtrim($before, " \t");

        return str_ends_with($line_start, "\n") ? substr($before, strlen($line_start)) : null;
    }

    /**
     * The index of the element that lists the plugins: Config reads only the first one
     *
     * @psalm-capabilities read-props
     */
    private function getPlugins(): ?int
    {
        foreach ($this->getChildren(0) as $index => $child) {
            if ($child['name'] === 'plugins') {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $key the attributes it must have
     * @param string $text the text it must have, unless it is empty
     * @return ?int its index in getElements()
     * @psalm-capabilities read-props
     */
    private function findChild(int $parent, string $name, array $key, string $text): ?int
    {
        foreach ($this->getChildren($parent) as $index => $child) {
            if ($child['name'] !== $name || ($text !== '' && $this->getText($child) !== $text)) {
                continue;
            }

            $missing = $key;
            foreach ($this->getAttributes($child) as $attribute) {
                if (($key[$attribute['name']] ?? null) === $this->getValue($attribute)) {
                    unset($missing[$attribute['name']]);
                }
            }

            if ($missing === []) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return array<int, Element> by their index in getElements()
     * @psalm-capabilities read-props
     */
    private function getChildren(int $parent): array
    {
        return array_filter($this->getElements(), static fn(array $element): bool => $element['parent'] === $parent);
    }

    /**
     * @return non-empty-list<Element> in the order of their start tags, so the first one is the root
     * @throws ConfigException if the encoding of the file hides the tags, as UTF-16 does
     * @psalm-capabilities read-props
     */
    private function getElements(): array
    {
        $elements = [];
        $open = [];

        preg_match_all(self::TAG_PATTERN, $this->contents, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($tags as [[$tag, $start], [$slash], [$name, $name_start]]) {
            $end = $start + strlen($tag);

            if ($slash !== '') {
                $index = array_pop($open);
                if ($index !== null) {
                    $elements[$index]['content_end'] = $start;
                    $elements[$index]['end'] = $end;
                }
                continue;
            }

            $is_empty = str_ends_with($tag, '/>');
            $elements[] = [
                'name' => $name,
                'parent' => $open === [] ? null : $open[array_key_last($open)],
                'start' => $start,
                'attributes' => $name_start + strlen($name),
                'tag_end' => $end - ($is_empty ? 2 : 1),
                'content_end' => null,
                'end' => $end,
            ];

            if (!$is_empty) {
                $open[] = count($elements) - 1;
            }
        }

        if ($elements === [] || $open !== []) {
            throw new ConfigException('Cannot edit ' . $this->path . ' in its encoding');
        }

        return $elements;
    }

    /**
     * @param Element $element
     * @return list<array{name: string, space: string, start: int, value: int, end: int}> offsets: `start` of the space
     *     before it, `value` of its quote
     * @psalm-capabilities read-props
     */
    private function getAttributes(array $element): array
    {
        $attributes = [];
        $offset = $element['attributes'];

        preg_match_all(
            self::ATTRIBUTE_PATTERN,
            substr($this->contents, $offset, $element['tag_end'] - $offset),
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );

        foreach ($matches as [, [$space, $space_start], [$name], [$value, $start]]) {
            $attributes[] = [
                'name' => $name,
                'space' => $space,
                'start' => $offset + $space_start,
                'value' => $offset + $start,
                'end' => $offset + $start + strlen($value),
            ];
        }

        return $attributes;
    }

    /**
     * @param array{value: int, end: int, ...} $attribute
     * @psalm-capabilities read-props
     */
    private function getValue(array $attribute): string
    {
        return html_entity_decode(
            substr($this->contents, $attribute['value'] + 1, $attribute['end'] - $attribute['value'] - 2),
            ENT_QUOTES | ENT_XML1,
        );
    }

    /**
     * @param Element $element
     * @psalm-capabilities read-props
     */
    private function getText(array $element): string
    {
        return $element['content_end'] === null ? '' : html_entity_decode(
            substr($this->contents, $element['tag_end'] + 1, $element['content_end'] - $element['tag_end'] - 1),
            ENT_QUOTES | ENT_XML1,
        );
    }

    /**
     * @psalm-pure
     */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE);
    }

    /**
     * The root element, or null if $contents is not valid XML
     */
    private static function parse(string $contents): ?DOMElement
    {
        $use_internal_errors = libxml_use_internal_errors(true);

        $document = new DOMDocument();
        $root = $contents !== '' && $document->loadXML($contents, LIBXML_NONET) ? $document->documentElement : null;

        libxml_clear_errors();
        libxml_use_internal_errors($use_internal_errors);

        return $root;
    }
}
