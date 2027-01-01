<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use SimpleXMLElement;
use Symfony\Component\Filesystem\Path;
use UnexpectedValueException;

use function dom_import_simplexml;
use function in_array;
use function is_bool;
use function is_dir;
use function is_file;

use const PHP_EOL;

/**
 * The psalm.xml that `psalm --init` is about to create, with the changes of the plugins before this one
 *
 * `set()` replaces a value. The other methods add to the section they are named after, and keep what it has.
 *
 * @api
 */
final class InitConfig
{
    /**
     * @param SimpleXMLElement $xml the `<psalm>` element, for everything the methods don't cover
     * @param string $projectDir the absolute path of the directory psalm.xml is created in
     */
    public function __construct(
        public readonly SimpleXMLElement $xml,
        public readonly string $projectDir,
    ) {
    }

    /**
     * Sets an attribute of `<psalm>`
     */
    public function set(string $attribute, bool|int|string $value): void
    {
        $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        // not through SimpleXMLElement: Psalm doesn't see that it changes, and reports calls of this method as unused
        dom_import_simplexml($this->xml)->setAttribute($attribute, $value);
    }

    /**
     * Adds to `<projectFiles>` the directories and files that exist
     *
     * @param list<string> $paths relative to the project directory, or absolute
     */
    public function addProjectFiles(array $paths): void
    {
        $section = self::getSection($this->xml, 'projectFiles');
        foreach ($paths as $path) {
            $absolute_path = Path::makeAbsolute($path, $this->projectDir);
            if (is_dir($absolute_path) || is_file($absolute_path)) {
                $this->addPath($section, $path);
            }
        }
    }

    /**
     * Adds to the `<ignoreFiles>` of `<projectFiles>`, and allows its directories and files to be missing
     *
     * @param list<string> $paths relative to the project directory, or absolute
     */
    public function addIgnoreFiles(array $paths): void
    {
        $section = self::getSection(self::getSection($this->xml, 'projectFiles'), 'ignoreFiles');
        $section['allowMissingFiles'] = 'true';
        foreach ($paths as $path) {
            $this->addPath($section, $path);
        }
    }

    /**
     * Adds to `<issueHandlers>` the level of an issue of Psalm that has no handler yet
     *
     * @param 'error'|'info'|'suppress' $error_level
     */
    public function addIssueHandler(string $issue, string $error_level): void
    {
        $section = self::getSection($this->xml, 'issueHandlers');
        if (self::getChildren($section, $issue) === []) {
            self::addChild($section, $issue)->addAttribute('errorLevel', $error_level);
        }
    }

    /**
     * Adds to `<forbiddenFunctions>`
     *
     * @param list<string> $names of functions, or of methods as `Class::method`
     */
    public function addForbiddenFunctions(array $names): void
    {
        $section = self::getSection($this->xml, 'forbiddenFunctions');
        foreach ($names as $name) {
            self::addNamed($section, 'function', $name);
        }
    }

    /**
     * Shows a line to the user when `psalm --init` ends, also if Psalm drops the changes
     */
    public function printMessage(string $message): void
    {
        echo $message . PHP_EOL;
    }

    private function addPath(SimpleXMLElement $section, string $path): void
    {
        $is_file = is_file(Path::makeAbsolute($path, $this->projectDir));
        self::addNamed($section, $is_file ? 'file' : 'directory', $path);
    }

    private static function addNamed(SimpleXMLElement $section, string $element, string $name): void
    {
        $names = [];
        foreach (self::getChildren($section, $element) as $child) {
            $names[] = (string) $child['name'];
        }
        if (!in_array($name, $names, true)) {
            self::addChild($section, $element)->addAttribute('name', $name);
        }
    }

    private static function getSection(SimpleXMLElement $parent, string $name): SimpleXMLElement
    {
        return self::getChildren($parent, $name)[0] ?? self::addChild($parent, $name);
    }

    private static function addChild(SimpleXMLElement $parent, string $name): SimpleXMLElement
    {
        return $parent->addChild($name) ?? throw new UnexpectedValueException('Cannot add <' . $name . '>');
    }

    /**
     * @return list<SimpleXMLElement>
     */
    private static function getChildren(SimpleXMLElement $parent, string $name): array
    {
        $children = [];
        foreach ($parent->children() ?? [] as $child) {
            if ($child->getName() === $name) {
                $children[] = $child;
            }
        }

        return $children;
    }
}
