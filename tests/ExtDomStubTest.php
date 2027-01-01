<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ExtDomStubTest extends TestCase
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
            'querySelectorAll iterates Dom\Element' => [
                'code' => <<<'PHP'
                    <?php
                    $doc = Dom\HTMLDocument::createFromString('<a href="/">x</a>');
                    $links = [];
                    foreach ($doc->querySelectorAll('a') as $el) {
                        $links[] = $el;
                    }
                    PHP,
                'assertions' => ['$links===' => 'list<Dom\Element>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'querySelectorAll item is nullable Dom\Element' => [
                'code' => <<<'PHP'
                    <?php
                    $doc = Dom\HTMLDocument::createFromString('<a href="/">x</a>');
                    $first = $doc->querySelectorAll('a')->item(0);
                    PHP,
                'assertions' => ['$first===' => 'Dom\Element|null'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'XPath query iterates Dom\Node' => [
                'code' => <<<'PHP'
                    <?php
                    $doc = Dom\HTMLDocument::createFromString('<p>x</p>');
                    $nodes = [];
                    foreach ((new Dom\XPath($doc))->query('//p') as $node) {
                        $nodes[] = $node;
                    }
                    PHP,
                'assertions' => ['$nodes===' => 'list<Dom\Node>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'childNodes iterates Dom\Node' => [
                'code' => <<<'PHP'
                    <?php
                    $doc = Dom\HTMLDocument::createFromString('<p>x</p>');
                    $children = [];
                    foreach ($doc->body?->childNodes ?? [] as $child) {
                        $children[] = $child;
                    }
                    PHP,
                'assertions' => ['$children===' => 'list<Dom\Node>'],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.4',
            ],
            'getElementsByTagName iterates Dom\Element' => [
                'code' => <<<'PHP'
                    <?php
                    $doc = Dom\HTMLDocument::createFromString('<p>x</p>');
                    $paragraphs = [];
                    foreach ($doc->getElementsByTagName('p') as $p) {
                        $paragraphs[] = $p;
                    }
                    PHP,
                'assertions' => ['$paragraphs===' => 'list<Dom\Element>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'DOMElement accepts a null namespace on PHP 7.4' => [
                'code' => <<<'PHP'
                    <?php
                    $element = new DOMElement('p');
                    $elements = $element->getElementsByTagNameNS(null, 'p');
                    PHP,
                'assertions' => ['$elements===' => 'DOMNodeList<DOMElement>'],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'createComment may return false on PHP 8.0' => [
                'code' => <<<'PHP'
                    <?php
                    $comment = (new DOMDocument())->createComment('text');
                    $failed = $comment === false;
                    PHP,
                'assertions' => ['$comment===' => 'DOMComment|false', '$failed===' => 'bool'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'createComment returns DOMComment on PHP 8.1' => [
                'code' => <<<'PHP'
                    <?php
                    $comment = (new DOMDocument())->createComment('text');
                    PHP,
                'assertions' => ['$comment===' => 'DOMComment'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'cloneNode keeps the class of the node' => [
                'code' => <<<'PHP'
                    <?php
                    function copy_element(DOMElement $element): DOMElement {
                        $copy = $element->cloneNode(true);
                        $copy->setAttribute('type', 'a');
                        return $copy;
                    }

                    function copy_document(DOMDocument $document): DOMDocument {
                        return $document->cloneNode();
                    }

                    function copy_character_data(DOMCharacterData $data): DOMCharacterData {
                        return $data->cloneNode();
                    }

                    function copy_comment(DOMComment $comment): DOMComment {
                        return $comment->cloneNode();
                    }

                    function copy_section(DOMCdataSection $section): DOMCdataSection {
                        return $section->cloneNode();
                    }
                    PHP,
            ],
            'cloneNode keeps the class of a node of the Dom namespace' => [
                'code' => <<<'PHP'
                    <?php
                    function copy_element(Dom\Element $element): Dom\Element {
                        $copy = $element->cloneNode(true);
                        $copy->setAttribute('type', 'a');
                        return $copy;
                    }

                    function copy_document(Dom\HTMLDocument $document): Dom\HTMLDocument {
                        return $document->cloneNode();
                    }

                    function copy_any_document(Dom\Document $document): Dom\Document {
                        return $document->cloneNode();
                    }

                    function copy_character_data(Dom\CharacterData $data): Dom\CharacterData {
                        return $data->cloneNode();
                    }

                    function copy_comment(Dom\Comment $comment): Dom\Comment {
                        return $comment->cloneNode();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'Dom\Node class constant resolves' => [
                'code' => <<<'PHP'
                    <?php
                    $flag = Dom\Node::DOCUMENT_POSITION_CONTAINS;
                    PHP,
                'assertions' => ['$flag===' => '8'],
                'ignored_issues' => [],
                'php_version' => '8.4',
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
            'Dom classes are undefined before PHP 8.4' => [
                'code' => <<<'PHP'
                    <?php
                    $doc = Dom\HTMLDocument::createFromString('');
                    PHP,
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'cloneNode of a class that the document does not register' => [
                'code' => <<<'PHP'
                    <?php
                    final class Page extends DOMDocument {
                        public function render(): void {}
                    }

                    // PHP makes a DOMDocument
                    (new Page)->cloneNode()->render();
                    PHP,
                'error_message' => 'UndefinedMethod',
            ],
            'DOMParentNode is undefined on PHP 7.4' => [
                'code' => <<<'PHP'
                    <?php
                    function useParentNode(DOMParentNode $node): void {}
                    PHP,
                'error_message' => 'DOMParentNode is not defined for the analysed PHP version 7.4'
                    . ' (it was introduced in PHP 8.0',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'DOMNodeList is Countable without IteratorAggregate on PHP 7.4' => [
                'code' => <<<'PHP'
                    <?php
                    function useCountable(Countable $nodes): void {}
                    function useIteratorAggregate(IteratorAggregate $nodes): void {}

                    $nodes = (new DOMDocument())->getElementsByTagName('p');
                    useCountable($nodes);
                    useIteratorAggregate($nodes);
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:22 - Argument 1 of useIteratorAggregate expects IteratorAggregate',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
        ];
    }
}
