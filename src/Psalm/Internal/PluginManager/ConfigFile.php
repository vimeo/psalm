<?php

declare(strict_types=1);

namespace Psalm\Internal\PluginManager;

use DOMDocument;
use DOMElement;
use DOMText;
use Psalm\Config;
use RuntimeException;

use function assert;
use function file_get_contents;
use function file_put_contents;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function trim;

/**
 * @internal
 */
final class ConfigFile
{
    private string $path;

    private ?string $psalm_header = null;

    private ?int $psalm_tag_end_pos = null;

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

        foreach ($plugin_elements as $plugin_element) {
            if ($plugin_element->getAttribute('class') === $plugin_class) {
                self::removeWithItsLine($plugin_element);
                break;
            }
        }

        if (!$plugin_elements->length) {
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
     * Appends $child to $parent on a line of its own, indented as the elements of the config are, unless the config is
     * written on one line
     */
    private static function appendIndented(DOMElement $parent, DOMElement $child): void
    {
        $root = $parent->ownerDocument?->documentElement;
        $root_indents = $root ? self::getIndents($root) : null;

        if ($root === null || $root_indents === null) {
            $parent->appendChild($child);

            return;
        }

        [$root_children_indent, $root_end_indent] = $root_indents;
        $unit = str_starts_with($root_children_indent, $root_end_indent)
            ? substr($root_children_indent, strlen($root_end_indent))
            : $root_children_indent;

        [$children_indent, $end_indent] = self::getIndents($parent) ?? [
            $parent === $root ? $root_children_indent : $root_children_indent . $unit,
            $parent === $root ? $root_end_indent : $root_children_indent,
        ];

        $document = $root->ownerDocument;
        assert($document !== null);

        $last_child = $parent->lastChild;
        if ($last_child instanceof DOMText && trim($last_child->data) === '') {
            $parent->insertBefore($document->createTextNode("\n" . $children_indent), $last_child);
            $parent->insertBefore($child, $last_child);
        } else {
            $parent->appendChild($document->createTextNode("\n" . $children_indent));
            $parent->appendChild($child);
            $parent->appendChild($document->createTextNode("\n" . $end_indent));
        }
    }

    /**
     * The indentation of the child elements of $element and that of its end tag, if its children are on lines of their
     * own (the parser turns every line ending into "\n")
     *
     * @return array{string, string}|null
     * @psalm-capabilities read-props
     */
    private static function getIndents(DOMElement $element): ?array
    {
        $first_child = $element->firstChild;
        $last_child = $element->lastChild;

        if (!$first_child instanceof DOMText
            || !$last_child instanceof DOMText
            || $first_child === $last_child
            || trim($first_child->data) !== ''
            || trim($last_child->data) !== ''
            || ($first_line_end = strrpos($first_child->data, "\n")) === false
            || ($last_line_end = strrpos($last_child->data, "\n")) === false
        ) {
            return null;
        }

        return [
            substr($first_child->data, $first_line_end + 1),
            substr($last_child->data, $last_line_end + 1),
        ];
    }

    /**
     * Removes $element with the whitespace before it, so that no empty line is left where it was
     */
    private static function removeWithItsLine(DOMElement $element): void
    {
        $parent = $element->parentNode;
        assert($parent !== null);

        $previous = $element->previousSibling;
        if ($previous instanceof DOMText && trim($previous->data) === '') {
            $parent->removeChild($previous);
        }

        $parent->removeChild($element);
    }

    private function readXml(): DOMDocument
    {
        $doc = new DOMDocument();

        $file_contents = file_get_contents($this->path);
        assert($file_contents !== false);

        if (($tag_start = strpos($file_contents, '<psalm')) !== false) {
            $tag_end = strpos($file_contents, '>', $tag_start + 1);

            if ($tag_end !== false) {
                $this->psalm_tag_end_pos = $tag_end;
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
                && $this->psalm_tag_end_pos
                && $this->psalm_header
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
