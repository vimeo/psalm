<?php

declare(strict_types=1);

namespace Psalm\Internal\PluginManager;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Psalm\Config;
use RuntimeException;

use function assert;
use function file_get_contents;
use function file_put_contents;
use function iterator_to_array;
use function ltrim;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * @internal
 */
final class ConfigFile
{
    private string $path;

    private ?string $psalm_header = null;

    public function __construct(
        private readonly string $current_dir,
        ?string $explicit_path,
    ) {
        if ($explicit_path) {
            $this->path = $explicit_path;
        } else {
            $path = Config::locateConfigFile($current_dir);
            if (!$path) {
                throw new RuntimeException('Cannot find Psalm config');
            }
            $this->path = $path;
        }
    }

    public function getConfig(): Config
    {
        return Config::loadFromXMLFile($this->path, $this->current_dir);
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

    public function removePlugin(string $plugin_class): void
    {
        $config_xml = $this->readXml();
        /** @var DOMElement */
        $psalm_root = $config_xml->getElementsByTagName('psalm')[0];
        $plugins_elements = $psalm_root->getElementsByTagName('plugins');
        if (!$plugins_elements->length) {
            // no plugins, nothing to remove
            return;
        }

        /** @var DOMElement */
        $plugins_element = $plugins_elements->item(0);

        $plugin_elements = $plugins_element->getElementsByTagName('pluginClass');

        // a copy, as the list is live
        foreach (iterator_to_array($plugin_elements) as $plugin_element) {
            if (self::isSameClass($plugin_element->getAttribute('class'), $plugin_class)) {
                self::removeWithItsLine($plugin_element);
            }
        }

        if ($plugins_element->firstElementChild === null) {
            // avoid breaking old psalm binaries, whose schema did not allow empty plugins
            self::removeWithItsLine($plugins_element);
        }

        $this->saveXml($config_xml);
    }

    public function addPlugin(string $plugin_class): void
    {
        $config_xml = $this->readXml();
        /** @var DOMElement */
        $psalm_root = $config_xml->getElementsByTagName('psalm')->item(0);
        $plugins_elements = $psalm_root->getElementsByTagName('plugins');
        if (!$plugins_elements->length) {
            $plugins_element = $config_xml->createElement('plugins');
            self::appendIndented($psalm_root, $plugins_element);
        } else {
            /** @var DOMElement */
            $plugins_element = $plugins_elements->item(0);
        }

        $plugin_class_element = $config_xml->createElement('pluginClass');
        $plugin_class_element->setAttribute('xmlns', Config::CONFIG_NAMESPACE);
        $plugin_class_element->setAttribute('class', $plugin_class);
        self::appendIndented($plugins_element, $plugin_class_element);

        $this->saveXml($config_xml);
    }

    /**
     * Appends $child to $parent on a line of its own, indented like its last sibling element, or one unit deeper than
     * $parent, unless the config is written on one line
     */
    private static function appendIndented(DOMElement $parent, DOMElement $child): void
    {
        $document = $parent->ownerDocument;
        $root = $document?->documentElement;
        assert($document !== null && $root !== null);

        $root_children_indent = $root->firstElementChild ? self::indentOf($root->firstElementChild) : null;
        if ($root_children_indent === null) {
            $parent->appendChild($child);

            return;
        }

        // the root may be indented itself, as its end tag shows
        $root_indent = self::lastLineOf($root->lastChild) ?? '';
        if (!str_starts_with($root_children_indent, $root_indent)) {
            $root_indent = '';
        }

        $unit = substr($root_children_indent, strlen($root_indent));

        $parent_indent = $parent === $root ? $root_indent : (self::indentOf($parent) ?? $root_indent);
        $indent = ($parent->lastElementChild ? self::indentOf($parent->lastElementChild) : null)
            ?? $parent_indent . $unit;

        $last = $parent->lastChild;
        if ($last instanceof DOMText && trim($last->data) === '') {
            $parent->insertBefore($document->createTextNode("\n" . $indent), $last);
            $parent->insertBefore($child, $last);
        } else {
            $parent->append("\n" . $indent, $child, "\n" . $parent_indent);
        }
    }

    /**
     * The whitespace before $node on its line, or null if $node does not start a line (the parser turns every line
     * ending into "\n")
     *
     * @psalm-capabilities read-props
     */
    private static function indentOf(DOMNode $node): ?string
    {
        return self::lastLineOf($node->previousSibling);
    }

    /**
     * What $whitespace puts on its last line, or null if it is not whitespace that spans several lines
     *
     * @psalm-capabilities read-props
     */
    private static function lastLineOf(?DOMNode $whitespace): ?string
    {
        if (!$whitespace instanceof DOMText
            || trim($whitespace->data) !== ''
            || ($line_end = strrpos($whitespace->data, "\n")) === false
        ) {
            return null;
        }

        return substr($whitespace->data, $line_end + 1);
    }

    /**
     * Removes $element with the whitespace before it, so that no empty line is left where it was
     */
    private static function removeWithItsLine(DOMElement $element): void
    {
        $previous = $element->previousSibling;
        if ($previous instanceof DOMText && trim($previous->data) === '') {
            $previous->remove();
        }

        $element->remove();
    }

    private function readXml(): DOMDocument
    {
        $doc = new DOMDocument();

        $file_contents = file_get_contents($this->path);
        assert($file_contents !== false);

        if (($tag_start = strpos($file_contents, '<psalm')) !== false) {
            $tag_end = strpos($file_contents, '>', $tag_start + 1);

            if ($tag_end !== false) {
                $this->psalm_header = substr($file_contents, 0, $tag_end);
            }
        }

        assert($file_contents !== '');
        $doc->loadXML($file_contents);

        return $doc;
    }

    private function saveXml(DOMDocument $config_xml): void
    {
        $new_file_contents = $config_xml->saveXML($config_xml);

        if (($tag_start = strpos($new_file_contents, '<psalm')) !== false) {
            $tag_end = strpos($new_file_contents, '>', $tag_start + 1);

            if ($tag_end !== false
                && ($new_file_contents[$tag_end - 1] !== '/')
                && $this->psalm_header !== null
            ) {
                $new_file_contents = $this->psalm_header . substr($new_file_contents, $tag_end);
            }
        }

        $result = file_put_contents($this->path, $new_file_contents);
        if ($result === false) {
            throw new RuntimeException(sprintf('Unable to save xml to %s', $this->path));
        }
    }
}
