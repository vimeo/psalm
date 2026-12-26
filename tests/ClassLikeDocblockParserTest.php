<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Comment\Doc;
use Psalm\Internal\PhpVisitor\Reflector\ClassLikeDocblockParser;
use Psalm\Storage\Capabilities;
use Psalm\Storage\TemplateVariance;

use function array_column;
use function array_values;

final class ClassLikeDocblockParserTest extends TestCase
{
    public function testDocblockDescription(): void
    {
        $doc = '/**
 * Some Description
 *
 */
';
        $php_parser_doc = new Doc($doc);
        $class_docblock = ClassLikeDocblockParser::parse($php_parser_doc);

        $this->assertSame('Some Description', $class_docblock->description);
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('providerMalformedTag')]
    public function testMalformedTagLeavesTheOtherTags(string $tag, string $message): void
    {
        $class_docblock = ClassLikeDocblockParser::parse(new Doc('/**
 * ' . $tag . '
 * @template T
 * @extends A<T>
 * @implements B<T>
 * @mixin C
 * @property int $p
 * @method int m()
 * @psalm-import-type Row from D
 * @psalm-immutable
 * @psalm-suppress MixedReturnStatement
 */'));

        $this->assertCount(1, $class_docblock->errors);
        $this->assertStringStartsWith($message, $class_docblock->errors[0]->getMessage());

        $this->assertSame(['T'], array_column($class_docblock->templates, 0));
        $this->assertSame(['A<T>'], $class_docblock->template_extends);
        $this->assertSame(['B<T>'], $class_docblock->template_implements);
        $this->assertSame(['C'], $class_docblock->mixins);
        $this->assertSame([['name' => '$p', 'type' => 'int', 'tag' => 'property']], $class_docblock->properties);
        $this->assertSame(['int m()'], array_column($class_docblock->methods, 'entry'));
        $this->assertSame([['Row', 'from', 'D']], array_column($class_docblock->imported_types, 'parts'));
        $this->assertSame(Capabilities::MUTATION_FREE, $class_docblock->capabilities);
        $this->assertSame(['MixedReturnStatement'], array_values($class_docblock->suppressed_issues));
    }

    /**
     * @return iterable<string, array{string, non-empty-string}>
     * @psalm-pure
     */
    public static function providerMalformedTag(): iterable
    {
        yield 'extends' => ['@extends A<int]>', 'Invalid string'];
        yield 'implements' => ['@implements A<int]>', 'Invalid string'];
        yield 'requireExtends' => ['@psalm-require-extends A<int]>', 'Invalid string'];
        yield 'requireImplements' => ['@psalm-require-implements A<int]>', 'Invalid string'];
        yield 'yield' => ['@psalm-yield A<int]>', 'Invalid string'];
        yield 'inheritors' => ['@psalm-inheritors A<int]>', 'Invalid string'];
        yield 'mixin' => ['@mixin', '@mixin annotation used without specifying class'];
        yield 'importType' => ['@psalm-import-type A<int]>', 'Invalid string'];
        yield 'property' => ['@property array<int]> $q', 'Invalid string'];
        yield 'propertyWithoutName' => ['@property int', 'Badly-formatted @property'];
        yield 'propertyRead' => ['@psalm-property-read int $1', 'Badly-formatted @property name'];
        yield 'internal' => ['@psalm-internal', 'psalm-internal annotation used without'];
        yield 'taintPropertyBag' => ['@psalm-taint-property-bag properties', '@psalm-taint-property-bag "properties"'];
        yield 'namedArguments' => [
            "@no-named-arguments\n * @arguments-by-name",
            '@no-named-arguments and @arguments-by-name cannot be used together',
        ];
    }

    public function testMalformedPropertyDoesNotSealTheProperties(): void
    {
        $sealed = ClassLikeDocblockParser::parse(new Doc("/**\n * @property int \$p\n */"));
        $this->assertTrue($sealed->sealed_properties);

        $unreadable = ClassLikeDocblockParser::parse(
            new Doc("/**\n * @property int \$p\n * @property array<int]> \$q\n */"),
        );
        $this->assertNull($unreadable->sealed_properties);
    }

    public function testPreferPsalmPrefixedAnnotationsOverPhpstanOnes(): void
    {
        $doc = '/**
 * @psalm-template-covariant T of string
 * @phpstan-template T of int
 */
';
        $php_parser_doc = new Doc($doc);
        $class_docblock = ClassLikeDocblockParser::parse($php_parser_doc);
        $this->assertSame(
            [['T', 'of', 'string', TemplateVariance::Covariant, 33]],
            $class_docblock->templates,
        );
    }

    public function testTemplateDefaults(): void
    {
        $doc = '/**
 * @psalm-template TA of int = 5
 * @phpstan-template TA = 6
 * @phpstan-template TB = \'a=b\'
 * @template-covariant TC of callable(int=): void = callable(int=): void
 * @template TD of array{x?: int} = array{x?: int} description text
 * @template TE of string
 */
';
        $php_parser_doc = new Doc($doc, 10);
        $class_docblock = ClassLikeDocblockParser::parse($php_parser_doc);

        $this->assertSame(
            [
                ['TA', 'of', 'int', TemplateVariance::Invariant, 23],
                ['TB', null, null, TemplateVariance::Invariant, 86],
                ['TC', 'of', 'callable(int=): void', TemplateVariance::Covariant, 120],
                ['TD', 'of', 'array{x?: int}', TemplateVariance::Invariant, 183],
                ['TE', 'of', 'string', TemplateVariance::Invariant, 251],
            ],
            $class_docblock->templates,
        );
        $this->assertSame(
            [
                'TA' => ['type' => '5', 'line_number' => 11],
                'TB' => ['type' => '\'a=b\'', 'line_number' => 13],
                'TC' => ['type' => 'callable(int=): void', 'line_number' => 14],
                'TD' => ['type' => 'array{x?: int}', 'line_number' => 15],
            ],
            $class_docblock->template_defaults,
        );
    }

    public function testTemplateDefaultsWithEscapedQuotesAndEmptyDefault(): void
    {
        $doc = <<<'DOC'
            /**
             * @template TA of 'a\'=b'
             * @template TB of "c\"=d" = "c\"=d"
             * @template TC of 'e\\' = 'e\\'
             * @template TD of "f\\" description = text
             * @template TE of int =
             * @template TF of string
             */
            DOC;
        $class_docblock = ClassLikeDocblockParser::parse(new Doc($doc, 10));

        $this->assertSame(
            [
                ['TA', 'of', '\'a\\\'=b\'', TemplateVariance::Invariant, 17],
                ['TB', 'of', '"c\\"=d"', TemplateVariance::Invariant, 44],
                ['TC', 'of', '\'e\\\\\'', TemplateVariance::Invariant, 81],
                ['TD', 'of', '"f\\\\"', TemplateVariance::Invariant, 114],
                ['TE', 'of', 'int', TemplateVariance::Invariant, 158],
                ['TF', 'of', 'string', TemplateVariance::Invariant, 183],
            ],
            $class_docblock->templates,
        );
        $this->assertSame(
            [
                'TB' => ['type' => '"c\\"=d"', 'line_number' => 12],
                'TC' => ['type' => '\'e\\\\\'', 'line_number' => 13],
                'TE' => ['type' => '', 'line_number' => 15],
            ],
            $class_docblock->template_defaults,
        );
    }

    public function testTemplateLowerBounds(): void
    {
        $doc = <<<'DOC'
            /**
             * @template TA super Cat
             * @template TB of Animal super Cat = Animal the item
             * @template-covariant TC super Cat as Animal description
             * @template TD of array{super: int} super array{super: int}
             * @template TE super
             * @template TF of int of string
             */
            DOC;
        $class_docblock = ClassLikeDocblockParser::parse(new Doc($doc, 10));

        $this->assertSame(
            [
                ['TA', null, null, TemplateVariance::Invariant, 17],
                ['TB', 'of', 'Animal', TemplateVariance::Invariant, 43],
                ['TC', 'of', 'Animal', TemplateVariance::Covariant, 107],
                ['TD', 'of', 'array{super: int}', TemplateVariance::Invariant, 155],
                ['TE', null, null, TemplateVariance::Invariant, 216],
                ['TF', 'of', 'int', TemplateVariance::Invariant, 238],
            ],
            $class_docblock->templates,
        );
        $this->assertSame(
            ['TB' => ['type' => 'Animal', 'line_number' => 12]],
            $class_docblock->template_defaults,
        );
        $this->assertSame(
            [
                'TA' => ['type' => 'Cat', 'line_number' => 11],
                'TB' => ['type' => 'Cat', 'line_number' => 12],
                'TC' => ['type' => 'Cat', 'line_number' => 13],
                'TD' => ['type' => 'array{super: int}', 'line_number' => 14],
                'TE' => ['type' => '', 'line_number' => 15],
            ],
            $class_docblock->template_lower_bounds,
        );
    }

    /**
     * @return iterable<array-key, array{annotation: string, expected: array}>
     * @psalm-pure
     */
    public static function providerMethodAnnotation(): iterable
    {
        $data = [
            'foo()' => [
                'name' => 'foo',
                'returnType' => '',
                'is_static' => false,
                'params' => [],
            ],
            'foo($a)' => [
                'name' => 'foo',
                'returnType' => '',
                'is_static' => false,
                'params' => [
                    'a' => ['type' => ''],
                ],
            ],
            'string foo()' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => false,
                'params' => [],
            ],
            'static string foo()' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => true,
                'params' => [],
            ],
            'string foo(string $a, int $b)' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => false,
                'params' => [
                    'a' => ['type' => 'string'],
                    'b' => ['type' => 'int'],
                ],
            ],
            'static string foo(string $a, int $b)' => [
                'name' => 'foo',
                'returnType' => 'string',
                'is_static' => true,
                'params' => [
                    'a' => ['type' => 'string'],
                    'b' => ['type' => 'int'],
                ],
            ],
            'static foo()' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [],
            ],
            'static static foo()' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => true,
                'params' => [],
            ],
            'static foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            'static static foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'static',
                'is_static' => true,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            'self foo()' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => false,
                'params' => [],
            ],
            'static self foo()' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => true,
                'params' => [],
            ],
            'self foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => false,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            'static self foo(string $z)' => [
                'name' => 'foo',
                'returnType' => 'MyClass',
                'is_static' => true,
                'params' => [
                    'z' => ['type' => 'string'],
                ],
            ],
            '(string|int)[] getArray()' => [
                'name' => 'getArray',
                'returnType' => 'array<array-key, int|string>',
                'is_static' => false,
                'params' => [],
            ],
            'static (string|int)[] getArray()' => [
                'name' => 'getArray',
                'returnType' => 'array<array-key, int|string>',
                'is_static' => true,
                'params' => [],
            ],
            '(callable() : string) getCallable()' => [
                'name' => 'getCallable',
                'returnType' => 'callable[impure]():string',
                'is_static' => false,
                'params' => [],
            ],
            'static (callable() : string) getCallable()' => [
                'name' => 'getCallable',
                'returnType' => 'callable[impure]():string',
                'is_static' => true,
                'params' => [],
            ],
            // Parenthesized union types in method parameters (issue #11730)
            'foo((int|string) $value)' => [
                'name' => 'foo',
                'returnType' => '',
                'is_static' => false,
                'params' => [
                    'value' => ['type' => 'int|string'],
                ],
            ],
            '$this lock((int|string) $value)' => [
                'name' => 'lock',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [
                    'value' => ['type' => 'int|string'],
                ],
            ],
            'void bar((int|string) $x, int $y)' => [
                'name' => 'bar',
                'returnType' => 'void',
                'is_static' => false,
                'params' => [
                    'x' => ['type' => 'int|string'],
                    'y' => ['type' => 'int'],
                ],
            ],
            'static $this lock((int|string) $value)' => [
                'name' => 'lock',
                'returnType' => 'static',
                'is_static' => true,
                'params' => [
                    'value' => ['type' => 'int|string'],
                ],
            ],
            'baz((int|string) $x) : bool' => [
                'name' => 'baz',
                'returnType' => 'bool',
                'is_static' => false,
                'params' => [
                    'x' => ['type' => 'int|string'],
                ],
            ],
            // String literal union types in parentheses (Laravel-style)
            "\$this lock(('none'|'shared'|'default'|'exclusive') \$value)" => [
                'name' => 'lock',
                'returnType' => 'static',
                'is_static' => false,
                'params' => [
                    'value' => ['type' => "'default'|'exclusive'|'none'|'shared'"],
                ],
            ],
            // Multiple parenthesized union parameters
            'void qux((int|string) $x, (bool|null) $y)' => [
                'name' => 'qux',
                'returnType' => 'void',
                'is_static' => false,
                'params' => [
                    'x' => ['type' => 'int|string'],
                    'y' => ['type' => 'bool|null'],
                ],
            ],
        ];

        $res = [];
        foreach ($data as $key => $item) {
            $res[$key] = [
                'annotation' => $key,
                'expected' => $item,
            ];
        }

        return $res;
    }

    #[DataProvider('providerMethodAnnotation')]
    public function testMethodAnnotation(string $annotation, array $expected): void
    {
        $full_content = <<<EOF
            <?php
            /**
             * @method $annotation
             */
            class MyClass {}
            EOF;

        $this->addFile('somefile.php', $full_content);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanFiles();

        $class_storage = $codebase->classlike_storage_provider->get('MyClass');
        $methods = $expected['is_static']
            ? $class_storage->pseudo_static_methods
            : $class_storage->pseudo_methods;
        $method = array_values($methods)[0];

        $actual = [
            'name' => $method->cased_name,
            'returnType' => (string) $method->return_type,
            'is_static' => $method->is_static,
            'params' => [],
        ];
        foreach ($method->params as $param) {
            $actual['params'][$param->name] = [
                'type' => (string) $param->type,
            ];
        }

        $this->assertEquals($expected, $actual);
    }
}
