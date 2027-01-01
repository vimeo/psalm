<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ExtSimplexmlStubTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'simplexml_import_dom accepts SimpleXMLElement on PHP 8.1' => [
                'code' => <<<'PHP'
                    <?php
                    $xml = simplexml_import_dom(new SimpleXMLElement('<root/>'));
                    PHP,
                'assertions' => ['$xml===' => 'SimpleXMLElement|null'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'simplexml_import_dom accepts a node of the Dom namespace on PHP 8.4' => [
                'code' => <<<'PHP'
                    <?php
                    $xml = simplexml_import_dom(Dom\XMLDocument::createFromString('<root/>'));
                    PHP,
                'assertions' => [
                    '$xml' => 'SimpleXMLElement|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'the elements a child class of SimpleXMLElement gives are of that class' => [
                'code' => <<<'PHP'
                    <?php
                    final class Feed extends SimpleXMLElement {
                        public function title(): string {
                            return (string) $this;
                        }

                        public function titles(): string {
                            $titles = '';
                            foreach ($this as $child) {
                                $titles .= $child->title();
                            }
                            return $titles;
                        }
                    }

                    function f(Feed $feed): void {
                        $children = $feed->children();
                        $attributes = $feed->attributes();
                        $added = $feed->addChild('a');
                        $found = $feed->xpath('//a');
                        $property = $feed->entry;
                        $attribute = $feed['id'];
                        foreach ($feed as $child) {
                            /** @psalm-check-type-exact $child = Feed */
                        }
                        /** @psalm-check-type-exact $children = Feed|null */
                        /** @psalm-check-type-exact $attributes = Feed|null */
                        /** @psalm-check-type-exact $added = Feed|null */
                        /** @psalm-check-type-exact $found = array<array-key, Feed>|false|null */
                        /** @psalm-check-type-exact $property = Feed|null */
                        /** @psalm-check-type-exact $attribute = Feed|null */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable', 'UnusedForeachValue'],
                'php_version' => '8.0',
            ],
            'an attribute of static is static' => [
                'code' => <<<'PHP'
                    <?php
                    class Feed extends SimpleXMLElement {
                        public function id(): ?static {
                            return $this['id'];
                        }

                        public function entry(): ?static {
                            return $this->entry;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'an object of a child class of SimpleXMLElement may be falsy' => [
                'code' => <<<'PHP'
                    <?php
                    final class Feed extends SimpleXMLElement {}
                    final class Entries extends SimpleXMLIterator {}

                    function f(Feed $feed, Entries $entries): void {
                        if ($feed) {
                            echo 'not empty';
                        }
                        if ($entries) {
                            echo 'not empty';
                        }
                        foreach ($feed as $child) {
                            if ($child) {
                                echo 'not empty';
                            }
                        }
                        $entry = $feed->entry;
                        if (!$entry) {
                            /** @psalm-check-type-exact $entry = Feed|null */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'the class of the elements to load is that of the result' => [
                'code' => <<<'PHP'
                    <?php
                    final class Feed extends SimpleXMLElement {}

                    $string = simplexml_load_string('<a/>', Feed::class);
                    $file = simplexml_load_file('a.xml', Feed::class);
                    $dom = simplexml_import_dom(new DOMDocument(), Feed::class);
                    $default = simplexml_load_string('<a/>');
                    $null = simplexml_load_string('<a/>', null);

                    /** @param class-string<Feed>|null $class */
                    function f(?string $class): void {
                        $string = simplexml_load_string('<a/>', $class);
                        $file = simplexml_load_file('a.xml', $class);
                        $dom = simplexml_import_dom(new DOMDocument(), $class);
                        /** @psalm-check-type-exact $string = SimpleXMLElement|false */
                        /** @psalm-check-type-exact $file = SimpleXMLElement|false */
                        /** @psalm-check-type-exact $dom = SimpleXMLElement|null */
                    }
                    PHP,
                'assertions' => [
                    '$string===' => 'Feed|false',
                    '$file===' => 'Feed|false',
                    '$dom===' => 'Feed|null',
                    '$default===' => 'SimpleXMLElement|false',
                    '$null===' => 'SimpleXMLElement|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'the class of the elements to import from the Dom namespace is that of the result' => [
                'code' => <<<'PHP'
                    <?php
                    final class Feed extends SimpleXMLElement {}

                    $feed = simplexml_import_dom(Dom\XMLDocument::createFromString('<a/>'), Feed::class);
                    PHP,
                'assertions' => ['$feed===' => 'Feed|null'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'an attribute of an intersection is of the intersection' => [
                'code' => <<<'PHP'
                    <?php
                    interface Tagged {}
                    class Feed extends SimpleXMLElement {}

                    /** @param Feed&Tagged $feed */
                    function f($feed): void {
                        $attribute = $feed['id'];
                        /** @psalm-check-type-exact $attribute = (Feed&Tagged)|null */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            'the current element and the children of an iterator are of its class since PHP 8.0' => [
                'code' => <<<'PHP'
                    <?php
                    final class Feed extends SimpleXMLElement {}
                    final class Entries extends SimpleXMLIterator {}

                    function f(Feed $feed, Entries $entries): void {
                        $a = $feed->current();
                        $b = $feed->getChildren();
                        $c = $entries->current();
                        $d = $entries->getChildren();
                        /** @psalm-check-type-exact $a = Feed */
                        /** @psalm-check-type-exact $b = Feed|null */
                        /** @psalm-check-type-exact $c = Entries */
                        /** @psalm-check-type-exact $d = Entries|null */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.0',
            ],
            'the current element of a SimpleXMLIterator is of its class' => [
                'code' => <<<'PHP'
                    <?php
                    final class Entries extends SimpleXMLIterator {}

                    function f(Entries $entries): Entries {
                        foreach ($entries as $entry) {
                            return $entry;
                        }
                        return rand(0, 1) ? $entries->current() : $entries->getChildren();
                    }
                    PHP,
            ],
            'simplexml_import_dom accepts SimpleXMLElement on PHP 7.4' => [
                'code' => <<<'PHP'
                    <?php
                    $xml = simplexml_import_dom(new SimpleXMLElement('<root/>'));
                    PHP,
                'assertions' => ['$xml===' => 'SimpleXMLElement|null'],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'SimpleXMLElement implements RecursiveIterator on PHP 8.0' => [
                'code' => <<<'PHP'
                    <?php
                    function useRecursiveIterator(RecursiveIterator $xml): void {}

                    useRecursiveIterator(new SimpleXMLElement('<root/>'));
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'SimpleXMLElement exists without RecursiveIterator on PHP 7.4' => [
                'code' => <<<'PHP'
                    <?php
                    function useRecursiveIterator(RecursiveIterator $xml): void {}

                    useRecursiveIterator(new SimpleXMLElement('<root/>'));
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:22 - Argument 1 of useRecursiveIterator expects RecursiveIterator',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
        ];
    }
}
